<?php
/**
 * "A page is slow": point at the heaviest work — slow requests, slow or
 * duplicated database queries, or high memory — and offer the page probe.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Investigation\Playbooks;

use Ravnsight\Detective\Investigation\Confidence;
use Ravnsight\Detective\Investigation\Context;
use Ravnsight\Detective\Investigation\Report;

defined( 'ABSPATH' ) || exit;

final class SlowPage extends AbstractPlaybook {

	public function key() {
		return 'slow_page';
	}

	public function label() {
		return __( 'A page is slow', 'ravnsight-detective' );
	}

	public function description() {
		return __( 'Finds the slowest requests and the database queries behind them, and offers a live page measurement.', 'ravnsight-detective' );
	}

	public function guide() {
		return array(
			'causes'    => array(
				__( 'Slow or duplicated database queries — often one plugin querying on every request.', 'ravnsight-detective' ),
				__( 'Heavy assets: large uncompressed images or videos, bloated CSS, or too much JavaScript.', 'ravnsight-detective' ),
				__( 'A broken or blocking script that stalls rendering.', 'ravnsight-detective' ),
				__( 'No persistent object cache, so the same queries repeat every load.', 'ravnsight-detective' ),
				__( 'A slow external HTTP call made during the page build.', 'ravnsight-detective' ),
			),
			'checklist' => array(
				__( 'Measure the page (the test above) — it splits PHP time from database time and lists the slowest and duplicated queries.', 'ravnsight-detective' ),
				__( 'Check the heaviest assets it finds (large images/video, big CSS/JS) and optimise or lazy-load them.', 'ravnsight-detective' ),
				__( 'Add a persistent object cache (Redis/Memcached) if none is present.', 'ravnsight-detective' ),
				__( 'Isolate a suspected plugin for your session and measure again.', 'ravnsight-detective' ),
			),
		);
	}

	public function investigate( Context $context ) {
		$report = new Report( $this->key(), $this->label() );

		$signal = $context->primary( array( 'perf.request_slow', 'perf.memory_high' ) );
		$this->apply_signal( $report, $signal, $context );

		if ( ! $signal ) {
			$report->nothing( __( 'No slow requests recorded in the last 7 days — measure the page to see where its time goes.', 'ravnsight-detective' ) );
		}

		// A slow page is best answered by measuring it now — its own front-end +
		// back-end analysis (page weight, heavy/broken assets, DB time), shown here.
		$report->test = array(
			'kind'  => 'measure',
			'label' => __( 'Analyse this page (load time, database, and asset weight)', 'ravnsight-detective' ),
		);

		return $report;
	}
}
