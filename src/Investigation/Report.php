<?php
/**
 * The result of one investigation: the problem asked about, the most probable
 * cause, the supporting/contradicting evidence, an ordinal confidence, and the
 * safe test that would raise or lower it. Exportable as Markdown or JSON.
 *
 * A report without a hypothesis (nothing recorded points at a cause) carries
 * NO confidence: "low confidence" in nothing is meaningless, so the UI shows a
 * plain "nothing to go on" state instead of a badge (owner review 2026-11-04).
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Investigation;

defined( 'ABSPATH' ) || exit;

final class Report {

	/** @var string */
	public $problem_key;
	/** @var string */
	public $problem_label;
	/** @var string Headline, e.g. "Likely cause: XYZ Shipping" or "No obvious cause found". */
	public $headline;
	/** @var string Confidence::* — only meaningful when $has_hypothesis. */
	public $confidence;
	/** @var bool Whether anything recorded actually points at a cause or condition. */
	public $has_hypothesis;
	/**
	 * The headline is a directly observed condition (stalled cron, verified broken
	 * links, failed mail), not a correlation — the badge says "observed" rather than
	 * a confidence tier, because there is nothing to be unsure about.
	 *
	 * @var bool
	 */
	public $observed;
	/** @var array<int, array{sign: string, text: string, url?: string}> +supporting / -contradicting / ?possible */
	public $evidence;
	/** @var string|null The prime suspect component id/slug, if any. */
	public $suspect;
	/**
	 * A safe next step to raise/lower confidence.
	 *
	 * @var array{kind: string, label: string, url?: string}|null kind = isolation|default_theme|measure|link|none
	 */
	public $test;
	/** @var int When the investigation ran (unix). */
	public $at;

	public function __construct( $problem_key, $problem_label ) {
		$this->problem_key    = (string) $problem_key;
		$this->problem_label  = (string) $problem_label;
		$this->headline       = __( 'No obvious cause found yet.', 'ravnsight-detective' );
		$this->confidence     = Confidence::LOW;
		$this->has_hypothesis = false;
		$this->observed       = false;
		$this->evidence       = array();
		$this->suspect        = null;
		$this->test           = null;
		$this->at             = time();
	}

	/**
	 * @param string      $sign + | - | ?
	 * @param string      $text Human line.
	 * @param string|null $url  Optional deep link (the Timeline row behind the line).
	 */
	public function add_evidence( $sign, $text, $url = null ) {
		$text = trim( (string) $text );
		if ( '' !== $text ) {
			$line = array( 'sign' => (string) $sign, 'text' => $text );
			if ( is_string( $url ) && '' !== $url ) {
				$line['url'] = $url;
			}
			$this->evidence[] = $line;
		}
	}

	/** Set the headline as a hypothesis with its confidence (and optional suspect). */
	public function hypothesis( $headline, $confidence, $suspect = null ) {
		$this->headline       = (string) $headline;
		$this->confidence     = (string) $confidence;
		$this->has_hypothesis = true;
		if ( null !== $suspect && '' !== (string) $suspect ) {
			$this->suspect = (string) $suspect;
		}
	}

	/** Set the headline as a directly observed condition (no guessing involved). */
	public function observation( $headline ) {
		$this->headline       = (string) $headline;
		$this->confidence     = Confidence::HIGH;
		$this->has_hypothesis = true;
		$this->observed       = true;
	}

	/** Set the headline as "nothing points at a cause" — no confidence badge. */
	public function nothing( $headline ) {
		$this->headline       = (string) $headline;
		$this->confidence     = Confidence::LOW;
		$this->has_hypothesis = false;
		$this->observed       = false;
	}

	public function has_finding() {
		return $this->has_hypothesis && ( null !== $this->suspect || Confidence::rank( $this->confidence ) >= Confidence::rank( Confidence::MEDIUM ) );
	}

	/** The badge text for the headline: a confidence tier, "observed", or nothing. */
	public function badge_label() {
		if ( ! $this->has_hypothesis ) {
			return '';
		}
		if ( $this->observed && Confidence::CONFIRMED !== $this->confidence ) {
			return __( 'Observed directly', 'ravnsight-detective' );
		}
		return Confidence::label( $this->confidence );
	}

	/** @return array<string, mixed> */
	public function to_array() {
		$evidence = array();
		foreach ( $this->evidence as $line ) {
			$evidence[] = array( 'sign' => $line['sign'], 'text' => $line['text'] );
		}
		return array(
			'problem'    => $this->problem_key,
			'headline'   => $this->headline,
			'confidence' => $this->has_hypothesis ? $this->confidence : null,
			'observed'   => $this->observed,
			'suspect'    => $this->suspect,
			'evidence'   => $evidence,
			'test'       => $this->test ? array( 'kind' => $this->test['kind'] ) : null,
			'generated'  => gmdate( 'c', $this->at ),
			'site'       => home_url(),
		);
	}

	public function to_json() {
		return (string) wp_json_encode( $this->to_array(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
	}

	public function to_markdown() {
		$out   = array();
		$out[] = '# ' . __( 'Investigation', 'ravnsight-detective' ) . ' — ' . $this->problem_label;
		$out[] = '';
		$out[] = '**' . __( 'Site', 'ravnsight-detective' ) . ':** ' . home_url();
		$out[] = '**' . __( 'When', 'ravnsight-detective' ) . ':** ' . gmdate( 'Y-m-d H:i', $this->at ) . ' UTC';
		$out[] = '**' . __( 'Most probable cause', 'ravnsight-detective' ) . ':** ' . $this->headline;
		$out[] = '**' . __( 'Confidence', 'ravnsight-detective' ) . ':** ' . ( $this->has_hypothesis ? $this->badge_label() : __( 'No hypothesis — nothing recorded points at a cause.', 'ravnsight-detective' ) );
		$out[] = '';
		$out[] = '## ' . __( 'Evidence', 'ravnsight-detective' );
		if ( empty( $this->evidence ) ) {
			$out[] = '- ' . __( 'No supporting evidence yet.', 'ravnsight-detective' );
		}
		foreach ( $this->evidence as $line ) {
			$mark  = '+' === $line['sign'] ? '✓' : ( '-' === $line['sign'] ? '✗' : '?' );
			$out[] = '- ' . $mark . ' ' . $line['text'];
		}
		$out[] = '';
		$out[] = '_' . __( 'Correlation, not proven cause — unless confirmed by an isolation test.', 'ravnsight-detective' ) . '_';
		return implode( "\n", $out ) . "\n";
	}
}
