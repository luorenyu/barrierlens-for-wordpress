<?php
/**
 * Server-authoritative Creem license validation client for BarrierLens.
 *
 * Calls ONLY https://barrierlens.xianyuhouse.site/api/validate-license.
 * Never embeds any Creem API key and never trusts client-supplied tier flags.
 *
 * @package BarrierLens
 */

defined( 'ABSPATH' ) || exit;

class BarrierLens_License {

	const OPTION_KEY      = 'barrierlens_license';
	const CACHE_TRANSIENT = 'barrierlens_license_cache';
	const GRACE_SECONDS   = 604800; // 7 days.
	const CACHE_TTL       = 86400;  // 24 hours.
	const GRACE_RETRY_TTL = 21600;  // 6 hours.

	/**
	 * Tier rank ordering.
	 *
	 * @var array
	 */
	const TIER_RANKS = array(
		'free'   => 0,
		'solo'   => 1,
		'studio' => 2,
		'agency' => 3,
	);

	/**
	 * Minimum tier required for each gated feature.
	 *
	 * @var array
	 */
	const FEATURE_TIERS = array(
		'whole_site_crawl'     => 'solo',
		'unlimited_pdfua'      => 'solo',
		'multilang_statements' => 'solo',
		'feedback_form'        => 'solo',
		'ignore_ledger'        => 'solo',
		'csv_export'           => 'solo',
		'xlsx_export'          => 'solo',
		'bulk_alt_editor'      => 'solo',
		'theme_source_scan'    => 'solo',
		'weekly_digest'        => 'solo',
		'branded_pdf_report'   => 'studio',
		'trend_charts'         => 'studio',
		'vendor_bug_draft'     => 'studio',
		'white_label'          => 'agency',
		'multisite_summary'    => 'agency',
	);

	/**
	 * Optional in-memory HTTP transport callback for CLI unit tests only.
	 *
	 * @var callable|null
	 */
	private static $test_transport = null;

	/**
	 * Optional fixed unix timestamp for deterministic CLI unit tests only.
	 *
	 * @var int|null
	 */
	private static $test_now = null;

	/**
	 * Override HTTP transport for unit tests (never controllable by HTTP input).
	 *
	 * @param callable|null $callback Transport callable returning WP HTTP array or WP_Error.
	 */
	public static function set_test_transport( $callback ) {
		self::$test_transport = $callback;
	}

	/**
	 * Override clock for unit tests.
	 *
	 * @param int|null $timestamp Unix timestamp or null to use time().
	 */
	public static function set_test_now( $timestamp ) {
		self::$test_now = null === $timestamp ? null : (int) $timestamp;
	}

	/**
	 * Current unix timestamp.
	 *
	 * @return int
	 */
	private static function now() {
		return null !== self::$test_now ? self::$test_now : time();
	}

	/**
	 * Default persisted license state.
	 *
	 * @return array
	 */
	private static function default_state() {
		return array(
			'license_key'       => '',
			'instance_id'       => '',
			'tier'              => 'free',
			'status'            => 'inactive',
			'expires_at'        => 0,
			'last_validated_at' => 0,
			'last_error'        => '',
		);
	}

	/**
	 * Read persisted state normalized safely.
	 *
	 * @return array
	 */
	private static function read_raw_state() {
		$stored = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $stored ) ) {
			return self::default_state();
		}
		$state         = array_merge( self::default_state(), $stored );
		$state['tier'] = self::normalize_tier( $state['tier'] );
		return $state;
	}

	/**
	 * Persist state.
	 *
	 * @param array $state License state.
	 */
	private static function save_state( $state ) {
		$clean = array(
			'license_key'       => isset( $state['license_key'] ) ? sanitize_text_field( (string) $state['license_key'] ) : '',
			'instance_id'       => isset( $state['instance_id'] ) ? sanitize_text_field( (string) $state['instance_id'] ) : '',
			'tier'              => self::normalize_tier( isset( $state['tier'] ) ? $state['tier'] : 'free' ),
			'status'            => isset( $state['status'] ) ? sanitize_key( (string) $state['status'] ) : 'inactive',
			'expires_at'        => isset( $state['expires_at'] ) ? absint( $state['expires_at'] ) : 0,
			'last_validated_at' => isset( $state['last_validated_at'] ) ? absint( $state['last_validated_at'] ) : 0,
			'last_error'        => isset( $state['last_error'] ) ? sanitize_text_field( (string) $state['last_error'] ) : '',
		);
		update_option( self::OPTION_KEY, $clean, false );
	}

	/**
	 * Normalize server-returned plan/tier strictly.
	 *
	 * @param mixed $raw Raw plan/tier string.
	 * @return string One of free|solo|studio|agency.
	 */
	public static function normalize_tier( $raw ) {
		$val = strtolower( trim( (string) $raw ) );
		if ( 'solo' === $val || 'studio' === $val || 'agency' === $val ) {
			return $val;
		}
		if ( 'pro' === $val ) {
			return 'solo';
		}
		return 'free';
	}

	/**
	 * Parse server expiresAt value into a unix timestamp (0 if absent).
	 *
	 * @param mixed $raw Timestamp or ISO-8601 string.
	 * @return int
	 */
	private static function parse_expiry( $raw ) {
		if ( empty( $raw ) ) {
			return 0;
		}
		if ( is_numeric( $raw ) ) {
			$num = (int) $raw;
			// Handle millisecond timestamps.
			if ( $num > 9999999999 ) {
				$num = (int) floor( $num / 1000 );
			}
			return max( 0, $num );
		}
		$parsed = strtotime( (string) $raw );
		return false === $parsed ? 0 : max( 0, $parsed );
	}

	/**
	 * Perform outbound HTTP validation POST.
	 *
	 * @param array $payload Request JSON body.
	 * @return array|\WP_Error
	 */
	private static function remote_validate( $payload ) {
		$url  = defined( 'BARRIERLENS_API_VALIDATE_URL' )
			? BARRIERLENS_API_VALIDATE_URL
			: 'https://barrierlens.xianyuhouse.site/api/validate-license';
		$args = array(
			'timeout'     => 15,
			'redirection' => 2,
			'headers'     => array(
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			'body'        => wp_json_encode( $payload ),
		);

		if ( null !== self::$test_transport && is_callable( self::$test_transport ) ) {
			return call_user_func( self::$test_transport, $url, $args );
		}

		$filtered = apply_filters( 'barrierlens_license_http_transport', null, $url, $args );
		if ( null !== $filtered ) {
			return $filtered;
		}

		return wp_safe_remote_post( $url, $args );
	}

	/**
	 * Activate a license key against the remote validation endpoint.
	 *
	 * @param string $license_key Raw user-entered key.
	 * @return array Resulting state.
	 */
	public static function activate( $license_key ) {
		$key = trim( sanitize_text_field( (string) $license_key ) );
		if ( strlen( $key ) < 6 || strlen( $key ) > 200 ) {
			return array(
				'ok'      => false,
				'message' => __( 'Please enter a valid license key.', 'barrierlens' ),
				'state'   => self::get_state(),
			);
		}

		$current = self::read_raw_state();
		$payload = array(
			'licenseKey' => $key,
			'siteUrl'    => home_url(),
		);
		if ( $key === $current['license_key'] && '' !== $current['instance_id'] ) {
			$payload['instanceId'] = $current['instance_id'];
		}

		$now      = self::now();
		$response = self::remote_validate( $payload );

		if ( is_wp_error( $response ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'Could not reach the BarrierLens license server. Please try again later.', 'barrierlens' ),
				'state'   => self::get_state(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code || ! is_array( $data ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'License server returned an unexpected response.', 'barrierlens' ),
				'state'   => self::get_state(),
			);
		}

		if ( empty( $data['valid'] ) ) {
			$err_code = isset( $data['error'] ) ? sanitize_text_field( (string) $data['error'] ) : 'license_invalid';
			self::save_state(
				array(
					'license_key'       => '',
					'instance_id'       => '',
					'tier'              => 'free',
					'status'            => 'invalid',
					'expires_at'        => 0,
					'last_validated_at' => 0,
					'last_error'        => $err_code,
				)
			);
			delete_transient( self::CACHE_TRANSIENT );
			return array(
				'ok'      => false,
				'message' => 'activation_limit_reached' === $err_code
					? __( 'Activation limit reached for this license key.', 'barrierlens' )
					: __( 'License key is invalid or inactive.', 'barrierlens' ),
				'state'   => self::get_state(),
			);
		}

		$expires_at = self::parse_expiry( isset( $data['expiresAt'] ) ? $data['expiresAt'] : ( isset( $data['expires_at'] ) ? $data['expires_at'] : 0 ) );
		if ( $expires_at > 0 && $now >= $expires_at ) {
			self::save_state(
				array(
					'license_key'       => $key,
					'instance_id'       => isset( $data['instanceId'] ) ? sanitize_text_field( (string) $data['instanceId'] ) : '',
					'tier'              => 'free',
					'status'            => 'expired',
					'expires_at'        => $expires_at,
					'last_validated_at' => $now,
					'last_error'        => 'license_expired',
				)
			);
			set_transient( self::CACHE_TRANSIENT, 'expired', self::CACHE_TTL );
			return array(
				'ok'      => false,
				'message' => __( 'This license has expired. Reverted to Free tier.', 'barrierlens' ),
				'state'   => self::get_state(),
			);
		}

		$raw_tier    = isset( $data['tier'] ) ? $data['tier'] : ( isset( $data['plan'] ) ? $data['plan'] : 'free' );
		$tier        = self::normalize_tier( $raw_tier );
		$instance_id = isset( $data['instanceId'] ) ? sanitize_text_field( (string) $data['instanceId'] ) : $current['instance_id'];

		$new_state = array(
			'license_key'       => $key,
			'instance_id'       => $instance_id,
			'tier'              => $tier,
			'status'            => 'free' === $tier ? 'inactive' : 'active',
			'expires_at'        => $expires_at,
			'last_validated_at' => $now,
			'last_error'        => '',
		);
		self::save_state( $new_state );
		set_transient( self::CACHE_TRANSIENT, $new_state['status'], self::CACHE_TTL );

		return array(
			'ok'      => 'free' !== $tier,
			'message' => 'free' !== $tier
				/* translators: %s: plan tier label */
				? sprintf( __( 'License activated: %s plan.', 'barrierlens' ), ucfirst( $tier ) )
				: __( 'License accepted, but no paid plan was assigned.', 'barrierlens' ),
			'state'   => self::get_state(),
		);
	}

	/**
	 * Revalidate stored license with 24h transient cache and 7-day offline grace window.
	 *
	 * @param bool $force Bypass transient cache.
	 * @return array Current authoritative state.
	 */
	public static function revalidate( $force = false ) {
		$state = self::read_raw_state();
		if ( '' === $state['license_key'] ) {
			return self::get_effective_state( $state );
		}

		if ( ! $force && false !== get_transient( self::CACHE_TRANSIENT ) ) {
			return self::get_effective_state( $state );
		}

		$now     = self::now();
		$payload = array(
			'licenseKey' => $state['license_key'],
			'siteUrl'    => home_url(),
		);
		if ( '' !== $state['instance_id'] ) {
			$payload['instanceId'] = $state['instance_id'];
		}

		$response = self::remote_validate( $payload );

		// Handle transient outage / network errors with 7-day grace window.
		if ( is_wp_error( $response ) ) {
			return self::handle_transient_failure( $state, $now, 'network_error' );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( $code >= 500 || 429 === $code || 200 !== $code || ! is_array( $data ) ) {
			return self::handle_transient_failure( $state, $now, 'server_unavailable' );
		}

		// Explicit revocation/invalid response degrades immediately (no grace window).
		if ( empty( $data['valid'] ) ) {
			$state['tier']       = 'free';
			$state['status']     = 'invalid';
			$state['last_error'] = isset( $data['error'] ) ? sanitize_text_field( (string) $data['error'] ) : 'license_invalid';
			self::save_state( $state );
			set_transient( self::CACHE_TRANSIENT, 'invalid', self::CACHE_TTL );
			return $state;
		}

		$expires_at = self::parse_expiry( isset( $data['expiresAt'] ) ? $data['expiresAt'] : ( isset( $data['expires_at'] ) ? $data['expires_at'] : 0 ) );
		if ( $expires_at > 0 && $now >= $expires_at ) {
			$state['tier']              = 'free';
			$state['status']            = 'expired';
			$state['expires_at']        = $expires_at;
			$state['last_validated_at'] = $now;
			$state['last_error']        = 'license_expired';
			self::save_state( $state );
			set_transient( self::CACHE_TRANSIENT, 'expired', self::CACHE_TTL );
			return $state;
		}

		$raw_tier                   = isset( $data['tier'] ) ? $data['tier'] : ( isset( $data['plan'] ) ? $data['plan'] : 'free' );
		$state['tier']              = self::normalize_tier( $raw_tier );
		$state['status']            = 'free' === $state['tier'] ? 'inactive' : 'active';
		$state['expires_at']        = $expires_at;
		$state['last_validated_at'] = $now;
		$state['last_error']        = '';
		if ( ! empty( $data['instanceId'] ) ) {
			$state['instance_id'] = sanitize_text_field( (string) $data['instanceId'] );
		}

		self::save_state( $state );
		set_transient( self::CACHE_TRANSIENT, $state['status'], self::CACHE_TTL );
		return $state;
	}

	/**
	 * Apply 7-day offline grace window logic on network/5xx errors.
	 *
	 * @param array  $state Previous stored state.
	 * @param int    $now   Current unix timestamp.
	 * @param string $error Error tag.
	 * @return array
	 */
	private static function handle_transient_failure( $state, $now, $error ) {
		$within_grace = (
			'free' !== $state['tier']
			&& $state['last_validated_at'] > 0
			&& ( $now - $state['last_validated_at'] ) <= self::GRACE_SECONDS
			&& ( 0 === $state['expires_at'] || $now < $state['expires_at'] )
		);

		if ( $within_grace ) {
			$state['status']     = 'grace';
			$state['last_error'] = $error;
			self::save_state( $state );
			set_transient( self::CACHE_TRANSIENT, 'grace', self::GRACE_RETRY_TTL );
			return $state;
		}

		$state['tier']       = 'free';
		$state['status']     = 'grace_expired';
		$state['last_error'] = $error;
		self::save_state( $state );
		set_transient( self::CACHE_TRANSIENT, 'grace_expired', self::GRACE_RETRY_TTL );
		return $state;
	}

	/**
	 * Enforce expiration and grace bounds locally without mutating option if still cached.
	 *
	 * @param array $state Stored state.
	 * @return array
	 */
	private static function get_effective_state( $state ) {
		$now = self::now();
		if ( 'free' === $state['tier'] ) {
			return $state;
		}
		if ( $state['expires_at'] > 0 && $now >= $state['expires_at'] ) {
			$state['tier']   = 'free';
			$state['status'] = 'expired';
			return $state;
		}
		if ( $state['last_validated_at'] > 0 && ( $now - $state['last_validated_at'] ) > self::GRACE_SECONDS ) {
			$state['tier']   = 'free';
			$state['status'] = 'grace_expired';
		}
		return $state;
	}

	/**
	 * Clear stored license locally and revert to Free tier.
	 */
	public static function deactivate() {
		delete_option( self::OPTION_KEY );
		delete_transient( self::CACHE_TRANSIENT );
	}

	/**
	 * Get current authoritative license state (revalidates automatically if cache expired).
	 *
	 * @return array
	 */
	public static function get_state() {
		$raw = self::read_raw_state();
		if ( '' !== $raw['license_key'] && false === get_transient( self::CACHE_TRANSIENT ) ) {
			return self::revalidate( false );
		}
		return self::get_effective_state( $raw );
	}

	/**
	 * Return masked display key (never exposes raw license key to HTML unnecessarily).
	 *
	 * @return string
	 */
	public static function get_masked_key() {
		$raw = self::read_raw_state();
		$key = (string) $raw['license_key'];
		if ( '' === $key ) {
			return '';
		}
		$len = strlen( $key );
		if ( $len <= 8 ) {
			return str_repeat( '*', $len );
		}
		return substr( $key, 0, 4 ) . str_repeat( '*', max( 4, $len - 8 ) ) . substr( $key, -4 );
	}

	/**
	 * Return current authoritative tier slug: free|solo|studio|agency.
	 *
	 * @return string
	 */
	public static function get_tier() {
		$state = self::get_state();
		return self::normalize_tier( isset( $state['tier'] ) ? $state['tier'] : 'free' );
	}

	/**
	 * Check whether active tier meets or exceeds minimum tier.
	 *
	 * @param string $min_tier Tier slug.
	 * @return bool
	 */
	public static function is_at_least( $min_tier ) {
		$current = self::get_tier();
		$min     = self::normalize_tier( $min_tier );
		return self::TIER_RANKS[ $current ] >= self::TIER_RANKS[ $min ];
	}

	/**
	 * Server-side feature gate check.
	 *
	 * @param string $feature Feature identifier.
	 * @return bool
	 */
	public static function can_use( $feature ) {
		if ( ! isset( self::FEATURE_TIERS[ $feature ] ) ) {
			return false;
		}
		return self::is_at_least( self::FEATURE_TIERS[ $feature ] );
	}
}
