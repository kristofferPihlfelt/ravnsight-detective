<?php
/**
 * HttpDetective: request- and loopback-level faults an uptime check misses.
 * A link on the site that leads to a 404 (broken navigation after a permalink
 * or content change), a critical page (home, cart, checkout, account) that
 * returns a 500 / times out / renders blank or loops on redirect, mixed content
 * on an HTTPS page, and the site's own outbound API calls failing.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Modules\HttpDetective;

use Ravnsight\Detective\Core\ModuleInterface;
use Ravnsight\Detective\Core\SignalStore;

defined( 'ABSPATH' ) || exit;

final class Module implements ModuleInterface {

	/** Re-run the loopback probe of critical pages at most this often. */
	const PROBE_INTERVAL = 12 * HOUR_IN_SECONDS;

	public static function key() {
		return 'http_detective';
	}

	public function boot() {
		if ( wp_doing_cron() ) {
			return;
		}
		// A 404 reached by following a link ON this site = a broken internal link.
		add_action( 'template_redirect', array( $this, 'catch_broken_link' ), 999 );
		// The site's own outbound calls (payments, APIs) failing.
		add_action( 'http_api_debug', array( $this, 'catch_outbound' ), 10, 5 );
		// Periodic loopback of the critical pages.
		add_action( 'shutdown', array( $this, 'maybe_probe' ), 97 );
	}

	/**
	 * A 404 reached from a page on this same site. Only a real document navigation
	 * with a same-host Referer is a candidate; the LinkClassifier then separates
	 * page links, missing assets and script-built URLs from scanner junk (dropped
	 * and counted). Page links and assets start as UNVERIFIED (info, hidden by
	 * default) until LinkVerifier confirms them in the referring page.
	 */
	public function catch_broken_link() {
		if ( ! is_404() ) {
			return;
		}
		if ( ! self::is_navigation( $_SERVER ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only diagnostic.
			return;
		}
		$referer = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only diagnostic.
		$home    = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( '' === $referer || wp_parse_url( $referer, PHP_URL_HOST ) !== $home ) {
			return; // No referrer, or an external one → a bot/stale bookmark, not our fault.
		}
		$uri      = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$ref_path = LinkClassifier::path( $referer );
		$verdict  = LinkClassifier::classify( $uri, $ref_path );

		if ( LinkClassifier::DROP === $verdict['kind'] ) {
			\Ravnsight\Detective\Support\FilteredCounter::bump( 'links' );
			return;
		}

		if ( LinkClassifier::SCRIPT_URL === $verdict['kind'] ) {
			// ONE row per site: a script builds URLs from a missing value. The pages it
			// happens on are the clue (rolling top-10).
			$message = 'Scripts on this site request URLs ending in /null or /undefined — a value is missing when the URL is built.';
			$fp      = SignalStore::fingerprint( 'http.broken_link', $message, array() );
			$ctx     = SignalStore::context_for( $fp );
			$pages   = self::bump_map( (array) ( $ctx['pages'] ?? array() ), '' !== $ref_path ? $ref_path : '/', 10 );
			SignalStore::record( 'http.broken_link', 'warning', $message, array(), array( 'kind' => 'script_url', 'pages' => $pages ), $uri, true );
			return;
		}

		$target_path = LinkClassifier::path( $uri );
		$is_asset    = LinkClassifier::ASSET === $verdict['kind'];
		$message     = $is_asset
			? sprintf( 'Missing file: %s (referenced from this site).', $target_path )
			: sprintf( 'Broken link: %s (linked from this site).', $target_path );
		$fp  = SignalStore::fingerprint( 'http.broken_link', $message, array() );
		$ctx = SignalStore::context_for( $fp );
		$from = self::bump_map( (array) ( $ctx['from'] ?? array() ), '' !== $ref_path ? $ref_path : '/', 5 );
		$context = array(
			'kind'     => $verdict['kind'],
			'from'     => $from,
			'verified' => (string) ( $ctx['verified'] ?? 'pending' ),
		);
		foreach ( array( 'verified_at', 'confirmed_days', 'stable' ) as $keep ) {
			if ( isset( $ctx[ $keep ] ) ) {
				$context[ $keep ] = $ctx[ $keep ];
			}
		}
		$severity = 'confirmed' === $context['verified'] && ! $is_asset ? 'warning' : 'info';
		SignalStore::record( 'http.broken_link', $severity, $message, array(), $context, $uri, true );
	}

	/**
	 * Rolling "most frequent" map: bump a key, keep the top $max.
	 *
	 * @param array  $map Existing key => count map.
	 * @param string $key Key to bump.
	 * @param int    $max Keys to keep.
	 * @return array<string,int>
	 */
	public static function bump_map( array $map, $key, $max ) {
		$key         = substr( (string) $key, 0, 191 );
		$map[ $key ] = (int) ( $map[ $key ] ?? 0 ) + 1;
		arsort( $map );

		return array_slice( $map, 0, (int) $max, true );
	}

	/**
	 * Is this request a real page navigation (so a 404 is a clicked/followed link)?
	 * Every browser since 2020 (Safari 16.4) sends Sec-Fetch; scanners and bots do
	 * not — so no headers means NOT a navigation (the 1.2.x fallback that treated
	 * header-less requests as navigations let every scanner through).
	 *
	 * @param array $server $_SERVER (or a stub in tests).
	 * @return bool
	 */
	public static function is_navigation( array $server ) {
		$dest = isset( $server['HTTP_SEC_FETCH_DEST'] ) ? (string) $server['HTTP_SEC_FETCH_DEST'] : '';
		$mode = isset( $server['HTTP_SEC_FETCH_MODE'] ) ? (string) $server['HTTP_SEC_FETCH_MODE'] : '';

		return 'document' === $dest || 'navigate' === $mode;
	}

	/**
	 * After any wp_remote_* request: record genuine failures to EXTERNAL hosts.
	 *
	 * @param mixed  $response HTTP response or WP_Error.
	 * @param string $context  Internal context.
	 * @param string $class    Transport class.
	 * @param array  $args     Request args.
	 * @param string $url      Requested URL.
	 */
	public function catch_outbound( $response, $context, $class, $args, $url ) {
		if ( ! empty( $args['headers']['X-Ravnsight-Probe'] ) ) {
			return; // Our own critical-page probe.
		}
		$host = (string) wp_parse_url( (string) $url, PHP_URL_HOST );
		$home = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( '' === $host || $host === $home || false !== strpos( (string) $url, 'ravnsight.com' ) ) {
			return; // Internal, loopback, or our own cloud — not the site's third-party calls.
		}

		$detail = '';
		if ( is_wp_error( $response ) ) {
			$detail = $response->get_error_message();
		} else {
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code >= 500 || 0 === $code ) {
				$detail = 'HTTP ' . $code;
			}
		}
		if ( '' === $detail ) {
			return; // Succeeded.
		}
		if ( self::is_telemetry_host( $host ) ) {
			// A tracking/analytics beacon failing breaks nothing functional — usually
			// blocked by a privacy plugin, an ad blocker, a firewall, or the vendor
			// being unreachable. Record it as info, not a scary "third-party API" warning.
			SignalStore::record(
				'http.external_failed',
				'info',
				sprintf( 'A tracking/analytics beacon to %s failed to send: %s. Harmless to site function — usually blocked by a privacy plugin, firewall, or the vendor being unreachable.', $host, $detail ),
				array( 'type' => 'external', 'id' => $host )
			);
			return;
		}
		SignalStore::record(
			'http.external_failed',
			'warning',
			sprintf( 'The site\'s outbound request to %s failed: %s. A failing third-party API (payments, shipping, sync) breaks whatever depends on it.', $host, $detail ),
			array( 'type' => 'external', 'id' => $host )
		);
	}

	/**
	 * Known telemetry / analytics / tracking hosts whose failed outbound call is
	 * not a functional problem. Suffix match so subdomains count.
	 *
	 * @param string $host Request host.
	 * @return bool
	 */
	public static function is_telemetry_host( $host ) {
		$host = strtolower( (string) $host );
		$needles = array(
			'pixel.wp.com', 'stats.wp.com', 'public-api.wordpress.com',
			'google-analytics.com', 'analytics.google.com', 'googletagmanager.com', 'doubleclick.net',
			'connect.facebook.net', 'graph.facebook.com',
			'bat.bing.com', 'clarity.ms', 'hotjar.com', 'hotjar.io', 'mixpanel.com', 'segment.io', 'segment.com',
			'sentry.io', 'browser.sentry-cdn.com',
			'ads.linkedin.com', 'snap.licdn.com',
			'plausible.io', 'matomo.cloud',
			'collect.tiktok.com', 'analytics.tiktok.com',
		);
		foreach ( $needles as $n ) {
			// Suffix match so subdomains count (region1.google-analytics.com, etc.).
			if ( $host === $n || ( strlen( $host ) > strlen( $n ) && substr( $host, -( strlen( $n ) + 1 ) ) === '.' . $n ) ) {
				return true;
			}
		}
		return false;
	}

	/** Loopback the critical pages, throttled, only carried by an admin request. */
	public function maybe_probe() {
		if ( ! is_user_logged_in() || ! \Ravnsight\Detective\Core\Schedule::due( 'http', self::PROBE_INTERVAL ) ) {
			return;
		}

		foreach ( $this->critical_targets() as $label => $url ) {
			$resp = wp_remote_get(
				$url,
				array(
					'timeout'     => 15,
					'redirection' => 5,
					'sslverify'   => apply_filters( 'ravndet_sslverify', true ),
					'headers'     => array( 'X-Ravnsight-Probe' => '1', 'Cache-Control' => 'no-cache' ),
				)
			);

			if ( is_wp_error( $resp ) ) {
				$msg  = $resp->get_error_message();
				$loop = false !== stripos( $msg, 'redirect' );
				SignalStore::record(
					$loop ? 'http.redirect_loop' : 'http.critical_page_down',
					'critical',
					$loop
						? sprintf( 'The %s page redirects in a loop (too many redirects).', $label )
						: sprintf( 'The %s page could not be loaded: %s.', $label, $msg ),
					array( 'type' => 'core', 'id' => $label ),
					array(),
					(string) wp_parse_url( $url, PHP_URL_PATH )
				);
				continue;
			}

			$code = (int) wp_remote_retrieve_response_code( $resp );
			$body = (string) wp_remote_retrieve_body( $resp );

			if ( $code >= 500 || 0 === $code ) {
				SignalStore::record(
					'http.critical_page_down',
					'critical',
					sprintf( 'The %s page returned HTTP %d.', $label, $code ),
					array( 'type' => 'core', 'id' => $label ),
					array(),
					(string) wp_parse_url( $url, PHP_URL_PATH )
				);
				continue;
			}
			if ( 200 === $code && '' === trim( wp_strip_all_tags( $body ) ) ) {
				SignalStore::record(
					'http.critical_page_down',
					'critical',
					sprintf( 'The %s page rendered blank (200 but no content) — a fatal is usually being swallowed.', $label ),
					array( 'type' => 'core', 'id' => $label ),
					array(),
					(string) wp_parse_url( $url, PHP_URL_PATH )
				);
				continue;
			}

			// Mixed content: an HTTPS page that pulls active http:// assets. List the
			// actual URLs and attribute them to the plugin/theme that ships them.
			if ( 0 === strpos( $url, 'https://' ) ) {
				$mc = \Ravnsight\Detective\Support\MixedContentScanner::scan( $body, 10 );
				if ( $mc['count'] > 0 ) {
					$component = '' !== $mc['component']['type']
						? array(
							'type'    => $mc['component']['type'],
							'id'      => $mc['component']['id'],
							'version' => \Ravnsight\Detective\Support\ComponentResolver::current_version( $mc['component']['id'] ),
						)
						: array( 'type' => 'core', 'id' => $label );
					SignalStore::record(
						'config.mixed_content',
						'warning',
						sprintf( 'The %s page loads %d resource(s) over insecure http:// on an https page — browsers block them and the padlock breaks.', $label, $mc['count'] ),
						$component,
						array( 'count' => $mc['count'], 'urls' => $mc['urls'] ),
						(string) wp_parse_url( $url, PHP_URL_PATH )
					);
				}
			}
		}
	}

	/**
	 * The pages worth loading: the front page, and — with WooCommerce — the
	 * shop, cart, checkout and account pages (where breakage costs money).
	 *
	 * @return array<string, string>
	 */
	private function critical_targets() {
		$t = array( 'home' => home_url( '/' ) );
		if ( function_exists( 'wc_get_page_permalink' ) ) {
			foreach ( array( 'shop', 'cart', 'checkout', 'myaccount' ) as $wc ) {
				$link = wc_get_page_permalink( $wc );
				if ( $link ) {
					$t[ $wc ] = $link;
				}
			}
		}
		$seen = array();
		$out  = array();
		foreach ( $t as $label => $url ) {
			if ( '' !== (string) $url && ! isset( $seen[ $url ] ) ) {
				$seen[ $url ] = true;
				$out[ $label ] = $url;
			}
		}

		return $out;
	}
}
