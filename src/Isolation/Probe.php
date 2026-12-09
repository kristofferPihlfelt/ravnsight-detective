<?php
/**
 * Diagnostic probes (free): timed loopback requests with in-request
 * instrumentation, and a supervised test-run of due cron jobs. Both answer
 * "WHAT exactly is slow/broken" — never a general audit.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Isolation;

use Ravnsight\Detective\Core\SignalStore;

defined( 'ABSPATH' ) || exit;

final class Probe {

	/** @var array<int, array{url:string, ms:int, code:int, error:string}> HTTP calls seen during a probe. */
	private static $http_calls = array();

	/** @var array<string, array<int, float>> Start times per URL (a queue; calls are sequential). */
	private static $http_starts = array();

	/**
	 * Hook admin actions.
	 */
	public function __construct() {
		add_action( 'admin_post_ravndet_probe', array( $this, 'run_probe' ) );
		add_action( 'admin_post_ravndet_cron_testrun', array( $this, 'cron_testrun' ) );
	}

	/**
	 * On the isolation page and during the supervised cron test-run, stop WordPress
	 * from spawning wp-cron for THIS request. Otherwise merely viewing the page (and
	 * the click that follows) triggers cron on a low-traffic site and runs the very
	 * job the admin is trying to test — so the run reports "nothing was due" even
	 * though the page just showed one. Must run before the `init` hook (it does:
	 * called from the plugin boot on plugins_loaded).
	 */
	public static function maybe_suspend_cron_spawn() {
		if ( ! is_admin() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing check; the isolation/test-run actions verify their own nonce.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing check; the isolation/test-run actions verify their own nonce.
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		if ( 'ravnsight-detective-isolation' === $page || 'ravndet_cron_testrun' === $action ) {
			remove_action( 'init', 'wp_cron' );
		}
	}

	/**
	 * Instrument the CURRENT request when it carries a valid probe header.
	 * Called very early from the plugin bootstrap. Appends an HTML comment
	 * with metrics that the runner parses — header-safe and cache-proof
	 * (probe responses are never cached: the runner sends no-cache).
	 */
	public static function maybe_instrument() {
		if ( empty( $_SERVER['HTTP_X_RAVNSIGHT_PROBE'] ) ) {
			return;
		}
		$token  = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_RAVNSIGHT_PROBE'] ) ); // "ts.hmac" (digits.hex); sanitize is a no-op on it and it is HMAC-verified below.
		$parts  = explode( '.', $token );
		$secret = get_option( 'ravnsight_isolation_secret' );
		if ( 2 !== count( $parts ) || ! is_string( $secret ) || ! ctype_digit( $parts[0] )
			|| abs( time() - (int) $parts[0] ) > 60
			|| ! hash_equals( hash_hmac( 'sha256', $parts[0], $secret ), $parts[1] ) ) {
			return; // Fail open: behave like any normal request.
		}

		// Probe-only: record individual queries so we can point at the heavy and
		// the duplicated ones. Never enabled for normal traffic (this branch runs
		// only for an HMAC-signed probe request), so the overhead budget stands.
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- SAVEQUERIES is WordPress core's own query-logging switch; defining it is the entire point.
		}

		// Probe-only: time every outbound HTTP API call (wp_remote_*). A slow or
		// failing external call is a common cause of a slow or broken page, and it
		// never shows up in query profiling.
		add_filter( 'pre_http_request', array( self::class, 'http_start' ), 10, 3 );
		add_action( 'http_api_debug', array( self::class, 'http_end' ), 10, 5 );

		// Append the metrics as a trailing HTML comment the runner parses out of
		// the probe response. We deliberately do NOT use output buffering here:
		// an ob_start() that spans the whole request would either be left open or
		// force us to flush buffers other components may have opened. Instead we
		// echo once on shutdown (last priority), after the page has rendered — the
		// comment lands in the response body and the metrics reflect the full
		// request. Runs only for HMAC-verified probe requests (never cached).
		add_action(
			'shutdown',
			static function () {
				global $wpdb;
				$start   = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- numeric server timing value.
				$metrics = array(
					'php_ms'   => (int) round( ( microtime( true ) - $start ) * 1000 ),
					'queries'  => isset( $wpdb->num_queries ) ? (int) $wpdb->num_queries : 0,
					'mem_mb'   => round( memory_get_peak_usage( true ) / 1048576, 1 ),
					'limit_mb' => self::mem_limit_mb(),
					'http'     => self::analyze_http(),
				) + self::analyze_queries();

				echo "\n<!--ravnsight-probe:" . wp_json_encode( $metrics ) . '-->';
			},
			PHP_INT_MAX
		);
	}

	/** Record the start time of an outbound HTTP call. Never short-circuits it. */
	public static function http_start( $preempt, $args, $url ) {
		self::$http_starts[ (string) $url ][] = microtime( true );
		return $preempt;
	}

	/** Record a finished outbound HTTP call: duration, status, and any error. */
	public static function http_end( $response, $context, $class, $args, $url ) {
		$url   = (string) $url;
		$start = null;
		if ( ! empty( self::$http_starts[ $url ] ) ) {
			$start = array_shift( self::$http_starts[ $url ] );
		}
		$ms    = null !== $start ? (int) round( ( microtime( true ) - $start ) * 1000 ) : 0;
		$code  = 0;
		$error = '';
		if ( is_wp_error( $response ) ) {
			$error = $response->get_error_message();
		} else {
			$code = (int) wp_remote_retrieve_response_code( $response );
		}
		if ( count( self::$http_calls ) < 50 ) {
			self::$http_calls[] = array(
				'url'   => $url,
				'ms'    => $ms,
				'code'  => $code,
				'error' => (string) $error,
			);
		}
	}

	/**
	 * Summarise the probe's outbound HTTP calls: how many, total time, the slowest,
	 * and any that failed or returned an error status.
	 *
	 * @return array{count:int, total_ms:int, failed:int, slow:array}
	 */
	public static function analyze_http() {
		$calls    = self::$http_calls;
		$total    = 0;
		$failed   = 0;
		foreach ( $calls as $c ) {
			$total += (int) $c['ms'];
			if ( '' !== (string) $c['error'] || (int) $c['code'] >= 400 || 0 === (int) $c['code'] ) {
				++$failed;
			}
		}
		usort( $calls, static fn( $a, $b ) => (int) $b['ms'] <=> (int) $a['ms'] );
		// Shorten URLs for display (drop query strings — they can carry secrets).
		$slow = array();
		foreach ( array_slice( $calls, 0, 6 ) as $c ) {
			$c['url'] = preg_replace( '/\?.*$/', '', (string) $c['url'] );
			$slow[]   = $c;
		}
		return array(
			'count'    => count( self::$http_calls ),
			'total_ms' => $total,
			'failed'   => $failed,
			'slow'     => $slow,
		);
	}

	/**
	 * Server-side timed request against a local path (PRG). Results land in
	 * an option, rendered on the Isolation page.
	 */
	public function run_probe() {
		check_admin_referer( 'ravndet_admin' );
		if ( ! \Ravnsight\Detective\Isolation\Session::user_may() ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'ravnsight-detective' ) );
		}

		$path = isset( $_POST['probe_path'] ) ? sanitize_text_field( wp_unslash( $_POST['probe_path'] ) ) : '/';

		$result    = self::measure( $path );
		$history   = (array) get_option( 'ravndet_probe_results', array() );
		$history[] = $result;
		update_option( 'ravndet_probe_results', array_slice( $history, -8 ), false );

		wp_safe_redirect( add_query_arg( 'ravndet_notice', 'probe_done', ravndet_url( 'isolation' ) ) . '#ravndet-probe' );
		exit;
	}

	/**
	 * The shared measurement: a timed, instrumented loopback request against a local
	 * path, returning timing, database profiling AND front-end page weight. Reused by
	 * the isolation probe and by Investigation's "A page is slow" analysis. Does no
	 * storage or redirect — the caller decides what to do with the result.
	 *
	 * @return array{path:string, at:int, total_ms:int, status?:int, bytes?:int, error?:string, assets?:array}
	 */
	public static function measure( string $path ) {
		if ( '' === $path || 0 !== strpos( $path, '/' ) || 0 === strpos( $path, '//' ) ) {
			$path = '/';
		}

		$secret = get_option( 'ravnsight_isolation_secret' );
		if ( ! is_string( $secret ) || strlen( $secret ) < 32 ) {
			$secret = wp_generate_password( 64, false );
			update_option( 'ravnsight_isolation_secret', $secret, false );
		}
		$stamp = (string) time();

		$begin    = microtime( true );
		$response = wp_remote_get(
			home_url( $path ),
			array(
				'timeout'   => 30,
				'sslverify' => apply_filters( 'ravndet_sslverify', true ),
				'headers'   => array(
					'X-Ravnsight-Probe' => $stamp . '.' . hash_hmac( 'sha256', $stamp, $secret ),
					'Cache-Control'     => 'no-cache',
				),
			)
		);
		$total_ms = (int) round( ( microtime( true ) - $begin ) * 1000 );

		$result = array(
			'path'     => $path,
			'at'       => time(),
			'total_ms' => $total_ms,
		);
		if ( is_wp_error( $response ) ) {
			$result['error'] = sanitize_text_field( $response->get_error_message() );
			return $result;
		}

		$body             = (string) wp_remote_retrieve_body( $response );
		$result['status'] = (int) wp_remote_retrieve_response_code( $response );
		$result['bytes']  = strlen( $body );
		if ( preg_match( '/<!--ravnsight-probe:(.+?)-->/s', $body, $m ) ) {
			$metrics = json_decode( $m[1], true );
			if ( is_array( $metrics ) ) {
				$result += array_intersect_key( $metrics, array_flip( array( 'php_ms', 'queries', 'mem_mb', 'limit_mb', 'db_ms', 'slow', 'dupes', 'dupe_runs', 'http' ) ) );
			}
		}
		if ( (int) $result['status'] < 400 && '' !== $body ) {
			$result['assets'] = self::analyze_assets( $body );
		}
		return $result;
	}

	/**
	 * Run the DUE cron jobs one by one under supervision: reschedule and
	 * unschedule exactly like wp-cron.php, then execute inside try/catch —
	 * the answer to "WHICH job is the one that crashes?".
	 */
	public function cron_testrun() {
		check_admin_referer( 'ravndet_admin' );
		if ( ! \Ravnsight\Detective\Isolation\Session::user_may() ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'ravnsight-detective' ) );
		}

		$results = array();
		$ran     = 0;
		// Enumerate due events from the schedule itself (timestamp in the past),
		// consistent with the "cron stalled" signal. Using wp_get_ready_cron_jobs()
		// here would return nothing once wp-cron has spawned on a page load, so the
		// supervised run could report "0 jobs" while a stall signal says otherwise.
		$now = time();
		foreach ( (array) _get_cron_array() as $timestamp => $hooks ) {
			if ( (int) $timestamp > $now ) {
				break; // Sorted ascending: the rest are in the future.
			}
			foreach ( $hooks as $hook => $events ) {
				foreach ( $events as $event ) {
					if ( $ran >= 10 ) {
						break 3;
					}
					$args = isset( $event['args'] ) ? (array) $event['args'] : array();
					if ( ! empty( $event['schedule'] ) ) {
						wp_reschedule_event( $timestamp, (string) $event['schedule'], (string) $hook, $args );
					}
					wp_unschedule_event( $timestamp, (string) $hook, $args );

					$begin = microtime( true );
					$entry = array(
						'hook' => (string) $hook,
						'ok'   => true,
					);
					try {
						do_action_ref_array( (string) $hook, $args ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.NotHyphenLowercase, WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- we deliberately fire WordPress core's and third parties' OWN due cron hooks by their real names.
					} catch ( \Throwable $t ) {
						$entry['ok']    = false;
						$entry['error'] = sanitize_text_field( $t->getMessage() );
						SignalStore::record(
							'error.cron_job_failed',
							'critical',
							sprintf( 'Cron job "%s" throws: %s', (string) $hook, $t->getMessage() ),
							array(
								'type' => 'server',
								'id'   => 'wp-cron',
							),
							array( 'hook' => (string) $hook )
						);
					}
					$entry['ms'] = (int) round( ( microtime( true ) - $begin ) * 1000 );
					$results[]   = $entry;
					++$ran;
				}
			}
		}

		update_option( 'ravndet_cron_testrun', array( 'at' => time(), 'jobs' => $results ), false );

		wp_safe_redirect( add_query_arg( 'ravndet_notice', 'cron_testrun_done', ravndet_url( 'isolation' ) ) . '#ravndet-cron' );
		exit;
	}

	/**
	 * Break down the request's queries: total DB time, the slowest handful, and
	 * duplicated queries (the same statement run more than once). Reads the
	 * SAVEQUERIES log enabled for probe requests. Returns empty pieces when the
	 * log is unavailable.
	 *
	 * @return array<string, mixed>
	 */
	public static function analyze_queries() {
		global $wpdb;
		$out = array( 'db_ms' => null, 'slow' => array(), 'dupes' => array(), 'dupe_runs' => 0 );
		if ( ! ( defined( 'SAVEQUERIES' ) && SAVEQUERIES ) || empty( $wpdb->queries ) || ! is_array( $wpdb->queries ) ) {
			return $out;
		}
		$db_ms = 0.0;
		$rows  = array();
		$norm  = array();
		foreach ( $wpdb->queries as $query ) {
			$sql         = (string) ( $query[0] ?? '' );
			$ms          = (float) ( $query[1] ?? 0 ) * 1000;
			$db_ms      += $ms;
			$caller_full = (string) ( $query[2] ?? '' );
			$frames      = explode( ',', $caller_full );
			$rows[]      = array(
				'ms'          => round( $ms, 1 ),
				'sql'         => self::short_sql( $sql ),
				'caller'      => trim( (string) end( $frames ) ),
				'caller_full' => $caller_full,
			);
			$key = self::normalize_sql( $sql );
			if ( ! isset( $norm[ $key ] ) ) {
				$norm[ $key ] = array( 'n' => 0, 'ms' => 0.0, 'caller' => $caller_full );
			}
			++$norm[ $key ]['n'];
			$norm[ $key ]['ms'] += $ms;
		}
		usort( $rows, static fn( $a, $b ) => $b['ms'] <=> $a['ms'] );
		$out['db_ms'] = (int) round( $db_ms );
		$slow         = array_slice( $rows, 0, 5 );
		foreach ( $slow as &$slow_row ) {
			$slow_row['blame'] = self::blame_query( $slow_row['caller_full'] );
			unset( $slow_row['caller_full'] );
		}
		unset( $slow_row );
		$out['slow'] = $slow;

		$dupes = array();
		foreach ( $norm as $key => $agg ) {
			if ( $agg['n'] > 1 ) {
				$dupes[]           = array(
					'n'     => $agg['n'],
					'ms'    => (int) round( $agg['ms'] ),
					'sql'   => $key,
					'blame' => self::blame_query( (string) $agg['caller'] ),
				);
				$out['dupe_runs'] += $agg['n'] - 1;
			}
		}
		usort( $dupes, static fn( $a, $b ) => $b['n'] <=> $a['n'] );
		$out['dupes'] = array_slice( $dupes, 0, 5 );

		return $out;
	}

	/**
	 * Which file is responsible for a query: walk the caller stack from the
	 * innermost frame outward and name the first that lives in a plugin or theme
	 * (that is what a user can act on); otherwise WordPress core. Reflection is
	 * cheap here — only the top few queries of a signed probe request.
	 */
	private static function blame_query( string $caller_full ): string {
		$frames = array_reverse( array_map( 'trim', explode( ',', $caller_full ) ) );
		foreach ( $frames as $frame ) {
			$file = self::frame_file( $frame );
			if ( '' === $file ) {
				continue;
			}
			$norm = wp_normalize_path( $file );
			if ( preg_match( '#/wp-content/(?:plugins|mu-plugins)/([^/]+)/#', $norm, $m ) ) {
				return $m[1] . ' (' . __( 'plugin', 'ravnsight-detective' ) . ')';
			}
			if ( preg_match( '#/wp-content/themes/([^/]+)/#', $norm, $m ) ) {
				return $m[1] . ' (' . __( 'theme', 'ravnsight-detective' ) . ')';
			}
			if ( str_contains( $norm, '/wp-includes/' ) || str_contains( $norm, '/wp-admin/' ) ) {
				return __( 'WordPress core', 'ravnsight-detective' );
			}
		}

		return __( 'WordPress core', 'ravnsight-detective' );
	}

	/**
	 * Resolve a backtrace-summary frame ("Class->method", "Class::method" or
	 * "function") to the file that defines it. '' when it cannot be resolved
	 * (closures, require(), hooks). Never throws.
	 */
	private static function frame_file( string $frame ): string {
		$frame = trim( $frame );
		if ( '' === $frame || str_contains( $frame, '{closure' ) || str_contains( $frame, "require" ) || str_contains( $frame, "include" ) ) {
			return '';
		}
		try {
			if ( preg_match( '/^([A-Za-z0-9_\\\\]+)(?:->|::)([A-Za-z0-9_]+)$/', $frame, $m ) ) {
				if ( method_exists( $m[1], $m[2] ) ) {
					$ref = new \ReflectionMethod( $m[1], $m[2] );
					return (string) $ref->getFileName();
				}
				return '';
			}
			$fn = rtrim( $frame, '()' );
			if ( function_exists( $fn ) ) {
				$ref = new \ReflectionFunction( $fn );
				return (string) $ref->getFileName();
			}
		} catch ( \Throwable $e ) {
			return '';
		}

		return '';
	}

	/**
	 * A query with its literal values masked, so near-identical statements group
	 * together for duplicate detection. Truncated for storage.
	 */
	private static function normalize_sql( string $sql ): string {
		$sql = preg_replace( "/'[^']*'/", '?', $sql );
		$sql = preg_replace( '/\\b\\d+\\b/', '?', (string) $sql );
		$sql = preg_replace( '/\\s+/', ' ', (string) $sql );

		return substr( trim( (string) $sql ), 0, 180 );
	}

	/**
	 * A query trimmed to a single line, capped for display/storage.
	 */
	private static function short_sql( string $sql ): string {
		$sql = preg_replace( '/\\s+/', ' ', trim( $sql ) );

		return substr( (string) $sql, 0, 180 );
	}

	/**
	 * The request-context memory_limit in MB (0 = unlimited), for a share view.
	 */
	/**
	 * Inspect the fetched HTML for what makes a page heavy: how many scripts, styles,
	 * images and videos it pulls, the largest same-origin assets, and any that 404
	 * (a broken script/stylesheet that stalls or breaks rendering). Bounded: only
	 * same-origin assets, a handful each, short timeouts — this is a manual probe.
	 *
	 * @return array{scripts:int, styles:int, images:int, videos:int, heavy:array, broken:array, img_kb:int}
	 */
	public static function analyze_assets( string $body ) {
		$home = home_url( '/' );
		$host = (string) wp_parse_url( $home, PHP_URL_HOST );

		preg_match_all( '#<script[^>]+src=["\']([^"\']+)["\']#i', $body, $sm );
		preg_match_all( '#<link[^>]+rel=["\']stylesheet["\'][^>]*href=["\']([^"\']+)["\']#i', $body, $cm );
		preg_match_all( '#<link[^>]+href=["\']([^"\']+)["\'][^>]*rel=["\']stylesheet["\']#i', $body, $cm2 );
		preg_match_all( '#<img[^>]+src=["\']([^"\']+)["\']#i', $body, $im );
		preg_match_all( '#<(?:video|source)[\s>]#i', $body, $vm );

		$styles = array_values( array_unique( array_merge( $cm[1], $cm2[1] ) ) );
		$out    = array(
			'scripts' => count( array_unique( $sm[1] ) ),
			'styles'  => count( $styles ),
			'images'  => count( array_unique( $im[1] ) ),
			'videos'  => count( $vm[0] ),
			'heavy'   => array(),
			'broken'  => array(),
			'img_kb'  => 0,
		);

		$checked = 0;
		$measure = function ( $url, $type ) use ( &$out, &$checked, $host, $home ) {
			if ( $checked >= 24 ) {
				return;
			}
			$abs = $url;
			if ( 0 === strpos( $url, '//' ) ) {
				$abs = ( is_ssl() ? 'https:' : 'http:' ) . $url;
			} elseif ( 0 === strpos( $url, '/' ) ) {
				$abs = untrailingslashit( $home ) . $url;
			} elseif ( 0 !== strpos( $url, 'http' ) ) {
				return; // data: URIs, inline, relative fragments — skip
			}
			$h = (string) wp_parse_url( $abs, PHP_URL_HOST );
			if ( '' !== $h && '' !== $host && $h !== $host ) {
				return; // same-origin only — we can only fairly measure our own assets
			}
			++$checked;
			$r = wp_remote_head( $abs, array(
				'timeout'     => 4,
				'redirection' => 2,
				'sslverify'   => apply_filters( 'ravndet_sslverify', true ),
			) );
			if ( is_wp_error( $r ) ) {
				return;
			}
			$code = (int) wp_remote_retrieve_response_code( $r );
			$len  = (int) wp_remote_retrieve_header( $r, 'content-length' );
			if ( $code >= 400 ) {
				$out['broken'][] = array( 'url' => $abs, 'type' => $type, 'code' => $code );
				return;
			}
			if ( 'image' === $type ) {
				$out['img_kb'] += (int) round( $len / 1024 );
			}
			$limit = 'image' === $type ? 300 * 1024 : ( 'script' === $type ? 150 * 1024 : 120 * 1024 );
			if ( $len >= $limit ) {
				$out['heavy'][] = array( 'url' => $abs, 'type' => $type, 'kb' => (int) round( $len / 1024 ) );
			}
		};

		foreach ( array_slice( array_unique( $sm[1] ), 0, 10 ) as $u ) {
			$measure( $u, 'script' );
		}
		foreach ( array_slice( $styles, 0, 8 ) as $u ) {
			$measure( $u, 'style' );
		}
		foreach ( array_slice( array_unique( $im[1] ), 0, 10 ) as $u ) {
			$measure( $u, 'image' );
		}

		usort( $out['heavy'], static fn( $a, $b ) => (int) $b['kb'] <=> (int) $a['kb'] );
		$out['heavy']  = array_slice( $out['heavy'], 0, 6 );
		$out['broken'] = array_slice( $out['broken'], 0, 6 );
		return $out;
	}

	public static function mem_limit_mb(): int {
		$raw = trim( (string) ini_get( 'memory_limit' ) );
		if ( '' === $raw || '-1' === $raw ) {
			return 0;
		}
		$unit  = strtolower( substr( $raw, -1 ) );
		$value = (int) $raw;
		$bytes = match ( $unit ) {
			'g'     => $value * 1024 * 1024 * 1024,
			'm'     => $value * 1024 * 1024,
			'k'     => $value * 1024,
			default => $value,
		};

		return (int) round( $bytes / 1048576 );
	}
}
