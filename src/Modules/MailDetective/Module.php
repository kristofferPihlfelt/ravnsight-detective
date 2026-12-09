<?php
/**
 * MailDetective wiring.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Modules\MailDetective;

use Ravnsight\Detective\Core\ModuleInterface;
use Ravnsight\Detective\Core\SignalStore;
use Ravnsight\Detective\Support\ComponentResolver;

defined( 'ABSPATH' ) || exit;

final class Module implements ModuleInterface {

	/**
	 * Module key.
	 *
	 * @return string
	 */
	public static function key() {
		return 'mail_detective';
	}

	/**
	 * Hook mail failures.
	 */
	public function boot() {
		add_action( 'wp_mail_failed', array( $this, 'on_mail_failed' ) );
	}

	/**
	 * Whether a mail failure is a refused recipient address rather than a failed
	 * delivery. Pure, so it can be tested without WordPress.
	 *
	 * @param string $message The error message from PHPMailer / wp_mail().
	 * @return bool
	 */
	public static function is_invalid_recipient( $message ) {
		return 1 === preg_match( '/invalid address|must provide at least one recipient|invalid recipient/i', (string) $message );
	}

	/**
	 * Record a failed wp_mail() with the transport's real error.
	 *
	 * @param \WP_Error $error Error from PHPMailer.
	 */
	public function on_mail_failed( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return;
		}
		$data    = (array) $error->get_error_data();
		$to      = (array) ( $data['to'] ?? array() );
		$domains = array();
		foreach ( $to as $address ) {
			$at = strrchr( (string) $address, '@' );
			if ( $at ) {
				$domains[] = substr( $at, 1 );
			}
		}

		$invalid = self::is_invalid_recipient( $error->get_error_message() );
		SignalStore::record(
			'error.mail_failed',
			// A mistyped address in a form is the visitor's slip, not a fault of the
			// site's mail: it is noted, it does not alert. A transport failure does.
			$invalid ? 'info' : 'critical',
			// PHPMailer quotes the address it refused; never store that.
			$invalid ? 'A mail was not sent: the recipient address is not valid.' : $error->get_error_message(),
			ComponentResolver::from_trace( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 15 ) ), // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- attribution: which component tried to send.
			array(
				'to_domains' => $invalid ? array() : array_values( array_unique( $domains ) ),
				// The subject can hold a customer's name ("New order from …"). It helps
				// the site's own administrator see WHICH mail failed, so it is kept on
				// the site, under `local`: that part of a context is never sent to
				// Ravnsight (Pro\Sync::outbound_context()).
				'local'      => array( 'subject' => substr( (string) ( $data['subject'] ?? '' ), 0, 120 ) ),
			)
		);
	}
}
