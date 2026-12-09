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

	public static function key() {
		return 'http_detective';
	}

	public function boot() {
		// The critical pages are loaded from WP-cron (PageProbe), never in a page load.
		PageProbe::register();
		if ( wp_doing_cron() ) {
			return;
		}
		// A 404 reached by following a link ON this site = a broken internal link.
		add_action( 'template_redirect', array( $this, 'catch_broken_link' ), 999 );
		// The site's own outbound calls (payments, APIs) failing.
		add_action( 'http_api_debug', array( $this, 'catch_outbound' ), 10, 5 );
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
		$uri      = \Ravnsight\Detective\Support\RequestUri::current();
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
		// One row per TARGET. The message fingerprint folds every digit, so
		// /blog/2023/guide/ and /blog/2024/guide/ shared a row that kept pointing at
		// the first of them: the broken one was re-checked against the working one.
		$fp  = self::link_fingerprint( $is_asset, $target_path );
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
		SignalStore::record( 'http.broken_link', $severity, $message, array(), $context, $uri, true, $fp );
	}

	/**
	 * The identity of a broken-link row: its kind and its exact target path.
	 *
	 * @param bool   $is_asset    A missing file rather than a page.
	 * @param string $target_path Target path.
	 * @return string
	 */
	public static function link_fingerprint( $is_asset, $target_path ) {
		return substr( hash( 'sha256', 'http.broken_link|' . ( $is_asset ? 'asset' : 'link' ) . '|' . (string) $target_path ), 0, 40 );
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
	 * Why an outbound request counts as failed, or '' when it does not: a transport
	 * error, or a 5xx answer. Pure, so it can be tested without WordPress.
	 *
	 * @param string $error  Transport error message ('' when there was an answer).
	 * @param int    $status HTTP status of the answer.
	 * @return string
	 */
	public static function outbound_failure( $error, $status ) {
		if ( '' !== (string) $error ) {
			return (string) $error;
		}

		return (int) $status >= 500 ? 'HTTP ' . (int) $status : '';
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

		// A non-blocking request (an async webhook or tracker) has no answer to read:
		// WordPress reports it with an empty response, which is not a failure.
		if ( isset( $args['blocking'] ) && ! $args['blocking'] ) {
			return;
		}

		$detail = self::outbound_failure( is_wp_error( $response ) ? $response->get_error_message() : '', is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response ) );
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
}
