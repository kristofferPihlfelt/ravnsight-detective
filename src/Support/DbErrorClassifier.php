<?php
/**
 * Database-error noise rules (mirrored 1:1 by the cloud's NoiseClassifier::db;
 * shared fixtures in contracts/noise-rules/v1/db-cases.json).
 *
 * WordPress appends every failed query to $EZSQL_ERROR BEFORE it looks at
 * suppress_errors(), so the shutdown handler also sees errors the calling code
 * expected and handled itself. Three idioms produce almost all of them:
 *
 *  1. Existence probes — dbDelta's own `DESCRIBE table` on every activation,
 *     Wordfence's `SHOW CREATE TABLE`. "Table doesn't exist" IS the answer the
 *     caller asked for. Zero information → dropped, counted as filtered.
 *  2. Idempotent schema changes — `ALTER TABLE … ADD COLUMN` that already
 *     exists, `CREATE TABLE` that already exists, `DROP` of a missing index.
 *     The statement's goal already holds → dropped, counted as filtered.
 *  3. Insert-or-update — a plain `INSERT` that hits a duplicate key and is then
 *     followed by an UPDATE (Wordfence atomicInc, WooCommerce's install lock).
 *     Usually deliberate, but a duplicate-key failure CAN be a real bug in a
 *     different plugin, so it is KEPT, visible, at warning — never critical,
 *     never dropped (owner decision 2026-11-09).
 *
 * Everything else (a SELECT/INSERT/UPDATE against a missing table, unknown
 * column, syntax error, deadlock…) stays what it is: a critical site error.
 *
 * WP-free on purpose (unit-tested without WordPress).
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Support;

defined( 'ABSPATH' ) || exit;

final class DbErrorClassifier {

	const KIND_PROBE     = 'probe';
	const KIND_SCHEMA    = 'schema';
	const KIND_DUPLICATE = 'duplicate_insert';
	const KIND_SITE      = 'site';

	/**
	 * Errors that mean "the schema is already in the state the statement wanted".
	 */
	const SCHEMA_DONE_ERRORS = '/Duplicate (column|key) name|already exists|Can\'t DROP|Unknown table|check that (column\/key|column|key|it) exists|Multiple primary key defined/i';

	/**
	 * @param string $error The MySQL error text.
	 * @param string $query The failed statement (raw or with literals replaced).
	 * @return array{drop: bool, kind: string, severity: string}
	 */
	public static function classify( $error, $query ) {
		$error = (string) $error;
		$head  = self::head( (string) $query );

		if ( preg_match( '/^(DESCRIBE|DESC|SHOW|EXPLAIN)\b/', $head ) ) {
			return array( 'drop' => true, 'kind' => self::KIND_PROBE, 'severity' => 'info' );
		}

		$is_schema_statement = (bool) preg_match( '/^(ALTER\s+TABLE|CREATE\s+(TEMPORARY\s+)?TABLE|CREATE\s+(UNIQUE\s+|FULLTEXT\s+|SPATIAL\s+)?INDEX|DROP\s+(TEMPORARY\s+)?TABLE|DROP\s+INDEX)\b/', $head );
		if ( $is_schema_statement && preg_match( self::SCHEMA_DONE_ERRORS, $error ) ) {
			return array( 'drop' => true, 'kind' => self::KIND_SCHEMA, 'severity' => 'info' );
		}

		// INSERT IGNORE / ON DUPLICATE KEY UPDATE never raise this error, so a plain
		// INSERT that does is either the insert-or-update idiom or a real bug: keep it.
		if ( preg_match( '/^INSERT\b/', $head ) && ! preg_match( '/^INSERT\s+IGNORE\b/', $head ) && preg_match( '/Duplicate entry .* for key/i', $error ) ) {
			return array( 'drop' => false, 'kind' => self::KIND_DUPLICATE, 'severity' => 'warning' );
		}

		return array( 'drop' => false, 'kind' => self::KIND_SITE, 'severity' => 'critical' );
	}

	/**
	 * The statement's leading keywords, upper-cased, with comments, parentheses
	 * and repeated whitespace stripped — so "  /* x *\/ (select" still classifies.
	 *
	 * @param string $query Statement.
	 * @return string
	 */
	private static function head( $query ) {
		$q = preg_replace( '#/\*.*?\*/#s', ' ', $query );
		$q = ltrim( (string) $q, " \t\n\r(`" );
		$q = preg_replace( '/\s+/', ' ', $q );

		return strtoupper( substr( (string) $q, 0, 40 ) );
	}
}
