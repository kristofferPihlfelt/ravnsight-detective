<?php
/**
 * Uninstall: data is KEPT unless the user opted in to deletion.
 *
 * Nothing at all is removed while another edition of the plugin is installed: the
 * free and the Pro edition share the tables, the options, the drop-in, the
 * isolation loader and the backups. Deleting the free copy after the switch to
 * Pro (the natural next step) must not take those away from Pro.
 *
 * When opted in, this removes EVERYTHING the plugin persisted — its tables, all
 * of its options (including the cloud agent credential), every scheduled event,
 * the fatal-error drop-in, and the on-disk backups and rollback archives under
 * uploads, on every site of a network.
 *
 * @package Ravnsight\Detective
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// The other edition may be active and have the class loaded already (same class, its own file).
if ( ! class_exists( '\\Ravnsight\\Detective\\Support\\Editions', false ) ) {
	require_once __DIR__ . '/src/Support/Editions.php';
}
if ( array() !== \Ravnsight\Detective\Support\Editions::others( WP_PLUGIN_DIR, basename( __DIR__ ) ) ) {
	return;
}

// Code files we install into wp-content are removed on delete REGARDLESS of the
// data-retention choice: leaving an orphaned drop-in or mu-loader that WordPress
// keeps loading on every request after the plugin is gone is never desirable.
// Marker-guarded so a foreign file with the same name is never touched.
$ravndet_dropin = WP_CONTENT_DIR . '/fatal-error-handler.php';
if ( file_exists( $ravndet_dropin ) && str_contains( (string) file_get_contents( $ravndet_dropin ), 'Ravnsight Detective drop-in' ) ) {
	wp_delete_file( $ravndet_dropin );
}
$ravndet_loader = ( defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins' ) . '/ravnsight-isolation.php';
if ( file_exists( $ravndet_loader ) && str_contains( (string) file_get_contents( $ravndet_loader ), 'Ravnsight Isolation Loader' ) ) {
	wp_delete_file( $ravndet_loader );
}

// DATA (tables, options, backups) is KEPT unless the user opted in to deletion.
if ( ! get_option( 'ravndet_delete_data_on_uninstall' ) ) {
	return;
}

global $wpdb;

// Resolve the backup archive directory BEFORE the options are wiped.
$ravndet_backup_root = '';
$ravndet_uploads     = wp_upload_dir();
if ( empty( $ravndet_uploads['error'] ) && ! empty( $ravndet_uploads['basedir'] ) ) {
	$ravndet_backup_root = trailingslashit( $ravndet_uploads['basedir'] ) . 'ravnsight-backups';
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- explicit opt-in cleanup of own tables/options; the prefix comes from \$wpdb (get_blog_prefix), never from input.
// On a multisite network every site has its own tables and options: clean them all,
// not only the site the plugin happened to be deleted from.
$ravndet_prefixes = array( $wpdb->prefix );
if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 5000 ) ) as $ravndet_blog_id ) {
		$ravndet_prefixes[] = $wpdb->get_blog_prefix( (int) $ravndet_blog_id );
	}
}
foreach ( array_unique( $ravndet_prefixes ) as $ravndet_prefix ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$ravndet_prefix}ravndet_signals" );
	$wpdb->query( "DROP TABLE IF EXISTS {$ravndet_prefix}ravndet_snapshots" );
	// Remove ALL of the plugin's options in one sweep (agent secret, cloud status,
	// backup bookkeeping, rollback archives, synced state, environment, etc.).
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$ravndet_prefix}options WHERE option_name LIKE %s", $wpdb->esc_like( 'ravndet_' ) . '%' ) );
	// Its transients too: they are stored under "_transient_…", which the sweep
	// above does not match, and were left behind (seen on a test network).
	foreach ( array( '_transient_ravndet_', '_transient_timeout_ravndet_', '_site_transient_ravndet_', '_site_transient_timeout_ravndet_' ) as $ravndet_like ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$ravndet_prefix}options WHERE option_name LIKE %s", $wpdb->esc_like( $ravndet_like ) . '%' ) );
	}
}
if ( is_multisite() ) {
	// On a network the site transients (the update check) live in sitemeta.
	foreach ( array( '_site_transient_ravndet_', '_site_transient_timeout_ravndet_', 'ravndet_' ) as $ravndet_like ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $wpdb->esc_like( $ravndet_like ) . '%' ) );
	}
}
// phpcs:enable

// Every site of a network has its own scheduled events and its own uploads folder.
$ravndet_blogs = is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 5000 ) ) : array( 0 );
$ravndet_roots = array( $ravndet_backup_root );
foreach ( $ravndet_blogs as $ravndet_blog_id ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $ravndet_blog_id );
	}
	// Clear every scheduled event this plugin registers.
	foreach ( array( 'ravndet_daily', 'ravndet_hourly', 'ravndet_sync', 'ravndet_sync_fast', 'ravndet_probe_retry', 'ravndet_probe_now', 'ravndet_backup_tick' ) as $ravndet_hook ) {
		wp_clear_scheduled_hook( $ravndet_hook );
	}
	$ravndet_site_uploads = wp_upload_dir( null, false );
	if ( empty( $ravndet_site_uploads['error'] ) && ! empty( $ravndet_site_uploads['basedir'] ) ) {
		$ravndet_roots[] = trailingslashit( $ravndet_site_uploads['basedir'] ) . 'ravnsight-backups';
		// The rollback archives (older versions of plugins and themes) were never removed.
		$ravndet_roots[] = trailingslashit( $ravndet_site_uploads['basedir'] ) . 'ravnsight-rollback';
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}

// Remove on-disk backups and rollback archives (only ever the plugin's own two
// folders inside an uploads directory).
foreach ( array_unique( array_filter( $ravndet_roots ) ) as $ravndet_backup_root ) {
	if ( ! is_dir( $ravndet_backup_root ) ) {
		continue;
	}
	$ravndet_rm = static function ( $dir, $self ) {
		$items = scandir( $dir );
		if ( false === $items ) {
			return;
		}
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $dir . DIRECTORY_SEPARATOR . $item;
			// Never follow a symlink out of the backup tree — remove the link itself.
			if ( is_link( $path ) ) {
				wp_delete_file( $path );
			} elseif ( is_dir( $path ) ) {
				$self( $path, $self );
			} else {
				wp_delete_file( $path );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- removing our own empty backup dir on opt-in uninstall.
		@rmdir( $dir );
	};
	$ravndet_rm( $ravndet_backup_root, $ravndet_rm );
}

