<?php
/**
 * Investigation playbook: Suspicious activity or a possible hack
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Investigation\Playbooks;

use Ravnsight\Detective\Investigation\Context;
use Ravnsight\Detective\Investigation\Report;

defined( 'ABSPATH' ) || exit;

final class Security extends AbstractPlaybook {

	public function key() {
		return 'security';
	}

	public function label() {
		return __( 'Suspicious activity or a possible hack', 'ravnsight-detective' );
	}

	public function description() {
		return __( 'A spike in spam, strange registrations, or signs of compromise — assess and contain it.', 'ravnsight-detective' );
	}

	public function guide() {
		return array(
			'causes'    => array(
				__( 'A bot is hitting comment or registration forms (spam spike).', 'ravnsight-detective' ),
				__( 'A vulnerable plugin/theme is being probed or exploited (check known vulnerabilities).', 'ravnsight-detective' ),
				__( 'Weak admin credentials or no rate limiting on the login page.', 'ravnsight-detective' ),
				__( 'A compromised file is injecting content or creating rogue admin users.', 'ravnsight-detective' ),
			),
			'checklist' => array(
				__( 'Review recent users and remove any you don\'t recognise; force-reset admin passwords.', 'ravnsight-detective' ),
				__( 'Update every plugin, theme and core to a patched version; remove unused ones.', 'ravnsight-detective' ),
				__( 'Enable a login limiter and two-factor authentication.', 'ravnsight-detective' ),
				__( 'Turn on comment/registration protection (moderation, CAPTCHA).', 'ravnsight-detective' ),
				__( 'Scan the site and compare core/plugin files against known-good copies.', 'ravnsight-detective' ),
			),
		);
	}

	public function investigate( Context $context ) {
		$report = new Report( $this->key(), $this->label() );
		$signal = $context->primary( array( 'abuse.comment_spike', 'abuse.registration_spike' ) );
		$this->apply_signal( $report, $signal, $context );
		if ( ! $signal ) {
			$report->nothing( __( 'No comment or registration spike recorded in the last 7 days.', 'ravnsight-detective' ) );
		}
		// Changes that were NOT made through the WordPress updater are the classic
		// compromise trace: files edited on disk, plugins that "appeared".
		$suspicious = array();
		foreach ( $context->changes as $c ) {
			if ( in_array( (string) $c->type, array( 'change.theme_file_modified', 'change.plugin_installed', 'change.theme_installed' ), true ) ) {
				$suspicious[] = $c;
			}
		}
		foreach ( array_slice( $suspicious, 0, 5 ) as $c ) {
			$report->add_evidence(
				'?',
				sprintf(
					/* translators: 1: change label, 2: component, 3: relative time */
					__( '%1$s: %2$s, %3$s — if nobody on your team did this, treat it as a possible compromise.', 'ravnsight-detective' ),
					\Ravnsight\Detective\Support\SignalInfo::label( (string) $c->type ),
					(string) $c->component_id,
					$this->ago( (int) $c->last_seen )
				),
				$this->timeline_url( $c )
			);
		}
		if ( ! $signal && array() === $suspicious ) {
			$report->add_evidence( '+', __( 'No theme file edited outside the updater and no plugin or theme that appeared without being installed through WordPress.', 'ravnsight-detective' ) );
		}
		return $report;
	}
}
