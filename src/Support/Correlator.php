<?php
/**
 * Local correlator: for a critical error, rank recent change signals as
 * suspects — same rules as the platform (HIGH needs a component match,
 * time alone caps at medium, changes after the error count against).
 * Free and Pro alike: the data is local, so the analysis is too.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Support;

use Ravnsight\Detective\Core\Migrator;

defined( 'ABSPATH' ) || exit;

final class Correlator {

	const WINDOW_HOURS     = 72;
	const HIGH_GAP_HOURS   = 24;
	const NEAR_GAP_MINUTES = 60;

	/**
	 * Analyze one signal row. Errors, warnings and performance signals all
	 * get an analysis — change signals are the suspects, not the subjects.
	 *
	 * @param object $row Signal row (from the ravndet_signals table).
	 * @return array{confidence: string, lines: array<int, array{sign: string, text: string}>}|null
	 */
	public static function analyze( $row ) {
		$analysable = false;
		foreach ( array( 'error.', 'perf.', 'http.', 'config.', 'abuse.' ) as $prefix ) {
			if ( 0 === strpos( (string) $row->type, $prefix ) ) {
				$analysable = true;
				break;
			}
		}
		if ( ! $analysable ) {
			return null;
		}
		// Visitor-side noise (external/network JS, missing assets, probes, unverified
		// links) is not a site error — there is nothing to find a cause for.
		$row_ctx = json_decode( (string) ( $row->context ?? '' ), true );
		$kind    = is_array( $row_ctx ) ? (string) ( $row_ctx['kind'] ?? '' ) : '';
		if ( in_array( $kind, array( 'external', 'network', 'asset', 'probe' ), true ) || ( 'http.broken_link' === (string) $row->type && 'confirmed' !== (string) ( $row_ctx['verified'] ?? 'confirmed' ) ) ) {
			return null;
		}
		// A server-level CONDITION (wp-cron stalled, Action Scheduler backlog, a
		// config check) is not code that "fails": there is no component to blame and
		// nothing for "no recent change to wp-cron — the bug is in its own code" to
		// mean. The state check already says what is wrong.
		if ( 'server' === (string) ( $row->component_type ?? '' ) ) {
			return null;
		}

		// Isolation already PROVED the culprit — the confirmation notice says it
		// all. A second "likely cause" guess here would only contradict it (that is
		// exactly the confusing case: "confirmed: X" sitting under "low confidence: Y").
		if ( ! empty( $row->culprit_confirmed ) ) {
			return null;
		}

		global $wpdb;
		$table = Migrator::table( 'signals' );
		$since = (int) $row->first_seen - self::WINDOW_HOURS * HOUR_IN_SECONDS;
		$like  = $wpdb->esc_like( 'change.' ) . '%';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, admin-only read.
		$changes = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE type LIKE %s AND last_seen >= %d ORDER BY last_seen DESC LIMIT 50', $table, $like, $since ) );
		// phpcs:enable

		$own_slugs         = array( dirname( RAVNDET_BASENAME ), RAVNDET_SLUG, RAVNDET_SLUG . '-pro' );
		$suspect_component = (string) $row->component_id;

		// Split recent changes into "the failing component itself" vs "something
		// else". A change AFTER the error cannot have caused it, so drop those.
		$same_change   = null; // a change to the failing component itself (strongest)
		$env_change    = null; // an environment change (PHP/core) that can break a plugin
		$other_changes = array(); // unrelated plugin/theme changes (weak — possible trigger)
		foreach ( (array) $changes as $change ) {
			$ctx = json_decode( (string) $change->context, true );
			if ( ! empty( $ctx['self'] ) || in_array( (string) $change->component_id, $own_slugs, true ) ) {
				continue;
			}
			$gap = (int) round( ( (int) $row->first_seen - (int) $change->last_seen ) / 60 );
			if ( $gap < 0 ) {
				continue;
			}
			$is_env = in_array( (string) $change->component_type, array( 'server', 'core' ), true );
			if ( '' !== $suspect_component && (string) $change->component_id === $suspect_component ) {
				if ( null === $same_change ) {
					$same_change = array( 'c' => $change, 'gap' => $gap );
				}
			} elseif ( $is_env ) {
				if ( null === $env_change ) {
					$env_change = array( 'c' => $change, 'gap' => $gap );
				}
			} else {
				$other_changes[] = array( 'c' => $change, 'gap' => $gap );
			}
		}

		// PRIMARY path: the error itself names the failing code (its file path). That
		// is the first place to look — a fact from the stack trace, not a time-based
		// guess. Unrelated changes are only secondary "possible triggers".
		if ( '' !== $suspect_component ) {
			$lines   = array();
			$is_fatal = 'error.php_fatal' === (string) $row->type;
			$lines[] = array(
				'sign' => '+',
				'text' => $is_fatal
					/* translators: %s: component slug. */
					? sprintf( __( 'The fatal error is thrown inside %s — that is the failing code.', 'ravnsight-detective' ), $suspect_component )
					/* translators: %s: component slug. */
					: sprintf( __( 'The error names %s as the failing code.', 'ravnsight-detective' ), $suspect_component ),
			);

			if ( null !== $same_change ) {
				// The failing component ITSELF changed before the error. HIGH only
				// when the change is CLOSE in time — a change days earlier is barely
				// more than a time-based guess (time alone caps at medium).
				$gap_min    = (int) $same_change['gap'];
				$close      = $gap_min <= self::HIGH_GAP_HOURS * 60;
				$confidence = $close ? 'high' : 'medium';
				$lines[]    = array(
					'sign' => '+',
					/* translators: 1: change description, 2: component, 3: time gap. */
					'text' => sprintf( __( '%1$s (%2$s) %3$s before the error first appeared.', 'ravnsight-detective' ), SignalInfo::label( (string) $same_change['c']->type ), $suspect_component, self::gap_label( $gap_min ) ),
				);

				// Version match — the strongest disambiguator we have in the data: is
				// the error actually recorded on the version this change installed?
				$err_ver = (string) ( $row->component_version ?? '' );
				$chg_ver = (string) ( $same_change['c']->component_version ?? '' );
				if ( '' !== $err_ver && '' !== $chg_ver ) {
					if ( $err_ver === $chg_ver ) {
						$lines[] = array(
							'sign' => '+',
							/* translators: %s: version string. */
							'text' => sprintf( __( 'The error is recorded on version %s — the exact version this update installed.', 'ravnsight-detective' ), $err_ver ),
						);
					} else {
						// The error is on a DIFFERENT version than the update left behind
						// → the update is unlikely to be the cause (it may even have fixed it).
						$confidence = 'medium' === $confidence ? 'low' : 'medium';
						$lines[]    = array(
							'sign' => '-',
							/* translators: 1: error version, 2: installed version. */
							'text' => sprintf( __( 'But the error is recorded on version %1$s, while this update installed %2$s — so the update is an unlikely cause.', 'ravnsight-detective' ), $err_ver, $chg_ver ),
						);
					}
				}

				if ( ! $close ) {
					$lines[] = array(
						'sign' => '?',
						/* translators: %s: time gap. */
						'text' => sprintf( __( 'That change was %s before the error, though — a long gap, so treat this as a correlation to check, not a confident cause.', 'ravnsight-detective' ), self::gap_label( $gap_min ) ),
					);
				}
			} elseif ( null !== $env_change ) {
				// The environment changed (PHP/core) — a real way a plugin that used
				// to work suddenly fatals. Genuine supporting evidence, not a guess.
				$confidence = 'medium';
				$lines[]    = array(
					'sign' => '+',
					/* translators: 1: change description, 2: component, 3: time gap, 4: failing component. */
					'text' => sprintf( __( '%1$s (%2$s) %3$s before — this can break %4$s even without changing its code.', 'ravnsight-detective' ), SignalInfo::label( (string) $env_change['c']->type ), (string) $env_change['c']->component_id, self::gap_label( (int) $env_change['gap'] ), $suspect_component ),
				);
			} else {
				// The code fails there, but nothing recently changed IT — likely an
				// always-present bug (a bad earlier update, a PHP-version/compat issue).
				$confidence = 'medium';
				if ( array() === $other_changes ) {
					$lines[] = array(
						'sign' => '-',
						/* translators: %s: component slug. */
						'text' => sprintf( __( 'No recent change to %s — the bug is most likely in its own code (a broken update, or a PHP-version/compatibility issue).', 'ravnsight-detective' ), $suspect_component ),
					);
				}
			}

			// Contradicting evidence: when several OTHER components changed in the
			// same window, no single suspect is conclusive — say so, and cap HIGH to
			// MEDIUM so the headline never over-claims. Isolation separates them.
			$other_count = count( $other_changes );
			if ( $other_count >= 2 && ( 'high' === $confidence || 'medium' === $confidence ) ) {
				if ( 'high' === $confidence ) {
					$confidence = 'medium';
				}
				$lines[] = array(
					'sign' => '-',
					/* translators: %d: number of other components that also changed. */
					'text' => sprintf( _n( '%d other component also changed in this window — run an isolation test to separate them.', '%d other components also changed in this window — run an isolation test to separate them.', $other_count, 'ravnsight-detective' ), $other_count ),
				);
			}

			// Secondary: nearby changes to OTHER components — possible triggers to
			// check, never the headline.
			$listed = 0;
			foreach ( $other_changes as $oc ) {
				if ( $listed >= 2 ) {
					break;
				}
				$lines[] = array(
					'sign' => '?',
					/* translators: 1: change description, 2: component, 3: time gap. */
					'text' => sprintf( __( 'Also %1$s (%2$s) %3$s before — a possible trigger to check.', 'ravnsight-detective' ), SignalInfo::label( (string) $oc['c']->type ), (string) $oc['c']->component_id, self::gap_label( (int) $oc['gap'] ) ),
				);
				++$listed;
			}

			$suspects = array( $suspect_component );
			foreach ( $other_changes as $oc ) {
				$cid = (string) $oc['c']->component_id;
				if ( '' !== $cid && ! in_array( $cid, $suspects, true ) ) {
					$suspects[] = $cid;
				}
			}

			return array( 'confidence' => $confidence, 'lines' => $lines, 'suspects' => $suspects );
		}

		// FALLBACK: no self-attribution (e.g. a core error with no component). Here
		// timing is all we have — rank the nearest prior change as the suspect.
		$best      = null;
		$best_rank = 0;
		foreach ( $other_changes as $oc ) {
			$gap  = (int) $oc['gap'];
			$rank = $gap <= self::NEAR_GAP_MINUTES ? 2 : 1;
			if ( $rank > $best_rank || ( $rank === $best_rank && null !== $best && $gap < (int) $best['gap'] ) ) {
				$best      = $oc;
				$best_rank = $rank;
			}
		}
		if ( null === $best ) {
			return null;
		}
		$confidence = 2 === $best_rank ? 'medium' : 'low';
		$lines      = array(
			array(
				'sign' => '+',
				/* translators: 1: change description, 2: component, 3: time gap. */
				'text' => sprintf( __( '%1$s (%2$s) %3$s before the error first appeared.', 'ravnsight-detective' ), SignalInfo::label( (string) $best['c']->type ), (string) $best['c']->component_id, self::gap_label( (int) $best['gap'] ) ),
			),
		);
		$suspects = array();
		foreach ( $other_changes as $oc ) {
			$cid = (string) $oc['c']->component_id;
			if ( '' !== $cid && ! in_array( $cid, $suspects, true ) ) {
				$suspects[] = $cid;
			}
		}

		return array( 'confidence' => $confidence, 'lines' => $lines, 'suspects' => $suspects );
	}

	/**
	 * A compact "2 h" / "35 min" gap label.
	 *
	 * @param int $gap_minutes Minutes.
	 * @return string
	 */
	private static function gap_label( $gap_minutes ) {
		return $gap_minutes >= 120 ? sprintf( '%d h', (int) floor( $gap_minutes / 60 ) ) : sprintf( '%d min', max( (int) abs( $gap_minutes ), 1 ) );
	}


	/**
	 * Human label for a confidence tier.
	 *
	 * @param string $confidence low|medium|high.
	 * @return string
	 */
	public static function confidence_label( $confidence ) {
		$labels = array(
			'low'    => __( 'Low confidence', 'ravnsight-detective' ),
			'medium' => __( 'Medium confidence', 'ravnsight-detective' ),
			'high'   => __( 'High confidence', 'ravnsight-detective' ),
		);

		return $labels[ $confidence ] ?? $confidence;
	}
}
