<?php
/**
 * AJAX endpoints (v2).
 *
 * @package MegopLinkNurse
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MEGOLINU_Ajax {

	protected static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'wp_ajax_megolinu_start', array( $this, 'start' ) );
		add_action( 'wp_ajax_megolinu_stop', array( $this, 'stop' ) );
		add_action( 'wp_ajax_megolinu_batch', array( $this, 'batch' ) );
		add_action( 'wp_ajax_megolinu_status', array( $this, 'status' ) );
		add_action( 'wp_ajax_megolinu_fix', array( $this, 'fix' ) );
		add_action( 'wp_ajax_megolinu_preview', array( $this, 'preview' ) );
		add_action( 'wp_ajax_megolinu_undo', array( $this, 'undo' ) );
		add_action( 'wp_ajax_megolinu_undo_item', array( $this, 'undo_item' ) );
		add_action( 'wp_ajax_megolinu_selftest', array( $this, 'selftest' ) );
		add_action( 'wp_ajax_megolinu_set_lang', array( $this, 'set_lang' ) );
		add_action( 'wp_ajax_megolinu_export', array( $this, 'export' ) );
		add_action( 'wp_ajax_megolinu_save_settings', array( $this, 'save_settings' ) );
		add_action( 'wp_ajax_megolinu_sitemap', array( $this, 'sitemap' ) );
	}

	protected function guard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'megop-link-nurse' ) ), 403 );
		}
		check_ajax_referer( 'megolinu_nonce', 'nonce' );
	}

	protected function payload( $state ) {
		$light = $state;
		unset( $light['queue'], $light['cache'] );
		$backups = get_option( MEGOLINU_STATE_OPTION . '_backups', array() );
		$light['has_backups'] = is_array( $backups ) && ! empty( $backups );
		return array(
			'state'   => $light,
			'results' => MEGOLINU_Scanner::get_results(),
		);
	}

	public function start() {
		$this->guard();
		wp_send_json_success( $this->payload( MEGOLINU_Scanner::start() ) );
	}

	public function stop() {
		$this->guard();
		MEGOLINU_Scanner::request_stop();
		wp_send_json_success( $this->payload( MEGOLINU_Scanner::confirm_stop() ) );
	}

	public function batch() {
		$this->guard();
		$size = isset( $_POST['batch_size'] ) ? absint( $_POST['batch_size'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
		wp_send_json_success( $this->payload( MEGOLINU_Scanner::process_batch( $size ) ) );
	}

	public function status() {
		$this->guard();
		wp_send_json_success( $this->payload( MEGOLINU_Scanner::get_state() ) );
	}

	public function fix() {
		$this->guard();
		$ids = isset( $_POST['ids'] ) ? (array) wp_unslash( $_POST['ids'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce in guard(); each id sanitized on next line.
		$ids = array_filter( array_map( 'sanitize_text_field', $ids ) );
		if ( empty( $ids ) ) {
			wp_send_json_error( array( 'message' => __( 'No items selected.', 'megop-link-nurse' ) ) );
		}

		$results = MEGOLINU_Scanner::get_results();
		$map     = array();
		foreach ( $results as $i => $r ) {
			$map[ $r['id'] ] = $i;
		}

		$fixed = 0;
		$failed = 0;
		$skipped_manual = 0;
		foreach ( $ids as $rid ) {
			if ( ! isset( $map[ $rid ] ) ) {
				continue;
			}
			$idx = $map[ $rid ];
			if ( ! empty( $results[ $idx ]['fixed'] ) ) {
				continue;
			}
			if ( in_array( $results[ $idx ]['action'], array( 'manual', 'ignore' ), true ) ) {
				$skipped_manual++;
				continue;
			}
			if ( MEGOLINU_Scanner::apply_fix( $results[ $idx ] ) ) {
				$results[ $idx ]['fixed'] = true;
				$fixed++;
			} else {
				$failed++;
			}
		}
		MEGOLINU_Scanner::save_results( $results );

		$backups = get_option( MEGOLINU_STATE_OPTION . '_backups', array() );
		wp_send_json_success(
			array(
				'fixed'          => $fixed,
				'failed'         => $failed,
				'skipped_manual' => $skipped_manual,
				'results'        => $results,
				'has_backups'    => is_array( $backups ) && ! empty( $backups ),
			)
		);
	}

	public function preview() {
		$this->guard();
		$rid     = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
		$results = MEGOLINU_Scanner::get_results();
		$row     = null;
		foreach ( $results as $r ) {
			if ( $r['id'] === $rid ) {
				$row = $r;
				break;
			}
		}
		if ( ! $row ) {
			wp_send_json_error( array( 'message' => __( 'Item not found.', 'megop-link-nurse' ) ) );
		}
		wp_send_json_success(
			array(
				'preview' => MEGOLINU_Scanner::preview_fix( $row ),
				'row'     => $row,
			)
		);
	}

	/**
	 * Language switch from the header (EN / فا / عربی).
	 *
	 * Stored per person in user meta, not in a site-wide option: whoever
	 * switched last used to switch it for every administrator on the site.
	 */
	public function set_lang() {
		$this->guard();
		$lang = ( isset( $_POST['lang'] ) && in_array( $_POST['lang'], array( 'en', 'fa', 'ar' ), true ) ) ? sanitize_key( $_POST['lang'] ) : 'en'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
		MEGOLINU_Lang::set( $lang );
		wp_send_json_success( array( 'lang' => $lang ) );
	}

	public function selftest() {
		$this->guard();
		wp_send_json_success( MEGOLINU_Selftest::run() );
	}

	public function undo_item() {
		$this->guard();
		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
		if ( '' === $id ) {
			wp_send_json_error( array( 'message' => __( 'Missing item id.', 'megop-link-nurse' ) ) );
		}
		$n   = MEGOLINU_Scanner::undo_one( $id );
		$all = get_option( MEGOLINU_STATE_OPTION . '_backups', array() );
		wp_send_json_success(
			array(
				'undone'      => $n,
				'results'     => MEGOLINU_Scanner::get_results(),
				'has_backups' => ( is_array( $all ) && ! empty( $all ) ),
			)
		);
	}

	public function undo() {
		$this->guard();
		$n = MEGOLINU_Scanner::undo_all();
		wp_send_json_success(
			array(
				'restored'    => $n,
				'results'     => MEGOLINU_Scanner::get_results(),
				'has_backups' => false,
			)
		);
	}

	public function export() {
		$this->guard();
		$path = MEGOLINU_Scanner::export_xlsx();
		if ( is_wp_error( $path ) ) {
			wp_send_json_error( array( 'message' => $path->get_error_message() ) );
		}
		$upload = wp_upload_dir();
		if ( ! file_exists( $path ) ) {
			wp_send_json_error( array( 'message' => __( 'The report file could not be written.', 'megop-link-nurse' ) ) );
		}
		wp_send_json_success(
			array(
				'url'  => trailingslashit( $upload['baseurl'] ) . MEGOLINU_Scanner::EXPORT_DIR . '/' . basename( $path ),
				'rows' => count( MEGOLINU_Scanner::get_results() ),
			)
		);
	}

	/**
	 * Clear the sitemap cache, then follow what the rebuilt sitemap lists.
	 *
	 * Two operations behind one endpoint because they are two halves of one
	 * press: `start` purges and queues, `step` drains. The browser polls the
	 * second until it reports done, exactly as it polls a scan.
	 */
	public function sitemap() {
		$this->guard();

		$settings = MEGOLINU_Settings::get();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and capability checked by guard() above, before any request value is read.
		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : 'start';

		$sitemap = ( 'step' === $op )
			? MEGOLINU_Sitemap::step( $settings )
			: MEGOLINU_Sitemap::start( $settings );

		$out            = $this->payload( MEGOLINU_Scanner::get_state() );
		$out['sitemap'] = $sitemap;

		wp_send_json_success( $out );
	}

	public function save_settings() {
		$this->guard();
		$in = isset( $_POST['settings'] ) ? map_deep( (array) wp_unslash( $_POST['settings'] ), 'sanitize_textarea_field' ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce in guard(); deep-sanitized here, then whitelisted and typed in MEGOLINU_Settings::save().
		wp_send_json_success( array( 'settings' => MEGOLINU_Settings::save( $in ) ) );
	}
}
