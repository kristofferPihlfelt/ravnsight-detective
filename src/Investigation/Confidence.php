<?php
/**
 * Ordinal confidence for an investigation hypothesis — the same ladder the
 * platform uses (concept §5.3). Never a percentage. CONFIRMED is reserved for a
 * reproducible isolation test; the engine never awards it from correlation alone.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Investigation;

defined( 'ABSPATH' ) || exit;

final class Confidence {

	const LOW       = 'low';
	const MEDIUM    = 'medium';
	const HIGH      = 'high';
	const CONFIRMED = 'confirmed';

	/** @return int Higher = stronger. */
	public static function rank( $level ) {
		$order = array( self::LOW => 1, self::MEDIUM => 2, self::HIGH => 3, self::CONFIRMED => 4 );
		return isset( $order[ $level ] ) ? $order[ $level ] : 0;
	}

	public static function label( $level ) {
		switch ( $level ) {
			case self::CONFIRMED:
				return __( 'Confirmed', 'ravnsight-detective' );
			case self::HIGH:
				return __( 'High confidence', 'ravnsight-detective' );
			case self::MEDIUM:
				return __( 'Medium confidence', 'ravnsight-detective' );
			default:
				return __( 'Low confidence', 'ravnsight-detective' );
		}
	}

	/** A CSS-ish tone name for the badge. */
	public static function tone( $level ) {
		switch ( $level ) {
			case self::CONFIRMED:
				return 'confirmed';
			case self::HIGH:
				return 'high';
			case self::MEDIUM:
				return 'medium';
			default:
				return 'low';
		}
	}
}
