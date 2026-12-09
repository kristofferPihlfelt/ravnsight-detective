<?php
/**
 * The single write path for signals. Grouping happens here: an existing
 * fingerprint bumps count/last_seen — 50 000 identical warnings must be a
 * handful of rows, never 50 000.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Core;

use Ravnsight\Detective\Support\Redactor;

defined( 'ABSPATH' ) || exit;

final class SignalStore {

	/**
	 * Record (or bump) a signal. Everything is redacted here — no caller
	 * may bypass this method (DATA-POLICY: single write path, redaction
	 * failures fail closed).
	 *
	 * @param string $type       Signal type from contracts/signal-types.md.
	 * @param string $severity   info|warning|critical.
	 * @param string $message    Human message (will be redacted).
	 * @param array  $component  ['type' => plugin|theme|core|server, 'id' => slug, 'version' => x].
	 * @param array  $context    Extra context (will be redacted, JSON-encoded).
	 * @param string $scope      Optional scope (e.g. request URI, redacted).
	 * @param bool   $update_context Refresh message/context/version on a repeat (stateful rows).
	 * @param string $fingerprint_override Pin the row identity (change.* rows).
	 * @return string Fingerprint ('' when redaction failed).
	 */
	/** @var array<string, array<string, mixed>> Per-request buffer of non-fatal signals, keyed by fingerprint. */
	private static $buffer = array();

	/** @var bool Whether the shutdown flush is registered. */
	private static $flush_registered = false;

	/** @var bool Whether the flush after WordPress' own shutdown action is registered. */
	private static $late_flush_registered = false;

	/** @var array<string, true> Critical fingerprints already written immediately THIS request (so repeats coalesce). */
	private static $critical_seen = array();

	/** @var array<string, array<string, mixed>> Signals recorded THIS request during an isolated session (for the live banner). */
	private static $this_request = array();

	public static function record( $type, $severity, $message, array $component = array(), array $context = array(), $scope = '', $update_context = false, $fingerprint_override = '' ) {
		$message = Redactor::text( (string) $message );
		// The redacted scope is what may LEAVE the site (sync, support copy). The
		// raw URI stays in scope_local — the owner's reproduction link — and is
		// NEVER transmitted.
		$scope_local = mb_substr( (string) $scope, 0, 191 );
		$scope       = Redactor::uri( (string) $scope );
		$context     = Redactor::context( $context );
		if ( null === $message || null === $context ) {
			return ''; // Redaction failed → drop, never store raw.
		}

		// A caller may pin the identity (change.* rows: one row per component whatever
		// the versions in the message say) — otherwise type + message + component.
		$fingerprint = '' !== (string) $fingerprint_override ? (string) $fingerprint_override : self::fingerprint( $type, $message, $component );
		// Occurrences INSIDE an isolated admin session count separately.
		$iso = empty( $GLOBALS['ravnsight_isolation_active'] ) ? 0 : 1;

		// During an isolated session, remember what THIS request recorded so the
		// front-end banner can show "errors on this page, in your session".
		if ( 1 === $iso && count( self::$this_request ) < 30 ) {
			if ( isset( self::$this_request[ $fingerprint ] ) ) {
				++self::$this_request[ $fingerprint ]['count'];
			} else {
				self::$this_request[ $fingerprint ] = array(
					'type'      => (string) $type,
					'severity'  => (string) $severity,
					'message'   => (string) $message,
					'component' => isset( $component['id'] ) ? (string) $component['id'] : '',
					'count'     => 1,
				);
			}
		}

		$payload = array(
			'type'              => $type,
			'severity'          => $severity,
			'component_type'    => $component['type'] ?? null,
			'component_id'      => isset( $component['id'] ) ? substr( (string) $component['id'], 0, 255 ) : null,
			'component_version' => isset( $component['version'] ) ? substr( (string) $component['version'], 0, 64 ) : null,
			'scope'             => '' !== $scope ? substr( $scope, 0, 128 ) : null,
			'scope_local'       => '' !== $scope_local ? $scope_local : null,
			'message'           => $message,
			'context'           => wp_json_encode( $context ),
		);

		// Stateful signals show the LATEST value, not the first-seen one: refresh the
		// stored message + component version + context on every bump. Opt-in per call
		// (perf.request_slow's rolling top-N) OR automatic for change.* — a plugin that
		// goes 1.0->1.1 then 1.1->1.2, or PHP 8.1->8.2 then 8.2->8.3, must read the
		// CURRENT transition, never freeze on the first one while the count climbs.
		if ( $update_context || 0 === strpos( (string) $type, 'change.' ) ) {
			$payload['__update_context'] = true;
		}

		// Fatals are rare and must persist even if the request dies before
		// shutdown, so they write immediately. High-frequency noise (warnings,
		// notices, deprecations, info) is buffered and coalesced per request, then
		// written in ONE batched flush at shutdown — so a page that emits the same
		// warning a thousand times is a single DB write, not a thousand. This is
		// why our own query stays off the top of Query Monitor.
		if ( 'critical' === $severity ) {
			if ( isset( self::$critical_seen[ $fingerprint ] ) ) {
				// Same critical again this request — e.g. a bulk send failing once per
				// recipient. Coalesce the repeats into the shutdown batch instead of a
				// synchronous DB write each time.
				self::buffer_add( $fingerprint, $iso, $payload );
			} else {
				// First critical of its kind: persist immediately (it must survive even
				// if the request dies before shutdown).
				self::$critical_seen[ $fingerprint ] = true;
				self::write( $fingerprint, 1, $iso, $payload );
			}

			return $fingerprint;
		}

		self::buffer_add( $fingerprint, $iso, $payload );

		return $fingerprint;
	}

	/**
	 * Add one occurrence to the per-request buffer (coalesced by fingerprint) and
	 * make sure the shutdown flush is registered. The single place both the normal
	 * path and critical-coalescing use.
	 *
	 * @param string $fingerprint Fingerprint.
	 * @param int    $iso         Isolated-session occurrences to add.
	 * @param array  $payload     Row payload for a first insert.
	 */
	private static function buffer_add( $fingerprint, $iso, array $payload ) {
		if ( isset( self::$buffer[ $fingerprint ] ) ) {
			self::$buffer[ $fingerprint ]['count'] += 1;
			self::$buffer[ $fingerprint ]['iso']   += $iso;
		} else {
			self::$buffer[ $fingerprint ] = array( 'count' => 1, 'iso' => $iso, 'payload' => $payload );
		}

		if ( ! self::$flush_registered ) {
			self::$flush_registered = true;
			// Run after other shutdown work so late-recorded signals are included.
			if ( function_exists( 'add_action' ) ) {
				add_action( 'shutdown', array( __CLASS__, 'flush' ), PHP_INT_MAX );
			}
		}
		// WordPress registers its `shutdown` action before any plugin loads, so it has
		// already run (and flushed) when a plugin's own shutdown function records
		// something: the slow-request and memory checks, and database errors gathered
		// at the end. Those rows were never written. Flush once more, last.
		if ( ! self::$late_flush_registered && function_exists( 'did_action' ) && did_action( 'shutdown' ) ) {
			self::$late_flush_registered = true;
			register_shutdown_function( array( __CLASS__, 'flush' ) );
		}
	}

	/**
	 * Lightweight repeat counter: bump an ALREADY-buffered fingerprint by one
	 * occurrence, skipping redaction / backtrace / fingerprinting. Used by the
	 * error handler's per-request seen-cache so a page that emits the same warning
	 * 50 000 times pays the full capture ONCE. Returns false when the fingerprint
	 * isn't buffered (e.g. a critical that wrote immediately) so the caller can
	 * fall back to a full record().
	 *
	 * @param string $fingerprint Fingerprint from a prior record().
	 * @return bool
	 */
	public static function bump( $fingerprint ) {
		if ( ! isset( self::$buffer[ $fingerprint ] ) ) {
			return false;
		}
		++self::$buffer[ $fingerprint ]['count'];
		if ( ! empty( $GLOBALS['ravnsight_isolation_active'] ) ) {
			++self::$buffer[ $fingerprint ]['iso'];
		}

		return true;
	}

	/**
	 * Signals recorded during THIS request inside an isolated session.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function current_request() {
		return array_values( self::$this_request );
	}

	/**
	 * Write the buffered per-request signals in one batch. Idempotent (clears as
	 * it goes), so the shutdown hook and the fatal handler may both call it.
	 */
	public static function flush() {
		if ( empty( self::$buffer ) ) {
			return;
		}
		$buffer              = self::$buffer;
		self::$buffer        = array();
		self::$critical_seen = array();
		foreach ( $buffer as $fingerprint => $entry ) {
			self::write( (string) $fingerprint, (int) $entry['count'], (int) $entry['iso'], $entry['payload'] );
		}
	}

	/**
	 * Upsert variant for STATEFUL signals: on a duplicate it also refreshes the
	 * message, component version and context to the latest occurrence, so a row
	 * that recurs with a new value (change.* transitions, perf.request_slow's
	 * rolling top-N) reads the CURRENT state instead of the first-seen one. Kept
	 * separate so the hot default upsert path is byte-for-byte unchanged.
	 *
	 * @param string $fingerprint Signal fingerprint.
	 * @param int    $inc         Count increment.
	 * @param int    $iso_inc     Isolated-session count increment.
	 * @param array  $payload     Row payload.
	 * @param int    $now         Timestamp.
	 */
	private static function write_updating_context( $fingerprint, $inc, $iso_inc, array $payload, $now ) {
		global $wpdb;
		$table = Migrator::table( 'signals' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, opt-in context-refreshing upsert.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (type, fingerprint, severity, component_type, component_id, component_version, scope, scope_local, message, context, count, iso_count, first_seen, last_seen)'
				. ' VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %d, %d, %d, %d)'
				. ' ON DUPLICATE KEY UPDATE count = count + %d, iso_count = iso_count + %d, last_seen = %d, severity = %s, resolved_detected = NULL, pending_fix = NULL, message = %s, component_version = %s, context = %s, scope = COALESCE(scope, %s), scope_local = COALESCE(scope_local, %s)',
				$table,
				$payload['type'],
				$fingerprint,
				$payload['severity'],
				$payload['component_type'],
				$payload['component_id'],
				$payload['component_version'],
				$payload['scope'],
				$payload['scope_local'],
				$payload['message'],
				$payload['context'],
				$inc,
				$iso_inc,
				$now,
				$now,
				$inc,
				$iso_inc,
				$now,
				$payload['severity'],
				$payload['message'],
				$payload['component_version'],
				$payload['context'],
				$payload['scope'],
				$payload['scope_local']
			)
		);
	}

	/**
	 * The single upsert: bump an existing fingerprint by $inc occurrences, or
	 * insert it. Files-only; no behaviour of the host site is changed.
	 *
	 * @param string $fingerprint Signal fingerprint.
	 * @param int    $inc         Occurrences to add.
	 * @param int    $iso_inc     Isolated-session occurrences to add.
	 * @param array  $payload     Row payload for a first insert.
	 */
	private static function write( $fingerprint, $inc, $iso_inc, array $payload ) {
		global $wpdb;
		$table = Migrator::table( 'signals' );
		$now   = time();

		// Opt-in (perf.request_slow): refresh context on bump so the rolling top-N
		// stays current. Default keeps the first-seen context untouched.
		$update_context = ! empty( $payload['__update_context'] );
		unset( $payload['__update_context'] );
		if ( $update_context ) {
			self::write_updating_context( $fingerprint, $inc, $iso_inc, $payload, $now );
			return;
		}

		// ONE atomic upsert on the UNIQUE fingerprint key. A previous
		// UPDATE-then-INSERT pair raced: two concurrent requests for a brand-new
		// fingerprint both saw UPDATE match 0 rows and both tried to INSERT — one
		// hit a duplicate-key error and silently lost its occurrence. INSERT ...
		// ON DUPLICATE KEY UPDATE collapses that into a single statement the DB
		// serialises for us. VALUES() is avoided (deprecated on MySQL 8.0.20+,
		// absent on MariaDB) by re-binding the new scope/severity values.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, the single upsert write path.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (type, fingerprint, severity, component_type, component_id, component_version, scope, scope_local, message, context, count, iso_count, first_seen, last_seen)'
				. ' VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %d, %d, %d, %d)'
				. ' ON DUPLICATE KEY UPDATE count = count + %d, iso_count = iso_count + %d, last_seen = %d, severity = %s, resolved_detected = NULL, pending_fix = NULL, scope = COALESCE(scope, %s), scope_local = COALESCE(scope_local, %s)',
				$table,
				$payload['type'],
				$fingerprint,
				$payload['severity'],
				$payload['component_type'],
				$payload['component_id'],
				$payload['component_version'],
				$payload['scope'],
				$payload['scope_local'],
				$payload['message'],
				$payload['context'],
				$inc,
				$iso_inc,
				$now,
				$now,
				$inc,
				$iso_inc,
				$now,
				$payload['severity'],
				$payload['scope'],
				$payload['scope_local']
			)
		);
	}

	/**
	 * Stable fingerprint: type + normalised message + component. The same
	 * error at the same place is the same row, whatever the timestamps say.
	 *
	 * @param string $type      Signal type.
	 * @param string $message   Redacted message.
	 * @param array  $component Component array.
	 * @return string
	 */
	public static function fingerprint( $type, $message, array $component ) {
		$normalised = self::normalise_message( (string) $message );

		return substr( hash( 'sha256', $type . '|' . $normalised . '|' . ( $component['type'] ?? '' ) . '|' . ( $component['id'] ?? '' ) ), 0, 40 );
	}

	/**
	 * Collapse the variable parts of a message so the SAME logical error is ONE
	 * row. Structured, high-entropy tokens (object hashes, UUIDs, memory
	 * addresses) are normalised BEFORE digits, so a cache key / object id no
	 * longer spawns a new row every request, while genuine line numbers and
	 * indices still fold together.
	 *
	 * IMPORTANT: this exact sequence is duplicated inline in
	 * src/Modules/ErrorDetective/dropin-fatal-error-handler.php (which runs before
	 * the autoloader and cannot call this method). Keep the two in lockstep or a
	 * fatal caught early vs. late lands on two rows.
	 *
	 * @param string $message Message text.
	 * @return string
	 */
	public static function normalise_message( $message ) {
		return (string) preg_replace(
			array(
				'#https?://[^\s"\'<>)]+#i',                                                    // URLs (chunk names, cache-busters, query strings)
				'/0x[0-9a-fA-F]+/',                                                              // memory addresses
				'/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i',                // UUIDs
				'/[0-9a-fA-F]{16,}/',                                                             // md5/sha/long object hashes & ids
				'/\d+/',                                                                          // line numbers, indices, counts
			),
			array( 'URL', '0x', 'UUID', 'HASH', 'N' ),
			$message
		);
	}

	/**
	 * STATE checks (config.*, PHP EOL, cron/AS state, DB state…) confirm a
	 * condition, they do not count events: refresh last_seen, message, context and
	 * severity WITHOUT bumping count (it stays 1), and re-open the row if it was
	 * resolved. Writes immediately (state checks run at most every few hours).
	 *
	 * @param string $type      Signal type.
	 * @param string $severity  info|warning|critical.
	 * @param string $message   Human message (redacted here).
	 * @param array  $component Component array.
	 * @param array  $context   Context (redacted here).
	 * @param string $scope     Optional scope.
	 * @return string Fingerprint, '' when redaction failed.
	 */
	public static function touch( $type, $severity, $message, array $component = array(), array $context = array(), $scope = '' ) {
		global $wpdb;
		$message     = Redactor::text( (string) $message );
		$scope_local = mb_substr( (string) $scope, 0, 191 );
		$scope       = Redactor::uri( (string) $scope );
		$context     = Redactor::context( $context );
		if ( null === $message || null === $context ) {
			return '';
		}
		$fingerprint = self::fingerprint( $type, $message, $component );
		$table       = Migrator::table( 'signals' );
		$now         = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, state-check upsert (count never bumps).
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (type, fingerprint, severity, component_type, component_id, component_version, scope, scope_local, message, context, count, iso_count, first_seen, last_seen)'
				. ' VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, 1, 0, %d, %d)'
				. ' ON DUPLICATE KEY UPDATE last_seen = %d, severity = %s, resolved_detected = NULL, pending_fix = NULL, message = %s, component_version = %s, context = %s, scope = COALESCE(scope, %s), scope_local = COALESCE(scope_local, %s)',
				$table,
				$type,
				$fingerprint,
				$severity,
				$component['type'] ?? null,
				isset( $component['id'] ) ? substr( (string) $component['id'], 0, 255 ) : null,
				isset( $component['version'] ) ? substr( (string) $component['version'], 0, 64 ) : null,
				'' !== $scope ? substr( $scope, 0, 128 ) : null,
				'' !== $scope_local ? $scope_local : null,
				$message,
				wp_json_encode( $context ),
				$now,
				$now,
				$now,
				$severity,
				$message,
				isset( $component['version'] ) ? substr( (string) $component['version'], 0, 64 ) : null,
				wp_json_encode( $context ),
				'' !== $scope ? substr( $scope, 0, 128 ) : null,
				'' !== $scope_local ? $scope_local : null
			)
		);

		return $fingerprint;
	}

	/**
	 * The stored context of a row, for callers that keep a rolling list in it
	 * (broken-link referrers, change history) and must merge, not replace.
	 *
	 * @param string $fingerprint Fingerprint.
	 * @return array<string, mixed>
	 */
	public static function context_for( $fingerprint ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, single indexed read.
		$json = $wpdb->get_var( $wpdb->prepare( 'SELECT context FROM %i WHERE fingerprint = %s', Migrator::table( 'signals' ), (string) $fingerprint ) );
		$ctx  = is_string( $json ) ? json_decode( $json, true ) : null;

		return is_array( $ctx ) ? $ctx : array();
	}

	/**
	 * Patch context keys on an existing row without touching counts or times
	 * (verification results, rolling lists). No-op when the row is gone.
	 *
	 * @param string $fingerprint Fingerprint.
	 * @param array  $patch       Keys to set (null value unsets).
	 * @param string $severity    Optional new severity.
	 */
	public static function patch_context( $fingerprint, array $patch, $severity = '' ) {
		global $wpdb;
		$ctx = self::context_for( $fingerprint );
		foreach ( $patch as $k => $v ) {
			if ( null === $v ) {
				unset( $ctx[ $k ] );
			} else {
				$ctx[ $k ] = $v;
			}
		}
		// Flag the row so the next sync refreshes the cloud copy (count delta 0).
		$data    = array( 'context' => wp_json_encode( $ctx ), 'context_dirty' => 1 );
		$formats = array( '%s', '%d' );
		if ( '' !== $severity ) {
			$data['severity'] = $severity;
			$formats[]        = '%s';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, single write.
		$wpdb->update( Migrator::table( 'signals' ), $data, array( 'fingerprint' => (string) $fingerprint ), $formats, array( '%s' ) );
	}

	/**
	 * Resolve one row now (a disproven broken-link candidate). The upsert re-opens
	 * it on a later occurrence.
	 *
	 * @param string $fingerprint Fingerprint.
	 */
	public static function resolve_fingerprint( $fingerprint ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET resolved_detected = %d WHERE fingerprint = %s AND resolved_detected IS NULL', Migrator::table( 'signals' ), time(), (string) $fingerprint ) );
	}

	/**
	 * Delete one row. Nothing else ever deletes a single signal.
	 *
	 * @param string $fingerprint Fingerprint.
	 */
	public static function delete_fingerprint( $fingerprint ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		$wpdb->delete( Migrator::table( 'signals' ), array( 'fingerprint' => (string) $fingerprint ), array( '%s' ) );
	}

	/**
	 * Prune rows older than the retention window.
	 */
	/**
	 * A component with open errors was just fixed (updated/deactivated…) —
	 * the plugin SAW it happen, so nobody has to fill in a form.
	 *
	 * - Culprit already CONFIRMED by an isolation test → resolve NOW with
	 *   full fidelity (cause proven, fix observed, version known).
	 * - Merely suspected → record a PENDING fix on the row; the silence
	 *   scan later resolves WITH this data if the error stays gone, and a
	 *   recurrence clears it (the fix did not help).
	 *
	 * @param string $slug     Component slug that changed.
	 * @param string $fix_type updated|deactivated|rolled_back|config|other.
	 * @param string $version  New version ('' when unknown/gone).
	 */
	public static function note_component_fix( $slug, $fix_type, $version = '' ) {
		global $wpdb;

		if ( '' === $slug ) {
			return;
		}
		$table = Migrator::table( 'signals' );
		$now   = time();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, single write path.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, culprit_confirmed FROM %i WHERE component_id = %s AND type LIKE %s AND resolved_detected IS NULL", $table, $slug, $wpdb->esc_like( 'error.' ) . '%' ) );
		foreach ( (array) $rows as $row ) {
			$payload = array(
				'outcome'          => 'solved',
				'fix_type'         => $fix_type,
				'actual_component' => $slug,
				'actual_version'   => $version,
				'auto_fix'         => true,
				'isolation'        => ! empty( $row->culprit_confirmed ),
				'at'               => $now,
			);
			// A mere UPDATE is not proof of a fix: the error can persist on the new
			// version. Only a change that REMOVES the source — deactivation or a
			// rollback — resolves a confirmed culprit immediately. Everything else
			// becomes a pending fix that the silence scan confirms only once the
			// error has actually stopped occurring.
			$removes_source = in_array( $fix_type, array( 'deactivated', 'rolled_back' ), true );
			if ( ! empty( $row->culprit_confirmed ) && $removes_source ) {
				// Proven culprit + its source removed = resolve immediately.
				$wpdb->update(
					$table,
					array(
						'resolved_detected' => $now,
						'resolution'        => wp_json_encode( $payload ),
					),
					array( 'id' => (int) $row->id ),
					array( '%d', '%s' ),
					array( '%d' )
				);
			} else {
				$wpdb->update( $table, array( 'pending_fix' => wp_json_encode( $payload ) ), array( 'id' => (int) $row->id ), array( '%s' ), array( '%d' ) );
			}
		}
		// phpcs:enable
	}

	/**
	 * Silence scan (daily): an error that has stopped occurring is a
	 * RESOLUTION — and the real stop time is the last occurrence, which is
	 * what the reverse correlator needs. Threshold: 24 h, or 3× the
	 * signal\'s own average interval for high-frequency signals (clamped
	 * to 72 h so a quiet weekend never marks a weekly error resolved).
	 */
	public static function detect_resolved() {
		global $wpdb;

		$resolved = 0;
		$table = Migrator::table( 'signals' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table housekeeping.
		// Every STATE prefix is recoverable; change.* / isolation.* are a log and never resolve.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, fingerprint, count, first_seen, last_seen, pending_fix FROM %i WHERE resolved_detected IS NULL AND type NOT LIKE %s AND type NOT LIKE %s AND type NOT LIKE %s AND last_seen < %d", $table, $wpdb->esc_like( 'change.' ) . '%', $wpdb->esc_like( 'isolation.' ) . '%', $wpdb->esc_like( 'investigation.' ) . '%', time() - DAY_IN_SECONDS ) );

		foreach ( (array) $rows as $row ) {
			$avg_interval = $row->count > 1 ? ( (int) $row->last_seen - (int) $row->first_seen ) / ( (int) $row->count - 1 ) : 0;
			$threshold    = (int) min( max( 3 * $avg_interval, DAY_IN_SECONDS ), 3 * DAY_IN_SECONDS );
			if ( time() - (int) $row->last_seen < $threshold ) {
				continue;
			}
			$update  = array( 'resolved_detected' => time() );
			$formats = array( '%d' );
			if ( ! empty( $row->pending_fix ) ) {
				// The fix that preceded the silence — captured when it
				// happened, promoted to the resolution now that the
				// silence proves it worked.
				$update['resolution'] = $row->pending_fix;
				$formats[]            = '%s';
			}
			$wpdb->update( $table, $update, array( 'id' => (int) $row->id ), $formats, array( '%d' ) );
			++$resolved;
		}
		// phpcs:enable

		return $resolved;
	}

	/**
	 * Actively resolve all open signals of an exact type — used by state checks
	 * (config.*) when their condition no longer holds, so a fixed config clears
	 * both surfaces immediately instead of lingering until the silence scan or a
	 * manual "mark resolved". A later record() of the same type reopens it (the
	 * upsert resets resolved_detected), so it is safe to call before re-checking.
	 *
	 * @param string $type Exact signal type (e.g. 'config.debug_visible').
	 */
	public static function resolve_type( $type ) {
		global $wpdb;
		$table = Migrator::table( 'signals' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table housekeeping.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET resolved_detected = %d WHERE type = %s AND resolved_detected IS NULL', $table, time(), (string) $type ) );
	}

	public static function prune() {
		global $wpdb;

		$days = (int) get_option( 'ravndet_retention_days', self::DEFAULT_RETENTION_DAYS );
		$days = min( 90, max( 1, $days ) );
		$table = Migrator::table( 'signals' );
		$cutoff = time() - $days * DAY_IN_SECONDS;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table housekeeping.
		if ( self::cloud_connected() ) {
			// Lossless sync: a row whose occurrences or resolution have not reached
			// the cloud yet survives the window (a dead connection cannot grow the
			// table forever: 4× retention is the hard cap).
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE last_seen < %d AND synced_count >= count AND ( resolved_detected IS NULL OR resolution_synced_at IS NOT NULL )', $table, $cutoff ) );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE last_seen < %d', $table, time() - 4 * $days * DAY_IN_SECONDS ) );
		} else {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE last_seen < %d', $table, $cutoff ) );
		}
		// phpcs:enable
	}

	/** Local history default (owner decision D5, 2026-10-29). */
	const DEFAULT_RETENTION_DAYS = 14;

	/** Whether this build is Pro AND paired with ravnsight.com. */
	public static function cloud_connected() {
		return defined( 'RAVNDET_IS_PRO' ) && RAVNDET_IS_PRO
			&& class_exists( '\\Ravnsight\\Detective\\Pro\\Connection' )
			&& \Ravnsight\Detective\Pro\Connection::is_connected();
	}
}
