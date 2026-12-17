<?php
/**
 * Uninstall cleanup for Megop Link Nurse.
 *
 * Removes every option, transient, user preference and generated report file
 * the plugin created. Content fixes are permanent edits to posts, terms and
 * templates and are intentionally left untouched.
 *
 * The undo payloads stored in post and term meta are removed too: without the
 * index option deleted above they cannot be reached by anything anyway.
 *
 * @package MegopLinkNurse
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

foreach ( array(
	'megolinu_settings',
	'megolinu_scan_state',
	'megolinu_scan_results',
	'megolinu_scan_state_backups',
	'megolinu_sitemap_state',
	'megolinu_migrated_v5',
	'megolinu_bk_meta_v52',
) as $megolinu_option ) {
	delete_option( $megolinu_option );
}

delete_transient( 'megolinu_scan_stop_flag' );
delete_transient( 'megolinu_scan_lock' );

delete_metadata( 'user', 0, 'megolinu_ui_lang', '', true );

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off cleanup on uninstall; there is no API to delete meta by key prefix.
$megolinu_like = $wpdb->esc_like( '_megolinu_bk_' ) . '%';
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $megolinu_like ) );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->termmeta} WHERE meta_key LIKE %s", $megolinu_like ) );
// phpcs:enable

// Generated XLSX report files.
$megolinu_upload = wp_upload_dir();
$megolinu_dir    = trailingslashit( $megolinu_upload['basedir'] ) . 'megop-link-nurse';
if ( is_dir( $megolinu_dir ) ) {
	foreach ( (array) glob( $megolinu_dir . '/megop-link-report-*.xlsx' ) as $megolinu_file ) {
		wp_delete_file( $megolinu_file );
	}
	wp_delete_file( $megolinu_dir . '/index.html' );
	global $wp_filesystem;
	require_once ABSPATH . 'wp-admin/includes/file.php';
	WP_Filesystem();
	if ( $wp_filesystem ) {
		$wp_filesystem->rmdir( $megolinu_dir );
	}
}
