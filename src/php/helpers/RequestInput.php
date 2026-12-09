<?php
/**
 * Validation of ids read from a request.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Request input: ids validated, not coerced.
 *
 * absint() is a coercion, not a validation: `-3` becomes 3, so a malformed id silently names another
 * real record (R-30). An id read from a request goes through here instead.
 */
final class RequestInput {

	/**
	 * A positive whole-number id from a request array.
	 *
	 * Accepts a positive integer or its decimal string (surrounding whitespace allowed). Anything else
	 * (negative, zero, a decimal, trailing junk, empty, an array, a missing key) gives 0, which every
	 * caller already treats as "no id". The caller has done the request's nonce or capability check.
	 *
	 * @param array<string, mixed> $source The request array, still slashed (`$_POST`, `$_GET`).
	 * @param string               $key    The field holding the id.
	 * @return int The id, or 0 when the field is not a positive whole number.
	 */
	public static function positive_id( array $source, string $key ): int {
		$raw = $source[ $key ] ?? null;
		if ( ! is_string( $raw ) && ! is_int( $raw ) ) {
			return 0;
		}

		$id = filter_var( wp_unslash( $raw ), FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );

		return false === $id ? 0 : $id;
	}
}
