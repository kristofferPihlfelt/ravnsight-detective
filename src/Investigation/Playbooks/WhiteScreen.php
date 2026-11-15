<?php
/**
 * "Error or white screen": a PHP fatal, errors shown to visitors, or a critical
 * page returning 5xx / blank on a loopback probe.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Investigation\Playbooks;

use Ravnsight\Detective\Investigation\Confidence;
use Ravnsight\Detective\Investigation\Context;
use Ravnsight\Detective\Investigation\Report;
use Ravnsight\Detective\Support\SignalInfo;

defined( 'ABSPATH' ) || exit;

final class WhiteScreen extends AbstractPlaybook {

	public function key() {
		return 'white_screen';
	}

	public function label() {
		return __( 'Error or white screen', 'ravnsight-detective' );
	}

	public function description() {
		return __( 'A fatal error, errors shown to visitors, or a key page returning a server error or a blank page.', 'ravnsight-detective' );
	}

	public function guide() {
		return array(
			'causes'    => array(
				__( 'A PHP fatal error in a plugin or theme (often after an update, or on a new PHP version it does not support).', 'ravnsight-detective' ),
				__( 'WP_DEBUG_DISPLAY left on, so PHP notices/errors render on the page itself.', 'ravnsight-detective' ),
				__( 'The PHP memory limit is exhausted and the request is killed mid-render.', 'ravnsight-detective' ),
				__( 'The database is unreachable or rejecting queries.', 'ravnsight-detective' ),
			),
			'checklist' => array(
				__( 'Turn WP_DEBUG_DISPLAY off (log instead) so visitors never see raw errors.', 'ravnsight-detective' ),
				__( 'Read the exact error and file in the evidence (follow the link to the Timeline row for the full trace).', 'ravnsight-detective' ),
				__( 'Note the last plugin/theme/core/PHP change before it started.', 'ravnsight-detective' ),
				__( 'Isolate the suspected plugin for your session and reload the page.', 'ravnsight-detective' ),
				__( 'Raise the PHP memory limit if it is low and the page is heavy.', 'ravnsight-detective' ),
			),
		);
	}

	public function investigate( Context $context ) {
		$report = new Report( $this->key(), $this->label() );

		$signal = $context->primary( array( 'error.php_fatal', 'error.db_error', 'http.critical_page_down' ) );
		$this->apply_signal( $report, $signal, $context );

		// Debug output visible to visitors is both a cause of "white screens with
		// errors" and a security problem — always flag it if present.
		$debug = $context->primary( array( 'config.debug_visible' ) );
		if ( $debug ) {
			$report->add_evidence( '+', SignalInfo::label( 'config.debug_visible' ) . ' — ' . __( 'PHP errors are being shown to visitors in production; this both leaks paths and can look like a broken page.', 'ravnsight-detective' ) );
		}

		if ( ! $signal && $debug ) {
			$report->hypothesis( __( 'Likely cause: PHP errors are rendered on the page for visitors (WP_DEBUG_DISPLAY)', 'ravnsight-detective' ), Confidence::MEDIUM );
		} elseif ( ! $signal ) {
			$report->nothing( __( 'No fatal errors or downed pages recorded in the last 7 days.', 'ravnsight-detective' ) );
			$report->add_evidence( '+', __( 'No PHP fatal, database error or failed critical-page probe has been seen — the site has been rendering.', 'ravnsight-detective' ) );
		}

		return $report;
	}
}
