<?php
/**
 * Bootstraps the module registry and the admin.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Singleton entry point. Keep it thin: it wires, it does not do.
 */
final class Plugin {

	/**
	 * Singleton.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Module registry.
	 *
	 * @var ModuleRegistry
	 */
	public $modules;

	/**
	 * Get or create the instance.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Wire everything.
	 */
	private function __construct() {
		Migrator::maybe_migrate();

		$this->modules = new ModuleRegistry();
		$this->modules->register( \Ravnsight\Detective\Modules\ErrorDetective\Module::class );
		$this->modules->register( \Ravnsight\Detective\Modules\ChangeDetective\Module::class );
		$this->modules->register( \Ravnsight\Detective\Modules\PerfDetective\Module::class );
		$this->modules->register( \Ravnsight\Detective\Modules\JsDetective\Module::class );
		$this->modules->register( \Ravnsight\Detective\Modules\MailDetective\Module::class );
		$this->modules->register( \Ravnsight\Detective\Modules\WooDetective\Module::class );
		$this->modules->register( \Ravnsight\Detective\Modules\CronDetective\Module::class );
		$this->modules->register( \Ravnsight\Detective\Modules\HealthDetective\Module::class );
		$this->modules->register( \Ravnsight\Detective\Modules\HttpDetective\Module::class );
		$this->modules->register( \Ravnsight\Detective\Modules\DatabaseDetective\Module::class );
		$this->modules->register( \Ravnsight\Detective\Modules\AbuseDetective\Module::class );
		$this->modules->boot();

		// Records plugin update events (free attribution) + rollback archives.
		\Ravnsight\Detective\Support\UpdateLog::boot();

		if ( is_admin() ) {
			// Keep an installed fatal-error drop-in in step with this version.
			add_action( 'admin_init', array( \Ravnsight\Detective\Modules\ErrorDetective\Dropin::class, 'refresh_if_outdated' ) );
			new \Ravnsight\Detective\Admin\Admin();
			// Isolation testing (bisect + test-without-theme) is a free tool.
			new \Ravnsight\Detective\Isolation\Session();
			new \Ravnsight\Detective\Isolation\Probe();
			// Keep the supervised cron test-run honest: don't let viewing the page
			// (or the click) spawn wp-cron and steal the due job first.
			\Ravnsight\Detective\Isolation\Probe::maybe_suspend_cron_spawn();
			// Investigation Mode: problem-first diagnosis over the local signals.
			new \Ravnsight\Detective\Investigation\Admin();
			// Read-only viewer for the raw WordPress debug.log.
			new \Ravnsight\Detective\Admin\DebugLog();
			
		}
		

		// Count isolated FRONT-END pageviews so the isolation verdict knows whether
		// the owner actually reproduced — a "gone" is meaningless if the site was
		// never opened in the session. The admin Session object is only built in
		// wp-admin, so this front-end hook lives here. Our plugin is never disabled
		// by isolation, and the option is isolation-prefixed so the I5 write-guard
		// allows it.
		if ( ! empty( $GLOBALS['ravnsight_isolation_active'] ) && ! is_admin() ) {
			add_action( 'shutdown', array( \Ravnsight\Detective\Isolation\Session::class, 'count_pageview' ), 1 );
		}
		// Isolation: instrument this request when it is a signed diagnostic probe.
		\Ravnsight\Detective\Isolation\Probe::maybe_instrument();

		

		// Housekeeping: prune old signals daily via WP-cron (no external deps).
		add_action( 'ravndet_daily', array( SignalStore::class, 'detect_resolved' ), 5 ); // Before prune: silences must be found while the rows still exist.
		add_action( 'ravndet_daily', array( SignalStore::class, 'prune' ) );
		if ( ! wp_next_scheduled( 'ravndet_daily' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'ravndet_daily' );
		}
		// When WP-cron does not run at all (the very site the plugin warns about),
		// none of the above ever ran: the table was never pruned and nothing was ever
		// resolved. An administrator's request then carries the daily work, at most
		// once a day.
		add_action( 'ravndet_daily', array( self::class, 'stamp_daily' ), 1 );
		if ( is_admin() && ! wp_doing_cron() && ! wp_doing_ajax() ) {
			add_action( 'admin_init', array( self::class, 'daily_without_cron' ), 99 );
		}
		// Hourly: verify broken-link candidates in their referring page (≤ 10 per run)
		// — a link is only ever shown as broken once it has been found on the page.
		add_action( 'ravndet_hourly', array( \Ravnsight\Detective\Modules\HttpDetective\LinkVerifier::class, 'run' ) );
		if ( ! wp_next_scheduled( 'ravndet_hourly' ) ) {
			wp_schedule_event( time() + 10 * MINUTE_IN_SECONDS, 'hourly', 'ravndet_hourly' );
		}
	}

	/** The daily event may be this late before an administrator's request carries it. */
	const DAILY_OVERDUE = 36 * HOUR_IN_SECONDS;

	/** Remember that the daily work ran. */
	public static function stamp_daily() {
		update_option( 'ravndet_last_daily', time(), false );
	}

	/**
	 * Whether the daily work is so late that WP-cron cannot be relied on. Pure.
	 *
	 * @param int $last_ran Unix time of the last daily run (0 = never recorded).
	 * @param int $now      Current time.
	 * @return bool
	 */
	public static function daily_is_overdue( $last_ran, $now ) {
		return (int) $last_ran > 0 && (int) $now - (int) $last_ran > self::DAILY_OVERDUE;
	}

	/** Run the daily work from an administrator's request when WP-cron has not. */
	public static function daily_without_cron() {
		$last = (int) get_option( 'ravndet_last_daily', 0 );
		if ( 0 === $last ) {
			self::stamp_daily(); // first sight: start the clock, cron may be fine.

			return;
		}
		if ( ! self::daily_is_overdue( $last, time() ) || ! current_user_can( ravndet_cap() ) ) {
			return;
		}
		self::stamp_daily();
		do_action( 'ravndet_daily' );
		do_action( 'ravndet_hourly' );
	}
}
