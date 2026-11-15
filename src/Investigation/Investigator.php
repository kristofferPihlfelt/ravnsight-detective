<?php
/**
 * Investigation Mode: a problem-first front door over the local diagnostics. The
 * user names the problem; the matching playbook produces a hypothesis, evidence
 * and an ordinal confidence, and points at the safe test that would confirm it.
 * Runs entirely locally — no external requests.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Investigation;

use Ravnsight\Detective\Core\Migrator;
use Ravnsight\Detective\Investigation\Playbooks\AfterUpdate;
use Ravnsight\Detective\Investigation\Playbooks\Checkout;
use Ravnsight\Detective\Investigation\Playbooks\Cron;
use Ravnsight\Detective\Investigation\Playbooks\Emails;
use Ravnsight\Detective\Investigation\Playbooks\NotFound;
use Ravnsight\Detective\Investigation\Playbooks\Redirects;
use Ravnsight\Detective\Investigation\Playbooks\Security;
use Ravnsight\Detective\Investigation\Playbooks\SlowPage;
use Ravnsight\Detective\Investigation\Playbooks\StaleCache;
use Ravnsight\Detective\Investigation\Playbooks\WhiteScreen;

defined( 'ABSPATH' ) || exit;

final class Investigator {

	const WINDOW_DAYS = 7;

	/** @return array<int, Playbook> */
	public function playbooks() {
		return array(
			new WhiteScreen(),
			new AfterUpdate(),
			new SlowPage(),
			new StaleCache(),
			new Checkout(),
			new Emails(),
			new Cron(),
			new NotFound(),
			new Redirects(),
			new Security(),
		);
	}

	/** @return Playbook|null */
	public function playbook( $key ) {
		foreach ( $this->playbooks() as $p ) {
			if ( $p->key() === $key ) {
				return $p;
			}
		}
		return null;
	}

	/**
	 * Playbooks whose hypothesis comes from the environment rather than from a
	 * recorded problem (a cache layer always "could" be the cause) — the picker
	 * shows no "something is going on" indicator for them.
	 */
	const SITUATIONAL = array( 'not_showing' );

	/** Run one playbook by key, loading the local context. */
	public function run( $key ) {
		$playbook = $this->playbook( $key );
		if ( ! $playbook ) {
			return null;
		}
		return $this->run_with( $playbook, $this->context() );
	}

	/**
	 * One line per playbook for the picker: is anything recorded that points at
	 * this problem right now? Runs every playbook over ONE loaded context.
	 *
	 * @return array<string, array{state: string, badge: string, headline: string}> state = finding|observed|none|situational
	 */
	public function summaries() {
		$context = $this->context();
		$out     = array();
		foreach ( $this->playbooks() as $playbook ) {
			$key = $playbook->key();
			if ( in_array( $key, self::SITUATIONAL, true ) ) {
				$out[ $key ] = array( 'state' => 'situational', 'badge' => '', 'headline' => '' );
				continue;
			}
			$report = $this->run_with( $playbook, $context );
			if ( ! $report instanceof Report || ! $report->has_hypothesis ) {
				$out[ $key ] = array( 'state' => 'none', 'badge' => '', 'headline' => '' );
				continue;
			}
			$out[ $key ] = array(
				'state'    => $report->observed ? 'observed' : 'finding',
				'badge'    => $report->badge_label(),
				'headline' => $report->headline,
				'tone'     => $report->observed && Confidence::CONFIRMED !== $report->confidence ? 'observed' : Confidence::tone( $report->confidence ),
			);
		}
		return $out;
	}

	private function context() {
		return new Context( $this->load_signals(), $this->load_changes() );
	}

	private function run_with( Playbook $playbook, Context $context ) {
		$report = $playbook->investigate( $context );
		if ( $report instanceof Report ) {
			// Reason about the environment too — debug visibility, wp-cron, memory,
			// object cache, and how little has been observed (a thin result is
			// usually low traffic, not a broken tool).
			Environment::augment( $report, $context );
		}
		return $report;
	}

	/** @return array<int, object> Recent problem signals (not change.* / isolation.*). */
	private function load_signals() {
		global $wpdb;
		$table = Migrator::table( 'signals' );
		$since = time() - self::WINDOW_DAYS * DAY_IN_SECONDS;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, admin-only read.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE last_seen >= %d AND ( type LIKE %s OR type LIKE %s OR type LIKE %s OR type LIKE %s ) ORDER BY FIELD(severity,'critical','warning','info'), last_seen DESC LIMIT 200",
				$table,
				$since,
				$wpdb->esc_like( 'error.' ) . '%',
				$wpdb->esc_like( 'perf.' ) . '%',
				$wpdb->esc_like( 'http.' ) . '%',
				$wpdb->esc_like( 'config.' ) . '%'
			)
		);
		// phpcs:enable
		return is_array( $rows ) ? $rows : array();
	}

	/** @return array<int, object> Recent change.* rows, newest first. */
	private function load_changes() {
		global $wpdb;
		$table = Migrator::table( 'signals' );
		$since = time() - self::WINDOW_DAYS * DAY_IN_SECONDS;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, admin-only read.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE type LIKE %s AND last_seen >= %d ORDER BY last_seen DESC LIMIT 100',
				$table,
				$wpdb->esc_like( 'change.' ) . '%',
				$since
			)
		);
		// phpcs:enable
		return is_array( $rows ) ? $rows : array();
	}
}
