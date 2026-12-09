<?php
/**
 * Pro backup/restore screen. All work runs chunked in the background (WP-cron)
 * and via AJAX ticks for live progress. Backups are stored on THIS server only —
 * Ravnsight never receives them.
 *
 * @package Ravnsight\Detective
 * @var array    $ravndet_status   { backups: [], restore: array|null }
 * @var int|null $ravndet_free     Free bytes on the backup volume.
 * @var bool     $ravndet_auto_db  Auto DB snapshot before updates.
 * @var string   $ravndet_nonce
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scope view variables (included into a render method), not real globals.

$ravndet_size = static function ( $bytes ) {
	$bytes = (int) $bytes;
	if ( $bytes <= 0 ) { return '—'; }
	$units = array( 'B', 'KB', 'MB', 'GB', 'TB' );
	$i = (int) floor( log( $bytes, 1024 ) );
	return round( $bytes / pow( 1024, $i ), 1 ) . ' ' . $units[ $i ];
};
?>
<div class="wrap ravndet-backups">
	<h1><?php esc_html_e( 'Backups', 'ravnsight-detective' ); ?></h1>

	<p class="description" style="max-width:52em">
		<?php esc_html_e( 'On-demand backup of the database, plugins and themes, stored on this site only (never sent to Ravnsight). WordPress core is not backed up — it is reinstalled from wordpress.org on restore. Media/uploads are not backed up: this is an update-safety net, not a full backup plugin.', 'ravnsight-detective' ); ?>
	</p>

	<?php
	$ravndet_rs = $ravndet_status['restore'] ?? null;
	if ( is_array( $ravndet_rs ) && in_array( ( $ravndet_rs['status'] ?? '' ), array( 'completed', 'rolled_back', 'failed', 'rollback_failed' ), true ) ) :
		$rs_status = $ravndet_rs['status'];
		$rs_class  = 'completed' === $rs_status ? 'notice-success' : ( 'rolled_back' === $rs_status ? 'notice-warning' : 'notice-error' );
		?>
		<div class="notice <?php echo esc_attr( $rs_class ); ?>" style="margin:1em 0">
			<p>
				<?php
				if ( 'completed' === $rs_status ) {
					esc_html_e( 'Restore completed successfully.', 'ravnsight-detective' );
				} elseif ( 'rolled_back' === $rs_status ) {
					esc_html_e( 'The restore failed, so the site was automatically rolled back to the restore point taken just before it. Nothing was lost.', 'ravnsight-detective' );
				} elseif ( 'rollback_failed' === $rs_status ) {
					esc_html_e( 'The restore failed AND the automatic rollback failed. Restore the "restore point" backup below manually, or import it via your host.', 'ravnsight-detective' );
				} else {
					esc_html_e( 'The restore was stopped before anything on the site was changed. The site is exactly as it was.', 'ravnsight-detective' );
				}
				if ( ! empty( $ravndet_rs['error'] ) ) {
					echo ' <span class="description">(' . esc_html( \Ravnsight\Detective\Pro\Backup\Messages::translate( $ravndet_rs['error'] ) ) . ')</span>';
				}
				?>
			</p>
		</div>
	<?php endif; ?>

	<?php if ( null !== $ravndet_free ) : ?>
		<p><strong><?php esc_html_e( 'Free disk space:', 'ravnsight-detective' ); ?></strong> <?php echo esc_html( $ravndet_size( $ravndet_free ) ); ?></p>
	<?php endif; ?>

	<h2><?php esc_html_e( 'Make a backup now', 'ravnsight-detective' ); ?></h2>
	<p>
		<button type="button" class="button button-primary" id="ravndet-bk-full"><?php esc_html_e( 'Full backup (database + plugins + themes)', 'ravnsight-detective' ); ?></button>
		<button type="button" class="button" id="ravndet-bk-db"><?php esc_html_e( 'Database only', 'ravnsight-detective' ); ?></button>
	</p>
	<div id="ravndet-bk-progress" style="display:none;margin:1em 0">
		<div style="background:#e2e4e7;border-radius:4px;height:18px;max-width:480px;overflow:hidden">
			<div id="ravndet-bk-bar" style="background:#2271b1;height:100%;width:0"></div>
		</div>
		<p id="ravndet-bk-label" class="description"></p>
	</div>

	<h2><?php esc_html_e( 'Automatic backups', 'ravnsight-detective' ); ?></h2>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="ravndet_backup_settings">
		<?php wp_nonce_field( 'ravndet_backup_settings' ); ?>
		<label>
			<input type="checkbox" name="auto_db" value="1" <?php checked( $ravndet_auto_db ); ?>>
			<?php esc_html_e( 'Take a database snapshot automatically before every supervised or remote update.', 'ravnsight-detective' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'Plugin and theme files are already archived for rollback by the update flow, so automatic backups only snapshot the database — the part an update can migrate irreversibly.', 'ravnsight-detective' ); ?></p>
		<p><button class="button"><?php esc_html_e( 'Save', 'ravnsight-detective' ); ?></button></p>
	</form>

	<h2><?php esc_html_e( 'Your backups', 'ravnsight-detective' ); ?></h2>
	<table class="widefat striped" id="ravndet-bk-table">
		<thead><tr>
			<th><?php esc_html_e( 'Created', 'ravnsight-detective' ); ?></th>
			<th><?php esc_html_e( 'Type', 'ravnsight-detective' ); ?></th>
			<th><?php esc_html_e( 'Size', 'ravnsight-detective' ); ?></th>
			<th><?php esc_html_e( 'Status', 'ravnsight-detective' ); ?></th>
			<th></th>
		</tr></thead>
		<tbody id="ravndet-bk-rows">
			<?php foreach ( $ravndet_status['backups'] as $b ) : ?>
				<tr>
					<td><?php echo esc_html( gmdate( 'Y-m-d H:i', (int) $b['created_at'] ) ); ?></td>
					<td><?php echo esc_html( \Ravnsight\Detective\Pro\Backup\Messages::type_label( (string) $b['type'] ) ); ?><?php
						$r = $b['reason'] ?? '';
						if ( 'auto_update' === $r ) { echo ' <span class="description">(' . esc_html__( 'auto', 'ravnsight-detective' ) . ')</span>'; }
						elseif ( 'restore_point' === $r ) { echo ' <span class="description">(' . esc_html__( 'restore point', 'ravnsight-detective' ) . ')</span>'; }
						elseif ( 'found' === $r ) { echo ' <span class="description">(' . esc_html__( 'found on disk', 'ravnsight-detective' ) . ')</span>'; }
						?></td>
					<td><?php echo esc_html( $ravndet_size( $b['file_size'] ?? 0 ) ); ?></td>
					<td>
						<?php if ( 'completed' === $b['status'] ) : ?>
							<span style="color:#008a20">✓ <?php esc_html_e( 'Ready', 'ravnsight-detective' ); ?></span>
						<?php elseif ( 'failed' === $b['status'] ) : ?>
							<span style="color:#d63638" title="<?php echo esc_attr( \Ravnsight\Detective\Pro\Backup\Messages::translate( (string) ( $b['error'] ?? '' ) ) ); ?>">✕ <?php esc_html_e( 'Failed', 'ravnsight-detective' ); ?></span>
						<?php else : ?>
							<?php echo (int) round( 100 * ( (int) $b['chunks_completed'] ) / max( 1, (int) $b['chunks_total'] ) ); ?>%
						<?php endif; ?>
					</td>
					<td>
						<?php if ( 'completed' === $b['status'] ) : ?>
							<a class="button button-small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=ravndet_backup_download&id=' . rawurlencode( $b['id'] ) ), 'ravndet_backup_download' ) ); ?>"><?php esc_html_e( 'Download', 'ravnsight-detective' ); ?></a>
							<button type="button" class="button button-small ravndet-restore" data-id="<?php echo esc_attr( $b['id'] ); ?>"><?php esc_html_e( 'Restore', 'ravnsight-detective' ); ?></button>
						<?php endif; ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline" onsubmit="return confirm('<?php echo esc_js( __( 'Delete this backup?', 'ravnsight-detective' ) ); ?>')">
							<input type="hidden" name="action" value="ravndet_backup_delete">
							<input type="hidden" name="id" value="<?php echo esc_attr( $b['id'] ); ?>">
							<?php wp_nonce_field( 'ravndet_backup_delete' ); ?>
							<button class="button button-small button-link-delete"><?php esc_html_e( 'Delete', 'ravnsight-detective' ); ?></button>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<p class="description"><?php esc_html_e( 'Restoring reinstates the database and plugin/theme files from the backup. A restore point of the current database is taken first, so a failed restore can be undone. Restore never runs by itself.', 'ravnsight-detective' ); ?></p>
	<p class="description"><?php esc_html_e( 'A restore puts back what the backup holds and removes nothing else: database tables and files that were added after the backup was made are left in place.', 'ravnsight-detective' ); ?></p>
	<p class="description"><?php esc_html_e( 'Users and passwords go back to what they were when the backup was made. You stay logged in if your account and password are the same in the backup; otherwise log in again with the password you had then.', 'ravnsight-detective' ); ?></p>
	<?php if ( is_multisite() ) : ?>
		<p class="description"><?php esc_html_e( 'On a network, a backup holds this site only: its own database tables, and on the main site also the tables the network shares (users and the list of sites). Plugin and theme files are shared by every site of the network, so restoring a full backup puts them back for all of them.', 'ravnsight-detective' ); ?></p>
	<?php endif; ?>
	<p class="description"><?php esc_html_e( 'The three newest backups of each kind are kept: the ones you make, the ones made automatically (before an update or a restore), and files found on disk.', 'ravnsight-detective' ); ?></p>
</div>

