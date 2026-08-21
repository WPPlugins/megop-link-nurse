<?php
/**
 * Built-in regression self-test for Megop Link Nurse.
 *
 * Every case below is a bug that actually bit this plugin in production.
 * All cases run purely in memory: no HTTP, no content writes. The only
 * side effect is a settings flag that is flipped and restored for one case.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MEGOLINU_Selftest {

	public static function run() {
		$bs = chr( 92 );
		$c  = array();
		$mm = function ( $n ) { $r = new ReflectionMethod( 'MEGOLINU_Scanner', $n ); $r->setAccessible( true ); return $r; };
		$ex = $mm( 'extract_links' );
		$tj = $mm( 'transform_json' );
		$tr = $mm( 'transform' );
		$st = MEGOLINU_Settings::get();
		$add = function ( $name, $pass ) use ( &$c ) { $c[] = array( 'name' => $name, 'pass' => (bool) $pass ); };

		// 1. Escaped-slash URLs must be extracted whole (not cut at the backslash).
		$L = $ex->invoke( null, '{"u":"https:' . $bs . '/' . $bs . '/example.com' . $bs . '/v' . $bs . '/k1"}', $st, 'elementor_data' );
		$add( 'extract_escaped_slashes', in_array( 'https://example.com/v/k1', $L, true ) );

		// 2. \uXXXX filenames decode to real UTF-8.
		$L = $ex->invoke( null, '{"mp3":"https:' . $bs . '/' . $bs . '/example.com' . $bs . '/01_' . $bs . 'u0645' . $bs . 'u0646.mp3"}', $st, 'elementor_data' );
		$add( 'extract_unicode_filename', in_array( 'https://example.com/01_' . "\xd9\x85\xd9\x86" . '.mp3', $L, true ) );

		// 3. Embedded-HTML attribute ends at the escaped quote.
		$L = $ex->invoke( null, '{"e":"<img src=' . $bs . '"https:' . $bs . '/' . $bs . '/example.com' . $bs . '/x.jpg' . $bs . '" alt=' . $bs . '"y' . $bs . '">"}', $st, 'elementor_data' );
		$add( 'extract_stops_at_escaped_quote', in_array( 'https://example.com/x.jpg', $L, true ) );

		// 4. Bare URL in a paragraph must not swallow the closing tag.
		$L = $ex->invoke( null, '{"e":"<p>https:' . $bs . '/' . $bs . '/example.com' . $bs . '/f.mp3<' . $bs . '/p>"}', $st, 'elementor_data' );
		$ok = false; foreach ( $L as $u ) { if ( 'https://example.com/f.mp3' === $u ) { $ok = true; } if ( false !== strpos( $u, '<' ) ) { $ok = false; break; } }
		$add( 'extract_stops_at_angle', $ok );

		// 5. HTML entities in embedded URLs are normalised (&amp; -> &).
		$L = $ex->invoke( null, '{"e":"<a href=' . $bs . '"https:' . $bs . '/' . $bs . '/example.com' . $bs . '/p?x=1&amp;y=2' . $bs . '">t<' . $bs . '/a>"}', $st, 'elementor_data' );
		$add( 'extract_decodes_amp', in_array( 'https://example.com/p?x=1&y=2', $L, true ) );

		// 6. CSS url(...) captures drop the trailing );
		$L = $ex->invoke( null, '{"custom_css":"src: url(https:' . $bs . '/' . $bs . '/example.com' . $bs . '/f.woff);"}', $st, 'elementor_data' );
		$ok = true; foreach ( $L as $u ) { if ( false !== strpos( $u, ')' ) || false !== strpos( $u, ';' ) ) { $ok = false; } }
		$add( 'extract_strips_css_url_tail', $ok );

		// 7. Rewriting a bare domain must never corrupt a longer sibling URL.
		$j = '{"u":"https:' . $bs . '/' . $bs . '/exampleprefix.com","v":"https:' . $bs . '/' . $bs . '/exampleprefix.com' . $bs . '/v' . $bs . '/k"}';
		$o = $tj->invoke( null, $j, array( 'action' => 'redirect', 'url' => 'https://exampleprefix.com', 'final_url' => 'https://exampleprefix.com/home' ) );
		$add( 'redirect_prefix_safe', false !== strpos( $o, 'exampleprefix.com' . $bs . '/home"' ) && false === strpos( $o, 'home' . $bs . '/v' ) );

		// 8. href inside embedded HTML (backslash-quote boundary) is rewritten.
		$j = '{"e":"<a href=' . $bs . '"https:' . $bs . '/' . $bs . '/example.com' . $bs . '/old' . $bs . '">t<' . $bs . '/a>"}';
		$o = $tj->invoke( null, $j, array( 'action' => 'redirect', 'url' => 'https://example.com/old', 'final_url' => 'https://example.com/new' ) );
		$add( 'redirect_embedded_attr', false !== strpos( $o, $bs . '/new' ) && false === strpos( $o, $bs . '/old' ) );

		// 9. srcset entries (space boundary) are rewritten.
		$A = 'https:' . $bs . '/' . $bs . '/example.com' . $bs . '/i.jpg';
		$j = '{"e":"<img srcset=' . $bs . '"' . $A . ' 480w, ' . $A . ' 960w' . $bs . '">"}';
		$o = $tj->invoke( null, $j, array( 'action' => 'redirect', 'url' => 'https://example.com/i.jpg', 'final_url' => 'https://example.net/i.jpg' ) );
		$add( 'redirect_srcset_space', 2 === substr_count( $o, 'example.net' ) && false === strpos( $o, 'example.com' ) );

		// 10. CSS url(...) boundary is rewritten.
		$j = '{"custom_css":"x{background:url(' . $A . ')}"}';
		$o = $tj->invoke( null, $j, array( 'action' => 'redirect', 'url' => 'https://example.com/i.jpg', 'final_url' => 'https://example.net/i.jpg' ) );
		$add( 'redirect_css_url_paren', false !== strpos( $o, 'url(https:' . $bs . '/' . $bs . '/example.net' . $bs . '/i.jpg)' ) );

		// 11. A non-absolute final target must never be written.
		$j = '{"u":"https:' . $bs . '/' . $bs . '/example.com' . $bs . '/x"}';
		$o = $tj->invoke( null, $j, array( 'action' => 'redirect', 'url' => 'https://example.com/x', 'final_url' => '/action/oidc?y=1' ) );
		$add( 'redirect_refuses_relative_target', $o === $j );

		// 12. Broken links with unicode filenames are blanked.
		$fa = 'https://example.com/' . "\xd8\xb1\xd9\x88" . '.mp3';
		$j  = '{"mp3":' . json_encode( $fa ) . '}';
		$o  = $tj->invoke( null, $j, array( 'action' => 'broken', 'url' => $fa, 'final_url' => '' ) );
		$add( 'broken_blank_unicode', false !== strpos( $o, '"mp3":""' ) );

		// 13. Image-widget removal drops exactly the one leaf widget.
		$s0 = get_option( 'megolinu_settings', array() );
		$prev = isset( $s0['remove_broken_images'] ) ? $s0['remove_broken_images'] : 0;
		$s0['remove_broken_images'] = 1; update_option( 'megolinu_settings', $s0 );
		$img = 'https://example.com/img.png';
		$j = '[{"id":"s1","elType":"section","elements":[{"id":"w1","elType":"widget","widgetType":"image","settings":{"image":{"url":"' . str_replace( '/', $bs . '/', $img ) . '"}},"elements":[]},{"id":"w2","elType":"widget","widgetType":"heading","settings":{"title":"keep"},"elements":[]}]}]';
		$o = $tj->invoke( null, $j, array( 'action' => 'broken', 'url' => $img, 'final_url' => '' ) );
		$s0['remove_broken_images'] = $prev; update_option( 'megolinu_settings', $s0 );
		$d = json_decode( $o, true );
		$add( 'image_widget_removed_exactly_one', is_array( $d ) && 1 === count( $d[0]['elements'] ) && 'w2' === $d[0]['elements'][0]['id'] );

		// 14. post_content href stored with &amp; is rewritten, entity style kept.
		$h = '<p><a href="https://example.edu/x.do?m=load&amp;id=17128">t</a></p>';
		$o = $tr->invoke( null, $h, array( 'action' => 'redirect', 'url' => 'https://example.edu/x.do?m=load&id=17128', 'final_url' => 'https://example.edu/x.do?m=load&id=92386899', 'field' => 'post_content' ), $st );
		$add( 'pc_entity_href_rewrite', false !== strpos( $o, '&amp;id=92386899' ) && false === strpos( $o, '17128' ) );

		// 15. Anchor label is scoped to the link's own element.
		$U = 'https:' . $bs . '/' . $bs . '/example.com' . $bs . '/t' . $bs . '/';
		$j = '[{"id":"aaa","settings":{"title":"WRONG"}},{"id":"bbb","settings":{"text":"RIGHT","link":{"url":"' . $U . '"}}}]';
		$add( 'anchor_scoped_to_element', 'RIGHT' === MEGOLINU_Scanner::anchor_for( $j, 'https://example.com/t/', 'elementor_data' ) );

		// 16. Rank Math chains are followed and loops break safely.
		$prop = new ReflectionProperty( 'MEGOLINU_Scanner', 'rm_map' ); $prop->setAccessible( true );
		$nm = $mm( 'norm_rm_path' );
		$k1 = $nm->invoke( null, home_url( '/st-a/' ) );
		$k2 = $nm->invoke( null, home_url( '/st-b/' ) );
		$prop->setValue( null, array(
			$k1 => array( 'code' => 301, 'to' => home_url( '/st-b/' ) ),
			$k2 => array( 'code' => 301, 'to' => home_url( '/st-a/' ) ),
		) );
		$rl = $mm( 'rank_math_lookup' );
		$res = $rl->invoke( null, home_url( '/st-a/' ) );
		$prop->setValue( null, null );
		$add( 'rank_math_chain_loop_safe', is_array( $res ) && ! empty( $res['to'] ) );

		$passed = 0;
		foreach ( $c as $case ) { if ( $case['pass'] ) { $passed++; } }
		return array( 'passed' => $passed, 'total' => count( $c ), 'cases' => $c );
	}
}