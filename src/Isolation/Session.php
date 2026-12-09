<?php
/**
 * Isolation session lifecycle: issue the signed cookie, install/remove the
 * standalone mu-loader, end sessions, and turn a confirmed test into a
 * CONFIRMED outcome. The mu-loader enforces at request time; this class
 * only ever runs in wp-admin for a manage_options user.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Isolation;

use Ravnsight\Detective\Core\SignalStore;

defined( 'ABSPATH' ) || exit;

final class Session {

	const TTL = 60 * MINUTE_IN_SECONDS; // I3 hard expiry.

	const COOKIE = 'ravnsight_isolation';

	/**
	 * Hook admin actions.
	 */
	/**
	 * Who may start or steer an isolation session. The invariant is unchanged: a
	 * logged-in user with manage_options (deliberately NOT the filterable plugin
	 * capability, which must never be able to lower this). On a multisite network the
	 * loader is a file shared by every site, so it also takes network rights there.
	 *
	 * @return bool
	 */
	public static function user_may() {
		return current_user_can( 'manage_options' ) && ( ! is_multisite() || current_user_can( 'manage_network_options' ) );
	}

	public function __construct() {
		add_action( 'admin_post_ravndet_isolation_start', array( $this, 'start' ) );
		add_action( 'admin_post_ravndet_isolation_loader', array( $this, 'loader_action' ) );
		add_action( 'admin_post_ravndet_isolation_confirm', array( $this, 'confirm' ) );
		add_action( 'admin_post_ravndet_isolation_safe_mode', array( $this, 'safe_mode' ) );
		add_action( 'admin_post_ravndet_isolation_default_theme', array( $this, 'default_theme' ) );
		add_action( 'admin_post_ravndet_isolation_bisect', array( $this, 'bisect' ) );
		add_action( 'admin_menu', array( $this, 'register_menu' ), 25 );
	}

	/**
	 * Record one isolated front-end pageview for the current session.
	 */
	public static function count_pageview() {
		if ( empty( $GLOBALS['ravnsight_isolation_session'] ) ) {
			return;
		}
		$t = (int) ( $GLOBALS['ravnsight_isolation_session']['t'] ?? 0 );
		if ( $t <= 0 ) {
			return;
		}
		$pv = (array) get_option( 'ravnsight_isolation_pageviews', array() );
		if ( (int) ( $pv['t'] ?? 0 ) !== $t ) {
			$pv = array( 't' => $t, 'n' => 0 );
		}
		$pv['n'] = (int) $pv['n'] + 1;
		update_option( 'ravnsight_isolation_pageviews', $pv, false );
	}

	/**
	 * Isolation lab submenu (Pro only).
	 */
	public function register_menu() {
		add_submenu_page(
			'ravnsight-detective',
			__( 'Testing tools', 'ravnsight-detective' ),
			__( 'Testing tools', 'ravnsight-detective' ),
			// The same people who may start a session (can()). On a network a site
			// administrator used to get the menu and the page, and no way to use it.
			is_multisite() ? 'manage_network_options' : 'manage_options',
			'ravnsight-detective-isolation',
			array( $this, 'render_page' )
		);
	}

	/**
	 * Render the isolation lab: plugin picker, live log, verdict.
	 */
	public function render_page() {
		global $wpdb;

		$iso_status  = self::loader_status();
		$iso_session = self::active() ? $GLOBALS['ravnsight_isolation_session'] : null;
		$iso_warnings = self::cache_warnings();

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$iso_plugins = array();
		foreach ( get_plugins() as $basename => $data ) {
			if ( is_plugin_active( $basename ) && RAVNDET_BASENAME !== $basename ) {
				$iso_plugins[ $basename ] = $data;
			}
		}

		$iso_log      = array();
		$iso_verdict  = null;
		$iso_in_yours = 0;
		if ( null !== $iso_session ) {
			$table = \Ravnsight\Detective\Core\Migrator::table( 'signals' );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, admin-only read.

			// Baseline: snapshot every signal's count the FIRST time the lab is
			// opened for this session (before the owner reproduces). The live log
			// then shows occurrences SINCE THE TEST STARTED — a delta — instead of
			// each signal's all-time total, which otherwise reads as if hundreds of
			// hits happened during the test. Display only; the verdict below is
			// unaffected. Rebuilt when the session's start time (t) changes.
			$baseline = (array) get_option( 'ravndet_iso_baseline', array() );
			if ( (int) ( $baseline['t'] ?? 0 ) !== (int) $iso_session['t'] ) {
				$counts = array();
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT fingerprint, count, iso_count FROM %i', $table ) ) as $brow ) {
					$counts[ (string) $brow->fingerprint ] = array( 'c' => (int) $brow->count, 'ic' => (int) $brow->iso_count );
				}
				$baseline = array( 't' => (int) $iso_session['t'], 'counts' => $counts );
				update_option( 'ravndet_iso_baseline', $baseline, false );
			}
			$baseline_counts = (array) ( $baseline['counts'] ?? array() );

			$iso_log      = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE last_seen >= %d ORDER BY last_seen DESC LIMIT 50', $table, (int) $iso_session['t'] ) );
			$iso_in_yours = 0; // error occurrences inside YOUR isolated session since the test started
			foreach ( $iso_log as $lrow ) {
				$base_c  = (int) ( $baseline_counts[ (string) $lrow->fingerprint ]['c'] ?? 0 );
				$base_ic = (int) ( $baseline_counts[ (string) $lrow->fingerprint ]['ic'] ?? 0 );
				// Show occurrences since the test started, not the all-time total,
				// and — crucially — how many happened INSIDE your isolated session
				// (the only ones that judge the test; other visitors still run the
				// disabled plugins, so their hits appear here but do not count).
				$lrow->count     = max( 1, (int) $lrow->count - $base_c );
				$lrow->iso_delta = max( 0, (int) $lrow->iso_count - $base_ic );
				if ( $lrow->iso_delta > 0 && 0 === strpos( (string) $lrow->type, 'error.' ) ) {
					$iso_in_yours += (int) $lrow->iso_delta;
				}
			}

			if ( '' !== ( $iso_session['fp'] ?? '' ) ) {
				$sig = $wpdb->get_row( $wpdb->prepare( 'SELECT count, iso_count FROM %i WHERE fingerprint = %s', $table, $iso_session['fp'] ) );
				if ( null !== $sig ) {
					// Only occurrences INSIDE isolated requests judge the
					// suspect — every other visitor still runs it.
					$iso_verdict = (int) $sig->iso_count <= (int) ( $iso_session['ic'] ?? 0 );
				}
			}
			// phpcs:enable
		} else {
			// No active session — drop any stale baseline + pageview counter.
			delete_option( 'ravndet_iso_baseline' );
			delete_option( 'ravnsight_isolation_pageviews' );
		}

		$pv            = (array) get_option( 'ravnsight_isolation_pageviews', array() );
		$iso_pageviews = ( null !== $iso_session && (int) ( $pv['t'] ?? 0 ) === (int) $iso_session['t'] ) ? (int) $pv['n'] : 0;

		$iso_bisect = (array) get_option( 'ravndet_bisect', array() );
		$iso_probes = (array) get_option( 'ravndet_probe_results', array() );
		$iso_cron_run = (array) get_option( 'ravndet_cron_testrun', array() );
		// Count due events straight from the schedule (timestamp in the past),
		// the SAME source CronDetective uses for stall detection. wp_get_ready_cron_jobs()
		// is emptied the moment wp-cron spawns on a page load, so it would disagree
		// with the "cron stalled" signal and read 0 when jobs are in fact overdue.
		$iso_cron_due = 0;
		$iso_cron_now = time();
		foreach ( (array) _get_cron_array() as $iso_ts => $iso_hooks ) {
			if ( (int) $iso_ts > $iso_cron_now ) {
				break; // Sorted ascending: the rest are in the future.
			}
			foreach ( $iso_hooks as $iso_events ) {
				$iso_cron_due += count( (array) $iso_events );
			}
		}

		require RAVNDET_PATH . 'templates/admin-isolation.php';
	}

	/**
	 * Where the mu-loader lives when installed.
	 *
	 * @return string
	 */
	public static function loader_path() {
		return trailingslashit( WPMU_PLUGIN_DIR ) . 'ravnsight-isolation.php';
	}

	/**
	 * Loader status: installed | missing | foreign.
	 *
	 * @return string
	 */
	public static function loader_status() {
		$path = self::loader_path();
		if ( ! file_exists( $path ) ) {
			return 'missing';
		}
		$head = (string) file_get_contents( $path, false, null, 0, 400 ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- local read of our own drop-in.

		return false !== strpos( $head, 'Ravnsight Isolation Loader' ) ? 'installed' : 'foreign';
	}

	/**
	 * Whether an isolation session is active on THIS request.
	 *
	 * @return bool
	 */
	public static function active() {
		return ! empty( $GLOBALS['ravnsight_isolation_active'] );
	}

	/**
	 * Cache layers we cannot fully verify (I6) — shown as an explicit
	 * warning before a session starts.
	 *
	 * @return array<int, string>
	 */
	public static function cache_warnings() {
		$warnings = array();
		if ( wp_using_ext_object_cache() ) {
			$warnings[] = __( 'A persistent object cache is active. Isolated requests switch to an in-memory cache, but verify the first few page loads look sane.', 'ravnsight-detective' );
		}
		foreach ( array( 'wp-rocket/wp-rocket.php' => 'WP Rocket', 'litespeed-cache/litespeed-cache.php' => 'LiteSpeed Cache', 'w3-total-cache/w3-total-cache.php' => 'W3 Total Cache', 'wp-super-cache/wp-cache.php' => 'WP Super Cache' ) as $basename => $name ) {
			if ( is_plugin_active( $basename ) ) {
				/* translators: %s: cache plugin name. */
				$warnings[] = sprintf( __( '%s is active. Isolated responses carry no-store headers and bypass constants, but a CDN in front of the site may still need a cache rule for logged-in users.', 'ravnsight-detective' ), $name );
			}
		}

		return $warnings;
	}

	/**
	 * Install or remove the mu-loader (PRG, refuses foreign files).
	 */
	public function loader_action() {
		check_admin_referer( 'ravndet_admin' );
		if ( ! \Ravnsight\Detective\Isolation\Session::user_may() ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'ravnsight-detective' ) );
		}

		$action = isset( $_POST['loader_action'] ) ? sanitize_key( wp_unslash( $_POST['loader_action'] ) ) : '';
		$status = self::loader_status();
		$notice = 'iso_saved';

		if ( 'install' === $action && 'foreign' !== $status ) {
			if ( ! is_dir( WPMU_PLUGIN_DIR ) ) {
				wp_mkdir_p( WPMU_PLUGIN_DIR );
			}
			$source = RAVNDET_PATH . 'mu-loader/ravnsight-isolation.php';
			$ok     = file_exists( $source ) && copy( $source, self::loader_path() ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- deliberate direct copy, same pattern as the fatal drop-in.
			$notice = $ok ? 'iso_installed' : 'iso_failed';
			if ( $ok && ! get_option( 'ravnsight_isolation_secret' ) ) {
				update_option( 'ravnsight_isolation_secret', wp_generate_password( 64, false ), false );
			}
		} elseif ( 'remove' === $action && 'installed' === $status ) {
			unlink( self::loader_path() ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- removing our own file is kill-switch (c).
			$notice = 'iso_removed';
		} elseif ( 'foreign' === $status ) {
			$notice = 'iso_foreign';
		}

		wp_safe_redirect( add_query_arg( 'ravndet_notice', $notice, ravndet_url( 'settings' ) ) );
		exit;
	}

	/**
	 * Start a session for one or more plugin slugs (PRG). Fail closed on
	 * every precondition — a session that cannot be made safe is refused.
	 */
	public function start() {
		check_admin_referer( 'ravndet_admin' );
		if ( ! \Ravnsight\Detective\Isolation\Session::user_may() ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'ravnsight-detective' ) );
		}

		if ( 'installed' !== self::loader_status() ) {
			wp_safe_redirect( add_query_arg( 'ravndet_notice', 'iso_no_loader', ravndet_url( 'settings' ) ) );
			exit;
		}

		$slug = isset( $_POST['plugin_slug'] ) ? sanitize_key( wp_unslash( $_POST['plugin_slug'] ) ) : '';
		$basename = self::basename_for_slug( $slug );
		if ( null === $basename || RAVNDET_BASENAME === $basename ) {
			wp_safe_redirect( add_query_arg( 'ravndet_notice', 'iso_bad_plugin', ravndet_url( 'timeline' ) ) );
			exit;
		}

		$secret = get_option( 'ravnsight_isolation_secret' );
		if ( ! is_string( $secret ) || strlen( $secret ) < 32 ) {
			$secret = wp_generate_password( 64, false );
			update_option( 'ravnsight_isolation_secret', $secret, false );
		}

		$logged_in_hash = '';
		foreach ( $_COOKIE as $name => $value ) {
			if ( 0 === strpos( (string) $name, 'wordpress_logged_in_' ) ) {
				$logged_in_hash = hash( 'sha256', (string) $value ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- hashed immediately, never stored raw.
				break;
			}
		}
		if ( '' === $logged_in_hash ) {
			wp_safe_redirect( add_query_arg( 'ravndet_notice', 'iso_failed', ravndet_url( 'timeline' ) ) );
			exit;
		}

		// The signal under test: its fingerprint lets the banner SELF-VERIFY
		// ("has this exact error occurred again since the test started?"),
		// its message tells the user what they are looking for, and its
		// scope is the reproduction URL.
		$signal_id   = isset( $_POST['signal_id'] ) ? absint( wp_unslash( $_POST['signal_id'] ) ) : 0;
		$fingerprint = '';
		$excerpt     = '';
		$scope       = '';
		$baseline     = 0;
		$iso_baseline = 0;
		if ( $signal_id > 0 ) {
			global $wpdb;
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
			$signal_row = $wpdb->get_row( $wpdb->prepare( 'SELECT fingerprint, message, scope, scope_local, count, iso_count FROM %i WHERE id = %d', \Ravnsight\Detective\Core\Migrator::table( 'signals' ), $signal_id ) );
			// phpcs:enable
			if ( null !== $signal_row ) {
				$fingerprint = (string) $signal_row->fingerprint;
				$excerpt     = mb_substr( strtok( (string) $signal_row->message, "\n" ), 0, 110 );
				$scope       = '' !== (string) $signal_row->scope_local ? (string) $signal_row->scope_local : (string) $signal_row->scope;
				$baseline    = (int) $signal_row->count;
				$iso_baseline = (int) $signal_row->iso_count;
			}
		}
		if ( '' !== $scope && ( 0 !== strpos( $scope, '/' ) || 0 === strpos( $scope, '//' ) ) ) {
			$scope = '';
		}
		$scope = str_replace( '[redacted]', '', $scope ); // Redacted query VALUES are useless in a URL; keep the path and keys.

		$expires  = time() + self::TTL;
		$manifest = base64_encode( (string) wp_json_encode( array(
			'plugins' => array( $basename ),
			'scope'   => $scope,
			'fp'      => $fingerprint,
			'msg'     => $excerpt,
			'c'       => $baseline,
			'ic'      => $iso_baseline,
			't'       => time(),
		) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- transport encoding inside our signed cookie.
		$payload  = get_current_user_id() . '|' . $expires . '|' . $manifest . '|' . $logged_in_hash;
		$cookie   = $payload . '|' . hash_hmac( 'sha256', $payload, $secret );

		setcookie( self::COOKIE, $cookie, $expires, '/', '', is_ssl(), true );

		SignalStore::record(
			'isolation.session_started',
			'info',
			sprintf( 'Isolation test started: %s disabled for one admin session (60 min).', $slug ),
			array(
				'type' => 'plugin',
				'id'   => $slug,
			),
			array( 'ttl_minutes' => (int) ( self::TTL / 60 ) )
		);

		// Land the admin where the error actually happened, so "reproduce
		// the problem" is one click, not a guessing game. From the lab page,
		// stay in the lab — its live log is the workflow there.
		if ( isset( $_POST['redirect_here'] ) ) {
			wp_safe_redirect( ravndet_url( 'isolation' ) );
			exit;
		}
		wp_safe_redirect( '' !== $scope ? home_url( $scope ) : home_url( '/' ) );
		exit;
	}

	/**
	 * "The error is gone" — the isolation test confirmed the culprit. Marks
	 * the plugin's unresolved error signals resolved with the isolation
	 * flag; Pro sync upgrades the platform investigation to CONFIRMED.
	 */
	public function confirm() {
		check_admin_referer( 'ravndet_isolation_confirm' );
		if ( ! \Ravnsight\Detective\Isolation\Session::user_may() || ! self::active() ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'ravnsight-detective' ) );
		}

		global $wpdb;
		$session = $GLOBALS['ravnsight_isolation_session'];
		$slugs   = array_values( array_filter( array_map( static fn( $b ) => strtok( (string) $b, '/' ), (array) $session['plugins'] ) ) );

		// Attribution is only valid for a SINGLE-plugin isolation test. A safe-mode
		// session disables every other plugin at once, so confirming there would
		// falsely flag dozens of innocent plugins as CONFIRMED culprits and push
		// that to the platform. Require narrowing down to one plugin first.
		if ( 1 !== count( $slugs ) ) {
			wp_die( esc_html__( 'Culprit confirmation applies to a single-plugin isolation test. Narrow down to one plugin (use bisect) before confirming.', 'ravnsight-detective' ) );
		}

		$table = \Ravnsight\Detective\Core\Migrator::table( 'signals' );

		// Identification, NOT resolution: the plugin is still active in
		// reality and the error keeps hitting visitors until it is actually
		// updated/deactivated. The row is marked "culprit confirmed"; it
		// becomes Resolved only when the real fix lands (manual mark or
		// silence detection).
		foreach ( $slugs as $slug ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET culprit_confirmed = %d WHERE component_id = %s AND type LIKE %s AND resolved_detected IS NULL AND culprit_confirmed IS NULL', $table, time(), $slug, $wpdb->esc_like( 'error.' ) . '%' ) );
			// phpcs:enable
		}

		SignalStore::record(
			'isolation.session_ended',
			'info',
			sprintf( 'Isolation test CONFIRMED the culprit: %s. The error did not occur while it was disabled. It will keep affecting visitors until the plugin is actually updated or deactivated.', implode( ', ', $slugs ) ),
			array(
				'type' => 'plugin',
				'id'   => (string) $slugs[0],
			),
			array( 'ended_reason' => 'confirmed' )
		);

		setcookie( self::COOKIE, '', time() - HOUR_IN_SECONDS, '/', '', is_ssl(), true );

		wp_safe_redirect( add_query_arg( 'ravndet_notice', 'iso_confirmed', ravndet_url( 'timeline' ) ) );
		exit;
	}

	/**
	 * URL for the banner's confirm action.
	 *
	 * @return string
	 */
	public static function confirm_url() {
		return wp_nonce_url( admin_url( 'admin-post.php?action=ravndet_isolation_confirm' ), 'ravndet_isolation_confirm' );
	}

	/**
	 * Issue a session cookie for an arbitrary manifest. Shared by the
	 * single-plugin flow, safe mode, the default-theme test and bisect.
	 *
	 * @param array  $plugins Basenames to disable.
	 * @param string $theme   Theme slug to force ('' = keep).
	 * @param array  $extra   Optional scope/fp/msg/c manifest fields.
	 * @return bool
	 */
	private function issue_session( array $plugins, $theme = '', array $extra = array() ) {
		$secret = get_option( 'ravnsight_isolation_secret' );
		if ( ! is_string( $secret ) || strlen( $secret ) < 32 ) {
			$secret = wp_generate_password( 64, false );
			update_option( 'ravnsight_isolation_secret', $secret, false );
		}

		$logged_in_hash = '';
		foreach ( $_COOKIE as $name => $value ) {
			if ( 0 === strpos( (string) $name, 'wordpress_logged_in_' ) ) {
				$logged_in_hash = hash( 'sha256', (string) $value ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- hashed immediately.
				break;
			}
		}
		if ( '' === $logged_in_hash ) {
			return false;
		}

		$expires  = time() + self::TTL;
		$manifest = base64_encode( (string) wp_json_encode( array_merge( array( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- transport encoding inside our signed cookie.
			'plugins' => array_values( $plugins ),
			'theme'   => $theme,
			't'       => time(),
		), $extra ) ) );
		$payload = get_current_user_id() . '|' . $expires . '|' . $manifest . '|' . $logged_in_hash;
		setcookie( self::COOKIE, $payload . '|' . hash_hmac( 'sha256', $payload, $secret ), $expires, '/', '', is_ssl(), true );

		return true;
	}

	/**
	 * Active plugin basenames excluding the Detective family.
	 *
	 * @return array<int, string>
	 */
	private static function other_active_plugins() {
		$own = array( dirname( RAVNDET_BASENAME ), RAVNDET_SLUG, RAVNDET_SLUG . '-pro' );
		$out = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $basename ) {
			if ( ! in_array( strtok( (string) $basename, '/' ), $own, true ) ) {
				$out[] = (string) $basename;
			}
		}

		return $out;
	}

	/**
	 * The newest installed bundled default theme that is not the active one.
	 *
	 * @return string
	 */
	public static function default_theme_slug() {
		$current = (string) get_option( 'stylesheet' );
		$best    = '';
		foreach ( wp_get_themes() as $slug => $theme ) {
			if ( 0 === strpos( (string) $slug, 'twenty' ) && $slug !== $current && strcmp( $slug, $best ) > 0 ) {
				$best = (string) $slug;
			}
		}

		return $best;
	}

	/**
	 * Guarded entry for the whole-session actions (nonce, cap, loader).
	 *
	 * @return bool
	 */
	private function guard_action() {
		check_admin_referer( 'ravndet_admin' );
		if ( ! \Ravnsight\Detective\Isolation\Session::user_may() ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'ravnsight-detective' ) );
		}
		if ( 'installed' !== self::loader_status() ) {
			wp_safe_redirect( add_query_arg( 'ravndet_notice', 'iso_no_loader', ravndet_url( 'settings' ) ) );
			exit;
		}

		return true;
	}

	/**
	 * Safe mode: everything except the Detective disabled for the session.
	 */
	public function safe_mode() {
		$this->guard_action();
		$plugins = self::other_active_plugins();
		if ( array() === $plugins || ! $this->issue_session( $plugins ) ) {
			wp_safe_redirect( add_query_arg( 'ravndet_notice', 'iso_failed', ravndet_url( 'isolation' ) ) );
			exit;
		}
		SignalStore::record( 'isolation.session_started', 'info', sprintf( 'Safe mode session: %d plugins disabled for one admin session.', count( $plugins ) ), array( 'type' => 'plugin', 'id' => 'safe-mode' ), array( 'ttl_minutes' => (int) ( self::TTL / 60 ) ) );
		wp_safe_redirect( home_url( '/' ) );
		exit;
	}

	/**
	 * Default-theme test: force a bundled theme for the session only.
	 */
	public function default_theme() {
		$this->guard_action();
		$slug = self::default_theme_slug();
		if ( '' === $slug || ! $this->issue_session( array(), $slug ) ) {
			wp_safe_redirect( add_query_arg( 'ravndet_notice', 'iso_no_default_theme', ravndet_url( 'isolation' ) ) );
			exit;
		}
		SignalStore::record( 'isolation.session_started', 'info', sprintf( 'Default-theme session: rendering with %s for one admin session.', $slug ), array( 'type' => 'theme', 'id' => $slug ), array( 'ttl_minutes' => (int) ( self::TTL / 60 ) ) );
		wp_safe_redirect( home_url( '/' ) );
		exit;
	}

	/**
	 * Conflict bisect: binary-search the plugin list. State lives in an
	 * option; every answer halves the candidate set. 20 plugins = 5 steps.
	 */
	public function bisect() {
		$this->guard_action();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard_action() above already verified the nonce and capability.
		$answer = isset( $_POST['bisect'] ) ? sanitize_key( wp_unslash( $_POST['bisect'] ) ) : 'start';
		$state  = (array) get_option( 'ravndet_bisect', array() );

		if ( 'start' === $answer || empty( $state['candidates'] ) ) {
			$state = array( 'candidates' => self::other_active_plugins(), 'step' => 0 );
		} elseif ( 'gone' === $answer ) {
			// Error vanished with the tested half disabled → culprit is in it.
			$state['candidates'] = (array) $state['testing'];
		} elseif ( 'still' === $answer ) {
			// Error survived → culprit is in the half that stayed active.
			$state['candidates'] = array_values( array_diff( (array) $state['candidates'], (array) $state['testing'] ) );
		} else {
			delete_option( 'ravndet_bisect' );
			setcookie( self::COOKIE, '', time() - HOUR_IN_SECONDS, '/', '', is_ssl(), true );
			wp_safe_redirect( ravndet_url( 'isolation' ) );
			exit;
		}

		if ( 1 === count( $state['candidates'] ) ) {
			// Found. Mark the culprit exactly like a confirmed single test.
			$slug = strtok( (string) $state['candidates'][0], '/' );
			global $wpdb;
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET culprit_confirmed = %d WHERE component_id = %s AND type LIKE %s AND resolved_detected IS NULL AND culprit_confirmed IS NULL', \Ravnsight\Detective\Core\Migrator::table( 'signals' ), time(), $slug, $wpdb->esc_like( 'error.' ) . '%' ) );
			// phpcs:enable
			SignalStore::record( 'isolation.session_ended', 'info', sprintf( 'Bisect CONFIRMED the culprit in %d steps: %s.', (int) $state['step'], $slug ), array( 'type' => 'plugin', 'id' => (string) $slug ), array( 'ended_reason' => 'bisect_confirmed' ) );
			delete_option( 'ravndet_bisect' );
			setcookie( self::COOKIE, '', time() - HOUR_IN_SECONDS, '/', '', is_ssl(), true );
			wp_safe_redirect( add_query_arg( array( 'ravndet_notice' => 'iso_bisect_found', 'culprit' => rawurlencode( (string) $slug ) ), ravndet_url( 'isolation' ) ) );
			exit;
		}

		if ( array() === $state['candidates'] ) {
			delete_option( 'ravndet_bisect' );
			setcookie( self::COOKIE, '', time() - HOUR_IN_SECONDS, '/', '', is_ssl(), true );
			wp_safe_redirect( add_query_arg( 'ravndet_notice', 'iso_bisect_empty', ravndet_url( 'isolation' ) ) );
			exit;
		}

		$state['testing'] = array_slice( $state['candidates'], 0, (int) ceil( count( $state['candidates'] ) / 2 ) );
		$state['step']    = (int) ( $state['step'] ?? 0 ) + 1;
		update_option( 'ravndet_bisect', $state, false );

		if ( ! $this->issue_session( (array) $state['testing'] ) ) {
			wp_safe_redirect( add_query_arg( 'ravndet_notice', 'iso_failed', ravndet_url( 'isolation' ) ) );
			exit;
		}
		wp_safe_redirect( ravndet_url( 'isolation' ) );
		exit;
	}

	/**
	 * Resolve a plugin directory slug to its basename.
	 *
	 * @param string $slug Directory slug.
	 * @return string|null
	 */
	private static function basename_for_slug( $slug ) {
		if ( '' === $slug ) {
			return null;
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( array_keys( get_plugins() ) as $basename ) {
			if ( strtok( $basename, '/' ) === $slug ) {
				return $basename;
			}
		}

		return null;
	}
}
