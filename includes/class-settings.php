<?php
/**
 * Settings storage and defaults (v2).
 *
 * @package MegopLinkNurse
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MEGOLINU_Settings {

	const OPTION = 'megolinu_settings';

	public static function defaults() {
		return array(
			'batch_size'       => 4,
			'time_budget'      => 8,
			'http_timeout'     => 7,
			'follow_redirects' => 1,
			'skip_internal'    => 0,
			'verify_404'       => 1,
			'broken_codes'     => array( 404, 410 ),
			'action_keys'      => array( 'add-to-cart', 'remove_item', 'removed_item', 'add_to_wishlist', 'remove_from_wishlist', '_wpnonce', 'redirect_to', 'wc-ajax', 'logout', 'action' ),
			'post_types'       => array(),
			'taxonomies'       => array(),
			'exclude_domains'  => '',
			'blacklist_domains'         => '',
			'ignore_homepage_redirects' => 1,
			'remove_broken_images'      => 0,
			'verify_front'              => 1,
			'ui_lang'                   => 'en',
			'skip_query_urls'           => 1,
			'poll_delay'       => 250,
			'max_retries'      => 4,
		);
	}

	public static function get() {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return wp_parse_args( $saved, self::defaults() );
	}

	public static function save( $in ) {
		$d   = self::defaults();
		$out = array();

		$out['batch_size']       = max( 1, min( 25, absint( $in['batch_size'] ?? $d['batch_size'] ) ) );
		$out['time_budget']      = max( 3, min( 25, absint( $in['time_budget'] ?? $d['time_budget'] ) ) );
		$out['http_timeout']     = max( 2, min( 30, absint( $in['http_timeout'] ?? $d['http_timeout'] ) ) );
		$out['follow_redirects'] = ! empty( $in['follow_redirects'] ) ? 1 : 0;
		$out['skip_internal']    = ! empty( $in['skip_internal'] ) ? 1 : 0;
		$out['verify_404']       = ! empty( $in['verify_404'] ) ? 1 : 0;
		$out['poll_delay']       = max( 0, min( 3000, absint( $in['poll_delay'] ?? $d['poll_delay'] ) ) );
		$out['max_retries']      = max( 0, min( 10, absint( $in['max_retries'] ?? $d['max_retries'] ) ) );

		$codes = array();
		if ( ! empty( $in['broken_codes'] ) && is_array( $in['broken_codes'] ) ) {
			foreach ( $in['broken_codes'] as $c ) {
				$c = absint( $c );
				if ( $c >= 400 && $c <= 599 ) {
					$codes[] = $c;
				}
			}
		}
		$out['broken_codes'] = ! empty( $codes ) ? array_values( array_unique( $codes ) ) : $d['broken_codes'];

		if ( isset( $in['action_keys'] ) ) {
			$keys = is_array( $in['action_keys'] ) ? implode( "\n", $in['action_keys'] ) : (string) $in['action_keys'];
			$keys = preg_split( '/[\s,]+/', $keys );
			$clean = array();
			foreach ( (array) $keys as $k ) {
				$k = sanitize_text_field( trim( $k ) );
				if ( '' !== $k ) {
					$clean[] = $k;
				}
			}
			$out['action_keys'] = ! empty( $clean ) ? array_values( array_unique( $clean ) ) : $d['action_keys'];
		} else {
			$out['action_keys'] = $d['action_keys'];
		}

		$valid_pt = get_post_types( array( 'public' => true ), 'names' );
		unset( $valid_pt['attachment'] );
		if ( post_type_exists( 'elementor_library' ) ) {
			$valid_pt['elementor_library'] = 'elementor_library';
		}
		$pt = array();
		if ( ! empty( $in['post_types'] ) && is_array( $in['post_types'] ) ) {
			foreach ( $in['post_types'] as $t ) {
				$t = sanitize_key( $t );
				if ( isset( $valid_pt[ $t ] ) ) {
					$pt[] = $t;
				}
			}
		}
		$out['post_types'] = $pt;

		$valid_tx = get_taxonomies( array( 'public' => true ), 'names' );
		$tx = array();
		if ( ! empty( $in['taxonomies'] ) && is_array( $in['taxonomies'] ) ) {
			foreach ( $in['taxonomies'] as $t ) {
				$t = sanitize_key( $t );
				if ( isset( $valid_tx[ $t ] ) ) {
					$tx[] = $t;
				}
			}
		}
		$out['taxonomies'] = $tx;

		$out['exclude_domains']           = isset( $in['exclude_domains'] ) ? sanitize_textarea_field( $in['exclude_domains'] ) : '';
		$out['blacklist_domains']         = isset( $in['blacklist_domains'] ) ? sanitize_textarea_field( $in['blacklist_domains'] ) : '';
		$out['ignore_homepage_redirects'] = ! empty( $in['ignore_homepage_redirects'] ) ? 1 : 0;
		$out['remove_broken_images']       = ! empty( $in['remove_broken_images'] ) ? 1 : 0;
		$out['verify_front']               = ! empty( $in['verify_front'] ) ? 1 : 0;
		$out['ui_lang']                    = ( isset( $in['ui_lang'] ) && in_array( $in['ui_lang'], array( 'en', 'fa', 'ar' ), true ) ) ? $in['ui_lang'] : 'en';
		$out['skip_query_urls']           = ! empty( $in['skip_query_urls'] ) ? 1 : 0;

		update_option( self::OPTION, $out, false );
		return $out;
	}

	/**
	 * Normalise a newline/comma list of domains into clean host names.
	 */
	protected static function host_list( $raw ) {
		$raw = preg_split( '/[\s,]+/', (string) $raw );
		$out = array();
		foreach ( (array) $raw as $h ) {
			$h = strtolower( trim( $h ) );
			if ( '' === $h ) {
				continue;
			}
			$h = preg_replace( '#^https?://#', '', $h );
			$h = preg_replace( '#/.*$#', '', $h );
			$h = preg_replace( '#^www\.#', '', $h );
			if ( $h ) {
				$out[] = $h;
			}
		}
		return array_values( array_unique( $out ) );
	}

	public static function excluded_hosts() {
		$s = self::get();
		return self::host_list( $s['exclude_domains'] );
	}

	public static function blacklisted_hosts() {
		$s = self::get();
		return self::host_list( isset( $s['blacklist_domains'] ) ? $s['blacklist_domains'] : '' );
	}
}
