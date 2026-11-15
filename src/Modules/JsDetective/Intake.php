<?php
/**
 * REST intake for front-end JS errors. Public by necessity (visitors are
 * not authenticated) — hardened accordingly.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Modules\JsDetective;

use Ravnsight\Detective\Core\SignalStore;

defined( 'ABSPATH' ) || exit;

final class Intake {

	/**
	 * Register the route.
	 */
	public static function register_route() {
		register_rest_route(
			'ravnsight/v1',
			'/js-error',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( self::class, 'permitted' ),
				'callback'            => array( self::class, 'handle' ),
			)
		);
	}

	/**
	 * Same-site + throttle gate.
	 *
	 * @return bool
	 */
	public static function permitted( $request = null ) {
		// Same-site: the reporter always sends from our own pages.
		$referer = wp_get_raw_referer();
		if ( ! $referer || 0 !== strpos( (string) $referer, home_url( '/' ) ) ) {
			return false;
		}

		// Nonce issued by the enqueued reporter script (sent in the JSON body since
		// sendBeacon cannot set headers; header accepted too). Raises the bar above
		// a spoofable Referer so random clients cannot inject/attribute signals.
		$nonce = '';
		if ( $request instanceof \WP_REST_Request ) {
			$nonce = (string) $request->get_param( '_wpnonce' );
			if ( '' === $nonce ) {
				$nonce = (string) $request->get_header( 'x_wp_nonce' );
			}
		}
		if ( ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return false;
		}

		// Per-IP throttle: 10 reports/minute and 50/hour is plenty for real errors —
		// a single bot or broken page must not flood the table.
		$ip   = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key  = 'ravndet_jsr_' . md5( $ip );
		$hkey = 'ravndet_jsh_' . md5( $ip );
		$n    = (int) get_transient( $key );
		$h    = (int) get_transient( $hkey );
		if ( $n >= 10 || $h >= 50 ) {
			return false;
		}
		set_transient( $key, $n + 1, MINUTE_IN_SECONDS );
		set_transient( $hkey, $h + 1, HOUR_IN_SECONDS );

		return true;
	}

	/**
	 * Record the error.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function handle( $request ) {
		$message = substr( sanitize_text_field( (string) $request->get_param( 'message' ) ), 0, 500 );
		$source  = substr( sanitize_text_field( (string) $request->get_param( 'source' ) ), 0, 300 );
		$source  = (string) preg_replace( '/[?#].*$/', '', $source ); // cache-busters / click ids are not identity
		$line    = absint( $request->get_param( 'line' ) );
		$col     = absint( $request->get_param( 'col' ) );
		$stack   = substr( sanitize_textarea_field( (string) $request->get_param( 'stack' ) ), 0, 1000 );
		$page    = substr( sanitize_text_field( (string) $request->get_param( 'page' ) ), 0, 200 );

		if ( '' === $message ) {
			return new \WP_REST_Response( null, 400 );
		}

		// Classify against real-world noise and attribute to the owning component
		// (from the source, or the wp-content path in the message/stack when the
		// source is empty — e.g. a promise rejection).
		$verdict = Classifier::classify( $message, $source, $stack );
		if ( $verdict['drop'] ) {
			// Accept so the browser does not retry, but store nothing: pure browser/
			// media/extension noise is not a site error. Counted for the dashboard.
			\Ravnsight\Detective\Support\FilteredCounter::bump( 'js' );
			return new \WP_REST_Response( null, 204 );
		}

		$context = array( 'source' => $source, 'line' => $line );
		if ( $col > 0 ) {
			$context['col'] = $col;
		}
		if ( '' !== $stack ) {
			$context['stack'] = $stack;
		}
		if ( 'site' !== $verdict['kind'] ) {
			$context['kind'] = $verdict['kind']; // 'external' | 'network' → "safe to ignore" badge
		}

		SignalStore::record(
			'error.js_error',
			$verdict['severity'],
			Classifier::canonical_message( $message ),
			array(
				'type'    => $verdict['component']['type'],
				'id'      => $verdict['component']['id'],
				'version' => '',
			),
			$context,
			$page
		);

		return new \WP_REST_Response( null, 204 );
	}
}
