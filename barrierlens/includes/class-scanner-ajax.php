<?php
/**
 * Same-origin audit header filter, logged-in admin asset loader, and WP Admin AJAX handlers.
 *
 * ZERO frontend JS or CSS is ever loaded for anonymous visitors.
 *
 * @package BarrierLens
 */

defined( 'ABSPATH' ) || exit;

class BarrierLens_Scanner_Ajax {

	const FRAME_NONCE_ACTION = 'barrierlens_audit_frame';
	const ADMIN_NONCE_ACTION = 'barrierlens_admin_nonce';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'send_headers', array( __CLASS__, 'maybe_allow_same_origin_iframe' ), PHP_INT_MAX );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'maybe_enqueue_logged_in_auditor' ) );

		// Admin AJAX endpoints (all nonce + capability + server-side tier gated).
		add_action( 'wp_ajax_barrierlens_start_single_scan', array( __CLASS__, 'ajax_start_single_scan' ) );
		add_action( 'wp_ajax_barrierlens_start_crawl', array( __CLASS__, 'ajax_start_crawl' ) );
		add_action( 'wp_ajax_barrierlens_resume_crawl', array( __CLASS__, 'ajax_resume_crawl' ) );
		add_action( 'wp_ajax_barrierlens_pause_crawl', array( __CLASS__, 'ajax_pause_crawl' ) );
		add_action( 'wp_ajax_barrierlens_save_page_results', array( __CLASS__, 'ajax_save_page_results' ) );
		add_action( 'wp_ajax_barrierlens_scan_pdf_batch', array( __CLASS__, 'ajax_scan_pdf_batch' ) );
		add_action( 'wp_ajax_barrierlens_add_ignore', array( __CLASS__, 'ajax_add_ignore' ) );
		add_action( 'wp_ajax_barrierlens_remove_ignore', array( __CLASS__, 'ajax_remove_ignore' ) );
		add_action( 'wp_ajax_barrierlens_vendor_bug_draft', array( __CLASS__, 'ajax_vendor_bug_draft' ) );
		add_action( 'wp_ajax_barrierlens_create_statement_page', array( __CLASS__, 'ajax_create_statement_page' ) );
		add_action( 'wp_ajax_barrierlens_run_static_check', array( __CLASS__, 'ajax_run_static_check' ) );
		add_action( 'wp_ajax_barrierlens_activate_license', array( __CLASS__, 'ajax_activate_license' ) );
		add_action( 'wp_ajax_barrierlens_revalidate_license', array( __CLASS__, 'ajax_revalidate_license' ) );
		add_action( 'wp_ajax_barrierlens_deactivate_license', array( __CLASS__, 'ajax_deactivate_license' ) );
		add_action( 'wp_ajax_barrierlens_update_feedback_status', array( __CLASS__, 'ajax_update_feedback_status' ) );
	}

	/**
	 * Build signed same-origin audit URL for a page.
	 *
	 * @param string $url Base URL.
	 * @return string
	 */
	public static function build_audit_url( $url ) {
		return add_query_arg(
			array(
				'barrierlens_audit' => '1',
				'_blnonce'          => wp_create_nonce( self::FRAME_NONCE_ACTION ),
			),
			esc_url_raw( $url )
		);
	}

	/**
	 * Build signed same-origin highlighter URL for a page.
	 *
	 * @param string $url Base URL.
	 * @return string
	 */
	public static function build_highlighter_url( $url ) {
		return add_query_arg(
			array(
				'barrierlens_highlight' => '1',
				'_blnonce'              => wp_create_nonce( self::FRAME_NONCE_ACTION ),
			),
			esc_url_raw( $url )
		);
	}

	/**
	 * Validate request nonce and Fetch Metadata for audit iframe / highlighter mode.
	 *
	 * @return bool
	 */
	private static function has_valid_frame_nonce() {
		if ( ! is_user_logged_in() || ! current_user_can( 'edit_posts' ) ) {
			return false;
		}
		$nonce = isset( $_GET['_blnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_blnonce'] ) ) : '';
		if ( '' === $nonce || false === wp_verify_nonce( $nonce, self::FRAME_NONCE_ACTION ) ) {
			return false;
		}
		if ( isset( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ) {
			$sec_fetch_site = strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ) );
			if ( '' !== $sec_fetch_site && ! in_array( $sec_fetch_site, array( 'same-origin', 'none' ), true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Allow same-origin framing strictly for authenticated nonce-gated audit requests.
	 * Rewrites existing PHP CSP frame-ancestors directives to 'self' and sets no-store headers.
	 */
	public static function maybe_allow_same_origin_iframe() {
		if ( is_admin() || headers_sent() ) {
			return;
		}
		if ( ! isset( $_GET['barrierlens_audit'] ) || '1' !== sanitize_key( wp_unslash( $_GET['barrierlens_audit'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		if ( ! self::has_valid_frame_nonce() ) {
			header( 'X-BarrierLens-Frame-Gate: denied', true );
			return;
		}

		header_remove( 'X-Frame-Options' );
		header( 'X-Frame-Options: SAMEORIGIN', true );

		$existing_csp = array();
		foreach ( headers_list() as $raw_header ) {
			if ( 0 === stripos( $raw_header, 'Content-Security-Policy:' ) ) {
				$existing_csp[] = trim( substr( $raw_header, strlen( 'Content-Security-Policy:' ) ) );
			}
		}
		if ( ! empty( $existing_csp ) ) {
			header_remove( 'Content-Security-Policy' );
			foreach ( $existing_csp as $policy ) {
				if ( preg_match( '/\bframe-ancestors\s+[^;]*/i', $policy ) ) {
					$updated = preg_replace( '/\bframe-ancestors\s+[^;]*/i', "frame-ancestors 'self'", $policy );
				} else {
					$updated = rtrim( $policy, " \t;" ) . "; frame-ancestors 'self'";
				}
				header( 'Content-Security-Policy: ' . $updated, false );
			}
		}

		header( 'Cache-Control: no-store, private', true );
		header( 'Vary: Cookie', false );
		header( 'X-BarrierLens-Frame-Gate: allowed-same-origin', true );
	}

	/**
	 * Enqueue local axe-core + audit engine strictly for logged-in editors/admins
	 * with a valid nonce parameter. NEVER runs for anonymous visitors.
	 */
	public static function maybe_enqueue_logged_in_auditor() {
		$is_audit     = ! empty( $_GET['barrierlens_audit'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$is_highlight = ! empty( $_GET['barrierlens_highlight'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ( ! $is_audit && ! $is_highlight ) || ! self::has_valid_frame_nonce() ) {
			return;
		}

		wp_enqueue_script(
			'barrierlens-axe',
			BARRIERLENS_URL . 'assets/vendor/axe.min.js',
			array(),
			BARRIERLENS_VERSION,
			true
		);
		wp_enqueue_script(
			'barrierlens-audit-engine',
			BARRIERLENS_URL . 'assets/js/audit-engine.js',
			array( 'barrierlens-axe' ),
			BARRIERLENS_VERSION,
			true
		);

		$raw_clean = remove_query_arg( array( 'barrierlens_audit', 'barrierlens_highlight', '_blnonce', '_bltoken', '_blchannel' ) );
		if ( 0 === strpos( $raw_clean, 'http://' ) || 0 === strpos( $raw_clean, 'https://' ) ) {
			$clean_url = $raw_clean;
		} else {
			$home_path = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
			$rel_path  = ( '' !== $home_path && '/' !== $home_path && 0 === strpos( $raw_clean, $home_path ) )
				? substr( $raw_clean, strlen( $home_path ) )
				: ltrim( $raw_clean, '/' );
			$clean_url = home_url( '/' . ltrim( $rel_path, '/' ) );
		}
		wp_localize_script(
			'barrierlens-audit-engine',
			'barrierlensAuditConfig',
			array(
				'mode'     => $is_audit ? 'frame' : 'highlight',
				'token'    => isset( $_GET['_bltoken'] ) ? sanitize_text_field( wp_unslash( $_GET['_bltoken'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				'channel'  => isset( $_GET['_blchannel'] ) ? sanitize_key( wp_unslash( $_GET['_blchannel'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				'postId'   => function_exists( 'get_queried_object_id' ) ? (int) get_queried_object_id() : 0,
				'cleanUrl' => esc_url_raw( $clean_url ),
			)
		);

		if ( $is_highlight ) {
			wp_enqueue_style(
				'barrierlens-highlighter',
				BARRIERLENS_URL . 'assets/css/highlighter.css',
				array(),
				BARRIERLENS_VERSION
			);
			wp_enqueue_script(
				'barrierlens-highlighter',
				BARRIERLENS_URL . 'assets/js/highlighter.js',
				array( 'barrierlens-audit-engine' ),
				BARRIERLENS_VERSION,
				true
			);
		}
	}

	/**
	 * Verify that a target URL matches the current WordPress site origin.
	 *
	 * @param string $url Target URL.
	 * @return bool
	 */
	private static function is_same_origin( $url ) {
		$target_host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$home_host   = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		return '' !== $target_host && $target_host === $home_host;
	}

	/**
	 * Start a single-page rendered-DOM audit (Free+).
	 */
	public static function ajax_start_single_scan() {
		check_ajax_referer( self::ADMIN_NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'barrierlens' ) ), 403 );
		}

		$raw_url = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : home_url( '/' );
		if ( '' === $raw_url ) {
			$raw_url = home_url( '/' );
		}
		if ( ! self::is_same_origin( $raw_url ) ) {
			wp_send_json_error( array( 'message' => __( 'Only same-origin URLs on this WordPress site can be audited locally.', 'barrierlens' ) ), 400 );
		}

		$scan_id = BarrierLens_DB::create_scan(
			array(
				'scan_type'   => 'single',
				'status'      => 'running',
				'pages_total' => 1,
				'queue'       => array( $raw_url ),
			)
		);

		$token     = wp_generate_password( 16, false );
		$audit_url = add_query_arg( '_bltoken', $token, self::build_audit_url( $raw_url ) );

		wp_send_json_success(
			array(
				'scan_id'   => $scan_id,
				'url'       => $raw_url,
				'audit_url' => $audit_url,
				'token'     => $token,
			)
		);
	}

	/**
	 * Build and start a resumable whole-site crawl queue (Solo+).
	 */
	public static function ajax_start_crawl() {
		check_ajax_referer( self::ADMIN_NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'barrierlens' ) ), 403 );
		}
		if ( ! BarrierLens_License::can_use( 'whole_site_crawl' ) ) {
			wp_send_json_error( array( 'message' => __( 'Whole-site resumable crawl requires a Solo, Studio, or Agency license.', 'barrierlens' ) ), 403 );
		}

		$queue   = self::build_crawl_queue( 250 );
		$scan_id = BarrierLens_DB::create_scan(
			array(
				'scan_type'   => 'crawl',
				'status'      => 'running',
				'pages_total' => count( $queue ),
				'queue'       => $queue,
				'meta'        => array( 'next_index' => 0 ),
			)
		);

		$token    = wp_generate_password( 16, false );
		$next_url = ! empty( $queue ) ? $queue[0] : home_url( '/' );

		wp_send_json_success(
			array(
				'scan_id'     => $scan_id,
				'pages_total' => count( $queue ),
				'next_index'  => 0,
				'next_url'    => $next_url,
				'audit_url'   => add_query_arg( '_bltoken', $token, self::build_audit_url( $next_url ) ),
				'token'       => $token,
				'queue'       => $queue,
			)
		);
	}

	/**
	 * Resume a paused/interrupted crawl scan (Solo+).
	 */
	public static function ajax_resume_crawl() {
		check_ajax_referer( self::ADMIN_NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'barrierlens' ) ), 403 );
		}
		if ( ! BarrierLens_License::can_use( 'whole_site_crawl' ) ) {
			wp_send_json_error( array( 'message' => __( 'Whole-site crawl requires a Solo, Studio, or Agency license.', 'barrierlens' ) ), 403 );
		}

		$scan_id = isset( $_POST['scan_id'] ) ? absint( $_POST['scan_id'] ) : 0;
		$scan    = $scan_id > 0 ? BarrierLens_DB::get_scan( $scan_id ) : BarrierLens_DB::get_active_crawl();
		if ( ! is_array( $scan ) ) {
			wp_send_json_error( array( 'message' => __( 'No paused crawl found to resume.', 'barrierlens' ) ), 404 );
		}

		$queue = json_decode( (string) $scan['queue_json'], true );
		$meta  = json_decode( (string) $scan['meta_json'], true );
		if ( ! is_array( $queue ) ) {
			$queue = array();
		}
		$next_index = is_array( $meta ) && isset( $meta['next_index'] ) ? (int) $meta['next_index'] : (int) $scan['pages_scanned'];

		if ( $next_index >= count( $queue ) ) {
			BarrierLens_DB::update_scan(
				(int) $scan['id'],
				array(
					'status'       => 'completed',
					'completed_at' => current_time( 'mysql', true ),
				)
			);
			wp_send_json_success(
				array(
					'scan_id'       => (int) $scan['id'],
					'done'          => true,
					'pages_scanned' => (int) $scan['pages_scanned'],
					'pages_total'   => count( $queue ),
				)
			);
		}

		BarrierLens_DB::update_scan( (int) $scan['id'], array( 'status' => 'running' ) );
		$token    = wp_generate_password( 16, false );
		$next_url = $queue[ $next_index ];

		wp_send_json_success(
			array(
				'scan_id'       => (int) $scan['id'],
				'done'          => false,
				'pages_scanned' => (int) $scan['pages_scanned'],
				'pages_total'   => count( $queue ),
				'next_index'    => $next_index,
				'next_url'      => $next_url,
				'audit_url'     => add_query_arg( '_bltoken', $token, self::build_audit_url( $next_url ) ),
				'token'         => $token,
				'queue'         => $queue,
			)
		);
	}

	/**
	 * Pause an active crawl (Solo+).
	 */
	public static function ajax_pause_crawl() {
		check_ajax_referer( self::ADMIN_NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'barrierlens' ) ), 403 );
		}
		$scan_id = isset( $_POST['scan_id'] ) ? absint( $_POST['scan_id'] ) : 0;
		if ( $scan_id > 0 ) {
			BarrierLens_DB::update_scan( $scan_id, array( 'status' => 'paused' ) );
		}
		wp_send_json_success( array( 'paused' => true, 'scan_id' => $scan_id ) );
	}

	/**
	 * Persist browser-collected audit results for one page and advance crawl queue.
	 */
	public static function ajax_save_page_results() {
		check_ajax_referer( self::ADMIN_NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'barrierlens' ) ), 403 );
		}

		$scan_id  = isset( $_POST['scan_id'] ) ? absint( $_POST['scan_id'] ) : 0;
		$page_url = isset( $_POST['page_url'] ) ? esc_url_raw( wp_unslash( $_POST['page_url'] ) ) : '';
		if ( '' !== $page_url && 0 === strpos( $page_url, '/' ) && 0 !== strpos( $page_url, '//' ) ) {
			$page_url = home_url( $page_url );
		}
		$post_id  = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		$raw_json = isset( $_POST['issues_json'] ) ? wp_unslash( $_POST['issues_json'] ) : '[]'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$raw_list = json_decode( (string) $raw_json, true );

		$scan = BarrierLens_DB::get_scan( $scan_id );
		if ( ! is_array( $scan ) ) {
			wp_send_json_error( array( 'message' => __( 'Scan session not found.', 'barrierlens' ) ), 404 );
		}
		if ( '' === $page_url || ! self::is_same_origin( $page_url ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid page URL.', 'barrierlens' ) ), 400 );
		}
		if ( ! is_array( $raw_list ) ) {
			$raw_list = array();
		}

		$normalized = array();
		foreach ( array_slice( $raw_list, 0, 500 ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$rule_id  = sanitize_text_field( isset( $item['rule_id'] ) ? (string) $item['rule_id'] : 'unknown' );
			$selector = sanitize_text_field( isset( $item['selector'] ) ? (string) $item['selector'] : '' );
			$extra    = isset( $item['extra'] ) && is_array( $item['extra'] ) ? $item['extra'] : array();
			$attr     = BarrierLens_Attribution::classify(
				array(
					'rule_id'      => $rule_id,
					'selector'     => $selector,
					'html_snippet' => isset( $item['html_snippet'] ) ? (string) $item['html_snippet'] : '',
					'ancestors'    => isset( $item['ancestors'] ) ? (string) $item['ancestors'] : '',
					'landmark'     => isset( $item['landmark'] ) ? (string) $item['landmark'] : '',
					'asset_hint'   => isset( $item['asset_hint'] ) ? (string) $item['asset_hint'] : '',
				)
			);
			$remediation = BarrierLens_Attribution::get_remediation( $rule_id, $extra );

			$normalized[] = array(
				'page_url'     => $page_url,
				'post_id'      => $post_id,
				'rule_id'      => $rule_id,
				'wcag_sc'      => ! empty( $item['wcag_sc'] ) ? sanitize_text_field( (string) $item['wcag_sc'] ) : $remediation['wcag_sc'],
				'impact'       => isset( $item['impact'] ) ? sanitize_key( (string) $item['impact'] ) : 'moderate',
				'bucket'       => $attr['bucket'],
				'source_name'  => $attr['source_name'],
				'selector'     => $selector,
				'html_snippet' => substr( isset( $item['html_snippet'] ) ? (string) $item['html_snippet'] : '', 0, 500 ),
				'message'      => sanitize_text_field( isset( $item['message'] ) ? (string) $item['message'] : $remediation['plain_title'] ),
				'help_text'    => $remediation['how_to_fix'],
				'extra'        => $extra,
			);
		}

		BarrierLens_DB::replace_page_issues( $scan_id, $page_url, $normalized );

		$pages_scanned = (int) $scan['pages_scanned'] + 1;
		$queue         = json_decode( (string) $scan['queue_json'], true );
		$pages_total   = is_array( $queue ) && ! empty( $queue ) ? count( $queue ) : max( 1, (int) $scan['pages_total'] );
		$done          = $pages_scanned >= $pages_total;

		$meta               = json_decode( (string) $scan['meta_json'], true );
		$meta               = is_array( $meta ) ? $meta : array();
		$meta['next_index'] = $pages_scanned;

		BarrierLens_DB::update_scan(
			$scan_id,
			array(
				'pages_scanned' => $pages_scanned,
				'pages_total'   => $pages_total,
				'status'        => $done ? 'completed' : $scan['status'],
				'completed_at'  => $done ? current_time( 'mysql', true ) : null,
				'meta'          => $meta,
			)
		);

		$updated_scan = BarrierLens_DB::get_scan( $scan_id );
		$next_payload = array();
		if ( ! $done && is_array( $queue ) && isset( $queue[ $pages_scanned ] ) ) {
			$token                  = wp_generate_password( 16, false );
			$next_payload['url']    = $queue[ $pages_scanned ];
			$next_payload['token']  = $token;
			$next_payload['signed'] = add_query_arg( '_bltoken', $token, self::build_audit_url( $queue[ $pages_scanned ] ) );
		}

		wp_send_json_success(
			array(
				'scan'          => $updated_scan,
				'done'          => $done,
				'saved_count'   => count( $normalized ),
				'next'          => $next_payload,
				'issues'        => BarrierLens_DB::get_issues( array( 'scan_id' => $scan_id, 'limit' => 200 ) ),
			)
		);
	}

	/**
	 * Build local URL queue across Posts, Pages, public CPTs, Archives, and WooCommerce.
	 *
	 * @param int $max_urls Max queue length.
	 * @return array
	 */
	private static function build_crawl_queue( $max_urls = 250 ) {
		$urls = array( home_url( '/' ) );
		$seen = array( $urls[0] => true );

		$add_url = static function ( $u ) use ( &$urls, &$seen, $max_urls ) {
			if ( count( $urls ) >= $max_urls || ! $u ) {
				return;
			}
			$clean = esc_url_raw( $u );
			if ( '' !== $clean && ! isset( $seen[ $clean ] ) && self::is_same_origin( $clean ) ) {
				$seen[ $clean ] = true;
				$urls[]         = $clean;
			}
		};

		// Exclude WooCommerce redirect/session pages (e.g. empty /checkout/ 302 -> /cart/) from the automated queue.
		$excluded_ids = array();
		if ( function_exists( 'wc_get_page_id' ) ) {
			foreach ( array( 'cart', 'checkout', 'myaccount' ) as $wc_slug ) {
				$wc_id = (int) wc_get_page_id( $wc_slug );
				if ( $wc_id > 0 ) {
					$excluded_ids[] = $wc_id;
				}
			}
		}

		// Public post types (posts, pages, CPTs, WooCommerce products).
		$post_types = get_post_types( array( 'public' => true ), 'names' );
		unset( $post_types['attachment'] );

		if ( ! empty( $post_types ) ) {
			$posts = get_posts(
				array(
					'post_type'      => array_values( $post_types ),
					'post_status'    => 'publish',
					'posts_per_page' => $max_urls,
					'orderby'        => 'modified',
					'order'          => 'DESC',
					'fields'         => 'ids',
				)
			);
			foreach ( (array) $posts as $pid ) {
				if ( in_array( (int) $pid, $excluded_ids, true ) ) {
					continue;
				}
				$add_url( get_permalink( (int) $pid ) );
			}

			foreach ( $post_types as $pt ) {
				$archive = get_post_type_archive_link( $pt );
				if ( $archive ) {
					$add_url( $archive );
				}
			}
		}

		// WooCommerce shop & top categories if active.
		if ( function_exists( 'wc_get_page_permalink' ) ) {
			$add_url( wc_get_page_permalink( 'shop' ) );
		}
		$taxonomies = array( 'category' );
		if ( taxonomy_exists( 'product_cat' ) ) {
			$taxonomies[] = 'product_cat';
		}
		foreach ( $taxonomies as $tax ) {
			$terms = get_terms( array( 'taxonomy' => $tax, 'hide_empty' => true, 'number' => 25 ) );
			if ( ! is_wp_error( $terms ) && is_array( $terms ) ) {
				foreach ( $terms as $term ) {
					$link = get_term_link( $term );
					if ( ! is_wp_error( $link ) ) {
						$add_url( $link );
					}
				}
			}
		}

		return $urls;
	}

	/**
	 * Scan next batch of Media Library PDFs (10 max Free / unlimited Solo+).
	 */
	public static function ajax_scan_pdf_batch() {
		check_ajax_referer( self::ADMIN_NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'barrierlens' ) ), 403 );
		}
		$offset = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
		$limit  = isset( $_POST['limit'] ) ? absint( $_POST['limit'] ) : 5;
		$res    = BarrierLens_PDFUA_Inspector::scan_media_batch( $offset, $limit );
		wp_send_json_success( $res );
	}

	/**
	 * Add an Ignore Ledger entry (Solo+).
	 */
	public static function ajax_add_ignore() {
		check_ajax_referer( self::ADMIN_NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'barrierlens' ) ), 403 );
		}
		if ( ! BarrierLens_License::can_use( 'ignore_ledger' ) ) {
			wp_send_json_error( array( 'message' => __( 'Ignore Ledger requires a Solo, Studio, or Agency license.', 'barrierlens' ) ), 403 );
		}

		$id = BarrierLens_DB::add_ignore(
			array(
				'fingerprint' => isset( $_POST['fingerprint'] ) ? sanitize_text_field( wp_unslash( $_POST['fingerprint'] ) ) : '',
				'rule_id'     => isset( $_POST['rule_id'] ) ? sanitize_text_field( wp_unslash( $_POST['rule_id'] ) ) : '',
				'page_url'    => isset( $_POST['page_url'] ) ? esc_url_raw( wp_unslash( $_POST['page_url'] ) ) : '',
				'selector'    => isset( $_POST['selector'] ) ? sanitize_text_field( wp_unslash( $_POST['selector'] ) ) : '',
				'reason'      => isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '',
			)
		);
		if ( ! $id ) {
			wp_send_json_error( array( 'message' => __( 'A reason is required to ignore a finding.', 'barrierlens' ) ), 400 );
		}

		$scan_id = isset( $_POST['scan_id'] ) ? absint( $_POST['scan_id'] ) : 0;
		if ( $scan_id > 0 ) {
			BarrierLens_DB::recalculate_scan_totals( $scan_id );
		}

		wp_send_json_success( array( 'id' => $id ) );
	}

	/**
	 * Remove an Ignore Ledger entry (Solo+).
	 */
	public static function ajax_remove_ignore() {
		check_ajax_referer( self::ADMIN_NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'barrierlens' ) ), 403 );
		}
		if ( ! BarrierLens_License::can_use( 'ignore_ledger' ) ) {
			wp_send_json_error( array( 'message' => __( 'Ignore Ledger requires a Solo, Studio, or Agency license.', 'barrierlens' ) ), 403 );
		}

		$ignore_id = isset( $_POST['ignore_id'] ) ? absint( $_POST['ignore_id'] ) : 0;
		BarrierLens_DB::remove_ignore( $ignore_id );
		wp_send_json_success( array( 'removed' => true ) );
	}

	/**
	 * Generate Studio+ vendor bug report draft.
	 */
	public static function ajax_vendor_bug_draft() {
		check_ajax_referer( self::ADMIN_NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'barrierlens' ) ), 403 );
		}

		$issue_id = isset( $_POST['issue_id'] ) ? absint( $_POST['issue_id'] ) : 0;
		$issue    = BarrierLens_DB::get_issue( $issue_id );
		if ( ! is_array( $issue ) ) {
			wp_send_json_error( array( 'message' => __( 'Finding not found.', 'barrierlens' ) ), 404 );
		}

		$result = BarrierLens_Attribution::generate_vendor_bug_draft( $issue );
		if ( empty( $result['ok'] ) ) {
			wp_send_json_error( array( 'message' => $result['error'] ), 403 );
		}
		wp_send_json_success( array( 'draft' => $result['draft'] ) );
	}

	/**
	 * Create/publish Accessibility Statement page.
	 */
	public static function ajax_create_statement_page() {
		check_ajax_referer( self::ADMIN_NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'barrierlens' ) ), 403 );
		}
		$status = isset( $_POST['post_status'] ) ? sanitize_key( wp_unslash( $_POST['post_status'] ) ) : 'draft';
		$res    = BarrierLens_Statement::create_statement_page( $status );
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( array( 'message' => $res['error'] ), 500 );
		}
		wp_send_json_success( $res );
	}

	/**
	 * Run manual static HTML regression check right now (Solo+).
	 */
	public static function ajax_run_static_check() {
		check_ajax_referer( self::ADMIN_NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'barrierlens' ) ), 403 );
		}
		if ( ! BarrierLens_License::can_use( 'weekly_digest' ) ) {
			wp_send_json_error( array( 'message' => __( 'Weekly static regression digest requires a Solo, Studio, or Agency license.', 'barrierlens' ) ), 403 );
		}
		$send_mail = ! empty( $_POST['send_mail'] );
		$res       = BarrierLens_Cron_Digest::run_digest( $send_mail );
		wp_send_json_success( $res );
	}

	/**
	 * Activate Creem license key.
	 */
	public static function ajax_activate_license() {
		check_ajax_referer( self::ADMIN_NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'barrierlens' ) ), 403 );
		}
		$key = isset( $_POST['license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['license_key'] ) ) : '';
		$res = BarrierLens_License::activate( $key );
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( $res, 400 );
		}
		wp_send_json_success( $res );
	}

	/**
	 * Force-revalidate stored license key.
	 */
	public static function ajax_revalidate_license() {
		check_ajax_referer( self::ADMIN_NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'barrierlens' ) ), 403 );
		}
		$state = BarrierLens_License::revalidate( true );
		wp_send_json_success( array( 'state' => $state ) );
	}

	/**
	 * Deactivate stored license locally.
	 */
	public static function ajax_deactivate_license() {
		check_ajax_referer( self::ADMIN_NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'barrierlens' ) ), 403 );
		}
		BarrierLens_License::deactivate();
		wp_send_json_success( array( 'state' => BarrierLens_License::get_state() ) );
	}

	/**
	 * Update barrier feedback status (Solo+).
	 */
	public static function ajax_update_feedback_status() {
		check_ajax_referer( self::ADMIN_NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'barrierlens' ) ), 403 );
		}
		$id     = isset( $_POST['feedback_id'] ) ? absint( $_POST['feedback_id'] ) : 0;
		$status = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : 'open';
		$ok     = BarrierLens_DB::update_feedback_status( $id, $status );
		if ( ! $ok ) {
			wp_send_json_error( array( 'message' => __( 'Could not update feedback status.', 'barrierlens' ) ), 400 );
		}
		wp_send_json_success( array( 'ok' => true ) );
	}
}
