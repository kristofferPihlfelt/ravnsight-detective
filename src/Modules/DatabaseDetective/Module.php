<?php
/**
 * DatabaseDetective: table-level database health that no PHP error surfaces —
 * a crashed/unreadable table, a table that has grown very large or is growing
 * fast, and orphaned rows piling up. Detection only: Ravnsight never repairs,
 * cleans or optimises the database. Heavy queries, run at most once a day.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Modules\DatabaseDetective;

use Ravnsight\Detective\Core\ModuleInterface;
use Ravnsight\Detective\Core\SignalStore;

defined( 'ABSPATH' ) || exit;

final class Module implements ModuleInterface {

	/** Run at most once a day — these queries are heavier than the health checks. */
	const CHECK_INTERVAL = DAY_IN_SECONDS;

	/** A single table this large is worth a heads-up (bytes). ~1 GB. */
	const TABLE_LARGE = 1073741824;

	/** Growth since the last snapshot that is worth flagging (bytes). ~250 MB. */
	const TABLE_GROWTH = 268435456;

	/** Orphaned postmeta rows over this count = cruft worth cleaning (by a human). */
	const ORPHAN_WARN = 20000;

	/** Where the previous per-table size snapshot lives. */
	const SNAPSHOT_OPT = 'ravndet_db_table_sizes';

	public static function key() {
		return 'database_detective';
	}

	public function boot() {
		// These checks are heavy (CHECK TABLE on every table, a join over all of
		// postmeta): they run from the daily cron event, never on a visitor's page
		// load. They used to run on whichever request came first after the interval,
		// an anonymous visitor's included.
		add_action( 'ravndet_daily', array( $this, 'check' ), 20 );
		if ( wp_doing_cron() ) {
			return;
		}
		// When WP-cron does not run at all, an administrator's request in wp-admin
		// carries them instead (still at most once a day).
		if ( is_admin() ) {
			add_action( 'shutdown', array( $this, 'check_from_admin' ), 97 );
		}
	}

	/** Fallback carrier: only for someone who may use the plugin, and never over AJAX. */
	public function check_from_admin() {
		if ( wp_doing_ajax() || ! current_user_can( ravndet_cap() ) ) {
			return;
		}
		$this->check();
	}

	/** Throttled daily; each check fails safe (records nothing if it can't tell). */
	public function check() {
		if ( ! \Ravnsight\Detective\Core\Schedule::due( 'db', self::CHECK_INTERVAL ) ) {
			return;
		}

		$this->check_crashed_tables();
		$this->check_table_sizes();
		$this->check_orphan_data();
	}

	/**
	 * Crashed / unreadable tables. CHECK TABLE is expensive, so we only run it
	 * against the crash-prone MyISAM tables in this database (InnoDB does not
	 * crash the same way) and only report tables MySQL itself marks not-OK.
	 */
	private function check_crashed_tables() {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- diagnostic, throttled daily.
		$myisam = $wpdb->get_col( $wpdb->prepare(
			'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND ENGINE = %s AND TABLE_NAME LIKE %s LIMIT 200',
			DB_NAME,
			'MyISAM',
			$wpdb->esc_like( $wpdb->prefix ) . '%' // this site's tables, not a neighbour's in the same database
		) );
		if ( empty( $myisam ) ) {
			return;
		}
		$crashed = array();
		foreach ( $myisam as $table ) {
			// Backtick-quote the identifier; names come from information_schema, not user input.
			$safe = '`' . str_replace( '`', '', (string) $table ) . '`';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- CHECK TABLE takes a table identifier (not prepareable); $safe is backtick-quoted and sourced from information_schema, never user input.
			$rows = $wpdb->get_results( "CHECK TABLE {$safe} QUICK" );
			foreach ( (array) $rows as $row ) {
				$status = strtolower( (string) ( $row->Msg_type ?? '' ) );
				$text   = strtolower( (string) ( $row->Msg_text ?? '' ) );
				if ( 'status' === $status && 'ok' === $text ) {
					continue;
				}
				if ( in_array( $status, array( 'error', 'warning' ), true ) ) {
					$crashed[] = (string) $table;
				}
			}
		}
		// phpcs:enable
		$crashed = array_values( array_unique( $crashed ) );
		if ( empty( $crashed ) ) {
			return;
		}
		SignalStore::touch(
			'db.table_crashed',
			'critical',
			sprintf(
				'Database table(s) report errors and may be corrupted: %s. A crashed table can break the pages that read it. Ask your host to repair it (Ravnsight never touches the database).',
				implode( ', ', array_slice( $crashed, 0, 5 ) )
			),
			array( 'type' => 'core', 'id' => 'database' ),
			array( 'tables' => $crashed )
		);
	}

	/** Very large tables, and tables that grew a lot since the last snapshot. */
	private function check_table_sizes() {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- diagnostic, throttled daily.
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT TABLE_NAME AS name, (DATA_LENGTH + INDEX_LENGTH) AS bytes
			 FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME LIKE %s',
			DB_NAME,
			$wpdb->esc_like( $wpdb->prefix ) . '%'
		) );
		// phpcs:enable
		if ( empty( $rows ) ) {
			return;
		}

		$sizes = array();
		foreach ( $rows as $row ) {
			$sizes[ (string) $row->name ] = (int) $row->bytes;
		}
		$previous = (array) get_option( self::SNAPSHOT_OPT, array() );
		update_option( self::SNAPSHOT_OPT, $sizes, false );

		// Pick the single most notable table: fastest grower over the threshold,
		// else the largest table over the large threshold.
		$worst      = null;
		$worst_kind = '';
		$worst_val  = 0;
		foreach ( $sizes as $name => $bytes ) {
			$grew = isset( $previous[ $name ] ) ? $bytes - (int) $previous[ $name ] : 0;
			if ( $grew >= self::TABLE_GROWTH && $grew > $worst_val ) {
				$worst = $name; $worst_kind = 'growth'; $worst_val = $grew;
			}
		}
		if ( null === $worst ) {
			foreach ( $sizes as $name => $bytes ) {
				if ( $bytes >= self::TABLE_LARGE && $bytes > $worst_val ) {
					$worst = $name; $worst_kind = 'large'; $worst_val = $bytes;
				}
			}
		}
		if ( null === $worst ) {
			return;
		}

		$mb = round( $sizes[ $worst ] / 1048576 );
		if ( 'growth' === $worst_kind ) {
			$grew_mb = round( $worst_val / 1048576 );
			$message = sprintf( 'Table %s grew about %d MB since yesterday (now %d MB). Rapid growth often means runaway logs, transients or post revisions.', $worst, $grew_mb, $mb );
		} else {
			$message = sprintf( 'Table %s is %d MB. A single very large table can slow queries and backups; worth reviewing what fills it.', $worst, $mb );
		}
		SignalStore::touch(
			'db.table_growth',
			'warning',
			$message,
			array( 'type' => 'core', 'id' => $worst ),
			array( 'bytes' => $sizes[ $worst ], 'grew_bytes' => 'growth' === $worst_kind ? $worst_val : 0 )
		);
	}

	/** Orphaned postmeta (rows whose parent post is gone) — cruft, detection only. */
	private function check_orphan_data() {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- diagnostic, throttled daily.
		$orphans = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.ID IS NULL"
		);
		// phpcs:enable
		if ( $orphans < self::ORPHAN_WARN ) {
			return;
		}
		SignalStore::touch(
			'db.orphan_data',
			'warning',
			sprintf( 'About %s orphaned postmeta rows (their post was deleted) are still in the database. Harmless but bloats the table; a maintenance plugin or your host can clean them.', number_format_i18n( $orphans ) ),
			array( 'type' => 'core', 'id' => 'wp_postmeta' ),
			array( 'orphans' => $orphans )
		);
	}
}
