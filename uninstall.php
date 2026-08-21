<?php
/**
 * Uninstall cleanup for Megop Link Nurse.
 *
 * Removes every option, transient and generated report file the plugin ever
 * created. Content fixes themselves are permanent edits to posts/templates
 * and are intentionally left untouched.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'megolinu_settings' );
delete_option( 'megolinu_scan_state' );
delete_option( 'megolinu_scan_results' );
delete_option( 'megolinu_scan_state_backups' );

delete_transient( 'megolinu_scan_stop_flag' );
delete_transient( 'megolinu_scan_lock' );

// Generated XLSX report files.
$megolinu_upload = wp_upload_dir();
$megolinu_dir    = trailingslashit( $megolinu_upload['basedir'] ) . 'megop-link-nurse';
if ( is_dir( $megolinu_dir ) ) {
	foreach ( (array) glob( $megolinu_dir . '/megop-link-report-*.xlsx' ) as $megolinu_file ) {
		wp_delete_file( $megolinu_file );
	}
	global $wp_filesystem;
	require_once ABSPATH . 'wp-admin/includes/file.php';
	WP_Filesystem();
	if ( $wp_filesystem ) {
		$wp_filesystem->rmdir( $megolinu_dir );
	}
}