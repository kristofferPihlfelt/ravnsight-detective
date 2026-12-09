<?php
/**
 * Manages the optional fatal-error-handler.php drop-in. The drop-in catches
 * fatals that occur BEFORE plugins_loaded (where our shutdown handler is
 * not yet armed) — e.g. a parse error in another plugin's bootstrap.
 *
 * Iron rules (master plan §10.1 spirit): if a foreign drop-in exists we
 * REFUSE to install and tell the user — never overwrite, never wrap blindly.
 * Our drop-in always delegates to WordPress core's handler afterwards.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Modules\ErrorDetective;

defined( 'ABSPATH' ) || exit;

final class Dropin {

	const MARKER = 'Ravnsight Detective drop-in';

	/**
	 * Path to the drop-in location.
	 *
	 * @return string
	 */
	public static function path() {
		return WP_CONTENT_DIR . '/fatal-error-handler.php';
	}

	/**
	 * Status: 'absent' | 'ours' | 'foreign'.
	 *
	 * @return string
	 */
	public static function status() {
		$path = self::path();
		if ( ! file_exists( $path ) ) {
			return 'absent';
		}

		return str_contains( (string) file_get_contents( $path ), self::MARKER ) ? 'ours' : 'foreign';
	}

	/**
	 * Install the drop-in. Refuses over a foreign one.
	 *
	 * @return true|\WP_Error
	 */
	public static function install() {
		if ( 'foreign' === self::status() ) {
			return new \WP_Error( 'ravndet_dropin_foreign', __( 'Another fatal-error-handler.php already exists. Ravnsight Detective will not overwrite it — remove it first if you want early-fatal capture.', 'ravnsight-detective' ) );
		}
		if ( ! wp_is_writable( WP_CONTENT_DIR ) ) {
			return new \WP_Error( 'ravndet_dropin_unwritable', __( 'wp-content is not writable.', 'ravnsight-detective' ) );
		}

		// Copy the bundled, ready-to-run drop-in verbatim — Ravnsight generates no
		// code: the signals table and our own slugs are resolved at runtime inside
		// the drop-in. Copying a bundled file is the sanctioned way to install one.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- WP_Filesystem needs credentials not present at admin-post; copying our own bundled file to a fixed wp-content path.
		if ( ! copy( __DIR__ . '/dropin-fatal-error-handler.php', self::path() ) ) {
			return new \WP_Error( 'ravndet_dropin_copy', __( 'Could not write the fatal-error handler to wp-content.', 'ravnsight-detective' ) );
		}

		return true;
	}

	/**
	 * The drop-in is a COPY in wp-content, so a plugin update does not change it by
	 * itself. Once per plugin version, replace our installed copy when it differs
	 * from the bundled one (never a foreign file, never when none is installed).
	 */
	public static function refresh_if_outdated() {
		if ( RAVNDET_VERSION === get_option( 'ravndet_dropin_synced' ) ) {
			return;
		}
		update_option( 'ravndet_dropin_synced', RAVNDET_VERSION, true );
		if ( 'ours' !== self::status() || ! wp_is_writable( self::path() ) ) {
			return;
		}
		$bundled = __DIR__ . '/dropin-fatal-error-handler.php';
		if ( md5_file( $bundled ) !== md5_file( self::path() ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- same sanctioned copy of our own bundled file as install().
			copy( $bundled, self::path() );
		}
	}

	/**
	 * Remove OUR drop-in (never a foreign one).
	 */
	public static function uninstall() {
		if ( 'ours' === self::status() ) {
			wp_delete_file( self::path() );
		}
	}
}
