<?php
/**
 * Loads the pages a site cannot afford to lose (front page and, with WooCommerce,
 * shop, cart, checkout and account) from the site itself, and reports one that
 * answers with a server error, does not answer, loops on redirect or renders blank.
 *
 * Runs from WP-cron, never inside a visitor's or an administrator's page load:
 * the fetch asks this same server for a page, and doing that while one of its PHP
 * workers is busy with the asking request can time out on a small host although
 * the site is fine. A page is reported only when it fails TWICE, about a minute
 * apart: one slow answer is not an outage.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Modules\HttpDetective;

use Ravnsight\Detective\Core\SignalStore;

defined( 'ABSPATH' ) || exit;

final class PageProbe {

	/** The hourly housekeeping event the probe rides on. */
	const HOOK = 'ravndet_hourly';

	/** Second look at the pages that failed the first one. */
	const RETRY_HOOK = 'ravndet_probe_retry';

	/** One run on request ("Re-check now"). */
	const NOW_HOOK = 'ravndet_probe_now';

	/** Pages that failed once and wait for the second look: label => url. */
	const PENDING = 'ravndet_probe_pending';

	const RETRY_AFTER = 60;

	/** Seconds one page may take. */
	const TIMEOUT = 10;

	/** Seconds one run may spend in total; pages not reached wait for the next run. */
	const BUDGET = 20;

	public static function register() {
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( self::NOW_HOOK, array( self::class, 'run' ) );
		add_action( self::RETRY_HOOK, array( self::class, 'retry' ) );
	}

	/** First look. A page that fails is only noted and looked at again later. */
	public static function run() {
		$targets = self::rotate( self::targets(), (int) floor( time() / HOUR_IN_SECONDS ) );
		$started = microtime( true );
		$pending = array();

		foreach ( $targets as $label => $url ) {
			if ( microtime( true ) - $started > self::BUDGET ) {
				break;
			}
			$result = self::fetch( $url );
			if ( null !== $result['failure'] ) {
				$pending[ $label ] = $url;
				continue;
			}
			self::check_mixed_content( $label, $url, $result['body'] );
		}

		if ( array() === $pending ) {
			delete_option( self::PENDING );

			return;
		}
		update_option( self::PENDING, $pending, false );
		if ( ! wp_next_scheduled( self::RETRY_HOOK ) ) {
			wp_schedule_single_event( time() + self::RETRY_AFTER, self::RETRY_HOOK );
		}
	}

	/** Second look. Only a page that fails again is reported. */
	public static function retry() {
		$pending = get_option( self::PENDING, array() );
		delete_option( self::PENDING );
		if ( ! is_array( $pending ) ) {
			return;
		}
		$known   = self::targets();
		$started = microtime( true );

		foreach ( $pending as $label => $url ) {
			// Only pages this site still names as critical, and only its own addresses.
			if ( ! isset( $known[ $label ] ) || $known[ $label ] !== $url || microtime( true ) - $started > self::BUDGET ) {
				continue;
			}
			$result = self::fetch( $url );
			if ( null === $result['failure'] ) {
				continue;
			}
			SignalStore::record(
				'redirect_loop' === $result['failure'] ? 'http.redirect_loop' : 'http.critical_page_down',
				'critical',
				self::message( (string) $label, $result ),
				array( 'type' => 'core', 'id' => (string) $label ),
				array_filter(
					array(
						'failure'  => $result['failure'],
						'status'   => $result['status'] > 0 ? $result['status'] : null,
						'attempts' => 2,
					),
					static function ( $v ) {
						return null !== $v;
					}
				),
				(string) wp_parse_url( $url, PHP_URL_PATH )
			);
		}
	}

	/**
	 * Load one page.
	 *
	 * @param string $url Address on this site.
	 * @return array{failure: string|null, status: int, detail: string, body: string}
	 */
	public static function fetch( $url ) {
		$resp = wp_remote_get(
			$url,
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 5,
				'sslverify'   => apply_filters( 'ravndet_sslverify', true ),
				'headers'     => array( 'X-Ravnsight-Probe' => '1', 'Cache-Control' => 'no-cache' ),
			)
		);
		if ( is_wp_error( $resp ) ) {
			return self::classify( $resp->get_error_message(), 0, '' );
		}

		return self::classify( '', (int) wp_remote_retrieve_response_code( $resp ), (string) wp_remote_retrieve_body( $resp ) );
	}

	/**
	 * What kind of failure an answer is, or none. Pure, so it can be tested without WordPress.
	 *
	 * @param string $error  Transport error message ('' when there was an answer).
	 * @param int    $status HTTP status of the answer.
	 * @param string $body   Body of the answer.
	 * @return array{failure: string|null, status: int, detail: string, body: string}
	 */
	public static function classify( $error, $status, $body ) {
		$out = array( 'failure' => null, 'status' => (int) $status, 'detail' => (string) $error, 'body' => (string) $body );

		if ( '' !== (string) $error ) {
			if ( false !== stripos( $error, 'redirect' ) ) {
				$out['failure'] = 'redirect_loop';
			} elseif ( preg_match( '/cURL error 28\b|timed out/i', $error ) ) {
				$out['failure'] = 'timeout';
			} elseif ( preg_match( '/cURL error (6|7)\b|could not resolve|failed to connect|connection refused/i', $error ) ) {
				$out['failure'] = 'connect';
			} elseif ( preg_match( '/cURL error (35|51|58|59|60|77)\b|SSL|certificate/i', $error ) ) {
				$out['failure'] = 'tls';
			} else {
				$out['failure'] = 'error';
			}

			return $out;
		}
		if ( $status >= 500 || 0 === (int) $status ) {
			$out['failure'] = 'http_5xx';

			return $out;
		}
		// Tags are stripped without WordPress on purpose: a page of only markup is blank.
		if ( 200 === (int) $status && '' === trim( strip_tags( (string) preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', '', (string) $body ) ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags
			$out['failure'] = 'blank';
		}

		return $out;
	}

	/**
	 * The stored (English) message. The wording is matched by MessageTranslator, so it
	 * must stay as it is.
	 *
	 * @param string                                                               $label  Page label.
	 * @param array{failure: string|null, status: int, detail: string, body: string} $result Fetch result.
	 */
	public static function message( $label, array $result ) {
		switch ( $result['failure'] ) {
			case 'redirect_loop':
				return sprintf( 'The %s page redirects in a loop (too many redirects).', $label );
			case 'http_5xx':
				return sprintf( 'The %s page returned HTTP %d.', $label, $result['status'] );
			case 'blank':
				return sprintf( 'The %s page rendered blank (200 but no content) — a fatal is usually being swallowed.', $label );
			default:
				return sprintf( 'The %s page could not be loaded: %s.', $label, rtrim( $result['detail'], '.' ) );
		}
	}

	/**
	 * Start the list at a different page each hour, so a run that hits the time
	 * budget does not leave the same pages unchecked every time.
	 *
	 * @param array<string, string> $targets label => url.
	 * @param int                   $turn    Any counter.
	 * @return array<string, string>
	 */
	public static function rotate( array $targets, $turn ) {
		$n = count( $targets );
		if ( $n < 2 ) {
			return $targets;
		}
		$by = ( (int) $turn % $n + $n ) % $n;

		return array_slice( $targets, $by, null, true ) + array_slice( $targets, 0, $by, true );
	}

	/**
	 * The pages worth loading: the front page and, with WooCommerce, the shop,
	 * cart, checkout and account pages (where breakage costs money).
	 *
	 * @return array<string, string>
	 */
	public static function targets() {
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

	/**
	 * Mixed content: an HTTPS page that pulls active http:// assets. Lists the
	 * actual URLs and attributes them to the plugin/theme that ships them.
	 */
	private static function check_mixed_content( $label, $url, $body ) {
		if ( 0 !== strpos( $url, 'https://' ) ) {
			return;
		}
		$mc = \Ravnsight\Detective\Support\MixedContentScanner::scan( $body, 10 );
		if ( $mc['count'] < 1 ) {
			return;
		}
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
