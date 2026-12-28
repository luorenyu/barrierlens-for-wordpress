<?php
/**
 * Uninstall cleanup for BarrierLens.
 *
 * Wipes all custom tables, options, transients, and scheduled cron hooks unless
 * the site administrator explicitly enabled keep_data_on_uninstall.
 *
 * @package BarrierLens
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Clean up BarrierLens data for the current site.
 */
function barrierlens_uninstall_current_site() {
	global $wpdb;

	$settings = get_option( 'barrierlens_settings', array() );
	if ( is_array( $settings ) && ! empty( $settings['keep_data_on_uninstall'] ) ) {
		wp_clear_scheduled_hook( 'barrierlens_weekly_static_digest' );
		return;
	}

	$tables = array( 'scans', 'issues', 'ignores', 'pdf_audits', 'feedback' );
	foreach ( $tables as $suffix ) {
		$table = $wpdb->prefix . 'barrierlens_' . $suffix;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall cleanup of plugin custom table.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
	}

	$options = array(
		'barrierlens_settings',
		'barrierlens_license',
		'barrierlens_statement',
		'barrierlens_branding',
		'barrierlens_safe_fixes',
		'barrierlens_db_version',
		'barrierlens_last_static_snapshot',
		'barrierlens_active_crawl',
	);
	foreach ( $options as $opt ) {
		delete_option( $opt );
	}

	// Remove plugin-only decorative image marker; never delete native _wp_attachment_image_alt.
	if ( function_exists( 'delete_post_meta_by_key' ) ) {
		delete_post_meta_by_key( '_barrierlens_decorative' );
	}

	$like_transient = $wpdb->esc_like( '_transient_barrierlens_' ) . '%';
	$like_timeout   = $wpdb->esc_like( '_transient_timeout_barrierlens_' ) . '%';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup of plugin transients.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$like_transient,
			$like_timeout
		)
	);

	wp_clear_scheduled_hook( 'barrierlens_weekly_static_digest' );
}

/**
 * Execute uninstall cleanup across single-site or multisite.
 */
function barrierlens_run_uninstall() {
	if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_sites' ) ) {
		$site_ids = get_sites( array( 'fields' => 'ids' ) );
		if ( is_array( $site_ids ) ) {
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				barrierlens_uninstall_current_site();
				restore_current_blog();
			}
		}
		return;
	}

	barrierlens_uninstall_current_site();
}

if ( ! defined( 'BARRIERLENS_TEST_NO_AUTO_UNINSTALL' ) ) {
	barrierlens_run_uninstall();
}
