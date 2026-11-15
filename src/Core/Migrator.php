<?php
/**
 * dbDelta migrations. Tables mirror contracts/signal/v1 — same fields,
 * same types, same fingerprints — so the cloud connection (Pro, Phase 6)
 * is a transport, never a translation.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Core;

defined( 'ABSPATH' ) || exit;

final class Migrator {

	const SCHEMA_VERSION = 9; // 8 = sync state on the row; 9 = context_dirty.
	const OPTION         = 'ravndet_db_version';
	const LOCK           = 'ravndet_migrate.lock';
	const LOCK_TTL       = 60;   // seconds before a lock left by a crashed request is taken over.
	const WAIT_MS        = 8000; // how long a request that lost the lock waits for the winner.

	/**
	 * Table name helper.
	 *
	 * @param string $name Bare name (signals|snapshots).
	 * @return string
	 */
	public static function table( $name ) {
		global $wpdb;

		return $wpdb->prefix . 'ravndet_' . $name;
	}

	/**
	 * Migrate when the stored schema version is behind.
	 */
	public static function maybe_migrate() {
		if ( (int) get_option( self::OPTION, 0 ) < self::SCHEMA_VERSION ) {
			self::migrate( true );
		}
	}

	/**
	 * Run dbDelta for all tables — in ONE request at a time.
	 *
	 * The first request after an update is never alone: the page load that
	 * notices the new version also spawns wp-cron, and the admin heartbeat /
	 * Pro connection can land in the same second. Two concurrent dbDelta runs
	 * both see the columns missing and the loser's ALTER TABLEs fail with
	 * "Duplicate column name" — recorded by our own error handler as critical
	 * database errors blamed on this plugin. So: an atomic lock row; the loser
	 * waits for the winner to finish and then carries on with the new schema.
	 *
	 * @param bool $only_if_behind True from maybe_migrate(): skip when another
	 *                             request finished the upgrade while we waited for
	 *                             the lock. Activation always runs dbDelta.
	 */
	public static function migrate( $only_if_behind = false ) {
		if ( ! self::acquire_lock() ) {
			self::wait_for_winner();
			return;
		}
		try {
			self::run_migrations( $only_if_behind );
		} finally {
			self::release_lock();
		}
	}

	/**
	 * INSERT IGNORE into wp_options is atomic on the unique option_name key
	 * (the pattern WP_Upgrader::create_lock uses): exactly one request wins.
	 * A lock older than LOCK_TTL belongs to a request that died mid-way and is
	 * taken over.
	 *
	 * @return bool True when this request holds the lock.
	 */
	private static function acquire_lock() {
		global $wpdb;
		$now = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic lock row, must bypass the option cache.
		$won = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )", self::LOCK, (string) $now ) );
		if ( $won ) {
			return true;
		}
		$held_since = (int) self::read_raw( self::LOCK );
		if ( $held_since > 0 && $now - $held_since > self::LOCK_TTL ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- stale-lock takeover; only one UPDATE matches the old value.
			$taken = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) $now, self::LOCK, (string) $held_since ) );
			return 1 === (int) $taken;
		}
		return false;
	}

	private static function release_lock() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lock row, bypasses the option cache on purpose.
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::LOCK ), array( '%s' ) );
		wp_cache_delete( self::LOCK, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
	}

	/**
	 * The request that lost the lock polls until the winner has stored the new
	 * schema version (or released the lock), so the rest of this request runs
	 * against the finished schema instead of half-added columns. Gives up after
	 * WAIT_MS and carries on — a late query failing is better than a hung page.
	 */
	private static function wait_for_winner() {
		$deadline = microtime( true ) + self::WAIT_MS / 1000;
		while ( microtime( true ) < $deadline ) {
			if ( (int) self::read_raw( self::OPTION ) >= self::SCHEMA_VERSION || '' === self::read_raw( self::LOCK ) ) {
				break;
			}
			usleep( 100000 );
		}
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
	}

	/**
	 * Option value straight from the table — the in-request option cache
	 * still holds what was true before the other request ran.
	 *
	 * @param string $name Option name.
	 * @return string '' when absent.
	 */
	private static function read_raw( $name ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must see another request's write.
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );
	}

	/**
	 * The actual dbDelta run; only ever called holding the lock.
	 *
	 * @param bool $only_if_behind See migrate().
	 */
	private static function run_migrations( $only_if_behind ) {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		if ( $only_if_behind && (int) self::read_raw( self::OPTION ) >= self::SCHEMA_VERSION ) {
			return;
		}

		$charset  = $wpdb->get_charset_collate();
		$signals  = self::table( 'signals' );
		$snapshot = self::table( 'snapshots' );

		dbDelta(
			"CREATE TABLE {$signals} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				type VARCHAR(64) NOT NULL,
				fingerprint VARCHAR(64) NOT NULL,
				severity VARCHAR(10) NOT NULL DEFAULT 'info',
				component_type VARCHAR(10) NULL,
				component_id VARCHAR(255) NULL,
				component_version VARCHAR(64) NULL,
				scope VARCHAR(128) NULL,
				scope_local VARCHAR(191) NULL,
				message TEXT NULL,
				context LONGTEXT NULL,
				count INT UNSIGNED NOT NULL DEFAULT 1,
				first_seen INT UNSIGNED NOT NULL,
				last_seen INT UNSIGNED NOT NULL,
				resolved_detected INT UNSIGNED NULL,
				culprit_confirmed INT UNSIGNED NULL,
				pending_fix TEXT NULL,
				iso_count INT UNSIGNED NOT NULL DEFAULT 0,
				resolution TEXT NULL,
				synced_count INT UNSIGNED NOT NULL DEFAULT 0,
				resolution_synced_at INT UNSIGNED NULL,
				muted_at INT UNSIGNED NULL,
				mute_synced_at INT UNSIGNED NULL,
				context_dirty TINYINT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY fingerprint (fingerprint),
				KEY type_last_seen (type, last_seen),
				KEY last_seen (last_seen)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$snapshot} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				taken_at INT UNSIGNED NOT NULL,
				environment LONGTEXT NOT NULL,
				PRIMARY KEY  (id),
				KEY taken_at (taken_at)
			) {$charset};"
		);

		self::migrate_v8( (int) get_option( self::OPTION, 0 ) );

		update_option( self::OPTION, self::SCHEMA_VERSION, true );
	}

	/**
	 * v8 (plugin 1.3.0): sync state and the hide-from-timeline flag live on the
	 * row, not in option maps. Carry the old mute set over, then drop the maps
	 * (the per-fingerprint synced counts are re-derived: synced_count starts at
	 * the current count for Pro so nothing is re-sent, see Sync::adopt_counts).
	 *
	 * @param int $from Schema version before this migration.
	 */
	private static function migrate_v8( $from ) {
		global $wpdb;
		if ( $from >= 8 || $from === 0 ) {
			return;
		}
		$table = self::table( 'signals' );
		$muted = get_option( 'ravndet_muted', array() );
		if ( is_array( $muted ) ) {
			foreach ( $muted as $fingerprint => $at ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration.
				$wpdb->update( $table, array( 'muted_at' => (int) $at ), array( 'fingerprint' => (string) $fingerprint ), array( '%d' ), array( '%s' ) );
			}
		}
		// Everything synced so far is NOT re-sent. Rows outside the old 500-row map
		// were synced back when they were inside it, so every row starts as fully
		// synced; the map then lowers the few that still had a pending delta.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET synced_count = count', $table ) );
		$synced = get_option( 'ravndet_synced_counts', array() );
		if ( is_array( $synced ) ) {
			foreach ( $synced as $fingerprint => $count ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration.
				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET synced_count = LEAST(count, %d) WHERE fingerprint = %s', $table, (int) $count, (string) $fingerprint ) );
			}
		}
		$resolutions = get_option( 'ravndet_synced_resolutions', array() );
		if ( is_array( $resolutions ) ) {
			foreach ( $resolutions as $fingerprint => $at ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration.
				$wpdb->update( $table, array( 'resolution_synced_at' => (int) $at ), array( 'fingerprint' => (string) $fingerprint ), array( '%d' ), array( '%s' ) );
			}
		}
		delete_option( 'ravndet_muted' );
		delete_option( 'ravndet_synced_counts' );
		delete_option( 'ravndet_synced_resolutions' );
	}
}
