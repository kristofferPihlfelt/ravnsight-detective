<?php
/**
 * Read-only viewer for the site's WordPress debug.log — the raw truth that sits
 * behind our structured signals. Shows whether logging is on, tails the file
 * (newest entries first, stack traces kept intact). It never modifies the log —
 * viewing only; the plugin does not write anywhere in wp-content.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Admin;

defined( 'ABSPATH' ) || exit;

final class DebugLog {

	/** How much of the tail to read. */
	const MAX_BYTES = 262144; // 256 KB

	/** Most entries to display. */
	const MAX_ENTRIES = 300;

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 26 );
	}

	public function register_menu() {
		add_submenu_page(
			'ravnsight-detective',
			__( 'Debug log', 'ravnsight-detective' ),
			__( 'Debug log', 'ravnsight-detective' ),
			ravndet_cap(),
			'ravnsight-detective-debug-log',
			array( $this, 'render_page' )
		);
	}

	/** Whether WordPress is configured to write a debug log. */
	public static function enabled() {
		return defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG;
	}

	/** Resolve the debug.log path from WP_DEBUG_LOG (custom path, or the default). */
	public static function log_path() {
		if ( defined( 'WP_DEBUG_LOG' ) && is_string( WP_DEBUG_LOG ) && '' !== WP_DEBUG_LOG ) {
			return (string) WP_DEBUG_LOG;
		}
		return WP_CONTENT_DIR . '/debug.log';
	}

	/**
	 * The tail of the log, grouped into entries (a new entry starts with "[..."),
	 * newest first. Each entry keeps its multi-line stack trace together.
	 *
	 * @return array<int, string>
	 */
	public static function entries() {
		$path = self::log_path();
		if ( ! is_readable( $path ) ) {
			return array();
		}
		$size = (int) filesize( $path );
		if ( $size <= 0 ) {
			return array();
		}
		$offset = max( 0, $size - self::MAX_BYTES );
		// phpcs:disable WordPress.WP.AlternativeFunctions -- reading a bounded tail of our own log file; WP_Filesystem cannot seek.
		$fh = fopen( $path, 'rb' );
		if ( ! $fh ) {
			return array();
		}
		if ( $offset > 0 ) {
			fseek( $fh, $offset );
			fgets( $fh ); // drop the partial first line
		}
		$data = (string) stream_get_contents( $fh );
		fclose( $fh );
		// phpcs:enable

		$lines   = preg_split( '/\r?\n/', trim( $data ) );
		$entries = array();
		$current = '';
		foreach ( (array) $lines as $line ) {
			if ( 1 === preg_match( '/^\[/', $line ) && '' !== $current ) {
				$entries[] = $current;
				$current   = $line;
			} else {
				$current = '' === $current ? $line : $current . "\n" . $line;
			}
		}
		if ( '' !== $current ) {
			$entries[] = $current;
		}
		$entries = array_reverse( $entries );
		return array_slice( $entries, 0, self::MAX_ENTRIES );
	}

	public function render_page() {
		if ( ! current_user_can( ravndet_cap() ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'ravnsight-detective' ) );
		}
		$ravndet_log_enabled = self::enabled();
		$ravndet_log_path    = self::log_path();
		$ravndet_log_exists  = is_readable( $ravndet_log_path );
		$ravndet_log_size    = $ravndet_log_exists ? (int) filesize( $ravndet_log_path ) : 0;
		$ravndet_log_entries = self::entries();

		require RAVNDET_PATH . 'templates/admin-debug-log.php';
	}

}

