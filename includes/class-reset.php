<?php
/**
 * "Reset scan" control for Megop Link Nurse.
 *
 * Self-contained: adds its own AJAX endpoint and injects a Reset button next to
 * the existing scan controls. Clears a stuck/half-finished scan state so the UI
 * can never get stuck on a partial "stopped" run again.
 *
 * @package MegopLinkNurse
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MEGOLINU_Reset {

	const PAGE  = 'megop-link-nurse';
	const NONCE = 'megolinu_reset_nonce';

	protected static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_footer', array( $this, 'render' ) );
		add_action( 'wp_ajax_megolinu_reset', array( $this, 'ajax_reset' ) );
	}

	public function ajax_reset() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'megop-link-nurse' ) ), 403 );
		}
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( class_exists( 'MEGOLINU_Scanner' ) && method_exists( 'MEGOLINU_Scanner', 'reset_state' ) ) {
			MEGOLINU_Scanner::reset_state();
		}
		delete_option( defined( 'MEGOLINU_STATE_OPTION' ) ? MEGOLINU_STATE_OPTION : 'megolinu_scan_state' );
		delete_option( defined( 'MEGOLINU_RESULTS_OPTION' ) ? MEGOLINU_RESULTS_OPTION : 'megolinu_scan_results' );
		delete_transient( defined( 'MEGOLINU_STOP_TRANSIENT' ) ? MEGOLINU_STOP_TRANSIENT : 'megolinu_scan_stop_flag' );
		delete_option( 'megolinu_sitemap_state' );

		wp_send_json_success( array( 'reset' => true ) );
	}

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check of the current admin page.
		if ( self::PAGE !== $page ) {
			return;
		}
		$nonce = wp_create_nonce( self::NONCE );

		$js_data = 'var MEGOLINU_RESET=' . wp_json_encode( array(
			"nonce" => $nonce, "ajax" => admin_url( "admin-ajax.php" ),
			"lbl" => __( "Reset scan", "megop-link-nurse" ),
			"ask" => __( "Reset the scan? This clears the current scan progress and results so you can start fresh. It does NOT change your site content.", "megop-link-nurse" ),
			"busy" => __( "Resetting…", "megop-link-nurse" ),
		) ) . ';';

		$js = '(function(){var D=MEGOLINU_RESET;function reset(btn){if(!window.confirm(D.ask))return;btn.disabled=true;btn.textContent=D.busy;var b=new URLSearchParams();b.append("action","megolinu_reset");b.append("nonce",D.nonce);fetch(D.ajax,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/x-www-form-urlencoded"},body:b.toString()}).then(function(r){return r.json()}).then(function(){window.location.reload()}).catch(function(){window.location.reload()});}document.addEventListener("DOMContentLoaded",function(){var stop=document.getElementById("mln-stop"),scan=document.getElementById("mln-scan"),anchor=stop||scan;if(!anchor||document.getElementById("mln-reset"))return;var btn=document.createElement("button");btn.type="button";btn.id="mln-reset";btn.className="mln-btn mln-btn-reset";btn.textContent=D.lbl;btn.title=D.ask;anchor.parentNode.insertBefore(btn,anchor);btn.addEventListener("click",function(){reset(btn)});});})();';

		$css = '.mln-btn-reset{border:1.5px solid var(--mln-line-2,#e4c9b3);background:#fff;color:var(--mln-maroon,#7a121c);border-radius:9px;padding:8px 16px;font-size:13px;font-weight:700;cursor:pointer;transition:.15s;margin-inline-end:8px;font-family:inherit;}.mln-btn-reset:hover{background:#fdf1ec;border-color:var(--mln-maroon,#7a121c);transform:translateY(-1px);}';

		wp_register_script( 'megolinu-reset', false, array(), MEGOLINU_VERSION, true );
		wp_enqueue_script( 'megolinu-reset' );
		wp_add_inline_script( 'megolinu-reset', $js_data . $js );
		wp_register_style( 'megolinu-reset', false, array(), MEGOLINU_VERSION );
		wp_enqueue_style( 'megolinu-reset' );
		wp_add_inline_style( 'megolinu-reset', $css );
	}
}
