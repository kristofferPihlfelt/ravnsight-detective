<?php
/**
 * Classify a same-site 404 before it may become a "broken link" signal. The
 * SAME rules as the cloud's NoiseClassifier (contracts/noise-rules/v1 holds the
 * shared fixtures both test against): scanners with a spoofed/self Referer,
 * exploit probes, crawler convention files, asset references and script-built
 * URLs are not links a visitor can click. Pure (no WordPress) — unit-tested.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Modules\HttpDetective;

defined( 'ABSPATH' ) || exit;

final class LinkClassifier {

	const DROP       = 'drop';
	const LINK       = 'link';
	const ASSET      = 'asset';
	const SCRIPT_URL = 'script_url';

	/** Exact paths crawlers and ad-tech probe by convention — never a link on the site. */
	const PROBE_FILES = array(
		'ads.txt', 'app-ads.txt', 'sellers.json', 'dsrdelete.json', 'meta.json', 'llms.txt', 'llms-full.txt',
		'security.txt', 'humans.txt', 'manifest.json', 'browserconfig.xml', 'crossdomain.xml', 'sitemap.xml',
		'sitemap_index.xml', 'sitemap.txt', 'feed', 'feed.xml', 'rss', 'rss.xml', 'atom.xml', 'wp-sitemap.xml',
	);

	/** First path segment guesses scanners try (locale/alt-install/backup folders). */
	const PROBE_DIRS = array(
		'wp', 'wordpress', 'old', 'new', 'backup', 'bak', 'bk', 'main', 'site', 'web', 'website', 'blog', 'blog2',
		'cms', 'portal', 'store', 'shop', 'v1', 'v2', 'home', 'test', 'dev', 'staging', 'demo', 'tmp', 'temp',
		'us', 'uk', 'de', 'fr', 'en', 'es', 'it', 'nl', 'se', 'no', 'dk', 'fi', 'pl', 'ru', 'cn', 'jp',
		'admin', 'administrator', 'wp-admin', 'wp-login.php', 'xmlrpc.php', 'wp-json', 'cgi-bin', 'vendor', 'node_modules',
	);

	/** Patterns in the target or referer that only exploit scanners produce. */
	const PROBE_PATTERNS = array(
		'#\.(php|phtml|php\d|asp|aspx|axd|jsp|cgi|env|git|svn|htaccess|sql|bak|old|zip|tar|gz|rar|log|ini|yml|yaml|json\.bak)(\?|$)#i',
		'#(^|/)\.(well-known|aws|git|svn|env|ssh|docker|vscode|idea)#i',
		'#(^|/)(~|\.)#',
		'#/cmsd-[0-9a-f]{12}-404\.html$#i',
		'#[\'"<>`\\\\]|\+c\.|,b,?$|%5B|%5D|&nbsp|&amp;nbsp#i',
		'#about:blank#i',
		'#(\?|&)author=#i',
		'#sitemap[^/]*\.xml$#i',
	);

	const ASSET_EXT = 'png|jpe?g|gif|webp|avif|svg|ico|bmp|css|js|mjs|map|woff2?|ttf|otf|eot|pdf|docx?|xlsx?|pptx?|zip|mp[34]|webm|ogg|wav|json|xml|txt|csv';

	/**
	 * @param string $target Requested URI (path, may carry a query).
	 * @param string $from   Referer (URL or path).
	 * @return array{kind: string, reason: string}
	 */
	public static function classify( $target, $from ) {
		$target      = (string) $target;
		$from        = (string) $from;
		$target_path = self::path( $target );
		$from_path   = self::path( $from );

		if ( '' === $from || '' === $from_path ) {
			return array( 'kind' => self::DROP, 'reason' => 'no_referer' );
		}
		if ( self::norm( $target_path ) === self::norm( $from_path ) ) {
			// "/wp links to /wp", "/wp/?x links to /wp": a spoofed/self-set Referer — unless
			// the query names another WordPress page (/?page_id=7 from /).
			$query = (string) self::url_part( (string) preg_replace( '/^…+/u', 'https://x', $target ), PHP_URL_QUERY );
			if ( 1 !== preg_match( '/(^|&)(page_id|p|post_type|attachment_id|cat|tag|m|paged)=/', $query ) ) {
				return array( 'kind' => self::DROP, 'reason' => 'self_referer' );
			}
		}
		if ( 1 === preg_match( '#(^|/)(null|undefined|NaN|\[object Object\])/?$#', $target_path ) || substr( $target, -10 ) === '?undefined' ) {
			return array( 'kind' => self::SCRIPT_URL, 'reason' => 'script_built_url' );
		}
		if ( 1 === preg_match( '#^/wp-(admin|login\.php|json|cron\.php)|^/xmlrpc\.php#', $from_path ) ) {
			return array( 'kind' => self::DROP, 'reason' => 'admin_referer' );
		}
		if ( 1 === preg_match( '#^/(wp-includes|wp-content/(plugins|themes|mu-plugins)/[^/]+/.+\.(php|css|js))#i', $from_path ) ) {
			return array( 'kind' => self::DROP, 'reason' => 'internal_referer' );
		}
		if ( 1 === preg_match( '#^/(wp|wordpress|old|new|backup|bak|bk|test|dev|staging|demo|tmp|temp|v1|v2)/#i', $target_path ) ) {
			return array( 'kind' => self::DROP, 'reason' => 'probe_install_dir' );
		}
		foreach ( self::PROBE_PATTERNS as $re ) {
			if ( 1 === preg_match( $re, $target ) || 1 === preg_match( $re, $from ) ) {
				return array( 'kind' => self::DROP, 'reason' => 'probe_pattern' );
			}
		}
		$base = rtrim( strtolower( ltrim( $target_path, '/' ) ), '/' );
		if ( in_array( $base, self::PROBE_FILES, true ) ) {
			return array( 'kind' => self::DROP, 'reason' => 'probe_file' );
		}
		$segments = explode( '/', trim( $target_path, '/' ) );
		if ( 1 === count( $segments ) && '' !== $segments[0] && in_array( strtolower( $segments[0] ), self::PROBE_DIRS, true ) ) {
			return array( 'kind' => self::DROP, 'reason' => 'probe_dir' );
		}
		if ( 1 === preg_match( '#\.(css|js|mjs|xml|json|txt|woff2?|ttf|eot|svg|png|jpe?g|gif|webp)(\?|$)#i', $from_path ) ) {
			return array( 'kind' => self::DROP, 'reason' => 'asset_referer' );
		}
		if ( 1 === preg_match( '#\.(' . self::ASSET_EXT . ')(\d+w)?(\?|$)#i', $target_path )
			|| false !== strpos( $target_path, '/wp-content/uploads/' )
			|| 1 === preg_match( '#^/(assets|static|media|images?|fonts?)/#i', $target_path ) ) {
			return array( 'kind' => self::ASSET, 'reason' => 'missing_asset' );
		}

		return array( 'kind' => self::LINK, 'reason' => 'page_link' );
	}

	/**
	 * Path only (no scheme/host/query); tolerant of the "……/wp-content/…" redaction prefix.
	 *
	 * @param string $url URL or path.
	 * @return string
	 */
	public static function path( $url ) {
		$url = (string) preg_replace( '/^…+/u', 'https://x', (string) $url );
		if ( 1 === preg_match( '#^https?://#i', $url ) ) {
			return (string) self::url_part( $url, PHP_URL_PATH );
		}
		$parts = explode( '?', $url, 2 );

		return (string) $parts[0];
	}

	/**
	 * wp_parse_url() when WordPress is loaded (consistent across PHP versions),
	 * PHP's parse_url() in the WP-free unit tests.
	 *
	 * @param string $url       URL.
	 * @param int    $component PHP_URL_* constant.
	 * @return mixed
	 */
	private static function url_part( $url, $component ) {
		if ( function_exists( 'wp_parse_url' ) ) {
			return wp_parse_url( $url, $component );
		}
		return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- WP-free unit-test path only.
	}

	private static function norm( $path ) {
		return rtrim( strtolower( (string) $path ), '/' );
	}
}
