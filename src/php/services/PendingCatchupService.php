<?php
/**
 * Computes "pending catch-ups" — students who are behind the content that
 * currently applies to them, because prompts were added (or they enrolled)
 * after the weekly cron had already moved past those weeks.
 *
 * This is the read-only calculator half of FR-MODEL-002 / W2b. The send half
 * lives in EnrollmentService::send_pending_weeks(). Delivery is CONTENT-keyed
 * as of DB v6 (2026-07-12; supersedes the position-keyed calculation here): a
 * prompt is "missing" for a student when the dual-read predicate
 * (EmailTrackingService::filter_unreceived_prompts) finds neither a
 * prompt_id-matched row nor a legacy week row sent at/after the prompt's
 * creation. This closes the pre-v6 blind spot where a prompt ADDED to an
 * already-sent week stayed invisible forever. Missing prompts are grouped by
 * week so the REST/UI response shape is unchanged.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

use DantianCourseCadence\Contracts\LmsProviderInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CourseHelper.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/EmailTrackingService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/AuditService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/EnrollmentService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/ajax/EmailPrefsAjaxHandler.php';

/**
 * Pending catch-up calculator.
 */
final class PendingCatchupService {

	/**
	 * Transient key for the cross-course pending totals (Overview panel +
	 * admin-menu badge). Same 5-minute TTL + explicit-invalidation pattern as
	 * PromptEditService::get_pending_count() — the badge read runs on every
	 * admin page load, so it must never recompute per request.
	 */
	public const TOTALS_TRANSIENT = 'dhcc_pending_catchup_totals';

	/**
	 * Option holding the two counts the admin menu shows on every wp-admin page (R42, ruling M6):
	 * `late` (students behind) and `edits` (pending suggestions), plus `until`, the Unix time past
	 * which the pair is stale. Integers only, never the per-course user-id lists, so the row stays
	 * a few dozen bytes. It is autoloaded, because core never autoloads an expiring transient and
	 * the menu would otherwise pay two queries per page. Written where the totals and edit-count
	 * transients are computed, read by the menu, and deleted wherever those transients are
	 * invalidated; `until` is the 5-minute backstop for inputs no hook reports.
	 */
	public const BADGE_COUNTS_OPTION = 'dhcc_menu_badge_counts';

	/**
	 * Transient name family of the cached summaries (PERF-04, ruling R10; one map per input set,
	 * R-39): `dhcc_pending_summary_all_{md5 of the key inputs}` holds `[ course id => summary ]`.
	 * A changed input builds a new name, so an entry is never deleted: it is unreachable and
	 * expires on its TTL.
	 */
	private const SUMMARY_TRANSIENT_PREFIX = 'dhcc_pending_summary_';

	/**
	 * Option holding the pending-summary cache generation, a token written by
	 * invalidate_totals_cache() (and again at that request's shutdown). Every cached summary
	 * is keyed by the token it was computed under, so a summary computed before a write and
	 * stored after it is stored under a name nobody reads. Not autoloaded.
	 */
	public const SUMMARY_GENERATION_OPTION = 'dhcc_pending_catchup_generation';

	/**
	 * TTL of a cached summary: the backstop for inputs no hook reports (the totals cache's TTL).
	 */
	private const SUMMARY_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Whether this request has invalidated the summaries. While true the cache is bypassed
	 * (read live, never stored): the generation moves once per request, so a summary stored
	 * between two writes of one request would otherwise outlive the second.
	 *
	 * @var bool
	 */
	private static bool $summary_dirty = false;

	/**
	 * Timeline service.
	 *
	 * @var TimelineService
	 */
	private TimelineService $timeline_service;

	/**
	 * Prompt service.
	 *
	 * @var PromptService
	 */
	private PromptService $prompt_service;

	/**
	 * Email tracking service.
	 *
	 * @var EmailTrackingService
	 */
	private EmailTrackingService $email_tracking_service;

	/**
	 * Initialize dependencies.
	 *
	 * @param TimelineService|null      $timeline_service Timeline service.
	 * @param PromptService|null        $prompt_service   Prompt service.
	 * @param EmailTrackingService|null $tracking_service Email tracking service.
	 */
	public function __construct(
		?TimelineService $timeline_service = null,
		?PromptService $prompt_service = null,
		?EmailTrackingService $tracking_service = null
	) {
		$this->timeline_service       = $timeline_service ?? new TimelineService();
		$this->prompt_service         = $prompt_service ?? new PromptService();
		$this->email_tracking_service = $tracking_service ?? new EmailTrackingService();
	}

	/**
	 * Build the pending-catch-up summary for a course's active timeline.
	 *
	 * Returns the union of missing weeks and, per affected student, the exact
	 * weeks they are missing. Students who are fully up to date are omitted.
	 *
	 * "Behind and sendable now" is the one headline rule (R12): a behind student whose
	 * automatic enrolment catch-up is already queued (EnrollmentService::queued_user_ids())
	 * keeps their row, flagged `queued`, but is counted in `total_queued`, not in
	 * `total_students`: the drain mails them on its own, so no surface offers a manual send.
	 *
	 * @param int $course_id Course ID.
	 * @return array{
	 *     timeline_id:int,
	 *     timeline_type:string,
	 *     weeks:array<int,int>,
	 *     students:array<int,array{user_id:int,name:string,missing_weeks:array<int,int>,queued:bool}>,
	 *     total_students:int,
	 *     total_queued:int,
	 *     total_weeks:int
	 * }
	 */
	public function get_pending_summary( int $course_id ): array {
		return $this->build_pending_summary( $course_id, null );
	}

	/**
	 * The pending summary of one course (see get_pending_summary()).
	 *
	 * @param int                  $course_id Course ID.
	 * @param array<int,true>|null $queued    The course's queued students (user_id => true), already
	 *                                        read by a caller summarising many courses; null reads them.
	 * @return array Same shape as get_pending_summary().
	 */
	private function build_pending_summary( int $course_id, ?array $queued ): array {
		$empty = [
			'timeline_id'    => 0,
			'timeline_type'  => '',
			'weeks'          => [],
			'students'       => [],
			'total_students' => 0,
			'total_queued'   => 0,
			'total_weeks'    => 0,
		];

		$timeline = $this->timeline_service->get_active_timeline( $course_id );
		if ( ! $timeline ) {
			return $empty;
		}

		$is_rolling      = TimelineService::is_rolling( $timeline );
		$student_prompts = $this->get_student_prompts( (int) $timeline['id'] );
		$content_weeks   = [];
		foreach ( $student_prompts as $prompt ) {
			$content_weeks[ (int) $prompt['week_number'] ] = true;
		}
		$content_weeks = array_keys( $content_weeks );
		sort( $content_weeks );
		if ( empty( $content_weeks ) ) {
			return array_merge(
				$empty,
				[
					'timeline_id'   => (int) $timeline['id'],
					'timeline_type' => $is_rolling ? 'rolling' : 'fixed',
				]
			);
		}

		$provider = Providers\LmsProviderRegistry::active();
		if ( null === $provider ) {
			return $empty;
		}

		$student_ids = $this->get_eligible_student_ids( $course_id, $provider );
		$now         = current_time( 'mysql' );

		// Fixed timelines share a cohort-wide week; compute once. This is the DUE week (the
		// week at the last dispatch not suppressed by a break), not the calendar week — the
		// calendar ticking into a break's post-break week must not read as "behind".
		$cohort_week = $is_rolling ? 0 : $this->student_due_week( $timeline, $now );

		$students    = [];
		$weeks_union = [];

		// Pass 1: each student's eligible prompts (cheap, no per-student delivery query).
		$eligible_by_user = [];
		// Rolling timelines key each student's week off their enrolment date: read them in one batch.
		$enrollment_dates = $is_rolling ? $this->resolve_enrollment_dates( $provider, $course_id, $student_ids ) : [];
		foreach ( $student_ids as $uid ) {
			$current_week = $is_rolling ? $this->student_due_week( $timeline, $now, $enrollment_dates[ $uid ] ?? null ) : $cohort_week;

			if ( $current_week < 1 ) {
				continue;
			}

			// Per-prompt missing set (DB v6): every student-visible prompt at or
			// before the student's current week that the dual-read predicate says
			// they have not received, grouped back to weeks for the response shape.
			$eligible_by_user[ $uid ] = array_values(
				array_filter(
					$student_prompts,
					static fn( $p ) => (int) $p['week_number'] <= $current_week
				)
			);
		}

		// One delivery-history query for every student, same predicate as the single-user path.
		$unreceived_by_user = $this->email_tracking_service->filter_unreceived_prompts_for_users( $course_id, array_keys( $eligible_by_user ), $eligible_by_user );

		// Students whose automatic catch-up is queued: one queue read, only when someone is behind.
		if ( null === $queued ) {
			$queued = empty( $unreceived_by_user ) ? [] : ( EnrollmentService::queued_user_ids( [ $course_id ] )[ $course_id ] ?? [] );
		}
		$total_queued = 0;

		// Pass 2: weeks missing per student, in the original student order.
		foreach ( array_keys( $eligible_by_user ) as $uid ) {
			$missing_set = [];
			foreach ( $unreceived_by_user[ $uid ] ?? [] as $prompt ) {
				$missing_set[ (int) $prompt['week_number'] ] = true;
			}
			$missing_weeks = array_keys( $missing_set );
			sort( $missing_weeks );

			if ( empty( $missing_weeks ) ) {
				continue;
			}

			$user       = get_userdata( $uid );
			$is_queued  = isset( $queued[ $uid ] );
			$students[] = [
				'user_id'       => $uid,
				'name'          => $user ? $user->display_name : sprintf( '#%d', $uid ),
				'missing_weeks' => $missing_weeks,
				'queued'        => $is_queued,
			];
			if ( $is_queued ) {
				++$total_queued;
			}

			foreach ( $missing_weeks as $week ) {
				$weeks_union[ $week ] = true;
			}
		}

		$weeks = array_keys( $weeks_union );
		sort( $weeks );

		return [
			'timeline_id'    => (int) $timeline['id'],
			'timeline_type'  => $is_rolling ? 'rolling' : 'fixed',
			'weeks'          => $weeks,
			'students'       => $students,
			'total_students' => count( $students ) - $total_queued,
			'total_queued'   => $total_queued,
			'total_weeks'    => count( $weeks ),
		];
	}

	/**
	 * The pending-catch-up summary of a course, transient-cached (PERF-04, ruling R10; R-39).
	 *
	 * Same result as get_pending_summary(). The summaries of every course live in ONE transient
	 * per input set, a map of course id => summary: get_pending_totals() stores the summaries it
	 * built in a single write, so a cold Overview builds each course once and the panel below it
	 * reads them from the map. The name carries every input that has no write of
	 * its own to listen to: the pending-summary generation (moved by invalidate_totals_cache()
	 * on every write that changes who is behind), the delivery-ledger generation (moved by
	 * every write to the sent/failed/waived rows), the active provider, the site-local date
	 * (which timeline is active) and the last dispatch boundary (which week is due). Inputs no
	 * hook reports are covered by the SUMMARY_TTL backstop. A request that has written to
	 * either generation reads live and stores nothing.
	 *
	 * A course missing from the map (one read on its own, such as the REST single-course route)
	 * is computed and added to it. A write that loses a race with another request only costs the
	 * other request a recompute.
	 *
	 * @param int $course_id Course ID.
	 * @return array Same shape as get_pending_summary().
	 */
	public function get_cached_pending_summary( int $course_id ): array {
		if ( self::summary_cache_bypassed() ) {
			return $this->get_pending_summary( $course_id );
		}

		// The name is built BEFORE computing, so a write during the computation moves the
		// generation and the entry below is stored under a name no later read builds.
		$key = self::summary_cache_key();
		$map = self::stored_summary_map( $key );
		if ( isset( $map[ $course_id ] ) ) {
			return $map[ $course_id ];
		}

		$summary = $this->get_pending_summary( $course_id );
		if ( ! self::summary_cache_bypassed() ) {
			$map[ $course_id ] = $summary;
			set_transient( $key, $map, self::SUMMARY_TTL );
		}

		return $summary;
	}

	/**
	 * The stored summary map under a name, keeping only well-formed entries.
	 *
	 * @param string $key Name from summary_cache_key().
	 * @return array<int,array> Course id => summary; empty when nothing is stored.
	 */
	private static function stored_summary_map( string $key ): array {
		$stored = get_transient( $key );
		if ( ! is_array( $stored ) ) {
			return [];
		}

		$map = [];
		foreach ( $stored as $course_id => $summary ) {
			if ( is_array( $summary ) && isset( $summary['timeline_id'], $summary['students'], $summary['total_queued'] ) ) {
				$map[ (int) $course_id ] = $summary;
			}
		}

		return $map;
	}

	/**
	 * Whether this request wrote something the summary reads, so the cache must not be used.
	 *
	 * Impure: the computation between two calls can write (and set either flag).
	 *
	 * @phpstan-impure
	 * @return bool
	 */
	private static function summary_cache_bypassed(): bool {
		return self::$summary_dirty || EmailTrackingRepository::has_unflushed_changes();
	}

	/**
	 * Transient name of the summary map under the current inputs.
	 *
	 * @return string Transient name.
	 */
	private static function summary_cache_key(): string {
		$boundary = CronScheduler::previous_occurrence(
			new \DateTimeImmutable( current_time( 'mysql' ) ),
			CronScheduler::get_dispatch_day(),
			CronScheduler::get_dispatch_time()
		)->format( 'Y-m-d H:i' );

		$inputs = [
			(string) get_option( self::SUMMARY_GENERATION_OPTION, '' ),
			EmailTrackingRepository::stats_generation(),
			TimelineRepository::active_provider_id(),
			wp_date( 'Y-m-d' ),
			$boundary,
		];

		return self::SUMMARY_TRANSIENT_PREFIX . 'all_' . md5( implode( '|', $inputs ) );
	}

	/**
	 * Move the pending-summary generation to a new unique token, orphaning every cached summary.
	 *
	 * Runs at the shutdown of a request that invalidated, so a summary another request computed
	 * during this one's writes is not served after them.
	 *
	 * @return void
	 */
	public static function flush_summary_cache(): void {
		update_option( self::SUMMARY_GENERATION_OPTION, wp_generate_uuid4(), false );
	}

	/**
	 * Whether a catch-up can be sent for a course whose active timeline is $timeline (ruling M2).
	 *
	 * The one "can a catch-up go out here" rule, shared by the pending summary, the manual
	 * scope and send, the batch send and the Manual catch-up picker: any active timeline, fixed
	 * or rolling. A rolling student can be behind (a failed weekly send, a prompt authored
	 * after its week, a backdated enrolment), and is caught up to the due week of their own
	 * enrolment date (student_due_week()). No active timeline today means nothing is due.
	 *
	 * @param array<string,mixed>|null $timeline The course's active timeline, or null.
	 * @return bool
	 */
	public static function catchup_allowed( ?array $timeline ): bool {
		return ! empty( $timeline );
	}

	/**
	 * Whether a new enrolment of a course whose active timeline is $timeline is queued for the
	 * automatic welcome catch-up (rulings M2 and N1): only an active fixed timeline queues. A
	 * rolling timeline has one exception, per student: queues_rolling_week_one().
	 *
	 * Not on a rolling timeline: a fresh rolling enrolment starts at its own week 1 and has no
	 * backlog, and outside that exception the drain refuses it, so a queued entry would only label
	 * the student "Automatic catch-up queued" until the drain discarded it. Not without an active
	 * timeline (N1): a timeline created while the entry waited would have the drain send whatever
	 * prompts existed then, often half-written, and nothing would send the weeks written later.
	 * Such a student is not lost: once a timeline is active, catchup_allowed() holds and the
	 * pending summary lists them as behind, for a manual send.
	 *
	 * @param array<string,mixed>|null $timeline The course's active timeline, or null.
	 * @return bool
	 */
	public static function queues_automatic_catchup( ?array $timeline ): bool {
		return ! empty( $timeline ) && ! TimelineService::is_rolling( $timeline );
	}

	/**
	 * Whether a new enrolment of a rolling class is queued for its week 1 (H4, 2026-12-27; amends
	 * ruling M2): the student joined on the send day, at or after the send time.
	 *
	 * Their weeks count from the day they join, so by the next weekly run they are in week 2 and no
	 * run would ever send them week 1. A student who joins on any other day is still in week 1 at
	 * the next run. An enrolment recorded for another day (backdated) queues nothing.
	 *
	 * @param array<string,mixed>|null $timeline        The course's active timeline, or null.
	 * @param int                      $joined_at       When the enrolment happened (Unix time).
	 * @param string|null              $enrollment_date The enrolment date the student's weeks count from (site-local).
	 * @return bool
	 */
	public static function queues_rolling_week_one( ?array $timeline, int $joined_at, ?string $enrollment_date ): bool {
		$joined = (string) wp_date( 'Y-m-d H:i:s', $joined_at );
		return ! empty( $timeline )
			&& substr( (string) $enrollment_date, 0, 10 ) === substr( $joined, 0, 10 )
			&& self::rolling_week_one_missed( $timeline, $enrollment_date, $joined );
	}

	/**
	 * Whether no weekly run will send a rolling student their week 1: they enrolled on the send day
	 * and that day's send time has passed. False for a paused class, which sends nothing.
	 *
	 * @param array<string,mixed> $timeline        Active timeline row.
	 * @param string|null         $enrollment_date Enrolment date (site-local).
	 * @param string              $now             Site-local datetime (Y-m-d H:i:s).
	 * @return bool
	 */
	public static function rolling_week_one_missed( array $timeline, ?string $enrollment_date, string $now ): bool {
		$meta = json_decode( (string) ( $timeline['meta'] ?? '{}' ), true );
		$day  = substr( (string) $enrollment_date, 0, 10 );
		if ( '' === $day || ! TimelineService::is_rolling( $timeline ) || ( is_array( $meta ) && ! empty( $meta['email_paused'] ) ) ) {
			return false;
		}
		$slot = CronScheduler::previous_occurrence( new \DateTimeImmutable( $day . ' 23:59:59' ), CronScheduler::get_dispatch_day(), CronScheduler::get_dispatch_time() );
		return $slot->format( 'Y-m-d' ) === $day && $slot->format( 'Y-m-d H:i:s' ) <= $now;
	}

	/**
	 * The DUE week a student is caught up to: the cohort's on a fixed timeline, their own
	 * (counted from their enrolment date) on a rolling one.
	 *
	 * The single cap every catch-up surface applies (summary, manual scope, dismissal, batch
	 * send). A rolling student with no known enrolment date has no week (0): they are not
	 * counted behind, so nothing is sent or waived for them either.
	 *
	 * @param array<string,mixed> $timeline        Active timeline row.
	 * @param string              $now             Site-local reference datetime.
	 * @param string|null         $enrollment_date The student's enrolment datetime (rolling only).
	 * @return int Due week (0 = nothing due).
	 */
	public function student_due_week( array $timeline, string $now, ?string $enrollment_date = null ): int {
		if ( ! TimelineService::is_rolling( $timeline ) ) {
			return $this->timeline_service->calculate_due_week( $timeline, $now );
		}
		if ( null === $enrollment_date || '' === $enrollment_date ) {
			return 0;
		}
		return $this->timeline_service->calculate_due_week( $timeline, $now, $enrollment_date );
	}

	/**
	 * Read-only scope of a manual catch-up for ONE student: which weeks the send would deliver.
	 *
	 * Single source of truth for the Manual catch-up modal preview and the manual send's
	 * pre-flight (ManualCatchupAjaxHandler::handle_send() refuses with this method's message). It
	 * uses the same machinery as the Overview's per-student calculation and the send itself (the
	 * DUE week from student_due_week(), student/both prompts at or before it, and the DB v6
	 * filter_unreceived_prompts() predicate). Never writes.
	 *
	 * @since 1.0.0
	 * @param int $course_id Course ID.
	 * @param int $user_id   Student user ID.
	 * @return array{eligible:bool,weeks:int[],due_week:int,message:string}
	 */
	public function get_student_scope( int $course_id, int $user_id ): array {
		$refuse = static fn( string $message, int $due_week = 0 ): array => [
			'eligible' => false,
			'weeks'    => [],
			'due_week' => $due_week,
			'message'  => $message,
		];

		$user = get_user_by( 'ID', $user_id );
		if ( ! $user ) {
			return $refuse( __( 'Student not found.', 'dantian-course-cadence' ) );
		}

		$provider = Providers\LmsProviderRegistry::active();
		// One student's enrolment, not the whole roster: each provider's is_user_enrolled() applies
		// the same active-enrolment predicate as its get_enrolled_students().
		if ( null === $provider || ! $provider->is_user_enrolled( $user_id, $course_id ) ) {
			return $refuse(
				sprintf( CourseHelper::labels()['student_not_enrolled'], $user->display_name )
			);
		}

		$is_instructor   = $provider->is_user_instructor_account( $user_id );
		$is_course_instr = in_array( $user_id, $provider->get_course_instructors( $course_id ), true );
		if ( $is_instructor || $is_course_instr ) {
			return $refuse(
				sprintf(
					/* translators: %s: user display name */
					__( '%s is an instructor and cannot receive student catch-up emails.', 'dantian-course-cadence' ),
					$user->display_name
				)
			);
		}

		if ( EmailPrefsAjaxHandler::is_opted_out( $user_id, $course_id ) ) {
			return $refuse(
				sprintf( CourseHelper::labels()['student_opted_out'], $user->display_name )
			);
		}

		$timeline = $this->timeline_service->get_active_timeline( $course_id );
		if ( null === $timeline || ! self::catchup_allowed( $timeline ) ) {
			return $refuse(
				sprintf(
					/* translators: %s: course title */
					__( 'No active timeline found for "%s".', 'dantian-course-cadence' ),
					CourseHelper::name( $course_id )
				)
			);
		}

		// A rolling student is capped at the due week of their own enrolment date, as the
		// summary and the batch send are (ruling M2).
		$enrollment_date = TimelineService::is_rolling( $timeline ) ? $provider->get_enrollment_date( $user_id, $course_id ) : null;
		$due_week        = $this->student_due_week( $timeline, current_time( 'mysql' ), $enrollment_date );

		// Nothing is due yet (a Rolling student who joined before their first dispatch, an unknown
		// enrolment date, or a Fixed timeline before its first dispatch): say so, rather than "up to
		// week 0" reading as a missing-prompts fault (R-35).
		if ( $due_week < 1 ) {
			return $refuse( sprintf( CourseHelper::labels()['catchup_not_due_yet'], $user->display_name ) );
		}

		$eligible_prompts = array_values(
			array_filter(
				$this->get_student_prompts( (int) $timeline['id'] ),
				static fn( $p ) => (int) $p['week_number'] <= $due_week
			)
		);
		if ( empty( $eligible_prompts ) ) {
			return $refuse(
				sprintf( CourseHelper::labels()['no_student_prompts'], $due_week ),
				$due_week
			);
		}

		$week_set = [];
		foreach ( $this->email_tracking_service->filter_unreceived_prompts( $course_id, $user_id, $eligible_prompts ) as $prompt ) {
			$week_set[ (int) $prompt['week_number'] ] = true;
		}
		$weeks = array_keys( $week_set );
		sort( $weeks );

		if ( empty( $weeks ) ) {
			return $refuse(
				sprintf(
					/* translators: 1: student display name, 2: week number */
					__( '%1$s has already received all guidance up to week %2$d. There is nothing to send.', 'dantian-course-cadence' ),
					$user->display_name,
					$due_week
				),
				$due_week
			);
		}

		return [
			'eligible' => true,
			'weeks'    => $weeks,
			'due_week' => $due_week,
			'message'  => '',
		];
	}

	/**
	 * Cross-course pending totals for the Overview panel and menu badge,
	 * transient-cached (5 min TTL + explicit invalidation via
	 * invalidate_totals_cache()).
	 *
	 * Runs get_pending_summary() per provider course — cheap for courses with
	 * no active timeline (early return) and bounded by cohort size otherwise.
	 * The compact result (no per-student rows) is what gets cached.
	 *
	 * Each course row carries `user_ids`, the behind and sendable students of that course, so the
	 * Overview can count the distinct people in a Year/Class filter's courses (count_students_in())
	 * without a second pass. An entry cached before a key existed is recomputed.
	 *
	 * "Behind and sendable now" (R12, get_pending_summary()): `total_students` and every row count
	 * the behind students whose automatic catch-up is NOT queued, so the menu badge, the Overview
	 * KPI, the panel heading and the admin reports never call a queued student late. `total_queued`
	 * counts the distinct queued ones on their own; a row is listed only when its course has a
	 * sendable student, and carries that course's `total_queued`.
	 *
	 * @return array{
	 *     total_students:int,
	 *     total_queued:int,
	 *     courses:array<int,array{course_id:int,course_name:string,weeks:array<int,int>,total_students:int,total_queued:int,total_weeks:int,user_ids:array<int,int>}>
	 * }
	 */
	public function get_pending_totals(): array {
		$cached = get_transient( self::TOTALS_TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['total_students'], $cached['total_queued'], $cached['courses'] ) && is_array( $cached['courses'] ) && self::rows_carry_user_ids( $cached['courses'] ) ) {
			return $cached;
		}

		$totals = [
			'total_students' => 0,
			'total_queued'   => 0,
			'courses'        => [],
		];

		$provider = Providers\LmsProviderRegistry::active();
		if ( null !== $provider ) {
			// Named before the summaries are built (see get_cached_pending_summary()).
			$summary_key     = self::summary_cache_key();
			$built           = [];
			$unique_students = [];
			$unique_queued   = [];
			$courses         = $provider->get_courses();
			$course_ids      = array_map( 'intval', array_column( $courses, 'id' ) );
			// One query for every course's member lists, not two per course (a provider opts in).
			if ( method_exists( $provider, 'prime_course_members' ) ) {
				$provider->prime_course_members( $course_ids );
			}
			// One read of every course's automatic catch-up queue.
			$queued_by_course = EnrollmentService::queued_user_ids( $course_ids );
			foreach ( $courses as $course ) {
				$course_id = (int) ( $course['id'] ?? 0 );
				if ( $course_id <= 0 ) {
					continue;
				}
				$summary             = $this->build_pending_summary( $course_id, $queued_by_course[ $course_id ] ?? [] );
				$built[ $course_id ] = $summary;
				foreach ( $summary['students'] as $student ) {
					if ( $student['queued'] ) {
						$unique_queued[ (int) $student['user_id'] ] = true;
					}
				}
				if ( $summary['total_students'] < 1 ) {
					continue;
				}
				$course_user_ids     = array_values(
					array_unique(
						array_map(
							static fn( $student ): int => (int) $student['user_id'],
							array_filter( $summary['students'], static fn( $student ): bool => ! $student['queued'] )
						)
					)
				);
				$totals['courses'][] = [
					'course_id'      => $course_id,
					'course_name'    => (string) ( $course['title'] ?? sprintf( '#%d', $course_id ) ),
					'weeks'          => $summary['weeks'],
					'total_students' => $summary['total_students'],
					'total_queued'   => $summary['total_queued'],
					'total_weeks'    => $summary['total_weeks'],
					'user_ids'       => $course_user_ids,
				];
				// Headline counts each PERSON once, however many courses they
				// are behind in — the per-course rows keep the per-course counts.
				foreach ( $course_user_ids as $user_id ) {
					$unique_students[ $user_id ] = true;
				}
			}
			$totals['total_students'] = count( $unique_students );
			$totals['total_queued']   = count( $unique_queued );

			// The summaries just built are what the panel under the totals reads: one write
			// for all of them, not one per course (R-39).
			if ( [] !== $built && ! self::summary_cache_bypassed() ) {
				set_transient( $summary_key, $built, self::SUMMARY_TTL );
			}
		}

		set_transient( self::TOTALS_TRANSIENT, $totals, 5 * MINUTE_IN_SECONDS );
		self::remember_badge_count( 'late', (int) $totals['total_students'] );

		return $totals;
	}

	/**
	 * Students behind, for the admin-menu badge: the stored count when it is still fresh, else the
	 * cached totals, stored for the next page.
	 *
	 * @return int
	 */
	public function get_menu_late_count(): int {
		$count = self::cached_badge_count( 'late' );
		if ( null !== $count ) {
			return $count;
		}
		$count = (int) $this->get_pending_totals()['total_students'];
		self::remember_badge_count( 'late', $count );
		return $count;
	}

	/**
	 * A menu badge count from BADGE_COUNTS_OPTION, or null when it is absent or past its stamp.
	 *
	 * @param string $key `late` or `edits`.
	 * @return int|null
	 */
	public static function cached_badge_count( string $key ): ?int {
		$stored = get_option( self::BADGE_COUNTS_OPTION, false );
		if ( ! is_array( $stored ) || ! isset( $stored['until'] ) || (int) $stored['until'] <= time() ) {
			return null;
		}
		return isset( $stored[ $key ] ) && is_int( $stored[ $key ] ) ? $stored[ $key ] : null;
	}

	/**
	 * Store one menu badge count, keeping the other count and the stamp of a fresh row.
	 *
	 * A fresh row keeps its `until`, so a count stored late never outlives the older one beside it.
	 *
	 * @param string $key   `late` or `edits`.
	 * @param int    $count The count.
	 */
	public static function remember_badge_count( string $key, int $count ): void {
		$stored = get_option( self::BADGE_COUNTS_OPTION, false );
		$counts = [];
		$until  = time() + 5 * MINUTE_IN_SECONDS;
		if ( is_array( $stored ) && isset( $stored['until'] ) && (int) $stored['until'] > time() ) {
			$until = (int) $stored['until'];
			foreach ( [ 'late', 'edits' ] as $known ) {
				if ( isset( $stored[ $known ] ) && is_int( $stored[ $known ] ) ) {
					$counts[ $known ] = $stored[ $known ];
				}
			}
		}
		$counts[ $key ]  = max( 0, $count );
		$counts['until'] = $until;
		update_option( self::BADGE_COUNTS_OPTION, $counts, true );
	}

	/**
	 * Delete the stored menu badge counts. Called wherever the totals or the edit-count
	 * transient is invalidated, so the badge never outlives the change it counts.
	 */
	public static function forget_badge_counts(): void {
		if ( false !== get_option( self::BADGE_COUNTS_OPTION, false ) ) {
			delete_option( self::BADGE_COUNTS_OPTION );
		}
	}

	/**
	 * Whether every course row of a cached totals array carries its `user_ids` list.
	 *
	 * @param array<int,mixed> $rows The `courses` rows of a cached get_pending_totals() result.
	 * @return bool
	 */
	private static function rows_carry_user_ids( array $rows ): bool {
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['user_ids'] ) || ! is_array( $row['user_ids'] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Distinct students behind in the given courses, from a get_pending_totals() result.
	 *
	 * Counts each PERSON once, as the headline does, so the Overview's Year/Class filter reads a
	 * figure comparable with the unfiltered `total_students`.
	 *
	 * @param array $totals     Result of get_pending_totals().
	 * @param int[] $course_ids Courses to count; an empty list counts no one.
	 * @return int
	 */
	public function count_students_in( array $totals, array $course_ids ): int {
		$wanted = array_flip( array_map( 'intval', $course_ids ) );
		$unique = [];
		foreach ( (array) ( $totals['courses'] ?? [] ) as $row ) {
			if ( ! isset( $wanted[ (int) ( $row['course_id'] ?? 0 ) ] ) ) {
				continue;
			}
			foreach ( (array) ( $row['user_ids'] ?? [] ) as $user_id ) {
				$unique[ (int) $user_id ] = true;
			}
		}
		return count( $unique );
	}

	/**
	 * Invalidate the cached cross-course totals and every cached per-course summary.
	 *
	 * Called after anything that can change who is behind: a catch-up send
	 * (manual or enrolment-triggered), a dismiss/restore, a new enrolment, a
	 * weekly dispatch run, an opt-out change, a LifterLMS unenrolment or a
	 * deleted user. Inputs with no hook are covered by the 5-minute TTL.
	 *
	 * The first call of a request moves the summary generation and schedules a second move at
	 * shutdown; later calls cost one boolean check, so a send loop does no extra write per
	 * recipient.
	 */
	public static function invalidate_totals_cache(): void {
		delete_transient( self::TOTALS_TRANSIENT );
		self::forget_badge_counts();

		if ( self::$summary_dirty ) {
			return;
		}
		self::$summary_dirty = true;
		self::flush_summary_cache();
		add_action( 'shutdown', [ self::class, 'flush_summary_cache' ] );
	}

	/**
	 * Dismiss a student's pending weeks WITHOUT sending (W2c operator waiver).
	 *
	 * Writes one 'waived' tracking row per currently-unreceived student-visible
	 * prompt in the selected weeks, so the calculator stops flagging exactly
	 * that content. The waiver is PER CONTENT (per prompt): a genuinely new
	 * prompt added to a dismissed week later re-flags — new content gets a
	 * fresh operator decision (Jason-ratified 2026-07-23). Sent rows and
	 * failures with retries left are never converted; only an exhausted failure
	 * (retry_count >= MAX_RETRIES) is converted to a waiver (see record_waived).
	 *
	 * @param int        $course_id Course ID.
	 * @param int        $user_id   Student user ID.
	 * @param array<int> $weeks     Week numbers to dismiss.
	 * @return array{dismissed:bool,weeks_dismissed:array<int,int>} Weeks a waiver was recorded for.
	 */
	public function dismiss_pending_weeks( int $course_id, int $user_id, array $weeks ): array {
		$result = [
			'dismissed'       => false,
			'weeks_dismissed' => [],
		];

		$prompts_by_week = $this->resolve_unreceived_prompts_for_weeks( $course_id, $user_id, $weeks );
		if ( null === $prompts_by_week || empty( $prompts_by_week ) ) {
			return $result;
		}

		$timeline = $this->timeline_service->get_active_timeline( $course_id );
		foreach ( $prompts_by_week as $week => $week_prompts ) {
			if ( $this->email_tracking_service->record_waived_prompts( $course_id, (int) $timeline['id'], $week, $user_id, $week_prompts ) > 0 ) {
				$result['weeks_dismissed'][] = $week;
			}
		}

		if ( ! empty( $result['weeks_dismissed'] ) ) {
			$result['dismissed'] = true;
			self::invalidate_totals_cache();
			( new AuditService() )->log(
				'dhcc_catchup_dismissed',
				'course',
				$course_id,
				[
					'student_id' => $user_id,
					'weeks'      => $result['weeks_dismissed'],
				],
				get_current_user_id()
			);
			do_action( 'dantian_course_cadence_pending_catchup_dismissed', $user_id, $course_id, $result['weeks_dismissed'] );
		}

		return $result;
	}

	/**
	 * Restore (undo) a student's dismissed weeks (W2c) — deletes the waiver
	 * rows so the weeks flag as pending again and can be sent normally.
	 *
	 * @param int        $course_id Course ID.
	 * @param int        $user_id   Student user ID.
	 * @param array<int> $weeks     Week numbers to restore.
	 * @return int Waiver rows deleted.
	 */
	public function restore_dismissed_weeks( int $course_id, int $user_id, array $weeks ): int {
		$deleted = $this->email_tracking_service->restore_waived_weeks( $course_id, $user_id, $weeks );
		if ( $deleted > 0 ) {
			self::invalidate_totals_cache();
			( new AuditService() )->log(
				'dhcc_catchup_restored',
				'course',
				$course_id,
				[
					'student_id' => $user_id,
					'weeks'      => array_values( array_unique( array_filter( array_map( 'absint', $weeks ) ) ) ),
				],
				get_current_user_id()
			);
			do_action( 'dantian_course_cadence_pending_catchup_restored', $user_id, $course_id, array_values( array_unique( array_filter( array_map( 'absint', $weeks ) ) ) ) );
		}
		return $deleted;
	}

	/**
	 * A course's dismissed (waived) weeks per student, name-resolved — feeds
	 * the review panel's "Dismissed" disclosure.
	 *
	 * @param int $course_id Course ID.
	 * @return array<int,array{user_id:int,name:string,weeks:array<int,int>}> Rows.
	 */
	public function get_dismissed_summary( int $course_id ): array {
		$out    = [];
		$waived = $this->email_tracking_service->get_waived_weeks_by_user( $course_id );
		if ( ! empty( $waived ) ) {
			// One query for the user rows instead of one get_userdata() query per waived student.
			cache_users( array_map( 'intval', array_keys( $waived ) ) );
		}
		foreach ( $waived as $uid => $weeks ) {
			$user  = get_userdata( $uid );
			$out[] = [
				'user_id' => $uid,
				'name'    => $user ? $user->display_name : sprintf( '#%d', $uid ),
				'weeks'   => $weeks,
			];
		}
		return $out;
	}

	/**
	 * Resolve the student-visible prompts in the selected weeks that this
	 * student has NOT received, grouped by week — the shared eligibility +
	 * gathering half of both send_pending_weeks() (EnrollmentService) and
	 * dismiss_pending_weeks(). Mirrors the send path's guards: instructor
	 * accounts/instructors excluded, weeks capped at the student's current
	 * week, audience student/both only, DB v6 unreceived predicate.
	 *
	 * @param int        $course_id Course ID.
	 * @param int        $user_id   Student user ID.
	 * @param array<int> $weeks     Week numbers selected by the operator.
	 * @return array<int,array>|null prompts-by-week (ksorted), or null when ineligible.
	 */
	private function resolve_unreceived_prompts_for_weeks( int $course_id, int $user_id, array $weeks ): ?array {
		$weeks = array_values( array_unique( array_filter( array_map( 'absint', $weeks ) ) ) );
		if ( empty( $weeks ) ) {
			return null;
		}

		$provider = Providers\LmsProviderRegistry::active();
		if ( null === $provider || ! $provider->is_user_enrolled( $user_id, $course_id ) || $provider->is_user_instructor_account( $user_id ) ) {
			return null;
		}
		if ( in_array( $user_id, $provider->get_course_instructors( $course_id ), true ) ) {
			return null;
		}

		$timeline = $this->timeline_service->get_active_timeline( $course_id );
		if ( ! $timeline ) {
			return null;
		}

		// DUE week, not calendar week: the send guard must refuse a week whose dispatch a break
		// suppressed (it goes out after the break with everyone). Rolling: from the enrolment date.
		$enrollment_date = TimelineService::is_rolling( $timeline ) ? $provider->get_enrollment_date( $user_id, $course_id ) : null;
		$current_week    = $this->student_due_week( $timeline, current_time( 'mysql' ), $enrollment_date );

		$selected   = array_flip( $weeks );
		$candidates = [];
		foreach ( $this->prompt_service->get_all_prompts_for_timeline( (int) $timeline['id'] ) as $prompt ) {
			$week = (int) $prompt['week_number'];
			if ( ! isset( $selected[ $week ] ) || $week > $current_week ) {
				continue;
			}
			if ( ! in_array( $prompt['audience'] ?? '', [ 'student', 'both' ], true ) ) {
				continue;
			}
			$candidates[] = $prompt;
		}

		$prompts_by_week = [];
		foreach ( $this->email_tracking_service->filter_unreceived_prompts( $course_id, $user_id, $candidates ) as $prompt ) {
			$prompts_by_week[ (int) $prompt['week_number'] ][] = $prompt;
		}
		ksort( $prompts_by_week );

		return $prompts_by_week;
	}

	/**
	 * Student-visible prompt rows (audience 'student' or 'both') for a timeline,
	 * in timeline order. The per-prompt unit the v6 missing-content calculation
	 * runs on (weeks are derived from these for the response shape).
	 *
	 * @param int $timeline_id Timeline ID.
	 * @return array Prompt rows.
	 */
	private function get_student_prompts( int $timeline_id ): array {
		return array_values(
			array_filter(
				$this->prompt_service->get_all_prompts_for_timeline( $timeline_id ),
				static fn( $prompt ) => in_array( $prompt['audience'] ?? '', [ 'student', 'both' ], true )
			)
		);
	}

	/**
	 * Enrolment dates for many students: one batched read where the provider has a
	 * get_enrollment_dates() method (Native, Tutor), else a per-user get_enrollment_date()
	 * loop (LifterLMS resolves per student). Twin of EmailService::resolve_enrollment_dates();
	 * batching is detected with method_exists(), never by widening LmsProviderInterface.
	 *
	 * @param LmsProviderInterface $provider  Active LMS provider.
	 * @param int                  $course_id Course ID.
	 * @param array<int,int>       $user_ids  Candidate user IDs.
	 * @return array<int, string|null> Map of user_id => MySQL DATETIME or null (omitted when not enrolled).
	 */
	private function resolve_enrollment_dates( LmsProviderInterface $provider, int $course_id, array $user_ids ): array {
		if ( method_exists( $provider, 'get_enrollment_dates' ) ) {
			return $provider->get_enrollment_dates( $course_id, $user_ids );
		}
		$map = [];
		foreach ( $user_ids as $uid ) {
			$map[ (int) $uid ] = $provider->get_enrollment_date( (int) $uid, $course_id );
		}
		return $map;
	}

	/**
	 * Enrolled students eligible to receive guidance: enrolled, not an
	 * instructor of this course, not an instructor account, not opted out.
	 * Mirrors EmailService::get_users_for_course( 'student' ) plus the opt-out
	 * filter so the summary matches what a real dispatch would target.
	 *
	 * @param int                  $course_id Course ID.
	 * @param LmsProviderInterface $provider  Active LMS provider.
	 * @return array<int,int> WP user IDs.
	 */
	private function get_eligible_student_ids( int $course_id, LmsProviderInterface $provider ): array {
		$students    = $provider->get_enrolled_students( $course_id );
		$instructors = $provider->get_course_instructors( $course_id );

		// Prime user + usermeta caches once so the per-student instructor / opt-out /
		// display-name reads below hit cache instead of the database.
		$prime_ids = array_values( array_unique( array_filter( array_map( 'absint', $students ) ) ) );
		if ( ! empty( $prime_ids ) ) {
			cache_users( $prime_ids );
			update_meta_cache( 'user', $prime_ids );
		}

		$instructor_accounts = array_flip( array_map( 'intval', $provider->get_instructor_account_ids( $prime_ids ) ) );
		$eligible            = array_values(
			array_filter(
				array_diff( $students, $instructors ),
				static fn( int $id ) => ! isset( $instructor_accounts[ $id ] )
			)
		);

		$eligible = array_unique( array_filter( array_map( 'absint', $eligible ) ) );

		return array_values(
			array_filter(
				$eligible,
				static fn( int $id ) => ! EmailPrefsAjaxHandler::is_opted_out( $id, $course_id )
			)
		);
	}
}
