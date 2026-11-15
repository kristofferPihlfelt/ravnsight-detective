<?php
/**
 * Uninstall: data is KEPT unless the user opted in to deletion.
 *
 * When opted in, this removes EVERYTHING the plugin persisted — its tables, all
 * of its options (including the cloud agent credential), every scheduled event,
 * the fatal-error drop-in, and the on-disk backup archives under uploads.
 *
 * @package Ravnsight\Detective
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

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

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- explicit opt-in cleanup of own tables/options.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}ravndet_signals" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}ravndet_snapshots" );

// Remove ALL of the plugin's options in one sweep (agent secret, cloud status,
// backup bookkeeping, rollback archives, synced state, environment, etc.).
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'ravndet_' ) . '%' ) );
// phpcs:enable

// Clear every scheduled event this plugin registers.
foreach ( array( 'ravndet_daily', 'ravndet_hourly', 'ravndet_sync', 'ravndet_sync_fast' ) as $ravndet_hook ) {
	wp_clear_scheduled_hook( $ravndet_hook );
}

// Remove on-disk backup archives (only ever inside uploads/ravnsight-backups).
if ( '' !== $ravndet_backup_root && is_dir( $ravndet_backup_root ) ) {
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
