<?php
/**
 * Investigation playbook: Scheduled tasks aren't running.
 *
 * wp-cron and Action Scheduler problems are OBSERVED conditions (the state
 * checks already measured them), not correlations: the report is a status
 * panel — overdue count, the named hooks, DISABLE_WP_CRON — plus the supervised
 * cron test-run that answers "which job crashes?".
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Investigation\Playbooks;

use Ravnsight\Detective\Investigation\Context;
use Ravnsight\Detective\Investigation\Report;
use Ravnsight\Detective\Support\MessageTranslator;
use Ravnsight\Detective\Support\SignalInfo;

defined( 'ABSPATH' ) || exit;

final class Cron extends AbstractPlaybook {

	public function key() {
		return 'cron';
	}

	public function label() {
		return __( 'Scheduled tasks aren\'t running', 'ravnsight-detective' );
	}

	public function description() {
		return __( 'Scheduled posts, emails, renewals or background jobs are stuck — see whether wp-cron is stalled and which job fails.', 'ravnsight-detective' );
	}

	public function guide() {
		return array(
			'causes'    => array(
				__( 'DISABLE_WP_CRON is set but no real system cron calls wp-cron.php, so nothing runs.', 'ravnsight-detective' ),
				__( 'The site has little traffic, so wp-cron (which fires on page loads) rarely runs.', 'ravnsight-detective' ),
				__( 'One scheduled job throws a fatal, aborting the whole run before later jobs execute.', 'ravnsight-detective' ),
				__( 'An overloaded Action Scheduler queue (WooCommerce) is backed up.', 'ravnsight-detective' ),
			),
			'checklist' => array(
				__( 'Run the supervised cron test-run to see which job crashes, with its error.', 'ravnsight-detective' ),
				__( 'If DISABLE_WP_CRON is on, confirm a real system cron calls wp-cron.php.', 'ravnsight-detective' ),
				__( 'On a low-traffic site, set up a real system cron so time-sensitive jobs run on schedule.', 'ravnsight-detective' ),
				__( 'Fix or reschedule the overdue/failing hooks named in the evidence.', 'ravnsight-detective' ),
			),
		);
	}

	public function investigate( Context $context ) {
		$report = new Report( $this->key(), $this->label() );

		$stalled = $context->primary( array( 'error.cron_stalled', 'config.wp_cron_broken' ) );
		$failed  = $context->primary( array( 'error.cron_job_failed' ) );
		$as_fail = $context->primary( array( 'error.as_failed' ) );
		$as_back = $context->primary( array( 'error.as_backlog' ) );

		// A job that crashes is the sharpest finding: it names the code.
		if ( $failed ) {
			$this->apply_signal( $report, $failed, $context );
		}

		if ( $stalled ) {
			$ctx     = self::context_of( $stalled );
			$overdue = (int) ( $ctx['overdue'] ?? 0 );
			$minutes = (int) ( $ctx['oldest_minutes'] ?? 0 );
			if ( ! $failed ) {
				$report->observation(
					$overdue > 0
						? sprintf(
							/* translators: 1: count, 2: minutes */
							_n( 'wp-cron is behind: %1$d scheduled task is overdue, by %2$d minutes.', 'wp-cron is behind: %1$d scheduled tasks are overdue, the oldest by %2$d minutes.', $overdue, 'ravnsight-detective' ),
							$overdue,
							$minutes
						)
						: SignalInfo::label( (string) $stalled->type )
				);
			}
			$report->add_evidence(
				'+',
				sprintf(
					/* translators: 1: signal label, 2: relative time */
					__( '%1$s — first observed %2$s, still the case at the last check.', 'ravnsight-detective' ),
					SignalInfo::label( (string) $stalled->type ),
					$this->ago( (int) $stalled->first_seen )
				),
				$this->timeline_url( $stalled )
			);
			/* translators: %s: comma-separated hook names */
			$this->list_hooks( $report, (array) ( $ctx['hooks'] ?? array() ), __( 'Overdue hooks: %s', 'ravnsight-detective' ) );
			if ( ! empty( $ctx['disable_wp_cron'] ) ) {
				$report->add_evidence( '+', __( 'DISABLE_WP_CRON is on, so page loads never trigger cron — a real system cron must call wp-cron.php, and these tasks being overdue suggests it does not.', 'ravnsight-detective' ) );
			}
		}

		if ( $as_fail ) {
			$ctx        = self::context_of( $as_fail );
			$failed_24h = (int) ( $ctx['failed_24h'] ?? 0 ); // a plain variable: wp i18n make-pot skips _n() whose count is a cast/nested expression.
			if ( ! $failed && ! $stalled ) {
				$report->observation( sprintf(
					/* translators: %d: count */
					_n( 'Action Scheduler: %d background action failed in the last 24 hours.', 'Action Scheduler: %d background actions failed in the last 24 hours.', $failed_24h, 'ravnsight-detective' ),
					$failed_24h
				) );
			}
			$report->add_evidence( '+', MessageTranslator::translate( (string) $as_fail->type, (string) $as_fail->message ), $this->timeline_url( $as_fail ) );
			/* translators: %s: comma-separated hook names */
			$this->list_hooks( $report, (array) ( $ctx['hooks'] ?? array() ), __( 'Failing actions: %s', 'ravnsight-detective' ) );
		}

		if ( $as_back ) {
			$ctx = self::context_of( $as_back );
			if ( ! $failed && ! $stalled && ! $as_fail ) {
				$report->observation( MessageTranslator::translate( (string) $as_back->type, (string) $as_back->message ) );
			}
			$report->add_evidence( '+', MessageTranslator::translate( (string) $as_back->type, (string) $as_back->message ), $this->timeline_url( $as_back ) );
			/* translators: %s: comma-separated hook names */
			$this->list_hooks( $report, (array) ( $ctx['hooks'] ?? array() ), __( 'Past-due actions: %s', 'ravnsight-detective' ) );
		}

		if ( ! $failed && ! $stalled && ! $as_fail && ! $as_back ) {
			$report->nothing( __( 'No stalled or failing scheduled tasks have been observed in the last 7 days.', 'ravnsight-detective' ) );
			$report->add_evidence( '+', __( 'The hourly cron check found nothing overdue at its last run.', 'ravnsight-detective' ) );
		}

		// Local facts that cost nothing to check.
		if ( ! $stalled ) {
			$report->add_evidence(
				defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? '?' : '+',
				defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON
					? __( 'DISABLE_WP_CRON is on: cron only runs when a real system cron calls wp-cron.php. Make sure one does.', 'ravnsight-detective' )
					: __( 'DISABLE_WP_CRON is off: cron runs on page loads, so a low-traffic site runs it late.', 'ravnsight-detective' )
			);
		}

		// The active test: run the due jobs under supervision and see which one crashes.
		if ( empty( $report->test ) && function_exists( 'ravndet_url' ) ) {
			$report->test = array(
				'kind'  => 'link',
				'label' => __( 'Run the cron test-run (shows which job crashes)', 'ravnsight-detective' ),
				'url'   => ravndet_url( 'isolation' ) . '#ravndet-cron',
			);
		}

		return $report;
	}

	/**
	 * @param array<int, string> $hooks  Hook names (possibly "hook (×3)").
	 * @param string             $format "Label: %s".
	 */
	private function list_hooks( Report $report, array $hooks, $format ) {
		$hooks = array_values( array_filter( array_map( 'strval', $hooks ) ) );
		if ( array() === $hooks ) {
			return;
		}
		$shown = array_slice( $hooks, 0, 8 );
		$text  = implode( ', ', $shown );
		if ( count( $hooks ) > count( $shown ) ) {
			$text .= sprintf( /* translators: %d: count */ __( ' (+%d more)', 'ravnsight-detective' ), count( $hooks ) - count( $shown ) );
		}
		$report->add_evidence( '?', sprintf( $format, $text ) ); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- $format is one of the translated literals above.
	}
}
