<?php
/**
 * Investigation playbook: WooCommerce checkout or orders are failing
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Investigation\Playbooks;

use Ravnsight\Detective\Investigation\Context;
use Ravnsight\Detective\Investigation\Report;

defined( 'ABSPATH' ) || exit;

final class Checkout extends AbstractPlaybook {

	public function key() {
		return 'woo_checkout';
	}

	public function label() {
		return __( 'WooCommerce checkout or orders are failing', 'ravnsight-detective' );
	}

	public function description() {
		return __( 'Customers can\'t complete checkout, or orders come through broken — trace the failing step.', 'ravnsight-detective' );
	}

	public function guide() {
		return array(
			'causes'    => array(
				__( 'A payment gateway plugin is misconfigured, in test mode, or its API keys are wrong/expired.', 'ravnsight-detective' ),
				__( 'A PHP fatal or database error fires during checkout (often after a plugin/theme or PHP update).', 'ravnsight-detective' ),
				__( 'A conflicting plugin breaks the cart/checkout scripts (JS errors on the checkout page).', 'ravnsight-detective' ),
				__( 'The checkout or cart page is cached, serving stale nonces or an old cart.', 'ravnsight-detective' ),
			),
			'checklist' => array(
				__( 'Place a test order end-to-end and note exactly where it fails.', 'ravnsight-detective' ),
				__( 'Check the payment gateway settings, live/test mode and API credentials.', 'ravnsight-detective' ),
				__( 'Exclude cart/checkout/account pages from caching.', 'ravnsight-detective' ),
				__( 'Isolate a suspected plugin for your session and retry the order.', 'ravnsight-detective' ),
				__( 'Start from the failing component named in the evidence, if any.', 'ravnsight-detective' ),
			),
		);
	}

	public function investigate( Context $context ) {
		$report = new Report( $this->key(), $this->label() );
		$signal = $context->primary( array( 'error.wc_order_failed', 'error.php_fatal', 'error.db_error' ) );
		$this->apply_signal( $report, $signal, $context );
		if ( ! $signal ) {
			$report->nothing( __( 'No failed orders, fatal or database errors recorded in the last 7 days.', 'ravnsight-detective' ) );
			$report->add_evidence( '?', __( 'A checkout that fails in the browser (a script error, a gateway form that never loads) does not create a failed order, so it leaves no trace here yet — a test order with the browser console open is the quickest way to see it.', 'ravnsight-detective' ) );
		}
		return $report;
	}
}
