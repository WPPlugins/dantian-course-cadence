<?php
/**
 * The `heading` shortcode attribute: where the shortcode's own title sits in the page outline.
 *
 * A theme (or a page builder) places a shortcode under whatever heading the page already has, so
 * the shortcode must not hard-code an h2. `heading` names the level of the shortcode's title and
 * everything the shortcode prints below it descends from that level, so the outline never skips
 * one (WCAG 1.3.1).
 *
 * Accepted values: `h2` to `h6`, `none` (no title of its own), and the booleans the attribute took
 * before levels existed (`true` is the default level, `false` is none).
 *
 * @since 1.1.0
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Heading level parsing and tag building.
 */
final class HeadingLevel {

	/** The level an unset `heading` attribute means. */
	public const DEFAULT_LEVEL = 2;

	/** The deepest level HTML has. */
	public const MAX_LEVEL = 6;

	/**
	 * Parse the `heading` attribute.
	 *
	 * `h2` to `h6` name the level. The values the attribute took before levels existed keep their
	 * meaning, so no page changes: `true`, `1`, `yes` and `on` are the default level, and anything
	 * else (`false`, `0`, `no`, `off`, `none`, empty, a typo) is no title, as the shortcode reference
	 * has always said ("any other value counts as off").
	 *
	 * @param mixed $value    The raw attribute.
	 * @param int   $fallback Level for a truthy value (2 to 6).
	 * @return int|null The title's level (2 to 6), or null when the shortcode prints no title of its own.
	 */
	public static function parse( $value, int $fallback = self::DEFAULT_LEVEL ): ?int {
		if ( true === $value ) {
			return max( 2, min( self::MAX_LEVEL, $fallback ) );
		}
		if ( ! is_scalar( $value ) ) {
			return null;
		}

		$value = strtolower( trim( (string) $value ) );

		if ( 1 === preg_match( '/^h([2-6])$/', $value, $match ) ) {
			return (int) $match[1];
		}
		if ( in_array( $value, [ '1', 'true', 'on', 'yes' ], true ) ) {
			return max( 2, min( self::MAX_LEVEL, $fallback ) );
		}

		return null;
	}

	/**
	 * The level $by steps below $level, never past h6.
	 *
	 * @param int $level Starting level.
	 * @param int $by    Steps down.
	 * @return int
	 */
	public static function below( int $level, int $by = 1 ): int {
		return max( 2, min( self::MAX_LEVEL, $level + $by ) );
	}

	/**
	 * An opening heading tag.
	 *
	 * @param int    $level     Heading level (2 to 6).
	 * @param string $css_class Optional class list.
	 * @param string $id        Optional id, for an `aria-labelledby` to point at.
	 * @return string e.g. `<h3 class="dcc-guidance-title">`.
	 */
	public static function open( int $level, string $css_class = '', string $id = '' ): string {
		$level = max( 2, min( self::MAX_LEVEL, $level ) );

		return sprintf(
			'<h%d%s%s>',
			$level,
			'' === $css_class ? '' : ' class="' . esc_attr( $css_class ) . '"',
			'' === $id ? '' : ' id="' . esc_attr( $id ) . '"'
		);
	}

	/**
	 * A closing heading tag.
	 *
	 * @param int $level Heading level (2 to 6).
	 * @return string
	 */
	public static function close( int $level ): string {
		return sprintf( '</h%d>', max( 2, min( self::MAX_LEVEL, $level ) ) );
	}

	/**
	 * A whole heading.
	 *
	 * @param int    $level     Heading level (2 to 6).
	 * @param string $html      The heading's content, already escaped.
	 * @param string $css_class Optional class list.
	 * @param string $id        Optional id.
	 * @return string
	 */
	public static function wrap( int $level, string $html, string $css_class = '', string $id = '' ): string {
		return self::open( $level, $css_class, $id ) . $html . self::close( $level );
	}
}
