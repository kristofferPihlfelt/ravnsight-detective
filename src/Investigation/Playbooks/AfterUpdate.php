<?php
/**
 * "Something broke after an update": start from the CHANGES (that is what the
 * owner knows happened) and ask, for each one, which problems began after it.
 * A hard failure in a component that itself just changed is the hypothesis; a
 * stray warning on its own never is (owner review 2026-11-04: a harmless core
 * deprecation must not become "likely cause — medium confidence").
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Investigation\Playbooks;

use Ravnsight\Detective\Investigation\Confidence;
use Ravnsight\Detective\Investigation\Context;
use Ravnsight\Detective\Investigation\Report;
use Ravnsight\Detective\Support\SignalInfo;

defined( 'ABSPATH' ) || exit;

final class AfterUpdate extends AbstractPlaybook {

	/** How many recent changes to walk through. */
	const MAX_CHANGES = 6;

	/** A problem that began this close BEFORE a change still counts as "after" (clock skew, batching). */
	const GRACE_SECONDS = 60;

	public function key() {
		return 'after_update';
	}

	public function label() {
		return __( 'Something broke after an update', 'ravnsight-detective' );
	}

	public function description() {
		return __( 'Ties a new error to the plugin, theme or core change that landed just before it started.', 'ravnsight-detective' );
	}

	public function guide() {
		return array(
			'causes'    => array(
				__( 'A plugin or theme update that shipped a bug or a new incompatibility.', 'ravnsight-detective' ),
				__( 'A WordPress core or PHP version change that older code cannot handle.', 'ravnsight-detective' ),
				__( 'Two plugins that now conflict after one of them changed.', 'ravnsight-detective' ),
			),
			'checklist' => array(
				__( 'Start from the change listed above that has new problems after it — that is the one to look at first.', 'ravnsight-detective' ),
				__( 'Check the component\'s changelog and its PHP/WordPress version requirements.', 'ravnsight-detective' ),
				__( 'Isolate the suspected plugin for your session and confirm the error disappears.', 'ravnsight-detective' ),
				__( 'Update it to a fixed release, or roll back to the previous version.', 'ravnsight-detective' ),
			),
		);
	}

	public function investigate( Context $context ) {
		$report = new Report( $this->key(), $this->label() );

		// 1. A hard failure (fatal / database error) is always the first thing to
		//    explain; the correlator ties it to the change that preceded it.
		$hard = $context->primary( array( 'error.php_fatal', 'error.db_error' ) );
		if ( $hard ) {
			$this->apply_signal( $report, $hard, $context );
		}

		// 2. Walk the changes newest-first and count the problems that began AFTER
		//    each one. Problems that predate a change cannot have been caused by it.
		$problems = $this->problems( $context );
		$changes  = $this->changes( $context );
		$best     = null; // the first change with a hard/warning-level problem in the changed component

		foreach ( $changes as $change ) {
			$at    = (int) $change->last_seen;
			$comp  = (string) $change->component_id;
			$label = sprintf(
				/* translators: 1: change description, 2: component, 3: relative time */
				__( '%1$s (%2$s) %3$s', 'ravnsight-detective' ),
				SignalInfo::label( (string) $change->type ),
				$comp,
				$this->ago( $at )
			);

			$same  = array(); // problems in the changed component itself
			$other = array(); // problems elsewhere (a core/PHP change can cause these)
			foreach ( $problems as $p ) {
				if ( (int) $p->first_seen < $at - self::GRACE_SECONDS ) {
					continue; // began before the change
				}
				if ( '' !== $comp && (string) $p->component_id === $comp ) {
					$same[] = $p;
				} else {
					$other[] = $p;
				}
			}

			$is_env = in_array( (string) $change->component_type, array( 'server', 'core' ), true );
			if ( array() === $same && array() === $other ) {
				$report->add_evidence( '+', sprintf( /* translators: %s: change */ __( '%s — no new problems after it.', 'ravnsight-detective' ), $label ), $this->timeline_url( $change ) );
				continue;
			}

			if ( array() !== $same ) {
				$serious = $this->serious( $same );
				$report->add_evidence(
					$serious ? '+' : '?',
					sprintf(
						/* translators: 1: change, 2: list of problems */
						__( '%1$s — began after it, in the same component: %2$s.', 'ravnsight-detective' ),
						$label,
						$this->summarise( $same )
					),
					$this->timeline_url( $same[0] )
				);
				if ( $serious && null === $best ) {
					$best = array( 'change' => $change, 'problem' => $serious, 'component' => $comp );
				}
			}
			if ( array() !== $other ) {
				// An environment change (core/PHP) breaking OTHER code is a real
				// mechanism; an unrelated plugin update followed by errors elsewhere is
				// only a possible trigger.
				$serious = $is_env ? $this->serious( $other ) : null;
				$report->add_evidence(
					$serious ? '+' : '?',
					sprintf(
						/* translators: 1: change, 2: list of problems */
						__( '%1$s — began after it, elsewhere: %2$s.', 'ravnsight-detective' ),
						$label,
						$this->summarise( $other )
					),
					$this->timeline_url( $other[0] )
				);
				if ( $serious && null === $best && '' !== (string) $serious->component_id ) {
					$best = array( 'change' => $change, 'problem' => $serious, 'component' => (string) $serious->component_id );
				}
			}
		}

		// 3. Headline. A hard failure already set one via the correlator; otherwise
		//    the strongest change→problem pairing becomes a MEDIUM hypothesis.
		if ( ! $hard ) {
			if ( null !== $best ) {
				$p = $best['problem'];
				$report->hypothesis(
					sprintf(
						/* translators: 1: component, 2: change description */
						__( 'Likely cause: %1$s broke after %2$s', 'ravnsight-detective' ),
						$best['component'],
						SignalInfo::label( (string) $best['change']->type ) . ' (' . (string) $best['change']->component_id . ')'
					),
					Confidence::MEDIUM,
					$best['component']
				);
				$this->maybe_offer_isolation( $report, $p, (string) $p->component_type, (string) $p->component_id );
			} elseif ( array() === $changes ) {
				$report->nothing( __( 'No plugin, theme, core or PHP change recorded in the last 7 days.', 'ravnsight-detective' ) );
			} else {
				$report->nothing( __( 'No new problems after the recent changes — nothing points at an after-update regression.', 'ravnsight-detective' ) );
			}
		}

		return $report;
	}

	/** Recent changes we can reason about: newest first, own plugin excluded. */
	private function changes( Context $context ) {
		$own = array();
		if ( defined( 'RAVNDET_SLUG' ) ) {
			$own = array( RAVNDET_SLUG, RAVNDET_SLUG . '-pro' );
		}
		$out = array();
		foreach ( $context->changes as $c ) {
			$ctx = self::context_of( $c );
			if ( ! empty( $ctx['self'] ) || in_array( (string) $c->component_id, $own, true ) ) {
				continue;
			}
			$out[] = $c;
			if ( count( $out ) >= self::MAX_CHANGES ) {
				break;
			}
		}
		return $out;
	}

	/** Real problems (error.*) — visitor-side noise and unverified links excluded. */
	private function problems( Context $context ) {
		$out = array();
		foreach ( $context->signals as $s ) {
			if ( 0 !== strpos( (string) $s->type, 'error.' ) || self::is_noise( $s ) ) {
				continue;
			}
			$out[] = $s;
		}
		return $out;
	}

	/**
	 * The first problem serious enough to carry a hypothesis: a fatal, a database
	 * error or a warning. A deprecation notice alone is informational.
	 *
	 * @param array<int, object> $problems
	 * @return object|null
	 */
	private function serious( array $problems ) {
		foreach ( array( 'error.php_fatal', 'error.db_error', 'error.php_warning', 'error.js_error', 'error.mail_failed', 'error.wc_order_failed' ) as $type ) {
			foreach ( $problems as $p ) {
				if ( (string) $p->type === $type ) {
					return $p;
				}
			}
		}
		return null;
	}

	/**
	 * "Fatal error ×3, Deprecation ×1" style summary of a problem list.
	 *
	 * @param array<int, object> $problems
	 */
	private function summarise( array $problems ) {
		$by = array();
		foreach ( $problems as $p ) {
			$label = SignalInfo::label( (string) $p->type );
			$by[ $label ] = ( $by[ $label ] ?? 0 ) + 1;
		}
		$parts = array();
		foreach ( $by as $label => $n ) {
			$parts[] = $n > 1 ? $label . ' ×' . $n : $label;
		}
		return implode( ', ', $parts );
	}
}
