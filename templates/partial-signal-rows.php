<?php
/**
 * Shared signal list: every row expands into the full story — what
 * happened, where (file:line), who (component + version), when (first/last
 * seen + count), what it means and what to do.
 *
 * @package Ravnsight\Detective
 * @var array $ravndet_signals_rows Signal rows.
 */

defined( 'ABSPATH' ) || exit;

use Ravnsight\Detective\Support\SignalInfo;
?>
<div class="ravndet-signals">
	<?php if ( empty( $ravndet_signals_rows ) ) : ?>
		<p><?php esc_html_e( 'Nothing recorded yet. Errors and changes will appear here as they happen.', 'ravnsight-detective' ); ?></p>
	<?php else : ?>
		<?php foreach ( $ravndet_signals_rows as $ravndet_row ) : ?>
			<?php
			$ravndet_context  = json_decode( (string) $ravndet_row->context, true );
			$ravndet_guide    = SignalInfo::guidance( $ravndet_row->type );
			// JS errors store the script URL under 'source', PHP errors under 'file'.
			$ravndet_file     = isset( $ravndet_context['file'] ) ? (string) $ravndet_context['file'] : ( isset( $ravndet_context['source'] ) ? (string) $ravndet_context['source'] : '' );
			$ravndet_line     = isset( $ravndet_context['line'] ) ? (int) $ravndet_context['line'] : 0;
			$ravndet_col      = isset( $ravndet_context['col'] ) ? (int) $ravndet_context['col'] : 0;
			$ravndet_kind     = isset( $ravndet_context['kind'] ) ? (string) $ravndet_context['kind'] : '';
			$ravndet_is_error = 0 === strpos( (string) $ravndet_row->type, 'error.' );
			// State checks confirm a condition (count stays 1): "ongoing since / last checked".
			$ravndet_is_state = 0 === strpos( (string) $ravndet_row->type, 'config.' ) || in_array( (string) $ravndet_row->type, array( 'error.cron_stalled', 'error.as_failed', 'error.as_backlog', 'db.autoload_bloat', 'db.table_growth', 'db.orphan_data', 'db.table_crashed', 'content.missed_schedule' ), true );
			$ravndet_verified = isset( $ravndet_context['verified'] ) ? (string) $ravndet_context['verified'] : '';
			// Detective's own messages are stored in English (fingerprint + cloud); shown translated.
			$ravndet_message  = \Ravnsight\Detective\Support\MessageTranslator::translate( (string) $ravndet_row->type, (string) $ravndet_row->message );
			if ( 0 === strpos( (string) $ravndet_row->type, 'change.' ) ) {
				$ravndet_message = \Ravnsight\Detective\Support\MessageTranslator::change_detail( (string) $ravndet_row->type, (string) $ravndet_row->message, (string) $ravndet_row->component_id ); // the badge + code already say "Plugin updated woocommerce"
			}
			?>
			<details class="ravndet-signal ravndet-severity-<?php echo esc_attr( $ravndet_row->severity ); ?>" id="sig-<?php echo esc_attr( (string) (int) $ravndet_row->id ); ?>">
				<summary>
					<span class="ravndet-signal-badge ravndet-badge-<?php echo esc_attr( $ravndet_row->severity ); ?>"><?php echo esc_html( SignalInfo::label( $ravndet_row->type ) ); ?></span>
					<?php if ( null !== $ravndet_row->resolved_detected ) : ?>
						<span class="ravndet-signal-badge ravndet-badge-resolved">✓ <?php esc_html_e( 'Resolved', 'ravnsight-detective' ); ?></span>
					<?php elseif ( ! empty( $ravndet_row->culprit_confirmed ) ) : ?>
						<span class="ravndet-signal-badge ravndet-badge-confirmed"><?php esc_html_e( 'Culprit confirmed', 'ravnsight-detective' ); ?></span>
					<?php endif; ?>
					<?php if ( 'external' === $ravndet_kind || 'network' === $ravndet_kind ) : ?>
						<span class="ravndet-signal-badge ravndet-badge-external"><?php esc_html_e( 'External — safe to ignore', 'ravnsight-detective' ); ?></span>
					<?php elseif ( 'asset' === $ravndet_kind ) : ?>
						<span class="ravndet-signal-badge ravndet-badge-external"><?php esc_html_e( 'Missing file', 'ravnsight-detective' ); ?></span>
					<?php elseif ( 'script_url' === $ravndet_kind ) : ?>
						<span class="ravndet-signal-badge ravndet-badge-external"><?php esc_html_e( 'Script builds broken URLs', 'ravnsight-detective' ); ?></span>
					<?php elseif ( 'duplicate_insert' === $ravndet_kind ) : ?>
						<span class="ravndet-signal-badge ravndet-badge-external" title="<?php esc_attr_e( 'An INSERT hit an existing row. Plugins often do this on purpose (insert, then update on failure), so it is kept as a warning: only serious if the feature writing this row actually fails.', 'ravnsight-detective' ); ?>"><?php esc_html_e( 'Probably handled by the plugin', 'ravnsight-detective' ); ?></span>
					<?php elseif ( 'link' === $ravndet_kind ) : ?>
						<span class="ravndet-signal-badge <?php echo 'confirmed' === $ravndet_verified ? 'ravndet-badge-resolved' : 'ravndet-badge-external'; ?>"><?php echo 'confirmed' === $ravndet_verified ? esc_html__( 'Verified', 'ravnsight-detective' ) : esc_html__( 'Unverified', 'ravnsight-detective' ); ?></span>
					<?php endif; ?>
					<span class="ravndet-signal-msg"><?php echo esc_html( wp_html_excerpt( $ravndet_message, 110, '…' ) ); ?></span>
					<span class="ravndet-signal-meta">
						<?php if ( $ravndet_row->component_id ) : ?><code><?php echo esc_html( $ravndet_row->component_id ); ?></code><?php endif; ?>
						<?php if ( $ravndet_is_state ) : ?>
							<span class="ravndet-count" title="<?php esc_attr_e( 'How long this condition has been observed', 'ravnsight-detective' ); ?>"><?php
							/* translators: %s: duration. */
							echo esc_html( sprintf( __( 'ongoing %s', 'ravnsight-detective' ), human_time_diff( (int) $ravndet_row->first_seen ) ) ); ?></span>
						<?php elseif ( (int) $ravndet_row->count > 1 ) : ?>
							<span class="ravndet-count" title="<?php esc_attr_e( 'Number of occurrences grouped into this row', 'ravnsight-detective' ); ?>">×<?php echo esc_html( number_format_i18n( (int) $ravndet_row->count ) ); ?></span>
						<?php endif; ?>
						<span class="ravndet-when"><?php echo esc_html( human_time_diff( (int) $ravndet_row->last_seen ) ); ?></span>
					</span>
				</summary>
				<div class="ravndet-signal-detail">
					<p class="ravndet-full-message"><code><?php echo esc_html( $ravndet_message ); ?></code></p>

					<table class="ravndet-facts">
						<?php if ( $ravndet_file ) : ?>
							<tr>
								<th><?php esc_html_e( 'Where', 'ravnsight-detective' ); ?></th>
								<td><code><?php echo esc_html( $ravndet_file ); ?><?php echo $ravndet_line ? ':' . esc_html( (string) $ravndet_line ) : ''; ?><?php echo $ravndet_col ? ':' . esc_html( (string) $ravndet_col ) : ''; ?></code></td>
							</tr>
						<?php endif; ?>
						<?php if ( ! empty( $ravndet_context['stack'] ) ) : ?>
							<tr>
								<th><?php esc_html_e( 'Stack', 'ravnsight-detective' ); ?></th>
								<td><pre class="ravndet-stack"><?php echo esc_html( (string) $ravndet_context['stack'] ); ?></pre></td>
							</tr>
						<?php endif; ?>
						<?php if ( ! empty( $ravndet_context['slow_urls'] ) && is_array( $ravndet_context['slow_urls'] ) ) : ?>
							<tr>
								<th><?php esc_html_e( 'Slowest pages', 'ravnsight-detective' ); ?></th>
								<td>
									<?php foreach ( array_slice( $ravndet_context['slow_urls'], 0, 10 ) as $ravndet_sr ) : ?>
										<?php if ( is_array( $ravndet_sr ) && isset( $ravndet_sr['path'] ) ) : ?>
											<code><?php echo esc_html( (int) ( $ravndet_sr['ms'] ?? 0 ) . ' ms ×' . (int) ( $ravndet_sr['count'] ?? 1 ) . '  ' . (string) $ravndet_sr['path'] ); ?></code><br />
										<?php endif; ?>
									<?php endforeach; ?>
								</td>
							</tr>
						<?php endif; ?>
						<?php if ( ! empty( $ravndet_context['urls'] ) && is_array( $ravndet_context['urls'] ) ) : ?>
							<tr>
								<th><?php esc_html_e( 'Insecure resources', 'ravnsight-detective' ); ?></th>
								<td>
									<?php foreach ( array_slice( $ravndet_context['urls'], 0, 10 ) as $ravndet_u ) : ?>
										<code><?php echo esc_html( (string) $ravndet_u ); ?></code><br />
									<?php endforeach; ?>
								</td>
							</tr>
						<?php endif; ?>
						<?php if ( ! empty( $ravndet_context['table'] ) ) : ?>
							<tr>
								<th><?php esc_html_e( 'Table', 'ravnsight-detective' ); ?></th>
								<td><code><?php echo esc_html( (string) $ravndet_context['table'] ); ?></code></td>
							</tr>
						<?php endif; ?>
						<?php if ( ! empty( $ravndet_context['hooks'] ) && is_array( $ravndet_context['hooks'] ) ) : ?>
							<?php
								$ravndet_hooks_label = __( 'Overdue hooks', 'ravnsight-detective' );
								if ( 'error.as_failed' === (string) $ravndet_row->type ) {
									$ravndet_hooks_label = __( 'Failed actions', 'ravnsight-detective' );
								} elseif ( 'error.as_backlog' === (string) $ravndet_row->type ) {
									$ravndet_hooks_label = __( 'Queued actions', 'ravnsight-detective' );
								}
							?>
							<tr>
								<th><?php echo esc_html( $ravndet_hooks_label ); ?></th>
								<td><code><?php echo esc_html( implode( ', ', array_slice( array_map( 'strval', $ravndet_context['hooks'] ), 0, 10 ) ) ); ?><?php echo count( $ravndet_context['hooks'] ) > 10 ? ' …' : ''; ?></code></td>
							</tr>
						<?php endif; ?>
						<?php if ( $ravndet_row->component_id ) : ?>
							<tr>
								<th><?php esc_html_e( 'Caused by', 'ravnsight-detective' ); ?></th>
								<td>
									<code><?php echo esc_html( $ravndet_row->component_id ); ?></code>
									(<?php echo esc_html( $ravndet_row->component_type ); ?><?php echo $ravndet_row->component_version ? ' ' . esc_html( $ravndet_row->component_version ) : ''; ?>)
								</td>
							</tr>
						<?php endif; ?>
						<?php if ( ! empty( $ravndet_context['from'] ) ) : ?>
							<tr>
								<th><?php esc_html_e( 'Linked from', 'ravnsight-detective' ); ?></th>
								<td><code><?php echo esc_html( is_array( $ravndet_context['from'] ) ? implode( ', ', array_slice( array_keys( $ravndet_context['from'] ), 0, 5 ) ) : (string) $ravndet_context['from'] ); ?></code></td>
							</tr>
						<?php endif; ?>
						<?php if ( ! empty( $ravndet_context['pages'] ) && is_array( $ravndet_context['pages'] ) ) : ?>
							<tr>
								<th><?php esc_html_e( 'Seen on pages', 'ravnsight-detective' ); ?></th>
								<td><code><?php echo esc_html( implode( ', ', array_slice( array_keys( $ravndet_context['pages'] ), 0, 10 ) ) ); ?></code></td>
							</tr>
						<?php endif; ?>
						<?php if ( '' !== $ravndet_verified ) : ?>
							<?php
							$ravndet_verified_labels = array(
								'pending'   => __( 'awaiting verification — the referring page is checked within the hour', 'ravnsight-detective' ),
								'confirmed' => __( 'the link is on the page and the target returns 404', 'ravnsight-detective' ),
								'unknown'   => __( 'could not be verified (the page could not be fetched from this server)', 'ravnsight-detective' ),
							);
							?>
							<tr>
								<th><?php esc_html_e( 'Verification', 'ravnsight-detective' ); ?></th>
								<td><?php echo esc_html( $ravndet_verified_labels[ $ravndet_verified ] ?? $ravndet_verified ); ?><?php echo ! empty( $ravndet_context['stable'] ) ? ' · ' . esc_html__( 'confirmed 3 days in a row', 'ravnsight-detective' ) : ''; ?></td>
							</tr>
						<?php endif; ?>
						<tr>
							<th><?php echo $ravndet_is_state ? esc_html__( 'Ongoing since', 'ravnsight-detective' ) : esc_html__( 'First seen', 'ravnsight-detective' ); ?></th>
							<td><?php echo esc_html( wp_date( 'Y-m-d H:i', (int) $ravndet_row->first_seen ) ); ?></td>
						</tr>
						<tr>
							<th><?php echo $ravndet_is_state ? esc_html__( 'Last checked', 'ravnsight-detective' ) : esc_html__( 'Last seen', 'ravnsight-detective' ); ?></th>
							<td><?php echo esc_html( wp_date( 'Y-m-d H:i', (int) $ravndet_row->last_seen ) ); ?>
								<?php if ( ! $ravndet_is_state && (int) $ravndet_row->count > 1 ) : ?>
									— <?php
									/* translators: %s: number of occurrences. */
									echo esc_html( sprintf( __( '%s occurrences grouped into this row', 'ravnsight-detective' ), number_format_i18n( (int) $ravndet_row->count ) ) );
									?>
								<?php endif; ?>
							</td>
						</tr>
						<?php $ravndet_scope_show = ! empty( $ravndet_row->scope_local ) ? (string) $ravndet_row->scope_local : (string) $ravndet_row->scope; ?>
						<?php if ( '' !== $ravndet_scope_show ) : ?>
							<tr>
								<th><?php esc_html_e( 'On request', 'ravnsight-detective' ); ?></th>
								<td>
									<a href="<?php echo esc_url( home_url( $ravndet_scope_show ) ); ?>" target="_blank" rel="noopener"><code><?php echo esc_html( $ravndet_scope_show ); ?></code></a>
									<?php if ( ! empty( $ravndet_row->scope_local ) ) : ?>
										<span class="description"><?php esc_html_e( '(full URL stays on this site — only a masked version is ever synced)', 'ravnsight-detective' ); ?></span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endif; ?>
					</table>

					<?php $ravndet_corr = \Ravnsight\Detective\Support\Correlator::analyze( $ravndet_row ); ?>
					<?php if ( null !== $ravndet_corr ) : ?>
						<div class="ravndet-correlation ravndet-correlation-<?php echo esc_attr( $ravndet_corr['confidence'] ); ?>">
							<strong><?php esc_html_e( 'Likely cause', 'ravnsight-detective' ); ?> — <?php echo esc_html( \Ravnsight\Detective\Support\Correlator::confidence_label( $ravndet_corr['confidence'] ) ); ?></strong>
							<ul>
								<?php foreach ( $ravndet_corr['lines'] as $ravndet_corr_line ) : ?>
									<li class="ravndet-corr-<?php echo esc_attr( '+' === $ravndet_corr_line['sign'] ? 'plus' : ( '-' === $ravndet_corr_line['sign'] ? 'minus' : 'alt' ) ); ?>"><span class="ravndet-corr-mk"><?php echo esc_html( (string) $ravndet_corr_line['sign'] ); ?></span><span><?php echo esc_html( (string) $ravndet_corr_line['text'] ); ?></span></li>
								<?php endforeach; ?>
							</ul>
							<em><?php esc_html_e( 'Correlation, not proven cause.', 'ravnsight-detective' ); ?></em>
						</div>
					<?php endif; ?>
					<?php if ( ! empty( $ravndet_row->culprit_confirmed ) && null === $ravndet_row->resolved_detected ) : ?>
						<div class="ravndet-confirmed-note">
							<strong><?php esc_html_e( 'Culprit confirmed by isolation test', 'ravnsight-detective' ); ?></strong>
							<?php
							/* translators: 1: component slug, 2: date. */
							echo esc_html( sprintf( __( '%1$s was identified on %2$s — the error did not occur while it was disabled. It KEEPS affecting visitors until you update or deactivate the plugin for real. When you have fixed it, mark it resolved below.', 'ravnsight-detective' ), (string) $ravndet_row->component_id, wp_date( get_option( 'date_format' ), (int) $ravndet_row->culprit_confirmed ) ) );
							?>
						</div>
					<?php endif; ?>
					<?php if ( $ravndet_guide['what'] ) : ?>
						<div class="ravndet-guidance">
							<p><strong><?php esc_html_e( 'What this means', 'ravnsight-detective' ); ?></strong><br><?php echo esc_html( $ravndet_guide['what'] ); ?></p>
							<p><strong><?php esc_html_e( 'What to do', 'ravnsight-detective' ); ?></strong><br><?php echo esc_html( $ravndet_guide['action'] ); ?></p>
						</div>
					<?php endif; ?>

					<?php if ( 'plugin' === (string) $ravndet_row->component_type && ! empty( $ravndet_row->component_id ) && null === $ravndet_row->resolved_detected && 0 === strpos( (string) $ravndet_row->type, 'error.' ) && 'error.mail_failed' !== (string) $ravndet_row->type && class_exists( '\\Ravnsight\\Detective\\Isolation\\Session' ) && 'installed' === \Ravnsight\Detective\Isolation\Session::loader_status() && dirname( RAVNDET_BASENAME ) !== (string) $ravndet_row->component_id ) : ?>
						<div class="ravndet-isolation-cta">
							<div class="ravndet-isolation-cta-text">
								<strong><?php esc_html_e( 'Prove it with an isolation test', 'ravnsight-detective' ); ?></strong>
								<span><?php esc_html_e( 'Disables the plugin for YOUR session only (60 min) — visitors are unaffected. Reproduce the problem; the verdict is automatic.', 'ravnsight-detective' ); ?></span>
							</div>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ravndet-isolation-start">
								<?php wp_nonce_field( 'ravndet_admin' ); ?>
								<input type="hidden" name="action" value="ravndet_isolation_start" />
								<input type="hidden" name="plugin_slug" value="<?php echo esc_attr( (string) $ravndet_row->component_id ); ?>" />
								<input type="hidden" name="signal_id" value="<?php echo esc_attr( (string) $ravndet_row->id ); ?>" />
								<button class="button ravndet-test-btn">
									<?php
									/* translators: %s: plugin slug. */
									echo esc_html( sprintf( __( 'Test the site without %s', 'ravnsight-detective' ), (string) $ravndet_row->component_id ) );
									?>
								</button>
							</form>
						</div>
					<?php endif; ?>
					<?php if ( null === $ravndet_row->resolved_detected && 0 !== strpos( (string) $ravndet_row->type, 'change.' ) ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ravndet-resolve">
							<?php wp_nonce_field( 'ravndet_admin' ); ?>
							<input type="hidden" name="action" value="ravndet_resolve" />
							<input type="hidden" name="signal_id" value="<?php echo esc_attr( (string) $ravndet_row->id ); ?>" />
							<strong>✓ <?php esc_html_e( 'Problem fixed? Mark it resolved', 'ravnsight-detective' ); ?></strong>
							<?php $ravndet_suspects = null !== $ravndet_corr && ! empty( $ravndet_corr['suspects'] ) ? $ravndet_corr['suspects'] : array_filter( array( (string) $ravndet_row->component_id ) ); ?>
							<label>
								<?php esc_html_e( 'The cause was', 'ravnsight-detective' ); ?>
								<?php if ( array() === $ravndet_suspects ) : ?>
									<input type="text" name="actual_component" placeholder="<?php esc_attr_e( 'component or reason', 'ravnsight-detective' ); ?>" />
								<?php else : ?>
									<select name="actual_component" onchange="this.form.querySelector('.ravndet-other-cause').style.display = this.value === '__other' ? '' : 'none';">
										<?php foreach ( $ravndet_suspects as $ravndet_suspect ) : ?>
											<option value="<?php echo esc_attr( $ravndet_suspect ); ?>"><?php echo esc_html( $ravndet_suspect ); ?></option>
										<?php endforeach; ?>
										<option value="__other"><?php esc_html_e( 'Something else / not sure', 'ravnsight-detective' ); ?></option>
									</select>
								<?php endif; ?>
							</label>
							<?php if ( array() !== $ravndet_suspects ) : ?>
								<input type="text" name="actual_component_other" class="ravndet-other-cause" style="display:none" placeholder="<?php esc_attr_e( 'What was it?', 'ravnsight-detective' ); ?>" />
							<?php endif; ?>
							<label>
								<?php esc_html_e( 'and I fixed it by', 'ravnsight-detective' ); ?>
								<select name="fix_type">
									<option value="updated"><?php esc_html_e( 'updating it', 'ravnsight-detective' ); ?></option>
									<option value="deactivated"><?php esc_html_e( 'deactivating it', 'ravnsight-detective' ); ?></option>
									<option value="rolled_back"><?php esc_html_e( 'rolling it back', 'ravnsight-detective' ); ?></option>
									<option value="config"><?php esc_html_e( 'changing configuration', 'ravnsight-detective' ); ?></option>
									<option value="other"><?php esc_html_e( 'something else', 'ravnsight-detective' ); ?></option>
								</select>
							</label>
							<div class="ravndet-note-row">
								<input type="text" name="fix_note" maxlength="2000" placeholder="<?php esc_attr_e( 'What happened / how you fixed it (optional, stays on this site)', 'ravnsight-detective' ); ?>" />
								<button class="button"><?php esc_html_e( 'Save', 'ravnsight-detective' ); ?></button>
							</div>
							<?php  ?>
							<?php if ( ! get_option( 'ravndet_share_outcomes' ) ) : ?>
								<label class="ravndet-share">
									<input type="checkbox" name="share_outcome" value="1" />
									<?php esc_html_e( 'Share this outcome anonymously with Ravnsight to improve diagnoses (error type, component and fix only — never your site identity)', 'ravnsight-detective' ); ?>
								</label>
							<?php endif; ?>
							<?php  ?>
						</form>
					<?php elseif ( null !== $ravndet_row->resolved_detected ) : ?>
						<?php
						$ravndet_resolution = json_decode( (string) ( $ravndet_row->resolution ?? '' ), true );
						$ravndet_fix_labels = array(
							'updated'     => __( 'updated', 'ravnsight-detective' ),
							'deactivated' => __( 'deactivated', 'ravnsight-detective' ),
							'rolled_back' => __( 'rolled back', 'ravnsight-detective' ),
							'config'      => __( 'config change', 'ravnsight-detective' ),
							'other'       => __( 'other', 'ravnsight-detective' ),
						);
						?>
						<p class="ravndet-resolved-note">
							✓
							<?php if ( is_array( $ravndet_resolution ) && ! empty( $ravndet_resolution['user'] ) ) : ?>
								<?php
								/* translators: 1: fix type label, 2: date. */
								echo esc_html( sprintf( __( 'Resolved (%1$s) — marked %2$s.', 'ravnsight-detective' ), $ravndet_fix_labels[ $ravndet_resolution['fix_type'] ?? 'other' ] ?? '', wp_date( get_option( 'date_format' ), (int) ( $ravndet_resolution['at'] ?? $ravndet_row->resolved_detected ) ) ) );
								?>
							<?php else : ?>
								<?php
								/* translators: %s: date. */
								echo esc_html( sprintf( __( 'Resolved — the error went silent (detected %s).', 'ravnsight-detective' ), wp_date( get_option( 'date_format' ), (int) $ravndet_row->resolved_detected ) ) );
								?>
							<?php endif; ?>
						</p>
						<?php if ( is_array( $ravndet_resolution ) && ! empty( $ravndet_resolution['note'] ) ) : ?>
							<p class="ravndet-resolved-note" style="color:#50575e"><span style="color:#787c82"><?php esc_html_e( 'Note', 'ravnsight-detective' ); ?>:</span> <?php echo esc_html( (string) $ravndet_resolution['note'] ); ?></p>
						<?php endif; ?>
					<?php endif; ?>

					<?php if ( $ravndet_is_error && $ravndet_row->component_id && 'plugin' === $ravndet_row->component_type ) : ?>
						<p class="ravndet-copy-hint"><?php esc_html_e( 'Reporting this to the developer? Copy the full message and the Where line above — that is the exact information they need.', 'ravnsight-detective' ); ?></p>
					<?php endif; ?>

					<?php $ravndet_is_muted = isset( $ravndet_row->muted_at ) && null !== $ravndet_row->muted_at; ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ravndet-mute" style="margin-top:6px">
						<input type="hidden" name="action" value="ravndet_mute" />
						<?php wp_nonce_field( 'ravndet_admin' ); ?>
						<input type="hidden" name="fingerprint" value="<?php echo esc_attr( (string) $ravndet_row->fingerprint ); ?>" />
						<button type="submit" class="button-link" style="font-size:12px;color:#6b7280;text-decoration:none">
							<?php echo $ravndet_is_muted ? esc_html__( 'Show on timeline again', 'ravnsight-detective' ) : esc_html__( 'Hide from timeline', 'ravnsight-detective' ); ?>
						</button>
						<?php if ( ! $ravndet_is_muted ) : ?><span style="font-size:11px;color:#9ca3af"><?php esc_html_e( '(reappears if it happens again)', 'ravnsight-detective' ); ?></span><?php endif; ?>
					</form>
				</div>
			</details>
		<?php endforeach; ?>
	<?php endif; ?>
</div>
