<?php
/**
 * File path (or backtrace) → which plugin, theme or core caused this.
 * The heart of attribution: an error is only useful when it points at
 * the component that produced it.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Support;

defined( 'ABSPATH' ) || exit;

final class ComponentResolver {

	/** @var array<string, string> Memoised slug -> version (get_plugins scans the whole plugin dir). */
	private static $plugin_versions = array();

	/**
	 * Resolve a file path to a component.
	 *
	 * @param string $file Absolute file path.
	 * @return array{type: string, id: string, version: string}
	 */
	public static function from_file( $file ) {
		$file = wp_normalize_path( (string) $file );

		$plugins_dir = wp_normalize_path( WP_PLUGIN_DIR ) . '/';
		if ( str_starts_with( $file, $plugins_dir ) ) {
			$slug = strtok( substr( $file, strlen( $plugins_dir ) ), '/' );

			return array( 'type' => 'plugin', 'id' => (string) $slug, 'version' => self::plugin_version( (string) $slug ) );
		}

		$mu_dir = wp_normalize_path( WPMU_PLUGIN_DIR ) . '/';
		if ( str_starts_with( $file, $mu_dir ) ) {
			return array( 'type' => 'plugin', 'id' => 'mu:' . basename( $file, '.php' ), 'version' => '' );
		}

		$themes_dir = wp_normalize_path( get_theme_root() ) . '/';
		if ( str_starts_with( $file, $themes_dir ) ) {
			$slug  = strtok( substr( $file, strlen( $themes_dir ) ), '/' );
			$theme = wp_get_theme( (string) $slug );

			return array( 'type' => 'theme', 'id' => (string) $slug, 'version' => $theme->exists() ? (string) $theme->get( 'Version' ) : '' );
		}

		$abspath = wp_normalize_path( ABSPATH );
		if ( str_starts_with( $file, $abspath . 'wp-includes/' ) || str_starts_with( $file, $abspath . 'wp-admin/' ) ) {
			return array( 'type' => 'core', 'id' => 'wordpress', 'version' => get_bloginfo( 'version' ) );
		}

		return array( 'type' => 'server', 'id' => '', 'version' => '' );
	}

	/**
	 * Resolve from a debug backtrace: the first PLUGIN or THEME frame wins.
	 *
	 * Every hook callback is dispatched through WordPress's own hook/plugin-API
	 * plumbing (class-wp-hook.php, plugin.php), which lives in core. Returning the
	 * first non-server frame would therefore stop at that plumbing and blame core
	 * for every hook-fired event (e.g. a wp_mail failure, an updated_option) —
	 * masking the plugin that actually triggered it. So we skip the plumbing,
	 * prefer the first plugin/theme frame, and only fall back to core when the
	 * stack genuinely has no plugin/theme in it.
	 *
	 * @param array $trace debug_backtrace() output.
	 * @return array{type: string, id: string, version: string}
	 */
	public static function from_trace( array $trace ) {
		$core_fallback = null;
		foreach ( $trace as $frame ) {
			if ( empty( $frame['file'] ) ) {
				continue;
			}
			$file = wp_normalize_path( $frame['file'] );
			if ( str_contains( $file, '/ravnsight-detective' ) ) {
				continue; // Never attribute to ourselves.
			}
			if ( self::is_dispatch_plumbing( $file ) ) {
				continue; // WordPress hook/plugin-API dispatch — not an originator.
			}

			$component = self::from_file( $file );
			if ( 'plugin' === $component['type'] || 'theme' === $component['type'] ) {
				return $component; // The real originator.
			}
			if ( 'core' === $component['type'] && null === $core_fallback ) {
				$core_fallback = $component; // Remember, but keep looking for a plugin/theme.
			}
		}

		return $core_fallback ?? array( 'type' => 'server', 'id' => '', 'version' => '' );
	}

	/**
	 * WordPress's own hook/plugin-API dispatch files — every add_action/add_filter
	 * callback is called through these, so they are never the originating component.
	 *
	 * @param string $file Normalised absolute path.
	 * @return bool
	 */
	private static function is_dispatch_plumbing( $file ) {
		return (bool) preg_match( '#/wp-includes/(class-wp-hook\.php|plugin\.php)$#', $file );
	}

	/**
	 * Version for an active plugin slug (cheap, cached by WP).
	 *
	 * @param string $slug Plugin directory slug.
	 * @return string
	 */
	/**
	 * Current installed version of a component slug (plugin or theme),
	 * '' when unknown. Used at resolve-time: the version NOW is the fix
	 * version.
	 *
	 * @param string $slug Component slug.
	 * @return string
	 */
	public static function current_version( $slug ) {
		$plugin = self::plugin_version( $slug );
		if ( '' !== $plugin ) {
			return $plugin;
		}
		$theme = wp_get_theme( $slug );

		return $theme->exists() ? (string) $theme->get( 'Version' ) : '';
	}

	/**
	 * A plugin's version from a stored map keyed by plugin file ("akismet/akismet.php")
	 * or by folder. '' when the map does not know it. Pure.
	 *
	 * @param array<string, mixed> $map  Stored versions.
	 * @param string               $slug Plugin folder (or single file name without .php).
	 * @return string
	 */
	public static function version_from_map( array $map, $slug ) {
		if ( isset( $map[ $slug ] ) && is_string( $map[ $slug ] ) ) {
			return $map[ $slug ];
		}
		foreach ( $map as $key => $version ) {
			$key = (string) $key;
			if ( 0 === strpos( $key, $slug . '/' ) || $key === $slug . '.php' ) {
				return is_array( $version ) ? (string) ( $version['version'] ?? $version['Version'] ?? '' ) : (string) $version;
			}
		}

		return '';
	}

	private static function plugin_version( $slug ) {
		if ( array_key_exists( $slug, self::$plugin_versions ) ) {
			return self::$plugin_versions[ $slug ];
		}
		// On a front-end request the version comes from the stored map (one small
		// option), never from get_plugins(): that reads the header of every plugin
		// file on disk, and its cache does not live between requests. One deprecation
		// notice per page (very common) then cost a full scan on every page view.
		if ( ! is_admin() && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return self::$plugin_versions[ $slug ] = self::version_from_map( (array) get_option( UpdateLog::SNAPSHOT_OPTION, array() ), (string) $slug );
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$version = '';
		foreach ( get_plugins() as $basename => $data ) {
			if ( str_starts_with( $basename, $slug . '/' ) || $basename === $slug . '.php' ) {
				$version = (string) ( $data['Version'] ?? '' );
				break;
			}
		}

		return self::$plugin_versions[ $slug ] = $version;
	}
}
