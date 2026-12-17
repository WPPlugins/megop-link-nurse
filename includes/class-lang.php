<?php
/**
 * Interface language for the Link Nurse screen, chosen per person.
 *
 * @package MegopLinkNurse
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Per-user language switch (English, Persian, Arabic).
 *
 * The 5.2.0 build kept the choice in a site-wide option, so whoever pressed
 * the switch last changed it for every administrator. It lives in user meta
 * now. The old site-wide value is still read, once, as the default for
 * people who never chose.
 *
 * Only this plugin's text domain is touched: the rest of wp-admin stays in
 * the language the site or the user profile set.
 */
class MEGOLINU_Lang {

	const DOMAIN = 'megop-link-nurse';
	const META   = 'megolinu_ui_lang';

	/** Supported languages and the locale each one loads. */
	public static function langs() {
		return array(
			'en' => 'en_US',
			'fa' => 'fa_IR',
			'ar' => 'ar',
		);
	}

	public static function has( $code ) {
		return is_string( $code ) && isset( self::langs()[ $code ] );
	}

	/** What this person picked, or '' when they never picked. */
	public static function chosen( $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( ! $user_id ) {
			return '';
		}
		$v = get_user_meta( $user_id, self::META, true );
		return self::has( $v ) ? $v : '';
	}

	/** The language the site itself speaks, mapped onto the three we ship. */
	public static function site_lang() {
		$legacy = get_option( 'megolinu_settings', array() );
		if ( is_array( $legacy ) && isset( $legacy['ui_lang'] ) && self::has( $legacy['ui_lang'] ) ) {
			return $legacy['ui_lang'];
		}
		$loc = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		if ( 0 === strpos( $loc, 'fa' ) ) {
			return 'fa';
		}
		if ( 0 === strpos( $loc, 'ar' ) ) {
			return 'ar';
		}
		return 'en';
	}

	public static function current() {
		$c = self::chosen();
		return ( '' !== $c ) ? $c : self::site_lang();
	}

	public static function set( $code, $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( ! $user_id || ! self::has( $code ) ) {
			return false;
		}
		return (bool) update_user_meta( $user_id, self::META, $code );
	}

	/** Layout direction follows the language actually on screen. */
	public static function rtl() {
		return in_array( self::current(), array( 'fa', 'ar' ), true );
	}

	/** The bundled catalogue first: it always matches this build's strings. */
	protected static function file( $locale ) {
		$tries = array(
			MEGOLINU_DIR . 'languages/' . self::DOMAIN . '-' . $locale . '.l10n.php',
			MEGOLINU_DIR . 'languages/' . self::DOMAIN . '-' . $locale . '.mo',
			WP_LANG_DIR . '/plugins/' . self::DOMAIN . '-' . $locale . '.l10n.php',
			WP_LANG_DIR . '/plugins/' . self::DOMAIN . '-' . $locale . '.mo',
		);
		foreach ( $tries as $f ) {
			if ( is_readable( $f ) ) {
				return $f;
			}
		}
		return '';
	}

	public static function block( $override, $domain ) {
		return ( self::DOMAIN === $domain ) ? true : $override;
	}

	/** Load the chosen catalogue and stop anything loading behind it. */
	public static function apply() {
		if ( ! is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		$code = self::current();
		if ( 'en' === $code ) {
			add_filter( 'override_load_textdomain', array( __CLASS__, 'block' ), 10, 2 );
			unload_textdomain( self::DOMAIN );
			return;
		}
		$file = self::file( self::langs()[ $code ] );
		if ( '' === $file ) {
			return;
		}
		unload_textdomain( self::DOMAIN );
		load_textdomain( self::DOMAIN, $file );
		add_filter( 'override_load_textdomain', array( __CLASS__, 'block' ), 10, 2 );
	}

	/** The JavaScript catalogue has to follow the same choice. */
	public static function script_file( $file, $handle, $domain ) {
		if ( self::DOMAIN !== $domain ) {
			return $file;
		}
		$code = self::current();
		if ( 'en' === $code ) {
			return false;
		}
		$target = self::langs()[ $code ];
		$cur    = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		if ( $cur === $target || ! is_string( $file ) || '' === $file ) {
			return $file;
		}
		$swapped = str_replace( '-' . $cur . '-', '-' . $target . '-', $file );
		return is_readable( $swapped ) ? $swapped : $file;
	}
}

add_action( 'init', array( 'MEGOLINU_Lang', 'apply' ), 1 );
add_filter( 'load_script_translation_file', array( 'MEGOLINU_Lang', 'script_file' ), 10, 3 );
