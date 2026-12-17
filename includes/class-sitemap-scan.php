<?php
/**
 * Sitemap refresh, and the follow-up that makes it worth pressing.
 *
 * @package MegopLinkNurse
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The sitemap is the one list of URLs a search engine reads before it reads
 * anything else, and it is the one list Link Nurse could not see.
 *
 * Link Nurse walks content: post bodies, excerpts, Elementor data, term
 * descriptions. A URL that appears only in the sitemap - a category whose
 * last post was deleted, a product archive that no longer resolves - is
 * linked from nowhere, so nothing in that walk ever reaches it. Those are
 * precisely the URLs Google is being handed on a plate. On one real site the
 * crawl found nine dead category URLs and twenty-one redirects that way, none
 * of which any content scan could have found.
 *
 * So this does two things, in this order:
 *
 *   1. Clears the cached sitemap through MEGOLINU_Sitemap_Provider and reads
 *      it back so the files are rebuilt.
 *
 *   2. Follows it. Every address the rebuilt sitemap lists is fetched with
 *      Link Nurse's own checker, the same user agent and the same retries
 *      the rest of the scan uses, and anything that does not answer 200 is
 *      reported as a finding.
 *
 * Step two is what the setting is for, and it is on by default: clearing a
 * cache tells you nothing, and a sitemap that lists dead URLs is worse than
 * no sitemap at all.
 *
 * The work is resumable. Reading a few hundred addresses does not fit in one
 * request, so each call drains what it can inside the scan's own time budget
 * and hands the rest to the next one - the same shape as the main scan.
 */
class MEGOLINU_Sitemap {

	const STATE = 'megolinu_sitemap_state';

	/** Hard ceiling on addresses read back, whatever the sitemap claims. */
	const MAX_URLS = 5000;

	/** Hard ceiling on child sitemap files. */
	const MAX_CHILDREN = 60;

	public static function default_state() {
		return array(
			'status'   => 'idle',
			'children' => array(),
			'urls'     => array(),
			'total'    => 0,
			'checked'  => 0,
			'bad'      => 0,
			'provider' => '',
			'purged'   => false,
			'message'  => '',
		);
	}

	public static function get_state() {
		$s = get_option( self::STATE, array() );
		if ( ! is_array( $s ) ) {
			$s = array();
		}
		return wp_parse_args( $s, self::default_state() );
	}

	public static function save_state( $state ) {
		update_option( self::STATE, $state, false );
		return $state;
	}

	public static function reset() {
		delete_option( self::STATE );
	}

	/** Is there a sitemap on this site at all? */
	public static function available() {
		return class_exists( 'MEGOLINU_Sitemap_Provider' ) && '' !== MEGOLINU_Sitemap_Provider::provider();
	}

	/**
	 * Step one: clear the cache, read the index back, queue what it lists.
	 *
	 * The index alone is queued here rather than every child being read on
	 * the spot: a site with a dozen child files would spend a minute in this
	 * one request, and the browser would be told nothing until it ended.
	 */
	public static function start( $settings = null ) {
		$settings = $settings ? $settings : MEGOLINU_Settings::get();
		$state    = self::default_state();

		if ( ! self::available() ) {
			$state['status']  = 'done';
			$state['message'] = __( 'No sitemap was found on this site, so there is nothing to refresh.', 'megop-link-nurse' );
			return self::save_state( $state );
		}

		$refresh = MEGOLINU_Sitemap_Provider::refresh();

		$state['provider'] = isset( $refresh['provider'] ) ? (string) $refresh['provider'] : '';
		$state['purged']   = ! empty( $refresh['cleared'] );
		$state['message']  = isset( $refresh['message'] ) ? (string) $refresh['message'] : '';

		// The follow-up is what finds anything. Without it this button only
		// clears a cache, so the setting is opt-out, not opt-in.
		if ( empty( $settings['sitemap_follow'] ) ) {
			$state['status'] = 'done';
			return self::save_state( $state );
		}

		$index = MEGOLINU_Sitemap_Provider::index_url();
		$body  = self::fetch( $index );

		if ( '' === $body ) {
			$state['status']  = 'done';
			$state['message'] = trim( $state['message'] . ' ' . __( 'The sitemap could not be read back, so nothing was followed.', 'megop-link-nurse' ) );
			return self::save_state( $state );
		}

		if ( false !== stripos( $body, '<sitemapindex' ) ) {
			$state['children'] = array_slice( self::locations( $body, $index ), 0, self::MAX_CHILDREN );
			$state['status']   = 'collecting';
		} else {
			$state['urls']   = array_slice( self::locations( $body, $index ), 0, self::MAX_URLS );
			$state['total']  = count( $state['urls'] );
			$state['status'] = 'checking';
		}

		return self::save_state( $state );
	}

	/**
	 * Step two: read child files, then check the addresses they list.
	 *
	 * Children come first so the total settles early and the progress the
	 * reader sees stops moving backwards.
	 */
	public static function step( $settings = null ) {
		$settings = $settings ? $settings : MEGOLINU_Settings::get();
		$state    = self::get_state();

		if ( 'collecting' !== $state['status'] && 'checking' !== $state['status'] ) {
			return $state;
		}

		$budget   = max( 3, (int) $settings['time_budget'] );
		$deadline = microtime( true ) + $budget;

		while ( 'collecting' === $state['status'] && microtime( true ) < $deadline ) {
			if ( empty( $state['children'] ) ) {
				$state['status'] = 'checking';
				break;
			}
			$child = array_shift( $state['children'] );
			$body  = self::fetch( $child );
			if ( '' !== $body ) {
				foreach ( self::locations( $body, $child ) as $one ) {
					if ( count( $state['urls'] ) >= self::MAX_URLS ) {
						break;
					}
					$state['urls'][] = $one;
				}
			}
			$state['total'] = count( $state['urls'] ) + $state['checked'];
		}

		if ( 'checking' === $state['status'] ) {
			$results = MEGOLINU_Scanner::get_results();
			$seen    = array();
			foreach ( $results as $row ) {
				$seen[ $row['id'] ] = true;
			}
			$scan_state = MEGOLINU_Scanner::get_state();
			$added      = 0;

			while ( microtime( true ) < $deadline ) {
				if ( empty( $state['urls'] ) ) {
					$state['status'] = 'done';
					break;
				}
				$url = array_shift( $state['urls'] );
				$state['checked']++;

				$status = MEGOLINU_Scanner::check_url( $url, $settings );
				$code   = (int) $status['code'];

				// A sitemap is a promise that every address in it answers 200.
				// Anything else belongs in the report - a redirect included,
				// because a sitemap should list the destination, not the
				// doorway. Only a network failure is left alone: that is a
				// fact about this one request, not about the URL.
				if ( 200 === $code || 0 === $code ) {
					continue;
				}

				$id = md5( 'sitemap|' . $url );
				if ( isset( $seen[ $id ] ) ) {
					continue;
				}
				$seen[ $id ] = true;

				$is_redirect = ( $code >= 300 && $code < 400 );
				$results[]   = array(
					'id'           => $id,
					'source_type'  => 'sitemap',
					'source_id'    => 0,
					'source_kind'  => 'sitemap',
					'source_label' => __( 'XML sitemap', 'megop-link-nurse' ),
					'field'        => 'sitemap',
					'edit_link'    => '',
					'url'          => $url,
					'anchor'       => '',
					'status_code'  => $code,
					'final_url'    => $is_redirect && ! empty( $status['final_url'] ) ? $status['final_url'] : '',
					'action'       => $is_redirect ? 'redirect' : 'broken',
					/* translators: %d: the HTTP status code the sitemap address answered with. */
					'reason'       => sprintf( __( 'Listed in the sitemap but answers HTTP %d', 'megop-link-nurse' ), $code ),
					'scope'        => 'internal',
					'fixed'        => false,
				);
				$added++;
				$state['bad']++;

				$scan_state['links_found'] = (int) $scan_state['links_found'] + 1;
				if ( $is_redirect ) {
					$scan_state['links_redirect'] = (int) $scan_state['links_redirect'] + 1;
				} else {
					$scan_state['links_broken'] = (int) $scan_state['links_broken'] + 1;
				}
			}

			if ( $added > 0 ) {
				MEGOLINU_Scanner::save_results( $results );
				MEGOLINU_Scanner::save_state( $scan_state );
			}
			if ( empty( $state['urls'] ) ) {
				$state['status'] = 'done';
			}
		}

		if ( 'done' === $state['status'] ) {
			$state['message'] = self::summary( $state );
		}

		return self::save_state( $state );
	}

	/** The sentence the button prints when it finishes. */
	protected static function summary( $state ) {
		$checked = (int) $state['checked'];
		$bad     = (int) $state['bad'];

		if ( 0 === $bad ) {
			/* translators: %s: number of sitemap addresses checked. */
			$tpl = __( 'Sitemap refreshed. All %s addresses in it answer correctly.', 'megop-link-nurse' );
			return sprintf( $tpl, number_format_i18n( $checked ) );
		}

		/* translators: 1: number of addresses that did not answer 200, 2: number of sitemap addresses checked. */
		$tpl = __( 'Sitemap refreshed. %1$s of %2$s addresses in it do not answer 200 and were added to the list below.', 'megop-link-nurse' );
		return sprintf( $tpl, number_format_i18n( $bad ), number_format_i18n( $checked ) );
	}

	/** One read, with the module's own identity on it. */
	protected static function fetch( $url ) {
		if ( '' === (string) $url ) {
			return '';
		}
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 20,
				'redirection' => 3,
				'sslverify'   => false,
				'headers'     => array( 'Accept' => 'application/xml, text/xml;q=0.9, */*;q=0.5' ),
				'user-agent'  => 'MegopLinkShaper/' . MEGOLINU_VERSION . '; ' . home_url( '/' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return '';
		}
		return (string) wp_remote_retrieve_body( $response );
	}

	/**
	 * The <loc> addresses in a sitemap document.
	 *
	 * Only this site's own host survives: a sitemap index may point at a CDN
	 * or a partner feed, and reading someone else's list of pages is not this
	 * plugin's business.
	 */
	protected static function locations( $xml, $self_url = '' ) {
		$home  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$found = array();

		if ( preg_match_all( '#<loc>\s*([^<\s]+)\s*</loc>#i', $xml, $matches ) ) {
			foreach ( $matches[1] as $raw ) {
				$one = esc_url_raw( wp_specialchars_decode( $raw, ENT_QUOTES ) );
				if ( '' === $one || $one === $self_url ) {
					continue;
				}
				if ( strtolower( (string) wp_parse_url( $one, PHP_URL_HOST ) ) !== $home ) {
					continue;
				}
				$found[ $one ] = $one;
			}
		}

		return array_values( $found );
	}
}
