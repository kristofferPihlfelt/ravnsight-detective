<?php
/**
 * Investigation Mode — problem-first picker + the hypothesis/evidence/confidence
 * report, a one-click safe test and a Markdown/JSON export.
 *
 * @package Ravnsight\Detective
 * @var array                                              $ravndet_playbooks   Playbook[] for the picker.
 * @var \Ravnsight\Detective\Investigation\Report|null     $ravndet_report      The result, or null.
 * @var \Ravnsight\Detective\Investigation\Playbook|null   $ravndet_selected_pb The chosen playbook, or null.
 * @var array                                              $ravndet_measure     Last page measurement (slow_page only).
 * @var array                                              $ravndet_summaries   key => {state,badge,headline,tone} for the picker.
 */

defined( 'ABSPATH' ) || exit;

use Ravnsight\Detective\Investigation\Confidence;

$ravndet_selected = $ravndet_report ? $ravndet_report->problem_key : '';
$ravndet_heading  = 'margin:18px 0 8px;font-size:13px;text-transform:uppercase;letter-spacing:.4px;color:#50575e';
$ravndet_colors   = array(
	'confirmed' => array( '#4a2f7a', '#f3effc' ),
	'observed'  => array( '#0a6b2e', '#eef7f0' ),
	'high'      => array( '#0a6b2e', '#eef7f0' ),
	'medium'    => array( '#8a6d00', '#fbf6e6' ),
	'low'       => array( '#50575e', '#f6f7f7' ),
);
?>
<div class="wrap ravndet-wrap ravndet-investigation">
	<h1><?php esc_html_e( 'Investigation', 'ravnsight-detective' ); ?></h1>
	<p class="description" style="max-width:760px"><?php esc_html_e( 'Start from the problem. Detective looks at what it has recorded, proposes the most probable cause with its evidence, and offers a safe test to confirm it. It never says "caused" until a reproducible isolation test proves it.', 'ravnsight-detective' ); ?></p>

	<h2 class="screen-reader-text"><?php esc_html_e( 'What is wrong?', 'ravnsight-detective' ); ?></h2>
	<?php
	// The picker takes the whole screen only while nothing is chosen; with a
	// problem selected it folds to one line so the report is what you see.
	if ( $ravndet_report ) :
		?>
		<details style="margin:16px 0 20px;max-width:820px">
			<summary style="cursor:pointer;font-size:13px;color:#1d2327">
				<span style="color:#50575e"><?php esc_html_e( 'Problem:', 'ravnsight-detective' ); ?></span>
				<strong><?php echo esc_html( $ravndet_report->problem_label ); ?></strong>
				<span style="color:#2271b1;margin-left:8px"><?php esc_html_e( 'Choose another problem', 'ravnsight-detective' ); ?></span>
			</summary>
	<?php endif; ?>
	<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:14px;margin:16px 0 24px">
		<?php foreach ( $ravndet_playbooks as $ravndet_pb ) : ?>
			<?php $ravndet_active = $ravndet_selected === $ravndet_pb->key(); ?>
			<a href="<?php echo esc_url( ravndet_url( 'investigation', array( 'problem' => $ravndet_pb->key() ) ) ); ?>"
				style="display:block;text-decoration:none;border:1px solid <?php echo $ravndet_active ? '#2271b1' : '#dcdcde'; ?>;background:<?php echo $ravndet_active ? '#f0f6fc' : '#fff'; ?>;border-radius:8px;padding:16px">
				<span style="display:block;font-weight:600;color:#1d2327;font-size:14px"><?php echo esc_html( $ravndet_pb->label() ); ?></span>
				<span style="display:block;margin-top:4px;color:#50575e;font-size:12px"><?php echo esc_html( $ravndet_pb->description() ); ?></span>
				<?php
				$ravndet_sum = isset( $ravndet_summaries[ $ravndet_pb->key() ] ) ? (array) $ravndet_summaries[ $ravndet_pb->key() ] : array( 'state' => 'none' );
				if ( 'situational' !== $ravndet_sum['state'] ) :
					$ravndet_sc = 'none' === $ravndet_sum['state'] ? array( '#50575e', '#f6f7f7' ) : ( $ravndet_colors[ $ravndet_sum['tone'] ?? 'low' ] ?? $ravndet_colors['low'] );
					?>
					<span style="display:flex;align-items:center;gap:6px;margin-top:10px;font-size:12px;color:#1d2327">
						<span style="flex:none;width:8px;height:8px;border-radius:50%;background:<?php echo 'none' === $ravndet_sum['state'] ? '#c3c4c7' : esc_attr( $ravndet_sc[0] ); ?>"></span>
						<?php if ( 'none' === $ravndet_sum['state'] ) : ?>
							<span style="color:#787c82"><?php esc_html_e( 'Nothing recorded right now', 'ravnsight-detective' ); ?></span>
						<?php else : ?>
							<span style="color:<?php echo esc_attr( $ravndet_sc[0] ); ?>;font-weight:600;white-space:nowrap"><?php echo esc_html( $ravndet_sum['badge'] ); ?></span>
							<span style="color:#50575e;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?php echo esc_html( wp_html_excerpt( (string) $ravndet_sum['headline'], 60, '…' ) ); ?></span>
						<?php endif; ?>
					</span>
				<?php endif; ?>
			</a>
		<?php endforeach; ?>
	</div>
	<?php if ( $ravndet_report ) : ?>
		</details>
	<?php endif; ?>

	<?php if ( $ravndet_report ) : ?>
		<?php
		$ravndet_tone  = $ravndet_report->observed && Confidence::CONFIRMED !== $ravndet_report->confidence ? 'observed' : Confidence::tone( $ravndet_report->confidence );
		$ravndet_c     = $ravndet_colors[ $ravndet_tone ];
		$ravndet_badge = $ravndet_report->badge_label();
		?>
		<div style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:20px;max-width:820px">
			<div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap">
				<div>
					<p style="margin:0 0 2px;font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:#787c82"><?php echo esc_html( $ravndet_report->problem_label ); ?></p>
					<h2 style="margin:0;font-size:18px;color:#1d2327"><?php echo esc_html( $ravndet_report->headline ); ?></h2>
				</div>
				<?php if ( '' !== $ravndet_badge ) : ?>
					<span style="white-space:nowrap;font-size:12px;font-weight:600;padding:4px 10px;border-radius:999px;color:<?php echo esc_attr( $ravndet_c[0] ); ?>;background:<?php echo esc_attr( $ravndet_c[1] ); ?>;border:1px solid <?php echo esc_attr( $ravndet_c[0] ); ?>33"><?php echo esc_html( $ravndet_badge ); ?></span>
				<?php endif; ?>
			</div>

			<h3 style="<?php echo esc_attr( $ravndet_heading ); ?>"><?php echo $ravndet_report->has_hypothesis ? esc_html__( 'Evidence', 'ravnsight-detective' ) : esc_html__( 'What was checked', 'ravnsight-detective' ); ?></h3>
			<?php if ( empty( $ravndet_report->evidence ) ) : ?>
				<p class="description"><?php esc_html_e( 'No supporting evidence recorded yet.', 'ravnsight-detective' ); ?></p>
			<?php else : ?>
				<ul style="margin:0;padding:0;list-style:none">
					<?php foreach ( $ravndet_report->evidence as $ravndet_line ) : ?>
						<?php
						$ravndet_mark = '+' === $ravndet_line['sign'] ? '✓' : ( '-' === $ravndet_line['sign'] ? '✗' : '?' );
						$ravndet_mcol = '+' === $ravndet_line['sign'] ? '#0a6b2e' : ( '-' === $ravndet_line['sign'] ? '#b32d2e' : '#8a6d00' );
						?>
						<li style="display:flex;gap:8px;padding:5px 0;font-size:13px;color:#1d2327;border-bottom:1px solid #f0f0f1">
							<span style="color:<?php echo esc_attr( $ravndet_mcol ); ?>;font-weight:700"><?php echo esc_html( $ravndet_mark ); ?></span>
							<span><?php echo esc_html( $ravndet_line['text'] ); ?>
								<?php if ( ! empty( $ravndet_line['url'] ) ) : ?>
									<a href="<?php echo esc_url( $ravndet_line['url'] ); ?>" style="white-space:nowrap;margin-left:6px;font-size:12px"><?php esc_html_e( 'Show on Timeline', 'ravnsight-detective' ); ?> →</a>
								<?php endif; ?>
							</span>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<?php if ( $ravndet_report->test ) : ?>
				<?php $ravndet_test = $ravndet_report->test; ?>
				<h3 style="<?php echo esc_attr( $ravndet_heading ); ?>"><?php esc_html_e( 'Run a safe test', 'ravnsight-detective' ); ?></h3>
				<?php if ( in_array( $ravndet_test['kind'], array( 'isolation', 'default_theme' ), true ) ) : ?>
					<p class="description" style="margin-top:0"><?php esc_html_e( 'A test runs for your admin session only, in memory — visitors always see the site as normal.', 'ravnsight-detective' ); ?></p>
				<?php endif; ?>
				<?php if ( 'isolation' === $ravndet_test['kind'] ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
						<?php wp_nonce_field( 'ravndet_admin' ); ?>
						<input type="hidden" name="action" value="ravndet_isolation_start" />
						<input type="hidden" name="plugin_slug" value="<?php echo esc_attr( $ravndet_test['slug'] ); ?>" />
						<input type="hidden" name="signal_id" value="<?php echo esc_attr( (string) $ravndet_test['signal_id'] ); ?>" />
						<button class="button button-primary"><?php echo esc_html( $ravndet_test['label'] ); ?></button>
					</form>
				<?php elseif ( 'default_theme' === $ravndet_test['kind'] ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
						<?php wp_nonce_field( 'ravndet_admin' ); ?>
						<input type="hidden" name="action" value="ravndet_isolation_default_theme" />
						<button class="button button-primary"><?php echo esc_html( $ravndet_test['label'] ); ?></button>
					</form>
				<?php elseif ( 'link' === $ravndet_test['kind'] && ! empty( $ravndet_test['url'] ) ) : ?>
					<a class="button button-primary" href="<?php echo esc_url( $ravndet_test['url'] ); ?>"><?php echo esc_html( $ravndet_test['label'] ); ?></a>
				<?php elseif ( 'measure' === $ravndet_test['kind'] ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="ravndet-measure">
						<?php wp_nonce_field( 'ravndet_admin' ); ?>
						<input type="hidden" name="action" value="ravndet_investigation_measure" />
						<input type="text" name="probe_path" value="/" class="regular-text" style="max-width:280px" placeholder="/" />
						<button class="button button-primary"><?php echo esc_html( $ravndet_test['label'] ); ?></button>
					</form>
					<?php
					$ravndet_m = isset( $ravndet_measure ) ? (array) $ravndet_measure : array();
					if ( ! empty( $ravndet_m ) ) :
						?>
						<div style="margin-top:14px;border:1px solid #dcdcde;border-radius:8px;padding:14px 16px;background:#fbfbfc">
							<?php if ( ! empty( $ravndet_m['error'] ) ) : ?>
								<p style="margin:0;color:#b32d2e"><?php echo esc_html( sprintf( /* translators: 1: path, 2: error */ __( 'Could not load %1$s: %2$s', 'ravnsight-detective' ), (string) ( $ravndet_m['path'] ?? '/' ), (string) $ravndet_m['error'] ) ); ?></p>
							<?php else : ?>
								<?php
								$ravndet_as   = (array) ( $ravndet_m['assets'] ?? array() );
								$ravndet_tot  = (int) ( $ravndet_m['total_ms'] ?? 0 );
								$ravndet_phpm = (int) ( $ravndet_m['php_ms'] ?? 0 );
								$ravndet_dbm  = isset( $ravndet_m['db_ms'] ) ? (int) $ravndet_m['db_ms'] : null;
								$ravndet_q    = (int) ( $ravndet_m['queries'] ?? 0 );
								$ravndet_dupe = (int) ( $ravndet_m['dupe_runs'] ?? 0 );
								?>
								<p style="margin:0 0 8px;font-size:12px;color:#787c82"><?php echo esc_html( sprintf( /* translators: %s: path */ __( 'Analysis of %s', 'ravnsight-detective' ), (string) ( $ravndet_m['path'] ?? '/' ) ) ); ?></p>

								<p style="margin:0 0 4px;font-size:12px;font-weight:600;color:#1d2327"><?php esc_html_e( 'Front-end weight', 'ravnsight-detective' ); ?></p>
								<div style="display:flex;flex-wrap:wrap;gap:6px 16px;font-size:12px;color:#3c434a;margin-bottom:6px">
									<span><?php esc_html_e( 'Scripts', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) ( $ravndet_as['scripts'] ?? 0 ) ); ?></strong></span>
									<span><?php esc_html_e( 'Stylesheets', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) ( $ravndet_as['styles'] ?? 0 ) ); ?></strong></span>
									<span><?php esc_html_e( 'Images', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) ( $ravndet_as['images'] ?? 0 ) ); ?></strong><?php echo ! empty( $ravndet_as['img_kb'] ) ? ' <span style="color:#646970">(' . esc_html( (string) $ravndet_as['img_kb'] ) . ' KB)</span>' : ''; ?></span>
									<?php if ( ! empty( $ravndet_as['videos'] ) ) : ?><span style="color:#8a6d00"><?php esc_html_e( 'Videos', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) $ravndet_as['videos'] ); ?></strong></span><?php endif; ?>
								</div>

								<?php if ( ! empty( $ravndet_as['broken'] ) && is_array( $ravndet_as['broken'] ) ) : ?>
									<p style="margin:8px 0 2px;font-size:12px;font-weight:600;color:#b32d2e"><?php esc_html_e( 'Broken assets (returned an error)', 'ravnsight-detective' ); ?></p>
									<ul style="margin:0 0 6px;padding-left:18px;font-size:12px">
										<?php foreach ( $ravndet_as['broken'] as $ravndet_b ) : ?>
											<li><strong><?php echo esc_html( (string) ( $ravndet_b['code'] ?? '' ) ); ?></strong> <?php echo esc_html( (string) ( $ravndet_b['type'] ?? '' ) ); ?> — <code style="font-size:11px"><?php echo esc_html( (string) ( $ravndet_b['url'] ?? '' ) ); ?></code></li>
										<?php endforeach; ?>
									</ul>
								<?php endif; ?>

								<?php if ( ! empty( $ravndet_as['heavy'] ) && is_array( $ravndet_as['heavy'] ) ) : ?>
									<p style="margin:8px 0 2px;font-size:12px;font-weight:600;color:#1d2327"><?php esc_html_e( 'Heaviest assets', 'ravnsight-detective' ); ?></p>
									<ul style="margin:0 0 6px;padding-left:18px;font-size:12px">
										<?php foreach ( $ravndet_as['heavy'] as $ravndet_h ) : ?>
											<li><strong><?php echo esc_html( (string) ( $ravndet_h['kb'] ?? 0 ) ); ?> KB</strong> <?php echo esc_html( (string) ( $ravndet_h['type'] ?? '' ) ); ?> — <code style="font-size:11px"><?php echo esc_html( (string) ( $ravndet_h['url'] ?? '' ) ); ?></code></li>
										<?php endforeach; ?>
									</ul>
								<?php elseif ( empty( $ravndet_as['broken'] ) ) : ?>
									<p style="margin:2px 0 6px;font-size:12px;color:#0a6b2e"><?php esc_html_e( 'No oversized or broken assets found on this page.', 'ravnsight-detective' ); ?></p>
								<?php endif; ?>

								<p style="margin:10px 0 4px;font-size:12px;font-weight:600;color:#1d2327"><?php esc_html_e( 'Server render', 'ravnsight-detective' ); ?></p>
								<div style="display:flex;flex-wrap:wrap;gap:6px 16px;font-size:12px;color:#3c434a">
									<span><?php esc_html_e( 'Total', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) $ravndet_tot ); ?> ms</strong></span>
									<span><?php esc_html_e( 'PHP', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) $ravndet_phpm ); ?> ms</strong></span>
									<?php if ( null !== $ravndet_dbm ) : ?><span><?php esc_html_e( 'Database', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) $ravndet_dbm ); ?> ms</strong></span><?php endif; ?>
									<span><?php esc_html_e( 'Queries', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) $ravndet_q ); ?></strong><?php echo $ravndet_dupe > 0 ? ', ' . esc_html( sprintf( /* translators: %d: count */ __( '%d duplicated', 'ravnsight-detective' ), $ravndet_dupe ) ) : ''; ?></span>
								</div>
								<?php
								$ravndet_ht = (array) ( $ravndet_m['http'] ?? array() );
								if ( ! empty( $ravndet_ht ) && (int) ( $ravndet_ht['count'] ?? 0 ) > 0 ) :
									?>
									<p style="margin:10px 0 4px;font-size:12px;font-weight:600;color:#1d2327"><?php esc_html_e( 'External HTTP calls', 'ravnsight-detective' ); ?></p>
									<div style="display:flex;flex-wrap:wrap;gap:6px 16px;font-size:12px;color:#3c434a">
										<span><?php esc_html_e( 'Calls', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) $ravndet_ht['count'] ); ?></strong></span>
										<span><?php esc_html_e( 'Total', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) ( $ravndet_ht['total_ms'] ?? 0 ) ); ?> ms</strong></span>
										<?php if ( ! empty( $ravndet_ht['failed'] ) ) : ?><span style="color:#b32d2e"><?php esc_html_e( 'Failed', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) $ravndet_ht['failed'] ); ?></strong></span><?php endif; ?>
									</div>
									<?php if ( ! empty( $ravndet_ht['slow'][0] ) ) : ?>
										<?php $ravndet_hc = $ravndet_ht['slow'][0]; ?>
										<p style="margin:4px 0 0;font-size:12px;color:#3c434a"><?php esc_html_e( 'Slowest call', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) ( $ravndet_hc['ms'] ?? 0 ) ); ?> ms</strong> — <code style="font-size:11px"><?php echo esc_html( (string) ( $ravndet_hc['url'] ?? '' ) ); ?></code></p>
									<?php endif; ?>
								<?php endif; ?>

								<?php if ( ! empty( $ravndet_m['slow'] ) && is_array( $ravndet_m['slow'] ) ) : ?>
									<?php $ravndet_sq = $ravndet_m['slow'][0]; ?>
									<p style="margin:8px 0 0;font-size:12px;color:#3c434a"><?php esc_html_e( 'Slowest query', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) ( $ravndet_sq['ms'] ?? 0 ) ); ?> ms</strong><?php echo ! empty( $ravndet_sq['blame'] ) ? ' <span style="color:#646970">(' . esc_html( (string) $ravndet_sq['blame'] ) . ')</span>' : ''; ?> — <code style="font-size:11px"><?php echo esc_html( (string) ( $ravndet_sq['sql'] ?? '' ) ); ?></code></p>
								<?php endif; ?>
							<?php endif; ?>
						</div>
					<?php endif; ?>
				<?php endif; ?>
			<?php endif; ?>

			<?php if ( $ravndet_report->has_hypothesis ) : ?>
				<h3 style="<?php echo esc_attr( $ravndet_heading ); ?>"><?php esc_html_e( 'Export', 'ravnsight-detective' ); ?></h3>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:6px">
					<?php wp_nonce_field( 'ravndet_admin' ); ?>
					<input type="hidden" name="action" value="ravndet_investigation_export" />
					<input type="hidden" name="problem" value="<?php echo esc_attr( $ravndet_report->problem_key ); ?>" />
					<input type="hidden" name="format" value="md" />
					<button class="button"><?php esc_html_e( 'Download report (Markdown)', 'ravnsight-detective' ); ?></button>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
					<?php wp_nonce_field( 'ravndet_admin' ); ?>
					<input type="hidden" name="action" value="ravndet_investigation_export" />
					<input type="hidden" name="problem" value="<?php echo esc_attr( $ravndet_report->problem_key ); ?>" />
					<input type="hidden" name="format" value="json" />
					<button class="button"><?php esc_html_e( 'Download report (JSON)', 'ravnsight-detective' ); ?></button>
				</form>
				<?php if ( ! $ravndet_report->observed ) : ?>
					<p style="margin:18px 0 0;font-size:12px;color:#787c82;font-style:italic"><?php esc_html_e( 'Correlation, not proven cause — unless confirmed by an isolation test.', 'ravnsight-detective' ); ?></p>
				<?php endif; ?>
			<?php else : ?>
				<p style="margin:18px 0 0;font-size:12px;color:#787c82;font-style:italic"><?php esc_html_e( 'Nothing recorded points at a cause, so there is no hypothesis to rate. If the problem is happening now, reproduce it once and run this again; the checklist covers what Detective cannot see from inside the site.', 'ravnsight-detective' ); ?></p>
			<?php endif; ?>
		</div>

		<?php
		$ravndet_guide  = ( isset( $ravndet_selected_pb ) && $ravndet_selected_pb ) ? (array) $ravndet_selected_pb->guide() : array();
		$ravndet_causes = (array) ( $ravndet_guide['causes'] ?? array() );
		$ravndet_check  = (array) ( $ravndet_guide['checklist'] ?? array() );
		if ( $ravndet_causes || $ravndet_check ) :
			?>
			<div style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:20px;max-width:820px;margin-top:16px">
				<?php if ( $ravndet_causes ) : ?>
					<h3 style="margin:0 0 8px;font-size:13px;text-transform:uppercase;letter-spacing:.4px;color:#50575e"><?php esc_html_e( 'What usually causes this', 'ravnsight-detective' ); ?></h3>
					<ul style="margin:0 0 6px;padding-left:18px;color:#1d2327;font-size:13px;line-height:1.5">
						<?php foreach ( $ravndet_causes as $ravndet_cause ) : ?>
							<li style="margin-bottom:4px"><?php echo esc_html( $ravndet_cause ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<?php if ( $ravndet_check ) : ?>
					<h3 style="margin:16px 0 8px;font-size:13px;text-transform:uppercase;letter-spacing:.4px;color:#50575e"><?php esc_html_e( 'Checklist', 'ravnsight-detective' ); ?></h3>
					<ul style="margin:0;padding:0;list-style:none;font-size:13px;line-height:1.5;color:#1d2327">
						<?php foreach ( $ravndet_check as $ravndet_step ) : ?>
							<li style="display:flex;gap:8px;padding:3px 0"><span style="color:#787c82">☐</span><span><?php echo esc_html( $ravndet_step ); ?></span></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>
		<?php endif; ?>
	<?php endif; ?>
</div>
