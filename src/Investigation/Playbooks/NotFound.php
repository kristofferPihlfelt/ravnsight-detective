<?php
/**
 * Investigation playbook: Pages or links return 404 / not found.
 *
 * Shows what is actually KNOWN: critical pages that answered 404 on the probe,
 * and the broken links that were verified in the referring page (never bot
 * junk or unverified candidates — those only get a count).
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Investigation\Playbooks;

use Ravnsight\Detective\Investigation\Context;
use Ravnsight\Detective\Investigation\Report;
use Ravnsight\Detective\Modules\HttpDetective\LinkVerifier;
use Ravnsight\Detective\Support\SignalInfo;

defined( 'ABSPATH' ) || exit;

final class NotFound extends AbstractPlaybook {

	const MAX_LINKS = 10;

	public function key() {
		return 'not_found';
	}

	public function label() {
		return __( 'Pages or links return 404 / not found', 'ravnsight-detective' );
	}

	public function description() {
		return __( 'Content that should exist returns \'not found\', or internal links are broken — usually rewrite rules.', 'ravnsight-detective' );
	}

	public function guide() {
		return array(
			'causes'    => array(
				__( 'Permalink rewrite rules are stale after a change (a flush is needed).', 'ravnsight-detective' ),
				__( 'The .htaccess (Apache) or Nginx rules were reset or overwritten.', 'ravnsight-detective' ),
				__( 'Content was moved, renamed or deleted, leaving links pointing nowhere.', 'ravnsight-detective' ),
				__( 'A caching layer is serving an old sitemap or cached 404s.', 'ravnsight-detective' ),
			),
			'checklist' => array(
				__( 'Re-save Permalinks (Settings → Permalinks) to flush the rewrite rules.', 'ravnsight-detective' ),
				__( 'Verify the .htaccess / server rewrite config is present and correct.', 'ravnsight-detective' ),
				__( 'Fix or redirect each verified broken link listed in the evidence (the "linked from" page is where to edit).', 'ravnsight-detective' ),
				__( 'Clear caches and re-check in a private window.', 'ravnsight-detective' ),
			),
		);
	}

	public function investigate( Context $context ) {
		$report = new Report( $this->key(), $this->label() );

		// A critical page (front page, shop, checkout…) answering 404 is the headline.
		$down = $context->primary( array( 'http.critical_page_down' ) );
		if ( $down ) {
			$this->apply_signal( $report, $down, $context );
		}

		$verified   = array();
		$candidates = 0;
		foreach ( $context->signals_matching( array( 'http.broken_link' ) ) as $row ) {
			$ctx = self::context_of( $row );
			if ( 'link' !== (string) ( $ctx['kind'] ?? '' ) ) {
				continue; // missing files, script-built URLs: not navigation 404s
			}
			if ( 'confirmed' === (string) ( $ctx['verified'] ?? '' ) ) {
				$verified[] = $row;
			} elseif ( in_array( (string) ( $ctx['verified'] ?? 'pending' ), array( 'pending', 'unknown' ), true ) ) {
				++$candidates;
			}
		}

		if ( array() !== $verified ) {
			if ( ! $down ) {
				$report->observation( sprintf(
					/* translators: %d: count */
					_n( '%d verified broken internal link.', '%d verified broken internal links.', count( $verified ), 'ravnsight-detective' ),
					count( $verified )
				) );
			}
			$report->add_evidence( '+', __( 'Each link below was found in the referring page\'s HTML and the target answered 404 at the last check — real links, not bot guesses.', 'ravnsight-detective' ) );
			foreach ( array_slice( $verified, 0, self::MAX_LINKS ) as $row ) {
				$ctx    = self::context_of( $row );
				$target = '' !== (string) ( $row->scope_local ?? '' ) ? (string) $row->scope_local : (string) ( $row->scope ?? '' );
				$from   = LinkVerifier::top_referrer( $ctx );
				$report->add_evidence(
					'+',
					sprintf(
						/* translators: 1: target path, 2: referring page path, 3: count */
						__( '%1$s — linked from %2$s, hit %3$d time(s).', 'ravnsight-detective' ),
						'' !== $target ? $target : (string) $row->message,
						'' !== $from ? $from : '/',
						(int) $row->count
					),
					$this->timeline_url( $row )
				);
			}
			if ( count( $verified ) > self::MAX_LINKS ) {
				$report->add_evidence( '?', sprintf( /* translators: %d: count */ __( '%d more verified links are listed on the Timeline.', 'ravnsight-detective' ), count( $verified ) - self::MAX_LINKS ) );
			}
		}

		if ( $candidates > 0 ) {
			$report->add_evidence( '?', sprintf(
				/* translators: %d: count */
				_n( '%d further 404 candidate is awaiting verification (checked hourly against the referring page).', '%d further 404 candidates are awaiting verification (checked hourly against the referring page).', $candidates, 'ravnsight-detective' ),
				$candidates
			) );
		}

		if ( ! $down && array() === $verified ) {
			$report->nothing( __( 'No downed pages or verified broken links in the last 7 days.', 'ravnsight-detective' ) );
			if ( 0 === $candidates ) {
				$report->add_evidence( '+', __( 'No 404 for a page that is linked from this site has been seen by visitors recently.', 'ravnsight-detective' ) );
			}
		}

		return $report;
	}
}
