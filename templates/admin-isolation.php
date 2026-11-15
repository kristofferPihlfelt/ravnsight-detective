<?php
/**
 * Isolation lab (Pro only — excluded from the free build): pick any plugin
 * to disable in a test session, watch the live log to see whether errors
 * keep coming, get the verdict.
 *
 * @package Ravnsight\Detective
 * @var string $iso_status   Loader status: installed|missing|foreign.
 * @var array|null $iso_session  Active session manifest or null.
 * @var array $iso_plugins  Active plugins (basename => data).
 * @var array $iso_log      Signals recorded since the session started.
 * @var bool|null $iso_verdict  true = gone, false = recurred, null = n/a.
 * @var array $iso_warnings Cache warnings.
 * @var array $iso_bisect   Bisect state (empty when idle).
 * @var array $iso_probes   Recent probe results.
 * @var array $iso_cron_run Last supervised cron run.
 * @var int   $iso_cron_due Number of currently due cron events.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template-scope view variables (included into a render method), not real globals.

use Ravnsight\Detective\Isolation\Session;
?>
<div class="wrap ravndet-wrap">
	<h1><?php esc_html_e( 'Testing tools', 'ravnsight-detective' ); ?></h1>
	<p class="description" style="max-width:820px;margin-top:-4px"><?php esc_html_e( 'Several tools for finding WHAT is wrong on your site — each independent. Isolate a plugin for your session only, run whole-site tests, measure a page, or test-run cron.', 'ravnsight-detective' ); ?></p>
	<p class="description"><?php esc_html_e( 'Disable a plugin for YOUR session only — visitors always see the site as normal. Reproduce the problem, watch the live log below, and let the data give the verdict.', 'ravnsight-detective' ); ?></p>

	<?php $ravndet_iso_notice = isset( $_GET['ravndet_notice'] ) ? sanitize_key( wp_unslash( $_GET['ravndet_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only. ?>
	<?php if ( 'iso_bisect_found' === $ravndet_iso_notice ) : ?>
		<div class="notice notice-success"><p>
			<?php
			$ravndet_culprit = isset( $_GET['culprit'] ) ? sanitize_key( wp_unslash( $_GET['culprit'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only.
			/* translators: %s: plugin slug. */
			echo esc_html( sprintf( __( 'Bisect done — the culprit is %s. Its error rows are marked "Culprit confirmed"; fix it for real and the resolution is recorded automatically.', 'ravnsight-detective' ), $ravndet_culprit ) );
			?>
		</p></div>
	<?php elseif ( 'iso_bisect_empty' === $ravndet_iso_notice ) : ?>
		<div class="notice notice-warning"><p><?php esc_html_e( 'Bisect ran out of candidates — the answers were contradictory. Reproduce more carefully and start again.', 'ravnsight-detective' ); ?></p></div>
	<?php elseif ( 'iso_no_default_theme' === $ravndet_iso_notice ) : ?>
		<div class="notice notice-warning"><p><?php esc_html_e( 'No bundled default theme (twenty*) is installed to test with.', 'ravnsight-detective' ); ?></p></div>
	<?php elseif ( 'cron_testrun_done' === $ravndet_iso_notice ) : ?>
		<?php
		$ravndet_cron_jobs = (array) ( $iso_cron_run['jobs'] ?? array() );
		$ravndet_cron_n    = count( $ravndet_cron_jobs );
		$ravndet_cron_fail = 0;
		foreach ( $ravndet_cron_jobs as $ravndet_cj ) {
			if ( empty( $ravndet_cj['ok'] ) ) {
				++$ravndet_cron_fail;
			}
		}
		?>
		<?php if ( 0 === $ravndet_cron_n ) : ?>
			<div class="notice notice-info"><p><?php esc_html_e( 'Cron test-run: no jobs were due when the run started — a due job is often picked up by normal site traffic (WordPress spawns cron on page loads) in the seconds before you click. If one is still overdue, refresh and try again.', 'ravnsight-detective' ); ?></p></div>
		<?php elseif ( 0 === $ravndet_cron_fail ) : ?>
			<div class="notice notice-success"><p><?php echo esc_html( sprintf( /* translators: %d: job count */ _n( 'Cron test-run complete: %d job ran, none crashed.', 'Cron test-run complete: %d jobs ran, none crashed.', $ravndet_cron_n, 'ravnsight-detective' ), $ravndet_cron_n ) ); ?> <a href="#ravndet-cron"><?php esc_html_e( 'See results', 'ravnsight-detective' ); ?></a></p></div>
		<?php else : ?>
			<div class="notice notice-error"><p><?php echo esc_html( sprintf( /* translators: 1: total, 2: failed */ _n( 'Cron test-run: %1$d job ran, %2$d crashed.', 'Cron test-run: %1$d jobs ran, %2$d crashed.', $ravndet_cron_n, 'ravnsight-detective' ), $ravndet_cron_n, $ravndet_cron_fail ) ); ?> <a href="#ravndet-cron"><?php esc_html_e( 'See which', 'ravnsight-detective' ); ?></a></p></div>
		<?php endif; ?>
	<?php endif; ?>
	<?php if ( 'installed' !== $iso_status ) : ?>
		<div class="notice notice-warning inline"><p>
			<?php esc_html_e( 'The isolation loader is not installed yet.', 'ravnsight-detective' ); ?>
			<a href="<?php echo esc_url( ravndet_url( 'settings' ) ); ?>"><?php esc_html_e( 'Install it under Settings → Testing tools.', 'ravnsight-detective' ); ?></a>
		</p></div>
	<?php elseif ( null !== $iso_session ) : ?>
		<?php $iso_names = implode( ', ', array_map( static fn( $b ) => strtok( (string) $b, '/' ), $iso_session['plugins'] ) ); ?>
		<div class="ravndet-card" style="border-left:4px solid <?php echo false === $iso_verdict ? '#b32d2e' : '#007017'; ?>">
			<h2 style="margin-top:0">
				<?php
				/* translators: %s: plugin names. */
				echo esc_html( sprintf( __( 'Session active: testing without %s', 'ravnsight-detective' ), $iso_names ) );
				?>
			</h2>
			<?php if ( ! empty( $iso_session['msg'] ) ) : ?>
				<p><?php esc_html_e( 'Problem under test:', 'ravnsight-detective' ); ?> <code><?php echo esc_html( (string) $iso_session['msg'] ); ?></code></p>
			<?php endif; ?>
			<p>
				<?php if ( true === $iso_verdict ) : ?>
					<strong style="color:#007017">✓ <?php esc_html_e( 'The error has not occurred in YOUR isolated session. (Other visitors still run the suspect — their hits do not count against the test.)', 'ravnsight-detective' ); ?></strong>
					<a class="button button-primary" href="<?php echo esc_url( Session::confirm_url() ); ?>"><?php esc_html_e( 'Confirm the culprit', 'ravnsight-detective' ); ?></a>
				<?php elseif ( false === $iso_verdict ) : ?>
					<strong style="color:#b32d2e">✗ <?php esc_html_e( 'The error occurred INSIDE your isolated session — this plugin is probably not the culprit. End the session and try the next suspect.', 'ravnsight-detective' ); ?></strong>
				<?php else : ?>
					<?php esc_html_e( 'Open the site and do whatever normally triggers the problem — the log below updates every 10 seconds.', 'ravnsight-detective' ); ?>
				<?php endif; ?>
			</p>
			<p>
				<a class="button" href="<?php echo esc_url( home_url( ! empty( $iso_session['scope'] ) ? (string) $iso_session['scope'] : '/' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open the site in this session', 'ravnsight-detective' ); ?></a>
				<a class="button" href="<?php echo esc_url( add_query_arg( 'ravnsight_isolation', 'off' ) ); ?>"><?php esc_html_e( 'End session', 'ravnsight-detective' ); ?></a>
			</p>
		</div>

		<?php if ( ! empty( $iso_bisect['testing'] ) ) : ?>
			<div class="ravndet-card" style="border-left:4px solid #5a2ca0">
				<h2 style="margin-top:0">
					<?php
					/* translators: 1: step number, 2: candidates left, 3: currently disabled count. */
					echo esc_html( sprintf( __( 'Conflict bisect — step %1$d: %2$d candidates left, %3$d disabled this round', 'ravnsight-detective' ), (int) ( $iso_bisect['step'] ?? 1 ), count( (array) $iso_bisect['candidates'] ), count( (array) $iso_bisect['testing'] ) ) );
					?>
				</h2>
				<p><code><?php echo esc_html( implode( ', ', array_map( static fn( $b ) => strtok( (string) $b, '/' ), (array) $iso_bisect['testing'] ) ) ); ?></code></p>
				<p><?php esc_html_e( 'Reproduce the problem now (use “Open the site in this session” above). This page refreshes every 10 seconds; the “your session” box below then tells you which button to click:', 'ravnsight-detective' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:8px">
					<?php wp_nonce_field( 'ravndet_admin' ); ?>
					<input type="hidden" name="action" value="ravndet_isolation_bisect" />
					<input type="hidden" name="bisect" value="gone" />
					<button class="button button-primary"><?php esc_html_e( 'The error is GONE', 'ravnsight-detective' ); ?></button>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:8px">
					<?php wp_nonce_field( 'ravndet_admin' ); ?>
					<input type="hidden" name="action" value="ravndet_isolation_bisect" />
					<input type="hidden" name="bisect" value="still" />
					<button class="button"><?php esc_html_e( 'The error is STILL there', 'ravnsight-detective' ); ?></button>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
					<?php wp_nonce_field( 'ravndet_admin' ); ?>
					<input type="hidden" name="action" value="ravndet_isolation_bisect" />
					<input type="hidden" name="bisect" value="abort" />
					<button class="button-link"><?php esc_html_e( 'Abort bisect', 'ravnsight-detective' ); ?></button>
				</form>
			</div>
		<?php endif; ?>

		<?php // The answer for the whole test — but only meaningful once you have reproduced in this session. ?>
		<?php if ( 0 === (int) $iso_pageviews ) : ?>
			<div class="notice notice-warning inline" style="border-left-width:4px;max-width:900px">
				<p style="margin:.6em 0"><strong>⚠ <?php esc_html_e( 'You have not opened the site in this session yet, so there is nothing to judge.', 'ravnsight-detective' ); ?></strong><br>
				<?php esc_html_e( 'Click “Open the site in this session” above and do whatever triggers the problem (the exact page — e.g. the cart or checkout). Only THEN does “GONE” mean anything: without reproducing, of course no error occurs in your session. Rows in the log below are background/other traffic and do not count.', 'ravnsight-detective' ); ?></p>
			</div>
		<?php elseif ( 0 === (int) $iso_in_yours ) : ?>
			<div class="notice notice-success inline" style="border-left-width:4px;max-width:900px">
				<p style="margin:.6em 0"><strong style="color:#007017">✓ <?php echo esc_html( sprintf( /* translators: %d: pageviews */ _n( 'You opened %d page in this session and NO error was recorded.', 'You opened %d pages in this session and NO error was recorded.', (int) $iso_pageviews, 'ravnsight-detective' ), (int) $iso_pageviews ) ); ?></strong><br>
				<?php esc_html_e( 'With these plugins disabled the problem is GONE for you. Any rows below are traffic OUTSIDE your session (your normal browser tabs without the test, or background requests) — the disabled plugins still run for those, so their errors are expected and do not count.', 'ravnsight-detective' ); ?></p>
			</div>
		<?php else : ?>
			<div class="notice notice-error inline" style="border-left-width:4px;max-width:900px">
				<p style="margin:.6em 0"><strong style="color:#b32d2e">✗ <?php echo esc_html( sprintf( /* translators: %d: count */ _n( '%d error occurred INSIDE your isolated session since the test started.', '%d errors occurred INSIDE your isolated session since the test started.', (int) $iso_in_yours, 'ravnsight-detective' ), (int) $iso_in_yours ) ); ?></strong><br>
				<?php esc_html_e( 'They are marked below with a red “in your session” badge. If your problem is among them, it is STILL there even with these plugins disabled.', 'ravnsight-detective' ); ?></p>
			</div>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Live log — since the test started', 'ravnsight-detective' ); ?></h2>
		<p class="description" style="max-width:900px"><?php esc_html_e( 'Everything the site recorded since the test started. Only rows with the red “in your session” badge come from your isolated session — those are what your answer depends on. Rows marked “outside your session” come from traffic that is NOT isolated: your other browser tabs without the test, and background/loopback requests. The disabled plugins still run there, so those errors are expected and do not count.', 'ravnsight-detective' ); ?></p>
		<?php if ( array() === $iso_log ) : ?>
			<p><em><?php esc_html_e( 'Nothing recorded since the session started — quiet so far.', 'ravnsight-detective' ); ?></em></p>
		<?php else : ?>
			<table class="widefat striped" style="max-width:900px">
				<tbody>
				<?php foreach ( $iso_log as $ravndet_lr ) : ?>
					<?php
					$ravndet_sev   = (string) $ravndet_lr->severity;
					$ravndet_dot   = 'critical' === $ravndet_sev ? '#b32d2e' : ( 'warning' === $ravndet_sev ? '#d98500' : '#3582c4' );
					$ravndet_yours = ! empty( $ravndet_lr->iso_delta ) && (int) $ravndet_lr->iso_delta > 0;
					$ravndet_excerpt = trim( strtok( (string) $ravndet_lr->message, "\n" ) );
					?>
					<tr<?php echo $ravndet_yours ? ' style="background:#fcf0f1"' : ''; ?>>
						<td style="width:12px;vertical-align:top;padding-top:12px"><span style="display:inline-block;width:9px;height:9px;border-radius:50%;background:<?php echo esc_attr( $ravndet_dot ); ?>"></span></td>
						<td>
							<div><?php echo esc_html( $ravndet_excerpt ); ?></div>
							<div style="color:#646970;font-size:12px;margin-top:2px">
								<?php echo esc_html( (string) $ravndet_lr->type ); ?>
								<?php if ( ! empty( $ravndet_lr->component_id ) ) : ?>· <code><?php echo esc_html( (string) $ravndet_lr->component_id ); ?></code><?php endif; ?>
							</div>
							<?php
							// The exact page this error happened on (owner-only raw path) — so
							// you know WHICH page to open to reproduce it in your session.
							$ravndet_pg = '';
							foreach ( array( $ravndet_lr->scope_local ?? '', $ravndet_lr->scope ?? '' ) as $ravndet_cand ) {
								$ravndet_cand = (string) $ravndet_cand;
								if ( '' !== $ravndet_cand && 0 === strpos( $ravndet_cand, '/' ) && 0 !== strpos( $ravndet_cand, '//' ) ) {
									$ravndet_pg = $ravndet_cand;
									break;
								}
							}
							?>
							<?php if ( '' !== $ravndet_pg ) : ?>
								<div style="margin-top:3px">
									<a href="<?php echo esc_url( home_url( $ravndet_pg ) ); ?>" target="_blank" rel="noopener" style="font-size:12px"><?php esc_html_e( 'Reproduce on', 'ravnsight-detective' ); ?> <code><?php echo esc_html( $ravndet_pg ); ?></code> &rarr;</a>
								</div>
							<?php endif; ?>
						</td>
						<td style="white-space:nowrap;text-align:right;vertical-align:top;font-size:12px;padding-top:12px">
							<?php if ( $ravndet_yours ) : ?>
								<span style="display:inline-block;background:#b32d2e;color:#fff;border-radius:3px;padding:1px 7px;font-weight:600">⚠ <?php echo esc_html( sprintf( /* translators: %d: count */ __( 'in your session ×%d', 'ravnsight-detective' ), (int) $ravndet_lr->iso_delta ) ); ?></span>
							<?php else : ?>
								<span style="color:#007017"><?php esc_html_e( 'outside your session', 'ravnsight-detective' ); ?></span>
							<?php endif; ?>
							<div style="color:#8c8f94;margin-top:3px"><?php echo esc_html( sprintf( /* translators: %d: count */ __( '×%d total since test', 'ravnsight-detective' ), (int) $ravndet_lr->count ) ); ?></div>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	<?php else : ?>
		<?php foreach ( $iso_warnings as $ravndet_iso_warning ) : ?>
			<div class="notice notice-warning inline"><p><?php echo esc_html( $ravndet_iso_warning ); ?></p></div>
		<?php endforeach; ?>
		<div class="ravndet-card">
			<h2 style="margin-top:0"><?php esc_html_e( 'Whole-site tests', 'ravnsight-detective' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:8px">
				<?php wp_nonce_field( 'ravndet_admin' ); ?>
				<input type="hidden" name="action" value="ravndet_isolation_bisect" />
				<input type="hidden" name="bisect" value="start" />
				<button class="button button-primary"><?php esc_html_e( 'Find the conflict (bisect)', 'ravnsight-detective' ); ?></button>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:8px">
				<?php wp_nonce_field( 'ravndet_admin' ); ?>
				<input type="hidden" name="action" value="ravndet_isolation_safe_mode" />
				<button class="button"><?php esc_html_e( 'Safe mode (all plugins off)', 'ravnsight-detective' ); ?></button>
			</form>
			<?php $ravndet_default_theme = \Ravnsight\Detective\Isolation\Session::default_theme_slug(); ?>
			<?php if ( '' !== $ravndet_default_theme ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
					<?php wp_nonce_field( 'ravndet_admin' ); ?>
					<input type="hidden" name="action" value="ravndet_isolation_default_theme" />
					<button class="button">
						<?php
						/* translators: %s: theme slug. */
						echo esc_html( sprintf( __( 'Test with default theme (%s)', 'ravnsight-detective' ), $ravndet_default_theme ) );
						?>
					</button>
				</form>
			<?php endif; ?>
			<p class="description"><?php esc_html_e( 'Bisect halves the plugin list per answer — 20 plugins take 5 rounds. Safe mode answers "does the site work at all without third-party plugins?". The theme test answers "is it the theme?". All of it for YOUR session only.', 'ravnsight-detective' ); ?></p>
		</div>

		<h2 style="margin-top:44px;padding-top:26px;border-top:1px solid #dcdcde"><?php esc_html_e( 'Start a test — pick the plugin to disable', 'ravnsight-detective' ); ?></h2>
		<table class="widefat striped ravndet-table" style="max-width:760px">
			<thead><tr><th><?php esc_html_e( 'Plugin', 'ravnsight-detective' ); ?></th><th><?php esc_html_e( 'Version', 'ravnsight-detective' ); ?></th><th></th></tr></thead>
			<tbody>
			<?php foreach ( $iso_plugins as $iso_basename => $iso_data ) : ?>
				<tr>
					<td title="<?php echo esc_attr( strtok( (string) $iso_basename, '/' ) ); ?>"><strong><?php echo esc_html( (string) $iso_data['Name'] ); ?></strong></td>
					<td><?php echo esc_html( (string) $iso_data['Version'] ); ?></td>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php wp_nonce_field( 'ravndet_admin' ); ?>
							<input type="hidden" name="action" value="ravndet_isolation_start" />
							<input type="hidden" name="plugin_slug" value="<?php echo esc_attr( strtok( (string) $iso_basename, '/' ) ); ?>" />
							<input type="hidden" name="redirect_here" value="1" />
							<button class="button"><?php esc_html_e( 'Test without this plugin', 'ravnsight-detective' ); ?></button>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
	<h2 id="ravndet-probe" style="margin-top:44px;padding-top:26px;border-top:1px solid #dcdcde"><?php esc_html_e( 'Measure a page (probe)', 'ravnsight-detective' ); ?></h2>
	<p class="description"><?php esc_html_e( 'A timed internal request with full instrumentation: total and PHP time, database time and query count, peak memory, the slowest queries and any duplicates — plus the page weight: how many scripts, stylesheets, images and videos the page loads, its heaviest assets, and any that return an error (a broken script or image). Tells you not just that a page is slow, but WHERE the cost is. Combine with an isolation session to see what a suspect plugin adds.', 'ravnsight-detective' ); ?></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ravndet-probe-form">
		<?php wp_nonce_field( 'ravndet_admin' ); ?>
		<input type="hidden" name="action" value="ravndet_probe" />
		<label><?php esc_html_e( 'Path', 'ravnsight-detective' ); ?> <input type="text" name="probe_path" value="/" style="width:280px" /></label>
		<button class="button"><?php esc_html_e( 'Measure', 'ravnsight-detective' ); ?></button>
	</form>
	<?php
	$ravndet_badge = static function ( string $level, string $text ): string {
		$colors = array( 'ok' => '#00a32a', 'warn' => '#dba617', 'bad' => '#d63638', 'muted' => '#646970' );
		return '<span style="display:inline-block;padding:1px 8px;border-radius:10px;font-size:11px;font-weight:600;color:#fff;background:' . ( $colors[ $level ] ?? '#646970' ) . '">' . esc_html( $text ) . '</span>';
	};
	// Newest measurement that actually captured metrics.
	$ravndet_latest = null;
	foreach ( array_reverse( $iso_probes ) as $ravndet_p ) {
		if ( isset( $ravndet_p['php_ms'] ) ) {
			$ravndet_latest = $ravndet_p;
			break;
		}
	}
	if ( is_array( $ravndet_latest ) ) :
		$rl        = $ravndet_latest;
		$total     = (int) ( $rl['total_ms'] ?? 0 );
		$queries   = (int) ( $rl['queries'] ?? 0 );
		$db_ms     = isset( $rl['db_ms'] ) ? (int) $rl['db_ms'] : null;
		$mem       = (float) ( $rl['mem_mb'] ?? 0 );
		$limit     = (int) ( $rl['limit_mb'] ?? 0 );
		$dupe_runs = (int) ( $rl['dupe_runs'] ?? 0 );
		$t_level   = $total <= 400 ? 'ok' : ( $total <= 1000 ? 'warn' : 'bad' );
		$t_word    = $total <= 400 ? __( 'fast', 'ravnsight-detective' ) : ( $total <= 1000 ? __( 'moderate', 'ravnsight-detective' ) : __( 'slow', 'ravnsight-detective' ) );
		$q_level   = $queries <= 60 ? 'ok' : ( $queries <= 150 ? 'warn' : 'bad' );
		$db_share  = ( $db_ms !== null && $total > 0 ) ? (int) round( $db_ms / $total * 100 ) : null;
		$mem_share = $limit > 0 ? (int) round( $mem / $limit * 100 ) : null;
		$mem_level = ( $mem_share === null ) ? 'muted' : ( $mem_share < 60 ? 'ok' : ( $mem_share < 85 ? 'warn' : 'bad' ) );
		?>
		<div style="max-width:820px;margin-top:12px;padding:14px 16px;background:#fff;border:1px solid #dcdcde;border-radius:6px">
			<p style="margin:0 0 8px"><strong><?php esc_html_e( 'Latest measurement', 'ravnsight-detective' ); ?></strong> — <code><?php echo esc_html( (string) ( $rl['path'] ?? '/' ) ); ?></code> <span style="color:#646970"><?php echo esc_html( human_time_diff( (int) $rl['at'] ) ); ?> <?php esc_html_e( 'ago', 'ravnsight-detective' ); ?></span></p>
			<div style="display:flex;flex-wrap:wrap;gap:18px;font-size:13px">
				<span><?php esc_html_e( 'Total', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) $total ); ?> ms</strong> <?php echo wp_kses_post( $ravndet_badge( $t_level, $t_word ) ); ?></span>
				<span><?php esc_html_e( 'PHP', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) ( $rl['php_ms'] ?? 0 ) ); ?> ms</strong></span>
				<?php if ( $db_ms !== null ) : ?><span><?php esc_html_e( 'Database', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) $db_ms ); ?> ms</strong><?php echo $db_share !== null ? ' <span style="color:#646970">(' . esc_html( (string) $db_share ) . '%)</span>' : ''; ?></span><?php endif; ?>
				<span><?php esc_html_e( 'Queries', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) $queries ); ?></strong> <?php echo wp_kses_post( $ravndet_badge( $q_level, $q_level === 'ok' ? __( 'normal', 'ravnsight-detective' ) : ( $q_level === 'warn' ? __( 'many', 'ravnsight-detective' ) : __( 'very many', 'ravnsight-detective' ) ) ) ); ?></span>
				<span><?php esc_html_e( 'Memory', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) $mem ); ?> MB</strong><?php echo $limit > 0 ? ' <span style="color:#646970">/ ' . esc_html( (string) $limit ) . ' MB</span> ' . wp_kses_post( $ravndet_badge( $mem_level, ( $mem_share ?? 0 ) . '%' ) ) : ''; ?></span>
				<?php if ( $dupe_runs > 0 ) : ?><span><?php esc_html_e( 'Duplicate runs', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) $dupe_runs ); ?></strong> <?php echo wp_kses_post( $ravndet_badge( $dupe_runs > 20 ? 'bad' : 'warn', $dupe_runs > 20 ? __( 'high', 'ravnsight-detective' ) : __( 'some', 'ravnsight-detective' ) ) ); ?></span><?php endif; ?>
			</div>
			<p style="margin:10px 0 0;color:#646970;font-size:12px">
				<?php
				$hints = array();
				if ( $total > 1000 ) { $hints[] = __( 'Over 1 s to render — noticeably slow.', 'ravnsight-detective' ); }
				if ( $db_share !== null && $db_share >= 50 ) { $hints[] = __( 'The database dominates — look at the slow/duplicate queries below.', 'ravnsight-detective' ); } elseif ( $db_ms !== null && $total > 600 && $db_share !== null && $db_share < 30 ) { $hints[] = __( 'Time is mostly in PHP, not the database — a plugin/theme is doing the work; isolate to find which.', 'ravnsight-detective' ); }
				if ( $queries > 150 ) { $hints[] = __( 'Very many queries — often an N+1 pattern or an uncached loop.', 'ravnsight-detective' ); }
				if ( $dupe_runs > 20 ) { $hints[] = __( 'The same queries repeat a lot — a missing cache or a loop re-fetching the same rows.', 'ravnsight-detective' ); }
				if ( $mem_share !== null && $mem_share >= 85 ) { $hints[] = __( 'Close to the memory limit — risk of fatal “allowed memory exhausted”.', 'ravnsight-detective' ); }
				if ( empty( $hints ) ) { $hints[] = __( 'Nothing stands out on this page.', 'ravnsight-detective' ); }
				echo esc_html( implode( ' ', $hints ) );
				?>
			</p>
			<?php if ( ! empty( $rl['slow'] ) && is_array( $rl['slow'] ) ) : ?>
				<p style="margin:12px 0 4px"><strong style="font-size:12px"><?php esc_html_e( 'Slowest queries', 'ravnsight-detective' ); ?></strong></p>
				<table class="widefat striped" style="font-size:12px"><tbody>
				<?php foreach ( $rl['slow'] as $ravndet_q ) : ?>
					<tr>
						<td style="width:70px;white-space:nowrap"><strong><?php echo esc_html( (string) ( $ravndet_q['ms'] ?? 0 ) ); ?> ms</strong></td>
						<td><code style="font-size:11px"><?php echo esc_html( (string) ( $ravndet_q['sql'] ?? '' ) ); ?></code><br><?php if ( ! empty( $ravndet_q['blame'] ) ) : ?><span style="display:inline-block;padding:0 6px;border-radius:8px;font-size:10px;font-weight:600;background:#eef1f5;color:#3c434a"><?php echo esc_html( (string) $ravndet_q['blame'] ); ?></span> <?php endif; ?><?php echo ! empty( $ravndet_q['caller'] ) ? '<span style="color:#646970;font-size:11px">' . esc_html( (string) $ravndet_q['caller'] ) . '</span>' : ''; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody></table>
			<?php endif; ?>
			<?php if ( ! empty( $rl['dupes'] ) && is_array( $rl['dupes'] ) ) : ?>
				<p style="margin:12px 0 4px"><strong style="font-size:12px"><?php esc_html_e( 'Duplicated queries', 'ravnsight-detective' ); ?></strong> <span style="color:#646970;font-size:11px"><?php esc_html_e( 'run more than once', 'ravnsight-detective' ); ?></span></p>
				<table class="widefat striped" style="font-size:12px"><tbody>
				<?php foreach ( $rl['dupes'] as $ravndet_d ) : ?>
					<tr>
						<td style="width:60px;white-space:nowrap"><strong>&times;<?php echo esc_html( (string) ( $ravndet_d['n'] ?? 0 ) ); ?></strong></td>
						<td style="width:70px;white-space:nowrap"><?php echo esc_html( (string) ( $ravndet_d['ms'] ?? 0 ) ); ?> ms</td>
						<td><?php if ( ! empty( $ravndet_d['blame'] ) ) : ?><span style="display:inline-block;padding:0 6px;border-radius:8px;font-size:10px;font-weight:600;background:#eef1f5;color:#3c434a"><?php echo esc_html( (string) $ravndet_d['blame'] ); ?></span> <?php endif; ?><code style="font-size:11px"><?php echo esc_html( (string) ( $ravndet_d['sql'] ?? '' ) ); ?></code></td>
					</tr>
				<?php endforeach; ?>
				</tbody></table>
			<?php endif; ?>

			<?php if ( ! empty( $rl['assets'] ) && is_array( $rl['assets'] ) ) : ?>
				<?php $ravndet_as = $rl['assets']; ?>
				<p style="margin:14px 0 4px"><strong style="font-size:12px"><?php esc_html_e( 'Page weight', 'ravnsight-detective' ); ?></strong></p>
				<div style="display:flex;flex-wrap:wrap;gap:8px 18px;font-size:12px;color:#3c434a">
					<span><?php esc_html_e( 'Scripts', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) ( $ravndet_as['scripts'] ?? 0 ) ); ?></strong></span>
					<span><?php esc_html_e( 'Stylesheets', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) ( $ravndet_as['styles'] ?? 0 ) ); ?></strong></span>
					<span><?php esc_html_e( 'Images', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) ( $ravndet_as['images'] ?? 0 ) ); ?></strong><?php echo ! empty( $ravndet_as['img_kb'] ) ? ' <span style="color:#646970">(' . esc_html( (string) $ravndet_as['img_kb'] ) . ' KB ' . esc_html__( 'sampled', 'ravnsight-detective' ) . ')</span>' : ''; ?></span>
					<?php if ( ! empty( $ravndet_as['videos'] ) ) : ?><span style="color:#8a6d00"><?php esc_html_e( 'Videos', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) $ravndet_as['videos'] ); ?></strong></span><?php endif; ?>
				</div>

				<?php if ( ! empty( $ravndet_as['broken'] ) && is_array( $ravndet_as['broken'] ) ) : ?>
					<p style="margin:12px 0 4px"><strong style="font-size:12px;color:#b32d2e"><?php esc_html_e( 'Broken assets (returned an error)', 'ravnsight-detective' ); ?></strong></p>
					<ul style="margin:0;padding-left:18px;font-size:12px;color:#1d2327">
						<?php foreach ( $ravndet_as['broken'] as $ravndet_b ) : ?>
							<li><strong><?php echo esc_html( (string) ( $ravndet_b['code'] ?? '' ) ); ?></strong> <?php echo esc_html( (string) ( $ravndet_b['type'] ?? '' ) ); ?> — <code style="font-size:11px"><?php echo esc_html( (string) ( $ravndet_b['url'] ?? '' ) ); ?></code></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>

				<?php if ( ! empty( $ravndet_as['heavy'] ) && is_array( $ravndet_as['heavy'] ) ) : ?>
					<p style="margin:12px 0 4px"><strong style="font-size:12px"><?php esc_html_e( 'Heaviest assets', 'ravnsight-detective' ); ?></strong></p>
					<table class="widefat striped" style="font-size:12px"><tbody>
					<?php foreach ( $ravndet_as['heavy'] as $ravndet_h ) : ?>
						<tr>
							<td style="width:80px;white-space:nowrap"><strong><?php echo esc_html( (string) ( $ravndet_h['kb'] ?? 0 ) ); ?> KB</strong></td>
							<td style="width:70px"><?php echo esc_html( (string) ( $ravndet_h['type'] ?? '' ) ); ?></td>
							<td><code style="font-size:11px"><?php echo esc_html( (string) ( $ravndet_h['url'] ?? '' ) ); ?></code></td>
						</tr>
					<?php endforeach; ?>
					</tbody></table>
				<?php endif; ?>
			<?php endif; ?>

			<?php if ( ! empty( $rl['http'] ) && is_array( $rl['http'] ) && (int) ( $rl['http']['count'] ?? 0 ) > 0 ) : ?>
				<?php $ravndet_ht = $rl['http']; ?>
				<p style="margin:14px 0 4px"><strong style="font-size:12px"><?php esc_html_e( 'External HTTP calls', 'ravnsight-detective' ); ?></strong> <span style="color:#646970;font-size:11px"><?php esc_html_e( 'requests the page made to other servers', 'ravnsight-detective' ); ?></span></p>
				<div style="display:flex;flex-wrap:wrap;gap:8px 18px;font-size:12px;color:#3c434a;margin-bottom:6px">
					<span><?php esc_html_e( 'Calls', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) $ravndet_ht['count'] ); ?></strong></span>
					<span><?php esc_html_e( 'Total', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) ( $ravndet_ht['total_ms'] ?? 0 ) ); ?> ms</strong></span>
					<?php if ( ! empty( $ravndet_ht['failed'] ) ) : ?><span style="color:#b32d2e"><?php esc_html_e( 'Failed', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( (string) $ravndet_ht['failed'] ); ?></strong></span><?php endif; ?>
				</div>
				<?php if ( ! empty( $ravndet_ht['slow'] ) && is_array( $ravndet_ht['slow'] ) ) : ?>
					<table class="widefat striped" style="font-size:12px"><tbody>
					<?php foreach ( $ravndet_ht['slow'] as $ravndet_hc ) : ?>
						<tr>
							<td style="width:70px;white-space:nowrap"><strong><?php echo esc_html( (string) ( $ravndet_hc['ms'] ?? 0 ) ); ?> ms</strong></td>
							<td style="width:60px"><?php $ravndet_hcode = (int) ( $ravndet_hc['code'] ?? 0 ); echo $ravndet_hcode ? esc_html( (string) $ravndet_hcode ) : '<span style="color:#b32d2e">err</span>'; ?></td>
							<td><code style="font-size:11px"><?php echo esc_html( (string) ( $ravndet_hc['url'] ?? '' ) ); ?></code><?php if ( ! empty( $ravndet_hc['error'] ) ) : ?> <span style="color:#b32d2e"><?php echo esc_html( (string) $ravndet_hc['error'] ); ?></span><?php endif; ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody></table>
				<?php endif; ?>
			<?php endif; ?>
		</div>
	<?php endif; ?>
	<?php if ( array() !== $iso_probes ) : ?>
		<p style="margin:14px 0 4px;color:#646970;font-size:12px"><?php esc_html_e( 'Recent measurements', 'ravnsight-detective' ); ?></p>
		<table class="widefat striped ravndet-table" style="max-width:820px">
			<thead><tr><th><?php esc_html_e( 'Path', 'ravnsight-detective' ); ?></th><th><?php esc_html_e( 'Status', 'ravnsight-detective' ); ?></th><th><?php esc_html_e( 'Total', 'ravnsight-detective' ); ?></th><th>PHP</th><th><?php esc_html_e( 'DB', 'ravnsight-detective' ); ?></th><th><?php esc_html_e( 'Queries', 'ravnsight-detective' ); ?></th><th><?php esc_html_e( 'Memory', 'ravnsight-detective' ); ?></th><th><?php esc_html_e( 'When', 'ravnsight-detective' ); ?></th></tr></thead>
			<tbody>
			<?php foreach ( array_reverse( $iso_probes ) as $ravndet_probe ) : ?>
				<tr>
					<td><code><?php echo esc_html( (string) $ravndet_probe['path'] ); ?></code></td>
					<td><?php echo isset( $ravndet_probe['error'] ) ? esc_html( (string) $ravndet_probe['error'] ) : esc_html( (string) ( $ravndet_probe['status'] ?? '?' ) ); ?></td>
					<td><?php echo esc_html( (string) $ravndet_probe['total_ms'] ); ?> ms</td>
					<td><?php echo isset( $ravndet_probe['php_ms'] ) ? esc_html( $ravndet_probe['php_ms'] . ' ms' ) : '–'; ?></td>
					<td><?php echo isset( $ravndet_probe['db_ms'] ) ? esc_html( $ravndet_probe['db_ms'] . ' ms' ) : '–'; ?></td>
					<td><?php echo isset( $ravndet_probe['queries'] ) ? esc_html( (string) $ravndet_probe['queries'] ) : '–'; ?></td>
					<td><?php echo isset( $ravndet_probe['mem_mb'] ) ? esc_html( $ravndet_probe['mem_mb'] . ' MB' ) : '–'; ?></td>
					<td><?php echo esc_html( human_time_diff( (int) $ravndet_probe['at'] ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>

	<h2 id="ravndet-cron" style="margin-top:44px;padding-top:26px;border-top:1px solid #dcdcde"><?php esc_html_e( 'Cron test-run', 'ravnsight-detective' ); ?></h2>
	<p class="description"><?php esc_html_e( 'Runs the currently due cron jobs one by one under supervision and reports WHICH one crashes — with the exception message. Recurring jobs are rescheduled exactly like WordPress does it.', 'ravnsight-detective' ); ?></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php wp_nonce_field( 'ravndet_admin' ); ?>
		<input type="hidden" name="action" value="ravndet_cron_testrun" />
		<button class="button" <?php disabled( 0 === $iso_cron_due ); ?>>
			<?php
			/* translators: %d: number of due cron events. */
			echo esc_html( sprintf( _n( 'Run %d due job supervised', 'Run %d due jobs supervised', $iso_cron_due, 'ravnsight-detective' ), $iso_cron_due ) );
			?>
		</button>
	</form>
	<?php if ( ! empty( $iso_cron_run['at'] ) ) : ?>
		<p class="description" style="margin-top:10px">
			<?php
			/* translators: 1: how long ago, 2: number of jobs. */
			$iso_cron_jobs = count( (array) ( $iso_cron_run['jobs'] ?? array() ) ); // plain variable so make-pot extracts the _n().
			/* translators: 1: relative time, 2: number of jobs */
			echo esc_html( sprintf( _n( 'Last test-run %1$s ago — %2$d job.', 'Last test-run %1$s ago — %2$d jobs.', $iso_cron_jobs, 'ravnsight-detective' ), human_time_diff( (int) $iso_cron_run['at'] ), $iso_cron_jobs ) );
			?>
		</p>
	<?php endif; ?>
	<?php if ( ! empty( $iso_cron_run['jobs'] ) ) : ?>
		<table class="widefat striped ravndet-table" style="max-width:760px">
			<thead><tr><th><?php esc_html_e( 'Hook', 'ravnsight-detective' ); ?></th><th><?php esc_html_e( 'Result', 'ravnsight-detective' ); ?></th><th><?php esc_html_e( 'Time', 'ravnsight-detective' ); ?></th></tr></thead>
			<tbody>
			<?php foreach ( $iso_cron_run['jobs'] as $ravndet_job ) : ?>
				<tr>
					<td><code><?php echo esc_html( (string) $ravndet_job['hook'] ); ?></code></td>
					<td><?php echo $ravndet_job['ok'] ? '✓' : '<strong style="color:#b32d2e">✗ ' . esc_html( (string) ( $ravndet_job['error'] ?? '' ) ) . '</strong>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above. ?></td>
					<td><?php echo esc_html( (string) $ravndet_job['ms'] ); ?> ms</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
</div>
