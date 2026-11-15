<?php
/**
 * Settings template.
 *
 * @package Ravnsight\Detective
 * @var int   $retention           Retention days.
 * @var array $flags               Module flags.
 * @var bool  $delete_on_uninstall Delete data on uninstall.
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap ravndet-wrap">
	<h1><?php esc_html_e( 'Settings', 'ravnsight-detective' ); ?></h1>

	<?php if ( isset( $_GET['ravndet_notice'] ) && 'saved' === $_GET['ravndet_notice'] ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only notice code. ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'ravnsight-detective' ); ?></p></div>
	<?php endif; ?>
	<?php if ( isset( $_GET['ravndet_notice'] ) && 'dropin_installed' === $_GET['ravndet_notice'] ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only notice code. ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Drop-in installed.', 'ravnsight-detective' ); ?></p></div>
	<?php endif; ?>
	<?php if ( isset( $_GET['ravndet_notice'] ) && 'dropin_removed' === $_GET['ravndet_notice'] ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only notice code. ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Drop-in removed.', 'ravnsight-detective' ); ?></p></div>
	<?php endif; ?>
	<?php if ( isset( $_GET['ravndet_notice'] ) && 'iso_installed' === $_GET['ravndet_notice'] ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only notice code. ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Isolation loader installed. You can now run "Test without this plugin" from the timeline.', 'ravnsight-detective' ); ?></p></div>
	<?php endif; ?>
	<?php if ( isset( $_GET['ravndet_notice'] ) && 'iso_removed' === $_GET['ravndet_notice'] ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only notice code. ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Isolation loader removed.', 'ravnsight-detective' ); ?></p></div>
	<?php endif; ?>
	<?php if ( isset( $_GET['ravndet_notice'] ) && 'iso_foreign' === $_GET['ravndet_notice'] ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only notice code. ?>
		<div class="notice notice-error"><p><?php esc_html_e( 'Another ravnsight-isolation.php already exists in mu-plugins — refusing to overwrite it.', 'ravnsight-detective' ); ?></p></div>
	<?php endif; ?>
	<?php if ( isset( $_GET['ravndet_notice'] ) && 'iso_failed' === $_GET['ravndet_notice'] ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only notice code. ?>
		<div class="notice notice-error"><p><?php esc_html_e( 'Could not install the isolation loader — check that wp-content/mu-plugins is writable.', 'ravnsight-detective' ); ?></p></div>
	<?php endif; ?>
	<?php if ( isset( $_GET['ravndet_notice'] ) && 'dropin_foreign' === $_GET['ravndet_notice'] ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only notice code. ?>
		<div class="notice notice-error"><p><?php esc_html_e( 'Another fatal-error-handler.php already exists — Ravnsight Detective will not overwrite it.', 'ravnsight-detective' ); ?></p></div>
	<?php endif; ?>

	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php wp_nonce_field( 'ravndet_admin' ); ?>
		<input type="hidden" name="action" value="ravndet_save_settings">

		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="retention_days"><?php esc_html_e( 'Keep history for', 'ravnsight-detective' ); ?></label></th>
				<td>
					<input type="number" name="retention_days" id="retention_days" value="<?php echo esc_attr( (string) $retention ); ?>" min="1"
						max="90"
						class="small-text">
					<?php esc_html_e( 'days', 'ravnsight-detective' ); ?>
					<p class="description">
						<?php esc_html_e( 'Storage, not the view. Counts from the LAST time a problem occurred, so a problem that keeps happening is never removed, and an ongoing condition (stalled cron, PHP end-of-life) stays as long as it is true. What gets cleaned out is problems that stopped: they are marked resolved once they have not returned for a few days, and deleted when their last occurrence is older than this. Up to 90 days.', 'ravnsight-detective' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="timeline_window_days"><?php esc_html_e( 'Timeline shows', 'ravnsight-detective' ); ?></label></th>
				<td>
					<select name="timeline_window_days" id="timeline_window_days">
						<?php foreach ( array( 1 => __( 'the last 24 hours', 'ravnsight-detective' ), 7 => __( 'the last 7 days', 'ravnsight-detective' ), 30 => __( 'the last 30 days', 'ravnsight-detective' ), 0 => __( 'everything kept', 'ravnsight-detective' ) ) as $ravndet_w => $ravndet_wl ) : ?>
							<option value="<?php echo esc_attr( (string) $ravndet_w ); ?>" <?php selected( (int) $window, $ravndet_w ); ?>><?php echo esc_html( $ravndet_wl ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'The view, not storage. The period the timeline and the changes log open with; you can switch period on the timeline itself, and nothing is deleted by this choice.', 'ravnsight-detective' ); ?></p>
					<?php if ( (int) $window > (int) $retention || ( 0 === (int) $window && (int) $retention < 30 ) ) : ?>
						<p class="description" style="color:#8a6d00"><?php echo esc_html( sprintf( /* translators: %d: retention days */ __( 'History is kept for %d days, so the timeline can never show further back than that whatever period is chosen.', 'ravnsight-detective' ), (int) $retention ) ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Modules', 'ravnsight-detective' ); ?></th>
				<td>
					<div>
						<label><input type="checkbox" name="module_error_detective" <?php checked( $flags['error_detective'] ); ?>>
						<?php esc_html_e( 'Error Detective — record and group PHP errors', 'ravnsight-detective' ); ?></label>
					</div>
					<div>
						<label><input type="checkbox" name="module_change_detective" <?php checked( $flags['change_detective'] ); ?>>
						<?php esc_html_e( 'Change Detective — record plugin/theme/core changes and daily snapshots', 'ravnsight-detective' ); ?></label>
					</div>
					<div>
						<label><input type="checkbox" name="module_perf_detective" <?php checked( $flags['perf_detective'] ); ?>>
						<?php esc_html_e( 'Performance Detective — record slow requests, slow queries and high memory use', 'ravnsight-detective' ); ?></label>
					</div>
					<div>
						<label><input type="checkbox" name="module_js_detective" <?php checked( $flags['js_detective'] ); ?>>
						<?php esc_html_e( 'JavaScript Detective — record front-end JS errors (reports to this site\'s own REST API, never externally)', 'ravnsight-detective' ); ?></label>
					</div>
					<div>
						<label><input type="checkbox" name="module_mail_detective" <?php checked( $flags['mail_detective'] ); ?>>
						<?php esc_html_e( 'Mail Detective — record failed outgoing e-mail with the real transport error', 'ravnsight-detective' ); ?></label>
					</div>
					<?php if ( \Ravnsight\Detective\Modules\WooDetective\Module::active() ) : ?>
					<div>
						<label><input type="checkbox" name="module_woo_detective" <?php checked( $flags['woo_detective'] ); ?>>
						<?php esc_html_e( 'WooCommerce Detective — record failed orders with the payment gateway (order number only, never customer data)', 'ravnsight-detective' ); ?></label>
					</div>
					<?php endif; ?>
					<div>
						<label><input type="checkbox" name="module_cron_detective" <?php checked( $flags['cron_detective'] ); ?>>
						<?php esc_html_e( 'Cron Detective — catch a stalled WP-cron or a failing background queue (scheduled posts, e-mails and renewals that silently stop)', 'ravnsight-detective' ); ?></label>
					</div>
					<div>
						<label><input type="checkbox" name="module_health_detective" <?php checked( $flags['health_detective'] ); ?>>
						<?php esc_html_e( 'Health Detective — environment and configuration faults: debug output leaking to visitors, a dead object cache, WP-cron that never runs, autoloaded-option bloat, missed scheduled posts, an end-of-life PHP version', 'ravnsight-detective' ); ?></label>
					</div>
					<div>
						<label><input type="checkbox" name="module_http_detective" <?php checked( $flags['http_detective'] ); ?>>
						<?php esc_html_e( 'HTTP Detective — broken internal links (404), critical pages that error/redirect-loop/render blank, mixed content on HTTPS, and the site\'s own outbound API calls failing', 'ravnsight-detective' ); ?></label>
					</div>
					<div>
						<label><input type="checkbox" name="module_database_detective" <?php checked( $flags['database_detective'] ); ?>>
						<?php esc_html_e( 'Database Detective — crashed/corrupt tables, a table growing very large, and orphaned rows piling up (detection only; never repairs or cleans the database)', 'ravnsight-detective' ); ?></label>
					</div>
					<div>
						<label><input type="checkbox" name="module_abuse_detective" <?php checked( $flags['abuse_detective'] ); ?>>
						<?php esc_html_e( 'Abuse Detective — sudden spikes in spam comments or bot registrations (detection only; never blocks or deletes anything)', 'ravnsight-detective' ); ?></label>
					</div>
					<p class="description"><?php esc_html_e( 'A disabled module records nothing; existing data stays until retention removes it.', 'ravnsight-detective' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Improve diagnoses', 'ravnsight-detective' ); ?></th>
				<td>
					<?php  ?>
					<label><input type="checkbox" name="share_outcomes" <?php checked( $share_outcomes ); ?>>
					<?php esc_html_e( 'Share resolution outcomes anonymously with Ravnsight (error type, component and fix only — never your site identity, URLs or messages). Off by default; you can also choose per case.', 'ravnsight-detective' ); ?></label>
					<?php  ?>
					<?php  ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Timeline', 'ravnsight-detective' ); ?></th>
				<td>
					<label><input type="checkbox" name="timeline_show_resolved" <?php checked( ! empty( $timeline_show_resolved ) ); ?>>
					<?php esc_html_e( 'Show resolved problems in the timeline by default. Off keeps the timeline focused on current problems — you can still toggle "Show resolved" on the timeline itself.', 'ravnsight-detective' ); ?></label>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Deep query profiling', 'ravnsight-detective' ); ?></th>
				<td>
					<label><input type="checkbox" name="savequeries" <?php checked( $savequeries ); ?>>
					<?php esc_html_e( 'Enable SAVEQUERIES — slow-request signals then include the exact slow query shapes', 'ravnsight-detective' ); ?></label>
					<p class="description"><?php esc_html_e( 'WordPress then keeps every query of a request in memory. Fine for a debugging period; turn it off on very high-traffic sites when you are done.', 'ravnsight-detective' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Uninstall', 'ravnsight-detective' ); ?></th>
				<td>
					<label><input type="checkbox" name="delete_data_on_uninstall" <?php checked( $delete_on_uninstall ); ?>>
					<?php esc_html_e( 'Delete all recorded data when the plugin is uninstalled', 'ravnsight-detective' ); ?></label>
				</td>
			</tr>
			<?php  ?>
		</table>

		<?php submit_button( __( 'Save settings', 'ravnsight-detective' ) ); ?>
	</form>

	<h2><?php esc_html_e( 'Site info for support', 'ravnsight-detective' ); ?></h2>
	<p class="description"><?php esc_html_e( 'Everything a support technician asks for, ready to paste into a ticket: versions, server limits, theme and active plugins.', 'ravnsight-detective' ); ?></p>
	<textarea id="ravndet-site-info" readonly rows="12" style="width: 100%; max-width: 760px; font-family: monospace; font-size: 12px;" onclick="this.select()"><?php echo esc_textarea( $site_info ); ?></textarea>
	<p><button type="button" class="button" onclick="var t=document.getElementById('ravndet-site-info');t.select();if(navigator.clipboard){navigator.clipboard.writeText(t.value);}else{document.execCommand('copy');}this.textContent='<?php echo esc_js( __( 'Copied', 'ravnsight-detective' ) ); ?>';"><?php esc_html_e( 'Copy site info', 'ravnsight-detective' ); ?></button></p>

	<?php // Copy the recorded errors — always available (send to someone else, or when the connection is down). ?>
	<h2><?php esc_html_e( 'Copy a diagnosis bundle for support', 'ravnsight-detective' ); ?></h2>
	<p class="description" style="max-width:760px"><?php esc_html_e( 'Everything Detective has found on this site — each error with its likely cause — as plain text. Copy it into a help request so a technician sees exactly what is happening, and why.', 'ravnsight-detective' ); ?></p>
	<textarea id="ravndet-errors-export" readonly rows="12" style="width: 100%; max-width: 760px; font-family: monospace; font-size: 12px;" onclick="this.select()"><?php echo esc_textarea( $errors_export ); ?></textarea>
	<p>
		<button type="button" class="button button-secondary" onclick="var a=document.getElementById('ravndet-site-info'),b=document.getElementById('ravndet-errors-export');var all=(a?a.value:'')+'\n\n'+(b?b.value:'');if(navigator.clipboard){navigator.clipboard.writeText(all);}else{var ta=document.createElement('textarea');ta.value=all;document.body.appendChild(ta);ta.select();document.execCommand('copy');document.body.removeChild(ta);}this.textContent='<?php echo esc_js( __( 'Copied', 'ravnsight-detective' ) ); ?>';"><?php esc_html_e( 'Copy diagnosis bundle', 'ravnsight-detective' ); ?></button>
		<button type="button" class="button" onclick="var t=document.getElementById('ravndet-errors-export');t.select();if(navigator.clipboard){navigator.clipboard.writeText(t.value);}else{document.execCommand('copy');}this.textContent='<?php echo esc_js( __( 'Copied', 'ravnsight-detective' ) ); ?>';"><?php esc_html_e( 'Copy errors only', 'ravnsight-detective' ); ?></button>
		<?php
		// "Get help with these" → the hire-a-technician landing page. Hidden in
		// white-label/partner builds (which define RAVNDET_BRAND_NAME).
		if ( ! defined( 'RAVNDET_BRAND_NAME' ) ) :
			$ravndet_site      = function_exists( 'ravndet_api_base' ) ? ravndet_api_base() : 'https://ravnsight.com';
			$ravndet_help_slug = ravndet_is_sv() ? '/anlita-tekniker' : '/get-it-fixed';
			$ravndet_help_url  = $ravndet_site . $ravndet_help_slug . '?site=' . rawurlencode( home_url() );
			?>
			<a class="button button-primary" href="<?php echo esc_url( $ravndet_help_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Hire a technician', 'ravnsight-detective' ); ?></a>
		<?php endif; ?>
	</p>

	<h2><?php esc_html_e( 'Isolation testing', 'ravnsight-detective' ); ?></h2>
	<?php $ravndet_iso_status = \Ravnsight\Detective\Isolation\Session::loader_status(); ?>
	<p class="description"><?php esc_html_e( 'Test the site without a suspect plugin — for your admin session only, in memory only. Visitors always see the site exactly as normal. Sessions expire after 60 minutes, never touch the database, and can always be ended with ?ravnsight_isolation=off, the RAVNSIGHT_DISABLE_ISOLATION constant, or by removing the loader file.', 'ravnsight-detective' ); ?></p>
	<?php foreach ( \Ravnsight\Detective\Isolation\Session::cache_warnings() as $ravndet_iso_warning ) : ?>
		<div class="notice notice-warning inline"><p><?php echo esc_html( $ravndet_iso_warning ); ?></p></div>
	<?php endforeach; ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php wp_nonce_field( 'ravndet_admin' ); ?>
		<input type="hidden" name="action" value="ravndet_isolation_loader" />
		<?php if ( 'installed' === $ravndet_iso_status ) : ?>
			<p><strong><?php esc_html_e( 'Loader installed', 'ravnsight-detective' ); ?></strong> — <?php esc_html_e( 'start a test from any error row in the timeline.', 'ravnsight-detective' ); ?></p>
			<input type="hidden" name="loader_action" value="remove" />
			<button class="button"><?php esc_html_e( 'Remove loader', 'ravnsight-detective' ); ?></button>
		<?php elseif ( 'foreign' === $ravndet_iso_status ) : ?>
			<p><strong style="color:#b32d2e"><?php esc_html_e( 'A foreign ravnsight-isolation.php exists in mu-plugins — refusing to touch it.', 'ravnsight-detective' ); ?></strong></p>
		<?php else : ?>
			<input type="hidden" name="loader_action" value="install" />
			<button class="button button-primary"><?php esc_html_e( 'Install isolation loader', 'ravnsight-detective' ); ?></button>
		<?php endif; ?>
	</form>

	<h2><?php esc_html_e( 'Early fatal capture', 'ravnsight-detective' ); ?></h2>
	<?php if ( 'ours' === $dropin_status ) : ?>
		<p><span class="dashicons dashicons-yes-alt" style="color:#00a32a"></span> <?php esc_html_e( 'The fatal-error-handler drop-in is installed. Fatals that happen before plugins load are recorded too.', 'ravnsight-detective' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'ravndet_admin' ); ?>
			<input type="hidden" name="action" value="ravndet_dropin">
			<input type="hidden" name="dropin_action" value="uninstall">
			<button type="submit" class="button"><?php esc_html_e( 'Remove the drop-in', 'ravnsight-detective' ); ?></button>
		</form>
	<?php elseif ( 'foreign' === $dropin_status ) : ?>
		<p><?php esc_html_e( 'Another fatal-error-handler.php exists in wp-content. Ravnsight Detective never overwrites it — early fatals are captured by that handler instead.', 'ravnsight-detective' ); ?></p>
	<?php else : ?>
		<p class="description"><?php esc_html_e( 'Optional. Catches fatal errors that happen before plugins load (for example a parse error in another plugin). A single file in wp-content, safe to delete at any time, always hands over to the WordPress core handler.', 'ravnsight-detective' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'ravndet_admin' ); ?>
			<input type="hidden" name="action" value="ravndet_dropin">
			<input type="hidden" name="dropin_action" value="install">
			<button type="submit" class="button button-primary"><?php esc_html_e( 'Install the drop-in', 'ravnsight-detective' ); ?></button>
		</form>
	<?php endif; ?>
</div>
