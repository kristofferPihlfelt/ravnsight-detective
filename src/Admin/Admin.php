<?php
/**
 * Admin: menu, pages, actions. Logic here, markup in templates/.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Admin;

use Ravnsight\Detective\Core\FeatureFlags;
use Ravnsight\Detective\Core\Migrator;

defined( 'ABSPATH' ) || exit;

final class Admin {

	/**
	 * Attach all admin hooks.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		// Reorder our submenu deterministically once every tab (incl. Pro tabs
		// registered from their own files) has been added.
		add_action( 'admin_menu', array( $this, 'order_menu' ), 999 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		// A voluntary "why?" when the free plugin is switched off. Sends nothing unless asked to.
		new DeactivationSurvey();
		add_action( 'admin_post_ravndet_save_settings', array( $this, 'save_settings' ) );
		add_action( 'admin_post_ravndet_dropin', array( $this, 'dropin_action' ) );
		add_action( 'admin_init', array( '\\Ravnsight\\Detective\\Admin\\Health', 'capture_runtime' ) );
		add_action( 'admin_post_ravndet_resolve', array( $this, 'resolve_signal' ) );
		add_action( 'admin_post_ravndet_recheck', array( $this, 'recheck_now' ) );
		add_action( 'admin_post_ravndet_mute', array( $this, 'mute_signal' ) );
		
	}

	

	/**
	 * Menu + subpages.
	 */
	public function register_menu() {
		$cap = ravndet_cap();

		$ravndet_brand = ravndet_brand();
		add_menu_page(
			$ravndet_brand['name'],
			$ravndet_brand['short'],
			$cap,
			'ravnsight-detective',
			array( $this, 'render_dashboard' ),
			$ravndet_brand['white_label'] && '' !== $ravndet_brand['logo'] ? $ravndet_brand['logo'] : 'dashicons-visibility',
			79
		);

		$subpages = array(
			'ravnsight-detective'          => array( __( 'Dashboard', 'ravnsight-detective' ), 'render_dashboard' ),
			'ravnsight-detective-timeline' => array( __( 'Timeline', 'ravnsight-detective' ), 'render_timeline' ),
			'ravnsight-detective-settings' => array( __( 'Settings', 'ravnsight-detective' ), 'render_settings' ),
			'ravnsight-detective-premium'  => array( __( 'Go further', 'ravnsight-detective' ), 'render_premium' ),
		);
		foreach ( $subpages as $slug => list( $title, $method ) ) {
			add_submenu_page( 'ravnsight-detective', $title, $title, $cap, $slug, array( $this, $method ) );
		}
	}

	/**
	 * Fixed left-menu order: Dashboard, Timeline, Isolation (Pro), Settings,
	 * Connection (Pro), Go further (free). WordPress's add_submenu_page position
	 * arg is an insertion INDEX and unreliable across the separate hooks these
	 * tabs register on, so we sort the finished submenu by slug instead.
	 */
	public function order_menu() {
		global $submenu;
		if ( empty( $submenu['ravnsight-detective'] ) || ! is_array( $submenu['ravnsight-detective'] ) ) {
			return;
		}
		$rank = array_flip(
			array(
				'ravnsight-detective',
				'ravnsight-detective-timeline',
				'ravnsight-detective-investigation',
				'ravnsight-detective-isolation',
				'ravnsight-detective-updates',
				'ravnsight-backups',
				'ravnsight-detective-debug-log',
				'ravnsight-detective-settings',
				'ravnsight-detective-connection',
				'ravnsight-detective-premium',
			)
		);
		usort(
			$submenu['ravnsight-detective'],
			static function ( $a, $b ) use ( $rank ) {
				return ( $rank[ $a[2] ] ?? 999 ) <=> ( $rank[ $b[2] ] ?? 999 );
			}
		);
	}

	/**
	 * Whether an admin page hook is one of the plugin's own screens. Pure.
	 *
	 * The hook of a submenu page starts with the MENU TITLE ("ravnsight_page_…", or
	 * a partner's name under white label), so only the page slug at its end can be
	 * trusted. The backup page's slug is `ravnsight-backups`: it does not hold
	 * "ravnsight-detective", and for that reason it got neither the stylesheet nor
	 * its script, and its buttons did nothing.
	 *
	 * @param string $hook Current admin page hook.
	 * @return bool
	 */
	public static function is_own_screen( $hook ) {
		return 1 === preg_match( '/(^toplevel|_)page_ravnsight-(detective|backups)/', (string) $hook );
	}

	/**
	 * Styles on our own screens only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function assets( $hook ) {
		if ( ! self::is_own_screen( $hook ) ) {
			return;
		}
		$file = RAVNDET_PATH . 'assets/css/admin.css';
		wp_enqueue_style( 'ravndet-admin', RAVNDET_URL . 'assets/css/admin.css', array(), RAVNDET_VERSION . '-' . (string) filemtime( $file ) );

		// Page scripts, enqueued (never inline <script>). Only on their own screens.
		if ( str_contains( (string) $hook, 'timeline' ) ) {
			// Deep links from Investigation evidence: open + scroll to #sig-<id>.
			$js = RAVNDET_PATH . 'assets/js/admin-timeline.js';
			wp_enqueue_script( 'ravndet-timeline', RAVNDET_URL . 'assets/js/admin-timeline.js', array(), RAVNDET_VERSION . '-' . (string) filemtime( $js ), true );
		}
		if ( str_contains( (string) $hook, 'isolation' ) ) {
			$js = RAVNDET_PATH . 'assets/js/admin-isolation.js';
			wp_enqueue_script( 'ravndet-isolation', RAVNDET_URL . 'assets/js/admin-isolation.js', array(), RAVNDET_VERSION . '-' . (string) filemtime( $js ), true );
			wp_localize_script( 'ravndet-isolation', 'ravndetIsolation', array(
				'reload' => class_exists( '\Ravnsight\Detective\Isolation\Session' ) && \Ravnsight\Detective\Isolation\Session::active(),
			) );
		}

		// White-label accent: recolour the plugin's own screens to the partner's
		// brand colour so it reads as their tool, not Ravnsight blue.
		$brand = ravndet_brand();
		if ( $brand['white_label'] && preg_match( '/^#[0-9a-fA-F]{6}$/', $brand['color'] ) ) {
			$c = $brand['color'];
			$css = '.ravndet-wrap .button-primary{background:' . $c . ';border-color:' . $c . ';box-shadow:none;text-shadow:none}'
				. '.ravndet-wrap .button-primary:hover,.ravndet-wrap .button-primary:focus{background:' . $c . ';border-color:' . $c . ';filter:brightness(.92)}'
				. '.ravndet-wrap a:not(.button):not(.button-primary){color:' . $c . '}'
				. '.ravndet-wrap h1{border-bottom:2px solid ' . $c . '33;padding-bottom:8px}';
			wp_add_inline_style( 'ravndet-admin', $css );
		}
	}

	/**
	 * Dashboard page.
	 */
	public function render_dashboard() {
		$data   = Queries::dashboard();
		$health = Health::overview();
		$ravndet_ai = null;
		
		require RAVNDET_PATH . 'templates/admin-dashboard.php';
	}

	/**
	 * Timeline page.
	 */
	public function render_timeline() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only GET filters.
		$filter_type     = isset( $_GET['signal_type'] ) && 'error' === $_GET['signal_type'] ? 'error' : '';
		$filter_severity = isset( $_GET['severity'] ) ? sanitize_key( wp_unslash( $_GET['severity'] ) ) : '';
		$filter_sort     = isset( $_GET['sort'] ) && 'severity' === $_GET['sort'] ? 'severity' : 'recent';
		// Window: 1 / 7 / 30 days or 0 = all; the default is a setting.
		$window = isset( $_GET['w'] ) && in_array( (int) $_GET['w'], array( 1, 7, 30, 0 ), true ) ? (int) $_GET['w'] : Queries::window_days();
		// Resolved hidden by default (setting), with a per-view ?show_resolved override.
		$show_resolved = isset( $_GET['show_resolved'] )
			? ( '1' === sanitize_text_field( wp_unslash( $_GET['show_resolved'] ) ) )
			: (bool) get_option( 'ravndet_timeline_show_resolved', 0 );
		// phpcs:enable
		$signals  = Queries::timeline( $filter_type, $filter_severity, $filter_sort, $show_resolved, $window );
		$changes  = Queries::changes( $window );
		$filtered = \Ravnsight\Detective\Support\FilteredCounter::last_24h();
		require RAVNDET_PATH . 'templates/admin-timeline.php';
	}

	/**
	 * Settings page.
	 */
	public function render_settings() {
		$retention = (int) get_option( 'ravndet_retention_days', \Ravnsight\Detective\Core\SignalStore::DEFAULT_RETENTION_DAYS );
		$window    = Queries::window_days();
		$flags     = array(
			'error_detective'  => FeatureFlags::enabled( 'error_detective' ),
			'change_detective' => FeatureFlags::enabled( 'change_detective' ),
			'perf_detective'   => FeatureFlags::enabled( 'perf_detective' ),
			'js_detective'     => FeatureFlags::enabled( 'js_detective' ),
			'mail_detective'   => FeatureFlags::enabled( 'mail_detective' ),
			'woo_detective'    => FeatureFlags::enabled( 'woo_detective' ),
			'cron_detective'   => FeatureFlags::enabled( 'cron_detective' ),
			'health_detective' => FeatureFlags::enabled( 'health_detective' ),
			'http_detective'   => FeatureFlags::enabled( 'http_detective' ),
			'database_detective' => FeatureFlags::enabled( 'database_detective' ),
			'abuse_detective'  => FeatureFlags::enabled( 'abuse_detective' ),
		);
		$savequeries = (bool) get_option( 'ravndet_savequeries', false );
		$site_info   = Health::site_info();
		// "Copy errors for support" is always available — handy for sending to
		// someone else, or when the Ravnsight connection is down.
		$errors_export = Health::errors_export();
		$share_outcomes      = (bool) get_option( 'ravndet_share_outcomes', false );
		$timeline_show_resolved = (bool) get_option( 'ravndet_timeline_show_resolved', false );
		$delete_on_uninstall = (bool) get_option( 'ravndet_delete_data_on_uninstall', false );
		$remote_backup      = (bool) get_option( 'ravndet_remote_backup', false );
		$remote_updates     = (bool) get_option( 'ravndet_remote_updates', false );
		$dropin_status       = \Ravnsight\Detective\Modules\ErrorDetective\Dropin::status();
		require RAVNDET_PATH . 'templates/admin-settings.php';
	}

	/**
	 * The single upsell surface in the free build (guideline 11).
	 */
	public function render_premium() {
		require RAVNDET_PATH . 'templates/admin-premium.php';
	}

	/**
	 * Install/remove the fatal-error-handler drop-in (PRG, dedicated action).
	 */
	public function dropin_action() {
		check_admin_referer( 'ravndet_admin' );
		if ( ! current_user_can( ravndet_cap() ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'ravnsight-detective' ) );
		}
		$dropin_action = isset( $_POST['dropin_action'] ) ? sanitize_key( wp_unslash( $_POST['dropin_action'] ) ) : '';
		$notice        = 'saved';
		if ( 'install' === $dropin_action ) {
			$result = \Ravnsight\Detective\Modules\ErrorDetective\Dropin::install();
			$notice = is_wp_error( $result ) ? 'dropin_foreign' : 'dropin_installed';
		} elseif ( 'uninstall' === $dropin_action ) {
			\Ravnsight\Detective\Modules\ErrorDetective\Dropin::uninstall();
			$notice = 'dropin_removed';
		}
		wp_safe_redirect( add_query_arg( 'ravndet_notice', $notice, ravndet_url( 'settings' ) ) );
		exit;
	}

	/**
	 * Mark a signal as resolved, with the outcome (PRG). In Free the
	 * anonymous outcome is shared with ravnsight.com ONLY when the user
	 * opted in (globally or via the per-case checkbox). Pro syncs outcomes
	 * through the paired cloud connection instead.
	 */
	/**
	 * Hide (mute) a signal from the timeline, or un-hide it. A muted signal stays
	 * hidden until it RECURS (a new occurrence after the mute time brings it back).
	 */
	public function mute_signal() {
		check_admin_referer( 'ravndet_admin' );
		if ( ! current_user_can( ravndet_cap() ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'ravnsight-detective' ) );
		}
		$fp = isset( $_POST['fingerprint'] ) ? sanitize_text_field( wp_unslash( $_POST['fingerprint'] ) ) : '';
		if ( '' !== $fp ) {
			global $wpdb;
			$table = \Ravnsight\Detective\Core\Migrator::table( 'signals' );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, single toggle.
			$muted = $wpdb->get_var( $wpdb->prepare( 'SELECT muted_at FROM %i WHERE fingerprint = %s', $table, $fp ) );
			$wpdb->update( $table, array( 'muted_at' => null === $muted ? time() : null ), array( 'fingerprint' => $fp ), array( '%d' ), array( '%s' ) );
			// phpcs:enable
		}
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : ravndet_url( 'timeline' ) );
		exit;
	}

	/**
	 * "Re-check now": clear the polled-detector gates so they re-run on the next
	 * load, run the silence scan immediately, and report how many stale signals
	 * cleared. Honest about scope: this covers polled/state checks + the silence
	 * scan — it cannot prove a one-off PHP/JS error is gone.
	 */
	public function recheck_now() {
		check_admin_referer( 'ravndet_admin' );
		if ( ! current_user_can( ravndet_cap() ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'ravnsight-detective' ) );
		}
		\Ravnsight\Detective\Core\Schedule::flush();
		// The critical pages are loaded from WP-cron, so ask for a run instead of fetching here.
		if ( ! wp_next_scheduled( \Ravnsight\Detective\Modules\HttpDetective\PageProbe::NOW_HOOK ) ) {
			wp_schedule_single_event( time(), \Ravnsight\Detective\Modules\HttpDetective\PageProbe::NOW_HOOK );
		}
		$resolved = (int) \Ravnsight\Detective\Core\SignalStore::detect_resolved();
		wp_safe_redirect( add_query_arg( array( 'ravndet_notice' => 'rechecked', 'n' => $resolved ), ravndet_url( 'dashboard' ) ) );
		exit;
	}

	public function resolve_signal() {
		check_admin_referer( 'ravndet_admin' );
		if ( ! current_user_can( ravndet_cap() ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'ravnsight-detective' ) );
		}

		global $wpdb;
		$signal_id = isset( $_POST['signal_id'] ) ? absint( wp_unslash( $_POST['signal_id'] ) ) : 0;
		$fix_type  = isset( $_POST['fix_type'] ) ? sanitize_key( wp_unslash( $_POST['fix_type'] ) ) : 'other';
		$outcome   = isset( $_POST['outcome'] ) && 'wrong_track' === $_POST['outcome'] ? 'wrong_track' : 'solved';
		$fix_note  = isset( $_POST['fix_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['fix_note'] ) ) : '';
		$actual    = isset( $_POST['actual_component'] ) ? sanitize_text_field( wp_unslash( $_POST['actual_component'] ) ) : '';
		if ( '__other' === $actual ) {
			$actual = isset( $_POST['actual_component_other'] ) ? sanitize_text_field( wp_unslash( $_POST['actual_component_other'] ) ) : '';
		}
		// The version the component has NOW is the fix version — captured
		// automatically so "updated snabbkassa" becomes "updated snabbkassa
		// to 1.4.3" in the learning data without the user typing anything.
		$actual_version = '' !== $actual ? \Ravnsight\Detective\Support\ComponentResolver::current_version( $actual ) : '';
		if ( ! in_array( $fix_type, array( 'deactivated', 'updated', 'rolled_back', 'config', 'other' ), true ) ) {
			$fix_type = 'other';
		}

		$table = \Ravnsight\Detective\Core\Migrator::table( 'signals' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $signal_id ) );
		// phpcs:enable
		if ( null === $row ) {
			wp_safe_redirect( ravndet_url( 'timeline' ) );
			exit;
		}

		$resolution = array(
			'outcome'          => $outcome,
			'fix_type'         => $fix_type,
			'actual_component' => $actual,
			'actual_version'   => $actual_version,
			'note'             => '' !== $fix_note ? substr( $fix_note, 0, 2000 ) : '', // local only — never synced to the central store
			'user'             => true,
			'at'               => time(),
		);
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		$wpdb->update(
			$table,
			array(
				'resolved_detected' => time(),
				'resolution'        => wp_json_encode( $resolution ),
			),
			array( 'id' => $signal_id ),
			array( '%d', '%s' ),
			array( '%d' )
		);
		// phpcs:enable

		$share = get_option( 'ravndet_share_outcomes' ) || isset( $_POST['share_outcome'] );
		if ( $share ) {
			$suspect = \Ravnsight\Detective\Support\Correlator::analyze( $row );
			wp_remote_post(
				ravndet_api_base() . '/api/v1/telemetry/resolution',
				array(
					'timeout' => 8,
					'headers' => array( 'Content-Type' => 'application/json' ),
					'body'    => wp_json_encode(
						array(
							'signal_type'      => (string) $row->type,
							'severity'         => (string) $row->severity,
							'confidence'       => null !== $suspect ? $suspect['confidence'] : null,
							'suspect_component' => (string) $row->component_id,
							'actual_component' => '' !== $actual ? $actual : null,
							'actual_component_version' => '' !== $actual_version ? $actual_version : null,
							'fix_type'         => $fix_type,
							'outcome'          => $outcome,
						)
					),
				)
			);
		}

		wp_safe_redirect( add_query_arg( 'ravndet_notice', 'resolved', ravndet_url( 'timeline' ) ) );
		exit;
	}

	/**
	 * Save settings (PRG).
	 */
	public function save_settings() {
		check_admin_referer( 'ravndet_admin' );
		if ( ! current_user_can( ravndet_cap() ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'ravnsight-detective' ) );
		}

		$retention = isset( $_POST['retention_days'] ) ? absint( wp_unslash( $_POST['retention_days'] ) ) : \Ravnsight\Detective\Core\SignalStore::DEFAULT_RETENTION_DAYS;
		$retention = min( 90, max( 1, $retention ) );
		update_option( 'ravndet_retention_days', $retention, false );
		$window = isset( $_POST['timeline_window_days'] ) ? (int) $_POST['timeline_window_days'] : 7;
		update_option( 'ravndet_timeline_window_days', in_array( $window, array( 1, 7, 30, 0 ), true ) ? $window : 7, false );
		update_option( 'ravndet_delete_data_on_uninstall', isset( $_POST['delete_data_on_uninstall'] ) ? 1 : 0, false );

		FeatureFlags::save(
			array(
				'error_detective'  => isset( $_POST['module_error_detective'] ),
				'change_detective' => isset( $_POST['module_change_detective'] ),
				'perf_detective'   => isset( $_POST['module_perf_detective'] ),
				'js_detective'     => isset( $_POST['module_js_detective'] ),
				'mail_detective'   => isset( $_POST['module_mail_detective'] ),
				'woo_detective'    => isset( $_POST['module_woo_detective'] ),
				'cron_detective'   => isset( $_POST['module_cron_detective'] ),
				'health_detective' => isset( $_POST['module_health_detective'] ),
				'http_detective'   => isset( $_POST['module_http_detective'] ),
				'database_detective' => isset( $_POST['module_database_detective'] ),
				'abuse_detective'  => isset( $_POST['module_abuse_detective'] ),
			)
		);
		update_option( 'ravndet_savequeries', isset( $_POST['savequeries'] ) ? 1 : 0, true );
		update_option( 'ravndet_share_outcomes', isset( $_POST['share_outcomes'] ) ? 1 : 0, false );
		update_option( 'ravndet_timeline_show_resolved', isset( $_POST['timeline_show_resolved'] ) ? 1 : 0, false );
		

		wp_safe_redirect( add_query_arg( 'ravndet_notice', 'saved', ravndet_url( 'settings' ) ) );
		exit;
	}
}
