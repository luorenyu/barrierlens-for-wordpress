<?php
/**
 * WordPress Admin UI, Post Metabox, Admin Bar Highlighter toggle, and Multisite Network page.
 *
 * Strictly Guideline-9 compliant: never claims guaranteed or 100% legal compliance;
 * states automated checks detect ~30-50% of WCAG issues and links manual checklists.
 *
 * @package BarrierLens
 */

defined( 'ABSPATH' ) || exit;

class BarrierLens_Admin {

	/**
	 * Register admin & editor hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'network_admin_menu', array( __CLASS__, 'register_network_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_assets' ) );
		add_action( 'admin_post_barrierlens_save_statement', array( __CLASS__, 'handle_save_statement' ) );
		add_action( 'admin_post_barrierlens_save_branding', array( __CLASS__, 'handle_save_branding' ) );
		add_action( 'admin_post_barrierlens_save_settings', array( __CLASS__, 'handle_save_settings' ) );
		add_action( 'admin_post_barrierlens_save_safe_fixes', array( __CLASS__, 'handle_save_safe_fixes' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'register_metabox' ) );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'enqueue_block_editor_assets' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'add_admin_bar_node' ), 90 );
	}

	/**
	 * Check whether Agency pure white-label mode is active.
	 *
	 * @return bool
	 */
	public static function is_white_label() {
		if ( ! BarrierLens_License::can_use( 'white_label' ) ) {
			return false;
		}
		$branding = BarrierLens_Reports::get_branding();
		return ! empty( $branding['white_label'] );
	}

	/**
	 * Register top-level admin menu.
	 */
	public static function register_menu() {
		$label = self::is_white_label() ? __( 'Accessibility Audit', 'barrierlens' ) : __( 'BarrierLens', 'barrierlens' );
		add_menu_page(
			$label,
			$label,
			'manage_options',
			'barrierlens',
			array( __CLASS__, 'render_admin_page' ),
			'dashicons-universal-access-alt',
			81
		);
	}

	/**
	 * Register Multisite Network Admin menu (Agency).
	 */
	public static function register_network_menu() {
		if ( ! is_multisite() ) {
			return;
		}
		add_menu_page(
			__( 'BarrierLens Network', 'barrierlens' ),
			__( 'BarrierLens Network', 'barrierlens' ),
			'manage_network_options',
			'barrierlens-network',
			array( __CLASS__, 'render_network_page' ),
			'dashicons-universal-access-alt',
			81
		);
	}

	/**
	 * Add logged-in editor/admin toggle link in the WP Admin Bar.
	 *
	 * @param \WP_Admin_Bar $wp_admin_bar Admin bar object.
	 */
	public static function add_admin_bar_node( $wp_admin_bar ) {
		if ( is_admin() || ! is_user_logged_in() || ! current_user_can( 'edit_posts' ) || ! is_object( $wp_admin_bar ) ) {
			return;
		}
		$raw_current = remove_query_arg( array( 'barrierlens_audit', 'barrierlens_highlight', '_blnonce', '_bltoken', '_blchannel' ) );
		$current_url = ( 0 === strpos( $raw_current, 'http://' ) || 0 === strpos( $raw_current, 'https://' ) )
			? $raw_current
			: home_url( '/' . ltrim( $raw_current, '/' ) );
		$wp_admin_bar->add_node(
			array(
				'id'    => 'barrierlens-highlighter',
				'title' => __( 'BarrierLens Inspector', 'barrierlens' ),
				'href'  => BarrierLens_Scanner_Ajax::build_highlighter_url( $current_url ),
				'meta'  => array( 'title' => __( 'Run local logged-in WCAG 2.2 highlighter (never visible to visitors)', 'barrierlens' ) ),
			)
		);
	}

	/**
	 * Enqueue admin CSS/JS only on BarrierLens screens and post editors.
	 *
	 * @param string $hook Current admin screen hook.
	 */
	public static function enqueue_admin_assets( $hook ) {
		if ( 'toplevel_page_barrierlens' === $hook || 'toplevel_page_barrierlens-network' === $hook ) {
			$latest_scan    = BarrierLens_DB::get_latest_scan();
			$initial_issues = is_array( $latest_scan ) ? BarrierLens_DB::get_issues( array( 'scan_id' => (int) $latest_scan['id'], 'limit' => 300 ) ) : array();
			wp_enqueue_style( 'barrierlens-admin', BARRIERLENS_URL . 'assets/css/admin.css', array(), BARRIERLENS_VERSION );
			wp_enqueue_script( 'barrierlens-admin-app', BARRIERLENS_URL . 'assets/js/admin-app.js', array(), BARRIERLENS_VERSION, true );
			wp_localize_script(
				'barrierlens-admin-app',
				'barrierlensAdmin',
				array(
					'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
					'nonce'          => wp_create_nonce( BarrierLens_Scanner_Ajax::ADMIN_NONCE_ACTION ),
					'tier'           => BarrierLens_License::get_tier(),
					'canIgnore'      => BarrierLens_License::can_use( 'ignore_ledger' ),
					'canVendorDraft' => BarrierLens_License::can_use( 'vendor_bug_draft' ),
					'canBulkAlt'     => BarrierLens_License::can_use( 'bulk_alt_editor' ),
					'canThemeScan'   => BarrierLens_License::can_use( 'theme_source_scan' ),
					'initialIssues'  => $initial_issues,
				)
			);
		}

		if ( 'post.php' === $hook || 'post-new.php' === $hook ) {
			$screen   = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			$is_block = $screen && method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor();
			wp_enqueue_style( 'barrierlens-admin', BARRIERLENS_URL . 'assets/css/admin.css', array(), BARRIERLENS_VERSION );
			if ( ! $is_block ) {
				$settings      = get_option( 'barrierlens_settings', array() );
				$block_on_crit = is_array( $settings ) && ! empty( $settings['block_publish_on_critical'] );
				$site_lang     = function_exists( 'determine_locale' ) ? strtolower( substr( (string) determine_locale(), 0, 2 ) ) : 'en';
				wp_enqueue_script( 'barrierlens-editor-prepublish', BARRIERLENS_URL . 'assets/js/editor-prepublish.js', array(), BARRIERLENS_VERSION, true );
				wp_localize_script(
					'barrierlens-editor-prepublish',
					'barrierlensEditorConfig',
					array(
						'dashboardUrl'            => admin_url( 'admin.php?page=barrierlens' ),
						'blockPublishOnCritical'  => $block_on_crit,
						'canOverridePublishBlock' => current_user_can( 'manage_options' ),
						'siteLang'                => $site_lang,
					)
				);
			}
		}
	}

	/**
	 * Enqueue Gutenberg pre-publish panel dependencies cleanly.
	 */
	public static function enqueue_block_editor_assets() {
		$settings      = get_option( 'barrierlens_settings', array() );
		$block_on_crit = is_array( $settings ) && ! empty( $settings['block_publish_on_critical'] );
		$site_lang     = function_exists( 'determine_locale' ) ? strtolower( substr( (string) determine_locale(), 0, 2 ) ) : 'en';
		wp_enqueue_script(
			'barrierlens-editor-prepublish',
			BARRIERLENS_URL . 'assets/js/editor-prepublish.js',
			array( 'wp-plugins', 'wp-editor', 'wp-edit-post', 'wp-element', 'wp-data' ),
			BARRIERLENS_VERSION,
			true
		);
		wp_localize_script(
			'barrierlens-editor-prepublish',
			'barrierlensEditorConfig',
			array(
				'dashboardUrl'            => admin_url( 'admin.php?page=barrierlens' ),
				'blockPublishOnCritical'  => $block_on_crit,
				'canOverridePublishBlock' => current_user_can( 'manage_options' ),
				'siteLang'                => $site_lang,
			)
		);
	}

	/**
	 * Register classic/side post editor accessibility check metabox.
	 */
	public static function register_metabox() {
		$post_types = get_post_types( array( 'public' => true ), 'names' );
		unset( $post_types['attachment'] );
		foreach ( $post_types as $pt ) {
			add_meta_box(
				'barrierlens-post-check',
				__( 'BarrierLens Accessibility Check', 'barrierlens' ),
				array( __CLASS__, 'render_metabox' ),
				$pt,
				'side',
				'default'
			);
		}
	}

	/**
	 * Render post editor metabox.
	 *
	 * @param \WP_Post $post Current post.
	 */
	public static function render_metabox( $post ) {
		$permalink = $post && ! empty( $post->ID ) ? get_permalink( $post->ID ) : '';
		?>
		<div class="barrierlens-metabox">
		<p class="description">
			<?php esc_html_e( 'Quick static content check (missing alt, empty links/buttons, skipped headings, iframe titles). Does not compute live CSS contrast.', 'barrierlens' ); ?>
		</p>
		<p>
			<button type="button" class="button button-secondary" id="barrierlens-metabox-check-btn"><?php esc_html_e( 'Run Pre-Publish Check', 'barrierlens' ); ?></button>
		</p>
		<div id="barrierlens-metabox-results" role="status" aria-live="polite"></div>
		<?php
		$mb_settings = get_option( 'barrierlens_settings', array() );
		if ( is_array( $mb_settings ) && ! empty( $mb_settings['block_publish_on_critical'] ) && current_user_can( 'manage_options' ) ) :
			?>
			<p>
				<label>
					<input type="checkbox" id="barrierlens-override-publish" value="1" />
					<?php esc_html_e( 'Admin override: allow publish despite critical findings', 'barrierlens' ); ?>
				</label>
			</p>
		<?php endif; ?>
		<?php if ( $permalink && 'publish' === $post->post_status ) : ?>
			<p>
				<a class="button button-primary" target="_blank" rel="noopener noreferrer" href="<?php echo esc_url( BarrierLens_Scanner_Ajax::build_highlighter_url( $permalink ) ); ?>">
					<?php esc_html_e( 'Open On-Page Inspector', 'barrierlens' ); ?>
				</a>
			</p>
		<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Save Accessibility Statement settings.
	 */
	public static function handle_save_statement() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'barrierlens' ), 403 );
		}
		check_admin_referer( 'barrierlens_save_statement' );

		$current = BarrierLens_Statement::get_settings();
		$lang    = isset( $_POST['language'] ) ? sanitize_key( wp_unslash( $_POST['language'] ) ) : 'en';
		if ( ! isset( BarrierLens_Statement::LANGUAGES[ $lang ] ) ) {
			$lang = 'en';
		}

		$updated = array_merge(
			$current,
			array(
				'language'                 => $lang,
				'organization_name'        => isset( $_POST['organization_name'] ) ? sanitize_text_field( wp_unslash( $_POST['organization_name'] ) ) : '',
				'site_url'                 => isset( $_POST['site_url'] ) ? esc_url_raw( wp_unslash( $_POST['site_url'] ) ) : home_url( '/' ),
				'contact_email'            => isset( $_POST['contact_email'] ) ? sanitize_email( wp_unslash( $_POST['contact_email'] ) ) : '',
				'contact_phone'            => isset( $_POST['contact_phone'] ) ? sanitize_text_field( wp_unslash( $_POST['contact_phone'] ) ) : '',
				'contact_address'          => isset( $_POST['contact_address'] ) ? sanitize_text_field( wp_unslash( $_POST['contact_address'] ) ) : '',
				'conformance_level'        => isset( $_POST['conformance_level'] ) ? sanitize_key( wp_unslash( $_POST['conformance_level'] ) ) : 'not_evaluated',
				'manual_signoff_confirmed' => ! empty( $_POST['manual_signoff_confirmed'] ),
				'manual_signoff_date'      => isset( $_POST['manual_signoff_date'] ) ? sanitize_text_field( wp_unslash( $_POST['manual_signoff_date'] ) ) : '',
				'manual_signoff_reviewer'  => isset( $_POST['manual_signoff_reviewer'] ) ? sanitize_text_field( wp_unslash( $_POST['manual_signoff_reviewer'] ) ) : '',
				'custom_known_limitations' => isset( $_POST['custom_known_limitations'] ) ? sanitize_textarea_field( wp_unslash( $_POST['custom_known_limitations'] ) ) : '',
				'disproportionate_burden'  => isset( $_POST['disproportionate_burden'] ) ? sanitize_textarea_field( wp_unslash( $_POST['disproportionate_burden'] ) ) : '',
				'include_live_barriers'    => ! empty( $_POST['include_live_barriers'] ),
				'auto_detect_language'     => ! empty( $_POST['auto_detect_language'] ),
				'de_market_surveillance'   => isset( $_POST['de_market_surveillance'] ) ? sanitize_textarea_field( wp_unslash( $_POST['de_market_surveillance'] ) ) : $current['de_market_surveillance'],
				'de_conciliation_body'     => isset( $_POST['de_conciliation_body'] ) ? sanitize_textarea_field( wp_unslash( $_POST['de_conciliation_body'] ) ) : $current['de_conciliation_body'],
				'fr_defenseur_des_droits'  => isset( $_POST['fr_defenseur_des_droits'] ) ? sanitize_textarea_field( wp_unslash( $_POST['fr_defenseur_des_droits'] ) ) : $current['fr_defenseur_des_droits'],
				'fr_multiyear_plan_url'    => isset( $_POST['fr_multiyear_plan_url'] ) ? esc_url_raw( wp_unslash( $_POST['fr_multiyear_plan_url'] ) ) : '',
				'es_enforcement_body'      => isset( $_POST['es_enforcement_body'] ) ? sanitize_textarea_field( wp_unslash( $_POST['es_enforcement_body'] ) ) : $current['es_enforcement_body'],
				'nl_enforcement_body'      => isset( $_POST['nl_enforcement_body'] ) ? sanitize_textarea_field( wp_unslash( $_POST['nl_enforcement_body'] ) ) : $current['nl_enforcement_body'],
				'it_enforcement_body'      => isset( $_POST['it_enforcement_body'] ) ? sanitize_textarea_field( wp_unslash( $_POST['it_enforcement_body'] ) ) : $current['it_enforcement_body'],
			)
		);

		update_option( BarrierLens_Statement::OPTION_KEY, $updated, false );
		wp_safe_redirect( add_query_arg( array( 'page' => 'barrierlens', 'tab' => 'statement', 'saved' => '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Save Report Branding / White-Label settings.
	 */
	public static function handle_save_branding() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'barrierlens' ), 403 );
		}
		check_admin_referer( 'barrierlens_save_branding' );

		$accent = isset( $_POST['accent_color'] ) ? sanitize_hex_color( wp_unslash( $_POST['accent_color'] ) ) : '#0f766e';
		if ( ! $accent ) {
			$accent = '#0f766e';
		}

		$data = array(
			'company_name'      => isset( $_POST['company_name'] ) ? sanitize_text_field( wp_unslash( $_POST['company_name'] ) ) : '',
			'logo_url'          => isset( $_POST['logo_url'] ) ? esc_url_raw( wp_unslash( $_POST['logo_url'] ) ) : '',
			'accent_color'      => $accent,
			'executive_summary' => isset( $_POST['executive_summary'] ) ? sanitize_textarea_field( wp_unslash( $_POST['executive_summary'] ) ) : '',
			'white_label'       => BarrierLens_License::can_use( 'white_label' ) && ! empty( $_POST['white_label'] ),
		);

		update_option( BarrierLens_Reports::BRANDING_OPTION, $data, false );
		wp_safe_redirect( add_query_arg( array( 'page' => 'barrierlens', 'tab' => 'reports', 'saved' => '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Save Automation & Uninstall settings.
	 */
	public static function handle_save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'barrierlens' ), 403 );
		}
		check_admin_referer( 'barrierlens_save_settings' );

		$data = array(
			'digest_email'              => isset( $_POST['digest_email'] ) ? sanitize_email( wp_unslash( $_POST['digest_email'] ) ) : get_option( 'admin_email' ),
			'digest_max_pages'          => isset( $_POST['digest_max_pages'] ) ? max( 1, min( 50, absint( $_POST['digest_max_pages'] ) ) ) : 25,
			'block_publish_on_critical' => ! empty( $_POST['block_publish_on_critical'] ),
			'keep_data_on_uninstall'    => ! empty( $_POST['keep_data_on_uninstall'] ),
		);
		update_option( 'barrierlens_settings', $data, false );
		wp_safe_redirect( add_query_arg( array( 'page' => 'barrierlens', 'tab' => 'automation', 'saved' => '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Save 8 Opt-In Safe Automated Theme Fixes (100% Free).
	 */
	public static function handle_save_safe_fixes() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'barrierlens' ), 403 );
		}
		check_admin_referer( 'barrierlens_save_safe_fixes' );

		$data = BarrierLens_Safe_Fixes::defaults();
		foreach ( array_keys( $data ) as $key ) {
			$data[ $key ] = ! empty( $_POST[ $key ] );
		}
		update_option( BarrierLens_Safe_Fixes::OPTION_KEY, $data, false );
		wp_safe_redirect( add_query_arg( array( 'page' => 'barrierlens', 'tab' => 'safefixes', 'saved' => '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Render main BarrierLens WP Admin screen with 8 tabs.
	 */
	public static function render_admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'scanner'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tabs = array(
			'scanner'    => __( 'Dashboard & Scanner', 'barrierlens' ),
			'safefixes'  => __( 'Safe Fixes', 'barrierlens' ),
			'alttext'    => __( 'Alt Text', 'barrierlens' ),
			'pdfua'      => __( 'PDF/UA Media Inspector', 'barrierlens' ),
			'statement'  => __( 'Accessibility Statement', 'barrierlens' ),
			'reports'    => __( 'Reports, Trends & Ignores', 'barrierlens' ),
			'automation' => __( 'Automation & Digest', 'barrierlens' ),
			'license'    => __( 'License & Support', 'barrierlens' ),
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'scanner';
		}

		$tier        = BarrierLens_License::get_tier();
		$white_label = self::is_white_label();
		$branding    = BarrierLens_Reports::get_branding();
		$header_name = $white_label && ! empty( $branding['company_name'] ) ? $branding['company_name'] : ( $white_label ? __( 'Accessibility Audit Suite', 'barrierlens' ) : 'BarrierLens' );
		?>
		<div class="wrap barrierlens-wrap">
			<header class="bl-header">
				<div>
					<h1><?php echo esc_html( $header_name ); ?></h1>
					<div><?php esc_html_e( 'Local WCAG 2.2 and EU EAA / BFSG audits · No visitor overlays', 'barrierlens' ); ?></div>
				</div>
				<span class="bl-tier-pill"><?php echo esc_html( 'Plan: ' . strtoupper( $tier ) ); ?></span>
			</header>

			<div class="bl-disclosure" role="note">
				<strong><?php esc_html_e( 'Manual review required.', 'barrierlens' ); ?></strong>
				<?php esc_html_e( 'Automation detects about 30–50% of WCAG issues. Verify keyboard and screen-reader access before sign-off.', 'barrierlens' ); ?>
			</div>

			<?php if ( isset( $_GET['saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible inline" role="status"><p><?php esc_html_e( 'Settings saved.', 'barrierlens' ); ?></p></div>
			<?php endif; ?>

			<nav class="bl-tabs" aria-label="<?php esc_attr_e( 'BarrierLens Sections', 'barrierlens' ); ?>">
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<a <?php if ( $tab === $slug ) : ?>aria-current="page"<?php endif; ?> class="bl-tab <?php echo $tab === $slug ? 'is-active' : ''; ?>" href="<?php echo esc_url( add_query_arg( array( 'page' => 'barrierlens', 'tab' => $slug ), admin_url( 'admin.php' ) ) ); ?>">
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<?php
			if ( 'scanner' === $tab ) {
				self::render_tab_scanner();
			} elseif ( 'safefixes' === $tab ) {
				self::render_tab_safe_fixes();
			} elseif ( 'alttext' === $tab ) {
				self::render_tab_alt_text();
			} elseif ( 'pdfua' === $tab ) {
				self::render_tab_pdfua();
			} elseif ( 'statement' === $tab ) {
				self::render_tab_statement();
			} elseif ( 'reports' === $tab ) {
				self::render_tab_reports();
			} elseif ( 'automation' === $tab ) {
				self::render_tab_automation();
			} else {
				self::render_tab_license();
			}
			?>
		</div>
		<?php
	}

	/**
	 * Tab 1: Dashboard & Scanner.
	 */
	private static function render_tab_scanner() {
		$latest  = BarrierLens_DB::get_latest_scan();
		$active  = BarrierLens_DB::get_active_crawl();
		$issues  = is_array( $latest ) ? BarrierLens_DB::get_issues( array( 'scan_id' => (int) $latest['id'], 'limit' => 300 ) ) : array();
		$can_crawl = BarrierLens_License::can_use( 'whole_site_crawl' );

		$buckets = array( 'content' => 0, 'theme' => 0, 'plugin' => 0, 'pdf_media' => 0 );
		foreach ( $issues as $iss ) {
			if ( empty( $iss['is_ignored'] ) && isset( $buckets[ $iss['bucket'] ] ) ) {
				++$buckets[ $iss['bucket'] ];
			}
		}
		?>
		<section class="bl-card">
			<h2><?php esc_html_e( 'Site audit', 'barrierlens' ); ?></h2>
			<p class="barrierlens-muted"><?php esc_html_e( 'Check rendered pages locally with axe-core and WCAG 2.2 tests for target size, obscured focus and color contrast.', 'barrierlens' ); ?></p>

			<div class="bl-controls">
				<label for="bl-single-url" class="screen-reader-text"><?php esc_html_e( 'Page URL to audit', 'barrierlens' ); ?></label>
				<input type="url" id="bl-single-url" value="<?php echo esc_attr( home_url( '/' ) ); ?>" />
				<button type="button" class="button button-primary" id="bl-single-scan-btn"><?php esc_html_e( 'Audit Single Page', 'barrierlens' ); ?></button>
				<a class="button" target="_blank" rel="noopener noreferrer" href="<?php echo esc_url( BarrierLens_Scanner_Ajax::build_highlighter_url( home_url( '/' ) ) ); ?>"><?php esc_html_e( 'Open On-Page Highlighter', 'barrierlens' ); ?></a>

				<?php if ( $can_crawl ) : ?>
					<button type="button" class="button button-secondary" id="bl-start-crawl-btn"><?php esc_html_e( 'Start Whole-Site Crawl', 'barrierlens' ); ?></button>
					<button type="button" class="button" id="bl-pause-crawl-btn"><?php esc_html_e( 'Pause', 'barrierlens' ); ?></button>
					<?php if ( is_array( $active ) ) : ?>
						<button type="button" class="button" id="bl-resume-crawl-btn" data-scan-id="<?php echo esc_attr( (string) $active['id'] ); ?>">
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: number of pages scanned so far, 2: total pages in the crawl queue. */
									__( 'Resume Crawl (%1$d/%2$d)', 'barrierlens' ),
									(int) $active['pages_scanned'],
									(int) $active['pages_total']
								)
							);
							?>
						</button>
					<?php endif; ?>
				<?php endif; ?>
				<?php if ( BarrierLens_License::can_use( 'theme_source_scan' ) ) : ?>
					<button type="button" class="button" id="bl-scan-theme-btn"><?php esc_html_e( 'Scan Active Theme Source (PHP/CSS)', 'barrierlens' ); ?></button>
				<?php endif; ?>
			</div>
			<div id="bl-theme-scan-status" class="bl-status-line" role="status" aria-live="polite"></div>

			<?php if ( ! $can_crawl ) : ?>
				<p class="bl-lock-note"><?php esc_html_e( 'Single-page local audits are unlimited on Free. Upgrade to Solo ($59/yr) for resumable whole-site crawling and read-only active theme PHP/CSS source scanning.', 'barrierlens' ); ?></p>
			<?php endif; ?>

			<div class="bl-progress-track">
				<?php $pct = ( is_array( $latest ) && (int) $latest['pages_total'] > 0 ) ? min( 100, (int) round( ( (int) $latest['pages_scanned'] / (int) $latest['pages_total'] ) * 100 ) ) : 0; ?>
				<div class="bl-progress-fill" id="bl-crawl-progress" role="progressbar" aria-label="<?php esc_attr_e( 'Crawl progress', 'barrierlens' ); ?>" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo esc_attr( (string) $pct ); ?>" style="width: <?php echo esc_attr( $pct . '%' ); ?>;"></div>
			</div>
			<div id="bl-scan-status" class="bl-status-line" role="status" aria-live="polite"></div>

			<div id="bl-proxy-diagnostic" class="bl-proxy-box" hidden>
				<strong><?php esc_html_e( 'Proxy Header Diagnostic Notice:', 'barrierlens' ); ?></strong>
				<span id="bl-proxy-diagnostic-detail"><?php esc_html_e( 'Same-origin iframe embedding appears blocked by a server, reverse-proxy, or CDN header (such as X-Frame-Options: DENY or CSP frame-ancestors none). BarrierLens automatically switched to same-origin tab scanning.', 'barrierlens' ); ?></span>
				<p style="margin:8px 0 0;"><button type="button" class="button button-secondary" id="bl-open-fallback-tab-btn" hidden><?php esc_html_e( 'Open Fallback Scanner Tab', 'barrierlens' ); ?></button></p>
			</div>

			<div class="bl-kpi-grid">
				<div class="bl-kpi is-crit"><span><?php esc_html_e( 'Critical', 'barrierlens' ); ?></span><strong id="bl-kpi-critical"><?php echo esc_html( (string) ( $latest ? $latest['issues_critical'] : 0 ) ); ?></strong></div>
				<div class="bl-kpi is-ser"><span><?php esc_html_e( 'Serious', 'barrierlens' ); ?></span><strong id="bl-kpi-serious"><?php echo esc_html( (string) ( $latest ? $latest['issues_serious'] : 0 ) ); ?></strong></div>
				<div class="bl-kpi"><span><?php esc_html_e( 'Moderate / Minor', 'barrierlens' ); ?></span><strong id="bl-kpi-moderate"><?php echo esc_html( (string) ( $latest ? ( (int) $latest['issues_moderate'] + (int) $latest['issues_minor'] ) : 0 ) ); ?></strong></div>
				<div class="bl-kpi"><span><?php esc_html_e( 'Heuristic Score', 'barrierlens' ); ?></span><strong id="bl-kpi-score"><?php echo esc_html( (string) ( $latest ? $latest['score'] : 100 ) ); ?>/100</strong></div>
				<div class="bl-kpi"><span><?php esc_html_e( 'Pages Audited', 'barrierlens' ); ?></span><strong id="bl-kpi-pages"><?php echo esc_html( $latest ? ( (int) $latest['pages_scanned'] . '/' . (int) $latest['pages_total'] ) : '0/0' ); ?></strong></div>
			</div>
			<h3 class="bl-sources-title"><?php esc_html_e( 'Active findings by source', 'barrierlens' ); ?> <small>(<span id="bl-loaded-count"><?php echo esc_html( (string) count( $issues ) ); ?></span> <?php esc_html_e( 'results loaded', 'barrierlens' ); ?>)</small></h3>
			<dl class="bl-sources">
				<?php
				$labels = array(
					'content'   => __( 'Content', 'barrierlens' ),
					'theme'     => __( 'Theme', 'barrierlens' ),
					'plugin'    => __( 'Plugin', 'barrierlens' ),
					'pdf_media' => __( 'PDF Media', 'barrierlens' ),
				);
				foreach ( $labels as $bucket => $label ) :
					?>
					<div><dt><?php echo esc_html( $label ); ?></dt><dd data-bl-source="<?php echo esc_attr( $bucket ); ?>"><?php echo esc_html( (string) $buckets[ $bucket ] ); ?></dd></div>
				<?php endforeach; ?>
			</dl>
		</section>

		<section class="bl-card">
			<h2><?php esc_html_e( 'Latest Scan Findings', 'barrierlens' ); ?></h2>
			<div class="bl-controls">
				<label for="bl-filter-bucket"><?php esc_html_e( 'Bucket:', 'barrierlens' ); ?></label>
				<select id="bl-filter-bucket">
					<option value=""><?php esc_html_e( 'All', 'barrierlens' ); ?></option>
					<option value="content"><?php esc_html_e( 'Content', 'barrierlens' ); ?></option>
					<option value="theme"><?php esc_html_e( 'Theme', 'barrierlens' ); ?></option>
					<option value="plugin"><?php esc_html_e( 'Plugin', 'barrierlens' ); ?></option>
					<option value="pdf_media"><?php esc_html_e( 'PDF Media', 'barrierlens' ); ?></option>
				</select>
				<label for="bl-filter-impact"><?php esc_html_e( 'Severity:', 'barrierlens' ); ?></label>
				<select id="bl-filter-impact">
					<option value=""><?php esc_html_e( 'All', 'barrierlens' ); ?></option>
					<option value="critical"><?php esc_html_e( 'Critical', 'barrierlens' ); ?></option>
					<option value="serious"><?php esc_html_e( 'Serious', 'barrierlens' ); ?></option>
					<option value="moderate"><?php esc_html_e( 'Moderate', 'barrierlens' ); ?></option>
					<option value="minor"><?php esc_html_e( 'Minor', 'barrierlens' ); ?></option>
				</select>
			</div>

			<div class="bl-table-scroll" tabindex="0">
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Severity', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'WCAG / Rule', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'Attribution', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'URL & Selector', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'Finding & Remediation', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'barrierlens' ); ?></th>
						</tr>
					</thead>
					<tbody id="bl-issues-tbody">
						<?php if ( empty( $issues ) ) : ?>
							<tr><td colspan="6"><?php esc_html_e( 'No scan results yet. Click "Audit Single Page" above to start locally.', 'barrierlens' ); ?></td></tr>
						<?php else : ?>
							<?php foreach ( $issues as $row ) : ?>
								<tr>
									<td>
										<span class="bl-badge bl-badge-<?php echo esc_attr( (string) $row['impact'] ); ?>"><?php echo esc_html( strtoupper( (string) $row['impact'] ) ); ?></span>
										<?php if ( ! empty( $row['is_ignored'] ) ) : ?>
											<span class="bl-badge bl-badge-ignored"><?php esc_html_e( 'IGNORED', 'barrierlens' ); ?></span>
										<?php endif; ?>
									</td>
									<td><strong><?php echo esc_html( (string) $row['wcag_sc'] ); ?></strong><br /><code><?php echo esc_html( (string) $row['rule_id'] ); ?></code></td>
									<td><?php echo esc_html( (string) $row['bucket'] . ' — ' . (string) $row['source_name'] ); ?></td>
									<td><div class="bl-cell-url"><?php echo esc_html( (string) $row['page_url'] ); ?></div><code><?php echo esc_html( (string) $row['selector'] ); ?></code></td>
									<td><?php echo esc_html( (string) $row['message'] ); ?><div class="bl-cell-fix"><?php echo esc_html( 'Fix: ' . (string) $row['help_text'] ); ?></div></td>
									<td>
										<?php if ( BarrierLens_License::can_use( 'ignore_ledger' ) && empty( $row['is_ignored'] ) ) : ?>
											<button type="button" class="button button-small bl-ignore-btn"
												data-fingerprint="<?php echo esc_attr( (string) $row['fingerprint'] ); ?>"
												data-rule="<?php echo esc_attr( (string) $row['rule_id'] ); ?>"
												data-url="<?php echo esc_attr( (string) $row['page_url'] ); ?>"
												data-selector="<?php echo esc_attr( (string) $row['selector'] ); ?>"
												data-scan-id="<?php echo esc_attr( (string) $row['scan_id'] ); ?>"><?php esc_html_e( 'Ignore', 'barrierlens' ); ?></button>
										<?php endif; ?>
										<?php if ( BarrierLens_License::can_use( 'vendor_bug_draft' ) ) : ?>
											<button type="button" class="button button-small bl-bug-draft-btn" data-issue-id="<?php echo esc_attr( (string) $row['id'] ); ?>"><?php esc_html_e( 'Bug Draft', 'barrierlens' ); ?></button>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>
			</div>
		</section>

		<div id="bl-draft-modal" class="bl-modal" hidden role="dialog" aria-modal="true" aria-labelledby="bl-draft-title">
			<div class="bl-modal-inner">
				<h2 id="bl-draft-title"><?php esc_html_e( 'Vendor Accessibility Bug Draft (Markdown)', 'barrierlens' ); ?></h2>
				<textarea id="bl-draft-textarea" aria-labelledby="bl-draft-title" readonly></textarea>
				<div class="bl-controls">
					<button type="button" class="button button-primary" id="bl-copy-draft-btn" aria-live="polite"><?php esc_html_e( 'Copy Markdown', 'barrierlens' ); ?></button>
					<button type="button" class="button" id="bl-close-draft-btn"><?php esc_html_e( 'Close', 'barrierlens' ); ?></button>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Tab 2: Pure-PHP Media Library PDF/UA Inspector.
	 */
	private static function render_tab_pdfua() {
		$pdfs    = BarrierLens_DB::get_pdf_audits( array( 'limit' => 200 ) );
		$summary = BarrierLens_DB::get_pdf_summary();
		$unlim   = BarrierLens_License::can_use( 'unlimited_pdfua' );
		?>
		<section class="bl-card">
			<h2><?php esc_html_e( 'Media Library · PDF/UA inspector', 'barrierlens' ); ?></h2>
			<p class="barrierlens-muted"><?php esc_html_e( 'Check structure tags, language, title and PDF/UA metadata locally. Review image-only and encrypted files manually.', 'barrierlens' ); ?></p>

			<div class="bl-controls">
				<button type="button" class="button button-primary" id="bl-pdf-scan-btn"><?php esc_html_e( 'Scan Media Library PDFs', 'barrierlens' ); ?></button>
				<span class="barrierlens-muted">
					<?php echo $unlim ? esc_html__( 'Unlimited PDF inspection active.', 'barrierlens' ) : esc_html__( 'Free tier inspects the first 10 PDFs. Upgrade to Solo for unlimited inspection.', 'barrierlens' ); ?>
				</span>
			</div>
			<div id="bl-pdf-status" class="bl-status-line" role="status" aria-live="polite"></div>

			<div class="bl-kpi-grid">
				<div class="bl-kpi"><span><?php esc_html_e( 'Inspected', 'barrierlens' ); ?></span><strong><?php echo esc_html( (string) $summary['total'] ); ?></strong></div>
				<div class="bl-kpi"><span><?php esc_html_e( 'Pass', 'barrierlens' ); ?></span><strong><?php echo esc_html( (string) $summary['pass'] ); ?></strong></div>
				<div class="bl-kpi is-ser"><span><?php esc_html_e( 'Warn / Fail', 'barrierlens' ); ?></span><strong><?php echo esc_html( (string) ( $summary['warn'] + $summary['fail'] ) ); ?></strong></div>
				<div class="bl-kpi is-crit"><span><?php esc_html_e( 'Image-Only Scans', 'barrierlens' ); ?></span><strong><?php echo esc_html( (string) $summary['scanned'] ); ?></strong></div>
			</div>

			<div class="bl-table-scroll" tabindex="0">
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'File', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'Status', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'StructTree', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'Marked', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'Lang', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'Title', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'pdfuaid', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'Issues', 'barrierlens' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $pdfs ) ) : ?>
							<tr><td colspan="8"><?php esc_html_e( 'No PDFs inspected yet.', 'barrierlens' ); ?></td></tr>
						<?php else : ?>
							<?php foreach ( $pdfs as $pdf ) : ?>
								<?php
								$iss_list = json_decode( (string) $pdf['issues_json'], true );
								$iss_msgs = array();
								if ( is_array( $iss_list ) ) {
									foreach ( $iss_list as $it ) {
										if ( isset( $it['rule_id'] ) ) {
											$iss_msgs[] = $it['rule_id'];
										}
									}
								}
								?>
								<tr>
									<td><?php echo esc_html( (string) $pdf['file_name'] ); ?></td>
									<td><span class="bl-badge bl-badge-<?php echo esc_attr( (string) $pdf['status'] ); ?>"><?php echo esc_html( strtoupper( (string) $pdf['status'] ) ); ?></span></td>
									<td><?php echo ! empty( $pdf['has_struct_tree'] ) ? 'Yes' : 'No'; ?></td>
									<td><?php echo ! empty( $pdf['is_marked'] ) ? 'Yes' : 'No'; ?></td>
									<td><?php echo ! empty( $pdf['has_lang'] ) ? esc_html( (string) $pdf['lang_value'] ) : 'No'; ?></td>
									<td><?php echo ! empty( $pdf['has_title'] ) ? esc_html( (string) $pdf['title_value'] ) : 'No'; ?></td>
									<td><?php echo ! empty( $pdf['has_pdfua_id'] ) ? 'Yes' : 'No'; ?></td>
									<td><code><?php echo esc_html( implode( ', ', $iss_msgs ) ); ?></code></td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>
			</div>
		</section>
		<?php
	}

	/**
	 * Tab 3: 6-Language Living Accessibility Statement & Barrier Feedback Inbox.
	 */
	private static function render_tab_statement() {
		$s         = BarrierLens_Statement::get_settings();
		$is_paid   = BarrierLens_License::can_use( 'multilang_statements' );
		$feedback  = BarrierLens_DB::get_feedback_items( 100 );
		?>
		<section class="bl-card">
			<h2><?php esc_html_e( 'Accessibility statement · EAA / BFSG / RGAA', 'barrierlens' ); ?></h2>
			<p class="barrierlens-muted"><?php esc_html_e( 'Shortcodes: [barrierlens_statement] and [barrierlens_feedback] (Solo+). Full conformance wording is never output unless manual sign-off is explicitly confirmed with reviewer name and date.', 'barrierlens' ); ?></p>

			<div class="bl-controls">
				<label for="bl-stmt-page-status"><?php esc_html_e( 'New Page Status:', 'barrierlens' ); ?></label>
				<select id="bl-stmt-page-status">
					<option value="draft"><?php esc_html_e( 'Draft', 'barrierlens' ); ?></option>
					<option value="publish"><?php esc_html_e( 'Publish Immediately', 'barrierlens' ); ?></option>
				</select>
				<button type="button" class="button button-secondary" id="bl-create-stmt-page-btn"><?php esc_html_e( 'Create Statement Page', 'barrierlens' ); ?></button>
				<?php if ( ! empty( $s['statement_page_id'] ) ) : ?>
					<a class="button" href="<?php echo esc_url( (string) get_edit_post_link( (int) $s['statement_page_id'], 'raw' ) ); ?>"><?php esc_html_e( 'Edit Current Page', 'barrierlens' ); ?></a>
				<?php endif; ?>
			</div>
			<div id="bl-stmt-status" class="bl-status-line" role="status" aria-live="polite"></div>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="barrierlens_save_statement" />
				<?php wp_nonce_field( 'barrierlens_save_statement' ); ?>
				<table class="bl-form-grid">
					<tr>
						<th><label for="bl-st-lang"><?php esc_html_e( 'Statement Language', 'barrierlens' ); ?></label></th>
						<td>
							<select id="bl-st-lang" name="language">
								<?php foreach ( BarrierLens_Statement::LANGUAGES as $code => $lbl ) : ?>
									<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $s['language'], $code ); ?> <?php disabled( ! $is_paid && 'en' !== $code ); ?>>
										<?php echo esc_html( $lbl . ( ( ! $is_paid && 'en' !== $code ) ? ' (Solo+)' : '' ) ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr><th><label for="bl-st-org"><?php esc_html_e( 'Organization Name', 'barrierlens' ); ?></label></th><td><input class="regular-text" id="bl-st-org" name="organization_name" type="text" value="<?php echo esc_attr( (string) $s['organization_name'] ); ?>" /></td></tr>
					<tr><th><label for="bl-st-url"><?php esc_html_e( 'Website URL', 'barrierlens' ); ?></label></th><td><input class="regular-text" id="bl-st-url" name="site_url" type="url" value="<?php echo esc_attr( (string) $s['site_url'] ); ?>" /></td></tr>
					<tr><th><label for="bl-st-email"><?php esc_html_e( 'Contact Email', 'barrierlens' ); ?></label></th><td><input class="regular-text" id="bl-st-email" name="contact_email" type="email" value="<?php echo esc_attr( (string) $s['contact_email'] ); ?>" /></td></tr>
					<tr><th><label for="bl-st-phone"><?php esc_html_e( 'Phone (optional)', 'barrierlens' ); ?></label></th><td><input class="regular-text" id="bl-st-phone" name="contact_phone" type="text" value="<?php echo esc_attr( (string) $s['contact_phone'] ); ?>" /></td></tr>
					<tr><th><label for="bl-st-addr"><?php esc_html_e( 'Postal Address (optional)', 'barrierlens' ); ?></label></th><td><input class="large-text" id="bl-st-addr" name="contact_address" type="text" value="<?php echo esc_attr( (string) $s['contact_address'] ); ?>" /></td></tr>
					<tr>
						<th><label for="bl-st-conf"><?php esc_html_e( 'Conformance Level', 'barrierlens' ); ?></label></th>
						<td>
							<select id="bl-st-conf" name="conformance_level">
								<option value="not_evaluated" <?php selected( $s['conformance_level'], 'not_evaluated' ); ?>><?php esc_html_e( 'Assessment in progress (default)', 'barrierlens' ); ?></option>
								<option value="partially_conformant" <?php selected( $s['conformance_level'], 'partially_conformant' ); ?>><?php esc_html_e( 'Partially conformant', 'barrierlens' ); ?></option>
								<option value="non_conformant" <?php selected( $s['conformance_level'], 'non_conformant' ); ?>><?php esc_html_e( 'Non-conformant', 'barrierlens' ); ?></option>
								<option value="conformant_manual_verified" <?php selected( $s['conformance_level'], 'conformant_manual_verified' ); ?>><?php esc_html_e( 'Substantially conformant (requires manual sign-off below)', 'barrierlens' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Manual Sign-Off Gate', 'barrierlens' ); ?></th>
						<td>
							<label><input type="checkbox" name="manual_signoff_confirmed" value="1" <?php checked( ! empty( $s['manual_signoff_confirmed'] ) ); ?> /> <?php esc_html_e( 'I confirm manual keyboard & screen-reader testing was completed.', 'barrierlens' ); ?></label><br />
							<input type="text" name="manual_signoff_reviewer" placeholder="<?php esc_attr_e( 'Reviewer name', 'barrierlens' ); ?>" value="<?php echo esc_attr( (string) $s['manual_signoff_reviewer'] ); ?>" />
							<input type="date" name="manual_signoff_date" value="<?php echo esc_attr( (string) $s['manual_signoff_date'] ); ?>" />
						</td>
					</tr>
					<tr><th><label for="bl-st-lim"><?php esc_html_e( 'Known Limitations', 'barrierlens' ); ?></label></th><td><textarea class="large-text" rows="3" id="bl-st-lim" name="custom_known_limitations"><?php echo esc_textarea( (string) $s['custom_known_limitations'] ); ?></textarea></td></tr>
					<tr><th><label for="bl-st-burden"><?php esc_html_e( 'Disproportionate Burden', 'barrierlens' ); ?></label></th><td><textarea class="large-text" rows="2" id="bl-st-burden" name="disproportionate_burden"><?php echo esc_textarea( (string) $s['disproportionate_burden'] ); ?></textarea></td></tr>
					<tr><th><?php esc_html_e( 'Live Open Barriers', 'barrierlens' ); ?></th><td><label><input type="checkbox" name="include_live_barriers" value="1" <?php checked( ! empty( $s['include_live_barriers'] ) ); ?> <?php disabled( ! $is_paid ); ?> /> <?php esc_html_e( 'Include latest automated open barriers automatically (Solo+)', 'barrierlens' ); ?></label></td></tr>
					<tr><th><?php esc_html_e( 'Auto-Detect Language', 'barrierlens' ); ?></th><td><label><input type="checkbox" name="auto_detect_language" value="1" <?php checked( ! empty( $s['auto_detect_language'] ) ); ?> <?php disabled( ! $is_paid ); ?> /> <?php esc_html_e( 'Auto-match Polylang / WPML / TranslatePress / WP locale on [barrierlens_statement] (also supported via lang="auto"; Solo+)', 'barrierlens' ); ?></label></td></tr>
					<tr><th><label for="bl-st-de1"><?php esc_html_e( 'DE: Marktüberwachungsstelle (BFSG)', 'barrierlens' ); ?></label></th><td><textarea class="large-text" rows="2" id="bl-st-de1" name="de_market_surveillance"><?php echo esc_textarea( (string) $s['de_market_surveillance'] ); ?></textarea></td></tr>
					<tr><th><label for="bl-st-de2"><?php esc_html_e( 'DE: Schlichtungsstelle BGG', 'barrierlens' ); ?></label></th><td><textarea class="large-text" rows="2" id="bl-st-de2" name="de_conciliation_body"><?php echo esc_textarea( (string) $s['de_conciliation_body'] ); ?></textarea></td></tr>
					<tr><th><label for="bl-st-fr1"><?php esc_html_e( 'FR: Défenseur des droits', 'barrierlens' ); ?></label></th><td><textarea class="large-text" rows="2" id="bl-st-fr1" name="fr_defenseur_des_droits"><?php echo esc_textarea( (string) $s['fr_defenseur_des_droits'] ); ?></textarea></td></tr>
					<tr><th><label for="bl-st-fr2"><?php esc_html_e( 'FR: Schéma pluriannuel URL', 'barrierlens' ); ?></label></th><td><input class="regular-text" id="bl-st-fr2" name="fr_multiyear_plan_url" type="url" value="<?php echo esc_attr( (string) $s['fr_multiyear_plan_url'] ); ?>" /></td></tr>
					<tr><th><label for="bl-st-es"><?php esc_html_e( 'ES: Enforcement Body', 'barrierlens' ); ?></label></th><td><textarea class="large-text" rows="2" id="bl-st-es" name="es_enforcement_body"><?php echo esc_textarea( (string) $s['es_enforcement_body'] ); ?></textarea></td></tr>
					<tr><th><label for="bl-st-nl"><?php esc_html_e( 'NL: Enforcement Body', 'barrierlens' ); ?></label></th><td><textarea class="large-text" rows="2" id="bl-st-nl" name="nl_enforcement_body"><?php echo esc_textarea( (string) $s['nl_enforcement_body'] ); ?></textarea></td></tr>
					<tr><th><label for="bl-st-it"><?php esc_html_e( 'IT: Enforcement Body', 'barrierlens' ); ?></label></th><td><textarea class="large-text" rows="2" id="bl-st-it" name="it_enforcement_body"><?php echo esc_textarea( (string) $s['it_enforcement_body'] ); ?></textarea></td></tr>
				</table>
				<?php submit_button( __( 'Save Statement Settings', 'barrierlens' ) ); ?>
			</form>
		</section>

		<section class="bl-card">
			<h3><?php esc_html_e( 'Live Statement Preview', 'barrierlens' ); ?></h3>
			<div class="bl-stmt-preview"><?php echo wp_kses_post( BarrierLens_Statement::render() ); ?></div>
		</section>

		<section class="bl-card">
			<h3><?php esc_html_e( 'Barrier Feedback Inbox ([barrierlens_feedback], Solo+)', 'barrierlens' ); ?></h3>
			<div class="bl-table-scroll" tabindex="0">
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Date', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'URL', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'Reporter / AT', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'Description', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'Status', 'barrierlens' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $feedback ) ) : ?>
							<tr><td colspan="5"><?php esc_html_e( 'No visitor barrier reports received yet.', 'barrierlens' ); ?></td></tr>
						<?php else : ?>
							<?php foreach ( $feedback as $fb ) : ?>
								<tr>
									<td><?php echo esc_html( (string) $fb['created_at'] ); ?></td>
									<td class="bl-cell-url"><?php echo esc_html( (string) $fb['page_url'] ); ?></td>
									<td><?php echo esc_html( (string) $fb['reporter_name'] . ' ' . (string) $fb['reporter_email'] ); ?><br /><em><?php echo esc_html( (string) $fb['assistive_tech'] ); ?></em></td>
									<td><?php echo esc_html( (string) $fb['description'] ); ?></td>
									<td>
										<select class="bl-feedback-status-select" data-id="<?php echo esc_attr( (string) $fb['id'] ); ?>">
											<option value="open" <?php selected( $fb['status'], 'open' ); ?>><?php esc_html_e( 'Open', 'barrierlens' ); ?></option>
											<option value="in_progress" <?php selected( $fb['status'], 'in_progress' ); ?>><?php esc_html_e( 'In Progress', 'barrierlens' ); ?></option>
											<option value="resolved" <?php selected( $fb['status'], 'resolved' ); ?>><?php esc_html_e( 'Resolved', 'barrierlens' ); ?></option>
										</select>
									</td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>
			</div>
		</section>
		<?php
	}

	/**
	 * Tab 4: Reports, Trends, Ignore Ledger & Agency White-Label.
	 */
	private static function render_tab_reports() {
		$branding    = BarrierLens_Reports::get_branding();
		$ignores     = BarrierLens_DB::get_ignores();
		$can_csv     = BarrierLens_License::can_use( 'csv_export' );
		$can_pdf     = BarrierLens_License::can_use( 'branded_pdf_report' );
		$can_trends  = BarrierLens_License::can_use( 'trend_charts' );
		$can_wl      = BarrierLens_License::can_use( 'white_label' );
		$days        = ( isset( $_GET['days'] ) && 90 === (int) $_GET['days'] ) ? 90 : 30; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$csv_url     = wp_nonce_url( admin_url( 'admin-post.php?action=barrierlens_export_csv' ), 'barrierlens_export_csv' );
		$xlsx_url    = wp_nonce_url( admin_url( 'admin-post.php?action=barrierlens_export_xlsx' ), 'barrierlens_export_xlsx' );
		$can_xlsx    = BarrierLens_License::can_use( 'xlsx_export' );
		$print_url   = wp_nonce_url( admin_url( 'admin-post.php?action=barrierlens_print_report' ), 'barrierlens_print_report' );
		?>
		<section class="bl-card">
			<h2><?php esc_html_e( 'Exports & Client Deliverables', 'barrierlens' ); ?></h2>
			<div class="bl-controls">
				<?php if ( $can_csv ) : ?>
					<a class="button button-secondary" href="<?php echo esc_url( $csv_url ); ?>"><?php esc_html_e( 'Export Issues CSV (Formula-Safe)', 'barrierlens' ); ?></a>
				<?php else : ?>
					<span class="bl-lock-note"><?php esc_html_e( 'CSV Export requires Solo+.', 'barrierlens' ); ?></span>
				<?php endif; ?>

				<?php if ( $can_xlsx ) : ?>
					<a class="button button-secondary" href="<?php echo esc_url( $xlsx_url ); ?>"><?php esc_html_e( 'Export Excel (.xlsx)', 'barrierlens' ); ?></a>
				<?php endif; ?>

				<?php if ( $can_pdf ) : ?>
					<a class="button button-primary" target="_blank" rel="noopener noreferrer" href="<?php echo esc_url( $print_url ); ?>"><?php esc_html_e( 'Open Branded Print PDF Report', 'barrierlens' ); ?></a>
				<?php else : ?>
					<span class="bl-lock-note"><?php esc_html_e( 'Branded Print PDF Report requires Studio+.', 'barrierlens' ); ?></span>
				<?php endif; ?>
			</div>
		</section>

		<section class="bl-card">
			<h2><?php esc_html_e( 'Audit History Trends (Studio+)', 'barrierlens' ); ?></h2>
			<?php if ( $can_trends ) : ?>
				<div class="bl-controls">
					<a class="button <?php echo 30 === $days ? 'button-primary' : ''; ?>" href="<?php echo esc_url( add_query_arg( array( 'page' => 'barrierlens', 'tab' => 'reports', 'days' => 30 ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( '30 Days', 'barrierlens' ); ?></a>
					<a class="button <?php echo 90 === $days ? 'button-primary' : ''; ?>" href="<?php echo esc_url( add_query_arg( array( 'page' => 'barrierlens', 'tab' => 'reports', 'days' => 90 ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( '90 Days', 'barrierlens' ); ?></a>
				</div>
				<?php echo wp_kses( BarrierLens_Reports::render_trend_svg( $days ), BarrierLens_Reports::svg_allowed_html() ); ?>
			<?php else : ?>
				<p class="bl-lock-note"><?php esc_html_e( '30/90-day SVG trend charts require a Studio or Agency license.', 'barrierlens' ); ?></p>
			<?php endif; ?>
		</section>

		<section class="bl-card">
			<h2><?php esc_html_e( 'Report Branding & Agency White-Label', 'barrierlens' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="barrierlens_save_branding" />
				<?php wp_nonce_field( 'barrierlens_save_branding' ); ?>
				<table class="bl-form-grid">
					<tr><th><label for="bl-br-name"><?php esc_html_e( 'Company / Agency Name', 'barrierlens' ); ?></label></th><td><input class="regular-text" id="bl-br-name" name="company_name" type="text" value="<?php echo esc_attr( (string) $branding['company_name'] ); ?>" /></td></tr>
					<tr><th><label for="bl-br-logo"><?php esc_html_e( 'Logo URL (local recommended)', 'barrierlens' ); ?></label></th><td><input class="regular-text" id="bl-br-logo" name="logo_url" type="url" value="<?php echo esc_attr( (string) $branding['logo_url'] ); ?>" /></td></tr>
					<tr><th><label for="bl-br-color"><?php esc_html_e( 'Accent Color', 'barrierlens' ); ?></label></th><td><input id="bl-br-color" name="accent_color" type="color" value="<?php echo esc_attr( (string) $branding['accent_color'] ); ?>" /></td></tr>
					<tr><th><label for="bl-br-sum"><?php esc_html_e( 'Executive Summary', 'barrierlens' ); ?></label></th><td><textarea class="large-text" rows="3" id="bl-br-sum" name="executive_summary"><?php echo esc_textarea( (string) $branding['executive_summary'] ); ?></textarea></td></tr>
					<tr><th><?php esc_html_e( 'Pure White-Label Mode (Agency)', 'barrierlens' ); ?></th><td><label><input type="checkbox" name="white_label" value="1" <?php checked( ! empty( $branding['white_label'] ) ); ?> <?php disabled( ! $can_wl ); ?> /> <?php esc_html_e( 'Remove all BarrierLens branding and links from admin headers and PDF exports.', 'barrierlens' ); ?></label></td></tr>
				</table>
				<?php submit_button( __( 'Save Branding Settings', 'barrierlens' ) ); ?>
			</form>
		</section>

		<section class="bl-card">
			<h2><?php esc_html_e( 'Ignore Ledger Audit Trail (Solo+)', 'barrierlens' ); ?></h2>
			<div class="bl-table-scroll" tabindex="0">
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Rule', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'URL / Selector', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'Reason', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'Ignored At (UTC)', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'Action', 'barrierlens' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $ignores ) ) : ?>
							<tr><td colspan="5"><?php esc_html_e( 'No ignored findings recorded.', 'barrierlens' ); ?></td></tr>
						<?php else : ?>
							<?php foreach ( $ignores as $ign ) : ?>
								<tr>
									<td><code><?php echo esc_html( (string) $ign['rule_id'] ); ?></code></td>
									<td><div class="bl-cell-url"><?php echo esc_html( (string) $ign['page_url'] ); ?></div><code><?php echo esc_html( (string) $ign['selector'] ); ?></code></td>
									<td><?php echo esc_html( (string) $ign['reason'] ); ?></td>
									<td><?php echo esc_html( (string) $ign['ignored_at'] ); ?></td>
									<td><button type="button" class="button button-small bl-remove-ignore-btn" data-ignore-id="<?php echo esc_attr( (string) $ign['id'] ); ?>"><?php esc_html_e( 'Restore', 'barrierlens' ); ?></button></td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>
			</div>
		</section>
		<?php
	}

	/**
	 * Tab 5: Automation, Weekly Static Digest & Uninstall Toggle.
	 */
	private static function render_tab_automation() {
		$settings   = get_option( 'barrierlens_settings', array() );
		$settings   = is_array( $settings ) ? $settings : array();
		$email       = isset( $settings['digest_email'] ) ? $settings['digest_email'] : get_option( 'admin_email' );
		$max_pages   = isset( $settings['digest_max_pages'] ) ? (int) $settings['digest_max_pages'] : 25;
		$block_crit  = ! empty( $settings['block_publish_on_critical'] );
		$keep_data   = ! empty( $settings['keep_data_on_uninstall'] );
		$next_cron  = wp_next_scheduled( BarrierLens_Cron_Digest::HOOK );
		$can_digest = BarrierLens_License::can_use( 'weekly_digest' );
		?>
		<section class="bl-card">
			<h2><?php esc_html_e( 'Weekly Static HTML Regression Digest (Solo+)', 'barrierlens' ); ?></h2>
			<p class="barrierlens-muted"><?php echo esc_html( BarrierLens_Static_Scanner::DISCLAIMER_LABEL . '. Checks missing alt, empty links/buttons, missing labels, skipped headings, iframe titles, and <html lang> via WP-Cron.' ); ?></p>
			<p><strong><?php esc_html_e( 'Next scheduled run:', 'barrierlens' ); ?></strong> <?php echo esc_html( $next_cron ? gmdate( 'Y-m-d H:i', (int) $next_cron ) . ' UTC' : __( 'Not scheduled', 'barrierlens' ) ); ?></p>

			<?php if ( $can_digest ) : ?>
				<button type="button" class="button button-secondary" id="bl-run-static-btn"><?php esc_html_e( 'Run Static Check & Send Digest Now', 'barrierlens' ); ?></button>
				<div id="bl-digest-status" class="bl-status-line" role="status" aria-live="polite"></div>
			<?php else : ?>
				<p class="bl-lock-note"><?php esc_html_e( 'Weekly WP-Cron static HTML regression digests require a Solo, Studio, or Agency license.', 'barrierlens' ); ?></p>
			<?php endif; ?>
		</section>

		<section class="bl-card">
			<h2><?php esc_html_e( 'Digest & Uninstall Data Settings', 'barrierlens' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="barrierlens_save_settings" />
				<?php wp_nonce_field( 'barrierlens_save_settings' ); ?>
				<table class="bl-form-grid">
					<tr><th><label for="bl-dig-email"><?php esc_html_e( 'Digest Recipient Email', 'barrierlens' ); ?></label></th><td><input class="regular-text" id="bl-dig-email" name="digest_email" type="email" value="<?php echo esc_attr( (string) $email ); ?>" /></td></tr>
					<tr><th><label for="bl-dig-max"><?php esc_html_e( 'Max Pages per Weekly Check', 'barrierlens' ); ?></label></th><td><input class="small-text" id="bl-dig-max" name="digest_max_pages" type="number" min="1" max="50" value="<?php echo esc_attr( (string) $max_pages ); ?>" /></td></tr>
					<tr>
						<th><?php esc_html_e( 'Critical Publish-Block Gate', 'barrierlens' ); ?></th>
						<td>
							<label><input type="checkbox" name="block_publish_on_critical" value="1" <?php checked( $block_crit ); ?> /> <?php esc_html_e( 'Lock post publishing in Gutenberg/Classic Editor when critical pre-publish errors exist (administrators can override).', 'barrierlens' ); ?></label>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Data Cleanup on Uninstall', 'barrierlens' ); ?></th>
						<td>
							<label><input type="checkbox" name="keep_data_on_uninstall" value="1" <?php checked( $keep_data ); ?> /> <?php esc_html_e( 'Keep BarrierLens tables and settings when deleting the plugin (OFF by default — uninstall cleanly wipes all tables, options, transients, and cron hooks).', 'barrierlens' ); ?></label>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save Automation Settings', 'barrierlens' ) ); ?>
			</form>
		</section>
		<?php
	}

	/**
	 * Tab 6: Creem License & Support.
	 */
	private static function render_tab_license() {
		$state  = BarrierLens_License::get_state();
		$masked = BarrierLens_License::get_masked_key();
		?>
		<section class="bl-card">
			<h2><?php esc_html_e( 'License Activation', 'barrierlens' ); ?></h2>
			<p class="barrierlens-muted"><?php esc_html_e( 'Only license activation/revalidation contacts https://barrierlens.xianyuhouse.site/api/validate-license (daily cache with 7-day offline grace window). Zero page content or visitor data is ever transmitted.', 'barrierlens' ); ?></p>

			<p>
				<strong><?php esc_html_e( 'Current Tier:', 'barrierlens' ); ?></strong> <?php echo esc_html( strtoupper( (string) $state['tier'] ) ); ?> |
				<strong><?php esc_html_e( 'Status:', 'barrierlens' ); ?></strong> <?php echo esc_html( (string) $state['status'] ); ?>
				<?php if ( '' !== $masked ) : ?>
					| <strong><?php esc_html_e( 'Key:', 'barrierlens' ); ?></strong> <code><?php echo esc_html( $masked ); ?></code>
				<?php endif; ?>
			</p>

			<div class="bl-controls">
				<label for="bl-license-key-input" class="screen-reader-text"><?php esc_html_e( 'License Key', 'barrierlens' ); ?></label>
				<input type="text" id="bl-license-key-input" placeholder="<?php esc_attr_e( 'Enter Creem license key', 'barrierlens' ); ?>" />
				<button type="button" class="button button-primary" id="bl-license-activate-btn"><?php esc_html_e( 'Activate License', 'barrierlens' ); ?></button>
				<?php if ( '' !== $masked ) : ?>
					<button type="button" class="button" id="bl-license-revalidate-btn"><?php esc_html_e( 'Revalidate Now', 'barrierlens' ); ?></button>
					<button type="button" class="button" id="bl-license-deactivate-btn"><?php esc_html_e( 'Deactivate', 'barrierlens' ); ?></button>
				<?php endif; ?>
			</div>
			<div id="bl-license-status" class="bl-status-line" role="status" aria-live="polite"></div>

			<table class="widefat striped" style="margin-top:16px;">
				<thead><tr><th><?php esc_html_e( 'Plan', 'barrierlens' ); ?></th><th><?php esc_html_e( 'Price', 'barrierlens' ); ?></th><th><?php esc_html_e( 'Key Capabilities', 'barrierlens' ); ?></th></tr></thead>
				<tbody>
					<tr><td><strong>Free</strong></td><td>$0</td><td><?php esc_html_e( 'Unlimited local single-page WCAG 2.2 audits, 4-bucket attribution, first 10 PDF/UA checks, basic EN statement, pre-publish check, admin highlighter.', 'barrierlens' ); ?></td></tr>
					<tr><td><strong>Solo</strong></td><td>$59/yr · 1 site</td><td><?php esc_html_e( 'Resumable whole-site crawl, unlimited PDF/UA checks, 6-language EU EAA/BFSG/RGAA statements + [barrierlens_feedback], Ignore Ledger, CSV export, weekly digest.', 'barrierlens' ); ?></td></tr>
					<tr><td><strong>Studio</strong></td><td>$149/yr · 5 sites</td><td><?php esc_html_e( 'Everything in Solo + branded print-CSS PDF audit report + manual sign-off page, 30/90-day SVG trends, vendor bug report draft generator.', 'barrierlens' ); ?></td></tr>
					<tr><td><strong>Agency</strong></td><td>$299/yr · 25 sites</td><td><?php esc_html_e( 'Everything in Studio + 100% white-label mode (removes BarrierLens branding/links), WP Multisite network summary export.', 'barrierlens' ); ?></td></tr>
				</tbody>
			</table>
		</section>

		<section class="bl-card">
			<h2><?php esc_html_e( 'Support & Bug Reports', 'barrierlens' ); ?></h2>
			<ul>
				<li><a href="https://github.com/luorenyu/barrierlens-for-wordpress/issues" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'GitHub Issue Tracker', 'barrierlens' ); ?></a></li>
				<li><a href="mailto:xianyuhouse@gmail.com">xianyuhouse@gmail.com</a></li>
			</ul>
		</section>
		<?php
	}

	/**
	 * Tab: 8 Opt-In Safe Automated Theme Fixes (100% Free).
	 */
	private static function render_tab_safe_fixes() {
		$defs     = BarrierLens_Safe_Fixes::get_definitions();
		$settings = BarrierLens_Safe_Fixes::get_settings();
		$enabled  = 0;
		foreach ( $settings as $val ) {
			if ( $val ) {
				++$enabled;
			}
		}
		?>
		<section class="bl-card">
			<h2><?php esc_html_e( 'Safe Automated Theme Fixes (Opt-In · 100% Free)', 'barrierlens' ); ?></h2>
			<p class="barrierlens-muted"><?php esc_html_e( 'All 8 fixes default to OFF. When all are disabled, BarrierLens injects zero frontend CSS, JS, or DOM nodes. No floating toolbar or overlay widget is ever loaded.', 'barrierlens' ); ?></p>

			<div class="bl-kpi-grid">
				<div class="bl-kpi"><span><?php esc_html_e( 'Active Fixes', 'barrierlens' ); ?></span><strong><?php echo esc_html( $enabled . '/8' ); ?></strong></div>
				<div class="bl-kpi"><span><?php esc_html_e( 'Default Injection', 'barrierlens' ); ?></span><strong><?php echo esc_html( 0 === $enabled ? __( 'Zero', 'barrierlens' ) : __( 'Opt-In', 'barrierlens' ) ); ?></strong></div>
			</div>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="barrierlens_save_safe_fixes" />
				<?php wp_nonce_field( 'barrierlens_save_safe_fixes' ); ?>
				<table class="bl-form-grid">
					<?php foreach ( $defs as $key => $meta ) : ?>
						<tr>
							<th><label for="bl-fix-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $meta['label'] ); ?></label></th>
							<td>
								<label>
									<input type="checkbox" id="bl-fix-<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $key ); ?>" value="1" <?php checked( ! empty( $settings[ $key ] ) ); ?> />
									<?php echo esc_html( $meta['desc'] ); ?>
								</label>
							</td>
						</tr>
					<?php endforeach; ?>
				</table>
				<?php submit_button( __( 'Save Safe Fixes', 'barrierlens' ) ); ?>
			</form>
		</section>
		<?php
	}

	/**
	 * Tab: Centralized Media Library Bulk Alt-Text Editor.
	 */
	private static function render_tab_alt_text() {
		$can_bulk = BarrierLens_License::can_use( 'bulk_alt_editor' );
		?>
		<section class="bl-card">
			<h2><?php esc_html_e( 'Media Library Alt-Text Editor', 'barrierlens' ); ?></h2>
			<p class="barrierlens-muted"><?php esc_html_e( 'Single-row edits are Free. Solo+ unlocks bulk save (up to 100 images per batch) and safe WP_HTML_Tag_Processor post HTML alt syncing without breaking Gutenberg blocks.', 'barrierlens' ); ?></p>

			<div class="bl-kpi-grid">
				<div class="bl-kpi"><span><?php esc_html_e( 'Total Images', 'barrierlens' ); ?></span><strong id="bl-alt-kpi-total">—</strong></div>
				<div class="bl-kpi is-crit"><span><?php esc_html_e( 'Missing Alt', 'barrierlens' ); ?></span><strong id="bl-alt-kpi-missing">—</strong></div>
				<div class="bl-kpi"><span><?php esc_html_e( 'Decorative', 'barrierlens' ); ?></span><strong id="bl-alt-kpi-decorative">—</strong></div>
				<div class="bl-kpi"><span><?php esc_html_e( 'With Alt Text', 'barrierlens' ); ?></span><strong id="bl-alt-kpi-with-alt">—</strong></div>
			</div>

			<div class="bl-controls">
				<label for="bl-alt-filter"><?php esc_html_e( 'Filter:', 'barrierlens' ); ?></label>
				<select id="bl-alt-filter">
					<option value="missing"><?php esc_html_e( 'Missing Alt', 'barrierlens' ); ?></option>
					<option value="all"><?php esc_html_e( 'All Images', 'barrierlens' ); ?></option>
					<option value="decorative"><?php esc_html_e( 'Decorative', 'barrierlens' ); ?></option>
				</select>
				<label for="bl-alt-search" class="screen-reader-text"><?php esc_html_e( 'Search images', 'barrierlens' ); ?></label>
				<input type="text" id="bl-alt-search" placeholder="<?php esc_attr_e( 'Search filename, title, or alt text...', 'barrierlens' ); ?>" />
				<button type="button" class="button" id="bl-alt-refresh-btn"><?php esc_html_e( 'Apply Filter', 'barrierlens' ); ?></button>
				<?php if ( $can_bulk ) : ?>
					<label><input type="checkbox" id="bl-alt-sync-content" value="1" checked /> <?php esc_html_e( 'Sync matching post HTML alt attributes', 'barrierlens' ); ?></label>
					<button type="button" class="button button-primary" id="bl-alt-bulk-save-btn"><?php esc_html_e( 'Bulk Save Page', 'barrierlens' ); ?></button>
				<?php endif; ?>
			</div>

			<?php if ( ! $can_bulk ) : ?>
				<p class="bl-lock-note"><?php esc_html_e( 'Upgrade to Solo ($59/yr) to bulk-save up to 100 images at once and automatically sync updated alt text into attached posts.', 'barrierlens' ); ?></p>
			<?php endif; ?>

			<div id="bl-alt-status" class="bl-status-line" role="status" aria-live="polite"></div>

			<div class="bl-table-scroll" tabindex="0">
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Image', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'File & Parent Post', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'Alt Text', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'Decorative', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'Scan Hits', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'Action', 'barrierlens' ); ?></th>
						</tr>
					</thead>
					<tbody id="bl-alt-tbody">
						<tr><td colspan="6"><?php esc_html_e( 'Loading Media Library images...', 'barrierlens' ); ?></td></tr>
					</tbody>
				</table>
			</div>
			<div class="bl-controls">
				<button type="button" class="button" id="bl-alt-prev-btn"><?php esc_html_e( 'Previous', 'barrierlens' ); ?></button>
				<span id="bl-alt-page-label" class="barrierlens-muted"></span>
				<button type="button" class="button" id="bl-alt-next-btn"><?php esc_html_e( 'Next', 'barrierlens' ); ?></button>
			</div>
		</section>
		<?php
	}

	/**
	 * Render WP Multisite Network Admin summary screen (Agency).
	 */
	public static function render_network_page() {
		if ( ! is_multisite() || ! current_user_can( 'manage_network_options' ) ) {
			return;
		}
		$allowed = BarrierLens_License::can_use( 'multisite_summary' );
		$rows    = $allowed ? BarrierLens_Reports::get_multisite_summary() : array();
		$csv_url = wp_nonce_url( admin_url( 'admin-post.php?action=barrierlens_export_multisite_csv' ), 'barrierlens_export_multisite_csv' );
		?>
		<div class="wrap barrierlens-wrap">
			<h1><?php esc_html_e( 'BarrierLens Multisite Network Summary', 'barrierlens' ); ?></h1>
			<?php if ( ! $allowed ) : ?>
				<p class="bl-lock-note"><?php esc_html_e( 'WP Multisite network summary and CSV export require an active Agency license.', 'barrierlens' ); ?></p>
			<?php else : ?>
				<p><a class="button button-primary" href="<?php echo esc_url( $csv_url ); ?>"><?php esc_html_e( 'Export Network Summary CSV', 'barrierlens' ); ?></a></p>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Site', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'Latest Scan', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'Critical', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'Serious', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'PDF Fail', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'Statement', 'barrierlens' ); ?></th>
							<th><?php esc_html_e( 'Open Feedback', 'barrierlens' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $r ) : ?>
							<tr>
								<td><strong><?php echo esc_html( (string) $r['site_name'] ); ?></strong><br /><span class="bl-cell-url"><?php echo esc_html( (string) $r['site_url'] ); ?></span></td>
								<td><?php echo esc_html( '' !== $r['latest_scan_date'] ? $r['latest_scan_date'] : '—' ); ?></td>
								<td><?php echo esc_html( (string) $r['issues_critical'] ); ?></td>
								<td><?php echo esc_html( (string) $r['issues_serious'] ); ?></td>
								<td><?php echo esc_html( (string) $r['pdf_fail'] ); ?></td>
								<td><?php echo esc_html( (string) $r['conformance_level'] ); ?></td>
								<td><?php echo esc_html( (string) $r['open_feedback'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}
}
