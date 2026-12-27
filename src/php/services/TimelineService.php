<?php
/**
 * Business logic for timelines, including cloning and week calculations.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

use DateTime;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/repositories/TimelineRepository.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/CacheService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CronScheduler.php';

/**
 * Timeline service.
 */
final class TimelineService {
	/**
	 * Repository.
	 *
	 * @var TimelineRepository
	 */
	private TimelineRepository $repository;
	/**
	 * Cache.
	 *
	 * @var CacheService
	 */
	private CacheService $cache;

	private const ALLOWED_TYPES = [ 'fixed', 'rolling' ];

	/**
	 * Map legacy timeline type strings (from DB rows created pre-W2) to canonical types.
	 */
	private const LEGACY_TYPE_MAP = [
		'semester'  => 'fixed',
		'custom'    => 'fixed',
		'enrolment' => 'rolling',
	];

	/**
	 * Far-future sentinel end date for rolling timelines (always active).
	 */
	private const ROLLING_END_DATE = '2099-12-31 23:59:59';

	/**
	 * Per-request memo of the provider's enrolment-date answers (PERF-08):
	 * provider id => course ref => user id => date. A null answer ("not enrolled") is
	 * kept too; a new enrolment forgets its pair (forget_enrollment_date()).
	 *
	 * @var array<string, array<int, array<int, string|null>>>
	 */
	private static array $enrollment_dates = [];

	/**
	 * Initialize timeline service dependencies.
	 *
	 * @param CacheService|null $cache Optional cache service.
	 */
	public function __construct( ?CacheService $cache = null ) {
		$this->repository = new TimelineRepository();
		$this->cache      = $cache ?? new CacheService();
	}

	/**
	 * Create a timeline for a course.
	 *
	 * @param int    $course_id  Course ID.
	 * @param string $type       Timeline type.
	 * @param string $start_date Start date.
	 * @param string $end_date   End date.
	 * @param array  $meta       Optional timeline metadata.
	 * @return int Created timeline ID, or 0 when a fixed timeline's dates cannot be parsed or the insert fails.
	 */
	public function create_timeline( int $course_id, string $type, string $start_date, string $end_date, array $meta = [] ): int {
		$type = $this->normalize_type( $type );

		if ( 'rolling' === $type ) {
			$resolved_start = current_time( 'mysql' );
			$resolved_end   = self::ROLLING_END_DATE;
		} else {
			$dates = $this->normalize_dates( $start_date, $end_date );
			if ( null === $dates ) {
				return 0;
			}
			$resolved_start = $dates['start'];
			$resolved_end   = $dates['end'];
		}

		$timeline_id = $this->repository->create_timeline(
			[
				'course_id'     => $course_id,
				'timeline_type' => $type,
				'start_date'    => $resolved_start,
				'end_date'      => $resolved_end,
				'meta'          => $meta,
			]
		);

		if ( $timeline_id > 0 ) {
			$this->log_audit( 'created', $timeline_id, [ 'course_id' => $course_id ] );
		}

		return $timeline_id;
	}

	/**
	 * Retrieve all timelines for a course.
	 *
	 * @param int $course_id Course ID.
	 * @return array Timeline rows.
	 */
	public function get_course_timelines( int $course_id ): array {
		return $this->repository->get_by_course( $course_id );
	}

	/**
	 * Count timelines per course in a single query.
	 *
	 * @param int[] $course_ids Course IDs to count for.
	 * @return array<int,int> Map of course_id => timeline count; courses with none are omitted.
	 */
	public function count_by_courses( array $course_ids ): array {
		return $this->repository->count_by_courses( $course_ids );
	}

	/**
	 * Retrieve active timelines for multiple courses in a single query.
	 *
	 * Returns a map of course_id => timeline array for all supplied courses that
	 * have an active timeline at the current time. Courses with no active timeline
	 * are omitted from the map. Results are cached for the request lifetime.
	 *
	 * @since 1.0.0
	 * @param int[]       $course_ids     Array of course IDs to look up.
	 * @param string|null $reference_date Optional reference datetime (Y-m-d H:i:s). Defaults to now.
	 * @return array<int, array> Map of course_id => timeline row array.
	 */
	public function get_active_timelines_for_courses( array $course_ids, ?string $reference_date = null ): array {
		if ( empty( $course_ids ) ) {
			return [];
		}

		$sorted_ids = $course_ids;
		sort( $sorted_ids );
		$cache_key = $this->batch_cache_key( 'dhcc_batch_timelines_', $sorted_ids, $reference_date );
		$cached    = wp_cache_get( $cache_key, 'dhcc_cache' );

		if ( false !== $cached ) {
			return $cached;
		}

		$data = $this->repository->get_active_timelines_for_courses( $course_ids, $reference_date );

		wp_cache_set( $cache_key, $data, 'dhcc_cache', 3600 );

		return $data;
	}

	/**
	 * Build the cache key of a batch timeline lookup.
	 *
	 * Embeds the timeline-cache write-version (bumped by every timeline write, so a write
	 * orphans every batch key) and — for the reference-less "now" lookup — the site-local
	 * date, so a cached answer never outlives the day it was computed for. An explicit
	 * reference keeps its own string.
	 *
	 * @param string      $prefix         Key prefix.
	 * @param int[]       $sorted_ids     Sorted course IDs.
	 * @param string|null $reference_date Optional reference datetime.
	 * @return string Cache key.
	 */
	private function batch_cache_key( string $prefix, array $sorted_ids, ?string $reference_date ): string {
		$reference = $reference_date ?? 'today:' . current_time( 'Y-m-d' );

		// The batch reads are scoped to the active provider (course ids are unique only within one),
		// so a cached answer must not outlive a provider switch.
		return $prefix . 'v' . CacheService::timeline_cache_version() . '_' . md5( implode( ',', $sorted_ids ) . '|' . $reference . '|' . TimelineRepository::active_provider_id() );
	}

	/**
	 * Retrieve the earliest upcoming (not-yet-started) timeline for multiple courses.
	 *
	 * The batched counterpart to get_upcoming_timeline(): returns a map of
	 * course_id => timeline array for all supplied courses that have a timeline
	 * starting after the reference time. Courses with no upcoming timeline are
	 * omitted. Results are cached for the request lifetime.
	 *
	 * @since 1.0.0
	 * @param int[]       $course_ids     Array of course IDs to look up.
	 * @param string|null $reference_date Optional reference datetime (Y-m-d H:i:s). Defaults to now.
	 * @return array<int, array> Map of course_id => timeline row array.
	 */
	public function get_upcoming_timelines_for_courses( array $course_ids, ?string $reference_date = null ): array {
		if ( empty( $course_ids ) ) {
			return [];
		}

		$sorted_ids = $course_ids;
		sort( $sorted_ids );
		$cache_key = $this->batch_cache_key( 'dhcc_batch_upcoming_', $sorted_ids, $reference_date );
		$cached    = wp_cache_get( $cache_key, 'dhcc_cache' );

		if ( false !== $cached ) {
			return $cached;
		}

		$data = $this->repository->get_upcoming_timelines_for_courses( $course_ids, $reference_date );

		wp_cache_set( $cache_key, $data, 'dhcc_cache', 3600 );

		return $data;
	}

	/**
	 * Retrieve the most recently starting timeline for multiple courses.
	 *
	 * One query, most-recent-by-start row per course, with no active-window filter, so the
	 * row may be finished, running or not yet started. A surface that shows "the" timeline of
	 * a course reads resolve_display_timelines() instead, which prefers the active one.
	 *
	 * @since 1.0.0
	 * @param int[] $course_ids Array of course IDs.
	 * @return array<int, array> Map of course_id => timeline row.
	 */
	public function get_latest_timelines_for_courses( array $course_ids ): array {
		return $this->repository->get_latest_timelines_for_courses( $course_ids );
	}

	/**
	 * Resolve, per course, the one timeline a surface displays and its status (LMS-01).
	 *
	 * The single rule every batch read site shares, so the student view, the dispatch and the
	 * preview cannot each pick a different timeline for the same course:
	 *  1. the ACTIVE timeline at the reference (get_active_timelines_for_courses(), same rule
	 *     and tie-break as get_active_timeline());
	 *  2. otherwise the nearest UPCOMING one (get_upcoming_timelines_for_courses());
	 *  3. otherwise the latest-by-start one, which, with neither active nor upcoming left,
	 *     has necessarily ENDED.
	 * Each later read runs only over the courses still unresolved. Courses with no timeline
	 * are omitted.
	 *
	 * @param int[]       $course_ids Course IDs.
	 * @param string|null $reference  Reference datetime (Y-m-d H:i:s, site-local). Defaults to now.
	 * @return array<int, array{timeline: array, status: 'active'|'upcoming'|'ended'}> Map of course_id => resolution.
	 */
	public function resolve_display_timelines( array $course_ids, ?string $reference = null ): array {
		$course_ids = array_values( array_unique( array_map( 'intval', $course_ids ) ) );
		if ( empty( $course_ids ) ) {
			return [];
		}

		$resolved = [];
		$reads    = [
			'active'   => fn( array $ids ): array => $this->get_active_timelines_for_courses( $ids, $reference ),
			'upcoming' => fn( array $ids ): array => $this->get_upcoming_timelines_for_courses( $ids, $reference ),
			'ended'    => fn( array $ids ): array => $this->get_latest_timelines_for_courses( $ids ),
		];

		$pending = $course_ids;
		foreach ( $reads as $status => $read ) {
			if ( empty( $pending ) ) {
				break;
			}
			foreach ( $read( $pending ) as $course_id => $timeline ) {
				$resolved[ (int) $course_id ] = [
					'timeline' => $timeline,
					'status'   => $status,
				];
			}
			$pending = array_values( array_diff( $pending, array_keys( $resolved ) ) );
		}

		return $resolved;
	}

	/**
	 * Return course IDs (from the given set) that have at least one timeline.
	 *
	 * @param int[] $course_ids Course IDs to check.
	 * @return int[] Course IDs that have timelines.
	 */
	public function get_courses_with_timelines( array $course_ids ): array {
		if ( empty( $course_ids ) ) {
			return [];
		}

		return $this->repository->get_course_ids_with_timelines( $course_ids );
	}

	/**
	 * Retrieve a single timeline by its ID.
	 *
	 * @param int $timeline_id Timeline ID.
	 * @return array|null Timeline row or null.
	 */
	public function get_timeline_by_id( int $timeline_id ): ?array {
		return $this->repository->get_by_id( $timeline_id );
	}

	/**
	 * Retrieve several timelines by ID in one query.
	 *
	 * The batch form of get_timeline_by_id(), with the same (repository-owned) scoping: rows come
	 * back keyed by timeline ID, and an unknown ID is simply absent.
	 *
	 * @param int[] $timeline_ids Timeline IDs.
	 * @return array<int, array<string, mixed>> Timeline rows keyed by timeline ID.
	 */
	public function get_timelines_by_ids( array $timeline_ids ): array {
		return $this->repository->get_by_ids( $timeline_ids );
	}

	/**
	 * Retrieve the timeline active for a course on a given date.
	 *
	 * The rule is the same one has_started() and has_ended() use: calendar DATES
	 * compared against the site-local clock (DECISIONS 2026-06-15), time of day
	 * ignored. A timeline is active from its start date through its end date
	 * INCLUSIVE — a fixed timeline finishes the day after its end_date (see
	 * has_ended()), so the dispatch on the end date itself still belongs to it.
	 * The first match in get_course_timelines() order wins.
	 *
	 * Only the reference-less "today" lookup is cached: the cache key is the course
	 * ID plus the site-local date and the timeline-cache write-version, so an explicit
	 * $reference_date is computed directly and neither reads nor writes it.
	 *
	 * @param int         $course_id      Course ID.
	 * @param string|null $reference_date Optional reference date/datetime; defaults to site-local now.
	 * @return array|null Active timeline row or null.
	 */
	public function get_active_timeline( int $course_id, ?string $reference_date = null ): ?array {
		if ( null !== $reference_date ) {
			return $this->find_active_timeline( $course_id, $reference_date );
		}

		return $this->cache->get_course_timeline(
			$course_id,
			function () use ( $course_id ) {
				return $this->find_active_timeline( $course_id, current_time( 'mysql' ) );
			}
		);
	}

	/**
	 * Find the first timeline of a course whose start..end date range (inclusive) covers a date.
	 *
	 * Uncached computation behind get_active_timeline(); compares calendar dates only.
	 *
	 * @param int    $course_id      Course ID.
	 * @param string $reference_date Reference date/datetime (any DateTime-parseable string).
	 * @return array|null Matching timeline row or null.
	 */
	private function find_active_timeline( int $course_id, string $reference_date ): ?array {
		return self::first_covering( $this->get_course_timelines( $course_id ), $reference_date );
	}

	/**
	 * The first of these timelines whose dates cover a day: the one definition of "current".
	 *
	 * @param array  $timelines      Rows of one course in start_date, id order.
	 * @param string $reference_date Reference date/datetime.
	 * @return array|null Matching row or null.
	 */
	private static function first_covering( array $timelines, string $reference_date ): ?array {
		$reference_day = ( new DateTime( $reference_date ) )->format( 'Y-m-d' );

		foreach ( $timelines as $timeline ) {
			$start = DateTime::createFromFormat( 'Y-m-d H:i:s', $timeline['start_date'] );
			$end   = DateTime::createFromFormat( 'Y-m-d H:i:s', $timeline['end_date'] );

			if ( ! $start || ! $end ) {
				continue;
			}

			// 'Y-m-d' strings sort chronologically, so a string compare is a date compare.
			if ( $reference_day >= $start->format( 'Y-m-d' ) && $reference_day <= $end->format( 'Y-m-d' ) ) {
				return $timeline;
			}
		}

		return null;
	}

	/**
	 * Shared "has this timeline started?" predicate (R2-6).
	 *
	 * One definition for every surface — student page, dispatch, email
	 * preview — so "active", "upcoming", and "week 0" cannot drift apart
	 * across the UI again.
	 *
	 * @param array       $timeline Timeline row.
	 * @param string|null $date     Reference date (defaults to site now).
	 * @return bool True when the reference date is on/after the start date.
	 */
	public static function has_started( array $timeline, ?string $date = null ): bool {
		$start = DateTime::createFromFormat( 'Y-m-d H:i:s', $timeline['start_date'] ?? '' );
		if ( ! $start ) {
			return false;
		}
		return new DateTime( $date ?? current_time( 'mysql' ) ) >= $start;
	}

	/**
	 * Retrieve the next not-yet-started timeline for a course, if any (R2-6).
	 *
	 * Lets surfaces distinguish "no timeline exists" from "a timeline exists
	 * but starts on {date}" — two states that previously shared one
	 * misleading message.
	 *
	 * @param int         $course_id      Course ID.
	 * @param string|null $reference_date Optional reference date.
	 * @return array|null The upcoming timeline row with the earliest start, or null.
	 */
	public function get_upcoming_timeline( int $course_id, ?string $reference_date = null ): ?array {
		$reference      = new DateTime( $reference_date ?? current_time( 'mysql' ) );
		$upcoming       = null;
		$upcoming_start = null;

		foreach ( $this->get_course_timelines( $course_id ) as $timeline ) {
			$start = DateTime::createFromFormat( 'Y-m-d H:i:s', $timeline['start_date'] );
			if ( ! $start || $start <= $reference ) {
				continue;
			}
			if ( null === $upcoming_start || $start < $upcoming_start ) {
				$upcoming       = $timeline;
				$upcoming_start = $start;
			}
		}

		return $upcoming;
	}

	/**
	 * Return true when the stored type string represents a rolling timeline.
	 *
	 * Accepts both canonical ('rolling') and legacy ('enrolment') values so
	 * callers that read raw DB rows don't need to normalise first.
	 *
	 * @param array $timeline Timeline row.
	 * @return bool
	 */
	public static function is_rolling( array $timeline ): bool {
		$type = strtolower( $timeline['timeline_type'] ?? '' );
		return 'rolling' === $type || 'enrolment' === $type;
	}

	/**
	 * Total scheduled weeks for a FIXED timeline: the week its last day falls in, less break weeks (R-3, R-06, AS-01).
	 *
	 * The single upper-bound source: the student renderer clamps the displayed current/
	 * requested week to this so the heading, week-nav, and progress bar agree. It counts the
	 * way calculate_week_number() does, so the last day is always in the last week. The progress bar reads this same method, so
	 * there is one formula. Returns 0 for a rolling timeline (open-ended → no meaningful
	 * cap) or unparseable dates (caller treats 0 as "do not clamp").
	 *
	 * @param array $timeline Timeline row.
	 * @return int Total weeks (>= 1) for a fixed timeline, else 0.
	 */
	public static function get_total_weeks( array $timeline ): int {
		if ( self::is_rolling( $timeline ) ) {
			return 0;
		}
		$start = DateTime::createFromFormat( 'Y-m-d H:i:s', $timeline['start_date'] ?? '' );
		$end   = DateTime::createFromFormat( 'Y-m-d H:i:s', $timeline['end_date'] ?? '' );
		if ( ! $start || ! $end ) {
			return 0;
		}
		// Calendar days less the break days calculate_week_number() subtracts (same
		// break_days_between() source), in whole weeks. A break pauses the week count, so
		// the raw calendar span over-reports by the weeks the breaks removed (R-06).
		$start->setTime( 0, 0, 0 );
		$end->setTime( 0, 0, 0 );
		if ( $end < $start ) {
			return 1;
		}
		$total_days = (int) $start->diff( $end )->format( '%a' );
		$net_days   = $total_days - self::break_days_between( $timeline, $start, $end );
		// The end date is a day of the schedule, so the total is the week that day falls in (AS-01).
		return max( 1, (int) floor( $net_days / 7 ) + 1 );
	}

	/**
	 * Which weeks of a timeline have a student prompt (R2-02).
	 *
	 * A fixed timeline is measured against get_total_weeks(), so `missing` lists every uncovered
	 * week in 1..total (the tail included). A rolling timeline has no length: `total` is 0 and
	 * `missing` lists only the gaps INSIDE 1..the last covered week, since the weeks after it are
	 * not yet written rather than skipped. `covered` counts the distinct weeks inside that range.
	 *
	 * @param array $timeline Timeline row.
	 * @param int[] $weeks    Week numbers that carry a student prompt (any order, duplicates allowed).
	 * @return array{total:int, covered:int, missing:array<int,array{0:int,1:int}>} `missing` is a list of inclusive [first, last] week ranges.
	 */
	public static function coverage( array $timeline, array $weeks ): array {
		$total = self::get_total_weeks( $timeline );
		$have  = array_flip(
			array_filter(
				array_map( 'intval', $weeks ),
				static fn( int $week ): bool => $week >= 1 && ( 0 === $total || $week <= $total )
			)
		);
		$last  = 0 === $total ? ( $have ? max( array_keys( $have ) ) : 0 ) : $total;

		$missing = [];
		$open    = 0;
		for ( $week = 1; $week <= $last; $week++ ) {
			if ( isset( $have[ $week ] ) ) {
				if ( $open ) {
					$missing[] = [ $open, $week - 1 ];
					$open      = 0;
				}
			} elseif ( ! $open ) {
				$open = $week;
			}
		}
		if ( $open ) {
			$missing[] = [ $open, $last ];
		}

		return [
			'total'   => $total,
			'covered' => count( $have ),
			'missing' => $missing,
		];
	}

	/**
	 * Normalise a timeline-type string to canonical 'fixed' or 'rolling'.
	 *
	 * Public static variant so callers outside this class can use it without
	 * instantiating the service.
	 *
	 * @param string $type Raw type string (may be legacy).
	 * @return string 'fixed' or 'rolling'.
	 */
	public static function canonical_type( string $type ): string {
		$lower = strtolower( sanitize_text_field( $type ) );
		return self::LEGACY_TYPE_MAP[ $lower ] ?? ( in_array( $lower, self::ALLOWED_TYPES, true ) ? $lower : 'fixed' );
	}

	/**
	 * Calculate week number within a timeline for a given date.
	 *
	 * Break periods stored in the timeline meta are subtracted from the
	 * elapsed days so that week numbers "pause" during breaks and resume
	 * afterwards. Each break subtracts whole weeks only (rounded to the
	 * nearest 7 days) so that padding days count as one teaching-week pause.
	 *
	 * For rolling timelines, pass the student's enrollment date as
	 * $enrollment_date so the week count anchors to their personal start,
	 * not the timeline creation date. Admin/trainer views that have no
	 * per-student context may omit $enrollment_date; they receive the
	 * "timeline-age" week (weeks since the timeline was created).
	 *
	 * Example: week 7 → 1-week break (9 calendar days) → week 8.
	 *
	 * @param array       $timeline        Timeline row (must include 'meta' for breaks).
	 * @param string      $date            Target date (reference "now").
	 * @param string|null $enrollment_date Student enrollment date (rolling timelines only).
	 * @return int Calculated week number.
	 */
	public function calculate_week_number( array $timeline, string $date, ?string $enrollment_date = null ): int {
		if ( self::is_rolling( $timeline ) && null !== $enrollment_date ) {
			$start = DateTime::createFromFormat( 'Y-m-d H:i:s', $enrollment_date );
			if ( ! $start ) {
				$start = new DateTime( $enrollment_date );
			}
		} else {
			$start = DateTime::createFromFormat( 'Y-m-d H:i:s', $timeline['start_date'] );
		}

		$target = new DateTime( $date );

		if ( ! $start ) {
			return 1;
		}

		// FR-1: the week number is a whole-DAY concept — being enrolled at any time
		// on day X means day X is day 0 of week 1. A rolling enrollment carries a
		// time-of-day (e.g. 20:16:39), but the all-courses student page passes a
		// midnight target ( current_time( 'Y-m-d' ) ). Without normalising, the
		// enrollment-day target ( 00:00 ) read as BEFORE the start ( 20:16 ) → week 0
		// → the page showed "Guidance begins on {today}" for the whole first day,
		// while the single-course branch ( current_time( 'mysql' ) ) showed week 1.
		// Strip the time from both operands so the week never depends on the clock.
		$start->setTime( 0, 0, 0 );
		$target->setTime( 0, 0, 0 );

		// R2-6: a date BEFORE the start is week 0 ("not started"), never week 1.
		// DateInterval's %a is an ABSOLUTE day count, so without this signed
		// check a pre-start timeline read as already being in week 1 — the
		// student page showed week-1 content days early while dispatch and the
		// email preview both (correctly) treated the timeline as not started.
		if ( $target < $start ) {
			return 0;
		}

		$total_days = (int) $start->diff( $target )->format( '%a' );

		$adjusted_days = max( 0, $total_days - self::break_days_between( $timeline, $start, $target ) );

		return (int) floor( $adjusted_days / DateHelper::DAYS_PER_WEEK ) + 1;
	}

	/**
	 * The furthest week the timeline has reached by a date.
	 *
	 * A break of 4 to 6 (or 11 to 13) days counts as whole weeks once it is over, so the week number
	 * can step back for up to three days (kept on purpose: records/decisions/email-features.md,
	 * 2026-09-21). A rule about weeks already behind the class must not step back with it, so this is
	 * the higher of the week number and the week each finished break was entered from.
	 *
	 * @param array  $timeline Timeline row.
	 * @param string $date     Reference date.
	 * @return int Week number; 0 when not started.
	 */
	public function furthest_week( array $timeline, string $date ): int {
		$week  = $this->calculate_week_number( $timeline, $date );
		$today = substr( $date, 0, 10 );
		foreach ( self::break_periods( $timeline ) as $break ) {
			$parsed = self::parse_break( $break );
			if ( null !== $parsed && $parsed[1]->format( 'Y-m-d' ) < $today ) {
				$week = max( $week, $this->calculate_week_number( $timeline, $parsed[1]->format( 'Y-m-d' ) ) );
			}
		}
		return $week;
	}

	/**
	 * The week a specific student is in on $date — the single reader for every
	 * student-specific surface (search, digest, ...).
	 *
	 * Fixed timelines: the calendar week. Rolling timelines: weeks count from the
	 * student's own enrolment, so a late enrolee never sees guidance ahead of their
	 * own week. A Rolling student with no known enrolment date is 0 ("not started"),
	 * matching dispatch, which skips them.
	 *
	 * Course-level views with no student context (trainer/admin overviews) keep
	 * using calculate_week_number() without an enrolment date.
	 *
	 * @param array  $timeline Timeline row.
	 * @param int    $user_id  Student user ID.
	 * @param string $date     Target date (reference "now").
	 * @return int Week number; 0 when not started or the Rolling enrolment is unknown.
	 */
	public function calculate_student_week( array $timeline, int $user_id, string $date ): int {
		if ( ! self::is_rolling( $timeline ) ) {
			return $this->calculate_week_number( $timeline, $date );
		}

		$enrollment_date = $this->enrollment_date( $user_id, (int) ( $timeline['course_id'] ?? 0 ) );

		if ( null === $enrollment_date || '' === $enrollment_date ) {
			return 0;
		}

		return $this->calculate_week_number( $timeline, $date, $enrollment_date );
	}

	/**
	 * The active provider's enrolment date for a (user, course) pair, read once per request.
	 *
	 * @param int $user_id    WP user ID.
	 * @param int $course_ref Opaque per-provider course reference.
	 * @return string|null MySQL DATETIME, or null when the user is not enrolled (or no provider is active).
	 */
	public function enrollment_date( int $user_id, int $course_ref ): ?string {
		$provider = Providers\LmsProviderRegistry::active();
		if ( null === $provider ) {
			return null;
		}

		$provider_id = $provider->get_id();
		if ( ! array_key_exists( $user_id, self::$enrollment_dates[ $provider_id ][ $course_ref ] ?? [] ) ) {
			self::$enrollment_dates[ $provider_id ][ $course_ref ][ $user_id ] = $provider->get_enrollment_date( $user_id, $course_ref );
		}

		return self::$enrollment_dates[ $provider_id ][ $course_ref ][ $user_id ];
	}

	/**
	 * Fill the enrolment-date memo from a batch read the caller already made (the dispatch's
	 * resolve_enrollment_dates()), so later per-student readers in the request issue no query.
	 * Only the users present in the map are primed; anyone absent is still read on demand.
	 *
	 * @param int                     $course_ref Opaque per-provider course reference.
	 * @param array<int, string|null> $map        Map of user_id => MySQL DATETIME or null, from the active provider.
	 */
	public static function prime_enrollment_dates( int $course_ref, array $map ): void {
		$provider = Providers\LmsProviderRegistry::active();
		if ( null === $provider ) {
			return;
		}

		$provider_id = $provider->get_id();
		foreach ( $map as $user_id => $date ) {
			self::$enrollment_dates[ $provider_id ][ $course_ref ][ (int) $user_id ] = is_string( $date ) ? $date : null;
		}
	}

	/**
	 * Forget one memoised pair. Hooked to `dantian_course_cadence_enrollment_created`, so a
	 * memoised "not enrolled" never outlives the enrolment that replaces it.
	 *
	 * @param int $course_ref Opaque per-provider course reference.
	 * @param int $user_id    WP user ID.
	 */
	public static function forget_enrollment_date( int $course_ref, int $user_id ): void {
		foreach ( array_keys( self::$enrollment_dates ) as $provider_id ) {
			unset( self::$enrollment_dates[ $provider_id ][ $course_ref ][ $user_id ] );
		}
	}

	/**
	 * Empty the enrolment-date memo (tests).
	 */
	public static function reset_enrollment_memo(): void {
		self::$enrollment_dates = [];
	}

	/**
	 * Parse one stored break period defensively.
	 *
	 * A stored break date can be malformed (garbage that slipped past an older sanitizer, a
	 * value written before boundary validation existed, a copy, or a DB edit). A bare
	 * `new DateTime()` throws on it and would fatal the public student page and the cron
	 * catch-up runs, so the parse is strict and returns null instead.
	 *
	 * @param mixed $period One entry of the timeline's break_periods meta.
	 * @return array{0: DateTime, 1: DateTime}|null Start and end at 00:00, or null when either date is unusable.
	 */
	private static function parse_break( mixed $period ): ?array {
		if ( ! is_array( $period ) ) {
			return null;
		}

		$start_str = $period['start_date'] ?? '';
		$end_str   = $period['end_date'] ?? '';
		if ( ! is_string( $start_str ) || ! is_string( $end_str )
			|| ! DateHelper::is_valid_date( $start_str, 'Y-m-d' )
			|| ! DateHelper::is_valid_date( $end_str, 'Y-m-d' ) ) {
			return null;
		}

		// The leading "!" zeroes the time fields; a plain 'Y-m-d' would carry the current clock time.
		$start = DateTime::createFromFormat( '!Y-m-d', $start_str );
		$end   = DateTime::createFromFormat( '!Y-m-d', $end_str );
		if ( ! $start || ! $end ) {
			return null;
		}

		return array( $start, $end );
	}

	/**
	 * Whole break-weeks falling inside [$start … $target] for this timeline.
	 *
	 * Extracted from calculate_week_number() so the forward direction (date → week)
	 * and the inverse (week → date, week_start_date()) share ONE break formula and
	 * cannot drift apart — the same single-source rule R-3 applied to get_total_weeks().
	 *
	 * A COMPLETED break counts as whole weeks — its calendar days rounded to the nearest
	 * multiple of 7 — so a break set from e.g. Saturday to Sunday (9 days) still counts as
	 * exactly one teaching-week pause. A break IN PROGRESS at $target counts its exact
	 * elapsed days instead, so the week number freezes at its pre-break value for the
	 * whole break rather than oscillating (2026-09-21 /debug).
	 *
	 * @param array    $timeline Timeline row (must include 'meta' for breaks).
	 * @param DateTime $start    Anchor date (timeline start, or rolling enrolment date).
	 * @param DateTime $target   Target date.
	 * @return int Break days to subtract.
	 */
	private static function break_days_between( array $timeline, DateTime $start, DateTime $target ): int {
		$break_days = 0;
		foreach ( self::break_periods( $timeline ) as $break ) {
			$parsed = self::parse_break( $break );
			if ( null === $parsed ) {
				continue;
			}
			// Defensive parse (W-2, PHP-7): a stored break can be malformed, and a bare
			// `new DateTime()` would fatal the public student render path.
			[ $break_start, $break_end ] = $parsed;

			// Clamp break window to [timeline start … target date].
			if ( $break_end < $start ) {
				continue; // Break is entirely before timeline start.
			}
			if ( $break_start > $target ) {
				continue; // Break hasn't started yet relative to target.
			}

			$effective_start = $break_start < $start ? $start : $break_start;

			if ( $target <= $break_end ) {
				// IN PROGRESS — the target date sits inside this break. Subtract exactly the
				// days elapsed so far, so the week number FREEZES at its pre-break value for
				// the whole break. Rounding the partial length (as below) is what made it
				// oscillate — 0 for days 1-3, a full 7 from day 4 — reading "week 10" on the
				// first morning of a break and "week 9" again by Thursday
				// (records/audits/2026-09-21-debug-cadence-emails-not-sending.md).
				$break_days += (int) $effective_start->diff( $target )->format( '%a' ) + 1;
				continue;
			}

			// COMPLETED — +1 because both start and end dates are inclusive.
			$raw_days = (int) $effective_start->diff( $break_end )->format( '%a' ) + 1;

			// Round to whole weeks so padding days don't over-correct. Post-break numbering
			// is deliberately unchanged: the per-prompt delivery log was written against it.
			$break_days += (int) round( $raw_days / DateHelper::DAYS_PER_WEEK ) * DateHelper::DAYS_PER_WEEK;
		}

		return $break_days;
	}

	/**
	 * Inverse of calculate_week_number(): the calendar date on which $week begins.
	 *
	 * TL-1: the all-courses student view navigates by CALENDAR week, because an
	 * ordinal week number is not a shared coordinate across timelines with different
	 * start dates and different break schedules ("week 24" is a different fortnight in
	 * every subject). This converts a course-scoped ordinal — the one an email
	 * deep-link or a search hit carries — into the page-wide date anchor.
	 *
	 * Breaks make this circular (which breaks precede the date depends on the date),
	 * so it is solved as a fixed point: seed with the naive linear offset, add the
	 * breaks that land before it, repeat until the date stops moving. Each pass can
	 * only push the date later by a whole break, so it converges in at most one pass
	 * per break period; the iteration cap is a belt-and-braces guard, not a heuristic.
	 *
	 * @param array       $timeline        Timeline row (must include 'meta' for breaks).
	 * @param int         $week            Week number (1-based).
	 * @param string|null $enrollment_date Student enrolment date (rolling timelines only).
	 * @return DateTime|null Midnight on the first day of $week, or null if unparseable.
	 */
	public function week_start_date( array $timeline, int $week, ?string $enrollment_date = null ): ?DateTime {
		if ( self::is_rolling( $timeline ) && null !== $enrollment_date ) {
			$anchor = DateTime::createFromFormat( 'Y-m-d H:i:s', $enrollment_date );
			if ( ! $anchor ) {
				$anchor = new DateTime( $enrollment_date );
			}
		} else {
			$anchor = DateTime::createFromFormat( 'Y-m-d H:i:s', $timeline['start_date'] ?? '' );
		}

		if ( ! $anchor ) {
			return null;
		}

		$anchor->setTime( 0, 0, 0 );

		$offset_days = max( 0, $week - 1 ) * DateHelper::DAYS_PER_WEEK;
		$candidate   = ( clone $anchor )->modify( '+' . $offset_days . ' days' );

		// Fixed point: adding break days can pull further breaks into range.
		for ( $i = 0; $i < 12; $i++ ) {
			$break_days = self::break_days_between( $timeline, $anchor, $candidate );
			$next       = ( clone $anchor )->modify( '+' . ( $offset_days + $break_days ) . ' days' );
			if ( $next == $candidate ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- DateTime value comparison; === would compare object identity, which is never true for two distinct instances.
				break;
			}
			$candidate = $next;
		}

		return $candidate;
	}

	/**
	 * The break periods that apply to a timeline, as stored in its meta (H4, 2026-11-13).
	 *
	 * Breaks are a Fixed-period setting: the timeline form hides them for a Rolling timeline,
	 * where every student keeps their own personal weeks. A Rolling timeline switched from
	 * Fixed can still carry the old breaks in its meta, so a Rolling timeline returns none
	 * here and no week count, break notice or dispatch hold can act on a break the admin
	 * cannot see. Entries are returned raw; callers parse them with parse_break().
	 *
	 * @param array $timeline Timeline row (must include 'meta' for breaks).
	 * @return array<int,mixed> Stored break_periods entries, or [] for a Rolling timeline.
	 */
	public static function break_periods( array $timeline ): array {
		if ( self::is_rolling( $timeline ) ) {
			return [];
		}

		$meta = $timeline['meta'] ?? '{}';
		$meta = is_array( $meta ) ? $meta : json_decode( (string) $meta, true );

		return ( is_array( $meta ) && is_array( $meta['break_periods'] ?? null ) ) ? $meta['break_periods'] : [];
	}

	/**
	 * The break period covering $date, if any.
	 *
	 * TL-1: date-anchored navigation steps in calendar weeks, so stepping back through
	 * a break legitimately reports the SAME week number several times running (that is
	 * what "the week numbering pauses" means). Without naming the break that reads as a
	 * bug. Returning the break row lets the card say "Mid Year Break" instead of
	 * silently repeating "Week 20" — the student can see why nothing is scheduled
	 * rather than assuming they have missed something.
	 *
	 * @param array  $timeline Timeline row (must include 'meta' for breaks).
	 * @param string $date     Reference date.
	 * @return array|null Break row ('start_date', 'end_date', optional 'name'), or null.
	 */
	public static function break_at( array $timeline, string $date ): ?array {
		$target = new DateTime( $date );
		$target->setTime( 0, 0, 0 );

		foreach ( self::break_periods( $timeline ) as $break ) {
			$parsed = self::parse_break( $break );
			if ( null === $parsed ) {
				continue;
			}
			[ $break_start, $break_end ] = $parsed;

			if ( $target >= $break_start && $target <= $break_end ) {
				return $break;
			}
		}

		return null;
	}

	/**
	 * The most recent weekly dispatch occurrence that was NOT suppressed by a break.
	 *
	 * EmailService::dispatch_weekly_emails() skips a course whose break covers the
	 * dispatch date, so the week that occurrence would have sent is simply not sent yet —
	 * it goes out on the first occurrence after the break. Anything that asks "which weeks
	 * should this student already have received?" (the catch-up surfaces) must therefore
	 * measure from THIS occurrence, not from the calendar. Measuring from the calendar
	 * listed 33 students as "behind" on the first morning of a break and would have sent
	 * them the post-break week mid-break (2026-09-21 /debug).
	 *
	 * @param array       $timeline Timeline row (must include 'meta' for breaks).
	 * @param string      $now      Site-local reference datetime (Y-m-d H:i:s).
	 * @param string|null $day      Dispatch weekday; defaults to the dhcc_email_day option.
	 * @param string|null $time     Dispatch time "HH:MM"; defaults to the dhcc_email_time option.
	 * @return string Site-local datetime (Y-m-d H:i:s) of that occurrence.
	 */
	public static function last_unsuppressed_dispatch( array $timeline, string $now, ?string $day = null, ?string $time = null ): string {
		$day  = $day ?? CronScheduler::get_dispatch_day();
		$time = $time ?? CronScheduler::get_dispatch_time();

		$occurrence = CronScheduler::previous_occurrence( new \DateTimeImmutable( $now ), $day, $time );

		// Bounded walk: more than a year of consecutive suppressed occurrences is a data
		// error, not a schedule.
		for ( $i = 0; $i < 53; $i++ ) {
			if ( null === self::break_at( $timeline, $occurrence->format( 'Y-m-d' ) ) ) {
				break;
			}
			$occurrence = $occurrence->modify( '-7 days' );
		}

		return $occurrence->format( 'Y-m-d H:i:s' );
	}

	/**
	 * D-46 (1.1.0): the scheduled dispatch that sends week $week of a fixed timeline. It walks the
	 * dispatch occurrences from the one before the week begins and asks the dispatch preview's own
	 * rule, DispatchAlertService::classify(), at each: the first occurrence it classifies as sending
	 * $week is the date. So a break pushes the date to the first occurrence after it, an occurrence
	 * on the week's first day is that week's, and the list can never name a date the preview would
	 * not. The Weekly Prompts list shows this date.
	 *
	 * @param array $timeline Timeline row.
	 * @param int   $week     Week number (1-based).
	 * @return string|null Site-local Y-m-d H:i:s, or null for a Rolling or paused timeline, a week
	 *                     below 1, or a week no weekly dispatch sends (a break over its dispatch day,
	 *                     or the timeline ends first).
	 */
	public function dispatch_at_for_week( array $timeline, int $week ): ?string {
		if ( $week < 1 || self::is_rolling( $timeline ) ) {
			return null;
		}
		$start = $this->week_start_date( $timeline, $week );
		if ( null === $start ) {
			return null;
		}
		require_once DHCC_PLUGIN_DIR . '/src/php/services/DispatchAlertService.php';
		$day  = CronScheduler::get_dispatch_day();
		$time = CronScheduler::get_dispatch_time();

		// From the last occurrence before the week begins, forward. Bounded: a year of occurrences.
		$occurrence = CronScheduler::previous_occurrence( new \DateTimeImmutable( $start->format( 'Y-m-d' ) . ' 00:00:00', wp_timezone() ), $day, $time );
		for ( $i = 0; $i < 53; $i++ ) {
			$at = $occurrence->format( 'Y-m-d H:i:s' );
			// The preview lists only timelines still running at the dispatch.
			if ( self::has_ended( $timeline, $at ) ) {
				return null;
			}
			// Every week counts as having content: the date is asked for weeks that hold prompts.
			$plan = DispatchAlertService::classify( $timeline, $at, $this, static fn(): int => 1 );
			if ( 'paused' === $plan['status'] ) {
				return null;
			}
			if ( 'sends' === $plan['status'] ) {
				if ( $plan['week'] === $week ) {
					return $at;
				}
				if ( $plan['week'] > $week ) {
					return null;
				}
			}
			$occurrence = $occurrence->modify( '+7 days' );
		}

		return null;
	}

	/**
	 * The week whose guidance is DUE — has had a dispatch run for it — as at $now.
	 *
	 * Use this, not calculate_week_number(), to cap catch-up sends and to decide who is
	 * "behind". The calendar week runs one ahead of the due week during a break (and, for
	 * a timeline whose own week boundary falls before the dispatch day, for the day or
	 * two before a break too).
	 *
	 * @param array       $timeline        Timeline row.
	 * @param string|null $now             Site-local reference datetime; defaults to now.
	 * @param string|null $enrollment_date Rolling anchor (enrolment datetime), if any.
	 * @return int Week number at the last unsuppressed dispatch (0 = nothing due yet).
	 */
	public function calculate_due_week( array $timeline, ?string $now = null, ?string $enrollment_date = null ): int {
		$now = $now ?? current_time( 'mysql' );
		return $this->calculate_week_number( $timeline, self::last_unsuppressed_dispatch( $timeline, $now ), $enrollment_date );
	}

	/**
	 * Has this timeline finished as at $date?
	 *
	 * A rolling timeline is open-ended (far-future sentinel end date) and never
	 * "finishes". A fixed timeline finishes the day after its end_date.
	 *
	 * @param array  $timeline Timeline row.
	 * @param string $date     Reference date (any DateTime-parseable string).
	 * @return bool
	 */
	public static function has_ended( array $timeline, string $date ): bool {
		if ( self::is_rolling( $timeline ) ) {
			return false;
		}
		$end = DateTime::createFromFormat( 'Y-m-d H:i:s', $timeline['end_date'] ?? '' );
		if ( ! $end ) {
			return false;
		}
		$target = new DateTime( $date );
		$end->setTime( 0, 0, 0 );
		$target->setTime( 0, 0, 0 );

		return $target > $end;
	}

	/**
	 * Update an existing timeline and invalidate related cache.
	 *
	 * Applies the change as given. What a non-administrator may do to a running timeline is decided
	 * by the REST route, through change_unwinds_schedule() and would_replace_running().
	 *
	 * @param int   $timeline_id Timeline ID.
	 * @param array $data        Timeline update payload.
	 * @return bool True on success, false otherwise.
	 */
	public function update_timeline( int $timeline_id, array $data ): bool {
		$type = $this->normalize_type( $data['timeline_type'] ?? 'fixed' );

		if ( 'rolling' === $type ) {
			// Preserve original creation start_date so admin views show timeline age correctly.
			$existing       = $this->repository->get_by_id( $timeline_id );
			$resolved_start = $existing['start_date'] ?? current_time( 'mysql' );
			$resolved_end   = self::ROLLING_END_DATE;
		} else {
			$dates = $this->normalize_dates( (string) ( $data['start_date'] ?? '' ), (string) ( $data['end_date'] ?? '' ) );
			if ( null === $dates ) {
				return false;
			}
			$resolved_start = $dates['start'];
			$resolved_end   = $dates['end'];
		}

		$result = $this->repository->update_timeline(
			$timeline_id,
			[
				'course_id'     => $data['course_id'] ?? 0,
				'timeline_type' => $type,
				'start_date'    => $resolved_start,
				'end_date'      => $resolved_end,
				'meta'          => $data['meta'] ?? [],
			]
		);

		// Invalidate cache after successful update.
		if ( $result ) {
			$timeline = $this->repository->get_by_id( $timeline_id );
			if ( $timeline ) {
				$this->cache->invalidate_timeline( $timeline['course_id'] );
			}
			$this->log_audit( 'updated', $timeline_id, [ 'course_id' => (int) ( $data['course_id'] ?? 0 ) ] );
		}

		return $result;
	}

	/**
	 * Delete a timeline and invalidate related cache.
	 *
	 * @param int $timeline_id Timeline ID.
	 * @return bool True on success, false otherwise.
	 */
	public function delete_timeline( int $timeline_id ): bool {
		// Get timeline before deletion to invalidate cache.
		$timeline = $this->repository->get_by_id( $timeline_id );

		// The timeline is the aggregate root: its prompts, their version history and any
		// pending trainer suggestions go with it, atomically. Delivery records are kept —
		// they are delivery history, cleared later by the retention purge.
		require_once DHCC_PLUGIN_DIR . '/src/php/repositories/PromptRepository.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/repositories/PromptEditRepository.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/repositories/PromptVersionRepository.php';
		$prompts  = new PromptRepository();
		$edits    = new PromptEditRepository();
		$versions = new PromptVersionRepository();

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control for the atomic aggregate delete.
		$wpdb->query( 'START TRANSACTION' );

		$prompt_ids    = $prompts->get_ids_by_timeline( $timeline_id );
		$deleted_edits = $edits->delete_by_prompt_ids( $prompt_ids );
		$deleted_vers  = $versions->delete_by_prompt_ids( $prompt_ids );
		$deleted_pr    = $prompts->delete_by_timeline( $timeline_id );
		$result        = false !== $deleted_edits && false !== $deleted_vers && false !== $deleted_pr
			&& $this->repository->delete_timeline( $timeline_id );

		if ( ! $result ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
			$wpdb->query( 'ROLLBACK' );
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
		$wpdb->query( 'COMMIT' );

		// The cascade cleared the badge count inside the transaction; clear it again now the
		// delete is visible, so a read in between cannot leave the old count cached.
		if ( $deleted_edits ) {
			PromptEditRepository::invalidate_pending_count();
		}

		// Every prompt cache for the timeline is now stale; PromptService owns that key contract.
		require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptService.php';
		( new PromptService( $this->cache ) )->invalidate_prompt_caches( $timeline_id );

		if ( $timeline ) {
			$this->cache->invalidate_timeline( $timeline['course_id'] );
			$this->log_audit(
				'deleted',
				$timeline_id,
				[
					'course_id' => (int) ( $timeline['course_id'] ?? 0 ),
					'prompts'   => (int) $deleted_pr,
					'versions'  => (int) $deleted_vers,
					'edits'     => (int) $deleted_edits,
				]
			);
		}

		return true;
	}

	/**
	 * Record an audit-log entry for a timeline write. Shared by
	 * create/update/delete so every timeline mutation through this service is
	 * logged (R-9: previously timeline writes produced no audit rows).
	 *
	 * @param string $action      'created' | 'updated' | 'deleted'.
	 * @param int    $timeline_id Timeline ID.
	 * @param array  $metadata    Extra context (course_id).
	 */
	private function log_audit( string $action, int $timeline_id, array $metadata = [] ): void {
		require_once DHCC_PLUGIN_DIR . '/src/php/services/AuditService.php';
		( new AuditService() )->log( $action, 'timeline', $timeline_id, $metadata, get_current_user_id() );
	}

	/**
	 * Normalize type (instance wrapper — delegates to canonical_type).
	 *
	 * @param string $type Raw type string.
	 * @return string 'fixed' or 'rolling'.
	 */
	private function normalize_type( string $type ): string {
		return self::canonical_type( $type );
	}

	/**
	 * Normalize a start/end pair to 'Y-m-d H:i:s'.
	 *
	 * Accepts a full datetime or a bare 'Y-m-d' (parsed at 00:00 with "!", never at the
	 * current clock time). Anything else — including an empty string, which `new DateTime()`
	 * would read as "now" — is unparseable: the caller must refuse the write rather than
	 * guess a date. An end before the start is equally unusable (see `ends_before_start()`):
	 * the service no longer invents a replacement end, so the caller refuses the write.
	 *
	 * @param string $start Start date or datetime.
	 * @param string $end   End date or datetime.
	 * @return array{start: string, end: string}|null Normalised pair, or null when either date is unusable or the end precedes the start.
	 */
	private function normalize_dates( string $start, string $end ): ?array {
		$start_date = self::parse_timeline_date( $start );
		$end_date   = self::parse_timeline_date( $end );
		if ( null === $start_date || null === $end_date ) {
			return null;
		}

		if ( $end_date < $start_date ) {
			return null;
		}

		return [
			'start' => $start_date->format( 'Y-m-d H:i:s' ),
			'end'   => $end_date->format( 'Y-m-d H:i:s' ),
		];
	}

	/**
	 * Whether a change to a running timeline takes back part of the schedule students are on (DS-07).
	 *
	 * True when the type changes, or a fixed timeline would end earlier, count a lower week today, or
	 * have reached fewer weeks by $now (a later start, or a break laid over weeks already taught).
	 * Both week numbers count: a short break can lower today's week and leave the furthest one. An
	 * extension, an earlier start and a coming break leave every delivered week where it is.
	 *
	 * @param array  $existing Stored timeline row.
	 * @param array  $change   New `timeline_type`, `start_date`, `end_date` and `meta`.
	 * @param string $now      Site-local 'Y-m-d H:i:s' reference time.
	 * @return bool True when the change unwinds the schedule.
	 */
	public function change_unwinds_schedule( array $existing, array $change, string $now ): bool {
		$type = self::canonical_type( (string) $change['timeline_type'] );
		if ( self::canonical_type( (string) $existing['timeline_type'] ) !== $type ) {
			return true;
		}
		if ( 'rolling' === $type ) {
			return false; // The write keeps a rolling row's stored dates.
		}
		$dates = $this->normalize_dates( (string) $change['start_date'], (string) $change['end_date'] );
		if ( null === $dates ) {
			return false; // The write itself refuses these.
		}
		$changed = array_merge(
			$existing,
			[
				'start_date' => $dates['start'],
				'end_date'   => $dates['end'],
				'meta'       => $change['meta'],
			]
		);
		return substr( $dates['end'], 0, 10 ) < substr( (string) $existing['end_date'], 0, 10 )
			|| ! self::has_started( $changed, $now )
			|| $this->calculate_week_number( $changed, $now ) < $this->calculate_week_number( $existing, $now )
			|| $this->furthest_week( $changed, $now ) < $this->furthest_week( $existing, $now );
	}

	/**
	 * Whether a write would leave a course following another timeline than the one running now.
	 *
	 * Decided from the result: the course's rows with the write applied, read by first_covering().
	 * It catches a timeline put in front of the running one, and the running one moved behind another.
	 *
	 * @param int    $course_id   Course ID.
	 * @param array  $candidate   `timeline_type`, `start_date` and `end_date` as sent.
	 * @param string $now         Site-local 'Y-m-d H:i:s' reference time.
	 * @param int    $timeline_id The timeline being changed; 0 for a new one.
	 * @return bool True when the running timeline would stop being the current one.
	 */
	public function would_replace_running( int $course_id, array $candidate, string $now, int $timeline_id = 0 ): bool {
		$rows    = array_column( $this->get_course_timelines( $course_id ), null, 'id' );
		$running = self::first_covering( $rows, $now );
		if ( null === $running ) {
			return false;
		}

		if ( 'rolling' === self::canonical_type( (string) $candidate['timeline_type'] ) ) {
			// A new rolling timeline starts now; a changed one keeps its stored start.
			$dates = [
				'start' => (string) ( $rows[ $timeline_id ]['start_date'] ?? $now ),
				'end'   => self::ROLLING_END_DATE,
			];
		} else {
			$dates = $this->normalize_dates( (string) $candidate['start_date'], (string) $candidate['end_date'] );
			if ( null === $dates ) {
				return false; // The write itself refuses these.
			}
		}

		$id          = $timeline_id > 0 ? $timeline_id : PHP_INT_MAX; // A new row gets the highest id.
		$rows[ $id ] = [
			'id'         => $id,
			'start_date' => $dates['start'],
			'end_date'   => $dates['end'],
		];
		// The repository's order.
		usort( $rows, static fn( array $a, array $b ): int => [ $a['start_date'], (int) $a['id'] ] <=> [ $b['start_date'], (int) $b['id'] ] );

		return (int) ( self::first_covering( $rows, $now )['id'] ?? 0 ) !== (int) $running['id'];
	}

	/**
	 * Whether both dates parse and the end falls before the start.
	 *
	 * The REST layer uses this to answer an unordered pair with a field error before the
	 * write, so the admin's input is never silently replaced. An unparseable or empty date
	 * is not "unordered": the other date checks own that case.
	 *
	 * @param string $start Start date or datetime ('Y-m-d' or 'Y-m-d H:i:s').
	 * @param string $end   End date or datetime ('Y-m-d' or 'Y-m-d H:i:s').
	 * @return bool True when both dates are valid and the end is before the start.
	 */
	public static function ends_before_start( string $start, string $end ): bool {
		$start_date = self::parse_timeline_date( $start );
		$end_date   = self::parse_timeline_date( $end );

		return null !== $start_date && null !== $end_date && $end_date < $start_date;
	}

	/**
	 * Strictly parse one timeline date ('Y-m-d H:i:s' or 'Y-m-d').
	 *
	 * @param string $raw Raw value.
	 * @return DateTime|null The date, or null when it is empty, malformed or impossible.
	 */
	private static function parse_timeline_date( string $raw ): ?DateTime {
		if ( DateHelper::is_valid_date( $raw, 'Y-m-d H:i:s' ) ) {
			$parsed = DateTime::createFromFormat( 'Y-m-d H:i:s', $raw );
		} elseif ( DateHelper::is_valid_date( $raw, 'Y-m-d' ) ) {
			// The leading "!" zeroes the time fields; a plain 'Y-m-d' would carry the current clock time.
			$parsed = DateTime::createFromFormat( '!Y-m-d', $raw );
		} else {
			return null;
		}

		return $parsed ?: null;
	}
}
