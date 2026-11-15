<?php
/**
 * Environment health: pending updates and version status — the "does my
 * site need attention?" half of the dashboard. Reads WordPress's own
 * update data; performs no external requests of its own.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Admin;

defined( 'ABSPATH' ) || exit;

final class Health {

	/**
	 * Pending updates + environment facts.
	 *
	 * @return array
	 */
	public static function overview() {
		if ( ! function_exists( 'get_plugin_updates' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugin_updates = array();
		foreach ( (array) get_plugin_updates() as $basename => $plugin ) {
			$plugin_updates[] = array(
				'name'       => (string) $plugin->Name, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- WP core object.
				'slug'       => strtok( (string) $basename, '/' ),
				'file'       => (string) $basename,
				'current'    => (string) $plugin->Version, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- WP core object.
				'new'        => (string) ( $plugin->update->new_version ?? '' ),
				// An update that exists but has no download package is the
				// classic signature of a premium plugin whose licence/
				// subscription has lapsed — the vendor announces the version
				// but will not hand over the file.
				'no_package' => empty( $plugin->update->package ),
			);
		}

		$theme_updates = array();
		foreach ( (array) get_theme_updates() as $slug => $theme ) {
			$theme_updates[] = array(
				'name'    => (string) $theme->get( 'Name' ),
				'slug'    => (string) $slug,
				'current' => (string) $theme->get( 'Version' ),
				'new'     => (string) ( $theme->update['new_version'] ?? '' ),
			);
		}

		$core_update = null;
		$core        = get_core_updates( array( 'dismissed' => false ) );
		if ( is_array( $core ) && ! empty( $core ) && 'upgrade' === ( $core[0]->response ?? '' ) ) {
			$core_update = (string) $core[0]->current;
		}

		$disk_free  = @disk_free_space( ABSPATH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir may forbid it; null is a valid answer.

		return array(
			'server'         => array(
				'memory_limit'    => (string) ini_get( 'memory_limit' ),
				'memory_low'      => wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ) > 0 && wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ) < 128 * 1048576,
				'upload_max'      => (string) ini_get( 'upload_max_filesize' ),
				'post_max'        => (string) ini_get( 'post_max_size' ),
				'max_exec'        => (int) ini_get( 'max_execution_time' ),
				'disk_free_gb'    => false !== $disk_free ? round( $disk_free / 1073741824, 1 ) : null,
				// Absolute free space only. A percentage rule misfires on
				// shared hosting: 42 GB free is never "low" even if it is
				// 8% of a huge shared volume.
				'disk_low'        => false !== $disk_free && $disk_free < 2 * 1073741824,
			),
			'plugin_updates' => $plugin_updates,
			'theme_updates'  => $theme_updates,
			'core_update'    => $core_update,
			'wp_version'     => get_bloginfo( 'version' ),
			'php_version'    => PHP_VERSION,
			'php_old'        => version_compare( PHP_VERSION, '8.1', '<' ),
		);
	}

	/**
	 * The "paste this to support" block: everything a support tech asks
	 * for, as plain text. In Pro the same snapshot is visible directly on
	 * the Ravnsight platform.
	 *
	 * @return string
	 */
	/**
	 * Compact structured environment summary for the platform (Pro
	 * heartbeat). Everything here is setup data, not content: versions,
	 * limits, theme, builder, update needs. Lists are capped — this is an
	 * overview, never an audit.
	 *
	 * @return array<string, mixed>
	 */
	/**
	 * Capture the volatile ini values that differ between web (FPM) and
	 * CLI — memory, execution time, upload limits, SAPI, HTTPS. Called on
	 * admin_init (always a real web request), stored for the sync which
	 * runs under CLI/cron where these values are wrong (unlimited).
	 */
	public static function capture_runtime() {
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			return;
		}
		update_option(
			'ravndet_runtime',
			array(
				'memory'   => (string) ini_get( 'memory_limit' ),
				'exec'     => (int) ini_get( 'max_execution_time' ),
				'upload'   => (string) ini_get( 'upload_max_filesize' ),
				'post'     => (string) ini_get( 'post_max_size' ),
				'sapi'     => PHP_SAPI,
				'https'    => is_ssl(),
				'display'  => (bool) ini_get( 'display_errors' ),
				'server'   => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '',
			),
			false
		);
	}

	/**
	 * Web-context runtime values (from the last admin request), falling
	 * back to the live values when never captured.
	 *
	 * @return array<string, mixed>
	 */
	public static function runtime() {
		$saved = get_option( 'ravndet_runtime' );

		return is_array( $saved ) ? $saved : array(
			'memory'  => (string) ini_get( 'memory_limit' ),
			'exec'    => (int) ini_get( 'max_execution_time' ),
			'upload'  => (string) ini_get( 'upload_max_filesize' ),
			'post'    => (string) ini_get( 'post_max_size' ),
			'sapi'    => PHP_SAPI,
			'https'   => is_ssl(),
			'display' => (bool) ini_get( 'display_errors' ),
			'server'  => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '',
		);
	}

	/**
	 * Ask WordPress to refresh its update transients so a freshly-released plugin/
	 * theme/core update is not missed in the snapshot. Throttled to once an hour to
	 * avoid hammering wordpress.org. Pro/connected sites only (this runs when the
	 * agent builds its cloud payload).
	 */
	private static function prime_update_checks() {
		if ( get_transient( 'ravndet_update_primed' ) ) {
			return;
		}
		set_transient( 'ravndet_update_primed', 1, HOUR_IN_SECONDS );
		if ( ! function_exists( 'wp_update_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}
		if ( function_exists( 'wp_update_plugins' ) ) {
			wp_update_plugins();
		}
		if ( function_exists( 'wp_update_themes' ) ) {
			wp_update_themes();
		}
		if ( function_exists( 'wp_version_check' ) ) {
			wp_version_check();
		}
	}

	/**
	 * Total database size in MB (sum of data + index length), or null when
	 * information_schema is not queryable. Cheap — a single aggregate.
	 *
	 * @return float|null
	 */
	private static function db_size_mb() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one cheap aggregate over information_schema; cached by the ~15min heartbeat throttle.
		$bytes = $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.TABLES WHERE table_schema = %s', $wpdb->dbname ) );

		return null === $bytes ? null : round( (int) $bytes / 1048576, 1 );
	}

	public static function environment_summary() {
		global $wpdb;

		self::prime_update_checks();
		$health  = self::overview();
		$runtime = self::runtime();
		$theme   = wp_get_theme();
		$parent  = $theme->parent();

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$active = \Ravnsight\Detective\Support\PluginInventory::active_basenames();
		$all    = get_plugins();

		// Plugins not updated in a long time — measured locally: the main
		// file's mtime is when THIS site last installed/updated it.
		$stale = array();
		foreach ( $active as $basename ) {
			if ( ! isset( $all[ $basename ] ) ) {
				continue;
			}
			$file = WP_PLUGIN_DIR . '/' . $basename;
			if ( ! file_exists( $file ) ) {
				continue;
			}
			$months = (int) floor( ( time() - (int) filemtime( $file ) ) / ( 30 * DAY_IN_SECONDS ) );
			if ( $months >= 12 ) {
				$stale[] = array(
					'name'    => (string) $all[ $basename ]['Name'],
					'version' => (string) $all[ $basename ]['Version'],
					'months'  => $months,
				);
			}
		}
		usort( $stale, static fn( $a, $b ) => $b['months'] <=> $a['months'] );

		$stack   = \Ravnsight\Detective\Support\StackDetector::detect();
		$builder = $stack['builder'];
		$editor  = \Ravnsight\Detective\Support\StackDetector::editor();

		$updates = array();
		foreach ( array_slice( $health['plugin_updates'], 0, 15 ) as $up ) {
			$updates[] = array(
				'name'       => (string) $up['name'],
				'slug'       => (string) ( $up['slug'] ?? '' ),
				'file'       => (string) ( $up['file'] ?? '' ),
				'current'    => (string) $up['current'],
				'new'        => (string) $up['new'],
				'no_package' => ! empty( $up['no_package'] ),
			);
		}
		$theme_updates = array();
		foreach ( array_slice( $health['theme_updates'], 0, 5 ) as $up ) {
			$theme_updates[] = array(
				'name'    => (string) $up['name'],
				'slug'    => (string) ( $up['slug'] ?? '' ),
				'current' => (string) $up['current'],
				'new'     => (string) $up['new'],
			);
		}

		$backups = array();
		if ( class_exists( '\Ravnsight\Detective\Pro\Backup\Manifest' ) ) {
			foreach ( array_slice( \Ravnsight\Detective\Pro\Backup\Manifest::list(), 0, 15 ) as $b ) {
				if ( 'completed' !== ( $b['status'] ?? '' ) ) {
					continue;
				}
				$backups[] = array(
					'id'         => (string) $b['id'],
					'type'       => (string) $b['type'],
					'reason'     => (string) ( $b['reason'] ?? 'manual' ),
					'size'       => (int) ( $b['file_size'] ?? 0 ),
					'created_at' => (int) ( $b['created_at'] ?? 0 ),
				);
			}
		}

		return array(
			'wp'            => array(
				'version' => (string) $health['wp_version'],
				'update'  => (string) ( $health['core_update'] ?? '' ),
			),
			'backups'       => $backups,
			'php'           => array(
				'version'        => PHP_VERSION,
				'old'            => (bool) $health['php_old'],
				'memory'         => (string) $runtime['memory'],
				'upload'         => (string) $runtime['upload'],
				'post'           => (string) ( $runtime['post'] ?? ini_get( 'post_max_size' ) ),
				'max_input_vars' => (int) ini_get( 'max_input_vars' ),
			),
			'server'        => array(
				'disk_free_gb' => $health['server']['disk_free_gb'],
				'disk_low'     => (bool) $health['server']['disk_low'],
				'db'           => (string) $wpdb->db_server_info(),
				'db_size_mb'   => self::db_size_mb(),
			),
			'theme'         => array(
				'name'    => (string) $theme->get( 'Name' ),
				'version' => (string) $theme->get( 'Version' ),
				'parent'  => $parent ? (string) $parent->get( 'Name' ) : '',
			),
			'builder'       => $builder,
			'editor'        => $editor,
			'commerce'      => \Ravnsight\Detective\Support\StackDetector::commerce(),
			'stack'         => array(
				'cache'    => $stack['cache'],
				'security' => $stack['security'],
				'seo'      => $stack['seo'],
				'backup'   => $stack['backup'],
			),
			'debug'         => array(
				'wp_debug'        => defined( 'WP_DEBUG' ) && WP_DEBUG,
				'debug_display'   => \Ravnsight\Detective\Investigation\Environment::debug_visible_to_visitors(),
				'display_errors'  => (bool) $runtime['display'],
				'disable_wp_cron' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			),
			'exec'          => array(
				'max_execution' => (int) $runtime['exec'],
				'object_cache'  => wp_using_ext_object_cache() ? 'external' : 'default',
				'https'         => (bool) $runtime['https'],
				'web_server'    => (string) ( $runtime['server'] ?? '' ),
			),
			'plugins'       => array(
				'total'   => count( $all ),
				'active'  => count( $active ),
				'updates' => $updates,
				'stale'   => array_slice( $stale, 0, 5 ),
				'list'    => self::active_plugin_list( $active, $all ),
			),
			'theme_updates' => $theme_updates,
			// Whether the site has OPTED IN to being managed remotely. The cloud reads
			// these to gate the remote panel instead of letting a command queue then
			// come back 'declined'. Free has no remote machinery → both stay false.
			'remote'        => array(
				'backup'  => (bool) get_option( 'ravndet_remote_backup', false ),
				'updates' => (bool) get_option( 'ravndet_remote_updates', false ),
			),
		);
	}

	/**
	 * Compact active-plugin list for the platform: name, version and role
	 * tag, capped so the payload stays small.
	 *
	 * @param array<int, string>            $active Active basenames.
	 * @param array<string, array<string>>  $all    get_plugins() output.
	 * @return array<int, array{name: string, version: string, cat: string}>
	 */
	private static function active_plugin_list( array $active, array $all ) {
		$own  = array( dirname( RAVNDET_BASENAME ), RAVNDET_SLUG, RAVNDET_SLUG . '-pro' );
		$list = array();
		foreach ( $active as $basename ) {
			if ( ! isset( $all[ $basename ] ) || count( $list ) >= 60 ) {
				continue;
			}
			$list[] = array(
				'name'    => mb_substr( (string) $all[ $basename ]['Name'], 0, 60 ),
				'slug'    => strtok( (string) $basename, '/' ),
				'version' => (string) ( $all[ $basename ]['Version'] ?? '' ),
				'cat'     => in_array( strtok( (string) $basename, '/' ), $own, true ) ? 'ravnsight' : \Ravnsight\Detective\Support\StackDetector::category_of( (string) $basename ),
			);
		}

		return $list;
	}

	public static function site_info() {
		global $wpdb;

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$theme  = wp_get_theme();
		$parent = $theme->parent();
		$lines  = array(
			'== Site info (Ravnsight Detective ' . RAVNDET_VERSION . ') ==',
			'Site URL:        ' . home_url(),
			'WordPress:       ' . get_bloginfo( 'version' ) . ( is_multisite() ? ' (multisite)' : '' ),
			'PHP:             ' . PHP_VERSION . ' (' . PHP_SAPI . ')',
			'Database:        ' . $wpdb->db_server_info(),
			'Web server:      ' . ( isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : 'unknown' ),
			'HTTPS:           ' . ( is_ssl() ? 'yes' : 'no' ),
			'Language:        ' . get_locale(),
			'Timezone:        ' . wp_timezone_string(),
			'Memory limit:    ' . ini_get( 'memory_limit' ) . ' (WP_MEMORY_LIMIT ' . ( defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : '-' ) . ', WP_MAX_MEMORY_LIMIT ' . ( defined( 'WP_MAX_MEMORY_LIMIT' ) ? WP_MAX_MEMORY_LIMIT : '-' ) . ')',
			'Upload limits:   upload_max_filesize ' . ini_get( 'upload_max_filesize' ) . ', post_max_size ' . ini_get( 'post_max_size' ) . ', max_input_vars ' . ini_get( 'max_input_vars' ),
			'Max execution:   ' . ini_get( 'max_execution_time' ) . ' s',
			'Object cache:    ' . ( wp_using_ext_object_cache() ? 'external' : 'default' ),
			'Permalinks:      ' . ( get_option( 'permalink_structure' ) ? get_option( 'permalink_structure' ) : 'plain' ),
			'Theme:           ' . $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ) . ( $parent ? ' (child of ' . $parent->get( 'Name' ) . ' ' . $parent->get( 'Version' ) . ')' : '' ),
			'',
			'== Debug & config ==',
			'WP_DEBUG:        ' . ( defined( 'WP_DEBUG' ) && WP_DEBUG ? 'on' : 'off' ),
			'WP_DEBUG_LOG:    ' . ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ? 'on' : 'off' ),
			'WP_DEBUG_DISPLAY:' . ( defined( 'WP_DEBUG_DISPLAY' ) && WP_DEBUG_DISPLAY ? 'on' : 'off' ),
			'SCRIPT_DEBUG:    ' . ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? 'on' : 'off' ),
			'display_errors:  ' . ( ini_get( 'display_errors' ) ? 'on' : 'off' ),
			'WP_CACHE:        ' . ( defined( 'WP_CACHE' ) && WP_CACHE ? 'on' : 'off' ),
			'DISABLE_WP_CRON: ' . ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'on (real cron expected)' : 'off (visitor-triggered)' ),
			'AUTOMATIC UPDATES:' . ( defined( 'AUTOMATIC_UPDATER_DISABLED' ) && AUTOMATIC_UPDATER_DISABLED ? ' disabled' : ' default' ),
		);

		$stack     = \Ravnsight\Detective\Support\StackDetector::detect();
		$tool_lines = array();
		foreach ( array( 'builder' => 'Page builder', 'cache' => 'Cache', 'security' => 'Security', 'seo' => 'SEO', 'backup' => 'Backup' ) as $key => $label ) {
			$tool_lines[] = str_pad( $label . ':', 17 ) . ( '' !== $stack[ $key ] ? $stack[ $key ] : 'none detected' );
		}
		$lines[] = '';
		$lines[] = '== Detected tooling ==';
		$lines   = array_merge( $lines, $tool_lines );

		$lines[] = '';
		$lines[] = '== Active plugins ==';
		$active = \Ravnsight\Detective\Support\PluginInventory::active_basenames();
		foreach ( get_plugins() as $basename => $data ) {
			if ( in_array( $basename, $active, true ) ) {
				$cat  = \Ravnsight\Detective\Support\StackDetector::category_of( (string) $basename );
				$tag  = '' !== $cat ? ' [' . $cat . ']' : '';
				$lines[] = str_pad( substr( (string) $data['Name'], 0, 40 ), 42 ) . str_pad( (string) ( $data['Version'] ?? '' ), 12 ) . $tag;
			}
		}

		return implode( "\n", $lines );
	}

	/**
	 * A plain-text export of the errors Detective has recorded locally, ready to
	 * paste into a support request. Aimed at free / not-yet-connected sites (a
	 * connected site already streams these to Ravnsight). Unresolved first.
	 *
	 * @param int $limit Max rows to include.
	 * @return string
	 */
	public static function errors_export( $limit = 50 ) {
		$rows = \Ravnsight\Detective\Admin\Queries::timeline( 'error', '', 'severity' );

		$lines = array(
			'== Detected errors (Ravnsight Detective ' . RAVNDET_VERSION . ') ==',
			'Site:      ' . home_url(),
			'WordPress: ' . get_bloginfo( 'version' ) . ' · PHP ' . PHP_VERSION,
			'Exported:  ' . gmdate( 'Y-m-d H:i' ) . ' UTC',
			'',
		);

		if ( empty( $rows ) ) {
			$lines[] = 'No errors recorded.';

			return implode( "\n", $lines );
		}

		$shown = 0;
		foreach ( $rows as $row ) {
			if ( $shown >= (int) $limit ) {
				$lines[] = '… (' . ( count( $rows ) - $shown ) . ' more)';
				break;
			}
			++$shown;

			$sev       = strtoupper( (string) $row->severity );
			$component = (string) $row->component_id;
			if ( '' !== $component && '' !== (string) $row->component_version ) {
				$component .= ' ' . $row->component_version;
			}
			$resolved = null !== $row->resolved_detected ? ' [resolved]' : '';
			$header   = '[' . $sev . '] ' . (string) $row->type
				. ( '' !== $component ? ' · ' . $component : '' )
				. ' · ×' . (int) $row->count
				. ' · last ' . gmdate( 'Y-m-d', (int) $row->last_seen )
				. $resolved;
			$lines[]  = $header;

			$message = trim( (string) $row->message );
			if ( '' !== $message ) {
				$message   = explode( "\n", $message )[0];
				$lines[]   = '  ' . substr( $message, 0, 200 );
			}

			// The diagnosis is the point: append Detective's local "likely cause"
			// analysis so a support request carries the reasoning, not just the raw
			// error. Same correlator the dashboard shows — free, no connection needed.
			$analysis = \Ravnsight\Detective\Support\Correlator::analyze( $row );
			if ( is_array( $analysis ) && ! empty( $analysis['lines'] ) ) {
				$lines[] = '  Likely cause (' . \Ravnsight\Detective\Support\Correlator::confidence_label( (string) $analysis['confidence'] ) . '):';
				foreach ( $analysis['lines'] as $line ) {
					$lines[] = '    ' . trim( (string) ( $line['sign'] ?? '' ) . ' ' . (string) ( $line['text'] ?? '' ) );
				}
			}
		}

		return implode( "\n", $lines );
	}
}