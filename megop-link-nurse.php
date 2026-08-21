<?php
/**
 * Plugin Name:       Megop Link Nurse
 * Description:       Scans posts, pages and taxonomies for links, removes anchors that point to 404 targets (keeping their text) and rewrites 301/302 links to their final 200 destination. Includes real, server-confirmed stop, batch fixing, multi-select and XLSX export.
 * Version:           5.2.0
 * Author:            Mohammad Ghasemi
 * Author URI:        https://megop.org
 * Text Domain:       megop-link-nurse
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 5.6
 * Requires PHP:      7.2
 *
 * @package MegopLinkNurse
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'MEGOLINU_VERSION', '5.2.0' );
define( 'MEGOLINU_FILE', __FILE__ );
define( 'MEGOLINU_DIR', plugin_dir_path( __FILE__ ) );
define( 'MEGOLINU_URL', plugin_dir_url( __FILE__ ) );
define( 'MEGOLINU_BASENAME', plugin_basename( __FILE__ ) );

define( 'MEGOLINU_STATE_OPTION', 'megolinu_scan_state' );
define( 'MEGOLINU_RESULTS_OPTION', 'megolinu_scan_results' );
define( 'MEGOLINU_STOP_TRANSIENT', 'megolinu_scan_stop_flag' );

require_once MEGOLINU_DIR . 'includes/class-settings.php';
require_once MEGOLINU_DIR . 'includes/class-scanner.php';
require_once MEGOLINU_DIR . 'includes/class-selftest.php';

/**
 * One-time migration of pre-5.0.0 option names to the prefixed ones.
 */
function megolinu_migrate_legacy_options() {
	if ( get_option( 'megolinu_migrated_v5' ) ) {
		return;
	}
	// Legacy option names from versions before 5.0.0. They are only READ and
	// DELETED here so existing users keep their settings; no short-prefixed
	// option is ever created by this plugin.
	$map = array(
		'mln_settings'            => 'megolinu_settings',
		'mln_scan_state'          => 'megolinu_scan_state',
		'mln_scan_results'        => 'megolinu_scan_results',
		'mln_scan_state_backups'  => 'megolinu_scan_state_backups',
	);
	foreach ( $map as $old => $new ) {
		$old_value = get_option( $old, null );
		if ( null !== $old_value && false === get_option( $new, false ) ) {
			update_option( $new, $old_value, false );
		}
		delete_option( $old );
	}
	update_option( 'megolinu_migrated_v5', 1, false );
}
add_action( 'admin_init', 'megolinu_migrate_legacy_options' );

add_action( 'init', function () {
	$megolinu_set  = get_option( 'megolinu_settings', array() );
	$megolinu_lang = isset( $megolinu_set['ui_lang'] ) ? $megolinu_set['ui_lang'] : 'en';
	if ( ! in_array( $megolinu_lang, array( 'en', 'fa', 'ar' ), true ) ) {
		$megolinu_lang = 'en';
	}
	if ( 'fa' === $megolinu_lang ) {
		// Force the bundled Persian translation regardless of the site locale.
		load_textdomain( 'megop-link-nurse', MEGOLINU_DIR . 'languages/megop-link-nurse-fa_IR.mo' );
	} elseif ( 'ar' === $megolinu_lang ) {
		// Force the bundled Arabic translation regardless of the site locale.
		load_textdomain( 'megop-link-nurse', MEGOLINU_DIR . 'languages/megop-link-nurse-ar.mo' );
	} else {
		// Force English: block any locale-driven translation from loading.
		add_filter( 'override_load_textdomain', function ( $override, $domain ) {
			return ( 'megop-link-nurse' === $domain ) ? true : $override;
		}, 10, 2 );
		unload_textdomain( 'megop-link-nurse' );
	}
}, 1 );
require_once MEGOLINU_DIR . 'includes/class-ajax.php';
require_once MEGOLINU_DIR . 'includes/class-admin.php';
require_once MEGOLINU_DIR . 'includes/class-reset.php';

/**
 * Boot the plugin.
 */
function megolinu_init() {
	MEGOLINU_Admin::instance();
	MEGOLINU_Ajax::instance();
		MEGOLINU_Reset::instance();
}
add_action( 'plugins_loaded', 'megolinu_init' );

/**
 * Activation: make sure state options exist and are clean.
 */
function megolinu_activate() {
	MEGOLINU_Scanner::reset_state();
	delete_option( MEGOLINU_RESULTS_OPTION );
	delete_option( MEGOLINU_STATE_OPTION . '_backups' );
	delete_transient( MEGOLINU_STOP_TRANSIENT );
}
register_activation_hook( __FILE__, 'megolinu_activate' );

/**
 * Deactivation: clear transient stop flag; keep results.
 */
function megolinu_deactivate() {
	delete_transient( MEGOLINU_STOP_TRANSIENT );
}
register_deactivation_hook( __FILE__, 'megolinu_deactivate' );
