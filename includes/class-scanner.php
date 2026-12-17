<?php
/**
 * Core scanner (v2): Elementor-aware discovery, smart classification,
 * safe fixing with per-item backup/undo, and XLSX export.
 *
 * @package MegopLinkNurse
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MEGOLINU_Scanner {

	/**
	 * Folder under uploads/ that generated XLSX reports are written to.
	 *
	 * A constant because three places need it and they used to disagree: the
	 * writer put the file in one uploads/ folder, while the AJAX layer handed the
	 * browser a URL under uploads/megop-link-nurse/. Every export ended in a 404
	 * on a file that had in fact been written correctly, one folder away.
	 */
	const EXPORT_DIR = 'megop-link-nurse';

	const BACKUP_META = '_mln_backup';

	public static function default_state() {
		return array(
			'status'         => 'idle',
			'queue'          => array(),
			'cursor'         => 0,
			'total'          => 0,
			'processed'      => 0,
			'links_found'    => 0,
			'links_broken'    => 0,
			'links_redirect'  => 0,
			'links_manual'    => 0,
			'links_skipped'   => 0,
			'links_blacklist' => 0,
			'links_ignored'   => 0,
			'cache'          => array(),
			'started_at'     => 0,
			'updated_at'     => 0,
		);
	}

	public static function get_state() {
		$s = get_option( MEGOLINU_STATE_OPTION, array() );
		if ( ! is_array( $s ) ) {
			$s = array();
		}
		return wp_parse_args( $s, self::default_state() );
	}

	public static function save_state( $state ) {
		$state['updated_at'] = time();
		update_option( MEGOLINU_STATE_OPTION, $state, false );
	}

	public static function reset_state() {
		update_option( MEGOLINU_STATE_OPTION, self::default_state(), false );
		delete_transient( MEGOLINU_STOP_TRANSIENT );
		delete_transient( 'megolinu_scan_lock' );
	}

	public static function get_results() {
		$r = get_option( MEGOLINU_RESULTS_OPTION, array() );
		return is_array( $r ) ? $r : array();
	}

	public static function save_results( $results ) {
		update_option( MEGOLINU_RESULTS_OPTION, array_values( $results ), false );
	}

	public static function clear_results() {
		delete_option( MEGOLINU_RESULTS_OPTION );
	}

	/* ------------------------- Queue ------------------------- */

	public static function build_queue() {
		$settings = MEGOLINU_Settings::get();
		$queue    = array();

		$post_types = get_post_types( array( 'public' => true ), 'names' );
		// Builder / template post types are back-end tools, not front-facing pages.
		// They must never be scanned (their post_content is generated, and their
		// links reappear after any fix), so we always drop them.
		$builder_types = array(
			'attachment', 'e-floating-buttons', 'bdt-template-builder', 'elementor_library',
			'woodmart_layout', 'woodmart_slider', 'fl-builder-template', 'fusion_template', 'fusion_element',
			'ct_template', 'oxy_user_library', 'brizy_template', 'cs_template', 'jet-menu', 'jet-popup',
			'jet-theme-core', 'jet-engine', 'elementor_snippet', 'wp_template', 'wp_template_part',
			'wp_global_styles', 'wp_navigation', 'custom_css', 'customize_changeset', 'oembed_cache',
		);
		/** Allow sites to adjust which post types are treated as non-content builders. */
		$builder_types = apply_filters( 'megolinu_excluded_post_types', $builder_types );
		foreach ( (array) $builder_types as $b ) {
			unset( $post_types[ $b ] );
		}
		$post_types = array_values( $post_types );
		if ( ! empty( $settings['post_types'] ) ) {
			$post_types = array_values( array_intersect( $post_types, $settings['post_types'] ) );
		}

		if ( ! empty( $post_types ) ) {
			$ids = get_posts(
				array(
					'post_type'      => $post_types,
					'post_status'    => array( 'publish' ),
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
				)
			);
			foreach ( $ids as $id ) {
				$queue[] = array( 'type' => 'post', 'id' => (int) $id );
			}
		}
		// Elementor templates (headers, footers, popups, sections): their real
		// source is _elementor_data, and a broken link in a footer repeats on
		// every page of the site - so they are always scanned.
		if ( post_type_exists( 'elementor_library' ) ) {
			$tpl_ids = get_posts( array(
				'post_type'      => 'elementor_library',
				'post_status'    => array( 'publish' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			) );
			foreach ( $tpl_ids as $tid ) {
				// Front-visible only: theme-builder parts and popups carry Elementor
				// display conditions. Plain saved library templates (imported demos,
				// drafts of sections) never render on the front - skip them.
				$cond = get_post_meta( $tid, '_elementor_conditions', true );
				if ( empty( $cond ) ) { continue; }
				$queue[] = array( 'type' => 'post', 'id' => (int) $tid );
			}
		}

		$taxes = array_values( get_taxonomies( array( 'public' => true ), 'names' ) );
		if ( ! empty( $settings['taxonomies'] ) ) {
			$taxes = array_values( array_intersect( $taxes, $settings['taxonomies'] ) );
		}
		if ( ! empty( $taxes ) ) {
			$terms = get_terms( array( 'taxonomy' => $taxes, 'hide_empty' => false, 'fields' => 'ids' ) );
			if ( ! is_wp_error( $terms ) ) {
				foreach ( $terms as $tid ) {
					$queue[] = array( 'type' => 'term', 'id' => (int) $tid );
				}
			}
		}
		return $queue;
	}

	public static function start() {
		// Concurrency guard: a second Start while a scan is actively running
		// must not rebuild the queue and wipe progress.
		$st = self::get_state();
		if ( isset( $st['status'] ) && 'running' === $st['status'] && get_transient( 'megolinu_scan_lock' ) ) {
			return;
		}
		set_transient( 'megolinu_scan_lock', 1, 120 );
		delete_transient( MEGOLINU_STOP_TRANSIENT );
		self::clear_results();
		$queue               = self::build_queue();
		$state               = self::default_state();
		$state['status']     = 'running';
		$state['queue']      = $queue;
		$state['total']      = count( $queue );
		$state['started_at'] = time();
		self::save_state( $state );
		return $state;
	}

	public static function request_stop() {
		set_transient( MEGOLINU_STOP_TRANSIENT, 1, HOUR_IN_SECONDS );
		$state = self::get_state();
		if ( 'running' === $state['status'] ) {
			$state['status'] = 'stopping';
			self::save_state( $state );
		}
		return $state;
	}

	public static function confirm_stop() {
		$state           = self::get_state();
		$state['status'] = 'stopped';
		delete_transient( 'megolinu_scan_lock' );
		$state['queue']  = array();
		self::save_state( $state );
		delete_transient( MEGOLINU_STOP_TRANSIENT );
		return $state;
	}

	public static function stop_requested() {
		return (bool) get_transient( MEGOLINU_STOP_TRANSIENT );
	}

	/* ------------------------- Batch ------------------------- */

	public static function process_batch( $batch_size = 0 ) {
		set_transient( 'megolinu_scan_lock', 1, 120 );
		$settings = MEGOLINU_Settings::get();
		$state    = self::get_state();

		if ( self::stop_requested() ) {
			return self::confirm_stop();
		}
		if ( 'running' !== $state['status'] ) {
			return $state;
		}

		$max_items = $batch_size > 0 ? $batch_size : (int) $settings['batch_size'];
		$budget    = (int) $settings['time_budget'];
		$start     = microtime( true );

		$results = self::get_results();
		$cache   = isset( $state['cache'] ) && is_array( $state['cache'] ) ? $state['cache'] : array();
		$done    = 0;
		$qlen    = count( $state['queue'] );

		while ( $done < $max_items && $state['cursor'] < $qlen ) {
			if ( self::stop_requested() ) {
				$state['cache'] = $cache;
				self::save_state( $state );
				self::save_results( $results );
				return self::confirm_stop();
			}

			$deadline = $start + $budget;
			$item     = $state['queue'][ $state['cursor'] ];
			$found    = self::scan_item( $item, $deadline, $cache, $settings, $state );

			foreach ( $found as $row ) {
				$results[] = $row;
			}

			$state['cursor']++;
			$state['processed']++;
			$done++;

			if ( microtime( true ) >= ( $start + $budget ) ) {
				break;
			}
		}

		if ( count( $cache ) > 8000 ) {
			$cache = array_slice( $cache, -8000, null, true );
		}
		$state['cache'] = $cache;

		self::save_results( $results );
		if ( $state['cursor'] >= $qlen ) {
			$state['status'] = 'done';
			delete_transient( 'megolinu_scan_lock' );
		}
		self::save_state( $state );
		return $state;
	}

	/* ------------------------- Scan one item ------------------------- */

	protected static function scan_item( $item, $deadline, &$cache, $settings, &$state ) {
		$rows   = array();
		$fields = array(); // field_key => text.

		if ( 'post' === $item['type'] ) {
			$post = get_post( $item['id'] );
			if ( ! $post ) {
				return $rows;
			}
			$label       = get_the_title( $post ) ? get_the_title( $post ) : ( '#' . $post->ID );
			$edit        = get_edit_post_link( $post->ID, 'raw' );
			$source_type = $post->post_type;
			// Base for resolving relative hrefs stored in this item's content.
			$base_url    = get_permalink( $post );
			if ( ! $base_url ) {
				$base_url = home_url( '/' );
			}

			$fields['post_content'] = (string) $post->post_content;

			// WooCommerce short descriptions / excerpts are front-facing content too.
			if ( '' !== trim( (string) $post->post_excerpt ) ) {
				$fields['post_excerpt'] = (string) $post->post_excerpt;
			}
			// Elementor templates: post_content is generated cache; the real source is _elementor_data.
			if ( 'elementor_library' === $post->post_type ) {
				unset( $fields['post_content'] );
			}

			// Elementor content lives in meta, not post_content - but only when the
			// post is actually rendered by Elementor. Leftover _elementor_data on a
			// classic/Gutenberg post never reaches the front, so it is ignored.
			$ed        = get_post_meta( $post->ID, '_elementor_data', true );
			$edit_mode = get_post_meta( $post->ID, '_elementor_edit_mode', true );
			if ( ! empty( $ed ) && 'builder' === $edit_mode ) {
				$fields['elementor_data'] = is_string( $ed ) ? $ed : wp_json_encode( $ed );
				// On an Elementor page, post_content is only a generated cache that
				// Elementor rebuilds from _elementor_data. Editing it is futile (the
				// link comes back) and causes duplicate findings, so scan ONLY the
				// source of truth.
				unset( $fields['post_content'] );
			}
		} else {
			$term = get_term( $item['id'] );
			if ( ! $term || is_wp_error( $term ) ) {
				return $rows;
			}
			$label                     = $term->name;
			$edit                      = get_edit_term_link( $term->term_id, $term->taxonomy );
			$source_type               = 'term:' . $term->taxonomy;
			$fields['term_description'] = (string) $term->description;
			$tl                        = get_term_link( $term );
			$base_url                  = ( $tl && ! is_wp_error( $tl ) ) ? $tl : home_url( '/' );
		}

		$seen = array(); // url|field dedupe within an item.

		foreach ( $fields as $field => $text ) {
			if ( '' === $text ) {
				continue;
			}
			// absolute URL => the exact string stored in the content. Both are needed:
			// the absolute one to check and classify, the stored one to find and
			// rewrite. Before 8.0.2 only absolute hrefs survived extraction at all,
			// so every internal link written as /path/ was invisible to the scanner.
			$links = self::extract_links_map( $text, $settings, $field, $base_url );
			foreach ( $links as $url => $raw ) {
				$key = $field . '|' . $raw;
				if ( isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = 1;

				$anchor = self::anchor_for( $text, $raw, $field );

				// Functional / action links: never touch.
				if ( self::is_functional_link( $url, $settings ) ) {
					$state['links_skipped']++;
					continue;
				}

				// Faceted / filter / query-parameter navigation links (e.g.
				// ?taxonomy=..&term=.., ?product_id=.., ?post_type=..). These are
				// navigation noise, not real content links, so we skip them.
				if ( ! isset( $settings['skip_query_urls'] ) || $settings['skip_query_urls'] ) {
					if ( self::is_noise_url( $url ) ) {
						$state['links_skipped']++;
						continue;
					}
				}

				$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

				// Blacklisted domain: flag for full removal (tag + anchor text). No HTTP needed.
				if ( self::is_blacklisted( $host, $settings ) ) {
					$home  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
					$scope = ( $home && $host === $home ) ? 'internal' : 'external';
					$state['links_blacklist']++;
					$state['links_found']++;
					$rows[] = array(
						'id'           => md5( $item['type'] . '|' . $item['id'] . '|' . $field . '|' . $raw ),
						'source_type'  => $source_type,
						'source_id'    => (int) $item['id'],
						'source_kind'  => $item['type'],
						'source_label' => $label,
						'field'        => $field,
						'edit_link'    => $edit ? $edit : '',
						'url'          => $url,
						'raw_url'      => $raw,
					'anchor'       => $anchor,
						'status_code'  => 0,
						'final_url'    => '',
						'action'       => 'blacklist',
						'reason'       => 'Blacklisted domain (' . $host . ')',
						'scope'        => $scope,
						'fixed'        => false,
					);
					continue;
				}

				if ( microtime( true ) >= $deadline && ! isset( $cache[ $url ] ) ) {
					break 2; // Out of time; leave rest for next request run (fresh scan).
				}

				$status        = isset( $cache[ $url ] ) ? $cache[ $url ] : self::check_url( $url, $settings );
				$cache[ $url ] = $status;

				$verdict = self::classify( $url, $status, $settings );
				if ( 'ok' === $verdict['action'] ) {
					continue;
				}

				// Homepage/root redirect: not worth rewriting -> recorded but ignored.
				if ( 'ignore' === $verdict['action'] ) {
					$state['links_ignored']++;
					$rows[] = array(
						'id'           => md5( $item['type'] . '|' . $item['id'] . '|' . $field . '|' . $raw ),
						'source_type'  => $source_type,
						'source_id'    => (int) $item['id'],
						'source_kind'  => $item['type'],
						'source_label' => $label,
						'field'        => $field,
						'edit_link'    => $edit ? $edit : '',
						'url'          => $url,
						'raw_url'      => $raw,
					'anchor'       => $anchor,
						'status_code'  => (int) $status['code'],
						'final_url'    => $verdict['final_url'],
						'action'       => 'ignore',
						'reason'       => $verdict['reason'],
						'scope'        => $verdict['scope'],
						'fixed'        => false,
					);
					continue;
				}

				// Elementor broken links are auto-fixable now (URL blanked, or image widget removed when enabled).
				$action = $verdict['action'];

				// User-agent principle: a problem only counts if the URL actually
				// occurs in the RENDERED front page (or its generated Elementor CSS).
				if ( 'ok' !== $action && ! self::front_visible( $item, $url, $settings ) ) {
					continue;
				}

				if ( 'broken' === $action ) {
					$state['links_broken']++;
				} elseif ( 'redirect' === $action ) {
					$state['links_redirect']++;
				} elseif ( 'manual' === $action ) {
					$state['links_manual']++;
				}
				$state['links_found']++;

				$rows[] = array(
					'id'           => md5( $item['type'] . '|' . $item['id'] . '|' . $field . '|' . $raw ),
					'source_type'  => $source_type,
					'source_id'    => (int) $item['id'],
					'source_kind'  => $item['type'],
					'source_label' => $label,
					'field'        => $field,
					'edit_link'    => $edit ? $edit : '',
					'url'          => $url,
					'raw_url'      => $raw,
					'anchor'       => $anchor,
					'status_code'  => (int) $status['code'],
					'final_url'    => isset( $verdict['final_url'] ) ? $verdict['final_url'] : '',
					'fix_hint'     => isset( $verdict['fix_hint'] ) ? $verdict['fix_hint'] : '',
					'action'       => $action,
					'reason'       => $verdict['reason'],
					'scope'        => $verdict['scope'], // internal|external.
					'fixed'        => false,
				);
			}
		}
		return $rows;
	}

	/* ------------------------- Link extraction ------------------------- */

	/**
	 * The "user-agent principle": verify that a URL really occurs in the page a
	 * visitor receives (rendered HTML fetched with a browser UA) or in the
	 * page's generated Elementor stylesheet. One cached fetch per source.
	 * Fails OPEN: if the page cannot be fetched, the issue is kept.
	 */
	protected static function front_visible( $item, $url, $settings ) {
		if ( empty( $settings['verify_front'] ) ) { return true; }
		if ( ! isset( $item['type'] ) || 'post' !== $item['type'] ) { return true; }
		$id = (int) $item['id'];
		if ( 'elementor_library' === get_post_type( $id ) ) { return true; } // renders inside other pages.
		static $pages = array();
		if ( ! isset( $pages[ $id ] ) ) {
			$html = '';
			$link = get_permalink( $id );
			if ( $link ) {
				$resp = wp_remote_get( add_query_arg( 'nowprocket', '1', $link ), array(
					'timeout'    => 10,
					'redirection'=> 3,
					'sslverify'  => false,
					'user-agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/125.0 Safari/537.36',
				) );
				if ( ! is_wp_error( $resp ) && 200 === (int) wp_remote_retrieve_response_code( $resp ) ) {
					$html = (string) wp_remote_retrieve_body( $resp );
				}
			}
			$up = wp_upload_dir();
			$cf = trailingslashit( $up['basedir'] ) . 'elementor/css/post-' . $id . '.css';
			if ( file_exists( $cf ) ) { $html .= "\n" . file_get_contents( $cf ); }
			$pages[ $id ] = $html;
		}
		$hay = $pages[ $id ];
		if ( '' === trim( $hay ) || false !== stripos( $hay, 'not a robot' ) ) {
			return true; // fetch failed or challenged: never hide real issues silently.
		}
		$forms = array(
			$url,
			str_replace( '&', '&amp;', $url ),
			str_replace( '&', '&#038;', $url ),
			esc_url( $url ),
			rawurldecode( $url ),
		);
		foreach ( array_unique( $forms ) as $n ) {
			if ( '' !== $n && false !== strpos( $hay, $n ) ) { return true; }
		}
		// Last resort: match on path + query alone, so a link the theme prints with
		// a different scheme, with or without www., protocol-relative, or as a
		// host-relative href is still recognised. This check exists to avoid hiding
		// real findings, so it deliberately errs towards keeping the row.
		$pr   = wp_parse_url( $url );
		$path = isset( $pr['path'] ) ? $pr['path'] : '';
		if ( isset( $pr['query'] ) && '' !== $pr['query'] ) {
			$path .= '?' . $pr['query'];
		}
		if ( strlen( $path ) > 1 ) {
			foreach ( array_unique( array( $path, rawurldecode( $path ) ) ) as $n ) {
				if ( false !== strpos( $hay, $n ) ) { return true; }
			}
		}
		return false;
	}
	public static function anchor_for( $content, $url, $field = 'post_content' ) {
		$anchor = '';
		if ( 'elementor_data' === $field ) {
			$esc = str_replace( '/', '\\/', $url );
			$pos = strpos( $content, $esc );
			if ( false === $pos ) { $pos = strpos( $content, $url ); }
			if ( false !== $pos ) {
				// Confine the window to the CURRENT element (between its own "id":"
				// marker and the next one) so a neighbouring widget's title is never
				// mistaken for this link's label; prefer the closest label BEFORE it.
				$wstart = strrpos( substr( $content, 0, $pos ), '"id":"' );
				$wstart = ( false === $wstart ) ? max( 0, $pos - 400 ) : $wstart;
				$wend   = strpos( $content, '"id":"', $pos );
				$wend   = ( false === $wend ) ? min( strlen( $content ), $pos + 400 ) : $wend;
				$window = substr( $content, $wstart, $wend - $wstart );
				$rel    = $pos - $wstart;
				if ( preg_match_all( '#"(?:text|title|editor|title_text)"\s*:\s*"([^"]{1,200})"#', $window, $mm, PREG_OFFSET_CAPTURE ) ) {
					$before = ''; $after = '';
					foreach ( $mm[1] as $hit ) {
						if ( $hit[1] < $rel ) { $before = $hit[0]; }
						elseif ( '' === $after ) { $after = $hit[0]; }
					}
					$anchor = ( '' !== $before ) ? $before : $after;
				}
			}
		} else {
			$q = preg_quote( $url, '#' );
			if ( preg_match( '#<a\b[^>]*\bhref\s*=\s*("|\')' . $q . '\1[^>]*>(.*?)</a>#is', $content, $m ) ) {
				$anchor = $m[2];
			}
		}
		$anchor = trim( wp_strip_all_tags( html_entity_decode( stripslashes( $anchor ), ENT_QUOTES ) ) );
		if ( function_exists( 'mb_substr' ) && mb_strlen( $anchor ) > 120 ) { $anchor = mb_substr( $anchor, 0, 120 ) . '…'; }
		return $anchor;
	}

	/**
	 * Absolute URLs found in a piece of content.
	 *
	 * Thin wrapper over extract_links_map() so older callers keep working.
	 */
	public static function extract_links( $content, $settings = null, $field = 'post_content', $base = '' ) {
		return array_keys( self::extract_links_map( $content, $settings, $field, $base ) );
	}

	/**
	 * Map of absolute URL => the exact string stored in the content.
	 *
	 * Both halves matter. The absolute form is what gets an HTTP check and a
	 * verdict; the stored form is what a repair has to find and replace. A link
	 * written as /product/x/ has to be checked as https://site/product/x/ and
	 * rewritten as /product/x/, and until 8.0.2 the extractor simply dropped
	 * everything that did not already start with http, which on a normal
	 * WordPress site is most of the internal links on the page.
	 */
	public static function extract_links_map( $content, $settings = null, $field = 'post_content', $base = '' ) {
		if ( null === $settings ) {
			$settings = MEGOLINU_Settings::get();
		}
		$urls = array();

		if ( 'elementor_data' === $field ) {
			// JSON blob: pull "url":"http..." and any escaped http(s) links.
			if ( preg_match_all( '#https?:(?:\\\\?/){2}(?:[^"\\s\\\\<>]|\\\\/|\\\\u[0-9a-fA-F]{4})+#i', $content, $m ) ) {
				foreach ( $m[0] as $u ) {
					// JSON-decode the token so escapes like \/ and \uXXXX become real
					// characters (matters for non-latin filenames). Fall back to stripslashes.
					$decoded = json_decode( '"' . $u . '"' );
					if ( ! is_string( $decoded ) ) { $decoded = stripslashes( $u ); }
					// Safety net: ", < and > can never be part of a valid URL; cut trailing junk.
					$qp = strcspn( $decoded, '"<>' );
					if ( $qp < strlen( $decoded ) ) { $decoded = substr( $decoded, 0, $qp ); }
					// CSS url(...) captures: strip an unmatched trailing ')' plus ';' or ','.
					while ( '' !== $decoded ) {
						$last = substr( $decoded, -1 );
						if ( ';' === $last || ',' === $last ) { $decoded = substr( $decoded, 0, -1 ); continue; }
						if ( ')' === $last && false === strpos( $decoded, '(' ) ) { $decoded = substr( $decoded, 0, -1 ); continue; }
						break;
					}
					// Embedded-HTML URLs store & as &amp; — normalise so we check the real URL.
					if ( false !== strpos( $decoded, '&amp;' ) || false !== strpos( $decoded, '&#038;' ) ) {
						$decoded = str_replace( array( '&amp;', '&#038;' ), '&', $decoded );
					}
					$urls[ $decoded ] = $decoded;
				}
			}
		} else {
			if ( preg_match_all( '/<a\b[^>]*\bhref\s*=\s*("|\')(.*?)\1/is', $content, $m ) ) {
				foreach ( $m[2] as $href ) {
					$href = trim( html_entity_decode( $href, ENT_QUOTES ) );
					if ( $href ) {
						$urls[ $href ] = $href;
					}
				}
			}
			// Media sources: <img/iframe/video/audio/source> src, lazy data-src, poster.
			if ( preg_match_all( '/\b(?:src|data-src|poster)\s*=\s*("|\')(.*?)\1/is', $content, $m2 ) ) {
				foreach ( $m2[2] as $srcv ) {
					$srcv = trim( html_entity_decode( $srcv, ENT_QUOTES ) );
					if ( $srcv ) { $urls[ $srcv ] = $srcv; }
				}
			}
			// Gutenberg block-comment attributes / inline JSON: "url":"..." , "href":"...".
			if ( preg_match_all( '/"(?:url|href)"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/i', $content, $m3 ) ) {
				foreach ( $m3[1] as $ju ) {
					$dec = json_decode( '"' . $ju . '"' );
					$ju  = is_string( $dec ) ? trim( $dec ) : trim( stripslashes( $ju ) );
					if ( $ju ) { $urls[ $ju ] = $ju; }
				}
			}		}

		$excluded = MEGOLINU_Settings::excluded_hosts();
		$home     = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$out      = array();

		foreach ( $urls as $href ) {
			$abs = self::absolutise( $href, $base );
			if ( '' === $abs ) {
				continue;
			}
			$host = strtolower( (string) wp_parse_url( $abs, PHP_URL_HOST ) );
			if ( ! empty( $settings['skip_internal'] ) && $home && $host === $home ) {
				continue;
			}
			$skip = false;
			foreach ( $excluded as $ex ) {
				if ( $host === $ex || ( $ex && substr( $host, -strlen( '.' . $ex ) ) === '.' . $ex ) ) {
					$skip = true;
					break;
				}
			}
			if ( ! $skip && ! isset( $out[ $abs ] ) ) {
				$out[ $abs ] = $href;
			}
		}
		return $out;
	}

	/**
	 * Resolve one stored href to an absolute http(s) URL, or '' when it is not
	 * a checkable link at all.
	 *
	 * Dropped on purpose: in-page fragments, and every non-http scheme
	 * (mailto:, tel:, javascript:, data:) - none of them has a status code.
	 * Everything else - //host/path, /path, path, ?query - is resolved against
	 * the page the content belongs to, exactly as a browser resolves it.
	 */
	protected static function absolutise( $href, $base = '' ) {
		$href = trim( (string) $href );
		if ( '' === $href ) {
			return '';
		}
		if ( preg_match( '#^https?://#i', $href ) ) {
			return $href;
		}
		if ( '#' === $href[0] ) {
			return '';
		}
		// A scheme other than http(s). Note that //host/path has no scheme and
		// falls through to the resolver below, which is what a browser does.
		if ( 0 !== strpos( $href, '//' ) && preg_match( '#^[a-z][a-z0-9+.\-]*:#i', $href ) ) {
			return '';
		}
		if ( '' === $base ) {
			$base = home_url( '/' );
		}
		$abs = self::abs_url( $href, $base );
		return preg_match( '#^https?://#i', (string) $abs ) ? $abs : '';
	}

	/**
	 * Functional links (cart, wishlist, nonce, auth redirects, logout, ajax) are never modified.
	 */
	public static function is_functional_link( $url, $settings ) {
		$q = wp_parse_url( $url, PHP_URL_QUERY );
		if ( $q ) {
			parse_str( $q, $args );
			$keys = array_map( 'strtolower', array_keys( $args ) );
			foreach ( (array) $settings['action_keys'] as $ak ) {
				if ( in_array( strtolower( $ak ), $keys, true ) ) {
					return true;
				}
			}
		}
		$path = strtolower( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		if ( strpos( $path, 'wp-login.php' ) !== false || strpos( $path, '/logout' ) !== false ) {
			return true;
		}
		// Non-SEO endpoints: social share/intent links and WP internals. Google
		// ignores these; checking or "fixing" them is pure noise, so they never
		// enter the results at all.
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$hp   = $host . $path;
		$share = array(
			'facebook.com/sharer', 'facebook.com/share', 'twitter.com/intent', 'twitter.com/share',
			'x.com/intent', 'linkedin.com/share', 'linkedin.com/sharing', 't.me/share',
			'telegram.me/share', 'wa.me/', 'api.whatsapp.com/send', 'pinterest.com/pin/create',
			'reddit.com/submit', 'plus.google.com/share',
		);
		foreach ( $share as $sfx ) {
			if ( false !== strpos( $hp, $sfx ) ) { return true; }
		}
		if ( false !== strpos( $path, '/wp-json' ) || false !== strpos( $path, 'xmlrpc.php' )
			|| false !== strpos( $path, '/wp-admin' ) || false !== strpos( $path, 'wp-comments-post.php' )
			|| false !== strpos( $path, '/cdn-cgi/' ) || preg_match( '#/feed/?$#', $path ) ) {
			return true;
		}
		// Pure asset files (styles/scripts/fonts/source-maps) are not SEO content
		// links; Google does not treat them as page links at all.
		if ( preg_match( '#\.(?:css|js|map|woff2?|ttf|eot|otf)$#i', $path ) ) { return true; }
		// More WP internals that carry zero SEO value.
		if ( false !== strpos( $path, '/wp-includes/' ) || false !== strpos( $path, 'wp-cron.php' )
			|| false !== strpos( $path, '/wp-content/cache/' ) ) { return true; }
		// Feed / preview / moderation query links.
		if ( $q ) {
			$ql = strtolower( $q );
			if ( false !== strpos( $ql, 'feed=' ) || false !== strpos( $ql, 'elementor-preview=' )
				|| false !== strpos( $ql, 'preview_id=' ) || false !== strpos( $ql, 'preview=true' )
				|| false !== strpos( $ql, 'unapproved=' ) ) { return true; }
		}
		if ( $q && false !== stripos( $q, 'replytocom=' ) ) { return true; }
		return false;
	}

	/**
	 * Internal filter/faceted/query-string navigation links that are noise
	 * rather than real content links (WooCommerce filters, legacy id links,
	 * builder query URLs). Only applies to internal URLs with a query string.
	 */
	public static function is_noise_url( $url ) {
		$home = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( $home && $host && $host !== $home ) {
			return false; // Only internal links.
		}
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		if ( '' === $query ) {
			return false;
		}
		$q       = strtolower( $query );
		$markers = array( 'product_id', 'taxonomy=', 'post_type=', 'term=', 'orderby', 'min_price', 'max_price', 'filter_', 'query_type_', 'rating_filter', 'add-to-cart', 'wc-ajax', 'paged=' );
		foreach ( $markers as $mk ) {
			if ( strpos( $q, $mk ) !== false ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Host matches a blacklisted domain (exact or subdomain). www. is ignored.
	 */
	public static function is_blacklisted( $host, $settings = null ) {
		$host = preg_replace( '#^www\.#', '', strtolower( (string) $host ) );
		if ( '' === $host ) {
			return false;
		}
		$list = MEGOLINU_Settings::blacklisted_hosts();
		foreach ( $list as $b ) {
			if ( $host === $b || ( $b && substr( $host, -strlen( '.' . $b ) ) === '.' . $b ) ) {
				return true;
			}
		}
		return false;
	}

	/* ------------------------- Classification ------------------------- */

	protected static function classify( $url, $status, $settings ) {
		$home  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$host  = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$scope = ( $home && $host === $home ) ? 'internal' : 'external';
		$code  = (int) $status['code'];

		$ok = array( 'action' => 'ok', 'final_url' => '', 'reason' => '', 'scope' => $scope );

		// Broken only for configured codes.
		if ( in_array( $code, array_map( 'intval', $settings['broken_codes'] ), true ) ) {
			return array( 'action' => 'broken', 'final_url' => '', 'reason' => 'HTTP ' . $code, 'scope' => $scope );
		}

		// ------------------------------ Redirects ------------------------------
		// A 3xx is ALWAYS a finding. Whether the plugin is allowed to rewrite the
		// link is a separate question, answered by $settings['follow_redirects']
		// further down; it must never decide whether the link is seen at all.
		if ( in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
			$final = isset( $status['final_url'] ) ? (string) $status['final_url'] : '';
			$fcode = isset( $status['final_code'] ) ? (int) $status['final_code'] : 0;

			if ( '' !== $final ) {
				// Auth gate: final is a login page whose redirect_to points back to the original.
				$fq = wp_parse_url( $final, PHP_URL_QUERY );
				if ( $fq ) {
					parse_str( $fq, $fargs );
					if ( isset( $fargs['redirect_to'] ) ) {
						$rt = rawurldecode( $fargs['redirect_to'] );
						if ( self::same_target( $rt, $url ) ) {
							return $ok; // The link is fine, just login-gated.
						}
					}
				}
				$fpath = strtolower( (string) wp_parse_url( $final, PHP_URL_PATH ) );
				if ( strpos( $fpath, '/auth' ) !== false || strpos( $fpath, 'wp-login' ) !== false || strpos( $fpath, '/login' ) !== false ) {
					return $ok; // Redirects to a login page = gated, not a stale link.
				}

				// Homepage/root redirect: the original link is just a bare domain that
				// canonicalises to the site's default homepage (e.g. aparat.com -> aparat.com/home).
				// Rewriting these gives no benefit and risks touching layout, so we ignore them.
				if ( ! empty( $settings['ignore_homepage_redirects'] ) ) {
					$opath = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
					$fhost = strtolower( (string) wp_parse_url( $final, PHP_URL_HOST ) );
					if ( '' === $opath && $fhost === $host ) {
						return array( 'action' => 'ignore', 'final_url' => $final, 'reason' => 'Homepage/root redirect', 'scope' => $scope );
					}
				}
			}

			// Dead end: the hop lands on an error page. That is a broken link
			// wearing a 301, and it used to be reported as healthy because the
			// branch demanded final_code === 200 before it would say anything.
			if ( $fcode >= 400 ) {
				return array( 'action' => 'broken', 'final_url' => $final, 'reason' => 'HTTP ' . $code . ' → ' . $fcode, 'scope' => $scope );
			}

			// Target not established: empty, self-referential, still redirecting
			// after ten hops, or the follow request itself failed. Reported so the
			// editor can see it, locked so nothing is rewritten blind.
			if ( '' === $final || $final === $url || 0 === $fcode || ( $fcode >= 300 && $fcode < 400 ) ) {
				$why = ( $fcode >= 300 && $fcode < 400 ) ? 'redirect chain unresolved' : 'target unverified';
				return array( 'action' => 'manual', 'final_url' => $final, 'reason' => 'HTTP ' . $code . ' (' . $why . ')', 'scope' => $scope );
			}

			// Resolved to a live destination. Auto-fixable only when rewriting is on.
			// fix_hint tells the table why the row is locked, so the editor is sent
			// to the one checkbox that unlocks it instead of guessing.
			if ( empty( $settings['follow_redirects'] ) ) {
				return array( 'action' => 'manual', 'final_url' => $final, 'reason' => 'HTTP ' . $code . ' → ' . $fcode . ' (rewrite disabled)', 'scope' => $scope, 'fix_hint' => 'rewrite_off' );
			}

			return array( 'action' => 'redirect', 'final_url' => $final, 'reason' => 'HTTP ' . $code . ' → ' . $fcode, 'scope' => $scope );
		}

		// Non-3xx status that still carries a different destination (a proxy or a
		// meta/JS hop resolved elsewhere). Left behind the rewrite switch because
		// there is no redirect status to report on its own.
		if ( ! empty( $settings['follow_redirects'] ) && ! empty( $status['final_url'] ) && $status['final_url'] !== $url && 200 === (int) $status['final_code'] ) {
			return array( 'action' => 'redirect', 'final_url' => $status['final_url'], 'reason' => 'HTTP ' . $code . ' → 200', 'scope' => $scope );
		}

		return $ok;
	}

	protected static function same_target( $a, $b ) {
		$na = untrailingslashit( strtolower( preg_replace( '#^https?://#', '', (string) $a ) ) );
		$nb = untrailingslashit( strtolower( preg_replace( '#^https?://#', '', (string) $b ) ) );
		return $na === $nb;
	}

	/* ------------------------- HTTP ------------------------- */

	/* ------------------- Rank Math redirect awareness ------------------- */

	protected static $rm_map = null;

	/**
	 * Map of Rank Math redirect sources (normalised path) => final URL, read
	 * straight from the Rank Math table. We only LEARN the destination here; we
	 * never trigger, follow or delete the redirect itself.
	 */
	protected static function rank_math_map() {
		if ( null !== self::$rm_map ) {
			return self::$rm_map;
		}
		self::$rm_map = array();
		global $wpdb;
		$t = $wpdb->prefix . 'rank_math_redirections';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time check for Rank Math table existence; cached in static property.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) {
			return self::$rm_map;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- read-only SELECT from Rank Math table; table name is $wpdb->prefix + fixed literal, escaped with esc_sql(); result cached in static.
		$rows = $wpdb->get_results( 'SELECT sources, url_to, header_code FROM `' . esc_sql( $t ) . "` WHERE status = 'active'", ARRAY_A );
		if ( ! $rows ) {
			return self::$rm_map;
		}
		foreach ( $rows as $r ) {
			$srcs = maybe_unserialize( $r['sources'] );
			if ( ! is_array( $srcs ) ) {
				continue;
			}
			foreach ( $srcs as $s ) {
				if ( empty( $s['pattern'] ) ) {
					continue;
				}
				$cmp = isset( $s['comparison'] ) ? $s['comparison'] : 'exact';
				if ( 'exact' !== $cmp ) {
					continue; // Only exact matches are safe to auto-rewrite.
				}
				$key = self::norm_rm_path( $s['pattern'] );
				if ( '' !== $key && ! isset( self::$rm_map[ $key ] ) ) {
					self::$rm_map[ $key ] = array( 'to' => $r['url_to'], 'code' => (int) $r['header_code'] );
				}
			}
		}
		return self::$rm_map;
	}

	protected static function norm_rm_path( $url_or_pattern ) {
		$p = (string) $url_or_pattern;
		if ( false !== strpos( $p, '://' ) ) {
			$p = (string) wp_parse_url( $p, PHP_URL_PATH );
		}
		$p = rawurldecode( $p );
		return strtolower( trim( $p, '/' ) );
	}

	/**
	 * If $url is an internal link whose path is a Rank Math redirect source,
	 * return its true final destination (chained through further RM redirects).
	 * The Rank Math record is left completely untouched.
	 */
	protected static function rank_math_lookup( $url ) {
		$map = self::rank_math_map();
		if ( empty( $map ) ) {
			return null;
		}
		$home = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( $host && $home && $host !== $home ) {
			return null; // Internal links only.
		}
		$key = self::norm_rm_path( $url );
		if ( '' === $key || ! isset( $map[ $key ] ) ) {
			return null;
		}
		$code = $map[ $key ]['code'];
		$to   = $map[ $key ]['to'];
		$seen = array( $key );
		for ( $i = 0; $i < 10; $i++ ) {
			$k = self::norm_rm_path( $to );
			if ( '' === $k || ! isset( $map[ $k ] ) || in_array( $k, $seen, true ) ) {
				break;
			}
			$seen[] = $k;
			$to     = $map[ $k ]['to'];
		}
		return array( 'code' => $code ? $code : 301, 'to' => $to );
	}

	public static function check_url( $url, $settings = null ) {
		// Per-request memo: the same URL repeated across items in a batch is
		// checked exactly once. Network failures (code 0) are never memoised.
		static $memo = array();
		if ( isset( $memo[ $url ] ) ) {
			return $memo[ $url ];
		}
		$res = self::check_url_raw( $url, $settings );
		if ( is_array( $res ) && ! empty( $res['code'] ) ) {
			$memo[ $url ] = $res;
		}
		return $res;
	}

	protected static function check_url_raw( $url, $settings = null ) {
		if ( null === $settings ) {
			$settings = MEGOLINU_Settings::get();
		}

		// Internal Rank Math redirect? Resolve its destination straight from the
		// table — exact, instant, and without ever touching the redirect record.
		// The front-end link is rewritten to the final 200 target while Rank Math
		// keeps redirecting outside visitors.
		$rm = self::rank_math_lookup( $url );
		if ( $rm ) {
			// Trust the mapped destination only after verifying it actually exists;
			// a Rank Math redirect pointing at a deleted page must never become the
			// rewrite target. When unverifiable, fall through to the real HTTP check.
			$ok      = false;
			$to      = (string) $rm['to'];
			$to_host = strtolower( (string) wp_parse_url( $to, PHP_URL_HOST ) );
			$to_path = (string) wp_parse_url( $to, PHP_URL_PATH );
			$home_h  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			if ( $to_host && $to_host !== $home_h ) {
				$ok = true; // external target: let the rewrite happen, HTTP truth is theirs.
			} elseif ( 0 === strpos( $to_path, '/wp-content/uploads/' ) ) {
				$up = wp_upload_dir();
				$ok = file_exists( $up['basedir'] . rawurldecode( substr( $to_path, strlen( '/wp-content/uploads' ) ) ) );
			} elseif ( '' === $to_path || '/' === $to_path ) {
				$ok = true; // homepage.
			} else {
				$ok = ( url_to_postid( $to ) > 0 );
				if ( ! $ok ) {
					$t = get_term_by( 'slug', rawurldecode( basename( untrailingslashit( $to_path ) ) ), 'category' );
					$ok = ( $t && ! is_wp_error( $t ) );
				}
			}
			if ( $ok ) {
				return array( 'code' => $rm['code'], 'final_url' => $rm['to'], 'final_code' => 200 );
			}
		}
		// Internal /wp-content/uploads/ files: verify on the FILESYSTEM instead of
		// HTTP. This removes hundreds of self-requests per scan (which can trip the
		// CDN's anti-DDoS and lock real visitors behind a bot challenge).
		$home_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$u_host    = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$u_path    = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( $u_host === $home_host && 0 === strpos( $u_path, '/wp-content/uploads/' ) ) {
			$up   = wp_upload_dir();
			$rel  = rawurldecode( substr( $u_path, strlen( '/wp-content/uploads' ) ) );
			$file = $up['basedir'] . $rel;
			if ( file_exists( $file ) ) {
				return array( 'code' => 200, 'final_url' => '', 'final_code' => 200 );
			}
			return array( 'code' => 404, 'final_url' => '', 'final_code' => 404 );
		}
		// Gentle pacing so the remaining HTTP checks never look like an attack.
		usleep( 150000 );
		$timeout = (int) $settings['http_timeout'];
		$base    = array(
			'timeout'     => $timeout,
			'redirection' => 0,
			'sslverify'   => false,
			'user-agent'  => 'MegopLinkShaper/' . MEGOLINU_VERSION . '; ' . home_url( '/' ),
		);
		$browser_ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/125.0 Safari/537.36';

		$resp = wp_remote_head( $url, $base );
		$code = is_wp_error( $resp ) ? 0 : (int) wp_remote_retrieve_response_code( $resp );

		// Fallback to GET for HEAD-hostile servers.
		if ( is_wp_error( $resp ) || in_array( $code, array( 0, 403, 404, 405, 429, 500, 503 ), true ) ) {
			$resp = wp_remote_get( $url, $base );
			if ( ! is_wp_error( $resp ) ) {
				$code = (int) wp_remote_retrieve_response_code( $resp );
			}
		}

		// One retry on network failure (code 0): transient timeouts on slow external
		// hosts made items appear and disappear between consecutive scans.
		if ( 0 === $code ) {
			$resp = wp_remote_get( $url, array_merge( $base, array( 'user-agent' => $browser_ua ) ) );
			if ( ! is_wp_error( $resp ) ) {
				$code = (int) wp_remote_retrieve_response_code( $resp );
			}
		}

		// Re-verify a 4xx with a browser-like UA (kills bot-block false positives).
		if ( ! empty( $settings['verify_404'] ) && in_array( $code, array( 401, 403, 404, 429 ), true ) ) {
			$resp2 = wp_remote_get( $url, array_merge( $base, array( 'user-agent' => $browser_ua, 'headers' => array( 'Accept' => 'text/html,application/xhtml+xml' ) ) ) );
			if ( ! is_wp_error( $resp2 ) ) {
				$c2 = (int) wp_remote_retrieve_response_code( $resp2 );
				if ( $c2 && $c2 < 400 ) {
					$code = $c2;
					$resp = $resp2;
				}
			}
		}

		if ( is_wp_error( $resp ) ) {
			return array( 'code' => 0, 'final_url' => '', 'final_code' => 0 );
		}

		$final_url  = '';
		$final_code = $code;
		if ( in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
			// Resolving where a redirect ends is DETECTION, and detection is not
			// optional. This block used to sit behind $settings['follow_redirects'],
			// a switch whose own label reads "Rewrite 301/302 to final 200
			// destination" - a repair switch. With it off, final_url stayed empty,
			// classify() had nothing to judge, and every 3xx link on the site was
			// reported as healthy. The chain is now always followed; the setting
			// only decides whether the link is rewritten afterwards.
			$first_loc = wp_remote_retrieve_header( $resp, 'location' );
			if ( is_array( $first_loc ) ) {
				$first_loc = end( $first_loc );
			}
			$fargs  = array_merge( $base, array( 'redirection' => 10 ) );
			$follow = wp_remote_head( $url, $fargs );
			if ( is_wp_error( $follow ) || (int) wp_remote_retrieve_response_code( $follow ) >= 400 ) {
				$follow = wp_remote_get( $url, $fargs );
			}
			if ( ! is_wp_error( $follow ) ) {
				$final_code = (int) wp_remote_retrieve_response_code( $follow );
				$final_url  = self::resolve_final_url( $follow, $url );
			}
			// Following can fail on some servers / non-ASCII URLs. Fall back to the
			// Location header we already hold so the link is still reported with a
			// target instead of being lost. The old code also forced final_code to
			// 200 here, which turned every unverifiable hop into a "healthy
			// redirect"; an unreached destination is now left as 0 = unverified and
			// classify() reports the row as manual rather than inventing a 200.
			if ( ( '' === $final_url || $final_url === $url ) && $first_loc ) {
				$final_url = self::abs_url( $first_loc, $url );
				if ( is_wp_error( $follow ) ) {
					$final_code = 0;
				}
			}
		}
		return array( 'code' => $code, 'final_url' => $final_url, 'final_code' => $final_code );
	}

	protected static function resolve_final_url( $resp, $fallback ) {
		if ( isset( $resp['http_response'] ) && is_object( $resp['http_response'] ) && method_exists( $resp['http_response'], 'get_response_object' ) ) {
			$obj = $resp['http_response']->get_response_object();
			if ( $obj && ! empty( $obj->url ) ) {
				return $obj->url;
			}
			if ( $obj && ! empty( $obj->history ) ) {
				$last = end( $obj->history );
				if ( $last && ! empty( $last->url ) ) {
					return $last->url;
				}
			}
		}
		$loc = wp_remote_retrieve_header( $resp, 'location' );
		if ( is_array( $loc ) ) { $loc = end( $loc ); }
		if ( ! $loc ) { return $fallback; }
		return self::abs_url( $loc, $fallback );
	}

	/**
	 * Turn a possibly relative Location header into an absolute URL, resolved
	 * against the URL that produced it. Shared by the follow path and by the
	 * single-hop fallback, so a redirect target is never stored as a bare path.
	 */
	protected static function abs_url( $loc, $fallback ) {
		$loc = trim( (string) $loc );
		if ( '' === $loc ) { return $fallback; }
		if ( 0 === strpos( $loc, '//' ) ) {
			$scheme = wp_parse_url( $fallback, PHP_URL_SCHEME );
			$loc    = ( $scheme ? $scheme : 'https' ) . ':' . $loc;
		} elseif ( '/' === substr( $loc, 0, 1 ) ) {
			$pr = wp_parse_url( $fallback );
			if ( empty( $pr['host'] ) ) { return $fallback; }
			$loc = $pr['scheme'] . '://' . $pr['host'] . ( isset( $pr['port'] ) ? ':' . $pr['port'] : '' ) . $loc;
		} elseif ( false === strpos( $loc, '://' ) ) {
			$pr = wp_parse_url( $fallback );
			if ( empty( $pr['host'] ) ) { return $fallback; }
			$dir = isset( $pr['path'] ) ? preg_replace( '#/[^/]*$#', '/', $pr['path'] ) : '/';
			$loc = $pr['scheme'] . '://' . $pr['host'] . ( isset( $pr['port'] ) ? ':' . $pr['port'] : '' ) . $dir . $loc;
		}
		return $loc;
	}

	/* ------------------------- Fixing (with backup) ------------------------- */

	public static function apply_fix( $row ) {
		if ( in_array( $row['action'], array( 'manual', 'ignore' ), true ) ) {
			return false; // Manual-only / ignored; never auto-modify.
		}

		$field = isset( $row['field'] ) ? $row['field'] : 'post_content';

		if ( 'term' === $row['source_kind'] ) {
			$term = get_term( $row['source_id'] );
			if ( ! $term || is_wp_error( $term ) ) {
				return false;
			}
			$content = (string) $term->description;
			$new     = self::transform( $content, $row, 'post_content' );
			if ( $new === $content ) {
				return false;
			}
			self::backup_once( $row['source_id'], 'term_description', $content, $term->taxonomy );
			$res = wp_update_term( $row['source_id'], $term->taxonomy, array( 'description' => wp_slash( $new ) ) );
			return ! is_wp_error( $res );
		}

		if ( 'elementor_data' === $field ) {
			$raw = get_post_meta( $row['source_id'], '_elementor_data', true );
			$str = is_string( $raw ) ? $raw : wp_json_encode( $raw );
			$new = self::transform_json( $str, $row );
			if ( $new === $str ) {
				return false;
			}
			self::backup_once( $row['source_id'], 'elementor_data', $str );
			update_post_meta( $row['source_id'], '_elementor_data', wp_slash( $new ) );
			self::flush_elementor( $row['source_id'] );
			return true;
		}

		if ( 'post_excerpt' === $field ) {
			$post = get_post( $row['source_id'] );
			if ( ! $post ) {
				return false;
			}
			$content = (string) $post->post_excerpt;
			$new     = self::transform( $content, $row, 'post_content' );
			if ( $new === $content ) {
				return false;
			}
			self::backup_once( $row['source_id'], 'post_excerpt', $content );
			$res = wp_update_post( array( 'ID' => $row['source_id'], 'post_excerpt' => wp_slash( $new ) ), true );
			return ! is_wp_error( $res );
		}
		// Standard post_content.
		$post = get_post( $row['source_id'] );
		if ( ! $post ) {
			return false;
		}
		$content = (string) $post->post_content;
		$new     = self::transform( $content, $row, 'post_content' );
		if ( $new === $content ) {
			return false;
		}
		self::backup_once( $row['source_id'], 'post_content', $content );
		$res = wp_update_post( array( 'ID' => $row['source_id'], 'post_content' => wp_slash( $new ) ), true );
		return ! is_wp_error( $res );
	}

	protected static function transform( $content, $row, $field ) {
		// Repairs act on the string that is actually in the content. A link stored
		// as /product/x/ was checked as https://site/product/x/, and searching the
		// content for the absolute form would find nothing at all.
		if ( ! empty( $row['raw_url'] ) ) {
			$row['url'] = $row['raw_url'];
		}
		if ( 'broken' === $row['action'] ) {
			$settings = MEGOLINU_Settings::get();
			$is_image = (bool) preg_match( '#\\.(?:png|jpe?g|gif|webp|svg|bmp|avif)(?=["?]|$)#i', $row['url'] );
			if ( $is_image && ! empty( $settings['remove_broken_images'] ) ) {
				// Remove the broken <img> tag itself, then unwrap any anchor around it.
				$re  = '#<img\b[^>]*?' . preg_quote( $row['url'], '#' ) . '[^>]*?>#i';
				$new = preg_replace( $re, '', $content );
				if ( null !== $new && $new !== $content ) {
					return self::unwrap_anchor( $new, $row['url'] );
				}
			}
			$out = self::unwrap_anchor( $content, $row['url'] );
			if ( $out !== $content ) { return $out; }
			// Fallback: blank the exact quoted occurrence (src attributes, block attrs).
			$pairs = array( $row['url'] );
			if ( false !== strpos( $row['url'], '&' ) ) {
				$pairs[] = str_replace( '&', '&amp;', $row['url'] );
				$pairs[] = str_replace( '&', '&#038;', $row['url'] );
			}
			foreach ( $pairs as $pu ) {
				$out = str_replace( array( '"' . $pu . '"', "'" . $pu . "'" ), array( '""', "''" ), $out );
			}
			return $out;
		}
		if ( 'blacklist' === $row['action'] ) {
			return self::remove_anchor( $content, $row['url'] );
		}
		if ( 'redirect' === $row['action'] && ! empty( $row['final_url'] ) ) {
			// Never rewrite to a non-absolute target.
			if ( 0 !== strpos( $row['final_url'], 'http' ) ) { return $content; }
			$to = esc_url_raw( $row['final_url'] );
			// House style is preserved: a link the author wrote as /path/ is
			// rewritten as /path/, not turned into an absolute URL. The target was
			// verified in absolute form first; only the spelling changes here.
			if ( '/' === substr( $row['url'], 0, 1 ) && 0 !== strpos( $row['url'], '//' ) ) {
				$fh = strtolower( (string) wp_parse_url( $to, PHP_URL_HOST ) );
				$hh = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
				if ( $fh && $fh === $hh ) {
					$pp  = wp_parse_url( $to );
					$rel = isset( $pp['path'] ) && '' !== $pp['path'] ? $pp['path'] : '/';
					if ( isset( $pp['query'] ) && '' !== $pp['query'] ) {
						$rel .= '?' . $pp['query'];
					}
					if ( isset( $pp['fragment'] ) && '' !== $pp['fragment'] ) {
						$rel .= '#' . $pp['fragment'];
					}
					$to = $rel;
				}
			}
			$new = self::replace_href( $content, $row['url'], $to );
			// Sync media src attributes, inline url(...) styles and Gutenberg
			// block-comment JSON attrs so HTML and block attributes stay valid.
			$pairs = array( array( $row['url'], $to ) );
			if ( false !== strpos( $row['url'], '&' ) ) {
				$pairs[] = array( str_replace( '&', '&amp;', $row['url'] ), str_replace( '&', '&amp;', $to ) );
				$pairs[] = array( str_replace( '&', '&#038;', $row['url'] ), str_replace( '&', '&#038;', $to ) );
			}
			foreach ( $pairs as $pr ) {
				$new = str_replace( '"' . $pr[0] . '"', '"' . $pr[1] . '"', $new );
				$new = str_replace( "'" . $pr[0] . "'", "'" . $pr[1] . "'", $new );
				$new = str_replace( 'url(' . $pr[0] . ')', 'url(' . $pr[1] . ')', $new );
			}
			// JSON-escaped storage inside block comments (\/ or \uXXXX).
			$fin = trim( json_encode( $row['url'] ), '"' );
			if ( $fin !== $row['url'] ) {
				$new = str_replace( '"' . $fin . '"', '"' . trim( json_encode( $to ), '"' ) . '"', $new );
			}
			return $new;
		}
		return $content;
	}

	/**
	 * Find the leaf IMAGE widget whose image source equals $url; return its
	 * Elementor element id, or '' if the url is not on a standalone image widget.
	 */
	protected static function elementor_find_image_widget( $nodes, $url ) {
		if ( ! is_array( $nodes ) ) { return ''; }
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) ) { continue; }
			$is_widget  = ( isset( $node['elType'] ) && 'widget' === $node['elType'] );
			$is_image_w = ( $is_widget && isset( $node['widgetType'] ) && in_array( $node['widgetType'], array( 'image', 'theme-post-featured-image' ), true ) );
			$has_kids   = ( isset( $node['elements'] ) && is_array( $node['elements'] ) && count( $node['elements'] ) );
			if ( $is_image_w && ! $has_kids && isset( $node['settings']['image']['url'] ) && $node['settings']['image']['url'] === $url && isset( $node['id'] ) ) {
				return $node['id'];
			}
			if ( $has_kids ) {
				$found = self::elementor_find_image_widget( $node['elements'], $url );
				if ( '' !== $found ) { return $found; }
			}
		}
		return '';
	}

	/**
	 * Remove the balanced {...} JSON object containing $needle from the raw
	 * string (string-aware brace matching), preserving all escaping/format.
	 * Also eats one adjacent comma so the surrounding array stays valid.
	 */
	protected static function json_remove_object_with( $json, $needle ) {
		$pos = strpos( $json, $needle );
		if ( false === $pos ) { return $json; }
		$open = strrpos( substr( $json, 0, $pos ), '{' );
		if ( false === $open ) { return $json; }
		$depth = 0; $in_str = false; $esc = false; $close = -1; $len = strlen( $json );
		for ( $i = $open; $i < $len; $i++ ) {
			$ch = $json[ $i ];
			if ( $in_str ) {
				if ( $esc ) { $esc = false; }
				elseif ( '\\' === $ch ) { $esc = true; }
				elseif ( '"' === $ch ) { $in_str = false; }
				continue;
			}
			if ( '"' === $ch ) { $in_str = true; continue; }
			if ( '{' === $ch ) { $depth++; }
			elseif ( '}' === $ch ) { $depth--; if ( 0 === $depth ) { $close = $i; break; } }
		}
		if ( $close < 0 ) { return $json; }
		$a = $open; $bnd = $close + 1;
		if ( $a > 0 && ',' === $json[ $a - 1 ] ) { $a--; }
		elseif ( $bnd < $len && ',' === $json[ $bnd ] ) { $bnd++; }
		return substr( $json, 0, $a ) . substr( $json, $bnd );
	}

	protected static function transform_json( $json, $row ) {
		if ( 'redirect' === $row['action'] && ! empty( $row['final_url'] ) ) {
			$from = $row['url'];
			$to   = esc_url_raw( $row['final_url'] );
			if ( 0 !== strpos( $to, 'http' ) ) { return $json; }
			// Replace ONLY exact URL matches by requiring a JSON delimiter after the
			// URL: quote, backslash (start of an escaped quote in embedded HTML),
			// comma, ] or }. Prevents 'aparat.com' matching 'aparat.com/v/jek20'.
			$tail     = '(?=[",\]\})\s]|\\\\")';
			$from_esc = str_replace( '/', '\\/', $from );
			$to_esc   = str_replace( '/', '\\/', $to );
			$json = preg_replace( '#' . preg_quote( $from_esc, '#' ) . $tail . '#', $to_esc, $json );
			$json = preg_replace( '#' . preg_quote( $from, '#' ) . $tail . '#', $to, $json );
			// \uXXXX-escaped storage (non-latin URLs).
			$from_in = trim( json_encode( $from ), '"' );
			$to_in   = trim( json_encode( $to ), '"' );
			if ( $from_in !== $from_esc ) {
				$json = preg_replace( '#' . preg_quote( $from_in, '#' ) . $tail . '#', $to_in, $json );
			}
			// Entity-encoded storage inside embedded HTML (& stored as &amp;).
			if ( false !== strpos( $from, '&' ) ) {
				$from_amp = str_replace( '&', '&amp;', $from_esc );
				$to_amp   = str_replace( '&', '&amp;', $to_esc );
				$json = preg_replace( '#' . preg_quote( $from_amp, '#' ) . $tail . '#', $to_amp, $json );
			}
		}
		if ( 'broken' === $row['action'] ) {
			$settings = MEGOLINU_Settings::get();
			$url      = $row['url'];
			$url_esc  = str_replace( '/', '\\/', $url );
			$is_image = (bool) preg_match( '#\\.(?:png|jpe?g|gif|webp|svg|bmp|avif)(?=["?\\\\]|$)#i', $url );
			$enc      = json_encode( $url );   // "URL" with \/ and \uXXXX escaping, incl. quotes
			$inner    = trim( $enc, '"' );     // escaped URL without the surrounding quotes
			if ( $is_image && ! empty( $settings['remove_broken_images'] ) ) {
				// (a) Standalone image widget -> remove the whole widget object.
				$decoded = json_decode( $json, true );
				if ( is_array( $decoded ) ) {
					$wid = self::elementor_find_image_widget( $decoded, $url );
					if ( '' !== $wid ) {
						$cut = self::json_remove_object_with( $json, '"id":"' . $wid . '"' );
						if ( '' !== $cut && $cut !== $json ) { return $cut; }
					}
				}
				// (b) <img> tag inside embedded HTML (text-editor / tab widgets) -> drop the tag.
				$img_re = '#<img\b[^>]*?' . preg_quote( $inner, '#' ) . '[^>]*?>#i';
				$cut    = preg_replace( $img_re, '', $json );
				if ( null !== $cut && $cut !== $json ) { return $cut; }
			}
			// Blank the URL value. Handles plain JSON values ("URL") and attribute
			// values inside embedded HTML (\"URL\").
			$json = str_replace( $enc, '""', $json );
			$json = str_replace( '\\"' . $inner . '\\"', '\\"\\"', $json );
			$json = str_replace( '"' . $url_esc . '"', '""', $json );
			$json = str_replace( '\\"' . $url_esc . '\\"', '\\"\\"', $json );
			$json = str_replace( '"' . $url . '"', '""', $json );
			// Entity-encoded storage (& as &amp;) inside embedded HTML.
			if ( false !== strpos( $url, '&' ) ) {
				$inner_amp = str_replace( '&', '&amp;', $inner );
				$json = str_replace( '\\"' . $inner_amp . '\\"', '\\"\\"', $json );
				$esc_amp = str_replace( '&', '&amp;', $url_esc );
				$json = str_replace( '\\"' . $esc_amp . '\\"', '\\"\\"', $json );
			}
			// CSS url(...) references inside custom_css strings.
			$json = str_replace( 'url(' . $url_esc . ')', 'url()', $json );
			$json = str_replace( 'url(' . $url . ')', 'url()', $json );
			// srcset entries: URL + size descriptor, space-delimited inside one attribute.
			$json = preg_replace( '#' . preg_quote( $url_esc, '#' ) . '\s+\d+[wx],?\s*#', '', $json );
			$json = preg_replace( '#' . preg_quote( $url, '#' ) . '\s+\d+[wx],?\s*#', '', $json );
		}
		if ( 'blacklist' === $row['action'] ) {
			// There is no <a> tag inside Elementor JSON; the URL is a widget setting.
			// Blank the URL value (both raw and escaped) so the link is removed but the
			// widget/text stays intact and the JSON structure is never corrupted.
			$from     = $row['url'];
			$from_esc = str_replace( '/', '\\/', $from );
			$enc      = json_encode( $from );
			$inner    = trim( $enc, '"' );
			$json     = str_replace( $enc, '""', $json );
			$json     = str_replace( '\\"' . $inner . '\\"', '\\"\\"', $json );
			$json     = str_replace( '"' . $from_esc . '"', '""', $json );
			$json     = str_replace( '\\"' . $from_esc . '\\"', '\\"\\"', $json );
			$json     = str_replace( '"' . $from . '"', '""', $json );
			if ( false !== strpos( $from, '&' ) ) {
				$amp  = str_replace( '&', '&amp;', $inner );
				$json = str_replace( '\\"' . $amp . '\\"', '\\"\\"', $json );
			}
			$json = str_replace( 'url(' . $from_esc . ')', 'url()', $json );
			$json = str_replace( 'url(' . $from . ')', 'url()', $json );
		}
		return $json;
	}

	public static function unwrap_anchor( $content, $url ) {
		$variants = array( $url );
		if ( false !== strpos( $url, '&' ) ) {
			$variants[] = str_replace( '&', '&amp;', $url );
			$variants[] = str_replace( '&', '&#038;', $url );
		}
		foreach ( $variants as $v ) {
			$qv  = preg_quote( $v, '#' );
			$new = preg_replace( '#<a\b[^>]*\bhref\s*=\s*("|\')' . $qv . '\1[^>]*>(.*?)</a>#is', '$2', $content );
			if ( null !== $new && $new !== $content ) { return $new; }
		}
		return $content;
	}

	/**
	 * Remove the entire anchor including its inner text (blacklist behaviour).
	 */
	public static function remove_anchor( $content, $url ) {
		$variants = array( $url );
		if ( false !== strpos( $url, '&' ) ) {
			$variants[] = str_replace( '&', '&amp;', $url );
			$variants[] = str_replace( '&', '&#038;', $url );
		}
		foreach ( $variants as $v ) {
			$qv  = preg_quote( $v, '#' );
			$new = preg_replace( '#<a\b[^>]*\bhref\s*=\s*("|\')' . $qv . '\1[^>]*>(.*?)</a>#is', '', $content );
			if ( null !== $new && $new !== $content ) { return $new; }
		}
		return $content;
	}

	public static function replace_href( $content, $from, $to ) {
		$to      = esc_url_raw( $to );
		$to_safe = str_replace( '$', '\$', $to );
		// WordPress stores & inside href attributes as &amp; (or &#038;). Try the
		// raw form first, then each entity form, and keep the stored style in the
		// replacement so the content stays consistent.
		$pairs = array( array( $from, $to_safe ) );
		if ( false !== strpos( $from, '&' ) ) {
			$pairs[] = array( str_replace( '&', '&amp;', $from ), str_replace( '&', '&amp;', $to_safe ) );
			$pairs[] = array( str_replace( '&', '&#038;', $from ), str_replace( '&', '&#038;', $to_safe ) );
		}
		foreach ( $pairs as $pr ) {
			$q   = preg_quote( $pr[0], '#' );
			$new = preg_replace( '#(<a\b[^>]*\bhref\s*=\s*("|\'))' . $q . '(\2)#is', '${1}' . $pr[1] . '${3}', $content );
			if ( null !== $new && $new !== $content ) { return $new; }
		}
		return $content;
	}
	protected static function backup_once( $id, $field, $original, $taxonomy = '' ) {
		$all = get_option( MEGOLINU_STATE_OPTION . '_backups', array() );
		if ( ! is_array( $all ) ) {
			$all = array();
		}
		$key = $id . ':' . $field;
		if ( isset( $all[ $key ] ) ) {
			return;
		}
		// The original content is stored next to the object it belongs to, so the
		// index option stays small no matter how many items are fixed.
		$meta_key = '_megolinu_bk_' . $field;
		if ( 'term_description' === $field ) {
			update_term_meta( (int) $id, $meta_key, wp_slash( $original ) );
		} else {
			update_post_meta( (int) $id, $meta_key, wp_slash( $original ) );
		}
		$all[ $key ] = array(
			'id'       => (int) $id,
			'field'    => $field,
			'taxonomy' => $taxonomy,
			'time'     => time(),
			'in_meta'  => 1,
		);
		update_option( MEGOLINU_STATE_OPTION . '_backups', $all, false );
	}

	/**
	 * Read the stored original for one backup entry.
	 * Entries created before 5.2.0 keep the payload inline; both are supported.
	 */
	protected static function backup_payload( $b ) {
		if ( array_key_exists( 'original', $b ) ) {
			return $b['original'];
		}
		$meta_key = '_megolinu_bk_' . $b['field'];
		return ( 'term_description' === $b['field'] )
			? get_term_meta( (int) $b['id'], $meta_key, true )
			: get_post_meta( (int) $b['id'], $meta_key, true );
	}

	/**
	 * Drop the stored original once it has been restored.
	 */
	protected static function backup_clear( $b ) {
		$meta_key = '_megolinu_bk_' . $b['field'];
		if ( 'term_description' === $b['field'] ) {
			delete_term_meta( (int) $b['id'], $meta_key );
		} else {
			delete_post_meta( (int) $b['id'], $meta_key );
		}
	}

	/**
	 * Undo a SINGLE fixed row by its result id. Restores only that row's backup
	 * (source_id:field), removes that backup entry, and marks the row not-fixed.
	 * Returns 1 on success, 0 if nothing was restored.
	 */
	public static function undo_one( $row_id ) {
		$results = self::get_results();
		$target  = null;
		foreach ( $results as $r ) {
			if ( isset( $r['id'] ) && $r['id'] === $row_id ) { $target = $r; break; }
		}
		if ( ! $target ) { return 0; }
		$field = isset( $target['field'] ) ? $target['field'] : 'post_content';
		$key   = $target['source_id'] . ':' . $field;
		$all   = get_option( MEGOLINU_STATE_OPTION . '_backups', array() );
		if ( ! is_array( $all ) || ! isset( $all[ $key ] ) ) { return 0; }
		$b        = $all[ $key ];
		$original = self::backup_payload( $b );
		if ( '' === $original || null === $original ) { return 0; }
		$done = false;
		if ( 'post_content' === $b['field'] ) {
			$done = ! is_wp_error( wp_update_post( array( 'ID' => $b['id'], 'post_content' => wp_slash( $original ) ), true ) );
		} elseif ( 'post_excerpt' === $b['field'] ) {
			$done = ! is_wp_error( wp_update_post( array( 'ID' => $b['id'], 'post_excerpt' => wp_slash( $original ) ), true ) );
		} elseif ( 'elementor_data' === $b['field'] ) {
			update_post_meta( $b['id'], '_elementor_data', wp_slash( $original ) );
			self::flush_elementor( $b['id'] );
			$done = true;
		} elseif ( 'term_description' === $b['field'] && $b['taxonomy'] ) {
			$done = ! is_wp_error( wp_update_term( $b['id'], $b['taxonomy'], array( 'description' => wp_slash( $original ) ) ) );
		}
		if ( ! $done ) { return 0; }
		self::backup_clear( $b );
		// Remove just this backup entry.
		unset( $all[ $key ] );
		if ( empty( $all ) ) { delete_option( MEGOLINU_STATE_OPTION . '_backups' ); }
		else { update_option( MEGOLINU_STATE_OPTION . '_backups', $all, false ); }
		// Mark matching result rows (same source_id:field) as not-fixed.
		foreach ( $results as &$rr ) {
			$rf = isset( $rr['field'] ) ? $rr['field'] : 'post_content';
			if ( $rr['source_id'] === $b['id'] && $rf === $b['field'] ) { $rr['fixed'] = false; }
		}
		unset( $rr );
		self::save_results( $results );
		return 1;
	}

	public static function undo_all() {
		$all = get_option( MEGOLINU_STATE_OPTION . '_backups', array() );
		if ( ! is_array( $all ) || empty( $all ) ) {
			return 0;
		}
		$n = 0;
		foreach ( $all as $b ) {
			$original = self::backup_payload( $b );
			if ( '' === $original || null === $original ) {
				continue;
			}
			$ok = false;
			if ( 'post_content' === $b['field'] ) {
				$ok = ! is_wp_error( wp_update_post( array( 'ID' => $b['id'], 'post_content' => wp_slash( $original ) ), true ) );
			} elseif ( 'post_excerpt' === $b['field'] ) {
				$ok = ! is_wp_error( wp_update_post( array( 'ID' => $b['id'], 'post_excerpt' => wp_slash( $original ) ), true ) );
			} elseif ( 'elementor_data' === $b['field'] ) {
				update_post_meta( $b['id'], '_elementor_data', wp_slash( $original ) );
				self::flush_elementor( $b['id'] );
				$ok = true;
			} elseif ( 'term_description' === $b['field'] && $b['taxonomy'] ) {
				$ok = ! is_wp_error( wp_update_term( $b['id'], $b['taxonomy'], array( 'description' => wp_slash( $original ) ) ) );
			}
			if ( $ok ) {
				self::backup_clear( $b );
				$n++;
			}
		}
		delete_option( MEGOLINU_STATE_OPTION . '_backups' );

		// Mark results as not-fixed again.
		$results = self::get_results();
		foreach ( $results as &$r ) {
			$r['fixed'] = false;
		}
		unset( $r );
		self::save_results( $results );
		return $n;
	}

	protected static function flush_elementor( $post_id ) {
		if ( class_exists( '\Elementor\Plugin' ) ) {
			$p = \Elementor\Plugin::$instance;
			if ( isset( $p->files_manager ) && method_exists( $p->files_manager, 'clear_cache' ) ) {
				$p->files_manager->clear_cache();
			}
		}
		if ( function_exists( 'rocket_clean_post' ) ) {
			rocket_clean_post( $post_id );
		}
	}

	/* ------------------------- Safe preview (diff) ------------------------- */

	/**
	 * Build a before/after preview for a single row without changing anything.
	 * Used to gate Elementor and blacklist fixes behind an explicit confirmation.
	 */
	public static function preview_fix( $row ) {
		$field = isset( $row['field'] ) ? $row['field'] : 'post_content';

		if ( 'elementor_data' === $field ) {
			$raw = get_post_meta( $row['source_id'], '_elementor_data', true );
			$str = is_string( $raw ) ? $raw : wp_json_encode( $raw );
			$new = self::transform_json( $str, $row );
			$note = ( 'blacklist' === $row['action'] )
				? __( 'The link is removed from the Elementor widget. The button/text itself is kept (Elementor layout is not altered).', 'megop-link-nurse' )
				: __( 'The URL is rewritten to its final destination inside the Elementor data.', 'megop-link-nurse' );
			return array(
				'field'   => 'elementor_data',
				'action'  => $row['action'],
				'changed' => ( $new !== $str ),
				'before'  => self::context_snippet( $str, $row['url'] ),
				'after'   => self::context_snippet( $new, ( 'redirect' === $row['action'] ? esc_url_raw( $row['final_url'] ) : '""' ) ),
				'note'    => $note,
			);
		}

		if ( 'term' === $row['source_kind'] ) {
			$term    = get_term( $row['source_id'] );
			$content = ( $term && ! is_wp_error( $term ) ) ? (string) $term->description : '';
		} else {
			$post    = get_post( $row['source_id'] );
			$content = $post ? (string) $post->post_content : '';
		}
		$new  = self::transform( $content, $row, 'post_content' );
		$note = ( 'blacklist' === $row['action'] )
			? __( 'Removes the whole link INCLUDING its anchor text.', 'megop-link-nurse' )
			: ( 'broken' === $row['action']
				? __( 'Removes the link but keeps its anchor text.', 'megop-link-nurse' )
				: __( 'Rewrites the link to its final destination.', 'megop-link-nurse' ) );

		$after = ( 'blacklist' === $row['action'] )
			? __( '(link and its text removed)', 'megop-link-nurse' )
			: self::anchor_snippet( $new, ( 'redirect' === $row['action'] ? esc_url_raw( $row['final_url'] ) : $row['url'] ) );

		return array(
			'field'   => $field,
			'action'  => $row['action'],
			'changed' => ( $new !== $content ),
			'before'  => self::anchor_snippet( $content, $row['url'] ),
			'after'   => $after,
			'note'    => $note,
		);
	}

	protected static function context_snippet( $text, $needle ) {
		$text = (string) $text;
		if ( '' === $needle || '""' === $needle ) {
			return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 200 ) : substr( $text, 0, 200 );
		}
		$pos = strpos( $text, $needle );
		if ( false === $pos ) {
			$needle2 = str_replace( '/', '\/', $needle );
			$pos     = strpos( $text, $needle2 );
			if ( false !== $pos ) {
				$needle = $needle2;
			}
		}
		if ( false === $pos ) {
			return '';
		}
		$start = max( 0, $pos - 70 );
		$snip  = substr( $text, $start, strlen( $needle ) + 140 );
		return ( $start > 0 ? '…' : '' ) . $snip . '…';
	}

	protected static function anchor_snippet( $content, $url ) {
		$q = preg_quote( $url, '#' );
		if ( preg_match( '#<a\b[^>]*\bhref\s*=\s*("|\')' . $q . '\1[^>]*>.*?</a>#is', (string) $content, $m ) ) {
			return $m[0];
		}
		return self::context_snippet( $content, $url );
	}

	/* ------------------------- XLSX export ------------------------- */

	public static function export_xlsx() {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'no_zip', __( 'ZipArchive PHP extension is not available.', 'megop-link-nurse' ) );
		}
		// Housekeeping: keep only the 5 newest report files in uploads.
		$up_hk = wp_upload_dir();
		$old_hk = glob( trailingslashit( $up_hk['basedir'] ) . self::EXPORT_DIR . '/megop-link-report-*.xlsx' );
		if ( is_array( $old_hk ) && count( $old_hk ) > 4 ) {
			usort( $old_hk, function ( $a, $b ) { return filemtime( $b ) - filemtime( $a ); } );
			foreach ( array_slice( $old_hk, 4 ) as $f_hk ) { wp_delete_file( $f_hk ); }
		}
		$results = self::get_results();
		$rows    = array();
		$rows[]  = array(
			__( 'Source', 'megop-link-nurse' ),
			__( 'Type', 'megop-link-nurse' ),
			__( 'Field', 'megop-link-nurse' ),
			__( 'Scope', 'megop-link-nurse' ),
			__( 'Anchor text', 'megop-link-nurse' ),
			__( 'Original URL', 'megop-link-nurse' ),
			__( 'Status', 'megop-link-nurse' ),
			__( 'Action', 'megop-link-nurse' ),
			__( 'Final URL', 'megop-link-nurse' ),
			__( 'Fixed', 'megop-link-nurse' ),
		);
		foreach ( $results as $r ) {
			$rows[] = array(
				$r['source_label'] . ' (#' . $r['source_id'] . ')',
				$r['source_type'],
				isset( $r['field'] ) ? $r['field'] : '',
				isset( $r['scope'] ) ? $r['scope'] : '',
				isset( $r['anchor'] ) ? $r['anchor'] : '',
				$r['url'],
				(string) $r['status_code'],
				$r['action'],
				$r['final_url'],
				! empty( $r['fixed'] ) ? __( 'Yes', 'megop-link-nurse' ) : __( 'No', 'megop-link-nurse' ),
			);
		}

		$upload = wp_upload_dir();
		$dir    = trailingslashit( $upload['basedir'] ) . self::EXPORT_DIR;
		wp_mkdir_p( $dir );
		// Prevent directory listing of generated reports.
		if ( ! file_exists( $dir . '/index.html' ) ) {
			file_put_contents( $dir . '/index.html', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- creating an empty index file in the uploads folder, same pattern core uses.
		}
		// Random suffix: the report carries the site's own link data, and a
		// timestamp-only name is guessable by anyone who knows the folder.
		$path = trailingslashit( $dir ) . 'megop-link-report-' . gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 12, false ) . '.xlsx';

		$zip = new ZipArchive();
		if ( true !== $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return new WP_Error( 'zip_open', __( 'Could not create XLSX file.', 'megop-link-nurse' ) );
		}
		$zip->addFromString( '[Content_Types].xml', self::xlsx_content_types() );
		$zip->addFromString( '_rels/.rels', self::xlsx_root_rels() );
		$zip->addFromString( 'xl/workbook.xml', self::xlsx_workbook() );
		$zip->addFromString( 'xl/_rels/workbook.xml.rels', self::xlsx_workbook_rels() );
		$zip->addFromString( 'xl/styles.xml', self::xlsx_styles() );
		$zip->addFromString( 'xl/worksheets/sheet1.xml', self::xlsx_sheet( $rows ) );
		$zip->close();
		return $path;
	}

	protected static function xlsx_content_types() {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>';
	}
	protected static function xlsx_root_rels() {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>';
	}
	protected static function xlsx_workbook() {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Report" sheetId="1" r:id="rId1"/></sheets></workbook>';
	}
	protected static function xlsx_workbook_rels() {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
	}
	protected static function xlsx_styles() {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFDC661E"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/></cellXfs></styleSheet>';
	}
	protected static function xlsx_sheet( $rows ) {
		$xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
		$r   = 1;
		foreach ( $rows as $row ) {
			$xml .= '<row r="' . $r . '">';
			$c    = 0;
			foreach ( $row as $val ) {
				$style = ( 1 === $r ) ? ' s="1"' : '';
				$xml  .= '<c r="' . self::col_letter( $c ) . $r . '"' . $style . ' t="inlineStr"><is><t xml:space="preserve">' . self::xml_escape( (string) $val ) . '</t></is></c>';
				$c++;
			}
			$xml .= '</row>';
			$r++;
		}
		return $xml . '</sheetData></worksheet>';
	}
	protected static function col_letter( $index ) {
		$l = '';
		$index++;
		while ( $index > 0 ) {
			$m     = ( $index - 1 ) % 26;
			$l     = chr( 65 + $m ) . $l;
			$index = (int) ( ( $index - $m ) / 26 );
		}
		return $l;
	}
	protected static function xml_escape( $s ) {
		return str_replace( array( '&', '<', '>', '"', "'" ), array( '&amp;', '&lt;', '&gt;', '&quot;', '&apos;' ), $s );
	}
}
