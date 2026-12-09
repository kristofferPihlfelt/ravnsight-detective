<?php
/**
 * CronDetective: is the background machinery actually running? A stalled
 * WP-cron or a failing Action Scheduler queue breaks sites silently —
 * scheduled posts, order e-mails and subscription renewals just stop,
 * while every uptime check stays green.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Modules\CronDetective;

use Ravnsight\Detective\Core\ModuleInterface;
use Ravnsight\Detective\Core\SignalStore;

defined( 'ABSPATH' ) || exit;

final class Module implements ModuleInterface {

	/** Overdue by more than this → stalled. */
	const STALL_MINUTES = 30;

	/** Re-check at most this often (seconds). */
	const CHECK_INTERVAL = 900;

	/**
	 * Feature flag key.
	 *
	 * @return string
	 */
	public static function key() {
		return 'cron_detective';
	}

	/**
	 * Whether overdue tasks were already seen by an earlier check. Pure.
	 *
	 * @param int $first_seen When overdue tasks were first seen (0 = not before).
	 * @param int $now        Current time.
	 * @return bool
	 */
	public static function overdue_is_confirmed( $first_seen, $now ) {
		return (int) $first_seen > 0 && (int) $now - (int) $first_seen >= self::CHECK_INTERVAL;
	}

	/** Remember that a scheduled event ran just now. */
	public static function stamp_cron_ran() {
		update_option( 'ravndet_last_cron', time(), false );
	}

	/**
	 * Hook up.
	 */
	public function boot() {
		// Track that cron actually ran — WordPress itself keeps no record. Stamped from
		// our own hourly event too: `wp cron event run` (a common system-cron setup)
		// sets DOING_CRON only when it runs the events, long after this boot, so the
		// check below never saw it and a healthy site was told its cron does not run.
		add_action( 'ravndet_hourly', array( self::class, 'stamp_cron_ran' ), 1 );
		if ( wp_doing_cron() ) {
			add_action( 'init', static function () {
				update_option( 'ravndet_last_cron', time(), false );
			}, 1 );

			return; // Never health-check from inside a cron run.
		}

		add_action( 'shutdown', array( $this, 'check' ), 99 );
	}

	/**
	 * Health check on normal requests, throttled by transient.
	 */
	public function check() {
		if ( ! \Ravnsight\Detective\Core\Schedule::due( 'cron', self::CHECK_INTERVAL ) ) {
			return;
		}

		$this->check_wp_cron();
		$this->check_action_scheduler();
	}

	/**
	 * Any scheduled event overdue beyond the stall threshold?
	 */
	private function check_wp_cron() {
		$crons = _get_cron_array();
		if ( empty( $crons ) ) {
			return;
		}

		$now         = time();
		$oldest      = 0;
		$overdue     = 0;
		$oldest_hook = '';
		$hook_counts = array(); // hook name => number of overdue occurrences
		foreach ( $crons as $timestamp => $hooks ) {
			if ( $timestamp > $now - self::STALL_MINUTES * MINUTE_IN_SECONDS ) {
				break; // Sorted by timestamp: the rest are current or future.
			}
			$overdue += count( $hooks );
			foreach ( array_keys( $hooks ) as $hook ) {
				$hook = (string) $hook;
				$hook_counts[ $hook ] = ( $hook_counts[ $hook ] ?? 0 ) + 1;
				if ( '' === $oldest_hook ) {
					$oldest_hook = $hook; // first hook of the oldest overdue timestamp
				}
			}
			if ( 0 === $oldest ) {
				$oldest = $now - (int) $timestamp;
			}
		}

		if ( 0 === $overdue ) {
			delete_option( 'ravndet_cron_overdue_seen' );

			return;
		}
		// A failed check never alarms on its own. On a quiet site the first visit in
		// half an hour finds tasks overdue and starts cron in the same breath: that is
		// WordPress working as designed. Only report when the NEXT check, at least one
		// check interval later, still finds tasks overdue.
		$first_seen = (int) get_option( 'ravndet_cron_overdue_seen', 0 );
		if ( ! self::overdue_is_confirmed( $first_seen, $now ) ) {
			if ( 0 === $first_seen ) {
				update_option( 'ravndet_cron_overdue_seen', $now, false );
			}

			return;
		}

		// The overdue-hook NAMES are actionable, but they come and go between runs,
		// so keeping them in the message would churn the fingerprint into a fresh
		// "cron stalled" row every scan. The message states the stable CONDITION;
		// the specific hooks ride in context and are rendered in the signal detail.
		arsort( $hook_counts );
		$hook_names = array_keys( $hook_counts );

		$disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$minutes  = (int) floor( $oldest / 60 );

		// Two very different situations wear the same "overdue" symptom, so we must
		// not cry wolf. With DISABLE_WP_CRON set, nothing triggers cron and jobs
		// genuinely never run → critical. Without it, WordPress runs cron on page
		// visits, so "overdue" usually just means low traffic since the last visit
		// (the job fires the moment someone loads a page) → a warning that names the
		// real remedy rather than claiming the site is broken.
		if ( $disabled ) {
			$severity = 'critical';
			$message  = sprintf(
				'WP-cron is turned off (DISABLE_WP_CRON) and %d scheduled task(s) are overdue, the oldest by %d minutes. With no real system cron configured, scheduled posts, e-mails and background jobs never run.',
				$overdue,
				$minutes
			);
		} else {
			$severity = 'warning';
			$message  = sprintf(
				'%d scheduled task(s) are overdue, the oldest by %d minutes. WordPress only runs cron when someone loads a page, so on a low-traffic site jobs wait until the next visit — set up a real system cron (and DISABLE_WP_CRON) so time-sensitive jobs run on schedule.',
				$overdue,
				$minutes
			);
		}

		SignalStore::touch(
			'error.cron_stalled',
			$severity,
			$message,
			array(
				'type' => 'server',
				'id'   => 'wp-cron',
			),
			array(
				'overdue'            => $overdue,
				'oldest_minutes'     => $minutes,
				'oldest_hook'        => $oldest_hook,
				'hooks'              => $hook_names,
				'disable_wp_cron'    => $disabled,
			)
		);
	}

	/**
	 * Action Scheduler (bundled with WooCommerce and many majors):
	 * failed actions in the last 24 h, and a past-due pending backlog.
	 */
	private function check_action_scheduler() {
		global $wpdb;

		if ( ! class_exists( 'ActionScheduler' ) ) {
			return;
		}
		$table = $wpdb->prefix . 'actionscheduler_actions';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only health check on Action Scheduler's table, throttled to once per 15 min.
		$failed = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s AND last_attempt_gmt > %s', $table, 'failed', gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
		$stuck  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s AND scheduled_date_gmt < %s', $table, 'pending', gmdate( 'Y-m-d H:i:s', time() - self::STALL_MINUTES * MINUTE_IN_SECONDS ) ) );
		// Name the hooks behind the numbers: group the failed/past-due rows by hook so
		// the owner sees WHICH renewal/webhook/e-mail is failing, not just a count.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only, same throttled health check.
		$failed_hooks = $failed > 0 ? (array) $wpdb->get_results( $wpdb->prepare( 'SELECT hook, COUNT(*) AS c FROM %i WHERE status = %s AND last_attempt_gmt > %s GROUP BY hook ORDER BY c DESC LIMIT 10', $table, 'failed', gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) ) : array();
		$stuck_hooks  = $stuck >= 20 ? (array) $wpdb->get_results( $wpdb->prepare( 'SELECT hook, COUNT(*) AS c FROM %i WHERE status = %s AND scheduled_date_gmt < %s GROUP BY hook ORDER BY c DESC LIMIT 10', $table, 'pending', gmdate( 'Y-m-d H:i:s', time() - self::STALL_MINUTES * MINUTE_IN_SECONDS ) ) ) : array();
		// phpcs:enable
		$fmt_hooks = static function ( array $rows ) {
			$out = array();
			foreach ( $rows as $r ) {
				$hook = isset( $r->hook ) ? (string) $r->hook : '';
				if ( '' !== $hook ) {
					$out[] = $hook . ' (×' . (int) ( $r->c ?? 0 ) . ')';
				}
			}
			return $out;
		};

		if ( $failed > 0 ) {
			SignalStore::touch(
				'error.as_failed',
				$failed >= 10 ? 'critical' : 'warning',
				sprintf( 'Action Scheduler: %d failed background actions in the last 24 hours. On WooCommerce shops these often carry order e-mails, webhooks and subscription renewals.', $failed ),
				array(
					'type' => 'server',
					'id'   => 'action-scheduler',
				),
				array( 'failed_24h' => $failed, 'hooks' => $fmt_hooks( $failed_hooks ) )
			);
		}

		if ( $stuck >= 20 ) {
			SignalStore::touch(
				'error.as_backlog',
				'warning',
				sprintf( 'Action Scheduler backlog: %d pending actions are past due by more than %d minutes — the queue is not keeping up.', $stuck, self::STALL_MINUTES ),
				array(
					'type' => 'server',
					'id'   => 'action-scheduler',
				),
				array( 'past_due' => $stuck, 'hooks' => $fmt_hooks( $stuck_hooks ) )
			);
		}
	}
}
