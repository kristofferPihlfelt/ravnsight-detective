<?php
/**
 * Find active http:// resources on an https page (mixed content) and attribute
 * them to the plugin/theme that ships them.
 *
 * The old check only counted matches ("4 insecure resources") and threw the URLs
 * away, so the owner had no way to see WHICH — and it was always blamed on the
 * page itself. This pulls out the actual URLs (script src, stylesheet/link href,
 * and url() in inline CSS) and names the owning component from each URL's
 * /wp-content/(plugins|themes)/<slug>/ path.
 *
 * Pure (no WordPress) so it is unit-tested directly.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Support;

defined( 'ABSPATH' ) || exit;

final class MixedContentScanner {

	/**
	 * Insecure http:// asset URLs on the page (deduped, in document order).
	 * Matches <script src>, <link href> (stylesheets/icons) and url() in CSS —
	 * never <a href>, which is a navigation link and does not cause mixed content.
	 *
	 * @param string $body Rendered HTML.
	 * @return array<int, string>
	 */
	public static function urls( $body ) {
		$body = (string) $body;
		$out  = array();
		foreach ( array(
			'#\bsrc\s*=\s*["\'](http://[^"\'\s>]+)#i',          // script/img/iframe src
			'#<link\b[^>]*?\bhref\s*=\s*["\'](http://[^"\'\s>]+)#i', // stylesheet / icon
			'#url\(\s*["\']?(http://[^)"\'\s]+)#i',              // url(...) in inline CSS
		) as $re ) {
			if ( preg_match_all( $re, $body, $m ) ) {
				$out = array_merge( $out, $m[1] );
			}
		}

		return array_values( array_unique( array_map( 'trim', $out ) ) );
	}

	/**
	 * Owning component of a resource URL, from its /wp-content/(plugins|themes)/slug/.
	 *
	 * @param string $url Resource URL.
	 * @return array{type: string, id: string} type '' when it is not a wp-content asset.
	 */
	public static function component_for( $url ) {
		$path = (string) ( wp_parse_url( (string) $url, PHP_URL_PATH ) ?? '' );
		if ( preg_match( '#/wp-content/(plugins|themes)/([^/]+)/#', $path, $m ) ) {
			return array( 'type' => ( 'plugins' === $m[1] ? 'plugin' : 'theme' ), 'id' => $m[2] );
		}

		return array( 'type' => '', 'id' => '' );
	}

	/**
	 * Scan a body: the capped URL list, total count, and the dominant owning
	 * component (the plugin/theme most of the insecure assets belong to).
	 *
	 * @param string $body HTML.
	 * @param int    $cap  Max URLs to keep in context.
	 * @return array{urls: array<int, string>, count: int, component: array{type: string, id: string}}
	 */
	public static function scan( $body, $cap = 10 ) {
		$urls  = self::urls( $body );
		$count = count( $urls );

		$owners = array();
		foreach ( $urls as $u ) {
			$c = self::component_for( $u );
			if ( '' !== $c['type'] ) {
				$owners[ $c['type'] . ':' . $c['id'] ] = ( $owners[ $c['type'] . ':' . $c['id'] ] ?? 0 ) + 1;
			}
		}
		$component = array( 'type' => '', 'id' => '' );
		if ( $owners ) {
			arsort( $owners );
			$top                   = (string) array_key_first( $owners );
			list( $type, $id )     = explode( ':', $top, 2 );
			$component             = array( 'type' => $type, 'id' => $id );
		}

		return array( 'urls' => array_slice( $urls, 0, max( 0, (int) $cap ) ), 'count' => $count, 'component' => $component );
	}
}
