<?php
/**
 * Investigation playbook: Emails aren't being delivered.
 *
 * A failed wp_mail() is an observed fact with a message from the mailer; the
 * report shows exactly that — the error text, who it was going to, the subject
 * and which plugin tried to send — rather than running the code correlator (the
 * "component" of a mail failure is the SENDER, not the culprit).
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Investigation\Playbooks;

use Ravnsight\Detective\Investigation\Context;
use Ravnsight\Detective\Investigation\Report;

defined( 'ABSPATH' ) || exit;

final class Emails extends AbstractPlaybook {

	const MAX_FAILURES = 5;

	public function key() {
		return 'emails';
	}

	public function label() {
		return __( 'Emails aren\'t being delivered', 'ravnsight-detective' );
	}

	public function description() {
		return __( 'Contact forms, order receipts or password resets never arrive — find why WordPress mail is failing.', 'ravnsight-detective' );
	}

	public function guide() {
		return array(
			'causes'    => array(
				__( 'The host blocks PHP mail() and no SMTP is configured, so mail silently fails.', 'ravnsight-detective' ),
				__( 'A sending plugin (SMTP/mailer) is misconfigured — wrong host, port, credentials or from-address.', 'ravnsight-detective' ),
				__( 'The from-domain lacks SPF/DKIM/DMARC, so mail is rejected or lands in spam.', 'ravnsight-detective' ),
				__( 'A plugin that generates the email (forms, WooCommerce) errors before it sends.', 'ravnsight-detective' ),
			),
			'checklist' => array(
				__( 'Read the mailer\'s own error text in the evidence: "could not instantiate mail function" means mail() is blocked; "authentication failed" means SMTP credentials; "sender rejected" means the from-address/DMARC.', 'ravnsight-detective' ),
				__( 'Install and configure an SMTP plugin with a real mailbox or a transactional provider.', 'ravnsight-detective' ),
				__( 'Send a test email and confirm it arrives (check spam too).', 'ravnsight-detective' ),
				__( 'Verify SPF, DKIM and DMARC records for the from-domain.', 'ravnsight-detective' ),
				__( 'Check the host\'s outgoing-mail limits and whether mail() is disabled.', 'ravnsight-detective' ),
			),
		);
	}

	public function investigate( Context $context ) {
		$report   = new Report( $this->key(), $this->label() );
		$failures = $context->signals_matching( array( 'error.mail_failed' ) );

		if ( array() === $failures ) {
			$report->nothing( __( 'No failed emails have been recorded in the last 7 days.', 'ravnsight-detective' ) );
			$report->add_evidence( '+', __( 'WordPress has not reported a single wp_mail() failure recently. If messages still never arrive, they are leaving the site and being dropped on the way (spam filtering, SPF/DKIM/DMARC) — the mailer itself is not failing.', 'ravnsight-detective' ) );
			return $report;
		}

		$latest = $failures[0];
		$total  = 0;
		foreach ( $failures as $f ) {
			$total += max( 1, (int) $f->count );
		}
		$report->observation( sprintf(
			/* translators: 1: count, 2: mailer error text */
			_n( 'Mail is failing: %1$d failed send — "%2$s"', 'Mail is failing: %1$d failed sends — latest: "%2$s"', $total, 'ravnsight-detective' ),
			$total,
			$this->excerpt( (string) $latest->message )
		) );

		foreach ( array_slice( $failures, 0, self::MAX_FAILURES ) as $f ) {
			$ctx     = self::context_of( $f );
			$domains = array_filter( array_map( 'strval', (array) ( $ctx['to_domains'] ?? array() ) ) );
			$subject = (string) ( $ctx['local']['subject'] ?? $ctx['subject'] ?? '' ); // `local` from 1.3.2; rows stored before it have `subject`.
			$sender  = trim( (string) $f->component_id );
			$bits    = array();
			if ( array() !== $domains ) {
				$bits[] = sprintf( /* translators: %s: domains */ __( 'to %s', 'ravnsight-detective' ), implode( ', ', $domains ) );
			}
			if ( '' !== $subject ) {
				$bits[] = sprintf( /* translators: %s: subject */ __( 'subject "%s"', 'ravnsight-detective' ), $subject );
			}
			if ( '' !== $sender ) {
				$bits[] = sprintf( /* translators: %s: plugin */ __( 'sent by %s', 'ravnsight-detective' ), $sender );
			}
			$report->add_evidence(
				'+',
				sprintf(
					/* translators: 1: error text, 2: details, 3: count, 4: relative time */
					__( '"%1$s" — %2$s; %3$d time(s), last %4$s.', 'ravnsight-detective' ),
					$this->excerpt( (string) $f->message ),
					array() !== $bits ? implode( ', ', $bits ) : __( 'no details', 'ravnsight-detective' ),
					max( 1, (int) $f->count ),
					$this->ago( (int) $f->last_seen )
				),
				$this->timeline_url( $f )
			);
		}

		return $report;
	}

	private function excerpt( $text ) {
		$text = trim( preg_replace( '/\s+/', ' ', (string) $text ) );
		return function_exists( 'wp_html_excerpt' ) ? wp_html_excerpt( $text, 140, '…' ) : substr( $text, 0, 140 );
	}
}
