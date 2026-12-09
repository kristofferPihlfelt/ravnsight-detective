<?php
/**
 * The error handler: chained, grouping, attributing.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Modules\ErrorDetective;

use Ravnsight\Detective\Core\SignalStore;
use Ravnsight\Detective\Support\ComponentResolver;

defined( 'ABSPATH' ) || exit;

final class Handler {

	/**
	 * The handler we replaced — ALWAYS delegated to.
	 *
	 * @var callable|null
	 */
	private static $previous = null;

	/**
	 * Re-entrancy guard: an error inside our own recording must never recurse.
	 *
	 * @var bool
	 */
	private static $recording = false;

	/** @var array<string, string> Per-request cache: cheap signature -> fingerprint, so repeats skip backtrace+redaction. */
	private static $seen = array();

	/**
	 * Register the chained handler and the fatal catcher.
	 */
	/** What PHP 8 leaves switched on under the @ operator: the site's level AND these bits. */
	const FATAL_MASK = E_ERROR | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR | E_PARSE;

	/** @var int The site's own error_reporting level, as last seen outside an @. */
	private static $base_level = E_ALL;

	/**
	 * Whether an error arrived under the @ operator. Under @, PHP 8 sets the level to
	 * (the site's level & FATAL_MASK), which equals the bare mask only when the site
	 * runs with the default level. So the test is against the site's own level:
	 * suppressed when the level has dropped to its fatal bits from something wider.
	 * A site whose own level already is fatal-only (or 0) cannot be told apart from
	 * an @: there the error is recorded, since recording is independent of the level.
	 *
	 * @param int $level Current error_reporting().
	 * @param int $base  The site's own level.
	 * @return bool
	 */
	public static function is_suppressed( $level, $base ) {
		if ( 0 !== ( (int) $level & ~self::FATAL_MASK ) ) {
			return false;
		}

		return (int) $level === ( (int) $base & self::FATAL_MASK ) && (int) $base !== (int) $level;
	}

	public static function arm() {
		self::$base_level = error_reporting(); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, PluginCheck.CodeAnalysis.PHPErrorReporting.DirectErrorReportingCall -- read only.
		self::$previous = set_error_handler( array( self::class, 'on_error' ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- error observation IS the product; the previous handler is always delegated to, site behaviour is unchanged.
		register_shutdown_function( array( self::class, 'on_shutdown' ) );
	}

	/**
	 * Error handler. Records, then delegates — behaviour of the site is
	 * never changed by our presence.
	 *
	 * @param int    $errno   Error level.
	 * @param string $errstr  Message.
	 * @param string $errfile File.
	 * @param int    $errline Line.
	 * @return bool
	 */
	public static function on_error( $errno, $errstr, $errfile = '', $errline = 0 ) {
		/*
		 * Record independent of the global error_reporting mask: sites run
		 * with WP_DEBUG off, and the whole point is seeing deprecations,
		 * warnings and notices WITHOUT turning debug display on. The only
		 * thing honoured is the @ operator (PHP 8 sets error_reporting to
		 * exactly the fatal-only mask during suppression).
		 */
		$level = error_reporting(); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, PluginCheck.CodeAnalysis.PHPErrorReporting.DirectErrorReportingCall -- READ-ONLY check for @-suppression; nothing is changed.
		if ( 0 !== ( $level & ~self::FATAL_MASK ) ) {
			self::$base_level = $level; // a level with more than the fatal bits is the site's own level.
		}
		$suppressed = self::is_suppressed( $level, self::$base_level );
		if ( ! self::$recording && ! $suppressed ) {
			self::$recording = true;
			try {
				// Per-request seen-cache: a page can emit the SAME warning tens of
				// thousands of times. Capture the backtrace + redact + fingerprint only
				// on first sight; every repeat this request is a cheap counter bump.
				// Skipped during an isolated session (its banner counts each occurrence).
				$handled      = false;
				$not_isolated = empty( $GLOBALS['ravnsight_isolation_active'] );
				$sig          = $not_isolated ? ( $errno . '|' . $errfile . '|' . $errline . '|' . substr( (string) $errstr, 0, 60 ) ) : '';
				if ( '' !== $sig && isset( self::$seen[ $sig ] ) ) {
					$handled = SignalStore::bump( self::$seen[ $sig ] );
				}
				if ( ! $handled ) {
					$fp = self::record( $errno, (string) $errstr, (string) $errfile, (int) $errline, self::capture_trace() );
					if ( '' !== $sig && is_string( $fp ) && '' !== $fp ) {
						self::$seen[ $sig ] = $fp;
					}
				}
			} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- recording must never break the site.
				// Swallow: the detective must never be the culprit.
			}
			self::$recording = false;
		}

		if ( is_callable( self::$previous ) ) {
			return (bool) call_user_func( self::$previous, $errno, $errstr, $errfile, $errline );
		}

		return false; // Let PHP's internal handler proceed as if we were not here.
	}

	/**
	 * Fatal/OOM catcher.
	 */
	public static function on_shutdown() {
		self::record_db_errors();
		$error = error_get_last();
		if ( null === $error || ! in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ), true ) ) {
			return;
		}
		if ( self::$recording ) {
			return;
		}
		// The fatal-error drop-in runs first (WordPress registers it before plugins
		// load) and has already stored this fatal: do not count it a second time.
		if ( ! empty( $GLOBALS['ravndet_fatal_recorded'] ) ) {
			return;
		}
		self::$recording = true;
		try {
			self::record( $error['type'], (string) $error['message'], (string) $error['file'], (int) $error['line'], self::trace_from_message( (string) $error['message'] ) );
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- shutdown must stay silent.
			// Swallow.
		}
		self::$recording = false;
	}

	/**
	 * Map, attribute and store.
	 *
	 * @param int    $errno Error level.
	 * @param string $message Message.
	 * @param string $file File.
	 * @param int    $line Line.
	 */
	/**
	 * A compact call stack for the current error: file:line + function per frame,
	 * paths redacted downstream. Only meaningful for warnings/deprecations/user
	 * errors (a real fatal has already unwound the stack — see trace_from_message).
	 *
	 * @param int $skip Frames to drop (our own handler plumbing).
	 * @return array<int, string>
	 */
	private static function capture_trace( $skip = 2 ) {
		$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 20 ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- capturing the error's own call stack IS the feature.
		$out    = array();
		foreach ( array_slice( $frames, (int) $skip ) as $f ) {
			if ( empty( $f['file'] ) ) {
				continue;
			}
			$fn = ( isset( $f['class'] ) ? $f['class'] . ( $f['type'] ?? '::' ) : '' ) . (string) ( $f['function'] ?? '' );
			$out[] = $f['file'] . ':' . (int) ( $f['line'] ?? 0 ) . ( '' !== $fn ? ' ' . $fn . '()' : '' );
			if ( count( $out ) >= 12 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Extract the stack trace PHP embeds in an uncaught-exception fatal message
	 * ("… Stack trace: #0 … #1 …"). Empty for plain fatals with no trace.
	 *
	 * @return array<int, string>
	 */
	private static function trace_from_message( $message ) {
		$pos = strpos( (string) $message, 'Stack trace:' );
		if ( false === $pos ) {
			return array();
		}
		$lines = preg_split( '/\r?\n/', trim( substr( (string) $message, $pos + 12 ) ) );
		$out   = array();
		foreach ( (array) $lines as $l ) {
			$l = trim( (string) $l );
			if ( '' !== $l && '#' === $l[0] ) {
				$out[] = $l;
				if ( count( $out ) >= 12 ) {
					break;
				}
			}
		}
		return $out;
	}

	private static function record( $errno, $message, $file, $line, $trace = array() ) {
		list( $type, $severity ) = self::classify( $errno );
		$component               = ComponentResolver::from_file( $file );
		if ( 'plugin' === $component['type'] && in_array( $component['id'], array( dirname( RAVNDET_BASENAME ), RAVNDET_SLUG, RAVNDET_SLUG . '-pro' ), true ) ) {
			// Own noise is a bug to fix, not a signal to show — but never a
			// SILENT one: it goes to the PHP error log (free/pro/partner alike).
			error_log( 'Ravnsight Detective own error (not recorded as a signal): ' . $message . ' in ' . $file . ':' . $line ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- deliberate: our own defects must reach the host log.

			return '';
		}

		$uri = \Ravnsight\Detective\Support\RequestUri::current();

		return SignalStore::record(
			$type,
			$severity,
			$message,
			$component,
			array_filter(
				array(
					'file'  => $file,
					'line'  => $line,
					// The call stack behind the error — the fastest way to the
					// offending line. Redacted (paths) before storage.
					'trace' => ! empty( $trace ) ? array_slice( (array) $trace, 0, 12 ) : null,
					// Errors under WP-CLI (host cron, deploy scripts, wp eval)
					// never hit a visitor — mark them so nobody chases a
					// "works in the browser" ghost.
					'cli'   => defined( 'WP_CLI' ) && WP_CLI ? true : null,
				)
			),
			$uri
		);
	}

	/**
	 * Database errors collected by wpdb during the request ($EZSQL_ERROR).
	 * Zero cost when the request had none.
	 */
	private static function record_db_errors() {
		global $EZSQL_ERROR;

		if ( empty( $EZSQL_ERROR ) || ! is_array( $EZSQL_ERROR ) || self::$recording ) {
			return;
		}
		self::$recording = true;
		try {
			foreach ( array_slice( $EZSQL_ERROR, 0, 10 ) as $db_error ) {
				$query   = (string) ( $db_error['query'] ?? '' );
				$message = (string) ( $db_error['error_str'] ?? 'Database error' );
				// WordPress records the error BEFORE honouring suppress_errors(), so this
				// list also holds errors the caller expected (dbDelta's DESCRIBE probes,
				// insert-or-update). Zero-information ones are dropped and counted; a
				// duplicate-key INSERT is kept at warning (could be a real bug elsewhere).
				$verdict = \Ravnsight\Detective\Support\DbErrorClassifier::classify( $message, $query );
				if ( $verdict['drop'] ) {
					\Ravnsight\Detective\Support\FilteredCounter::bump( 'db' );
					continue;
				}
				// Normalise: strip literals so the same broken query is ONE row.
				$shape = preg_replace( array( "/'[^']*'/", '/\d+/' ), array( '?', 'N' ), $query );
				// Attribute via the TABLE, not a backtrace: at shutdown the stack is the
				// shutdown path, not where the query ran. The table names the owner.
				$attr    = \Ravnsight\Detective\Support\TableAttributor::resolve_db( $query );
				$context = array( 'query_shape' => substr( (string) $shape, 0, 500 ) );
				if ( '' !== $attr['table'] ) {
					$context['table'] = $attr['table'];
				}
				if ( \Ravnsight\Detective\Support\DbErrorClassifier::KIND_SITE !== $verdict['kind'] ) {
					$context['kind'] = $verdict['kind'];
				}
				\Ravnsight\Detective\Core\SignalStore::record(
					'error.db_error',
					$verdict['severity'],
					$message,
					$attr['component'],
					$context
				);
			}
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- shutdown must stay silent.
			// Swallow.
		}
		self::$recording = false;
	}

	/**
	 * PHP error level → signal type + severity (contracts/signal-types.md).
	 *
	 * @param int $errno Error level.
	 * @return array{0: string, 1: string}
	 */
	private static function classify( $errno ) {
		switch ( $errno ) {
			case E_ERROR:
			case E_PARSE:
			case E_CORE_ERROR:
			case E_COMPILE_ERROR:
			case E_USER_ERROR:
			case E_RECOVERABLE_ERROR:
				return array( 'error.php_fatal', 'critical' );
			case E_DEPRECATED:
			case E_USER_DEPRECATED:
				return array( 'error.php_deprecated', 'info' );
			default:
				return array( 'error.php_warning', 'warning' );
		}
	}
}
