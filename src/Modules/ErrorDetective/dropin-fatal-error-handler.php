<?php
/**
 * Ravnsight Detective drop-in — records fatal errors to the Detective signals
 * table, then hands over to WordPress core's own fatal handler (recovery mode
 * etc.). Safe to delete at any time; Ravnsight Detective reinstalls it only
 * when asked to in its settings.
 *
 * This is a STATIC bundled file. Ravnsight Detective copies it verbatim to
 * wp-content/fatal-error-handler.php — it generates no code. The signals table
 * and the plugin's own slugs are resolved at runtime, not baked in at install.
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_Fatal_Error_Handler' ) ) {
	require_once ABSPATH . WPINC . '/class-wp-fatal-error-handler.php';
}

class Ravnsight_Detective_Fatal_Handler extends WP_Fatal_Error_Handler {
	public function handle() {
		try {
			$error = error_get_last();
			if ( $error && in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ), true ) && isset( $GLOBALS['wpdb'] ) ) {
				$wpdb    = $GLOBALS['wpdb'];
				$table   = $wpdb->prefix . 'ravndet_signals';
				$message = preg_replace( '/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\\.[a-zA-Z]{2,}/', '[redacted]', (string) $error['message'] );
				// Same path truncation as the runtime Redactor — identical input, identical fingerprint, ONE row.
				$message = preg_replace( '#(?:/[^\\s:]+)*/(wp-(?:content|includes|admin)/)#', '…/$1', $message );
				// Non-standard content dirs (e.g. Bedrock's app/) sit outside any wp-* folder;
				// collapse with the real content-dir basename. Byte-identical with Redactor.
				if ( defined( 'WP_CONTENT_DIR' ) ) {
					$ravndet_cbase = basename( rtrim( str_replace( '\\', '/', WP_CONTENT_DIR ), '/' ) );
					if ( '' !== $ravndet_cbase && 'wp-content' !== $ravndet_cbase ) {
						$message = preg_replace( '#(?:/[^\s:]+)*/(' . preg_quote( $ravndet_cbase, '#' ) . '/(?:plugins|themes|mu-plugins|uploads)/)#', '…/$1', $message );
					}
				}
				$file    = (string) $error['file'];
				$slug    = '';
				if ( preg_match( '#/wp-content/plugins/([^/]+)/#', $file, $m ) ) {
					$slug = $m[1];
				} elseif ( preg_match( '#/wp-content/themes/([^/]+)/#', $file, $m ) ) {
					$slug = 'theme:' . $m[1];
				}
				$ctype = $slug && ! str_starts_with( $slug, 'theme:' ) ? 'plugin' : ( $slug ? 'theme' : 'server' );
				$cid   = str_replace( 'theme:', '', $slug );
				// Own noise is a bug to fix, not a signal to show — but a SILENT
				// self-breakage is worse, so it goes to the PHP error log where
				// developers and hosts look.
				if ( 'plugin' === $ctype && in_array( $cid, array( 'ravnsight-detective', 'ravnsight-detective-pro' ), true ) ) {
					error_log( 'Ravnsight Detective own fatal (not recorded as a signal): ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- standalone fatal handler; WP logging is not available here.
					parent::handle();
					return;
				}
				// Same formula as SignalStore::fingerprint / normalise_message — the
				// drop-in and the runtime handler MUST land on the SAME row. Keep this
				// token sequence byte-identical to SignalStore::normalise_message().
				$ravndet_norm = preg_replace(
					array( '#https?://[^\\s"\'<>)]+#i', '/0x[0-9a-fA-F]+/', '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', '/[0-9a-fA-F]{16,}/', '/\\d+/' ),
					array( 'URL', '0x', 'UUID', 'HASH', 'N' ),
					$message
				);
				$fingerprint = substr( hash( 'sha256', 'error.php_fatal|' . $ravndet_norm . '|' . $ctype . '|' . $cid ), 0, 40 );
				// Sanitize the request URI up front (the recorder runs inside the
				// try/catch above, so if a very early fatal means WP sanitizers are
				// not yet loaded, it simply falls back to parent::handle()).
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned on this line by the same rule as Support\RequestUri::clean(); sanitize_text_field() would strip every percent-encoded byte.
				$raw_uri      = isset( $_SERVER['REQUEST_URI'] ) ? substr( (string) preg_replace( '/[\x00-\x20\x7F<>"\'`\\\\]/', '', (string) wp_unslash( $_SERVER['REQUEST_URI'] ) ), 0, 2000 ) : '';
				$req_redacted = '' !== $raw_uri ? substr( preg_replace( '/=([^&#]*)/', '=[redacted]', $raw_uri ), 0, 128 ) : null;
				$req_local    = '' !== $raw_uri ? substr( $raw_uri, 0, 191 ) : null;
				$iso     = empty( $GLOBALS['ravnsight_isolation_active'] ) ? 0 : 1;
				$now     = time();
				$context = json_encode( array_filter( array( 'file' => $file, 'line' => $error['line'], 'early' => true, 'cli' => defined( 'WP_CLI' ) && WP_CLI ? true : null ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- standalone fatal handler; wp_json_encode may not be loaded yet.
				// ONE atomic upsert on the UNIQUE fingerprint key — the same race-free
				// write path as SignalStore::write(). A fatal storm from two concurrent
				// requests can no longer lose an occurrence to a duplicate-key insert.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table; identifiers passed as %i placeholders.
				$wpdb->query( $wpdb->prepare(
					'INSERT INTO %i (type, fingerprint, severity, component_type, component_id, message, context, scope, scope_local, count, iso_count, first_seen, last_seen)'
					. " VALUES ('error.php_fatal', %s, 'critical', %s, %s, %s, %s, %s, %s, 1, %d, %d, %d)"
					. ' ON DUPLICATE KEY UPDATE count = count + 1, iso_count = iso_count + %d, last_seen = %d, resolved_detected = NULL, pending_fix = NULL, scope = COALESCE(scope, %s), scope_local = COALESCE(scope_local, %s)',
					$table,
					$fingerprint,
					$ctype,
					$cid,
					substr( $message, 0, 60000 ),
					$context,
					$req_redacted,
					$req_local,
					$iso,
					$now,
					$now,
					$iso,
					$now,
					$req_redacted,
					$req_local
				) );
				// Tell the plugin's own shutdown handler, which runs after this one.
				$GLOBALS['ravndet_fatal_recorded'] = true;
			}
		} catch ( \Throwable $t ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- the recorder must never interfere with fatal handling.
			// The recorder must never interfere with fatal handling.
		}

		parent::handle();
	}
}

return new Ravnsight_Detective_Fatal_Handler();
