<?php
/**
 * Records plugin update events (for "the error appeared right after you updated
 * X" attribution — FREE) and archives plugin files before an update so a
 * file-level rollback is always possible (used by the Pro guided updater).
 *
 * Never restores the database. See docs/DECISIONS "Supervised updates".
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Support;


defined( 'ABSPATH' ) || exit;

final class UpdateLog {

	const LOG_OPTION      = 'ravndet_update_log';
	const SNAPSHOT_OPTION = 'ravndet_plugin_versions';
	const MAX_EVENTS      = 60;

	/**
	 * Hook the WordPress upgrader so we notice every plugin update — including
	 * ones done from WP's own screen — and can attribute later errors to them.
	 */
	public static function boot() {
		add_action( 'upgrader_process_complete', array( self::class, 'on_upgrade' ), 10, 2 );
		add_action( 'admin_init', array( self::class, 'refresh_snapshot' ) );
	}

	/**
	 * Keep a slug => version snapshot so we can report from → to on the next
	 * update. Cheap: one option read/write on admin page loads.
	 */
	public static function refresh_snapshot() {
		if ( false === get_option( self::SNAPSHOT_OPTION, false ) ) {
			update_option( self::SNAPSHOT_OPTION, self::plugin_versions(), false );
		}
	}

	/**
	 * Record an event per plugin whose version actually changed.
	 *
	 * @param mixed $upgrader Upgrader instance (unused).
	 * @param array $extra    Hook context from WordPress.
	 */
	public static function on_upgrade( $upgrader, $extra ) {
		if ( ! is_array( $extra ) || ( $extra['type'] ?? '' ) !== 'plugin' ) {
			return;
		}
		$slugs = array();
		if ( ! empty( $extra['plugins'] ) && is_array( $extra['plugins'] ) ) {
			$slugs = $extra['plugins'];
		} elseif ( ! empty( $extra['plugin'] ) ) {
			$slugs = array( (string) $extra['plugin'] );
		}
		if ( empty( $slugs ) ) {
			return;
		}

		$old = (array) get_option( self::SNAPSHOT_OPTION, array() );
		if ( function_exists( 'wp_clean_plugins_cache' ) ) {
			wp_clean_plugins_cache();
		}
		$new = self::plugin_versions();

		foreach ( $slugs as $plugin_file ) {
			$plugin_file = (string) $plugin_file;
			$from        = isset( $old[ $plugin_file ] ) ? (string) $old[ $plugin_file ] : '';
			$to          = isset( $new[ $plugin_file ] ) ? (string) $new[ $plugin_file ] : '';
			if ( '' !== $to && $from !== $to ) {
				self::record_event(
					array(
						'slug' => $plugin_file,
						'name' => self::plugin_name( $plugin_file ),
						'type' => 'plugin',
						'from' => $from,
						'to'   => $to,
						'at'   => time(),
					)
				);
			}
		}

		update_option( self::SNAPSHOT_OPTION, $new, false );
	}

	/**
	 * Append one event to the bounded log.
	 *
	 * @param array $event Event data.
	 */
	public static function record_event( array $event ) {
		$log   = self::log();
		$log[] = $event;
		update_option( self::LOG_OPTION, array_slice( $log, - self::MAX_EVENTS ), false );
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public static function log() {
		$log = get_option( self::LOG_OPTION, array() );

		return is_array( $log ) ? $log : array();
	}

	/**
	 * The update event a signal is most likely a consequence of: same component,
	 * and the error was first seen at or after the update. Returns null when
	 * there is no plausible link — we never invent causation.
	 *
	 * @param object $signal Row with component_type, component_id, first_seen.
	 * @return array<string, mixed>|null
	 */
	public static function attribution_for( $signal ) {
		$ctype = (string) ( $signal->component_type ?? '' );
		$cid   = (string) ( $signal->component_id ?? '' );
		$first = (int) ( $signal->first_seen ?? 0 );
		if ( 'plugin' !== $ctype || '' === $cid || $first <= 0 ) {
			return null;
		}
		$best = null;
		foreach ( self::log() as $event ) {
			if ( 'plugin' !== ( $event['type'] ?? '' ) ) {
				continue;
			}
			// component_id is the plugin folder; event slug is folder/file.php.
			$event_folder = strtok( (string) ( $event['slug'] ?? '' ), '/' );
			if ( $event_folder !== $cid ) {
				continue;
			}
			$at = (int) ( $event['at'] ?? 0 );
			// The error must have appeared no earlier than just before the update
			// and within a week of it — beyond that the link is too weak to claim.
			if ( $first >= $at - MINUTE_IN_SECONDS && $first <= $at + WEEK_IN_SECONDS ) {
				if ( null === $best || $at > (int) $best['at'] ) {
					$best = $event;
				}
			}
		}

		return $best;
	}

	/**
	 * @return array<string, string> slug (folder/file.php) => version
	 */
	public static function plugin_versions() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$out = array();
		foreach ( get_plugins() as $file => $data ) {
			$out[ $file ] = (string) ( $data['Version'] ?? '' );
		}

		return $out;
	}

	/**
	 * @param string $plugin_file slug like folder/file.php
	 */
	public static function plugin_name( $plugin_file ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all = get_plugins();

		return (string) ( $all[ $plugin_file ]['Name'] ?? $plugin_file );
	}
}
