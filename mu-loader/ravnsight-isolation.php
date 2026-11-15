<?php
/**
 * Plugin Name: Ravnsight Isolation Loader
 * Description: Session-scoped plugin isolation for Ravnsight Detective Pro. Standalone by design — works (and can disable itself) even if the main plugin is broken or gone.
 * Version: 1.0.0
 *
 * SAFETY INVARIANTS (I1–I10, see Ravnsight docs §10.1). The short version:
 * never write persistent state, apply only to a cryptographically proven
 * admin session, and when in ANY doubt: fail open — serve the site exactly
 * as normal. A visitor must never be able to tell this file exists.
 *
 * @package Ravnsight\Isolation
 */

defined( 'ABSPATH' ) || exit;

// ---------------------------------------------------------------------------
// I4 kill-switches — evaluated before anything else, no dependencies.
// ---------------------------------------------------------------------------

// (b) wp-config constant.
if ( defined( 'RAVNSIGHT_DISABLE_ISOLATION' ) && RAVNSIGHT_DISABLE_ISOLATION ) {
	return;
}

// (a) URL switch — handled before WP loads plugins, expires the cookie so the
// NEXT request is clean too. Deliberately unauthenticated: turning isolation
// OFF only ever returns the site to normal behaviour.
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- kill-switch must work with zero prerequisites.
if ( isset( $_GET['ravnsight_isolation'] ) && 'off' === $_GET['ravnsight_isolation'] ) {
	if ( isset( $_COOKIE['ravnsight_isolation'] ) ) {
		setcookie( 'ravnsight_isolation', '', time() - HOUR_IN_SECONDS, '/', '', is_ssl(), true );
		unset( $_COOKIE['ravnsight_isolation'] );

		// I8 best-effort: log the end even if the main plugin is broken.
		global $wpdb;
		if ( isset( $wpdb ) ) {
			$ravnsight_iso_table = $wpdb->prefix . 'ravndet_signals';
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- standalone loader, main plugin may be absent (I9).
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $ravnsight_iso_table ) ) === $ravnsight_iso_table ) {
				$wpdb->query( $wpdb->prepare( "INSERT INTO %i (type, fingerprint, severity, component_type, component_id, message, context, count, first_seen, last_seen) VALUES ('isolation.session_ended', %s, 'info', 'plugin', 'ravnsight-isolation', 'Isolation session ended manually (kill-switch).', %s, 1, %d, %d) ON DUPLICATE KEY UPDATE count = count + 1, last_seen = %d", $ravnsight_iso_table, substr( hash( 'sha256', 'iso-ended-' . gmdate( 'Y-m-d' ) ), 0, 40 ), '{"ended_reason":"manual"}', time(), time(), time() ) );
			}
			// phpcs:enable
		}
	}

	return;
}
// (c) is deleting this file.

// ---------------------------------------------------------------------------
// I7 context guard — never in cron, CLI, REST or XML-RPC. (admin-ajax from a
// foreign user fails the token check below; admin-ajax from the session user
// is allowed on purpose: the admin's OWN test requests go through it.)
// ---------------------------------------------------------------------------
if ( ( defined( 'DOING_CRON' ) && DOING_CRON ) || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
	return;
}
if ( isset( $_SERVER['REQUEST_URI'] ) && false !== strpos( (string) $_SERVER['REQUEST_URI'], '/wp-cron.php' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- string probe only.
	return;
}

// ---------------------------------------------------------------------------
// Token validation (I2/I3). Cookie format:
//   user_id|expires|manifest_b64|logged_in_hash|hmac
// hmac = HMAC-SHA256(secret, user_id|expires|manifest_b64|logged_in_hash)
// - secret: random per site, stored in the ravnsight_isolation_secret option.
// - logged_in_hash: sha256 of the WP logged-in cookie VALUE at issuance.
//   Logout clears/rotates that cookie => hash mismatch => session dead (I3).
//   A stolen isolation cookie without the admin's auth cookie is useless.
// Full capability re-check happens at init once auth is loaded; on failure
// the session is ended for good. Fail open at every branch.
// ---------------------------------------------------------------------------

if ( ! function_exists( 'ravnsight_isolation_boot' ) ) {
	/**
	 * Validate the session cookie and return the manifest, or null.
	 *
	 * @return array{plugins: array<int, string>, user_id: int, expires: int}|null
	 */
	function ravnsight_isolation_boot() {
		if ( empty( $_COOKIE['ravnsight_isolation'] ) ) {
			return null;
		}

		$raw   = sanitize_text_field( wp_unslash( $_COOKIE['ravnsight_isolation'] ) ); // token is base64/hex + '|'; sanitize leaves it intact and it is HMAC-verified below.
		$parts = explode( '|', $raw );
		if ( 5 !== count( $parts ) ) {
			return null;
		}
		list( $user_id, $expires, $manifest_b64, $logged_in_hash, $mac ) = $parts;

		// I3: hard expiry.
		if ( ! ctype_digit( $expires ) || (int) $expires < time() ) {
			return null;
		}

		$secret = get_option( 'ravnsight_isolation_secret' );
		if ( ! is_string( $secret ) || strlen( $secret ) < 32 ) {
			return null;
		}

		$payload  = $user_id . '|' . $expires . '|' . $manifest_b64 . '|' . $logged_in_hash;
		$expected = hash_hmac( 'sha256', $payload, $secret );
		if ( ! hash_equals( $expected, (string) $mac ) ) {
			return null;
		}

		// I2/I3: the request must carry the SAME logged-in cookie the session
		// was issued to. Auth functions are not loaded yet at mu-plugin time,
		// so the binding is cryptographic: hash of the cookie value.
		$current_hash = '';
		foreach ( $_COOKIE as $name => $value ) {
			if ( 0 === strpos( (string) $name, 'wordpress_logged_in_' ) ) {
				$current_hash = hash( 'sha256', (string) $value );
				break;
			}
		}
		if ( '' === $current_hash || ! hash_equals( (string) $logged_in_hash, $current_hash ) ) {
			return null;
		}

		$manifest = json_decode( base64_decode( (string) $manifest_b64 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- transport encoding of our own signed payload.
		if ( ! is_array( $manifest ) || ! isset( $manifest['plugins'] ) || ! is_array( $manifest['plugins'] ) ) {
			return null; // A theme-only session carries an EMPTY plugins array — that is valid.
		}

		$plugins = array();
		foreach ( $manifest['plugins'] as $basename ) {
			if ( is_string( $basename ) && '' !== $basename && false === strpos( $basename, '..' ) ) {
				$plugins[] = $basename;
			}
		}

		// Optional theme override (default-theme test). Fail open unless the
		// theme actually exists on disk RIGHT NOW.
		$theme = '';
		if ( isset( $manifest['theme'] ) && is_string( $manifest['theme'] ) && '' !== $manifest['theme'] && false === strpos( $manifest['theme'], '..' ) && false === strpos( $manifest['theme'], '/' ) ) {
			// Respect a custom registered theme root instead of assuming wp-content/themes.
			$theme_root = function_exists( 'get_theme_root' ) ? get_theme_root( $manifest['theme'] ) : WP_CONTENT_DIR . '/themes';
			if ( is_dir( $theme_root . '/' . $manifest['theme'] ) ) {
				$theme = $manifest['theme'];
			}
		}

		if ( array() === $plugins && '' === $theme ) {
			return null;
		}

		return array(
			'plugins' => $plugins,
			'theme'   => $theme,
			'user_id' => (int) $user_id,
			'expires' => (int) $expires,
			'scope'   => isset( $manifest['scope'] ) && is_string( $manifest['scope'] ) && 0 === strpos( $manifest['scope'], '/' ) ? $manifest['scope'] : '',
			'fp'      => isset( $manifest['fp'] ) && is_string( $manifest['fp'] ) ? preg_replace( '/[^a-f0-9]/', '', $manifest['fp'] ) : '',
			'msg'     => isset( $manifest['msg'] ) && is_string( $manifest['msg'] ) ? $manifest['msg'] : '',
			'c'       => isset( $manifest['c'] ) && is_numeric( $manifest['c'] ) ? (int) $manifest['c'] : 0,
			'ic'      => isset( $manifest['ic'] ) && is_numeric( $manifest['ic'] ) ? (int) $manifest['ic'] : 0,
			't'       => isset( $manifest['t'] ) && is_numeric( $manifest['t'] ) ? (int) $manifest['t'] : 0,
		);
	}
}

$ravnsight_isolation_session = ravnsight_isolation_boot();
if ( null === $ravnsight_isolation_session ) {
	return; // Fail open: the site behaves exactly as if this file did not exist.
}

// ---------------------------------------------------------------------------
// Session is valid for THIS request. Apply — in memory only (I1).
// ---------------------------------------------------------------------------

$GLOBALS['ravnsight_isolation_active']  = true;
$GLOBALS['ravnsight_isolation_session'] = $ravnsight_isolation_session;

// I1: filter the option READs, never the stored values.
if ( '' !== $ravnsight_isolation_session['theme'] ) {
	$ravnsight_isolation_force_theme = static function () use ( $ravnsight_isolation_session ) {
		return $ravnsight_isolation_session['theme'];
	};
	add_filter( 'pre_option_template', $ravnsight_isolation_force_theme, PHP_INT_MAX );
	add_filter( 'pre_option_stylesheet', $ravnsight_isolation_force_theme, PHP_INT_MAX );
}
add_filter(
	'option_active_plugins',
	function ( $plugins ) use ( $ravnsight_isolation_session ) {
		if ( ! is_array( $plugins ) ) {
			return $plugins;
		}

		return array_values( array_diff( $plugins, $ravnsight_isolation_session['plugins'] ) );
	},
	PHP_INT_MAX
);

// I5 (DB layer): an isolated request must not persist state that real
// visitors later read. Transients, the cron array and autoloaded options
// regenerated WITHOUT the disabled plugin's filters would poison the site.
add_filter(
	'pre_update_option',
	function ( $value, $option, $old_value ) {
		if ( 'cron' === $option || 0 === strpos( $option, '_transient_' ) || 0 === strpos( $option, '_site_transient_' ) ) {
			return $old_value; // Returning the old value makes update_option a no-op.
		}
		// Our own session bookkeeping may pass; everything autoloaded is blocked.
		if ( 0 === strpos( $option, 'ravnsight_isolation_' ) ) {
			return $value;
		}
		$alloptions = function_exists( 'wp_load_alloptions' ) ? wp_load_alloptions() : array();
		if ( isset( $alloptions[ $option ] ) ) {
			return $old_value;
		}

		return $value;
	},
	PHP_INT_MAX,
	3
);
add_filter( 'pre_option_ravnsight_isolation_blocked_writes', '__return_empty_string' ); // Reserved.

// I5 (object-cache layer): if a persistent object cache drop-in is active,
// swap in a runtime-only cache so the isolated request neither reads from
// nor writes to the shared backend. Core's class is loaded manually; if the
// environment cannot be verified the SESSION SHOULD NOT HAVE STARTED (the
// issuer refuses, I6) — this is the second line of defence.
if ( ! defined( 'WP_CACHE_KEY_SALT' ) ) {
	define( 'WP_CACHE_KEY_SALT', 'ravniso-' . substr( hash( 'sha256', (string) $ravnsight_isolation_session['expires'] ), 0, 12 ) . '-' );
}
add_action(
	'muplugins_loaded',
	function () {
		if ( ! wp_using_ext_object_cache() ) {
			return; // Runtime cache is already per-request.
		}
		$core_class = ABSPATH . WPINC . '/class-wp-object-cache.php';
		if ( ! class_exists( 'WP_Object_Cache', false ) && file_exists( $core_class ) ) {
			require_once $core_class;
		}
		if ( class_exists( 'WP_Object_Cache' ) && ( new ReflectionClass( 'WP_Object_Cache' ) )->getFileName() === $core_class ) {
			$GLOBALS['wp_object_cache'] = new WP_Object_Cache();
			wp_cache_add_global_groups( array( 'users', 'userlogins', 'usermeta', 'user_meta', 'site-transient', 'site-options', 'blog-lookup', 'blog-details', 'networks', 'sites' ) );
		}
	},
	-PHP_INT_MAX
);

// I6: never let any cache layer store an isolated response.
if ( ! defined( 'DONOTCACHEPAGE' ) ) {
	define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- external cache-plugin contract constant; its name is fixed by WP cache plugins, not ours.
}
if ( ! defined( 'DONOTCACHEOBJECT' ) ) {
	define( 'DONOTCACHEOBJECT', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- external cache-plugin contract constant; its name is fixed by WP cache plugins, not ours.
}
if ( ! defined( 'DONOTCACHEDB' ) ) {
	define( 'DONOTCACHEDB', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- external cache-plugin contract constant; its name is fixed by WP cache plugins, not ours.
}
if ( ! defined( 'LSCACHE_NO_CACHE' ) ) {
	define( 'LSCACHE_NO_CACHE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- external cache-plugin contract constant; its name is fixed by WP cache plugins, not ours.
}
add_filter(
	'wp_headers',
	function ( $headers ) {
		$headers['Cache-Control']       = 'private, no-store, max-age=0';
		$headers['X-LiteSpeed-Cache-Control'] = 'no-cache';
		$headers['X-Ravnsight-Isolation']     = 'active';

		return $headers;
	},
	PHP_INT_MAX
);

// I2 second gate: once auth is loaded, the current user must BE the session
// user and hold manage_options. Anything else ends the session permanently.
add_action(
	'init',
	function () use ( $ravnsight_isolation_session ) {
		$user = wp_get_current_user();
		if ( (int) $user->ID !== $ravnsight_isolation_session['user_id'] || ! user_can( $user, 'manage_options' ) ) {
			setcookie( 'ravnsight_isolation', '', time() - HOUR_IN_SECONDS, '/', '', is_ssl(), true );
			$GLOBALS['ravnsight_isolation_active'] = false;
			// The plugin filter already ran this request — send the browser to
			// a clean request rather than serving a half-state page.
			if ( ! ( defined( 'DOING_AJAX' ) && DOING_AJAX ) && ! headers_sent() ) {
				$req    = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '/';
				$target = home_url( add_query_arg( 'ravnsight_isolation', 'off', $req ) );
				if ( function_exists( 'wp_safe_redirect' ) ) {
					wp_safe_redirect( $target );
				} else {
					header( 'Location: ' . wp_sanitize_redirect( $target ) );
				}
				exit;
			}
		}
	},
	0
);

// The always-visible banner (front + admin) for the session user.
add_action(
	'wp_footer',
	'ravnsight_isolation_banner',
	PHP_INT_MAX
);
add_action(
	'admin_footer',
	'ravnsight_isolation_banner',
	PHP_INT_MAX
);
if ( ! function_exists( 'ravnsight_isolation_banner' ) ) {
	/**
	 * Fixed banner: what is disabled, time left, end/confirm actions.
	 */
	function ravnsight_isolation_banner() {
		if ( empty( $GLOBALS['ravnsight_isolation_active'] ) ) {
			return;
		}
		$session = $GLOBALS['ravnsight_isolation_session'];
		$minutes = max( 1, (int) ceil( ( $session['expires'] - time() ) / 60 ) );
		$names   = array_map(
			static function ( $basename ) {
				return esc_html( strtok( (string) $basename, '/' ) );
			},
			$session['plugins']
		);
		if ( '' !== $session['theme'] ) {
			/* translators: %s: theme slug. */
			$names[] = esc_html( sprintf( __( 'theme → %s', 'ravnsight-detective' ), $session['theme'] ) );
		}
		if ( array() === $names ) {
			$names[] = esc_html__( 'nothing', 'ravnsight-detective' );
		}
		$off_url = add_query_arg( 'ravnsight_isolation', 'off' );

		// SELF-VERIFICATION: has the exact error under test occurred again
		// since the session started? The error handler keeps recording during
		// isolation, so the signals table is the judge — not the user's eyes.
		$verdict = null; // null = unknown, true = clean in THIS session, false = occurred inside the isolated session.
		$recurred_ago = 0;
		$visitor_hits = 0;
		if ( '' !== $session['fp'] && $session['t'] > 0 ) {
			global $wpdb;
			$ravnsight_iso_table = $wpdb->prefix . 'ravndet_signals';
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- standalone loader (I9), read-only.
			$sig_row = $wpdb->get_row( $wpdb->prepare( 'SELECT last_seen, count, iso_count FROM %i WHERE fingerprint = %s', $ravnsight_iso_table, $session['fp'] ) );
			// phpcs:enable
			if ( null !== $sig_row ) {
				// ONLY occurrences inside isolated requests can acquit the
				// suspect: the plugin is still ACTIVE for every other
				// visitor, so their hits prove nothing against it — quite
				// the opposite. Count comparison is exact (1 s timestamps
				// missed same-second recurrences).
				$iso_hits     = (int) $sig_row->iso_count - (int) $session['ic'];
				$verdict      = $iso_hits <= 0;
				$visitor_hits = max( 0, ( (int) $sig_row->count - $session['c'] ) - max( 0, $iso_hits ) );
				$recurred_ago = (int) floor( ( time() - (int) $sig_row->last_seen ) / 60 );
			}
		}

		echo '<div style="position:fixed;left:0;right:0;bottom:0;z-index:2147483647;background:#132240;color:#fff;font:13px/1.5 -apple-system,sans-serif;padding:12px 18px;display:flex;flex-direction:column;gap:6px">';

		echo '<div style="display:flex;gap:14px;align-items:center;flex-wrap:wrap">';
		echo '<strong>' . esc_html__( 'Isolation test active', 'ravnsight-detective' ) . '</strong>';
		/* translators: 1: plugin list, 2: minutes left. */
		echo '<span>' . sprintf( esc_html__( '%1$s is disabled for YOUR session only · %2$d min left · visitors see the site as normal', 'ravnsight-detective' ), '<code style="color:#9fd3a8">' . implode( ', ', $names ) . '</code>', (int) $minutes ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput -- names escaped above.
		echo '<a href="' . esc_url( $off_url ) . '" style="color:#ffd479;text-decoration:underline;margin-left:auto">' . esc_html__( 'End test', 'ravnsight-detective' ) . '</a>';
		echo '</div>';

		echo '<div style="display:flex;gap:14px;align-items:center;flex-wrap:wrap">';
		if ( '' !== $session['msg'] ) {
			echo '<span style="opacity:.75">' . esc_html__( 'Testing:', 'ravnsight-detective' ) . '</span> <code style="color:#f2b8bd;max-width:520px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;display:inline-block;vertical-align:bottom">' . esc_html( $session['msg'] ) . '</code>';
		}
		if ( ! empty( $session['scope'] ) ) {
			echo '<a href="' . esc_url( home_url( (string) $session['scope'] ) ) . '" style="color:#7fb8ff;text-decoration:underline">' . esc_html__( 'Open the page where it happened', 'ravnsight-detective' ) . '</a>';
		} elseif ( is_admin() ) {
			echo '<a href="' . esc_url( home_url( '/' ) ) . '" style="color:#7fb8ff;text-decoration:underline">' . esc_html__( 'Open the site in this session', 'ravnsight-detective' ) . '</a>';
		}
		if ( true === $verdict ) {
			echo '<span style="color:#9fd3a8;font-weight:600">✓ ' . esc_html__( 'Not occurred in YOUR isolated session', 'ravnsight-detective' ) . '</span>';
			if ( $visitor_hits > 0 ) {
				/* translators: %d: number of occurrences from other visitors. */
				echo '<span style="color:#9fd3a8">' . sprintf( esc_html__( '— while it hit OTHER visitors %d times (the suspect is still active for them). Strong evidence.', 'ravnsight-detective' ), (int) $visitor_hits ) . '</span>';
			}
			if ( class_exists( 'Ravnsight\\Detective\\Isolation\\Session' ) ) {
				echo '<a href="' . esc_url( \Ravnsight\Detective\Isolation\Session::confirm_url() ) . '" style="color:#9fd3a8;text-decoration:underline;font-weight:600">' . esc_html__( 'Confirm the culprit', 'ravnsight-detective' ) . '</a>';
			}
		} elseif ( false === $verdict ) {
			/* translators: %d: minutes ago. */
			echo '<span style="color:#f2b8bd;font-weight:600">✗ ' . sprintf( esc_html__( 'The error occurred INSIDE your isolated session %d min ago — this plugin is probably NOT the culprit. End the test and try the next suspect.', 'ravnsight-detective' ), (int) $recurred_ago ) . '</span>';
		} else {
			// Session without a specific error attached (started from the
			// plugin picker): the banner cannot judge — the live log can.
			echo '<span style="opacity:.75">' . esc_html__( 'Browse the pages that usually misbehave. Everything the site records during this test shows up in the live log within seconds.', 'ravnsight-detective' ) . '</span>';
			echo '<a href="' . esc_url( admin_url( 'admin.php?page=ravnsight-detective-isolation' ) ) . '" style="color:#7fb8ff;text-decoration:underline">' . esc_html__( 'Open the live log', 'ravnsight-detective' ) . '</a>';
		}
		echo '</div>';

		// Third row: what THIS page recorded inside your session — instant feedback
		// on the page you are reproducing on, without opening the live log.
		$ravnsight_page_errors = array();
		if ( class_exists( 'Ravnsight\\Detective\\Core\\SignalStore' ) ) {
			foreach ( \Ravnsight\Detective\Core\SignalStore::current_request() as $ravnsight_cr ) {
				if ( 0 === strpos( (string) $ravnsight_cr['type'], 'error.' ) ) {
					$ravnsight_page_errors[] = $ravnsight_cr;
				}
			}
		}
		// DB errors are only stored at shutdown (after this banner), so read them live.
		if ( isset( $GLOBALS['EZSQL_ERROR'] ) && is_array( $GLOBALS['EZSQL_ERROR'] ) ) {
			foreach ( array_slice( $GLOBALS['EZSQL_ERROR'], 0, 5 ) as $ravnsight_db ) {
				$ravnsight_page_errors[] = array( 'message' => (string) ( $ravnsight_db['error_str'] ?? 'Database error' ), 'component' => '' );
			}
		}
		echo '<div style="display:flex;gap:10px;align-items:flex-start;flex-wrap:wrap;border-top:1px solid rgba(255,255,255,.12);padding-top:8px">';
		if ( array() === $ravnsight_page_errors ) {
			echo '<span style="color:#9fd3a8">✓ ' . esc_html__( 'No errors on THIS page in your session.', 'ravnsight-detective' ) . '</span>';
		} else {
			echo '<strong style="color:#f2b8bd">' . esc_html__( 'On this page, in your session:', 'ravnsight-detective' ) . '</strong>';
			echo '<span style="display:flex;flex-direction:column;gap:2px">';
			foreach ( array_slice( $ravnsight_page_errors, 0, 6 ) as $ravnsight_pe ) {
				$ravnsight_lbl = esc_html( trim( strtok( (string) $ravnsight_pe['message'], "\n" ) ) );
				$ravnsight_cmp = '' !== (string) $ravnsight_pe['component'] ? ' <code style="color:#f2b8bd">' . esc_html( (string) $ravnsight_pe['component'] ) . '</code>' : '';
				echo '<span style="color:#ffd7da">• ' . $ravnsight_lbl . $ravnsight_cmp . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput -- parts escaped above.
			}
			echo '</span>';
		}
		echo '</div>';

		echo '</div>';
	}
}
