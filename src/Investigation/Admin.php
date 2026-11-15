<?php
/**
 * Investigation Mode admin screen: a problem-first picker ("What is wrong?"),
 * the resulting hypothesis/evidence/confidence report, a one-click safe test,
 * and a Markdown/JSON export.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Investigation;

defined( 'ABSPATH' ) || exit;

final class Admin {

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 24 );
		add_action( 'admin_post_ravndet_investigation_export', array( $this, 'export' ) );
		add_action( 'admin_post_ravndet_investigation_measure', array( $this, 'measure' ) );
	}

	/**
	 * "A page is slow" analysis: run the shared page measurement (timing + database
	 * profiling + front-end asset weight) and show the result in the Investigation
	 * page itself — not the isolation lab.
	 */
	public function measure() {
		if ( ! current_user_can( ravndet_cap() ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'ravnsight-detective' ) );
		}
		check_admin_referer( 'ravndet_admin' );
		$path   = isset( $_POST['probe_path'] ) ? sanitize_text_field( wp_unslash( $_POST['probe_path'] ) ) : '/';
		$result = \Ravnsight\Detective\Isolation\Probe::measure( $path );
		update_option( 'ravndet_investigation_measure', $result, false );
		wp_safe_redirect( ravndet_url( 'investigation', array( 'problem' => 'slow_page' ) ) . '#ravndet-measure' );
		exit;
	}

	public function register_menu() {
		add_submenu_page(
			'ravnsight-detective',
			__( 'Investigation', 'ravnsight-detective' ),
			__( 'Investigation', 'ravnsight-detective' ),
			ravndet_cap(),
			'ravnsight-detective-investigation',
			array( $this, 'render_page' )
		);
	}

	public function render_page() {
		if ( ! current_user_can( ravndet_cap() ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'ravnsight-detective' ) );
		}
		$investigator = new Investigator();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only problem selector.
		$problem = isset( $_GET['problem'] ) ? sanitize_key( wp_unslash( $_GET['problem'] ) ) : '';

		$ravndet_playbooks   = $investigator->playbooks();       // phpcs:ignore
		$ravndet_summaries   = $investigator->summaries();       // phpcs:ignore
		$ravndet_report      = $problem ? $investigator->run( $problem ) : null; // phpcs:ignore
		$ravndet_selected_pb = $problem ? $investigator->playbook( $problem ) : null; // phpcs:ignore
		$ravndet_measure     = 'slow_page' === $problem ? (array) get_option( 'ravndet_investigation_measure', array() ) : array(); // phpcs:ignore

		require RAVNDET_PATH . 'templates/admin-investigation.php';
	}

	/** Download the current investigation as Markdown or JSON. */
	public function export() {
		if ( ! current_user_can( ravndet_cap() ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'ravnsight-detective' ) );
		}
		check_admin_referer( 'ravndet_admin' );
		$problem = isset( $_POST['problem'] ) ? sanitize_key( wp_unslash( $_POST['problem'] ) ) : '';
		$format  = isset( $_POST['format'] ) && 'json' === $_POST['format'] ? 'json' : 'md';

		$report = ( new Investigator() )->run( $problem );
		if ( ! $report ) {
			wp_safe_redirect( ravndet_url( 'investigation' ) );
			exit;
		}

		$slug = 'ravnsight-investigation-' . $problem . '-' . gmdate( 'Ymd-His' );
		if ( 'json' === $format ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . $slug . '.json"' );
			echo $report->to_json(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download.
		} else {
			header( 'Content-Type: text/markdown; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . $slug . '.md"' );
			echo $report->to_markdown(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markdown download.
		}
		exit;
	}
}
