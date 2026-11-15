<?php
/**
 * One autoloaded throttle for every "run at most once per interval on
 * shutdown" gate (health, cron, database, abuse, http probes).
 *
 * Each module used to carry its own transient. On a site with NO external
 * object cache — the common case on shared hosting — a transient lives in the
 * (non-autoloaded) options table, so every gate cost up to two extra SELECTs on
 * every uncached front-end request: ~8–10 queries spent only to decide NOT to
 * run. This store keeps all gate deadlines in a single AUTOLOADED option, so
 * the read rides along with alloptions for free and a write happens only when a
 * gate actually fires (at most once per interval per key).
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Core;

defined( 'ABSPATH' ) || exit;

final class Schedule {

	const OPT = 'ravndet_schedule';

	/** @var array<string,int>|null In-request cache of the deadlines map. */
	private static $cache = null;

	/**
	 * True at most once per $interval seconds for $key, recording the next
	 * deadline when it fires. Same throttle semantics as the old transients
	 * (and the same benign race: two concurrent requests may both fire once).
	 *
	 * @param string $key      Gate key (e.g. 'health', 'cron').
	 * @param int    $interval Seconds between runs.
	 * @return bool
	 */
	public static function due( $key, $interval ) {
		if ( null === self::$cache ) {
			self::$cache = (array) get_option( self::OPT, array() );
		}
		$now  = time();
		$next = isset( self::$cache[ $key ] ) ? (int) self::$cache[ $key ] : 0;
		if ( $now < $next ) {
			return false;
		}
		self::$cache[ $key ] = $now + (int) $interval;
		update_option( self::OPT, self::$cache, true ); // autoloaded: free to read next time.
		return true;
	}

	/**
	 * Clear every gate so all polled detectors re-run on the next request.
	 * Used by the "Re-check now" admin action.
	 */
	public static function flush() {
		self::$cache = array();
		delete_option( self::OPT );
	}
}
