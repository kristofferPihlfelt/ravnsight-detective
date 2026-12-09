<?php
/**
 * HealthDetective: environment, configuration and resource faults that are
 * broken now or about to break — the things a technician checks first but that
 * no error is emitted for. Debug output leaking to visitors, a dead object
 * cache, WP-cron that never runs, autoloaded-option bloat, missed scheduled
 * posts, an end-of-life PHP version. Cheap checks, run at most every few hours.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Modules\HealthDetective;

use Ravnsight\Detective\Core\ModuleInterface;
use Ravnsight\Detective\Core\SignalStore;

defined( 'ABSPATH' ) || exit;

final class Module implements ModuleInterface {

	/** Re-run the checks at most this often (seconds). */
	const CHECK_INTERVAL = 6 * HOUR_IN_SECONDS;

	/** Autoloaded options over this many bytes = a real memory/timeout risk. */
	const AUTOLOAD_WARN  = 900000;   // ~0.9 MB
	const AUTOLOAD_CRIT  = 3000000;  // ~3 MB

	/**
	 * PHP end-of-life dates (security support ends). Running past these means no
	 * more security fixes; within ~90 days is the time to plan the upgrade.
	 *
	 * @var array<string, string>
	 */
	const PHP_EOL = array(
		'7.4' => '2022-11-28',
		'8.0' => '2023-11-26',
		'8.1' => '2025-12-31',
		'8.2' => '2026-12-31',
		'8.3' => '2027-12-31',
		'8.4' => '2028-12-31',
	);

	public static function key() {
		return 'health_detective';
	}

	public function boot() {
		if ( wp_doing_cron() ) {
			return; // Never health-check from inside a cron run.
		}
		add_action( 'shutdown', array( $this, 'check' ), 98 );
	}

	/**
	 * Run the health checks, throttled by transient. Each check fails safe:
	 * a check that cannot determine its answer simply records nothing.
	 */
	public function check() {
		if ( ! current_user_can( 'manage_options' ) && ! wp_doing_ajax() ) {
			// Only spend the work on requests that already load the admin context
			// cheaply; a logged-in admin request is the natural carrier.
		}
		if ( ! \Ravnsight\Detective\Core\Schedule::due( 'health', self::CHECK_INTERVAL ) ) {
			return;
		}

		$this->check_debug_visible();
		$this->check_autoload_bloat();
		$this->check_missed_schedule();
		$this->check_wp_cron_disabled();
		$this->check_object_cache();
		$this->check_php_eol();
	}

	/** Errors shown to visitors in production leak paths + look broken. */
	private function check_debug_visible() {
		// Actively clear a prior signal if the condition no longer holds (a later
		// record() below reopens it when it does).
		SignalStore::resolve_type( 'config.debug_visible' );
		// One canonical definition of "errors shown to visitors" (see
		// Investigation\Environment): WP_DEBUG on AND WP_DEBUG_DISPLAY not explicitly
		// off. NOTE: WordPress ALWAYS defines WP_DEBUG_DISPLAY = true by default, so
		// the old `defined && WP_DEBUG_DISPLAY` test fired on every production site
		// (WP_DEBUG off) — a false "errors visible" critical. This is context-free,
		// so it is also correct when captured in a cron/ajax request.
		if ( ! \Ravnsight\Detective\Investigation\Environment::debug_visible_to_visitors() || $this->is_local() ) {
			return;
		}
		SignalStore::touch(
			'config.debug_visible',
			'critical',
			'PHP errors are being shown to visitors (WP_DEBUG_DISPLAY / display_errors is on in production). This leaks file paths and looks broken.',
			array( 'type' => 'core', 'id' => 'wp-config' )
		);
	}

	/** Autoloaded options are loaded on EVERY request — bloat = memory/timeout risk. */
	private function check_autoload_bloat() {
		SignalStore::resolve_type( 'db.autoload_bloat' );
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- diagnostic, throttled; the IN() list uses %s placeholders passed to $wpdb->prepare (the sniff cannot see they are valid).
		$autoload_values = array( 'yes', 'on', 'auto-on', 'auto' );
		$placeholders    = implode( ',', array_fill( 0, count( $autoload_values ), '%s' ) );
		$bytes = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(LENGTH(option_value)),0) FROM {$wpdb->options} WHERE autoload IN ($placeholders)", $autoload_values ) );
		// phpcs:enable
		if ( $bytes < self::AUTOLOAD_WARN ) {
			return;
		}
		$mb = round( $bytes / 1048576, 1 );
		SignalStore::touch(
			'db.autoload_bloat',
			$bytes >= self::AUTOLOAD_CRIT ? 'critical' : 'warning',
			sprintf( 'Autoloaded options are %s MB — loaded on every request. Bloat here slows the whole site and can hit the memory limit.', $mb ),
			array( 'type' => 'core', 'id' => 'wp_options' ),
			array( 'bytes' => $bytes )
		);
	}

	/** Future posts whose time has passed = missed schedule (cron not running). */
	private function check_missed_schedule() {
		// Actively clear a prior signal if the condition no longer holds (a later
		// record() below reopens it when it does).
		SignalStore::resolve_type( 'content.missed_schedule' );
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- diagnostic, throttled.
		$missed = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'future' AND post_date_gmt < %s",
			gmdate( 'Y-m-d H:i:s', time() - 5 * MINUTE_IN_SECONDS )
		) );
		// phpcs:enable
		if ( $missed < 1 ) {
			return;
		}
		SignalStore::touch(
			'content.missed_schedule',
			'warning',
			sprintf( '%d scheduled post(s) passed their publish time but are still "future" — a missed schedule, usually a broken WP-cron.', $missed ),
			array( 'type' => 'core', 'id' => 'wp-cron' ),
			array( 'count' => $missed )
		);
	}

	/** DISABLE_WP_CRON without a real system cron → everything scheduled stops. */
	private function check_wp_cron_disabled() {
		// Actively clear a prior signal if the condition no longer holds (a later
		// record() below reopens it when it does).
		SignalStore::resolve_type( 'config.wp_cron_broken' );
		if ( ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ) {
			return; // WP spawns cron on visits — the normal case.
		}
		$last = (int) get_option( 'ravndet_last_cron', 0 );
		// A real system cron would have run recently. If we have never seen it,
		// or not for over two hours, scheduled work is piling up.
		if ( $last > 0 && ( time() - $last ) < 2 * HOUR_IN_SECONDS ) {
			return;
		}
		SignalStore::touch(
			'config.wp_cron_broken',
			'warning',
			'DISABLE_WP_CRON is set, but no scheduled run has been seen recently — if no real system cron is configured, scheduled posts, e-mails and background jobs never run.',
			array( 'type' => 'core', 'id' => 'wp-cron' )
		);
	}

	/** An object-cache dropin whose backend is unreachable = slow + errors. */
	private function check_object_cache() {
		// Actively clear a prior signal if the condition no longer holds (a later
		// record() below reopens it when it does).
		SignalStore::resolve_type( 'config.object_cache_down' );
		if ( ! file_exists( WP_CONTENT_DIR . '/object-cache.php' ) ) {
			return; // No persistent cache configured — nothing to break.
		}
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			// Confirm a round-trip actually works.
			$probe = 'ravndet_probe_' . wp_generate_password( 6, false );
			wp_cache_set( $probe, 1, 'ravndet', 30 );
			if ( 1 === (int) wp_cache_get( $probe, 'ravndet' ) ) {
				wp_cache_delete( $probe, 'ravndet' );

				return; // Cache works.
			}
		} else {
			// The drop-in is there but WordPress is not using an external cache. That
			// is NOT proof of a dead backend: several cache plugins leave their drop-in
			// in place when the object cache is switched off in their settings. Say
			// what is seen, as information, and let the owner tell which it is.
			SignalStore::touch(
				'config.object_cache_down',
				'info',
				'An object cache drop-in (object-cache.php) is installed but not in use. If the object cache was switched off on purpose in a cache plugin this is fine; if it should be on, its backend (Redis/Memcached) is not connected.',
				array( 'type' => 'server', 'id' => 'object-cache' )
			);

			return;
		}
		SignalStore::touch(
			'config.object_cache_down',
			'warning',
			'A persistent object cache (object-cache.php) is installed but its backend is not responding — the site falls back to the database on every request, or errors.',
			array( 'type' => 'server', 'id' => 'object-cache' )
		);
	}

	/** Running an end-of-life PHP version = no more security fixes. */
	private function check_php_eol() {
		// Actively clear a prior signal if the condition no longer holds (a later
		// record() below reopens it when it does).
		SignalStore::resolve_type( 'config.php_eol' );
		$branch = implode( '.', array_slice( explode( '.', PHP_VERSION ), 0, 2 ) );
		if ( ! isset( self::PHP_EOL[ $branch ] ) ) {
			return; // Unknown/newer branch — nothing to warn about.
		}
		$eol  = strtotime( self::PHP_EOL[ $branch ] . ' 23:59:59' );
		$days = (int) floor( ( $eol - time() ) / DAY_IN_SECONDS );
		if ( $days > 90 ) {
			return; // Plenty of runway.
		}
		SignalStore::touch(
			'config.php_eol',
			$days < 0 ? 'warning' : 'info',
			$days < 0
				? sprintf( 'PHP %s reached end-of-life (%s) — it no longer gets security fixes. Ask your host to upgrade.', $branch, self::PHP_EOL[ $branch ] )
				: sprintf( 'PHP %s reaches end-of-life on %s (%d days) — plan the upgrade before security support ends.', $branch, self::PHP_EOL[ $branch ], $days ),
			array( 'type' => 'server', 'id' => 'php' )
		);
	}

	/** Local/dev environment? Then debug output is expected, not a fault. */
	private function is_local() {
		if ( function_exists( 'wp_get_environment_type' ) && in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
			return true;
		}
		$host = isset( $_SERVER['HTTP_HOST'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) ) : '';

		return '' !== $host && ( 'localhost' === $host
			|| (bool) preg_match( '/\.(test|local|localhost|ddev\.site)$/', $host )
			|| 0 === strpos( $host, '127.0.0.1' ) );
	}
}
