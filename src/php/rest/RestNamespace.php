<?php
/**
 * The plugin's REST namespace.
 *
 * Every plugin route is registered under `dhcc/v1` through register_route(), the single
 * registration seam, and is_own_route() tells the response-hardening filters which requests
 * are the plugin's.
 *
 * @package    DantianCourseCadence
 * @subpackage REST
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST namespace registry.
 */
final class RestNamespace {

	/**
	 * The plugin's REST namespace.
	 */
	public const CURRENT = 'dhcc/v1';

	/**
	 * Register a route under the plugin namespace.
	 *
	 * @param string $route Route pattern, starting with `/`.
	 * @param array  $args  register_rest_route() arguments.
	 */
	public static function register_route( string $route, array $args ): void {
		register_rest_route( self::CURRENT, $route, $args );
	}

	/**
	 * Whether a request route belongs to the plugin.
	 *
	 * @param string $route Request route, e.g. `/dhcc/v1/courses`.
	 */
	public static function is_own_route( string $route ): bool {
		return str_starts_with( $route, '/' . self::CURRENT . '/' );
	}
}
