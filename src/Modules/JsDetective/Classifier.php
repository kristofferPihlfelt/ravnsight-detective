<?php
/**
 * Classify a front-end JS error: is it a real site bug, visitor-side noise we
 * should drop, a browser-extension/cross-origin error to mark external, or a
 * network blip — and which plugin/theme owns it.
 *
 * Driven by real production data (see docs/PLUGIN-1.2.0-PLAN.md Appendix A): the
 * majority of "JS errors" are browser/media/extension noise with no site value.
 * Pure (no WordPress) so it is unit-tested directly.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Modules\JsDetective;

defined( 'ABSPATH' ) || exit;

final class Classifier {

	/** Pure browser/media noise — never a site bug. Dropped (never recorded). */
	public static function denylist() {
		return array(
			'failed to load because no supported source was found',
			'the element has no supported sources',
			'resizeobserver loop completed with undelivered notifications',
			'resizeobserver loop limit exceeded',
			'the play() request was interrupted because video-only background media was paused',
			'play() request was interrupted',
			'transition was skipped',
			'unable to load image data:image/svg',
			'[object xmlhttprequest]',
			'[object response]',
			'[object htmllinkelement]',
			'[object htmlscriptelement]',
			'[object htmliframeelement]',
			'[object htmlimageelement]',
			'[object event]',
			'[object progressevent]',
			'the request is not allowed by the user agent',
		);
	}

	/** The visitor's browser environment — their extension/wallet/in-app browser, not the site. Dropped. */
	public static function environment_noise() {
		return array(
			'_autofillcallbackhandler',               // iOS/Android WebView autofill injection
			'window.ethereum',                        // crypto-wallet extension (MetaMask etc.)
			'runtime.sendmessage',                    // extension messaging
			'tab not found',                          // extension messaging
			'java object is gone',                    // in-app browser (iabjs://)
			'webkit.messagehandlers',                 // iOS in-app browser bridge (Facebook/Instagram webview)
			"can't find variable: webkit",
			'webkit is not defined',
			'uet is not defined',                     // Bing UET tag loaded by an extension/blocked
			'__gcrweb',                               // Google app webview
			'instantsearchsdkjsbridge',
			'window.ttq',                             // TikTok pixel bridge
			'zalojsv2',
		);
	}

	/** Cross-origin / opaque — keep but mark external, severity info. */
	public static function external_messages() {
		return array(
			'script error.',
		);
	}

	/** Visitor-side network/connectivity — keep but severity info. */
	public static function network_messages() {
		return array(
			'load failed',
			'failed to fetch',
			'networkerror',
			'you are probably offline',
			'the operation was aborted',
			'network request failed',
			'the network connection was lost',
		);
	}

	/** Dynamic-import / chunk failures: ONE canonical row per owning plugin. */
	public static function chunk_messages() {
		return array(
			'loading chunk',                              // webpack
			'failed to fetch dynamically imported module', // Vite
			'failed to load chunk',                       // Elementor 4.x wording
			'importing a module script failed',           // Safari
			'error loading dynamically imported module',  // Firefox
			'chunkloaderror',
		);
	}

	/** Extension / in-app source or stack scheme — not the site. */
	public static function is_extension_ref( $ref ) {
		$ref = strtolower( (string) $ref );
		foreach ( array( 'chrome-extension://', 'moz-extension://', 'safari-web-extension://', 'safari-extension://', 'iabjs://' ) as $scheme ) {
			if ( str_contains( $ref, $scheme ) ) {
				return true;
			}
		}
		return false;
	}

	private static function matches( $haystack, array $needles ) {
		$h = strtolower( (string) $haystack );
		foreach ( $needles as $n ) {
			if ( '' !== $n && str_contains( $h, $n ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Owning component from the source URL first, then (for source-less rejections)
	 * from a /wp-content/(plugins|themes)/slug/ path anywhere in the message or stack.
	 *
	 * @param string $source Script source URL.
	 * @param string $hay    Message + stack to mine when source is empty.
	 * @return array{type: string, id: string}
	 */
	public static function component_from( $source, $hay = '' ) {
		foreach ( array( (string) $source, (string) $hay ) as $text ) {
			if ( preg_match( '#/wp-content/(plugins|themes)/([^/?"\'\s]+)#', $text, $m ) ) {
				return array( 'type' => ( 'plugins' === $m[1] ? 'plugin' : 'theme' ), 'id' => $m[2] );
			}
		}
		return array( 'type' => '', 'id' => '' );
	}

	/**
	 * Canonical stored message: collapse high-cardinality variants so they group
	 * into ONE row instead of one-per-variant. Today: webpack/Vite dynamic-import
	 * ("Loading chunk N failed … <url>") — one row per owning plugin (the component
	 * still distinguishes Elementor vs Elementor Pro), not one per chunk number.
	 *
	 * @param string $message Original message.
	 * @return string
	 */
	public static function canonical_message( $message ) {
		$m = (string) $message;
		if ( self::matches( $m, self::chunk_messages() ) ) {
			return 'A dynamic script import (chunk) failed to load';
		}
		return $m;
	}

	/**
	 * Full decision for one JS error.
	 *
	 * @param string $message Error message.
	 * @param string $source  Script source URL (may be empty for rejections).
	 * @param string $stack   Stack text (may be empty).
	 * @return array{drop: bool, kind: string, severity: string, component: array{type: string, id: string}}
	 */
	public static function classify( $message, $source = '', $stack = '' ) {
		$drop = array( 'drop' => true, 'kind' => 'noise', 'severity' => 'info', 'component' => array( 'type' => '', 'id' => '' ) );

		// 1) Pure browser/media noise, or the visitor's own extension/wallet/in-app.
		if ( self::matches( $message, self::denylist() ) || self::matches( $message, self::environment_noise() ) ) {
			return $drop;
		}
		if ( self::is_extension_ref( $source ) || self::is_extension_ref( $stack ) ) {
			return $drop;
		}

		// 2) Attribute to a plugin/theme from the source, else from the message/stack URL.
		$component = self::component_from( $source, $message . ' ' . $stack );

		// 3) Cross-origin opaque "Script error." with nothing to attribute carries ZERO
		//    information (the browser hides the error) → dropped, counted (owner D1).
		if ( '' === $component['type'] && self::matches( $message, self::external_messages() ) ) {
			return array( 'drop' => true, 'kind' => 'external', 'severity' => 'info', 'component' => array( 'type' => 'external', 'id' => '' ) );
		}

		// 4) Chunk / dynamic-import failures and visitor-side connectivity: a stale
		//    cache or a flaky network, never a bug → info, one row per owning plugin;
		//    with no plugin to name there is nothing actionable → dropped, counted.
		if ( self::matches( $message, self::chunk_messages() ) || self::matches( $message, self::network_messages() ) ) {
			if ( '' === $component['type'] ) {
				return array( 'drop' => true, 'kind' => 'network', 'severity' => 'info', 'component' => array( 'type' => 'external', 'id' => '' ) );
			}
			return array( 'drop' => false, 'kind' => 'network', 'severity' => 'info', 'component' => $component );
		}

		// 5) Real site error. Attribute to the component, else external.
		if ( '' !== $component['type'] ) {
			return array( 'drop' => false, 'kind' => 'site', 'severity' => 'warning', 'component' => $component );
		}
		return array( 'drop' => false, 'kind' => 'external', 'severity' => 'info', 'component' => array( 'type' => 'external', 'id' => '' ) );
	}
}
