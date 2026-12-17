<?php
/**
 * Admin UI (v2).
 *
 * @package MegopLinkNurse
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MEGOLINU_Admin {

	/**
	 * The plugin's own page slug - the same one the wordpress.org build has
	 * always used, so bookmarks from that build keep working.
	 */
	const PAGE = 'megop-link-nurse';

	/** The slug this screen had while it lived inside Megop SEO. */
	const LEGACY_PAGE = 'megop-seo-link-nurse';

	protected static $instance = null;
	protected $hook_suffix = '';

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ), 15 );
		// admin_menu, not admin_init: WordPress refuses an unregistered page
		// right after admin_menu, before admin_init ever runs.
		add_action( 'admin_menu', array( $this, 'redirect_legacy_slug' ), PHP_INT_MAX );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_filter( 'plugin_action_links_' . MEGOLINU_BASENAME, array( $this, 'action_links' ) );
	}

	public function action_links( $links ) {
		$url = admin_url( 'admin.php?page=' . self::PAGE );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Open', 'megop-link-nurse' ) . '</a>' );
		return $links;
	}

	public function menu() {
		$icon              = 'data:image/svg+xml;base64,' . base64_encode( $this->menu_icon_svg() );
		$this->hook_suffix = add_menu_page(
			__( 'Megop Link Nurse', 'megop-link-nurse' ),
			__( 'Link Nurse', 'megop-link-nurse' ),
			'manage_options',
			self::PAGE,
			array( $this, 'render' ),
			$icon,
			81
		);
	}

	/**
	 * The screen lived at admin.php?page=megop-seo-link-nurse while it was a
	 * Megop SEO module. Send old bookmarks to the new address.
	 */
	public function redirect_legacy_slug() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: only asks which screen was requested, writes nothing.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( self::LEGACY_PAGE === $page && current_user_can( 'manage_options' ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
			exit;
		}
	}

	protected function menu_icon_svg() {
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 595.28 595.28"><path fill="#a7aaad" d="M96.71 133.59l142.11 25.51c4.7.94 9.57 0 9.57 0 16.06-4.24 12.29-28.27 12.01-40.57-.51-23.17 1.5-46.33 6.01-69.05.65-4.08 2.18-7.96 4.47-11.38 2.39-3.54 6.72-5.18 10.82-4.1 2.84 1.39 5.12 3.7 6.49 6.57 17.6 30.11 15.85 67.78 24.58 101.92 1.54 6.01 4.19 12.86 10.13 14.56 3.27.62 6.64.35 9.78-.78 24.72-6.57 49.3-13.22 73.88-20.14 28.56-8.13 57.05-13.5 84.43-25.59 3.34-1.27 6.38-3.22 8.94-5.72 4.15-5.79 4.45-13.54.77-19.65C481.9 48.7 422.89 24.39 385.95 13.08 340.21-.72 291.93-3.65 244.89 4.53c-36.01 6.37-70.55 19.4-101.88 38.45C124.85 54 62.28 91.32 71.71 118.89c3.35 9.68 15.02 12.86 25 14.7zM305.86 232.39c-3-15.55-25.14-45.23-26.05-12.65-.97 36.92-3.84 73.77-8.59 110.4-4.54 34.49-12.85 68.56-13.48 103.47.13-1.44.4 3.1 1.47 4.24 1.53 1.07 3.45 1.38 5.24.85 23.12-3.74 46.44-6.1 69.83-7.07 17.6-1.48-4.33-75.84-6.98-89.9zM508.65 486.05c-4.11-6.07-10.65-10-17.88-10.74-116.94-27.83-239.7-15.76-349.16 34.35-6.98 3.32-15.15 7.7-17.11 15.48-2.79 11.1 7.89 20.5 17.6 26.29 113.62 68.06 262.43 58.31 356.84-39.37 6.05-6.06 12.97-16.31 8.71-25.01zM80.02 497.15c3.81.46 7.68-.15 11.17-1.77l75.84-27.49c17.39-6.29 55.1-11.59 64.73-28.84 1.09-1.93 1.91-4 2.44-6.15.79-3.26 1.37-6.56 1.75-9.89 6.7-53.76 13.45-107.59 20.25-161.5 1.67-8.59 1.48-17.44-.56-25.94-7.33-22.97-31.7-14.14-48.04-9.19L14.03 288.44c-4.52.97-8.58 3.46-11.52 7.07-1.91 3.49-2.76 7.47-2.44 11.45.46 67.79 25.48 133.05 70.32 183.41 2.47 3.18 5.82 5.54 9.63 6.78zM585.88 261.51c-1.48-.91-3.08-1.6-4.75-2.05-1.36-.36-2.73-.64-4.12-.85-42.41-7.96-84.82-16.02-127.23-24.17-31.7-6.08-63.2-12.72-94.83-19.44-4.54-1.27-9.27-1.72-13.97-1.34-4.72.48-8.88 3.36-11.03 7.63-1.19 3.89-1.19 8.05 0 11.94 7.89 41.13 25 87.92 25 129.76 2.86 15.05 5.8 30.11 8.66 45.16.82 6.67 3.22 13.05 6.98 18.59 10.68 13.5 57.4 11.66 73.67 14.14l89.31 13.08c3.21.81 6.57.81 9.78 0 3.79-2.12 6.75-5.48 8.38-9.54 16.75-29.3 28.73-61.13 35.47-94.28 5.68-30.67 18.95-90.18.73-102.13z"/></svg>';
	}

	/**
	 * Cache-busting version for this module's own files.
	 *
	 * Never the module constant. MEGOLINU_VERSION last moved at 5.1.3, so
	 * every edit to admin.js since then was served from browser cache under
	 * the same ?ver= - the file on disk was right, the file running in the
	 * browser was months old, and a fix could be deployed, verified on the
	 * server and still be invisible to the person looking at the screen.
	 * That is exactly how the settings form appeared to stay broken after it
	 * was fixed. A file's own mtime always moves when the file does.
	 */
	protected function asset_ver( $rel ) {
		$file = MEGOLINU_DIR . $rel;
		$time = file_exists( $file ) ? filemtime( $file ) : 0;
		return $time ? (string) $time : MEGOLINU_VERSION;
	}

	public function assets( $hook ) {
		if ( $hook !== $this->hook_suffix ) {
			return;
		}
		wp_enqueue_style( 'megolinu-admin', MEGOLINU_URL . 'assets/css/admin.css', array(), $this->asset_ver( 'assets/css/admin.css' ) );
		wp_enqueue_script( 'megolinu-admin', MEGOLINU_URL . 'assets/js/admin.js', array( 'wp-i18n' ), $this->asset_ver( 'assets/js/admin.js' ), true );
		wp_set_script_translations( 'megolinu-admin', 'megop-link-nurse', MEGOLINU_DIR . 'languages' );

		wp_localize_script(
			'megolinu-admin',
			'MEGOLINU',
			array(
				'ajax'     => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'megolinu_nonce' ),
				'settings' => MEGOLINU_Settings::get(),
				'i18n'     => array(
					'idle'         => __( 'Idle', 'megop-link-nurse' ),
					'running'      => __( 'Scanning…', 'megop-link-nurse' ),
					'stopping'     => __( 'Stopping…', 'megop-link-nurse' ),
					'stopped'      => __( 'Stopped', 'megop-link-nurse' ),
					'done'         => __( 'Completed', 'megop-link-nurse' ),
					'confirmStop'  => __( 'Stop the scan now?', 'megop-link-nurse' ),
					/* translators: %d: number of selected items. */
					'confirmFix'   => __( 'Apply fixes to %d selected item(s)? A backup is kept so you can undo.', 'megop-link-nurse' ),
					'confirmUndo'  => __( 'Restore all fixed items to their original content?', 'megop-link-nurse' ),
					'noneSel'      => __( 'Select at least one item first.', 'megop-link-nurse' ),
					'fixing'       => __( 'Applying fixes…', 'megop-link-nurse' ),
					/* translators: 1: number fixed, 2: number failed, 3: number skipped manually. */
					'fixedN'       => __( 'Fixed %1$d · failed %2$d · manual skipped %3$d.', 'megop-link-nurse' ),
					/* translators: %d: number of restored items. */
					'undone'       => __( 'Restored %d item(s).', 'megop-link-nurse' ),
					'exporting'    => __( 'Building XLSX…', 'megop-link-nurse' ),
					'noResults'    => __( 'No issues found yet. Press Scan to begin.', 'megop-link-nurse' ),
					'noFilter'     => __( 'No items match this filter.', 'megop-link-nurse' ),
					'broken'       => __( 'Broken', 'megop-link-nurse' ),
					'redirect'     => __( 'Redirect', 'megop-link-nurse' ),
					'manual'       => __( 'Manual', 'megop-link-nurse' ),
					'blacklist'    => __( 'Blacklist', 'megop-link-nurse' ),
					'ignore'       => __( 'Ignored', 'megop-link-nurse' ),
					'fixed'        => __( 'Fixed', 'megop-link-nurse' ),
					'edit'         => __( 'Edit', 'megop-link-nurse' ),
'view'         => __( 'View', 'megop-link-nurse' ),
			'selftest'     => __( 'Self-test', 'megop-link-nurse' ),
					'preview'      => __( 'Preview', 'megop-link-nurse' ),
					'fixThis'      => __( 'Fix This', 'megop-link-nurse' ),
					'undoOne'      => __( 'Undo', 'megop-link-nurse' ),
					'fixedHidden'  => __( 'item(s) fixed — hidden from list', 'megop-link-nurse' ),
					'undoOneHint'  => __( 'Revert just this one fix (restores the original link).', 'megop-link-nurse' ),
					'confirmUndoOne'=> __( 'Revert this fix? The original link will be restored.', 'megop-link-nurse' ),
					'fixThisHint'  => __( 'Fix just this one link now (a backup is kept — you can Undo).', 'megop-link-nurse' ),
					'confirmFixOne'=> __( 'Fix this one link now? A backup is kept so you can undo.', 'megop-link-nurse' ),
					'previewTitle' => __( 'Preview change', 'megop-link-nurse' ),
					'beforeLbl'    => __( 'Before', 'megop-link-nurse' ),
					'afterLbl'     => __( 'After', 'megop-link-nurse' ),
					'applyThis'    => __( 'Confirm & apply this one', 'megop-link-nurse' ),
					'cancel'       => __( 'Cancel', 'megop-link-nurse' ),
					'loadingPrev'  => __( 'Loading preview…', 'megop-link-nurse' ),
					'noChange'     => __( 'No change would be made (link may already be fixed).', 'megop-link-nurse' ),
					'blacklistHint'=> __( 'This link is on a blacklisted domain — applying removes the whole link and its anchor text.', 'megop-link-nurse' ),
					'ignoreHint'   => __( 'Bare homepage/root redirect — recorded for reference, not rewritten.', 'megop-link-nurse' ),
					'elemHint'     => __( 'Elementor content — preview the exact change before applying.', 'megop-link-nurse' ),
					'retrying'     => __( 'Connection hiccup — retrying…', 'megop-link-nurse' ),
					'stalled'      => __( 'Paused after repeated errors. Press Scan to start a fresh scan.', 'megop-link-nurse' ),
					'savedSet'     => __( 'Settings saved.', 'megop-link-nurse' ),
					'saveFailed'   => __( 'The settings could not be saved.', 'megop-link-nurse' ),
					'saveOffline'  => __( 'The server could not be reached, so nothing was saved.', 'megop-link-nurse' ),
					'manualHint'   => __( 'Reported but not auto-fixable: the destination could not be verified, so nothing is rewritten. Open Edit and decide by hand.', 'megop-link-nurse' ),
					'rewriteOffHint' => __( 'Redirect found. It is reported but not rewritten, because the Rewrite 301/302 option is off in Scan settings. Turn it on and scan again to fix these in one click.', 'megop-link-nurse' ),
					'sitemapBtn'   => __( 'Refresh sitemap', 'megop-link-nurse' ),
					'sitemapBusy'  => __( 'Refreshing the sitemap…', 'megop-link-nurse' ),
					'sitemapFollow'=> __( 'Following the sitemap…', 'megop-link-nurse' ),
					'sitemapFail'  => __( 'The sitemap could not be refreshed.', 'megop-link-nurse' ),
					'sitemapHint'  => __( 'Found in the XML sitemap, not in page content — fix it where the URL comes from (delete or repoint the term or post, then refresh the sitemap).', 'megop-link-nurse' ),
					'internal'     => __( 'internal', 'megop-link-nurse' ),
					'external'     => __( 'external', 'megop-link-nurse' ),
				),
			)
		);
	}

	public function render() {
		$logo       = MEGOLINU_URL . 'assets/img/logo.svg';
		$settings   = MEGOLINU_Settings::get();
		$post_types = get_post_types( array( 'public' => true ), 'objects' );
		unset( $post_types['attachment'] );
		// Elementor templates are not offered as a tick: the queue builder
		// always scans the ones with display conditions (a broken footer link
		// repeats on every page) and always skips the rest, whatever the form
		// says, so a tick here could only ever mislead.
		$taxonomies   = get_taxonomies( array( 'public' => true ), 'objects' );
		$common_codes = array(
			400 => 'Bad Request',
			401 => 'Unauthorized',
			403 => 'Forbidden',
			404 => 'Not Found',
			410 => 'Gone',
			500 => 'Server Error',
			503 => 'Unavailable',
		);
		?>
		<?php
		// The language is per person (user meta), and the layout direction
		// follows the language that is actually on screen.
		$megolinu_lang_active = MEGOLINU_Lang::current();
		$megolinu_dir         = MEGOLINU_Lang::rtl() ? 'rtl' : 'ltr';
		?>
		<div class="wrap mln-wrap megop-theme-light mln-dir-<?php echo esc_attr( $megolinu_dir ); ?> mln-lang-<?php echo esc_attr( $megolinu_lang_active ); ?>">
			<header class="mln-header">
				<div class="mln-logo-wrap">
					<a href="https://megop.org" target="_blank" rel="noopener" class="mln-logo-link"><img class="mln-logo" src="<?php echo esc_url( $logo ); ?>" alt="Megop" /></a>
				</div>
				<div class="mln-lang" id="mln-lang" title="<?php esc_attr_e( 'Plugin language', 'megop-link-nurse' ); ?>">
					<button type="button" data-lang="en" class="<?php echo ( 'en' === $megolinu_lang_active ) ? 'is-active' : ''; ?>">EN</button>
					<button type="button" data-lang="fa" class="<?php echo ( 'fa' === $megolinu_lang_active ) ? 'is-active' : ''; ?>">فا</button>
					<button type="button" data-lang="ar" class="<?php echo ( 'ar' === $megolinu_lang_active ) ? 'is-active' : ''; ?>">عربی</button>
				</div>
				<div class="mln-header-text">
					<h1><?php esc_html_e( 'Megop Link Nurse', 'megop-link-nurse' ); ?></h1>
					<p class="mln-sub">
						<?php esc_html_e( 'Repairs broken and redirected links across posts, pages and taxonomies — Elementor & WooCommerce aware.', 'megop-link-nurse' ); ?>
						&nbsp;•&nbsp; <?php echo ( 'fa' === $megolinu_lang_active ) ? 'محمد قاسمی' : 'Mohammad Ghasemi'; ?> &nbsp;•&nbsp; <a href="https://megop.org" target="_blank" rel="noopener">megop.org</a>
					</p>
				</div>
			</header>

			<section class="mln-panel mln-controls">
				<div class="mln-buttons">
					<button type="button" class="mln-btn mln-btn-scan" id="mln-scan"><span class="mln-dot"></span><?php esc_html_e( 'Scan', 'megop-link-nurse' ); ?></button>
					<button type="button" class="mln-btn mln-btn-stop" id="mln-stop" disabled><?php esc_html_e( 'Stop', 'megop-link-nurse' ); ?></button>
					<button type="button" class="mln-btn mln-btn-export" id="mln-export"><?php esc_html_e( 'Export XLSX', 'megop-link-nurse' ); ?></button>
					<button type="button" class="mln-btn mln-btn-undo" id="mln-undo" hidden><?php esc_html_e( 'Undo fixes', 'megop-link-nurse' ); ?></button>
					<?php if ( class_exists( 'MEGOLINU_Sitemap' ) && MEGOLINU_Sitemap::available() ) : ?>
					<button type="button" class="mln-btn mln-btn-sitemap" id="mln-sitemap" title="<?php esc_attr_e( 'Clears the cached sitemap, reads it back so it is rebuilt, and then checks every address it lists. Addresses that do not answer 200 are added to the list below — those are the URLs handed to search engines, and nothing in a content scan can reach them.', 'megop-link-nurse' ); ?>"><?php esc_html_e( 'Refresh sitemap', 'megop-link-nurse' ); ?></button>
					<?php endif; ?>
					<button type="button" class="mln-btn mln-btn-ghost" id="mln-toggle-settings"><?php esc_html_e( 'Settings', 'megop-link-nurse' ); ?></button>
					<button type="button" class="mln-btn mln-btn-ghost" id="mln-selftest" title="<?php esc_attr_e( 'Runs 24 built-in tests that check the plugin still extracts, classifies, rewrites and blanks links correctly — covering Elementor escaped URLs, Persian/Arabic filenames, embedded HTML, srcset, CSS url(), entity encoding, redirect-prefix safety, relative links, redirect classification and image-widget removal. It only reads test data in memory: your site content is never touched. Use it after any update to confirm nothing regressed; a result of 24/24 means all internal safety checks pass.', 'megop-link-nurse' ); ?>"><?php esc_html_e( 'Self-test', 'megop-link-nurse' ); ?></button>
				</div>
				<div class="mln-status">
					<span class="mln-badge" id="mln-status-badge"><?php esc_html_e( 'Idle', 'megop-link-nurse' ); ?></span>
					<span class="mln-msg" id="mln-msg"></span>
				</div>
			</section>

			<?php
			/*
			 * The progress bar sits above the settings panel, not below it.
			 *
			 * It used to come after, which read fine while the panel was
			 * hidden - and then opening Settings pushed the bar and every
			 * counter a screenful down, exactly while a scan was running and
			 * they were the thing worth watching. Order here is by importance,
			 * not by how often a panel is used.
			 */
			?>
			<section class="mln-panel mln-progress-wrap">
				<div class="mln-progress"><div class="mln-progress-bar" id="mln-bar"></div></div>
				<div class="mln-stats">
					<span class="mln-count"><strong id="mln-processed">0</strong> / <span id="mln-total">0</span> <?php esc_html_e( 'items', 'megop-link-nurse' ); ?></span>
					<span class="mln-chip mln-chip-found"><?php esc_html_e( 'Issues', 'megop-link-nurse' ); ?> <strong id="mln-found">0</strong></span>
					<span class="mln-chip mln-chip-broken"><?php esc_html_e( 'Broken', 'megop-link-nurse' ); ?> <strong id="mln-broken">0</strong></span>
					<span class="mln-chip mln-chip-redirect"><?php esc_html_e( 'Redirects', 'megop-link-nurse' ); ?> <strong id="mln-redirect">0</strong></span>
					<span class="mln-chip mln-chip-manual"><?php esc_html_e( 'Manual', 'megop-link-nurse' ); ?> <strong id="mln-manual">0</strong></span>
					<span class="mln-chip mln-chip-blacklist"><?php esc_html_e( 'Blacklist', 'megop-link-nurse' ); ?> <strong id="mln-blacklist">0</strong></span>
					<span class="mln-chip mln-chip-ignore"><?php esc_html_e( 'Ignored', 'megop-link-nurse' ); ?> <strong id="mln-ignored">0</strong></span>
				</div>
			</section>

			<section class="mln-panel mln-settings" id="mln-settings" hidden>
				<h2 class="mln-settings-title"><?php esc_html_e( 'Scan settings', 'megop-link-nurse' ); ?></h2>
				<div class="mln-settings-grid">
					<label class="mln-field"><span><?php esc_html_e( 'Items per request', 'megop-link-nurse' ); ?></span>
						<input type="number" min="1" max="25" id="set-batch_size" value="<?php echo esc_attr( $settings['batch_size'] ); ?>" />
						<em><?php esc_html_e( 'Lower = gentler on the server.', 'megop-link-nurse' ); ?></em></label>
					<label class="mln-field"><span><?php esc_html_e( 'Time budget per request (s)', 'megop-link-nurse' ); ?></span>
						<input type="number" min="3" max="25" id="set-time_budget" value="<?php echo esc_attr( $settings['time_budget'] ); ?>" />
						<em><?php esc_html_e( 'Keeps AJAX calls short to avoid 500/timeout.', 'megop-link-nurse' ); ?></em></label>
					<label class="mln-field"><span><?php esc_html_e( 'HTTP timeout per link (s)', 'megop-link-nurse' ); ?></span>
						<input type="number" min="2" max="30" id="set-http_timeout" value="<?php echo esc_attr( $settings['http_timeout'] ); ?>" /></label>
					<label class="mln-field"><span><?php esc_html_e( 'Delay between batches (ms)', 'megop-link-nurse' ); ?></span>
						<input type="number" min="0" max="3000" step="50" id="set-poll_delay" value="<?php echo esc_attr( $settings['poll_delay'] ); ?>" /></label>

					<label class="mln-field mln-field-inline"><input type="checkbox" id="set-follow_redirects" <?php checked( $settings['follow_redirects'] ); ?> />
						<span><?php esc_html_e( 'Rewrite 301/302 to final 200 destination', 'megop-link-nurse' ); ?>
						<em><?php esc_html_e( 'Detection always runs: redirects are reported either way. This only decides whether the link is rewritten for you.', 'megop-link-nurse' ); ?></em></span></label>
					<label class="mln-field mln-field-inline"><input type="checkbox" id="set-verify_404" <?php checked( $settings['verify_404'] ); ?> />
						<span><?php esc_html_e( 'Re-verify 4xx with a browser user-agent (fewer false positives)', 'megop-link-nurse' ); ?></span></label>
					<label class="mln-field mln-field-inline"><input type="checkbox" id="set-skip_internal" <?php checked( $settings['skip_internal'] ); ?> />
						<span><?php esc_html_e( 'Check external links only (skip links to this same site)', 'megop-link-nurse' ); ?></span></label>
					<label class="mln-field mln-field-inline"><input type="checkbox" id="set-skip_query_urls" <?php checked( ! empty( $settings['skip_query_urls'] ) ); ?> />
						<span><?php esc_html_e( 'Skip filter/query navigation links (e.g. ?product_id=, ?filter_, ?orderby=)', 'megop-link-nurse' ); ?></span></label>
					<label class="mln-field mln-field-inline"><input type="checkbox" id="set-ignore_homepage_redirects" <?php checked( ! empty( $settings['ignore_homepage_redirects'] ) ); ?> />
						<span><?php esc_html_e( 'Auto-ignore bare homepage redirects (e.g. site.com → site.com/home)', 'megop-link-nurse' ); ?></span></label>
					<label class="mln-field mln-field-inline"><input type="checkbox" id="set-remove_broken_images" <?php checked( ! empty( $settings['remove_broken_images'] ) ); ?> />
						<span><?php esc_html_e( 'Delete broken images (404) and their Elementor placeholder widget from the page', 'megop-link-nurse' ); ?></span></label>
					<label class="mln-field mln-field-inline"><input type="checkbox" id="set-verify_front" <?php checked( ! empty( $settings['verify_front'] ) ); ?> />
						<span><?php esc_html_e( 'Only report links that actually appear on the rendered front page (user-agent verification)', 'megop-link-nurse' ); ?></span></label>
					<label class="mln-field mln-field-inline"><input type="checkbox" id="set-sitemap_follow" <?php checked( ! empty( $settings['sitemap_follow'] ) ); ?> />
						<span><?php esc_html_e( 'After clearing the sitemap cache, follow the sitemap and check every address it lists', 'megop-link-nurse' ); ?></span></label>

					<fieldset class="mln-field mln-field-wide"><legend><?php esc_html_e( 'Treat these codes as broken (unwrap anchor)', 'megop-link-nurse' ); ?></legend>
						<div class="mln-codes">
						<?php foreach ( $common_codes as $code => $name ) : ?>
							<label class="mln-chk"><input type="checkbox" class="set-broken_codes" value="<?php echo esc_attr( $code ); ?>" <?php checked( in_array( (int) $code, array_map( 'intval', $settings['broken_codes'] ), true ) ); ?> /><span><?php echo esc_html( $code . ' ' . $name ); ?></span></label>
						<?php endforeach; ?>
						</div>
					</fieldset>

					<label class="mln-field mln-field-wide"><span><?php esc_html_e( 'Never touch links with these query keys (functional links: cart, wishlist, login…)', 'megop-link-nurse' ); ?></span>
						<textarea id="set-action_keys" rows="2"><?php echo esc_textarea( implode( ', ', (array) $settings['action_keys'] ) ); ?></textarea>
						<em><?php esc_html_e( 'Comma or newline separated. Protects WooCommerce and login/gated links.', 'megop-link-nurse' ); ?></em></label>

					<fieldset class="mln-field"><legend><?php esc_html_e( 'Post types', 'megop-link-nurse' ); ?></legend>
						<div class="mln-checks">
						<?php foreach ( $post_types as $pt ) : if ( ! $pt ) { continue; } ?>
							<label class="mln-chk"><input type="checkbox" class="set-post_types" value="<?php echo esc_attr( $pt->name ); ?>" <?php checked( empty( $settings['post_types'] ) || in_array( $pt->name, $settings['post_types'], true ) ); ?> /><span><?php echo esc_html( $pt->labels->singular_name ); ?></span></label>
						<?php endforeach; ?>
						</div><em><?php esc_html_e( 'All checked = scan everything.', 'megop-link-nurse' ); ?></em>
					</fieldset>

					<fieldset class="mln-field"><legend><?php esc_html_e( 'Taxonomies', 'megop-link-nurse' ); ?></legend>
						<div class="mln-checks">
						<?php foreach ( $taxonomies as $tx ) : ?>
							<label class="mln-chk"><input type="checkbox" class="set-taxonomies" value="<?php echo esc_attr( $tx->name ); ?>" <?php checked( empty( $settings['taxonomies'] ) || in_array( $tx->name, $settings['taxonomies'], true ) ); ?> /><span><?php echo esc_html( $tx->labels->singular_name ); ?></span></label>
						<?php endforeach; ?>
						</div>
					</fieldset>

					<label class="mln-field mln-field-wide"><span><?php esc_html_e( 'Exclude domains (one per line)', 'megop-link-nurse' ); ?></span>
						<textarea id="set-exclude_domains" rows="3" placeholder="example.com&#10;wplms.io"><?php echo esc_textarea( $settings['exclude_domains'] ); ?></textarea>
						<em><?php esc_html_e( 'Links to these domains are never scanned or reported.', 'megop-link-nurse' ); ?></em></label>

					<label class="mln-field mln-field-wide"><span><?php esc_html_e( 'Blacklist domains — remove link AND its text (one per line)', 'megop-link-nurse' ); ?></span>
						<textarea id="set-blacklist_domains" rows="3" placeholder="example.com"><?php echo esc_textarea( isset( $settings['blacklist_domains'] ) ? $settings['blacklist_domains'] : '' ); ?></textarea>
						<em><?php esc_html_e( 'When a link points to one of these domains, the whole <a> tag and its anchor text are removed. Empty by default — add your own. Elementor links are shown with a preview and the text is kept.', 'megop-link-nurse' ); ?></em></label>
				</div>
				<div class="mln-settings-actions">
					<button type="button" class="mln-btn mln-btn-scan" id="mln-save-settings"><?php esc_html_e( 'Save settings', 'megop-link-nurse' ); ?></button>
				</div>
			</section>

			<section class="mln-panel">
				<div class="mln-toolbar">
					<div class="mln-filters" id="mln-filters">
						<button type="button" class="mln-fbtn is-active" data-filter="all"><?php esc_html_e( 'All', 'megop-link-nurse' ); ?></button>
						<button type="button" class="mln-fbtn" data-filter="broken"><?php esc_html_e( 'Broken', 'megop-link-nurse' ); ?></button>
						<button type="button" class="mln-fbtn" data-filter="redirect"><?php esc_html_e( 'Redirect', 'megop-link-nurse' ); ?></button>
						<button type="button" class="mln-fbtn" data-filter="manual"><?php esc_html_e( 'Manual', 'megop-link-nurse' ); ?></button>
						<button type="button" class="mln-fbtn" data-filter="blacklist"><?php esc_html_e( 'Blacklist', 'megop-link-nurse' ); ?></button>
						<button type="button" class="mln-fbtn" data-filter="ignore"><?php esc_html_e( 'Ignored', 'megop-link-nurse' ); ?></button>
						<button type="button" class="mln-fbtn" data-filter="external"><?php esc_html_e( 'External only', 'megop-link-nurse' ); ?></button>
					</div>
					<span class="mln-search-wrap"><input type="search" id="mln-search" placeholder="<?php esc_attr_e( 'Filter by URL or source…', 'megop-link-nurse' ); ?>" /></span>
				</div>

				<div class="mln-toolbar mln-toolbar-actions">
					<label class="mln-checkbox"><input type="checkbox" id="mln-select-all" /><span><?php esc_html_e( 'Select All (auto-fixable)', 'megop-link-nurse' ); ?></span></label>
					<button type="button" class="mln-btn mln-btn-fix" id="mln-run-batch"><?php esc_html_e( 'Run Batch Fix', 'megop-link-nurse' ); ?></button>
					<span class="mln-selcount" id="mln-selcount">0 <?php esc_html_e( 'selected', 'megop-link-nurse' ); ?></span>
				</div>

				<table class="mln-table" id="mln-table">
					<thead>
						<tr>
							<th class="mln-col-check"></th>
							<th><?php esc_html_e( 'Source', 'megop-link-nurse' ); ?></th>
							<th class="mln-col-anchor"><?php esc_html_e( 'Anchor text', 'megop-link-nurse' ); ?></th>
							<th><?php esc_html_e( 'Link', 'megop-link-nurse' ); ?></th>
							<th class="mln-col-target"><?php esc_html_e( 'Redirect target', 'megop-link-nurse' ); ?></th>
							<th class="mln-col-status"><?php esc_html_e( 'Status', 'megop-link-nurse' ); ?></th>
							<th class="mln-col-action"><?php esc_html_e( 'Action', 'megop-link-nurse' ); ?></th>
						</tr>
					</thead>
					<tbody id="mln-tbody">
						<tr class="mln-empty"><td colspan="5"><?php esc_html_e( 'No issues found yet. Press Scan to begin.', 'megop-link-nurse' ); ?></td></tr>
					</tbody>
				</table>
			</section>

			<div class="mln-modal" id="mln-modal" hidden>
				<div class="mln-modal-backdrop" id="mln-modal-close"></div>
				<div class="mln-modal-box" role="dialog" aria-modal="true">
					<div class="mln-modal-head">
						<h3 id="mln-modal-title"><?php esc_html_e( 'Preview change', 'megop-link-nurse' ); ?></h3>
						<button type="button" class="mln-modal-x" id="mln-modal-x" aria-label="Close">&times;</button>
					</div>
					<div class="mln-modal-body" id="mln-modal-body"></div>
					<div class="mln-modal-foot">
						<button type="button" class="mln-btn mln-btn-ghost" id="mln-modal-cancel"><?php esc_html_e( 'Cancel', 'megop-link-nurse' ); ?></button>
						<button type="button" class="mln-btn mln-btn-fix" id="mln-modal-apply"><?php esc_html_e( 'Confirm & apply this one', 'megop-link-nurse' ); ?></button>
					</div>
				</div>
			</div>
		</div>
		<?php
	}
}
