<?php
/**
 * Weekly WP-Cron static HTML regression checker & email digest (Solo+).
 *
 * Clearly labeled as static HTML checking (no live CSS contrast or JS state).
 *
 * @package BarrierLens
 */

defined( 'ABSPATH' ) || exit;

class BarrierLens_Cron_Digest {

	const HOOK            = 'barrierlens_weekly_static_digest';
	const SNAPSHOT_OPTION = 'barrierlens_last_static_snapshot';

	/**
	 * Register cron hook and custom weekly schedule fallback.
	 */
	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'register_weekly_schedule' ) );
		add_action( self::HOOK, array( __CLASS__, 'run_digest' ) );
	}

	/**
	 * Ensure a 'weekly' cron schedule exists on older/customized WP installs.
	 *
	 * @param array $schedules Cron schedules.
	 * @return array
	 */
	public static function register_weekly_schedule( $schedules ) {
		if ( ! isset( $schedules['weekly'] ) ) {
			$schedules['weekly'] = array(
				'interval' => 604800,
				'display'  => __( 'Once Weekly', 'barrierlens' ),
			);
		}
		return $schedules;
	}

	/**
	 * Schedule weekly event if not already scheduled.
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', self::HOOK );
		}
	}

	/**
	 * Unschedule weekly event on deactivation/uninstall.
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Run static HTML checks, store regression snapshot, and send digest email (Solo+).
	 *
	 * @param bool $send_email Whether to dispatch wp_mail digest.
	 * @return array Execution summary.
	 */
	public static function run_digest( $send_email = true ) {
		if ( ! BarrierLens_License::can_use( 'weekly_digest' ) ) {
			return array(
				'ok'      => false,
				'skipped' => true,
				'reason'  => 'tier_required',
			);
		}

		$settings = get_option( 'barrierlens_settings', array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		$max_pages = isset( $settings['digest_max_pages'] ) ? max( 1, min( 50, absint( $settings['digest_max_pages'] ) ) ) : 25;
		$targets   = self::collect_target_urls( $max_pages );

		$scan_id = BarrierLens_DB::create_scan(
			array(
				'scan_type'   => 'static_cron',
				'status'      => 'running',
				'pages_total' => count( $targets ),
				'meta'        => array(
					'engine'     => 'static_html',
					'disclaimer' => BarrierLens_Static_Scanner::DISCLAIMER_LABEL,
				),
			)
		);

		$all_issues  = array();
		$home_host   = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		$pages_done  = 0;

		foreach ( $targets as $target ) {
			$url     = $target['url'];
			$post_id = (int) $target['post_id'];
			$html    = '';
			$is_full = true;

			$target_host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			if ( '' !== $home_host && $target_host === $home_host ) {
				$resp = wp_safe_remote_get(
					$url,
					array(
						'timeout'     => 10,
						'redirection' => 2,
						'user-agent'  => 'BarrierLens-Local-Static-Check/1.0',
					)
				);
				if ( ! is_wp_error( $resp ) && 200 === (int) wp_remote_retrieve_response_code( $resp ) ) {
					$html = (string) wp_remote_retrieve_body( $resp );
				}
			}

			if ( '' === $html && $post_id > 0 ) {
				$post = get_post( $post_id );
				if ( $post && ! empty( $post->post_content ) ) {
					$html    = (string) $post->post_content;
					$is_full = false;
				}
			}

			$page_issues = BarrierLens_Static_Scanner::analyze_html( $html, $url, $is_full, $post_id );
			BarrierLens_DB::replace_page_issues( $scan_id, $url, $page_issues );
			$all_issues = array_merge( $all_issues, $page_issues );
			++$pages_done;
		}

		BarrierLens_DB::update_scan(
			$scan_id,
			array(
				'status'        => 'completed',
				'pages_scanned' => $pages_done,
				'completed_at'  => current_time( 'mysql', true ),
			)
		);

		$prev_snapshot = get_option( self::SNAPSHOT_OPTION, array() );
		$prev_issues   = is_array( $prev_snapshot ) && isset( $prev_snapshot['issues'] ) ? $prev_snapshot['issues'] : array();
		$delta         = BarrierLens_Static_Scanner::diff_snapshots( $prev_issues, $all_issues );

		update_option(
			self::SNAPSHOT_OPTION,
			array(
				'scan_id'    => $scan_id,
				'checked_at' => current_time( 'mysql', true ),
				'pages'      => $pages_done,
				'issues'     => array_slice( $all_issues, 0, 500 ),
			),
			false
		);

		$mail_sent = false;
		if ( $send_email ) {
			$mail_sent = self::send_digest_email( $scan_id, $pages_done, $all_issues, $delta );
		}

		return array(
			'ok'         => true,
			'scan_id'    => $scan_id,
			'pages'      => $pages_done,
			'issues'     => count( $all_issues ),
			'delta'      => array(
				'added_count'    => $delta['added_count'],
				'resolved_count' => $delta['resolved_count'],
				'net_delta'      => $delta['net_delta'],
			),
			'mail_sent'  => $mail_sent,
			'disclaimer' => BarrierLens_Static_Scanner::DISCLAIMER_LABEL,
		);
	}

	/**
	 * Collect local published URLs for static regression checks.
	 *
	 * @param int $max_pages Maximum URLs.
	 * @return array List of ['url' => string, 'post_id' => int].
	 */
	private static function collect_target_urls( $max_pages ) {
		$targets = array(
			array(
				'url'     => home_url( '/' ),
				'post_id' => (int) get_option( 'page_on_front', 0 ),
			),
		);
		$seen = array( $targets[0]['url'] => true );

		$post_types = array( 'page', 'post' );
		if ( class_exists( 'WooCommerce' ) ) {
			$post_types[] = 'product';
		}

		$posts = get_posts(
			array(
				'post_type'      => $post_types,
				'post_status'    => 'publish',
				'posts_per_page' => max( 1, $max_pages ),
				'orderby'        => 'modified',
				'order'          => 'DESC',
			)
		);

		if ( is_array( $posts ) ) {
			foreach ( $posts as $post ) {
				if ( count( $targets ) >= $max_pages ) {
					break;
				}
				$url = get_permalink( $post->ID );
				if ( ! $url || isset( $seen[ $url ] ) ) {
					continue;
				}
				$seen[ $url ] = true;
				$targets[]    = array(
					'url'     => $url,
					'post_id' => (int) $post->ID,
				);
			}
		}

		return $targets;
	}

	/**
	 * Format and send weekly plain-text digest email via wp_mail().
	 *
	 * @param int   $scan_id    Scan ID.
	 * @param int   $pages_done Number of checked pages.
	 * @param array $all_issues Current issues.
	 * @param array $delta      Diff array.
	 * @return bool
	 */
	private static function send_digest_email( $scan_id, $pages_done, $all_issues, $delta ) {
		$settings    = get_option( 'barrierlens_settings', array() );
		$branding    = get_option( 'barrierlens_branding', array() );
		$white_label = BarrierLens_License::can_use( 'white_label' ) && is_array( $branding ) && ! empty( $branding['white_label'] );
		$brand_name  = $white_label && ! empty( $branding['company_name'] )
			? sanitize_text_field( (string) $branding['company_name'] )
			: ( $white_label ? get_bloginfo( 'name' ) : 'BarrierLens' );

		$recipient = is_array( $settings ) && ! empty( $settings['digest_email'] )
			? sanitize_email( (string) $settings['digest_email'] )
			: get_option( 'admin_email' );

		if ( ! is_email( $recipient ) ) {
			return false;
		}

		$site_name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$subject   = sprintf( '[%s] Weekly Static Accessibility Check — %s', $brand_name, $site_name );

		$lines = array(
			sprintf( '%s Weekly Static HTML Accessibility Digest', $brand_name ),
			'Site: ' . home_url( '/' ),
			'Scan ID: #' . (int) $scan_id,
			'Engine: ' . BarrierLens_Static_Scanner::DISCLAIMER_LABEL,
			'',
			sprintf( 'Pages checked: %d', (int) $pages_done ),
			sprintf( 'Total static findings: %d', count( $all_issues ) ),
			sprintf( 'New findings since last check: %d', (int) $delta['added_count'] ),
			sprintf( 'Resolved since last check: %d', (int) $delta['resolved_count'] ),
			'',
		);

		if ( ! empty( $delta['new_issues'] ) ) {
			$lines[] = 'Top newly detected static regressions:';
			foreach ( array_slice( $delta['new_issues'], 0, 10 ) as $item ) {
				$lines[] = sprintf(
					'- [%s] %s on %s (%s)',
					strtoupper( (string) $item['impact'] ),
					(string) $item['rule_id'],
					(string) $item['page_url'],
					(string) $item['selector']
				);
			}
			$lines[] = '';
		}

		$lines[] = 'Important notice: ' . BarrierLens_Static_Scanner::DISCLAIMER_LABEL . '. Automated checks catch roughly 30-50% of WCAG 2.2 issues; run a full browser audit in WP Admin and verify manually with keyboard navigation and a screen reader.';
		$lines[] = 'Open dashboard: ' . admin_url( 'admin.php?page=barrierlens' );

		return (bool) wp_mail( $recipient, $subject, implode( "\n", $lines ) );
	}
}
