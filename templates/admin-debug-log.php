<?php
/**
 * Debug log viewer — read-only tail of the WordPress debug.log, newest first.
 *
 * @package Ravnsight\Detective
 * @var bool             $ravndet_log_enabled Whether WP_DEBUG_LOG is on.
 * @var string           $ravndet_log_path    Resolved log path.
 * @var bool             $ravndet_log_exists  Whether the file is readable.
 * @var int              $ravndet_log_size    File size in bytes.
 * @var array<int,string> $ravndet_log_entries Newest-first entries.
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap ravndet-wrap">
	<h1><?php esc_html_e( 'Debug log', 'ravnsight-detective' ); ?></h1>
	<p class="description" style="max-width:820px"><?php esc_html_e( "The raw WordPress debug.log — the exact PHP errors, warnings and stack traces behind the structured signals. Newest entries first.", 'ravnsight-detective' ); ?></p>

	<?php if ( ! $ravndet_log_enabled ) : ?>
		<div class="notice notice-info inline" style="margin:14px 0"><p>
			<?php esc_html_e( "Debug logging is off — so there is no debug.log file to read. That's fine: Ravnsight Detective still captures PHP errors, warnings and fatals on its own (see the Timeline and Investigation), even without WP_DEBUG_LOG.", 'ravnsight-detective' ); ?>
			<br>
			<?php esc_html_e( 'To also write the raw log file, set WP_DEBUG and WP_DEBUG_LOG to true in wp-config.php — and keep WP_DEBUG_DISPLAY false so visitors never see the errors.', 'ravnsight-detective' ); ?>
		</p></div>
	<?php endif; ?>

	<div style="display:flex;flex-wrap:wrap;align-items:center;gap:10px 20px;margin:14px 0">
		<span style="font-size:12px;color:#50575e"><?php esc_html_e( 'File', 'ravnsight-detective' ); ?>: <code><?php echo esc_html( $ravndet_log_path ); ?></code></span>
		<span style="font-size:12px;color:#50575e"><?php esc_html_e( 'Size', 'ravnsight-detective' ); ?>: <strong><?php echo esc_html( size_format( $ravndet_log_size ) ?: '0 B' ); ?></strong></span>
	</div>

	<?php if ( empty( $ravndet_log_entries ) ) : ?>
		<p class="description"><?php echo $ravndet_log_exists ? esc_html__( 'The log is empty.', 'ravnsight-detective' ) : esc_html__( 'No debug.log file found yet.', 'ravnsight-detective' ); ?></p>
	<?php else : ?>
		<div style="max-height:70vh;overflow:auto;border:1px solid #dcdcde;border-radius:8px;background:#1d2327">
			<?php foreach ( $ravndet_log_entries as $ravndet_entry ) : ?>
				<?php
				$ravndet_low = strtolower( $ravndet_entry );
				$ravndet_col = ( false !== strpos( $ravndet_low, 'fatal' ) || false !== strpos( $ravndet_low, 'uncaught' ) ) ? '#ff6b6b'
					: ( false !== strpos( $ravndet_low, 'warning' ) ? '#ffd479'
					: ( false !== strpos( $ravndet_low, 'deprecated' ) ? '#c3a6ff' : '#d5dbe3' ) );
				?>
				<pre style="margin:0;padding:8px 12px;border-bottom:1px solid #2c3338;white-space:pre-wrap;word-break:break-word;font-size:12px;line-height:1.45;color:<?php echo esc_attr( $ravndet_col ); ?>"><?php echo esc_html( $ravndet_entry ); ?></pre>
			<?php endforeach; ?>
		</div>
		<p class="description" style="margin-top:8px"><?php echo esc_html( sprintf( /* translators: %d: number of entries */ _n( 'Showing the last %d entry.', 'Showing the last %d entries.', count( $ravndet_log_entries ), 'ravnsight-detective' ), count( $ravndet_log_entries ) ) ); ?></p>
	<?php endif; ?>
</div>
