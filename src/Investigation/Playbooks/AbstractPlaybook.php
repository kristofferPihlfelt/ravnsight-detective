<?php
/**
 * Shared machinery for the playbooks: take the most relevant signal, run it
 * through the correlator (or read a confirmed verdict), and assemble the Report.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Investigation\Playbooks;

use Ravnsight\Detective\Investigation\Confidence;
use Ravnsight\Detective\Investigation\Context;
use Ravnsight\Detective\Investigation\Playbook;
use Ravnsight\Detective\Investigation\Report;
use Ravnsight\Detective\Support\SignalInfo;

defined( 'ABSPATH' ) || exit;

abstract class AbstractPlaybook implements Playbook {

	/** Visitor-side noise kinds that never point at a cause. */
	const NOISE_KINDS = array( 'external', 'network', 'asset', 'probe', 'script_url' );

	public function description() {
		return '';
	}

	/** Default: no reference. Concrete playbooks override with real guidance. */
	public function guide() {
		return array( 'causes' => array(), 'checklist' => array() );
	}

	/**
	 * Fill the report from a suspect signal: confirmed verdict wins; otherwise
	 * the correlator gives confidence + supporting/contradicting evidence.
	 * Without a signal the report keeps NO hypothesis (and no confidence badge).
	 */
	protected function apply_signal( Report $report, $signal, Context $context ) {
		if ( ! $signal ) {
			return; // No hypothesis; the playbook states what it checked instead.
		}

		$component = trim( (string) $signal->component_id );
		$comp_kind = (string) $signal->component_type;
		$blameable = '' !== $component && in_array( $comp_kind, array( 'plugin', 'theme' ), true );

		// A reproducible isolation test already proved it — CONFIRMED, full stop.
		if ( ! empty( $signal->culprit_confirmed ) ) {
			$report->hypothesis(
				'' !== $component
					? sprintf( /* translators: %s: component name */ __( 'Confirmed by an isolation test: %s', 'ravnsight-detective' ), $component )
					: __( 'Confirmed by an isolation test.', 'ravnsight-detective' ),
				Confidence::CONFIRMED,
				$component
			);
			$report->add_evidence( '+', __( 'The problem disappeared during an isolated test and returned without it — this is proof, not a guess.', 'ravnsight-detective' ) );
			$this->add_signal_summary( $report, $signal );
			return;
		}

		$confidence = Confidence::LOW;
		$analysis   = $context->analyze( $signal );
		if ( is_array( $analysis ) ) {
			$confidence = isset( $analysis['confidence'] ) ? (string) $analysis['confidence'] : Confidence::LOW;
			foreach ( (array) ( $analysis['lines'] ?? array() ) as $line ) {
				$report->add_evidence( (string) ( $line['sign'] ?? '?' ), (string) ( $line['text'] ?? '' ) );
			}
		}

		// "Likely cause: X" only when X is code we can actually blame (a plugin or
		// theme). A core or server-level row is a condition, not a culprit.
		$report->hypothesis(
			$blameable
				? sprintf( /* translators: %s: component name */ __( 'Likely cause: %s', 'ravnsight-detective' ), $component )
				: SignalInfo::label( (string) $signal->type ),
			$confidence,
			$blameable ? $component : null
		);
		$this->add_signal_summary( $report, $signal );
		$this->maybe_offer_isolation( $report, $signal, $comp_kind, $component );
	}

	protected function add_signal_summary( Report $report, $signal ) {
		$count = (int) $signal->count;
		$since = (int) $signal->first_seen;
		$report->add_evidence(
			'+',
			sprintf(
				/* translators: 1: signal label, 2: count, 3: relative time */
				__( '%1$s — %2$d occurrence(s), first seen %3$s.', 'ravnsight-detective' ),
				SignalInfo::label( (string) $signal->type ),
				$count,
				$this->ago( $since )
			),
			$this->timeline_url( $signal )
		);

		// If we captured a call stack, point straight at the offending frame — the
		// full trace travels in the exported report.
		$ctx   = self::context_of( $signal );
		$trace = ! empty( $ctx['trace'] ) && is_array( $ctx['trace'] ) ? $ctx['trace'] : array();
		if ( ! empty( $trace ) ) {
			$report->add_evidence(
				'?',
				sprintf( /* translators: %s: top stack frame */ __( 'Stack trace begins at: %s', 'ravnsight-detective' ), (string) $trace[0] )
			);
		}
	}

	/** Offer the safe isolation test when the suspect is a plugin we can toggle. */
	protected function maybe_offer_isolation( Report $report, $signal, $comp_kind, $component ) {
		if ( 'plugin' === $comp_kind && '' !== $component ) {
			$report->test = array(
				'kind'      => 'isolation',
				'slug'      => $component,
				'signal_id' => (int) $signal->id,
				'label'     => sprintf( /* translators: %s: plugin */ __( 'Test the site without %s', 'ravnsight-detective' ), $component ),
			);
		} elseif ( 'theme' === $comp_kind ) {
			$report->test = array(
				'kind'  => 'default_theme',
				'label' => __( 'Test with the default theme', 'ravnsight-detective' ),
			);
		}
	}

	/** Decoded context of a signal row (always an array). */
	protected static function context_of( $signal ) {
		$ctx = isset( $signal->context ) ? json_decode( (string) $signal->context, true ) : null;
		return is_array( $ctx ) ? $ctx : array();
	}

	/**
	 * Is this row visitor-side noise or an unverified link candidate — i.e. not
	 * something a cause can be found for?
	 */
	protected static function is_noise( $signal ) {
		$ctx  = self::context_of( $signal );
		$kind = (string) ( $ctx['kind'] ?? '' );
		if ( in_array( $kind, self::NOISE_KINDS, true ) ) {
			return true;
		}
		return 'http.broken_link' === (string) $signal->type && 'confirmed' !== (string) ( $ctx['verified'] ?? '' );
	}

	/** Deep link to the row on the Timeline (opened and scrolled to by admin-timeline.js). */
	protected function timeline_url( $signal ) {
		if ( ! function_exists( 'ravndet_url' ) || empty( $signal->id ) ) {
			return null;
		}
		$resolved = ! empty( $signal->resolved_detected ) ? array( 'show_resolved' => '1' ) : array();
		return ravndet_url( 'timeline', array_merge( array( 'w' => 0 ), $resolved ) ) . '#sig-' . (int) $signal->id;
	}

	protected function ago( $ts ) {
		$ts = (int) $ts;
		if ( $ts <= 0 ) {
			return __( 'recently', 'ravnsight-detective' );
		}
		return sprintf( /* translators: %s: human time diff */ __( '%s ago', 'ravnsight-detective' ), human_time_diff( $ts, time() ) );
	}
}
