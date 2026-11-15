<?php
/**
 * The change log, grouped by day. Rows must already be deduped
 * (Queries::dedupe_changes) and ordered newest first.
 *
 * @var array<int, object> $ravndet_change_rows
 * @package Ravnsight\Detective
 */

defined( 'ABSPATH' ) || exit;

$ravndet_days = array();
foreach ( (array) $ravndet_change_rows as $ravndet_ch ) {
	$ravndet_days[ wp_date( 'Y-m-d', (int) $ravndet_ch->last_seen ) ][] = $ravndet_ch;
}
?>
<?php if ( empty( $ravndet_days ) ) : ?>
	<div class="ravndet-panel ravndet-panel-ok"><p class="ravndet-panel-line"><?php esc_html_e( 'No changes in this period.', 'ravnsight-detective' ); ?></p></div>
<?php else : ?>
	<div class="ravndet-changes">
	<?php foreach ( $ravndet_days as $ravndet_day => $ravndet_day_rows ) : ?>
		<p class="ravndet-changes-day"><?php echo esc_html( wp_date( get_option( 'date_format' ), (int) strtotime( $ravndet_day . ' 12:00:00' ) ) ); ?></p>
		<ul class="ravndet-changes-list">
			<?php foreach ( $ravndet_day_rows as $ravndet_ch ) : ?>
				<?php $ravndet_ch_ctx = json_decode( (string) $ravndet_ch->context, true ); $ravndet_ch_self = is_array( $ravndet_ch_ctx ) && ! empty( $ravndet_ch_ctx['self'] ); ?>
				<li class="<?php echo $ravndet_ch_self ? 'is-self' : ''; ?>">
					<span class="ravndet-changes-time"><?php echo esc_html( wp_date( 'H:i', (int) $ravndet_ch->last_seen ) ); ?></span>
					<strong><?php echo esc_html( \Ravnsight\Detective\Support\SignalInfo::label( (string) $ravndet_ch->type ) ); ?></strong>
					<?php if ( ! empty( $ravndet_ch->component_id ) ) : ?><code><?php echo esc_html( (string) $ravndet_ch->component_id ); ?></code><?php endif; ?>
					<span class="ravndet-changes-msg"><?php echo esc_html( wp_html_excerpt( \Ravnsight\Detective\Support\MessageTranslator::change_detail( (string) $ravndet_ch->type, (string) $ravndet_ch->message, (string) $ravndet_ch->component_id ), 90, '…' ) ); ?></span>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endforeach; ?>
	</div>
<?php endif; ?>
