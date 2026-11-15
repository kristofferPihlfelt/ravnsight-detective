<?php
/**
 * "A change isn't showing to visitors": the edit is visible to you (logged in,
 * cache bypassed) but visitors get a cached copy. Detects the caching layers
 * between the edit and the visitor and tells the user exactly what to clear.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Investigation\Playbooks;

use Ravnsight\Detective\Investigation\Confidence;
use Ravnsight\Detective\Investigation\Context;
use Ravnsight\Detective\Investigation\Environment;
use Ravnsight\Detective\Investigation\Report;

defined( 'ABSPATH' ) || exit;

final class StaleCache extends AbstractPlaybook {

	public function key() {
		return 'not_showing';
	}

	public function label() {
		return __( "A change isn't showing to visitors", 'ravnsight-detective' );
	}

	public function description() {
		return __( 'You changed something and it looks right to you, but visitors still see the old version.', 'ravnsight-detective' );
	}

	public function guide() {
		return array(
			'causes'    => array(
				__( 'A caching plugin is serving a stored copy of the page to logged-out visitors.', 'ravnsight-detective' ),
				__( 'A server or host page cache (or a CDN like Cloudflare) is holding the old page.', 'ravnsight-detective' ),
				__( "You are logged in, so caches serve YOU the fresh page while visitors get the cached one — which is why it looks fine to you.", 'ravnsight-detective' ),
				__( 'The browser cached old CSS/JS, so the layout looks stale until a hard refresh.', 'ravnsight-detective' ),
			),
			'checklist' => array(
				__( 'Clear/purge every cache layer named in the evidence (plugin cache, page cache, object cache).', 'ravnsight-detective' ),
				__( 'If you use a CDN (Cloudflare, etc.), purge it too.', 'ravnsight-detective' ),
				__( 'Open the page in a private/incognito window (logged out) to see what visitors see.', 'ravnsight-detective' ),
				__( 'Hard-refresh (Ctrl/Cmd+Shift+R) to rule out browser-cached CSS/JS.', 'ravnsight-detective' ),
			),
		);
	}

	public function investigate( Context $context ) {
		$report = new Report( $this->key(), $this->label() );

		$layers = Environment::cache_layers();

		$report->add_evidence( '+', __( 'You are logged in, so caches typically bypass for you and serve you the fresh page — while logged-out visitors get a stored copy. That alone explains "it shows for me but not for them".', 'ravnsight-detective' ) );

		if ( ! empty( $layers ) ) {
			$report->hypothesis( __( 'Likely cause: a caching layer is serving visitors an old copy', 'ravnsight-detective' ), Confidence::MEDIUM );
			$report->add_evidence(
				'+',
				sprintf(
					/* translators: %s: comma-separated cache layers */
					__( 'Caching detected: %s. Clear/purge these, then re-check.', 'ravnsight-detective' ),
					implode( ', ', $layers )
				)
			);
		} else {
			$report->hypothesis( __( 'No caching plugin detected — the stale copy is at the host/CDN or in the browser', 'ravnsight-detective' ), Confidence::LOW );
			$report->add_evidence( '?', __( 'No caching plugin is active. If visitors still see the old version, the cache is likely at the host or a CDN (e.g. Cloudflare) — purge it there — or your browser cached old CSS/JS (hard-refresh).', 'ravnsight-detective' ) );
		}

		$report->add_evidence( '?', __( 'Always verify in a private/incognito window: it shows exactly what a logged-out visitor gets.', 'ravnsight-detective' ) );

		return $report;
	}
}
