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
		// Hourly: verify broken-link candidates in their referring page (≤ 10 per run)
		// — a link is only ever shown as broken once it has been found on the page.
		add_action( 'ravndet_hourly', array( \Ravnsight\Detective\Modules\HttpDetective\LinkVerifier::class, 'run' ) );
		if ( ! wp_next_scheduled( 'ravndet_hourly' ) ) {
			wp_schedule_event( time() + 10 * MINUTE_IN_SECONDS, 'hourly', 'ravndet_hourly' );
		}
	}
}
