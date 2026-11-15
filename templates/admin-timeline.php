<?php
/**
 * Timeline template.
 *
 * @package Ravnsight\Detective
 * @var array  $signals         Rows.
 * @var string $filter_type     '' | error.
 * @var int    $window          Days (0 = all).
 * @var array  $changes         change.* rows for the window.
 * @var array  $filtered        FilteredCounter::last_24h().
 * @var string $filter_severity '' | info | warning | critical.
 * @var string $filter_sort     recent | severity.
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap ravndet-wrap">
	<h1><?php esc_html_e( 'Timeline', 'ravnsight-detective' ); ?></h1>
	<?php if ( isset( $_GET['ravndet_notice'] ) && 'resolved' === $_GET['ravndet_notice'] ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only notice code. ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Outcome saved — thanks, every answer improves the diagnoses.', 'ravnsight-detective' ); ?></p></div>
	<?php endif; ?>
	<p class="description"><?php esc_html_e( 'Current problems first; the changes log below. When something breaks, look at what changed right before.', 'ravnsight-detective' ); ?></p>

	<form method="get" class="ravndet-filters">
		<input type="hidden" name="page" value="ravnsight-detective-timeline">
		<?php $ravndet_windows = array( 1 => __( '24 h', 'ravnsight-detective' ), 7 => __( '7 days', 'ravnsight-detective' ), 30 => __( '30 days', 'ravnsight-detective' ), 0 => __( 'All', 'ravnsight-detective' ) ); ?>
		<select name="w" title="<?php esc_attr_e( 'Period', 'ravnsight-detective' ); ?>">
			<?php foreach ( $ravndet_windows as $ravndet_w => $ravndet_wl ) : ?>
				<option value="<?php echo esc_attr( (string) $ravndet_w ); ?>" <?php selected( (int) $window, $ravndet_w ); ?>><?php echo esc_html( $ravndet_wl ); ?></option>
			<?php endforeach; ?>
		</select>
		<select name="signal_type">
			<option value=""><?php esc_html_e( 'All problems', 'ravnsight-detective' ); ?></option>
			<option value="error" <?php selected( $filter_type, 'error' ); ?>><?php esc_html_e( 'Errors only', 'ravnsight-detective' ); ?></option>
		</select>
		<select name="severity">
			<option value=""><?php esc_html_e( 'All severities', 'ravnsight-detective' ); ?></option>
			<?php foreach ( array( 'critical', 'warning', 'info' ) as $ravndet_sev ) : ?>
				<option value="<?php echo esc_attr( $ravndet_sev ); ?>" <?php selected( $filter_severity, $ravndet_sev ); ?>><?php echo esc_html( ucfirst( $ravndet_sev ) ); ?></option>
			<?php endforeach; ?>
		</select>
		<select name="sort">
			<option value="recent" <?php selected( $filter_sort, 'recent' ); ?>><?php esc_html_e( 'Most recent first', 'ravnsight-detective' ); ?></option>
			<option value="severity" <?php selected( $filter_sort, 'severity' ); ?>><?php esc_html_e( 'Most severe first', 'ravnsight-detective' ); ?></option>
		</select>
		<label class="ravndet-filters-check">
			<input type="checkbox" name="show_resolved" value="1" <?php checked( ! empty( $show_resolved ) ); ?> />
			<span><?php esc_html_e( 'Show resolved', 'ravnsight-detective' ); ?></span>
		</label>
		<button class="button ravndet-filters-apply"><?php esc_html_e( 'Filter', 'ravnsight-detective' ); ?></button>
	</form>

	<?php
	// Group identical problem classes (same type + component): 300 core
	// deprecation warnings must be ONE expandable group, not 300 rows.
	$ravndet_groups = array();
	foreach ( $signals as $ravndet_signal_row ) {
		$ravndet_row_ctx = json_decode( (string) $ravndet_signal_row->context, true );
		$ravndet_row_kind = is_array( $ravndet_row_ctx ) ? (string) ( $ravndet_row_ctx['kind'] ?? '' ) : '';
		$ravndet_groups[ $ravndet_signal_row->type . '|' . (string) $ravndet_signal_row->component_id . '|' . $ravndet_row_kind ][] = $ravndet_signal_row;
	}
	?>
	<?php if ( ! empty( $ravndet_groups ) ) : ?>
	<div class="ravndet-timeline">
	<?php foreach ( $ravndet_groups as $ravndet_group_rows ) : ?>
		<?php if ( count( $ravndet_group_rows ) === 1 ) : ?>
			<?php $ravndet_signals_rows = $ravndet_group_rows; require RAVNDET_PATH . 'templates/partial-signal-rows.php'; ?>
		<?php else : ?>
			<?php
			$ravndet_group_first = $ravndet_group_rows[0];
			$ravndet_group_total = 0;
			foreach ( $ravndet_group_rows as $ravndet_group_row ) {
				$ravndet_group_total += (int) $ravndet_group_row->count;
			}
			$ravndet_group_ctx  = json_decode( (string) $ravndet_group_first->context, true );
			$ravndet_group_kind = is_array( $ravndet_group_ctx ) ? (string) ( $ravndet_group_ctx['kind'] ?? '' ) : '';
			?>
			<details class="ravndet-signal ravndet-severity-<?php echo esc_attr( $ravndet_group_first->severity ); ?>">
				<summary>
					<span class="ravndet-signal-badge ravndet-badge-<?php echo esc_attr( $ravndet_group_first->severity ); ?>"><?php echo esc_html( \Ravnsight\Detective\Support\SignalInfo::label( $ravndet_group_first->type ) ); ?></span>
					<span class="ravndet-signal-msg">
						<?php if ( ! empty( $ravndet_group_first->component_id ) ) : ?><code><?php echo esc_html( (string) $ravndet_group_first->component_id ); ?></code><?php endif; ?>
						<?php $ravndet_attr = \Ravnsight\Detective\Support\UpdateLog::attribution_for( $ravndet_group_first ); ?>
						<?php if ( $ravndet_attr ) : ?><span style="display:inline-block;margin-left:4px;padding:1px 8px;border-radius:999px;font-size:11px;font-weight:500;background:#f1f3f6;color:#5f6670;border:1px solid #e9ebef" title="<?php echo esc_attr__( 'This error first appeared just after this plugin was updated.', 'ravnsight-detective' ); ?>"><?php echo esc_html( sprintf( /* translators: 1: plugin name, 2: old version, 3: new version. */ __( 'after update %1$s %2$s→%3$s', 'ravnsight-detective' ), (string) ( $ravndet_attr['name'] ?? '' ), (string) ( $ravndet_attr['from'] ?? '?' ), (string) ( $ravndet_attr['to'] ?? '?' ) ) ); ?></span><?php endif; ?>
						<?php
						/* translators: 1: number of distinct issues, 2: total occurrences. */
						$ravndet_gtype = (string) $ravndet_group_first->type;
						if ( 'asset' === $ravndet_group_kind ) {
							/* translators: 1: number of missing files, 2: total occurrences. */
							$ravndet_gfmt = __( '%1$d missing files · %2$s requests in total', 'ravnsight-detective' );
						} elseif ( 'link' === $ravndet_group_kind ) {
							/* translators: 1: number of broken links, 2: total occurrences. */
							$ravndet_gfmt = __( '%1$d broken links · %2$s requests in total', 'ravnsight-detective' );
						} elseif ( 0 === strpos( $ravndet_gtype, 'error.' ) ) {
							/* translators: 1: number of distinct issues, 2: total occurrences. */
							$ravndet_gfmt = __( '%1$d distinct issues · %2$s occurrences in total', 'ravnsight-detective' );
						} else {
							/* translators: 1: number of distinct signals, 2: total occurrences. */
							$ravndet_gfmt = __( '%1$d distinct signals · %2$s occurrences in total', 'ravnsight-detective' );
						}
						echo esc_html( sprintf( $ravndet_gfmt, count( $ravndet_group_rows ), number_format_i18n( $ravndet_group_total ) ) );
						?>
					</span>
				</summary>
				<div class="ravndet-signal-body">
					<?php $ravndet_signals_rows = $ravndet_group_rows; require RAVNDET_PATH . 'templates/partial-signal-rows.php'; ?>
				</div>
			</details>
		<?php endif; ?>
	<?php endforeach; ?>
	</div>
	<?php endif; ?>
	<?php if ( empty( $ravndet_groups ) ) : ?>
		<p><?php echo (int) $window > 0 ? esc_html__( 'No current problems in this period.', 'ravnsight-detective' ) : esc_html__( 'Nothing recorded yet. Errors and changes will appear here as they happen.', 'ravnsight-detective' ); ?></p>
	<?php endif; ?>
	<?php if ( ! empty( $filtered['total'] ) ) : ?>
		<p class="description" style="margin-top:8px">
			<?php
			echo esc_html( sprintf(
				/* translators: 1: total filtered, 2: bot 404s, 3: JS noise, 4: database probes. */
				__( 'Filtered out in the last 24 h: %1$s noise signals (%2$s bot/scanner 404s, %3$s uninformative JS errors, %4$s expected database probes) — not stored, so this list stays about your site.', 'ravnsight-detective' ),
				number_format_i18n( (int) $filtered['total'] ),
				number_format_i18n( (int) $filtered['links'] ),
				number_format_i18n( (int) $filtered['js'] ),
				number_format_i18n( (int) ( $filtered['db'] ?? 0 ) )
			) );
			?>
		</p>
	<?php endif; ?>

	<h2 id="ravndet-changes" class="ravndet-h2"><?php esc_html_e( 'Changes', 'ravnsight-detective' ); ?></h2>
	<p class="description"><?php esc_html_e( 'Updates, activations and configuration changes in this period. A log for troubleshooting — not problems. When something breaks, this is what changed right before.', 'ravnsight-detective' ); ?></p>
	<?php $ravndet_change_rows = \Ravnsight\Detective\Admin\Queries::dedupe_changes( (array) $changes ); require RAVNDET_PATH . 'templates/partial-change-rows.php'; ?>
</div>
