<?php
/**
 * Per-module kill switches (module rule 5).
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Core;

defined( 'ABSPATH' ) || exit;

final class FeatureFlags {

	const OPTION = 'ravndet_module_flags';

	/** @var array<string, mixed>|null Per-request cache of the flags option. */
	private static $flags = null;

	/**
	 * Is a module enabled? Default: yes.
	 *
	 * @param string $key Module key.
	 * @return bool
	 */
	public static function enabled( $key ) {
		if ( null === self::$flags ) {
			$opt         = get_option( self::OPTION, array() );
			self::$flags = is_array( $opt ) ? $opt : array();
		}

		return ! isset( self::$flags[ $key ] ) || (bool) self::$flags[ $key ];
	}

	/**
	 * Persist flags from the settings screen.
	 *
	 * @param array $flags key => bool.
	 */
	public static function save( array $flags ) {
		// Autoloaded: it is read on every request during module boot, so it should
		// ride in alloptions, not cost a separate query on no-object-cache sites.
		update_option( self::OPTION, array_map( 'boolval', $flags ), true );
		self::$flags = null; // Reflect the save on the next read.
	}
}
