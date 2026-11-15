<?php
/**
 * The data a playbook reasons over: recent signal rows and change rows already
 * loaded from the local store, plus the correlator used to rank a suspect. All
 * injectable so the playbooks are testable without WordPress or a database.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Investigation;

use Ravnsight\Detective\Support\Correlator;

defined( 'ABSPATH' ) || exit;

final class Context {

	/** @var array<int, object> */
	public $signals;
	/** @var array<int, object> */
	public $changes;
	/** @var callable */
	private $analyzer;

	/**
	 * @param array<int, object> $signals Recent signal rows (error.*, perf.*, http.*, config.*).
	 * @param array<int, object> $changes Recent change.* rows.
	 * @param callable|null      $analyzer fn(object $row): ?array{confidence,lines}. Defaults to Correlator.
	 */
	public function __construct( array $signals, array $changes, $analyzer = null ) {
		$this->signals  = array_values( $signals );
		$this->changes  = array_values( $changes );
		$this->analyzer = is_callable( $analyzer ) ? $analyzer : array( Correlator::class, 'analyze' );
	}

	/** @return array{confidence: string, lines: array<int, array{sign: string, text: string}>}|null */
	public function analyze( $row ) {
		return call_user_func( $this->analyzer, $row );
	}

	/**
	 * Signals whose type starts with any of the given prefixes, newest first.
	 *
	 * @param array<int, string> $prefixes e.g. ['error.php_fatal', 'error.db_error']
	 * @return array<int, object>
	 */
	public function signals_matching( array $prefixes ) {
		$out = array();
		foreach ( $this->signals as $s ) {
			foreach ( $prefixes as $p ) {
				if ( 0 === strpos( (string) $s->type, $p ) ) {
					$out[] = $s;
					break;
				}
			}
		}
		usort( $out, static fn( $a, $b ) => (int) $b->last_seen <=> (int) $a->last_seen );
		return $out;
	}

	/** The single most relevant signal for the prefixes, or null. */
	public function primary( array $prefixes ) {
		$matches = $this->signals_matching( $prefixes );
		return $matches[0] ?? null;
	}

	/** Recent change rows that touch a given component slug (folder). */
	public function changes_to( $component_id ) {
		$out = array();
		foreach ( $this->changes as $c ) {
			if ( (string) $c->component_id === (string) $component_id ) {
				$out[] = $c;
			}
		}
		return $out;
	}
}
