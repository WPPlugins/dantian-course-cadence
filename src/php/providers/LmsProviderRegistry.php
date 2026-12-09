<?php
/**
 * LMS Provider Registry
 *
 * Selects the active LMS provider at runtime. Mirrors the pattern from
 * Dantian Training Hub's `TAM_Enrollment_Provider_Registry`, scoped to
 * TLG's narrower interface.
 *
 * Selection precedence:
 *   1. Explicit override via the `dantian_course_cadence_lms_provider` filter, when the named
 *      provider is registered AND its `is_available()` returns true. This is
 *      a filter (not a stored option): it resolves in-memory with zero DB cost
 *      on every request when unhooked, and is the tiebreaker for a site running
 *      more than one supported LMS. A site/integration pins a provider with
 *      `add_filter( 'dantian_course_cadence_lms_provider', fn() => 'lifterlms' )`.
 *   2. First available provider in detection order: tutorlms → lifterlms → native.
 *   3. Any registered provider that reports available, even outside
 *      the canonical detection order (third-party adapters).
 *
 * Providers self-register on `plugins_loaded` priority 20 so the registry
 * is ready before `init` callbacks that read enrolments.
 *
 * @package DantianCourseCadence
 * @param LmsProviderInterface $provider Provider.
 */

namespace DantianCourseCadence\Providers;

use DantianCourseCadence\Contracts\LmsProviderInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Selects and memoises the active LMS provider at runtime.
 */
final class LmsProviderRegistry {

	/**
	 * Registered providers, keyed by ID.
	 *
	 * @var array<string, LmsProviderInterface>
	 */
	private static array $providers = [];

	/**
	 * Resolved active provider, memoised per request.
	 *
	 * @var LmsProviderInterface|null
	 */
	private static ?LmsProviderInterface $active = null;

	/**
	 * Re-entry guard for `active()`. If a settings read recurses back
	 * into the registry, the inner call falls through to detection-order
	 * resolution without reading settings, breaking the cycle.
	 *
	 * @var bool
	 */
	private static bool $resolving = false;

	/**
	 * Provider detection order. Native is last because it is always
	 * available and serves as the fallback.
	 *
	 * @var array<int, string>
	 */
	private static array $detection_order = [ 'tutorlms', 'lifterlms', 'native' ]; // LMS adapters first; Native is always-available fallback.

	/**
	 * Register a provider implementation.
	 *
	 * Idempotent — a provider with the same ID overwrites the previous
	 * registration. Resets the active-provider cache so the next call
	 * to `active()` re-runs detection.
	 *
	 * @param LmsProviderInterface $provider Provider instance to register.
	 */
	public static function register( LmsProviderInterface $provider ): void {
		self::$providers[ $provider->get_id() ] = $provider;
		self::$active                           = null;
	}

	/**
	 * Return all registered providers, keyed by ID.
	 *
	 * @return array<string, LmsProviderInterface>
	 */
	public static function all(): array {
		return self::$providers;
	}

	/**
	 * Return only providers reporting `is_available() === true`.
	 *
	 * @return array<string, LmsProviderInterface>
	 */
	public static function available(): array {
		return array_filter(
			self::$providers,
			static function ( LmsProviderInterface $provider ): bool {
				return $provider->is_available();
			}
		);
	}

	/**
	 * Resolve the active provider per the precedence rules.
	 *
	 * Returns null only when the registry is completely empty. Once
	 * Phase 1 lands and the bootstrap registers both Tutor and Native,
	 * this should never happen at runtime — Native is always available.
	 */
	public static function active(): ?LmsProviderInterface {
		if ( null !== self::$active ) {
			return self::$active;
		}

		// Re-entry guard. A `dantian_course_cadence_lms_provider` filter callback could recurse
		// back into here (e.g. by asking the registry which providers exist).
		// Skip the override branch and resolve by detection order, without
		// memoising, so a later top-level call still performs full resolution.
		if ( self::$resolving ) {
			return self::resolve_by_detection_order();
		}

		self::$resolving = true;
		try {
			// 1. Explicit override wins, if registered and available. Filter, not
			// an option — zero DB cost on every request when nothing hooks it.
			$explicit = (string) apply_filters( 'dantian_course_cadence_lms_provider', '' );
			if ( '' !== $explicit && isset( self::$providers[ $explicit ] ) ) {
				$candidate = self::$providers[ $explicit ];
				if ( $candidate->is_available() ) {
					self::$active = $candidate;
					return self::$active;
				}
			}

			// 2 + 3. Detection-order, then any-available fallback.
			$resolved = self::resolve_by_detection_order();
			if ( null !== $resolved ) {
				self::$active = $resolved;
				return self::$active;
			}

			// 4. Nothing registered or available — caller falls back.
			return null;
		} finally {
			self::$resolving = false;
		}
	}

	/**
	 * Settings-free resolution path used both as the body of `active()`
	 * once the explicit-setting branch has been considered, and as the
	 * fallback when a re-entry into `active()` is detected.
	 */
	private static function resolve_by_detection_order(): ?LmsProviderInterface {
		foreach ( self::$detection_order as $id ) {
			if ( ! isset( self::$providers[ $id ] ) ) {
				continue;
			}
			if ( self::$providers[ $id ]->is_available() ) {
				return self::$providers[ $id ];
			}
		}

		// Last-resort: any registered provider that reports available,
		// even outside the canonical detection order. Allows third.
		// parties to add a custom adapter via `register()` without.
		// modifying the plugin.
		$first_available = self::available();
		if ( ! empty( $first_available ) ) {
			return reset( $first_available );
		}

		return null;
	}

	/**
	 * Clear the memoised active-provider resolution.
	 *
	 * Public for tests and for code that changes the
	 * `dantian_course_cadence_lms_provider` filter result at runtime.
	 */
	public static function reset(): void {
		self::$active = null;
	}
}
