<?php
/**
 * Dashboard template.
 *
 * @package Ravnsight\Detective
 * @var array $data From Queries::dashboard().
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap ravndet-wrap">
	<?php $ravndet_b = ravndet_brand(); ?>
	<h1 style="display:flex;align-items:center;gap:12px">
		<?php if ( '' !== $ravndet_b['logo'] ) : ?><img src="<?php echo esc_url( $ravndet_b['logo'] ); ?>" alt="" style="max-height:32px;width:auto" /><?php endif; ?>
		<?php echo esc_html( $ravndet_b['name'] ); ?>
	</h1>

	<?php if ( $data['spike'] ) : ?>
		<div class="notice notice-warning"><p>
			<?php esc_html_e( 'Error spike: more errors in the last 24 hours than in the six days before them. Check the timeline — did something change right before it started?', 'ravnsight-detective' ); ?>
		</p></div>
	<?php endif; ?>

	<?php if ( isset( $_GET['ravndet_notice'] ) && 'rechecked' === $_GET['ravndet_notice'] ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag. ?>
		<div class="notice notice-success is-dismissible"><p>
			<?php
			$ravndet_n = isset( $_GET['n'] ) ? absint( $_GET['n'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo esc_html( sprintf(
				/* translators: %d = number of stale signals cleared */
				_n( 'Re-checked. %d stale signal cleared; polled checks (config, health, links) re-ran.', 'Re-checked. %d stale signals cleared; polled checks (config, health, links) re-ran.', $ravndet_n, 'ravnsight-detective' ),
				$ravndet_n
			) );
			?>
		</p></div>
	<?php endif; ?>

	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0 0 16px;display:flex;align-items:center;gap:10px;flex-wrap:wrap">
		<input type="hidden" name="action" value="ravndet_recheck" />
		<?php wp_nonce_field( 'ravndet_admin' ); ?>
		<button type="submit" class="button"><?php esc_html_e( 'Re-check now', 'ravnsight-detective' ); ?></button>
		<span style="font-size:12px;color:#6b7280"><?php esc_html_e( 'Re-runs the polled checks (config, health, links) and clears signals that have gone quiet. It cannot prove a one-off PHP/JS error is gone — only time or an isolation test can.', 'ravnsight-detective' ); ?></span>
	</form>

	<?php
		$ravndet_occ = static function ( $n ) {
			return sprintf(
				/* translators: %s = number of occurrences */
				_n( '%s occurrence', '%s occurrences', (int) $n, 'ravnsight-detective' ),
				number_format_i18n( (int) $n )
			);
		};
	?>
	<div class="ravndet-cards">
		<div class="ravndet-card <?php echo $data['critical_24h']['distinct'] > 0 ? 'is-bad' : ( $data['needs_attention'] > 0 ? 'is-warn' : '' ); ?>">
			<span class="ravndet-card-label"><?php esc_html_e( 'Needs attention, 24 h', 'ravnsight-detective' ); ?></span>
			<span class="ravndet-card-value"><?php echo esc_html( number_format_i18n( $data['needs_attention'] ) ); ?></span>
			<span class="ravndet-card-sub" style="display:block;font-size:11px;color:#6b7280;margin-top:3px;font-weight:400;"><?php esc_html_e( 'critical + warnings to look at', 'ravnsight-detective' ); ?></span>
		</div>
		<div class="ravndet-card <?php echo $data['critical_24h']['distinct'] > 0 ? 'is-bad' : ''; ?>">
			<span class="ravndet-card-label"><?php esc_html_e( 'Critical, 24 h', 'ravnsight-detective' ); ?></span>
			<span class="ravndet-card-value"><?php echo esc_html( number_format_i18n( $data['critical_24h']['distinct'] ) ); ?></span>
			<span class="ravndet-card-sub" style="display:block;font-size:11px;color:#6b7280;margin-top:3px;font-weight:400;"><?php echo esc_html( $ravndet_occ( $data['critical_24h']['occ'] ) ); ?></span>
		</div>
		<div class="ravndet-card <?php echo $data['warning_24h']['distinct'] > 0 ? 'is-warn' : ''; ?>">
			<span class="ravndet-card-label"><?php esc_html_e( 'Warnings, 24 h', 'ravnsight-detective' ); ?></span>
			<span class="ravndet-card-value"><?php echo esc_html( number_format_i18n( $data['warning_24h']['distinct'] ) ); ?></span>
			<span class="ravndet-card-sub" style="display:block;font-size:11px;color:#6b7280;margin-top:3px;font-weight:400;"><?php echo esc_html( $ravndet_occ( $data['warning_24h']['occ'] ) ); ?></span>
		</div>
		<div class="ravndet-card">
			<span class="ravndet-card-label"><?php esc_html_e( 'Notices & info, 24 h', 'ravnsight-detective' ); ?></span>
			<span class="ravndet-card-value" style="color:#6b7280"><?php echo esc_html( number_format_i18n( $data['info_24h']['distinct'] ) ); ?></span>
			<span class="ravndet-card-sub" style="display:block;font-size:11px;color:#6b7280;margin-top:3px;font-weight:400;"><?php esc_html_e( 'usually harmless', 'ravnsight-detective' ); ?></span>
		</div>
		<div class="ravndet-card">
			<span class="ravndet-card-label"><?php esc_html_e( 'Changes, 7 days', 'ravnsight-detective' ); ?></span>
			<span class="ravndet-card-value"><?php echo esc_html( number_format_i18n( $data['changes_7d'] ) ); ?></span>
		</div>
	</div>

	<?php if ( ! empty( $data['filtered_24h']['total'] ) ) : ?>
		<p style="font-size:12px;color:#6b7280;margin:-6px 0 10px">
			<?php
			echo esc_html( sprintf(
				/* translators: 1: total filtered, 2: bot 404s, 3: JS noise, 4: database probes. */
				__( 'Filtered out in the last 24 h: %1$s noise signals (%2$s bot/scanner 404s, %3$s uninformative JS errors, %4$s expected database probes).', 'ravnsight-detective' ),
				number_format_i18n( (int) $data['filtered_24h']['total'] ),
				number_format_i18n( (int) $data['filtered_24h']['links'] ),
				number_format_i18n( (int) $data['filtered_24h']['js'] ),
				number_format_i18n( (int) ( $data['filtered_24h']['db'] ?? 0 ) )
			) );
			?>
		</p>
	<?php endif; ?>

	<?php
		$ravndet_cat_labels = array(
			'fatals'      => __( 'Fatal errors', 'ravnsight-detective' ),
			'errors'      => __( 'Errors', 'ravnsight-detective' ),
			'database'    => __( 'Database', 'ravnsight-detective' ),
			'woocommerce' => __( 'WooCommerce', 'ravnsight-detective' ),
			'mail'        => __( 'E-mail', 'ravnsight-detective' ),
			'cron'        => __( 'Cron & scheduled', 'ravnsight-detective' ),
			'links_http'  => __( 'Links & HTTP', 'ravnsight-detective' ),
			'performance' => __( 'Performance', 'ravnsight-detective' ),
			'config'      => __( 'Configuration', 'ravnsight-detective' ),
			'js'          => __( 'JavaScript', 'ravnsight-detective' ),
			'abuse'       => __( 'Abuse', 'ravnsight-detective' ),
			'changes'     => __( 'Changes', 'ravnsight-detective' ),
			'notices'     => __( 'Notices & deprecations', 'ravnsight-detective' ),
		);
		$ravndet_sev_color = array( 'critical' => '#dc2626', 'warning' => '#d97706', 'info' => '#6b7280' );
	?>
	<h2 class="ravndet-h2"><?php esc_html_e( 'Problems by type, 7 days', 'ravnsight-detective' ); ?></h2>
	<?php if ( empty( $data['tiles'] ) ) : ?>
		<div class="ravndet-panel ravndet-panel-ok"><?php esc_html_e( 'No current problems in the last 7 days. Quiet is good.', 'ravnsight-detective' ); ?></div>
	<?php else : ?>
		<table class="widefat striped ravndet-table">
			<thead><tr>
				<th><?php esc_html_e( 'Type', 'ravnsight-detective' ); ?></th>
				<th><?php esc_html_e( 'Problems', 'ravnsight-detective' ); ?></th>
				<th><?php esc_html_e( 'Occurrences', 'ravnsight-detective' ); ?></th>
				<th><?php esc_html_e( 'Main source', 'ravnsight-detective' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $data['tiles'] as $ravndet_tile ) : ?>
				<tr>
					<td><span class="ravndet-dot" style="background:<?php echo esc_attr( $ravndet_sev_color[ $ravndet_tile['sev'] ] ?? '#6b7280' ); ?>"></span><?php echo esc_html( $ravndet_cat_labels[ $ravndet_tile['key'] ] ?? $ravndet_tile['key'] ); ?></td>
					<td><?php echo esc_html( number_format_i18n( $ravndet_tile['distinct'] ) ); ?></td>
					<td><?php echo esc_html( number_format_i18n( $ravndet_tile['occ'] ) ); ?></td>
					<td><?php if ( ! empty( $ravndet_tile['top'] ) ) : ?><code><?php echo esc_html( $ravndet_tile['top']['id'] ); ?></code> <span class="ravndet-faint"><?php echo esc_html( $ravndet_tile['top']['type'] ); ?></span><?php else : ?><span class="ravndet-faint">—</span><?php endif; ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p class="ravndet-table-note"><?php esc_html_e( 'Red = fatal/critical (fix fast). Amber = warnings. Grey = notices/info — usually harmless. Only problems that are still open count.', 'ravnsight-detective' ); ?></p>
	<?php endif; ?>

	<?php $ravndet_updates = count( $health['plugin_updates'] ) + count( $health['theme_updates'] ) + ( $health['core_update'] ? 1 : 0 ); ?>
	<h2 class="ravndet-h2"><?php esc_html_e( 'Needs attention', 'ravnsight-detective' ); ?></h2>
	<?php if ( 0 === $ravndet_updates && ! $health['php_old'] ) : ?>
		<div class="ravndet-panel ravndet-panel-ok"><?php esc_html_e( 'Everything is up to date: WordPress, plugins and themes are current.', 'ravnsight-detective' ); ?></div>
	<?php else : ?>
		<table class="widefat striped ravndet-table">
			<thead><tr>
				<th><?php esc_html_e( 'What', 'ravnsight-detective' ); ?></th>
				<th><?php esc_html_e( 'Installed', 'ravnsight-detective' ); ?></th>
				<th><?php esc_html_e( 'Available', 'ravnsight-detective' ); ?></th>
			</tr></thead>
			<tbody>
			<?php if ( $health['core_update'] ) : ?>
				<tr>
					<td><strong><?php esc_html_e( 'WordPress core', 'ravnsight-detective' ); ?></strong></td>
					<td><?php echo esc_html( $health['wp_version'] ); ?></td>
					<td><?php echo esc_html( $health['core_update'] ); ?> — <a href="<?php echo esc_url( admin_url( 'update-core.php' ) ); ?>"><?php esc_html_e( 'update screen', 'ravnsight-detective' ); ?></a></td>
				</tr>
			<?php endif; ?>
			<?php foreach ( $health['plugin_updates'] as $ravndet_up ) : ?>
				<tr>
					<td><?php echo esc_html( $ravndet_up['name'] ); ?> <code><?php echo esc_html( $ravndet_up['slug'] ); ?></code></td>
					<td><?php echo esc_html( $ravndet_up['current'] ); ?></td>
					<td>
						<?php echo esc_html( $ravndet_up['new'] ); ?>
						<?php if ( ! empty( $ravndet_up['no_package'] ) ) : ?>
							<strong style="color:#996800"><?php esc_html_e( '— update announced but not downloadable: the licence or subscription for this premium plugin has likely expired', 'ravnsight-detective' ); ?></strong>
						<?php else : ?>
							— <a href="<?php echo esc_url( admin_url( 'plugins.php' ) ); ?>"><?php esc_html_e( 'plugins screen', 'ravnsight-detective' ); ?></a>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			<?php foreach ( $health['theme_updates'] as $ravndet_up ) : ?>
				<tr>
					<td><?php echo esc_html( $ravndet_up['name'] ); ?> <code><?php echo esc_html( $ravndet_up['slug'] ); ?></code> (<?php esc_html_e( 'theme', 'ravnsight-detective' ); ?>)</td>
					<td><?php echo esc_html( $ravndet_up['current'] ); ?></td>
					<td><?php echo esc_html( $ravndet_up['new'] ); ?></td>
				</tr>
			<?php endforeach; ?>
			<?php if ( $health['php_old'] ) : ?>
				<tr>
					<td><strong>PHP</strong></td>
					<td><?php echo esc_html( $health['php_version'] ); ?></td>
					<td><?php esc_html_e( 'Below 8.1 — ask your host to upgrade', 'ravnsight-detective' ); ?></td>
				</tr>
			<?php endif; ?>
			</tbody>
		</table>
		<p class="description"><?php esc_html_e( 'Detective never updates anything for you — it tells you what needs doing and records what happens when you do it.', 'ravnsight-detective' ); ?></p>
	<?php endif; ?>

	<?php  ?>

	<h2 class="ravndet-h2"><?php esc_html_e( 'Server limits', 'ravnsight-detective' ); ?></h2>
	<div class="ravndet-panel">
	<p class="ravndet-panel-line">
		<?php
		echo esc_html(
			sprintf(
				/* translators: 1: memory limit, 2: upload limit, 3: post limit, 4: execution time, 5: free disk. */
				__( 'PHP memory limit %1$s · max upload %2$s (POST %3$s) · max execution %4$s s · free disk space %5$s', 'ravnsight-detective' ),
				$health['server']['memory_limit'],
				$health['server']['upload_max'],
				$health['server']['post_max'],
				(string) $health['server']['max_exec'],
				null !== $health['server']['disk_free_gb'] ? $health['server']['disk_free_gb'] . ' GB' : __( 'unknown', 'ravnsight-detective' )
			)
		);
		?>
	</p>
	<?php if ( $health['server']['memory_low'] ) : ?>
		<div class="notice notice-warning inline"><p><?php esc_html_e( 'The PHP memory limit is below 128 MB — modern themes and page builders routinely exceed that. Ask your host to raise it before it causes white screens.', 'ravnsight-detective' ); ?></p></div>
	<?php endif; ?>
	<?php if ( $health['server']['disk_low'] ) : ?>
		<div class="notice notice-error inline"><p><?php esc_html_e( 'The server is low on disk space. A full disk breaks uploads, caches, backups and database writes — often in confusing ways. Free up space or upgrade the plan now.', 'ravnsight-detective' ); ?></p></div>
	<?php endif; ?>
	</div>

	<?php
	// Same rows, same rules as the timeline (window + show-resolved settings):
	// the first problems and the first change lines, so the two screens agree.
	?>
	<h2 class="ravndet-h2"><?php esc_html_e( 'Current problems', 'ravnsight-detective' ); ?></h2>
	<?php if ( empty( $data['latest'] ) ) : ?>
		<div class="ravndet-panel ravndet-panel-ok"><p class="ravndet-panel-line"><?php esc_html_e( 'No current problems in this period.', 'ravnsight-detective' ); ?></p></div>
	<?php else : ?>
		<div class="ravndet-timeline"><?php $ravndet_signals_rows = $data['latest']; require RAVNDET_PATH . 'templates/partial-signal-rows.php'; ?></div>
	<?php endif; ?>
	<p class="ravndet-section-foot"><a class="button" href="<?php echo esc_url( ravndet_url( 'timeline' ) ); ?>"><?php esc_html_e( 'Open the full timeline', 'ravnsight-detective' ); ?></a></p>

	<h2 class="ravndet-h2"><?php esc_html_e( 'Latest changes', 'ravnsight-detective' ); ?></h2>
	<?php $ravndet_change_rows = $data['latest_changes']; require RAVNDET_PATH . 'templates/partial-change-rows.php'; ?>
	<p class="ravndet-section-foot"><a class="button" href="<?php echo esc_url( ravndet_url( 'timeline' ) . '#ravndet-changes' ); ?>"><?php esc_html_e( 'Open the changes log', 'ravnsight-detective' ); ?></a></p>

	<?php
	// AI analysis (Pro): a holistic reading of everything the platform has for this
	// site, generated server-side over the synced data. $ravndet_ai is only set on
	// a Pro-connected install.
	$ravndet_ai_resp = isset( $ravndet_ai ) ? (array) $ravndet_ai : array();
	$ravndet_ai_s    = (array) ( $ravndet_ai_resp['summary'] ?? array() );
	if ( ! empty( $ravndet_ai_resp['refused'] ) ) :
		// The platform refused this site: say why instead of an empty or failing box.
		?>
		<h2 id="ravndet-ai" class="ravndet-h2"><?php esc_html_e( 'Ravnsight AI analysis', 'ravnsight-detective' ); ?></h2>
		<div style="border:1px solid #dcdcde;border-radius:10px;background:#fff;padding:20px 22px;max-width:860px">
			<p style="margin:0;font-size:14px;line-height:1.6;color:#3c434a">
				<?php esc_html_e( 'The AI analysis needs an active Pro licence. Pro is not active on the Ravnsight account this site is connected to, so no analysis can be made right now.', 'ravnsight-detective' ); ?>
				<a href="<?php echo esc_url( ravndet_url( 'connection' ) ); ?>"><?php esc_html_e( 'See the connection', 'ravnsight-detective' ); ?></a>
			</p>
		</div>
		<?php
	elseif ( ! empty( $ravndet_ai_resp ) && ! empty( $ravndet_ai_resp['available'] ?? true ) ) :
		$ravndet_ai_conf = array(
			'confirmed' => array( '#4a2f7a', '#f3effc' ),
			'high'      => array( '#0a6b2e', '#eef7f0' ),
			'medium'    => array( '#8a6d00', '#fbf6e6' ),
			'low'       => array( '#50575e', '#f4f5f6' ),
		);
		?>
		<h2 id="ravndet-ai" class="ravndet-h2"><?php esc_html_e( 'Ravnsight AI analysis', 'ravnsight-detective' ); ?></h2>
		<?php
		$ravndet_ai_langs = array( 'sv' => 'Svenska', 'en' => 'English' );
		$ravndet_gen_loc  = (string) ( $ravndet_ai_s['locale'] ?? '' );
		$ravndet_cur_loc  = ( function_exists( 'ravndet_is_sv' ) && ravndet_is_sv() ) ? 'sv' : 'en';
		?>
		<div style="border:1px solid #dcdcde;border-radius:10px;background:#fff;padding:20px 22px;max-width:860px">
			<?php if ( ! empty( $ravndet_ai_s['health'] ) ) : ?>
				<p style="margin:0;font-size:15px;font-weight:600;line-height:1.45;color:#1d2327"><?php echo esc_html( (string) $ravndet_ai_s['health'] ); ?></p>
			<?php else : ?>
				<p style="margin:0;font-size:13px;color:#50575e"><?php esc_html_e( 'A holistic reading of everything Ravnsight has collected for this site.', 'ravnsight-detective' ); ?></p>
			<?php endif; ?>
			<?php if ( ! empty( $ravndet_ai_s ) && isset( $ravndet_ai_langs[ $ravndet_gen_loc ] ) ) : ?>
				<p style="margin:5px 0 0;font-size:11px;color:#8b929c">
					<?php
					/* translators: %s: language name */
					echo esc_html( sprintf( __( 'Generated in %s', 'ravnsight-detective' ), $ravndet_ai_langs[ $ravndet_gen_loc ] ) );
					if ( $ravndet_gen_loc !== $ravndet_cur_loc && isset( $ravndet_ai_langs[ $ravndet_cur_loc ] ) ) {
						/* translators: %s: language name */
						echo ' · ' . esc_html( sprintf( __( 'refresh will generate in %s', 'ravnsight-detective' ), $ravndet_ai_langs[ $ravndet_cur_loc ] ) );
					}
					?>
				</p>
			<?php endif; ?>

			<?php if ( ! empty( $ravndet_ai_s['summary'] ) ) : ?>
				<p style="margin:14px 0 0;font-size:14px;line-height:1.6;color:#3c434a"><?php echo esc_html( (string) $ravndet_ai_s['summary'] ); ?></p>
			<?php endif; ?>

			<?php if ( ! empty( $ravndet_ai_s['root_causes'] ) && is_array( $ravndet_ai_s['root_causes'] ) ) : ?>
				<p style="margin:18px 0 6px;font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.5px;color:#8b929c"><?php esc_html_e( 'Likely causes', 'ravnsight-detective' ); ?></p>
				<ul style="margin:0;padding:0;list-style:none">
					<?php foreach ( $ravndet_ai_s['root_causes'] as $ravndet_rc ) : ?>
						<?php $ravndet_rcc = $ravndet_ai_conf[ $ravndet_rc['confidence'] ?? 'low' ] ?? $ravndet_ai_conf['low']; ?>
						<li style="display:flex;gap:10px;align-items:flex-start;padding:5px 0">
							<span style="flex-shrink:0;margin-top:1px;font-size:10px;font-weight:600;text-transform:uppercase;padding:1px 8px;border-radius:999px;color:<?php echo esc_attr( $ravndet_rcc[0] ); ?>;background:<?php echo esc_attr( $ravndet_rcc[1] ); ?>"><?php echo esc_html( (string) ( $ravndet_rc['confidence'] ?? 'low' ) ); ?></span>
							<span style="min-width:0">
								<span style="display:block;font-size:13px;font-weight:600;color:#1d2327"><?php echo esc_html( (string) ( $ravndet_rc['title'] ?? '' ) ); ?></span>
								<?php if ( ! empty( $ravndet_rc['why'] ) ) : ?><span style="display:block;font-size:12px;color:#646970;line-height:1.5"><?php echo esc_html( (string) $ravndet_rc['why'] ); ?></span><?php endif; ?>
							</span>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<?php if ( ! empty( $ravndet_ai_s['actions'] ) && is_array( $ravndet_ai_s['actions'] ) ) : ?>
				<p style="margin:18px 0 6px;font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.5px;color:#8b929c"><?php esc_html_e( 'Recommended actions', 'ravnsight-detective' ); ?></p>
				<ul style="margin:0;padding:0;list-style:none">
					<?php foreach ( $ravndet_ai_s['actions'] as $ravndet_ac ) : ?>
						<li style="display:flex;gap:8px;font-size:13px;color:#3c434a;padding:3px 0"><span style="color:#4f72a8">→</span><span><?php echo esc_html( (string) $ravndet_ac ); ?></span></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<div style="display:flex;flex-wrap:wrap;align-items:center;gap:12px 16px;margin-top:18px;padding-top:14px;border-top:1px solid #f0f0f1">
				<?php if ( ! empty( $ravndet_ai_s ) ) : ?>
					<span style="flex:1;min-width:220px;font-size:11px;color:#8b929c;font-style:italic"><?php esc_html_e( 'AI interpretation of collected data — correlation, not proven cause unless confirmed by an isolation test.', 'ravnsight-detective' ); ?></span>
				<?php else : ?>
					<span style="flex:1;min-width:220px"></span>
				<?php endif; ?>
				<span style="font-size:11px;color:#9ca3af"><?php esc_html_e( 'Generated on ravnsight.com — up to a minute.', 'ravnsight-detective' ); ?></span>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0" onsubmit="var b=this.querySelector('button');b.disabled=true;b.textContent=<?php echo wp_json_encode( __( 'Generating…', 'ravnsight-detective' ) ); ?>;">
					<?php wp_nonce_field( 'ravndet_admin' ); ?>
					<input type="hidden" name="action" value="ravndet_ai_refresh" />
					<button class="button button-secondary"><?php echo empty( $ravndet_ai_s ) ? esc_html__( 'Generate AI analysis', 'ravnsight-detective' ) : esc_html__( 'Refresh analysis', 'ravnsight-detective' ); ?></button>
				</form>
			</div>
		</div>
	<?php endif; ?>

	<?php $ravndet_brand_d = ravndet_brand(); ?>
	<?php if ( ! $ravndet_brand_d['white_label'] ) : ?>
		<h2 class="ravndet-h2"><?php esc_html_e( 'Help &amp; documentation', 'ravnsight-detective' ); ?></h2>
		<?php $ravndet_site = function_exists( 'ravndet_api_base' ) ? ravndet_api_base() : 'https://ravnsight.com'; ?>
		<p class="description" style="max-width:720px"><?php esc_html_e( 'How Detective works, what each signal means, and how to read your timeline — with more depth on ravnsight.com.', 'ravnsight-detective' ); ?></p>
		<p>
			<a class="button" href="<?php echo esc_url( $ravndet_site . '/plugins/ravnsight-detective' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Documentation &amp; FAQ', 'ravnsight-detective' ); ?></a>
			<a class="button" href="<?php echo esc_url( $ravndet_site . ( ravndet_is_sv() ? '/kontakt' : '/contact' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Support', 'ravnsight-detective' ); ?></a>
			<a class="button" href="<?php echo esc_url( $ravndet_site ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'ravnsight.com', 'ravnsight-detective' ); ?></a>
		</p>
	<?php elseif ( '' !== $ravndet_brand_d['support'] || '' !== $ravndet_brand_d['url'] ) : ?>
		<h2 class="ravndet-h2"><?php esc_html_e( 'Support', 'ravnsight-detective' ); ?></h2>
		<p>
			<?php
			$ravndet_support = $ravndet_brand_d['support'];
			$ravndet_href    = '' !== $ravndet_support ? ( false !== strpos( $ravndet_support, '@' ) ? 'mailto:' . $ravndet_support : $ravndet_support ) : $ravndet_brand_d['url'];
			?>
			<a class="button" href="<?php echo esc_url( $ravndet_href ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $ravndet_brand_d['name'] ); ?></a>
		</p>
	<?php endif; ?>

	<?php
	// "Need technical help" — hire a Ravnsight technician. Shown in free + Pro,
	// hidden in white-label/partner builds (which define RAVNDET_BRAND_NAME).
	if ( ! defined( 'RAVNDET_BRAND_NAME' ) ) :
		$ravndet_help_slug = ravndet_is_sv() ? '/anlita-tekniker' : '/get-it-fixed';
		$ravndet_help_url  = $ravndet_site . $ravndet_help_slug . '?site=' . rawurlencode( home_url() );
		?>
		<h2 class="ravndet-h2"><?php esc_html_e( 'Need technical help?', 'ravnsight-detective' ); ?></h2>
		<p class="description" style="max-width:720px"><?php esc_html_e( 'Something broken you would rather we just fixed? A Ravnsight technician can take a look, quote a fixed price, and sort it out.', 'ravnsight-detective' ); ?></p>
		<p><a class="button button-primary" href="<?php echo esc_url( $ravndet_help_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Hire a technician', 'ravnsight-detective' ); ?></a></p>
	<?php endif; ?>
</div>
