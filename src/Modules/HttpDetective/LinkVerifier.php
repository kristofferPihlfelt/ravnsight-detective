<?php
/**
 * Verifies broken-link candidates before anyone is told "this link is broken"
 * (owner requirement 2026-10-29: never bot junk). A candidate is confirmed only
 * when (1) the referring page really contains a reference to the target and
 * (2) the target still answers 404/410. Runs from the hourly cron, at most
 * MAX_PER_RUN loopback fetches per run, never in a visitor request.
 *
 * The HTML matching is pure and unit-tested; the HTTP part is thin.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Modules\HttpDetective;

use Ravnsight\Detective\Core\Migrator;
use Ravnsight\Detective\Core\SignalStore;

defined( 'ABSPATH' ) || exit;

final class LinkVerifier {

	const MAX_PER_RUN     = 10;
	const RECHECK_AFTER   = DAY_IN_SECONDS;
	const STABLE_DAYS     = 3;

	/**
	 * Does this HTML reference the target path (href/src/srcset/data-src/url()/
	 * poster/action)? Matches the path with or without the site's own origin, with
	 * or without a query string, and tolerates HTML-entity-escaped ampersands.
	 *
	 * @param string $html        Page HTML.
	 * @param string $target_path Path to find (no query).
	 * @param string $home        Site origin, e.g. https://example.test (optional).
	 * @return bool
	 */
	public static function html_references( $html, $target_path, $home = '' ) {
		$html        = (string) $html;
		$target_path = (string) $target_path;
		if ( '' === $html || '' === $target_path || '/' === $target_path ) {
			return false;
		}
		// The page may write the path percent-encoded (/tj%C3%A4nster/) or as text
		// (/tjänster/): look for both.
		$forms = array_unique( array( $target_path, rawurldecode( $target_path ) ) );
		foreach ( $forms as $form ) {
			if ( self::html_has_path( $html, (string) $form, $home ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the HTML references one exact form of a path.
	 *
	 * @param string $html        Page HTML.
	 * @param string $target_path Path to look for.
	 * @param string $home        Site address ('' = any origin).
	 * @return bool
	 */
	private static function html_has_path( $html, $target_path, $home ) {
		$path_re = preg_quote( $target_path, '#' );
		// An absolute link names the ORIGIN, then the full path (which already holds a
		// subdirectory install's folder).
		$origin  = '' !== $home ? '(?:' . preg_quote( self::origin( (string) $home ), '#' ) . ')?' : '(?:https?://[^/"\'\s]+)?';
		// Attribute values and CSS url(): ="…target…" | ='…target…' | url(…target…) |
		// srcset entries "…target 2x,". Trailing slash is optional both ways.
		$path_opt = rtrim( $path_re, '/' ) . '/?';
		$re       = '#(?:href|src|srcset|data-src|data-srcset|poster|action|content|data-href|data-url)\s*=\s*["\']' . $origin . $path_opt . '(?:[?\#][^"\']*)?["\']'
			. '|url\(\s*["\']?' . $origin . $path_opt . '(?:[?\#][^)"\']*)?["\']?\s*\)'
			. '|["\'\s,]' . $origin . $path_opt . '(?:\?[^"\'\s,]*)?\s+\d+(?:w|x)\b#i';

		return 1 === preg_match( $re, html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Scheme, host and port of an address, without its path.
	 *
	 * @param string $home Site address.
	 * @return string
	 */
	public static function origin( $home ) {
		$p = parse_url( (string) $home ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure helper, also used without WordPress.
		if ( ! is_array( $p ) || empty( $p['host'] ) ) {
			return rtrim( (string) $home, '/' );
		}

		return ( $p['scheme'] ?? 'https' ) . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
	}

	/**
	 * The address of a stored path. Stored paths come from REQUEST_URI and already
	 * hold a subdirectory install's folder, so they go on the origin, not on
	 * home_url() (which would repeat the folder: /blog/blog/…).
	 *
	 * @param string $path Stored path.
	 * @param string $home Site address.
	 * @return string
	 */
	public static function url_for( $path, $home ) {
		return self::origin( $home ) . '/' . ltrim( (string) $path, '/' );
	}

	/**
	 * Verify up to MAX_PER_RUN candidates. Called from the hourly cron.
	 *
	 * @return array{confirmed:int,dropped:int,unknown:int}
	 */
	public static function run() {
		global $wpdb;
		$table = Migrator::table( 'signals' );
		$stats = array( 'confirmed' => 0, 'dropped' => 0, 'unknown' => 0 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, hourly job.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, fingerprint, scope_local, scope, context, severity FROM %i WHERE type = 'http.broken_link' AND resolved_detected IS NULL ORDER BY last_seen DESC LIMIT 200", $table ) );

		$done = 0;
		foreach ( (array) $rows as $row ) {
			if ( $done >= self::MAX_PER_RUN ) {
				break;
			}
			$ctx  = json_decode( (string) $row->context, true );
			$ctx  = is_array( $ctx ) ? $ctx : array();
			$kind = (string) ( $ctx['kind'] ?? '' );
			if ( ! in_array( $kind, array( LinkClassifier::LINK, LinkClassifier::ASSET ), true ) ) {
				continue;
			}
			$state = (string) ( $ctx['verified'] ?? 'pending' );
			$at    = (int) ( $ctx['verified_at'] ?? 0 );
			if ( in_array( $state, array( 'not_in_page', 'gone' ), true ) ) {
				$state = 'pending'; // re-opened by a new hit after being disproven: verify again
			}
			if ( 'pending' !== $state && time() - $at < self::RECHECK_AFTER ) {
				continue; // Re-verify at most once a day.
			}
			if ( 'unknown' === $state && time() - $at < 3 * self::RECHECK_AFTER ) {
				continue; // Unverifiable hosts: back off to every three days.
			}
			++$done;

			$target = '' !== (string) $row->scope_local ? (string) $row->scope_local : (string) $row->scope;
			$target_path = LinkClassifier::path( $target );
			$from = self::top_referrer( $ctx );
			$verdict = self::verify_one( $from, $target_path );

			switch ( $verdict ) {
				case 'not_in_page':
				case 'gone':
					// Never a link (spoofed Referer, a guess) or already fixed: resolve it
					// so the cloud copy closes too (a resolution syncs; a delete would not),
					// and let retention remove it. A recurrence re-opens → re-verifies.
					SignalStore::patch_context( (string) $row->fingerprint, array( 'verified' => $verdict, 'verified_at' => time(), 'stable' => null ) );
					SignalStore::resolve_fingerprint( (string) $row->fingerprint );
					++$stats['dropped'];
					break;
				case 'confirmed':
					$days = (array) ( $ctx['confirmed_days'] ?? array() );
					$day  = gmdate( 'Y-m-d' );
					if ( ! in_array( $day, $days, true ) ) {
						$days[] = $day;
					}
					$days   = array_slice( $days, -7 );
					$stable = count( $days ) >= self::STABLE_DAYS;
					SignalStore::patch_context(
						(string) $row->fingerprint,
						array( 'verified' => 'confirmed', 'verified_at' => time(), 'confirmed_days' => $days, 'stable' => $stable ),
						LinkClassifier::LINK === $kind ? 'warning' : 'info'
					);
					++$stats['confirmed'];
					break;
				default:
					SignalStore::patch_context( (string) $row->fingerprint, array( 'verified' => 'unknown', 'verified_at' => time() ) );
					++$stats['unknown'];
			}
		}

		return $stats;
	}

	/**
	 * The referring page we check: the most frequent one in the rolling map.
	 *
	 * @param array $ctx Row context.
	 * @return string Path.
	 */
	public static function top_referrer( array $ctx ) {
		$from = $ctx['from'] ?? '';
		if ( is_array( $from ) && array() !== $from ) {
			arsort( $from );

			return (string) array_key_first( $from );
		}

		return (string) $from;
	}

	/**
	 * confirmed | not_in_page | gone | unknown.
	 *
	 * @param string $from_path   Referring page path.
	 * @param string $target_path Target path.
	 * @return string
	 */
	private static function verify_one( $from_path, $target_path ) {
		if ( '' === $from_path || '' === $target_path ) {
			return 'unknown';
		}
		$args = array(
			'timeout'     => 10,
			'redirection' => 3,
			'sslverify'   => apply_filters( 'ravndet_sslverify', true ),
			'headers'     => array( 'X-Ravnsight-Probe' => '1', 'Cache-Control' => 'no-cache', 'Sec-Fetch-Dest' => 'empty' ),
		);
		$page = wp_remote_get( self::url_for( $from_path, home_url() ), $args );
		if ( is_wp_error( $page ) ) {
			return 'unknown';
		}
		$code = (int) wp_remote_retrieve_response_code( $page );
		if ( 200 !== $code ) {
			return $code >= 400 && $code < 500 ? 'not_in_page' : 'unknown';
		}
		if ( ! self::html_references( (string) wp_remote_retrieve_body( $page ), $target_path, home_url() ) ) {
			return 'not_in_page';
		}

		$head = wp_remote_head( self::url_for( $target_path, home_url() ), $args );
		$tcode = is_wp_error( $head ) ? 0 : (int) wp_remote_retrieve_response_code( $head );
		if ( 0 === $tcode || 405 === $tcode || 403 === $tcode ) {
			$get   = wp_remote_get( self::url_for( $target_path, home_url() ), $args );
			$tcode = is_wp_error( $get ) ? 0 : (int) wp_remote_retrieve_response_code( $get );
		}
		if ( 0 === $tcode ) {
			return 'unknown';
		}

		return in_array( $tcode, array( 404, 410 ), true ) ? 'confirmed' : 'gone';
	}
}
