<?php
/**
 * Plugin Name:       BarrierLens – Local EAA & Web Accessibility Auditor
 * Plugin URI:        https://github.com/luorenyu/barrierlens-for-wordpress
 * Description:       100% local, zero-overlay WCAG 2.2 & EU EAA/BFSG accessibility auditor with bundled axe-core, pure-PHP PDF/UA inspection, 6-language accessibility statements, and manual testing checklists. Automated checks catch approximately 30–50% of WCAG issues and do not guarantee legal compliance; manual keyboard and screen-reader verification is required.
 * Version:           1.1.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            XianyuHouse
 * Author URI:        https://xianyuhouse.site
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       barrierlens
 *
 * @package BarrierLens
 */

defined( 'ABSPATH' ) || exit;

define( 'BARRIERLENS_VERSION', '1.1.0' );
define( 'BARRIERLENS_DB_VERSION', '1.1.0' );
define( 'BARRIERLENS_FILE', __FILE__ );
define( 'BARRIERLENS_DIR', plugin_dir_path( __FILE__ ) );
define( 'BARRIERLENS_URL', plugin_dir_url( __FILE__ ) );
define( 'BARRIERLENS_API_VALIDATE_URL', 'https://barrierlens.xianyuhouse.site/api/validate-license' );
define( 'BARRIERLENS_FREE_PDF_LIMIT', 10 );

require_once BARRIERLENS_DIR . 'includes/class-db.php';
require_once BARRIERLENS_DIR . 'includes/class-license.php';
require_once BARRIERLENS_DIR . 'includes/class-attribution.php';
require_once BARRIERLENS_DIR . 'includes/class-pdfua-inspector.php';
require_once BARRIERLENS_DIR . 'includes/class-static-scanner.php';
require_once BARRIERLENS_DIR . 'includes/class-cron-digest.php';
require_once BARRIERLENS_DIR . 'includes/class-statement.php';
require_once BARRIERLENS_DIR . 'includes/class-shortcodes.php';
require_once BARRIERLENS_DIR . 'includes/class-reports.php';
require_once BARRIERLENS_DIR . 'includes/class-safe-fixes.php';
require_once BARRIERLENS_DIR . 'includes/class-alt-editor.php';
require_once BARRIERLENS_DIR . 'includes/class-theme-scanner.php';
require_once BARRIERLENS_DIR . 'includes/class-xlsx-writer.php';
require_once BARRIERLENS_DIR . 'includes/class-scanner-ajax.php';
require_once BARRIERLENS_DIR . 'includes/class-admin.php';

/**
 * Plugin activation hook.
 *
 * @param bool $network_wide Whether activated across a multisite network.
 */
function barrierlens_activate( $network_wide = false ) {
	if ( is_multisite() && $network_wide ) {
		$sites = get_sites( array( 'fields' => 'ids' ) );
		foreach ( $sites as $site_id ) {
			switch_to_blog( (int) $site_id );
			BarrierLens_DB::install();
			BarrierLens_Cron_Digest::schedule();
			restore_current_blog();
		}
		return;
	}

	BarrierLens_DB::install();
	BarrierLens_Cron_Digest::schedule();
}
register_activation_hook( __FILE__, 'barrierlens_activate' );

/**
 * Plugin deactivation hook.
 *
 * @param bool $network_wide Whether deactivated across a multisite network.
 */
function barrierlens_deactivate( $network_wide = false ) {
	if ( is_multisite() && $network_wide ) {
		$sites = get_sites( array( 'fields' => 'ids' ) );
		foreach ( $sites as $site_id ) {
			switch_to_blog( (int) $site_id );
			BarrierLens_Cron_Digest::unschedule();
			restore_current_blog();
		}
		return;
	}

	BarrierLens_Cron_Digest::unschedule();
}
register_deactivation_hook( __FILE__, 'barrierlens_deactivate' );

/**
 * Bootstrap BarrierLens modules.
 */
function barrierlens_init() {
	BarrierLens_DB::maybe_upgrade();
	BarrierLens_Cron_Digest::init();
	BarrierLens_Shortcodes::init();
	BarrierLens_Scanner_Ajax::init();
	BarrierLens_Reports::init();
	BarrierLens_Safe_Fixes::init();
	BarrierLens_Alt_Editor::init();
	BarrierLens_Theme_Scanner::init();
	BarrierLens_Admin::init();
}
add_action( 'plugins_loaded', 'barrierlens_init' );
