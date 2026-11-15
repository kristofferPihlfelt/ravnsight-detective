<?php
/**
 * Investigation playbook: A redirect loop or too many redirects
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Investigation\Playbooks;

use Ravnsight\Detective\Investigation\Confidence;
use Ravnsight\Detective\Investigation\Context;
use Ravnsight\Detective\Investigation\Report;

defined( 'ABSPATH' ) || exit;

final class Redirects extends AbstractPlaybook {

	public function key() {
		return 'redirects';
	}

	public function label() {
		return __( 'A redirect loop or too many redirects', 'ravnsight-detective' );
	}

	public function description() {
		return __( 'The site bounces between URLs and won\'t load — find what\'s fighting over the address.', 'ravnsight-detective' );
	}

	public function guide() {
		return array(
			'causes'    => array(
				__( 'WordPress Address and Site Address (siteurl/home) disagree, or one has the wrong http/https.', 'ravnsight-detective' ),
				__( 'A partial HTTPS setup: the site forces HTTPS while the server or a proxy redirects back to HTTP.', 'ravnsight-detective' ),
				__( 'An SEO/redirect or cache plugin has a rule that points a URL back to itself.', 'ravnsight-detective' ),
				__( 'A CDN/proxy (e.g. Cloudflare) SSL mode conflicts with the site\'s own HTTPS redirect.', 'ravnsight-detective' ),
			),
			'checklist' => array(
				__( 'Confirm WordPress Address and Site Address match and use the correct scheme (https).', 'ravnsight-detective' ),
				__( 'If behind Cloudflare, set SSL mode to Full (not Flexible) to avoid a loop.', 'ravnsight-detective' ),
				__( 'Temporarily disable redirect/SEO and cache plugins to find the offending rule.', 'ravnsight-detective' ),
				__( 'Clear every cache and re-test in a private window.', 'ravnsight-detective' ),
			),
		);
	}

	public function investigate( Context $context ) {
		$report = new Report( $this->key(), $this->label() );
		$signal = $context->primary( array( 'http.redirect_loop' ) );
		$this->apply_signal( $report, $signal, $context );
		if ( ! $signal ) {
			$report->nothing( __( 'No redirect loop recorded in the last 7 days.', 'ravnsight-detective' ) );
			$home = function_exists( 'home_url' ) ? (string) home_url() : '';
			$site = function_exists( 'site_url' ) ? (string) site_url() : '';
			if ( '' !== $home && '' !== $site ) {
				$same_scheme = wp_parse_url( $home, PHP_URL_SCHEME ) === wp_parse_url( $site, PHP_URL_SCHEME );
				$report->add_evidence(
					$same_scheme ? '+' : '-',
					$same_scheme
						? sprintf( /* translators: 1: home URL, 2: site URL */ __( 'Site Address (%1$s) and WordPress Address (%2$s) use the same scheme — the most common loop cause is ruled out.', 'ravnsight-detective' ), $home, $site )
						: sprintf( /* translators: 1: home URL, 2: site URL */ __( 'Site Address (%1$s) and WordPress Address (%2$s) use different schemes (http vs https) — this alone produces a redirect loop.', 'ravnsight-detective' ), $home, $site )
				);
				if ( ! $same_scheme ) {
					$report->hypothesis( __( 'Likely cause: Site Address and WordPress Address disagree on http/https', 'ravnsight-detective' ), Confidence::HIGH );
				}
			}
		}
		return $report;
	}
}
