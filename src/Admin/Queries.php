<?php
/**
 * Read-side queries for the admin screens. Table names go through the %i
 * placeholder (WP 6.2+); LIKE patterns are bound parameters.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Admin;

use Ravnsight\Detective\Core\Migrator;

defined( 'ABSPATH' ) || exit;

final class Queries {

	/**
	 * "Still a problem": not resolved and not muted (or seen again since the
	 * mute). The dashboard counts and the timeline's default view must agree,
	 * so both use this exact clause.
	 */
	const ACTIVE = ' AND resolved_detected IS NULL AND ( muted_at IS NULL OR last_seen > muted_at )';

	/**
	 * Dashboard numbers: last 24 h and 7 d, per-type table, spike flag.
	 *
	 * @return array
	 */
	public static function dashboard() {
		global $wpdb;
		$table = Migrator::table( 'signals' );
		$day   = time() - DAY_IN_SECONDS;
		$week  = time() - WEEK_IN_SECONDS;
		$error = $wpdb->esc_like( 'error.' ) . '%';
		$chang = $wpdb->esc_like( 'change.' ) . '%';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- own table, admin-only read, indexed columns; self::ACTIVE is a fixed literal, never input.
		// Headline = the number of DISTINCT real errors (warning+critical), NOT the
		// sum of occurrences: the same error firing 50 000x is still ONE thing to
		// fix. Deprecations (severity 'info') are counted separately as noise.
		// Only ACTIVE rows count: a problem marked resolved (or muted) is not
		// "needs attention", and the timeline hides it by default — the cards
		// must not say 2 when the list shows 1.
		$errors_distinct_24h = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE type LIKE %s AND severity IN ('warning','critical') AND last_seen >= %d" . self::ACTIVE, $table, $error, $day ) );
		$errors_occ_24h      = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(count),0) FROM %i WHERE type LIKE %s AND severity IN ('warning','critical') AND last_seen >= %d" . self::ACTIVE, $table, $error, $day ) );
		$errors_distinct_7d  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE type LIKE %s AND severity IN ('warning','critical') AND last_seen >= %d" . self::ACTIVE, $table, $error, $week ) );
		// Spike = NEW distinct real errors. A row's `count` is lifetime, so summing
		// counts over "last 24 h" would make one month-old row with 34 hits look
		// like a surge every day. Compare problems that first appeared in the last
		// 24 h with the daily average of the six days before.
		$new_24h             = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE type LIKE %s AND severity IN ('warning','critical') AND first_seen >= %d" . self::ACTIVE, $table, $error, $day ) );
		$new_prior_6d        = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE type LIKE %s AND severity IN ('warning','critical') AND first_seen >= %d AND first_seen < %d", $table, $error, $week, $day ) );
		$deprec_distinct_24h = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE type LIKE %s AND severity = 'info' AND last_seen >= %d" . self::ACTIVE, $table, $error, $day ) );
		$deprec_occ_24h      = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(count),0) FROM %i WHERE type LIKE %s AND severity = 'info' AND last_seen >= %d" . self::ACTIVE, $table, $error, $day ) );
		$changes_7d          = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE type LIKE %s AND last_seen >= %d', $table, $chang, $week ) );
		$fatals_distinct_24h = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE type = %s AND last_seen >= %d' . self::ACTIVE, $table, 'error.php_fatal', $day ) );
		$fatals_occ_24h      = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(count),0) FROM %i WHERE type = %s AND last_seen >= %d' . self::ACTIVE, $table, 'error.php_fatal', $day ) );
		// Severity split for the headline, so "25 errors / 1402 occurrences" is not one
		// scary number. Non-change signals only; changes are counted separately.
		$notchange = $wpdb->esc_like( 'change.' ) . '%';
		$sev_counts = static function ( $sev ) use ( $wpdb, $table, $day, $notchange ) {
			return array(
				'distinct' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE severity = %s AND type NOT LIKE %s AND last_seen >= %d" . self::ACTIVE, $table, $sev, $notchange, $day ) ),
				'occ'      => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(count),0) FROM %i WHERE severity = %s AND type NOT LIKE %s AND last_seen >= %d" . self::ACTIVE, $table, $sev, $notchange, $day ) ),
			);
		};
		$critical_24h = $sev_counts( 'critical' );
		$warning_24h  = $sev_counts( 'warning' );
		$info_24h     = $sev_counts( 'info' );
		// phpcs:enable
		// "Latest" on the dashboard = the head of the timeline, under the SAME
		// rules (window + show-resolved settings, change log deduped the same
		// way), so the two screens never disagree about what is going on.
		$latest         = self::latest_problems( 6 );
		$latest_changes = self::latest_changes( 5 );

		return array(
			'errors_distinct_24h' => $errors_distinct_24h,
			'errors_occ_24h'      => $errors_occ_24h,
			'errors_distinct_7d'  => $errors_distinct_7d,
			'deprec_distinct_24h' => $deprec_distinct_24h,
			'deprec_occ_24h'      => $deprec_occ_24h,
			'changes_7d'          => $changes_7d,
			'fatals_distinct_24h' => $fatals_distinct_24h,
			'fatals_occ_24h'      => $fatals_occ_24h,
			// At least three new real errors today, and more than the prior daily
			// average (deprecations excluded, resolved rows excluded).
			'spike'               => $new_24h >= 3 && $new_24h > $new_prior_6d / 6,
			'critical_24h'        => $critical_24h,
			'warning_24h'         => $warning_24h,
			'info_24h'            => $info_24h,
			'needs_attention'     => $critical_24h['distinct'] + $warning_24h['distinct'],
			'latest'              => $latest,
			'latest_changes'      => $latest_changes,
			'tiles'               => self::category_tiles(),
			'filtered_24h'        => \Ravnsight\Detective\Support\FilteredCounter::last_24h(),
		);
	}

	/**
	 * Which problem CATEGORY a signal type belongs to (pure; unit-tested).
	 * Order matters — specific error.* types win before the generic buckets.
	 *
	 * @param string $type     Signal type.
	 * @param string $severity Signal severity.
	 * @return string Category key.
	 */
	public static function category_for( $type, $severity = '' ) {
		$type = (string) $type;
		if ( 'error.php_fatal' === $type ) {
			return 'fatals';
		}
		if ( 'error.db_error' === $type || 'db.autoload_bloat' === $type ) {
			return 'database';
		}
		if ( 'error.mail_failed' === $type ) {
			return 'mail';
		}
		if ( str_starts_with( $type, 'error.wc' ) || str_starts_with( $type, 'wc.' ) ) {
			return 'woocommerce';
		}
		if ( 'error.js_error' === $type ) {
			return 'js';
		}
		if ( in_array( $type, array( 'error.cron_stalled', 'error.as_failed', 'error.as_backlog', 'config.wp_cron_broken', 'content.missed_schedule' ), true ) ) {
			return 'cron';
		}
		if ( str_starts_with( $type, 'perf.' ) ) {
			return 'performance';
		}
		if ( str_starts_with( $type, 'http.' ) ) {
			return 'links_http';
		}
		if ( str_starts_with( $type, 'config.' ) ) {
			return 'config';
		}
		if ( str_starts_with( $type, 'abuse.' ) ) {
			return 'abuse';
		}
		if ( str_starts_with( $type, 'change.' ) ) {
			return 'changes';
		}
		if ( str_starts_with( $type, 'error.' ) && 'info' === $severity ) {
			return 'notices';
		}
		if ( str_starts_with( $type, 'error.' ) ) {
			return 'errors';
		}
		return 'other';
	}

	/**
	/**
	 * One row per problem TYPE still active (unresolved, unmuted) and seen in the
	 * last 7 days: distinct + occurrence counts, a severity class and the
	 * component with the most hits in that type, ordered by priority (urgent
	 * first). Only non-empty categories are returned; changes are not problems
	 * and have their own card + log. One grouped query, bucketed in PHP (pure
	 * part unit-tested). Same ACTIVE rule as the timeline's default view.
	 *
	 * @return array<int, array{key: string, distinct: int, occ: int, sev: string, top: ?array{id: string, type: string, hits: int}}>
	 */
	public static function category_tiles() {
		global $wpdb;
		$table = Migrator::table( 'signals' );
		$week  = time() - WEEK_IN_SECONDS;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- own table, admin-only read, indexed; self::ACTIVE is a fixed literal.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT type, severity, component_type, component_id, COUNT(*) AS d, COALESCE(SUM(count),0) AS o FROM %i WHERE last_seen >= %d' . self::ACTIVE . ' GROUP BY type, severity, component_type, component_id', $table, $week ) );

		return self::bucket_categories( $rows );
	}

	/**
	 * Pure half of category_tiles(): bucket grouped rows into the ordered
	 * per-type table.
	 *
	 * @param array<int, object> $rows type, severity, component_type, component_id, d, o.
	 * @return array<int, array{key: string, distinct: int, occ: int, sev: string, top: ?array{id: string, type: string, hits: int}}>
	 */
	public static function bucket_categories( array $rows ) {
		$rank = array( 'info' => 1, 'warning' => 2, 'critical' => 3 );
		$cats = array();
		foreach ( $rows as $r ) {
			$key = self::category_for( (string) $r->type, (string) $r->severity );
			if ( 'other' === $key || 'changes' === $key ) {
				continue;
			}
			if ( ! isset( $cats[ $key ] ) ) {
				$cats[ $key ] = array( 'key' => $key, 'distinct' => 0, 'occ' => 0, 'rank' => 0, 'by_component' => array() );
			}
			$cats[ $key ]['distinct'] += (int) $r->d;
			$cats[ $key ]['occ']      += (int) $r->o;
			$cats[ $key ]['rank']      = max( $cats[ $key ]['rank'], $rank[ (string) $r->severity ] ?? 1 );
			$cid                       = trim( (string) ( $r->component_id ?? '' ) );
			if ( '' !== $cid ) {
				$ckey = (string) ( $r->component_type ?? '' ) . '|' . $cid;
				if ( ! isset( $cats[ $key ]['by_component'][ $ckey ] ) ) {
					$cats[ $key ]['by_component'][ $ckey ] = array( 'id' => $cid, 'type' => (string) ( $r->component_type ?? '' ), 'hits' => 0 );
				}
				$cats[ $key ]['by_component'][ $ckey ]['hits'] += (int) $r->o;
			}
		}

		$sev_class = array( 3 => 'critical', 2 => 'warning', 1 => 'info' );
		$order     = array( 'fatals', 'errors', 'database', 'woocommerce', 'mail', 'cron', 'links_http', 'performance', 'config', 'js', 'abuse', 'notices' );
		$out       = array();
		foreach ( $order as $key ) {
			if ( ! isset( $cats[ $key ] ) ) {
				continue;
			}
			$top = null;
			foreach ( $cats[ $key ]['by_component'] as $c ) {
				if ( null === $top || $c['hits'] > $top['hits'] ) {
					$top = $c;
				}
			}
			$out[] = array(
				'key'      => $key,
				'distinct' => (int) $cats[ $key ]['distinct'],
				'occ'      => (int) $cats[ $key ]['occ'],
				'sev'      => $sev_class[ $cats[ $key ]['rank'] ] ?? 'info',
				'top'      => $top,
			);
		}
		return $out;
	}

	/**
	 * Timeline rows = CURRENT PROBLEMS: state signals within the window. Events
	 * (change.*, isolation.*) are a dated log — see changes() — never problems.
	 *
	 * @param string $type_group    '' | error.
	 * @param string $severity      '' | info | warning | critical.
	 * @param string $sort          recent | severity.
	 * @param bool   $show_resolved Include resolved + hidden rows.
	 * @param int    $days          Window in days; 0 = everything kept.
	 * @return array
	 */
	public static function timeline( $type_group = '', $severity = '', $sort = 'recent', $show_resolved = false, $days = 7 ) {
		global $wpdb;
		$table = Migrator::table( 'signals' );

		$type_like = 'error' === $type_group ? $wpdb->esc_like( 'error.' ) . '%' : '%';
		// Severity is validated against a fixed list; '%' matches all when unset.
		$severity_like = in_array( $severity, array( 'info', 'warning', 'critical' ), true ) ? $severity : '%';
		// Resolved + hidden signals are out by default so the timeline shows CURRENT
		// problems; a hidden row comes back by itself once it recurs after the hide.
		$resolved_clause = $show_resolved ? '' : self::ACTIVE;
		// 0 = everything kept: the window floor is simply 0.
		$since = $days > 0 ? time() - (int) $days * DAY_IN_SECONDS : 0;

		// 'severity': unresolved criticals first, then warnings — for when you
		// are hunting one specific problem. 'recent' stays the default.
		$order = 'severity' === $sort
			? "FIELD(severity, 'critical', 'warning', 'info'), (resolved_detected IS NULL) DESC, last_seen DESC"
			: 'last_seen DESC';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table, admin-only read; $order/$resolved_clause are fixed strings built from whitelists above, never from input.
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE type LIKE %s AND severity LIKE %s AND type NOT LIKE %s AND type NOT LIKE %s AND last_seen >= %d{$resolved_clause} ORDER BY {$order} LIMIT 200", $table, $type_like, $severity_like, $wpdb->esc_like( 'change.' ) . '%', $wpdb->esc_like( 'isolation.' ) . '%', $since ) );
		// phpcs:enable
	}

	/**
	 * The changes log for the window: updates, activations, config and
	 * environment changes, newest first. Used for "what changed right before".
	 *
	 * @param int $days Window in days; 0 = everything kept.
	 * @return array
	 */
	public static function changes( $days = 7 ) {
		global $wpdb;
		$table = Migrator::table( 'signals' );
		$since = $days > 0 ? time() - (int) $days * DAY_IN_SECONDS : 0;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, admin-only read.
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE ( type LIKE %s OR type LIKE %s ) AND last_seen >= %d ORDER BY last_seen DESC LIMIT 200', $table, $wpdb->esc_like( 'change.' ) . '%', $wpdb->esc_like( 'isolation.' ) . '%', $since ) );
		// phpcs:enable
	}

	/**
	 * The timeline's first rows, exactly as the timeline's default view shows
	 * them (window + show-resolved from Settings, newest first).
	 *
	 * @param int $limit Max rows.
	 * @return array
	 */
	public static function latest_problems( $limit = 6 ) {
		$rows = (array) self::timeline( '', '', 'recent', (bool) get_option( 'ravndet_timeline_show_resolved', 0 ), self::window_days() );

		return array_slice( $rows, 0, max( 1, (int) $limit ) );
	}

	/**
	 * The change log's first lines for the default window, deduped like the
	 * timeline renders them.
	 *
	 * @param int $limit Max rows.
	 * @return array
	 */
	public static function latest_changes( $limit = 5 ) {
		return array_slice( self::dedupe_changes( (array) self::changes( self::window_days() ) ), 0, max( 1, (int) $limit ) );
	}

	/**
	 * One change line per day/type/component/version (pure; unit-tested). The
	 * same version being recorded several times on one day (e.g. an environment
	 * check re-confirming a PHP switch) is one entry; the row's history carries
	 * the rest. Input order (newest first) is kept.
	 *
	 * @param array<int, object> $rows change.* rows with type, component_id, component_version, last_seen.
	 * @return array<int, object>
	 */
	public static function dedupe_changes( array $rows ) {
		$seen = array();
		$out  = array();
		foreach ( $rows as $row ) {
			$key = gmdate( 'Y-m-d', (int) $row->last_seen ) . '|' . (string) $row->type . '|' . (string) ( $row->component_id ?? '' ) . '|' . (string) ( $row->component_version ?? '' );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = $row;
		}

		return $out;
	}

	/**
	 * The default timeline window (Settings), clamped to a sane set.
	 *
	 * @return int Days (0 = all).
	 */
	public static function window_days() {
		$v = (int) get_option( 'ravndet_timeline_window_days', 7 );

		return in_array( $v, array( 1, 7, 30, 0 ), true ) ? $v : 7;
	}
}
