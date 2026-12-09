<?php
/**
 * Scrubs anything that could identify people before it is stored —
 * and, in Pro, before anything is ever transmitted. The rules mirror
 * docs/DATA-POLICY.md in the platform repo; both sides run the same rules.
 * A failure to redact fails CLOSED: callers drop the payload.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Support;

defined( 'ABSPATH' ) || exit;

final class Redactor {

	const MASK = '[redacted]';

	/**
	 * Redact free text (error messages). Null on failure.
	 *
	 * @param string $text Raw text.
	 * @return string|null
	 */
	public static function text( $text ) {
		$patterns = array(
			'/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/'  => self::MASK, // e-mail
			'/\b\d(?:[ -]?\d){12,18}\b/'                       => self::MASK, // card-like
			'/\b[A-Z]{2}\d{2}[A-Z0-9]{10,30}\b/'                => self::MASK, // IBAN-like
			'/\b\+?\d[\d \-()]{7,}\d\b/'                        => self::MASK, // phone-like
		);

		// Dates and timestamps ("2026-12-31", "2026-12-31 (58 days)") are not phone
		// numbers: shield them from the digit-run rules, restore them afterwards.
		$kept = array();
		$text = (string) preg_replace_callback(
			// …and neither is a byte count: "Allowed memory size of 268435456 bytes
			// exhausted (tried to allocate 20480 bytes)" lost both of its numbers to the
			// phone rule, which are the whole point of that message.
			'/\b\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}(?::\d{2})?)?(?:\s*\(\d{1,4} (?:days?|dagar|hours?|timmar)\))?|\b\d{1,20}(?= bytes\b)/u',
			static function ( $m ) use ( &$kept ) {
				$kept[] = $m[0];
				return "\x1E" . ( count( $kept ) - 1 ) . "\x1E";
			},
			(string) $text
		);

		$result = preg_replace( array_keys( $patterns ), array_values( $patterns ), $text );
		if ( null === $result ) {
			return null;
		}
		$result = (string) preg_replace_callback(
			"/\x1E(\d+)\x1E/",
			static function ( $m ) use ( $kept ) {
				return $kept[ (int) $m[1] ] ?? '';
			},
			$result
		);

		return self::truncate_path( $result );
	}

	/**
	 * Redact a URI: keep the path, strip every query value.
	 *
	 * @param string $uri Raw URI.
	 * @return string
	 */
	public static function uri( $uri ) {
		if ( '' === $uri ) {
			return '';
		}
		$parts = explode( '?', $uri, 2 );
		$path  = $parts[0];
		if ( ! isset( $parts[1] ) || '' === $parts[1] ) {
			return $path;
		}
		$keys = array();
		foreach ( explode( '&', $parts[1] ) as $pair ) {
			$keys[] = strtok( $pair, '=' ) . '=' . self::MASK;
		}

		return $path . '?' . implode( '&', $keys );
	}

	/**
	 * Redact a context array recursively. Null on failure.
	 *
	 * @param array $context Raw context.
	 * @return array|null
	 */
	public static function context( array $context ) {
		$clean = array();
		foreach ( $context as $key => $value ) {
			if ( is_array( $value ) ) {
				$value = self::context( $value );
				if ( null === $value ) {
					return null;
				}
			} elseif ( is_string( $value ) ) {
				$value = self::text( $value );
				if ( null === $value ) {
					return null;
				}
			} elseif ( ! is_scalar( $value ) && null !== $value ) {
				continue; // Objects/resources are never stored.
			}
			$clean[ (string) $key ] = $value;
		}

		return $clean;
	}

	/**
	 * Truncate absolute paths to wp-content/… — full server paths are
	 * never needed for attribution (DATA-POLICY).
	 *
	 * @param string $text Text possibly containing paths.
	 * @return string
	 */
	public static function truncate_path( $text ) {
		$text = (string) $text;

		// Standard layout (and Bedrock's core, which still lives under wp/):
		// collapse everything in front of the wp-content|includes|admin folder.
		$text = preg_replace( '#(?:/[^\s:]+)*/(wp-(?:content|includes|admin)/)#', '…/$1', $text );

		// Non-standard content dirs (e.g. Bedrock's app/): plugins, themes and
		// uploads sit OUTSIDE any wp-* folder, so the rule above would leave the
		// full absolute server path exposed. Collapse using the real content-dir
		// basename. Kept byte-identical with the drop-in fatal handler so the same
		// fatal lands on one fingerprint, not two.
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$base = basename( rtrim( str_replace( '\\', '/', WP_CONTENT_DIR ), '/' ) );
			if ( '' !== $base && 'wp-content' !== $base ) {
				$text = preg_replace( '#(?:/[^\s:]+)*/(' . preg_quote( $base, '#' ) . '/(?:plugins|themes|mu-plugins|uploads)/)#', '…/$1', $text );
			}
		}

		return $text;
	}
}
