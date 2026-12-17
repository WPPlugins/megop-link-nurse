<?php
/**
 * Plugin Name:       Megop Link Nurse
 * Plugin URI:        https://wordpress.org/plugins/megop-link-nurse/
 * Description:       Scans posts, pages, products, taxonomies and Elementor templates for broken (404/410) and redirected (301/302) links, including relative links and sitemap URLs. Unwraps dead anchors (keeping their text), rewrites redirects to their final destination, keeps a backup of every fix with one-click undo, and exports XLSX reports.
 * Version:           5.3.0
 * Author:            Mohammad Ghasemi
 * Author URI:        https://megop.org
 * Text Domain:       megop-link-nurse
 * Domain Path:       /languages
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

/*
 * Loading the same classes twice is a fatal error, and a fatal here takes the
 * whole site down. If another copy (an older Megop SEO build that still
 * carries Link Nurse as a module) got here first, stand down and say so.
 */
if ( defined( 'MEGOLINU_VERSION' ) || class_exists( 'MEGOLINU_Admin', false ) ) {
	add_action(
		'admin_notices',
		function () {
			if ( current_user_can( 'activate_plugins' ) ) {
				echo '<div class="notice notice-warning"><p>' . esc_html__( 'Megop Link Nurse is already loaded by another plugin (an older Megop SEO build). Update Megop SEO so only one copy runs.', 'megop-link-nurse' ) . '</p></div>';
			}
		}
	);
	return;
}

define( 'MEGOLINU_VERSION', '5.3.0' );
define( 'MEGOLINU_FILE', __FILE__ );
define( 'MEGOLINU_DIR', plugin_dir_path( __FILE__ ) );
define( 'MEGOLINU_URL', plugin_dir_url( __FILE__ ) );
define( 'MEGOLINU_BASENAME', plugin_basename( __FILE__ ) );

define( 'MEGOLINU_STATE_OPTION', 'megolinu_scan_state' );
define( 'MEGOLINU_RESULTS_OPTION', 'megolinu_scan_results' );
define( 'MEGOLINU_STOP_TRANSIENT', 'megolinu_scan_stop_flag' );

require_once MEGOLINU_DIR . 'includes/class-lang.php';
require_once MEGOLINU_DIR . 'includes/class-settings.php';
require_once MEGOLINU_DIR . 'includes/class-scanner.php';
require_once MEGOLINU_DIR . 'includes/class-sitemap-provider.php';
require_once MEGOLINU_DIR . 'includes/class-sitemap-scan.php';
require_once MEGOLINU_DIR . 'includes/class-selftest.php';
require_once MEGOLINU_DIR . 'includes/class-ajax.php';
require_once MEGOLINU_DIR . 'includes/class-admin.php';
require_once MEGOLINU_DIR . 'includes/class-reset.php';

/**
 * One-time migration of pre-5.0.0 option names to the prefixed ones.
 */
function megolinu_migrate_legacy_options() {
	if ( get_option( 'megolinu_migrated_v5' ) ) {
		return;
	}
	$map = array(
		'mln_settings'           => 'megolinu_settings',
		'mln_scan_state'         => 'megolinu_scan_state',
		'mln_scan_results'       => 'megolinu_scan_results',
		'mln_scan_state_backups' => 'megolinu_scan_state_backups',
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

/**
 * One-time move of undo payloads from the backup index option into meta.
 *
 * The index option used to carry every original document in full, so it
 * grew with every fix. The payload now sits next to the object it belongs
 * to and the index keeps only a pointer.
 */
function megolinu_migrate_backups_to_meta() {
	if ( get_option( 'megolinu_bk_meta_v52' ) ) {
		return;
	}
	$all = get_option( MEGOLINU_STATE_OPTION . '_backups', array() );
	if ( is_array( $all ) && ! empty( $all ) ) {
		foreach ( $all as $key => $entry ) {
			if ( ! is_array( $entry ) || ! array_key_exists( 'original', $entry ) ) {
				continue;
			}
			$meta_key = '_megolinu_bk_' . $entry['field'];
			if ( 'term_description' === $entry['field'] ) {
				update_term_meta( (int) $entry['id'], $meta_key, wp_slash( $entry['original'] ) );
			} else {
				update_post_meta( (int) $entry['id'], $meta_key, wp_slash( $entry['original'] ) );
			}
			unset( $all[ $key ]['original'] );
			$all[ $key ]['in_meta'] = 1;
		}
		update_option( MEGOLINU_STATE_OPTION . '_backups', $all, false );
	}
	update_option( 'megolinu_bk_meta_v52', 1, false );
}
add_action( 'admin_init', 'megolinu_migrate_backups_to_meta' );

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
 * Activation.
 *
 * Deliberately non-destructive. Up to 5.2.0 activation wiped the results and
 * the undo index, which is harmless on a fresh site and a disaster on a site
 * moving over from the Megop SEO module: every fix made there would lose its
 * undo. Existing scan results, settings and backups are kept as they are.
 */
function megolinu_activate() {
	if ( false === get_option( 'megolinu_settings', false ) ) {
		add_option( 'megolinu_settings', MEGOLINU_Settings::defaults(), '', false );
	}
	delete_transient( MEGOLINU_STOP_TRANSIENT );
}
register_activation_hook( __FILE__, 'megolinu_activate' );

/**
 * Deactivation: clear the transient stop flag; keep results and backups.
 */
function megolinu_deactivate() {
	delete_transient( MEGOLINU_STOP_TRANSIENT );
}
register_deactivation_hook( __FILE__, 'megolinu_deactivate' );
