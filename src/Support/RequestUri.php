<?php
/**
 * The address of the current request, cleaned for storage.
 *
 * NOT sanitize_text_field(): that removes every percent-encoded byte, so
 * "/tj%C3%A4nster/" became "/tjnster/", an address that does not exist. The link
 * back to the page was then wrong for every URL with å, ä, ö or any encoded
 * character, and a broken link to such a page could never be confirmed.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Support;

defined( 'ABSPATH' ) || exit;

final class RequestUri {

	const MAX_LENGTH = 2000;

	/**
	 * Keep the address as the browser sent it, minus what must never be stored:
	 * control characters, whitespace and the characters that could break out of an
	 * HTML attribute. Always escaped again on output.
	 *
	 * @param mixed $raw The raw REQUEST_URI (already unslashed).
	 * @return string
	 */
	public static function clean( $raw ) {
		if ( ! is_string( $raw ) ) {
			return '';
		}
		$uri = (string) preg_replace( '/[\x00-\x20\x7F<>"\'`\\\\]/', '', $raw );

		return substr( $uri, 0, self::MAX_LENGTH );
	}

	/** The cleaned address of this request, or '' outside a web request. */
	public static function current() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only diagnostic; cleaned by clean().
		return isset( $_SERVER['REQUEST_URI'] ) ? self::clean( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
	}
}
