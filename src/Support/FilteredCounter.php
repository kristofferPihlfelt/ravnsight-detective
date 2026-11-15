<?php
/**
 * Counts the noise the detectors deliberately did NOT record (bot 404s,
 * uninformative JS errors), per day, so the dashboard can say "filtered out
 * N in the last 24 h" — a clean list must look deliberate, not empty.
 * One small autoloaded option, bounded to three days.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Support;

defined( 'ABSPATH' ) || exit;

final class FilteredCounter {

	const OPTION = 'ravndet_filtered';

	/**
	 * @param string $bucket 'links' | 'js' | 'db'.
	 */
	public static function bump( $bucket ) {
		$data = get_option( self::OPTION, array() );
		$data = is_array( $data ) ? $data : array();
		$day  = gmdate( 'Ymd' );
		if ( ! isset( $data[ $day ] ) || ! is_array( $data[ $day ] ) ) {
			$data[ $day ] = array();
		}
		$data[ $day ][ $bucket ] = (int) ( $data[ $day ][ $bucket ] ?? 0 ) + 1;
		// Keep today + two days back.
		krsort( $data );
		$data = array_slice( $data, 0, 3, true );
		update_option( self::OPTION, $data, true );
	}

	/**
	 * Totals over roughly the last 24 h (today + yesterday).
	 *
	 * @return array{links: int, js: int, db: int, total: int}
	 */
	public static function last_24h() {
		$data = get_option( self::OPTION, array() );
		$data = is_array( $data ) ? $data : array();
		$out  = array( 'links' => 0, 'js' => 0, 'db' => 0 );
		foreach ( array( gmdate( 'Ymd' ), gmdate( 'Ymd', time() - DAY_IN_SECONDS ) ) as $day ) {
			foreach ( $out as $k => $v ) {
				$out[ $k ] += (int) ( $data[ $day ][ $k ] ?? 0 );
			}
		}
		$out['total'] = $out['links'] + $out['js'] + $out['db'];

		return $out;
	}
}
