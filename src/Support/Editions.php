<?php
/**
 * The free and the Pro edition are two plugin folders that share what they keep on
 * the site: the tables, the `ravndet_*` options, the fatal-error drop-in, the
 * isolation loader and the backup folder. This finds the other folder.
 *
 * Plain PHP on purpose: it is used by uninstall.php, where the plugin is not loaded.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Editions {

	/** The main file every edition has, whatever its folder is called. */
	const MAIN_FILE = 'ravnsight-detective.php';

	/** Found in the header of every edition's main file. */
	const HEADER_MARK = 'Text Domain:       ravnsight-detective';

	/**
	 * Folders in $plugins_dir, other than $own_folder, that hold an edition of this
	 * plugin. Active or not: a Pro that is switched off for a moment still owns its data.
	 *
	 * @param string $plugins_dir Absolute path of the plugins directory.
	 * @param string $own_folder  Folder name of the edition asking (not a path).
	 * @return string[] Folder names.
	 */
	public static function others( $plugins_dir, $own_folder ) {
		$found = array();
		$dirs  = @scandir( $plugins_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an unreadable directory means "none found".
		if ( false === $dirs ) {
			return $found;
		}
		foreach ( $dirs as $dir ) {
			if ( '.' === $dir || '..' === $dir || $dir === $own_folder ) {
				continue;
			}
			$main = rtrim( $plugins_dir, '/\\' ) . DIRECTORY_SEPARATOR . $dir . DIRECTORY_SEPARATOR . self::MAIN_FILE;
			if ( ! is_file( $main ) ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file's first bytes, no WP filesystem needed.
			$head = (string) @file_get_contents( $main, false, null, 0, 4096 );
			if ( false !== strpos( $head, self::HEADER_MARK ) ) {
				$found[] = $dir;
			}
		}

		return $found;
	}
}
