<?php
/**
 * Turns WordPress change hooks into change.* signals.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Modules\ChangeDetective;

use Ravnsight\Detective\Core\SignalStore;
use Ravnsight\Detective\Support\ComponentResolver;

defined( 'ABSPATH' ) || exit;

final class Recorder {

	/**
	 * Options whose VALUES may be recorded. Everything else: name only,
	 * and only if listed here. This list is a data boundary (DATA-POLICY),
	 * not a convenience — extend it deliberately.
	 *
	 * @var string[]
	 */
	const OPTION_ALLOWLIST = array(
		'blog_public',
		'template',
		'stylesheet',
		'active_plugins',
		'permalink_structure',
		'siteurl',
		'home',
		'WPLANG',
		'default_role',
		'users_can_register',
	);

	/**
	 * Plugin/theme/core updates via the upgrader.
	 *
	 * @param object $upgrader Upgrader instance.
	 * @param array  $extra    Hook payload.
	 */
	public function on_upgrade( $upgrader, $extra ) {
		if ( empty( $extra['type'] ) || 'update' !== ( $extra['action'] ?? '' ) ) {
			return;
		}

		if ( 'plugin' === $extra['type'] ) {
			$before = (array) get_option( \Ravnsight\Detective\Support\UpdateLog::SNAPSHOT_OPTION, array() );
			foreach ( self::upgraded( $extra, 'plugins', 'plugin' ) as $basename ) {
				$slug        = strtok( (string) $basename, '/' );
				$new_version = $this->plugin_version( (string) $basename );
				$from        = (string) ( $before[ (string) $basename ] ?? '' );
				self::record_update( 'change.plugin_updated', 'plugin', $slug, $from, $new_version, 'upgrader', $this->is_self( $slug ) );
				if ( ! $this->is_self( $slug ) ) {
					SignalStore::note_component_fix( $slug, 'updated', $new_version );
				}
			}
		} elseif ( 'theme' === $extra['type'] ) {
			foreach ( self::upgraded( $extra, 'themes', 'theme' ) as $slug ) {
				$theme_version = (string) wp_get_theme( (string) $slug )->get( 'Version' );
				self::record_update( 'change.theme_updated', 'theme', (string) $slug, '', $theme_version, 'upgrader' );
				SignalStore::note_component_fix( (string) $slug, 'updated', $theme_version );
			}
		} elseif ( 'core' === $extra['type'] ) {
			$this->on_core_updated( get_bloginfo( 'version' ) );
		}
	}

	/**
	 * What one upgrader run updated. WordPress names it in two ways: a bulk update
	 * (the Plugins and Updates screens) passes a list under `plugins` / `themes`,
	 * a single update (Plugin_Upgrader::upgrade(), used by WP-CLI and by our own
	 * supervised update) passes one name under `plugin` / `theme`.
	 *
	 * @param array  $extra  Hook context from WordPress.
	 * @param string $many   Key of the list form.
	 * @param string $single Key of the single form.
	 * @return string[]
	 */
	public static function upgraded( $extra, $many, $single ) {
		if ( ! empty( $extra[ $many ] ) && is_array( $extra[ $many ] ) ) {
			return array_values( array_map( 'strval', $extra[ $many ] ) );
		}
		if ( ! empty( $extra[ $single ] ) && is_string( $extra[ $single ] ) ) {
			return array( $extra[ $single ] );
		}
		return array();
	}

	/**
	 * ONE row per component for its updates, whoever noticed them (the upgrader
	 * hook, the daily snapshot, the environment compare). The message always reads
	 * the latest transition; context.history keeps the last 10 (from, to, at, via).
	 * The same transition seen twice (hook + snapshot, two web nodes…) is NOT a
	 * second update: it is skipped, so the count is the number of real updates.
	 *
	 * @param string $type    change.plugin_updated | change.theme_updated | change.core_updated | change.php_version | change.db_version.
	 * @param string $ctype   plugin|theme|core|server.
	 * @param string $slug    Component id.
	 * @param string $from    Previous version ('' when unknown).
	 * @param string $to      New version.
	 * @param string $via     upgrader|outside|environment.
	 * @param bool   $self    Our own plugin (never a suspect).
	 * @param string $severity info|warning.
	 */
	public static function record_update( $type, $ctype, $slug, $from, $to, $via, $self = false, $severity = 'info' ) {
		$labels  = array(
			'change.plugin_updated' => 'Plugin updated: %1$s %2$s → %3$s',
			'change.theme_updated'  => 'Theme updated: %1$s %2$s → %3$s',
			'change.core_updated'   => 'WordPress updated: %2$s → %3$s',
			'change.php_version'    => 'PHP version changed: %2$s → %3$s',
			'change.db_version'     => 'Database server changed: %2$s → %3$s',
		);
		$message   = sprintf( $labels[ $type ] ?? '%1$s %2$s → %3$s', $slug, '' !== $from ? $from : '?', '' !== $to ? $to : '?' );
		$component = array( 'type' => $ctype, 'id' => $slug, 'version' => $to );
		// Identity = type + component only: "1.0 → 1.1" and "? → 1.1" are the SAME row.
		$fp = SignalStore::fingerprint( $type, (string) ( $labels[ $type ] ?? $type ), array( 'type' => $ctype, 'id' => $slug ) );
		$ctx       = SignalStore::context_for( $fp );
		$history   = array_values( array_filter( (array) ( $ctx['history'] ?? array() ), 'is_array' ) );
		$last      = end( $history );
		if ( is_array( $last ) && (string) ( $last['to'] ?? '' ) === (string) $to && '' !== (string) $to ) {
			// Already recorded this exact transition (the other observer saw it first).
			if ( '' !== $from && '' === (string) ( $last['from'] ?? '' ) ) {
				$history[ count( $history ) - 1 ]['from'] = $from; // fill in what the other path lacked
				SignalStore::patch_context( $fp, array( 'history' => $history ) );
			}
			return;
		}
		$history[] = array( 'from' => $from, 'to' => $to, 'at' => time(), 'via' => $via );
		$context   = array( 'via' => $via, 'history' => array_slice( $history, -10 ) );
		if ( $self ) {
			$context['self'] = true;
		}
		SignalStore::record( $type, $severity, $message, $component, $context, '', true, $fp );
	}

	/**
	 * Plugin activated.
	 *
	 * @param string $basename Plugin basename.
	 */
	public function on_plugin_activated( $basename ) {
		$slug = strtok( (string) $basename, '/' );
		SignalStore::record( 'change.plugin_activated', 'info', sprintf( 'Plugin activated: %s', $slug ), array( 'type' => 'plugin', 'id' => $slug, 'version' => $this->plugin_version( (string) $basename ) ), $this->is_self( $slug ) ? array( 'self' => true ) : array() );
	}

	// (Re)activation is deliberately NOT a fix event: activating a plugin
	// does not repair its errors.


	/**
	 * Plugin deactivated.
	 *
	 * @param string $basename Plugin basename.
	 */
	public function on_plugin_deactivated( $basename ) {
		$slug = strtok( (string) $basename, '/' );
		SignalStore::record( 'change.plugin_deactivated', 'info', sprintf( 'Plugin deactivated: %s', $slug ), array( 'type' => 'plugin', 'id' => $slug, 'version' => $this->plugin_version( (string) $basename ) ), $this->is_self( $slug ) ? array( 'self' => true ) : array() );
		if ( ! $this->is_self( $slug ) ) {
			SignalStore::note_component_fix( $slug, 'deactivated' );
		}
	}

	/**
	 * Theme switched.
	 *
	 * @param string $name  New theme name.
	 * @param object $theme WP_Theme.
	 */
	public function on_theme_switch( $name, $theme ) {
		SignalStore::record( 'change.theme_switched', 'info', sprintf( 'Theme switched to %s', $name ), array( 'type' => 'theme', 'id' => $theme->get_stylesheet(), 'version' => (string) $theme->get( 'Version' ) ) );
	}

	/**
	 * Core updated.
	 *
	 * @param string $version New version.
	 */
	public function on_core_updated( $version ) {
		$known = get_option( 'ravndet_environment' );
		$from  = is_array( $known ) ? (string) ( $known['wp'] ?? '' ) : '';
		self::record_update( 'change.core_updated', 'core', 'wordpress', $from !== (string) $version ? $from : '', (string) $version, 'upgrader' );
	}

	/**
	 * Option changed — allowlist only.
	 *
	 * @param string $option Option name.
	 * @param mixed  $old    Old value.
	 * @param mixed  $value  New value.
	 */
	public function on_option_updated( $option, $old, $value ) {
		if ( ! in_array( $option, self::OPTION_ALLOWLIST, true ) ) {
			return;
		}
		if ( 'active_plugins' === $option ) {
			return; // Covered precisely by (de)activated_plugin above.
		}

		SignalStore::record(
			'change.option_changed',
			'info',
			sprintf( 'Option changed: %s', $option ),
			ComponentResolver::from_trace( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 12 ) ), // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- attribution: which component changed the option.
			array(
				'option' => $option,
				'old'    => $this->printable( $old ),
				'new'    => $this->printable( $value ),
			)
		);
	}

	/**
	 * A PHP change is a warning when it is a DOWNGRADE or crosses a minor branch
	 * (8.1 → 8.3 breaks plugins); a patch release is info.
	 *
	 * @param string $from Old version.
	 * @param string $to   New version.
	 * @return string
	 */
	public static function php_change_severity( $from, $to ) {
		if ( '' === $from || '' === $to ) {
			return 'info';
		}
		$fb = implode( '.', array_slice( explode( '.', $from ), 0, 2 ) );
		$tb = implode( '.', array_slice( explode( '.', $to ), 0, 2 ) );

		return version_compare( $to, $from, '<' ) || $fb !== $tb ? 'warning' : 'info';
	}

	/**
	 * Values become short printable strings — never dumps.
	 *
	 * @param mixed $value Any value.
	 * @return string
	 */
	private function printable( $value ) {
		if ( is_scalar( $value ) || null === $value ) {
			return substr( (string) $value, 0, 200 );
		}

		return substr( (string) wp_json_encode( $value ), 0, 200 );
	}

	/**
	 * Version from a plugin basename.
	 *
	 * @param string $basename Basename.
	 * @return string
	 */
	private function plugin_version( $basename ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all = get_plugins();

		return (string) ( $all[ $basename ]['Version'] ?? '' );
	}

		/**
	 * Whether a plugin slug is the Detective family itself (free, pro or
	 * this white-label build). Own changes are recorded for the history,
	 * but flagged so no correlator ever lists us as a suspect.
	 *
	 * @param string $slug Plugin directory slug.
	 * @return bool
	 */
	private function is_self( $slug ) {
		$own = array( dirname( RAVNDET_BASENAME ), RAVNDET_SLUG, RAVNDET_SLUG . '-pro' );

		return in_array( (string) $slug, $own, true );
	}

	/**
	 * Detect environment drift: PHP, database server or WordPress version
	 * changed since last seen. Host-side upgrades (new PHP in the control
	 * panel, MySQL→MariaDB migration) fire no WordPress hook — this compare
	 * is the only way to catch them, and they are prime correlation
	 * material ("plugin X fatal 10 min after PHP 8.1 → 8.3").
	 */
	public function check_environment() {
		global $wp_version, $wpdb;

		// Only the WEB runtime counts: WP-CLI/cron may run a different PHP binary,
		// and recording that as "PHP changed" twice a day is noise, not a change.
		if ( 'cli' === PHP_SAPI || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}

		$current = array(
			'php' => PHP_VERSION,
			'db'  => (string) $wpdb->db_server_info(),
			'wp'  => (string) $wp_version,
		);

		$known = get_option( 'ravndet_environment' );
		if ( ! is_array( $known ) ) {
			update_option( 'ravndet_environment', $current, true );

			return;
		}
		if ( $known === $current ) {
			return;
		}

		if ( ( $known['php'] ?? '' ) !== $current['php'] ) {
			self::record_update( 'change.php_version', 'server', 'php', (string) ( $known['php'] ?? '' ), $current['php'], 'environment', false, self::php_change_severity( (string) ( $known['php'] ?? '' ), $current['php'] ) );
		}
		if ( ( $known['db'] ?? '' ) !== $current['db'] ) {
			self::record_update( 'change.db_version', 'server', 'database', (string) ( $known['db'] ?? '' ), $current['db'], 'environment' );
		}
		if ( ( $known['wp'] ?? '' ) !== $current['wp'] ) {
			self::record_update( 'change.core_updated', 'core', 'wordpress', (string) ( $known['wp'] ?? '' ), $current['wp'], 'environment' );
		}

		update_option( 'ravndet_environment', $current, true );
	}
}
