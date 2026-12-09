<?php
/**
 * Centralized caching service with invalidation.
 *
 * Provides a unified interface for caching timeline, prompt, instructor,
 * and enrollment data with the WordPress object cache.
 *
 * @package    Tutor_Learning_Guidance
 * @subpackage Services
 * @since      1.0.0
 * @param int $course_id Course ID.
 * @param callable $fetch_callback Fetch callback.
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cache service for managing plugin-wide caching operations.
 *
 * @since 1.0.0
 */
final class CacheService {

	/**
	 * Cache group for all plugin data.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private const CACHE_GROUP = 'dhcc_cache';

	/**
	 * Cache group for authorization authorities (course instructors, a user's enrolled courses).
	 *
	 * Registered non-persistent (register_groups()): these lists decide who may see or act on a
	 * course, and nothing reliably invalidates them when a member is removed in the LMS, so they
	 * are memoised for the current request only and never served across requests by a
	 * persistent object cache.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const AUTHZ_GROUP = 'dhcc_authz';

	/**
	 * Cache group for Native class reads (class rows and member lists, NativeClassRepository).
	 *
	 * Registered non-persistent (register_groups()): Training Hub writes the shared class tables
	 * directly, so a row or roster memoised here is kept for the current request only and never
	 * served across requests by a persistent object cache. The repository evicts a class's keys
	 * on every write it makes.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const NATIVE_GROUP = 'dhcc_native';

	/**
	 * Cache groups this plugin registers as non-persistent.
	 *
	 * @since 1.0.0
	 * @var array<int, string>
	 */
	public const NON_PERSISTENT_GROUPS = [ self::AUTHZ_GROUP, self::NATIVE_GROUP ];

	/**
	 * Default cache expiration time in seconds (1 hour).
	 *
	 * @since 1.0.0
	 * @var int
	 */
	private const DEFAULT_EXPIRATION = 3600;

	/**
	 * Cached stand-in for "this course has no active timeline today".
	 *
	 * An array, not null or false: wp_cache_get() returns false on a miss, and a persistent
	 * backend may not round-trip a stored null distinguishably, so the absence needs a value
	 * of its own. It lives under the same versioned key a row would, so every timeline write
	 * orphans it exactly as it orphans a cached row.
	 *
	 * @var array<string, bool>
	 */
	private const NO_TIMELINE = [ '__dhcc_no_timeline' => true ];

	/**
	 * Cache key prefix for timeline data.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private const PREFIX_TIMELINE = 'dhcc_timeline_';

	/**
	 * Cache key holding the timeline-cache write-version.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private const KEY_TIMELINE_VERSION = 'dhcc_timeline_version';

	/**
	 * Cache key prefix for prompt data.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private const PREFIX_PROMPTS = 'dhcc_prompts_';

	/**
	 * Cache key prefix for a timeline's full prompt list.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private const PREFIX_ALL_PROMPTS = 'dhcc_all_prompts_';

	/**
	 * Cache key prefix for a timeline's prompt-cache write-version.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private const PREFIX_PROMPTS_VERSION = 'dhcc_prompts_ver_';

	/**
	 * Cache key prefix for instructor data.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private const PREFIX_INSTRUCTORS = 'dhcc_instructors_';

	/**
	 * Register the plugin's non-persistent cache groups with the object cache.
	 *
	 * Hooked early on plugins_loaded, before any provider or service reads an authorization
	 * list, so a persistent object-cache drop-in keeps those groups in process memory only.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function register_groups(): void {
		wp_cache_add_non_persistent_groups( self::NON_PERSISTENT_GROUPS );
	}

	/**
	 * Get timeline for course with caching.
	 *
	 * Uses a callback pattern to fetch data only when not cached.
	 * The callback returns the active timeline row, or null when the course has none. Both
	 * answers are cached: a null is stored as the NO_TIMELINE sentinel, so a course without
	 * an active timeline is not re-queried on every read.
	 *
	 * @since 1.0.0
	 *
	 * @param int      $course_id      The course ID.
	 * @param callable $fetch_callback Callback to fetch data if not cached.
	 * @return array|null Timeline data or null if not found.
	 */
	public function get_course_timeline( int $course_id, callable $fetch_callback ): ?array {
		$cache_key = self::timeline_cache_key( $course_id );
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( self::NO_TIMELINE === $cached ) {
			return null;
		}

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$data = call_user_func( $fetch_callback );

		if ( is_array( $data ) ) {
			wp_cache_set( $cache_key, $data, self::CACHE_GROUP, self::DEFAULT_EXPIRATION );
			return $data;
		}

		wp_cache_set( $cache_key, self::NO_TIMELINE, self::CACHE_GROUP, self::DEFAULT_EXPIRATION );

		return null;
	}

	/**
	 * Get prompts for timeline/week with caching.
	 *
	 * Caches prompts by timeline ID, week number, and audience.
	 *
	 * @since 1.0.0
	 *
	 * @param int         $timeline_id    The timeline ID.
	 * @param int         $week           The week number.
	 * @param string|null $audience    The audience filter ('student', 'trainer', 'both', or null for all).
	 * @param callable    $fetch_callback Callback to fetch data if not cached.
	 * @return array Array of prompt data.
	 */
	public function get_timeline_prompts( int $timeline_id, int $week, ?string $audience, callable $fetch_callback ): array {
		$cache_key = sprintf(
			'%s%d_v%d_w%d_%s',
			self::PREFIX_PROMPTS,
			$timeline_id,
			self::prompt_cache_version( $timeline_id ),
			$week,
			$audience ?? 'all'
		);

		$cached = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( false !== $cached ) {
			return $cached;
		}

		$data = call_user_func( $fetch_callback );

		wp_cache_set( $cache_key, $data, self::CACHE_GROUP, self::DEFAULT_EXPIRATION );

		return $data;
	}

	/**
	 * Get every prompt of a timeline with caching.
	 *
	 * Shares the per-timeline prompt-cache version with get_timeline_prompts(), so one
	 * invalidate_timeline_prompts() orphans both.
	 *
	 * @since 1.0.0
	 *
	 * @param int      $timeline_id    The timeline ID.
	 * @param callable $fetch_callback Callback to fetch data if not cached.
	 * @return array Array of prompt data.
	 */
	public function get_all_timeline_prompts( int $timeline_id, callable $fetch_callback ): array {
		$cache_key = sprintf( '%s%d_v%d', self::PREFIX_ALL_PROMPTS, $timeline_id, self::prompt_cache_version( $timeline_id ) );
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( false !== $cached && is_array( $cached ) ) {
			return $cached;
		}

		$data = call_user_func( $fetch_callback );

		wp_cache_set( $cache_key, $data, self::CACHE_GROUP, self::DEFAULT_EXPIRATION );

		return $data;
	}

	/**
	 * Get course instructors, memoised for the current request.
	 *
	 * The list is an authorization authority (the trainer gates read it), so it lives in the
	 * non-persistent AUTHZ_GROUP: a trainer removed in the LMS loses access on the next request.
	 *
	 * @since 1.0.0
	 *
	 * @param int      $course_id      The course ID.
	 * @param callable $fetch_callback Callback to fetch data if not cached.
	 * @return array Array of instructor user IDs.
	 */
	public function get_course_instructors( int $course_id, callable $fetch_callback ): array {
		$cache_key = self::PREFIX_INSTRUCTORS . $course_id;
		$cached    = wp_cache_get( $cache_key, self::AUTHZ_GROUP );

		if ( false !== $cached ) {
			return $cached;
		}

		$data = call_user_func( $fetch_callback );

		wp_cache_set( $cache_key, $data, self::AUTHZ_GROUP );

		return $data;
	}

	/**
	 * Cache prefix for the per-user enrolled-courses list.
	 */
	private const PREFIX_USER_ENROLLED = 'dhcc_user_enrolled_';

	/**
	 * Get a user's enrolled-courses list, memoised for the current request.
	 *
	 * The list decides which courses the student page shows, so it lives in the
	 * non-persistent AUTHZ_GROUP: an unenrolment in the LMS takes effect on the next
	 * request. invalidate_user_enrolled_courses() keeps a same-request enrolment honest.
	 *
	 * @param int      $user_id        WP user ID.
	 * @param callable $fetch_callback Returns the enrolled-courses array.
	 * @return array<int, array{id:int, title:string, status:string}>
	 */
	public function get_user_enrolled_courses( int $user_id, callable $fetch_callback ): array {
		$cache_key = self::PREFIX_USER_ENROLLED . $user_id;
		$cached    = wp_cache_get( $cache_key, self::AUTHZ_GROUP );

		if ( false !== $cached && is_array( $cached ) ) {
			return $cached;
		}

		$data = call_user_func( $fetch_callback );
		wp_cache_set( $cache_key, $data, self::AUTHZ_GROUP );

		return $data;
	}

	/**
	 * Invalidate a user's cached enrolled-courses list. Call on enrol/unenrol.
	 *
	 * @param int $user_id WP user ID.
	 */
	public function invalidate_user_enrolled_courses( int $user_id ): bool {
		return wp_cache_delete( self::PREFIX_USER_ENROLLED . $user_id, self::AUTHZ_GROUP );
	}

	/**
	 * Invalidate timeline cache when updated.
	 *
	 * Should be called after any timeline modifications.
	 *
	 * @since 1.0.0
	 *
	 * @param int $course_id The course ID whose timeline was updated.
	 * @return bool True on success, false on failure.
	 */
	public function invalidate_timeline( int $course_id ): bool {
		$deleted = wp_cache_delete( self::timeline_cache_key( $course_id ), self::CACHE_GROUP );

		// The batch keys are md5-derived and cannot be deleted individually — bumping the
		// shared version orphans every timeline-derived entry at once.
		self::bump_timeline_cache_version();

		return $deleted;
	}

	/**
	 * Build the key of the reference-less ("today") active-timeline lookup for a course.
	 *
	 * Carries the active provider (a course id is unique only within its provider, and the
	 * lookup is scoped to it, so an answer must not outlive a provider switch), the site-local
	 * date (the answer changes at site midnight) and the timeline-cache version (bumped on
	 * every timeline write).
	 *
	 * @since 1.0.0
	 *
	 * @param int $course_id Course ID.
	 * @return string Cache key.
	 */
	private static function timeline_cache_key( int $course_id ): string {
		return sprintf(
			'%s%d_%s_%s_v%d',
			self::PREFIX_TIMELINE,
			$course_id,
			TimelineRepository::active_provider_id(),
			current_time( 'Y-m-d' ),
			self::timeline_cache_version()
		);
	}

	/**
	 * Current timeline-cache version.
	 *
	 * Every timeline-derived cache key (single and batch) embeds this number; a timeline
	 * write bumps it, which makes every previously cached answer unreachable regardless of
	 * how its key was built. Stored without expiry. A missing entry (first use, eviction,
	 * flush) is re-initialised to a time-based token so a re-created version can never
	 * collide with one that older keys were built from.
	 *
	 * @since 1.0.0
	 *
	 * @return int Version number.
	 */
	public static function timeline_cache_version(): int {
		return self::cache_version( self::KEY_TIMELINE_VERSION );
	}

	/**
	 * Bump the timeline-cache version, invalidating every timeline-derived cache entry.
	 *
	 * Called by the timeline repository on every write (create / update / delete), the single
	 * chokepoint all timeline writes pass through.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function bump_timeline_cache_version(): void {
		self::bump_cache_version( self::KEY_TIMELINE_VERSION );
		self::forget_pending_summaries();
	}

	/**
	 * Invalidate the cached pending catch-up totals and per-course summaries (PERF-04, R10).
	 *
	 * Who is behind is computed from the active timeline and its prompts, so the two write
	 * chokepoints here (every timeline write and every prompt write) invalidate it too.
	 *
	 * @return void
	 */
	private static function forget_pending_summaries(): void {
		require_once DHCC_PLUGIN_DIR . '/src/php/services/PendingCatchupService.php';
		PendingCatchupService::invalidate_totals_cache();
	}

	/**
	 * Current prompt-cache version of one timeline.
	 *
	 * Every prompt-cache key of the timeline (each week and audience, and the all-prompts
	 * list) embeds this number, so a bump orphans all of them without enumerating weeks.
	 *
	 * @since 1.0.0
	 *
	 * @param int $timeline_id Timeline ID.
	 * @return int Version number.
	 */
	private static function prompt_cache_version( int $timeline_id ): int {
		return self::cache_version( self::PREFIX_PROMPTS_VERSION . $timeline_id );
	}

	/**
	 * Read a cache write-version, initialising it when missing.
	 *
	 * Stored without expiry. A missing entry (first use, eviction, flush) is re-initialised to
	 * a time-based token so a re-created version can never collide with one that older keys
	 * were built from.
	 *
	 * @param string $version_key Cache key holding the version.
	 * @return int Version number.
	 */
	private static function cache_version( string $version_key ): int {
		$version = wp_cache_get( $version_key, self::CACHE_GROUP );

		if ( is_numeric( $version ) && (int) $version > 0 ) {
			return (int) $version;
		}

		$version = self::new_version_token();

		// add() so a concurrent initialiser wins rather than being overwritten.
		if ( ! wp_cache_add( $version_key, $version, self::CACHE_GROUP ) ) {
			$existing = wp_cache_get( $version_key, self::CACHE_GROUP );
			if ( is_numeric( $existing ) && (int) $existing > 0 ) {
				return (int) $existing;
			}
		}

		return $version;
	}

	/**
	 * Bump a cache write-version, orphaning every key built from the previous one.
	 *
	 * @param string $version_key Cache key holding the version.
	 * @return void
	 */
	private static function bump_cache_version( string $version_key ): void {
		$current = wp_cache_get( $version_key, self::CACHE_GROUP );

		if ( is_numeric( $current ) && (int) $current > 0 && false !== wp_cache_incr( $version_key, 1, self::CACHE_GROUP ) ) {
			return;
		}

		// Absent, or the backend cannot increment: set a strictly newer value.
		$next = max( (int) $current + 1, self::new_version_token() );
		wp_cache_set( $version_key, $next, self::CACHE_GROUP );
	}

	/**
	 * A fresh, time-based version token (milliseconds since the epoch).
	 *
	 * @return int Token.
	 */
	private static function new_version_token(): int {
		return (int) floor( microtime( true ) * 1000 );
	}

	/**
	 * Invalidate every cached prompt list of a timeline.
	 *
	 * Bumps the timeline's prompt-cache version, which orphans every per-week, per-audience
	 * and all-prompts entry at once, whatever week numbers the timeline uses. A single-week
	 * write invalidates the whole timeline too: prompt writes are rare and the reads rebuild
	 * cheaply.
	 *
	 * @since 1.0.0
	 *
	 * @param int $timeline_id The timeline ID whose prompts were written.
	 * @return void
	 */
	public function invalidate_timeline_prompts( int $timeline_id ): void {
		self::bump_cache_version( self::PREFIX_PROMPTS_VERSION . $timeline_id );
		self::forget_pending_summaries();
	}
}
