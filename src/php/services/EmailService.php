<?php
/**
 * Assembles and dispatches weekly guidance emails for students and trainers.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CourseHelper.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CourseRef.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/EmailTrackingService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PendingCatchupService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/SessionAllocation.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/DispatchAlertService.php'; // OPTION_LAST_COMPLETED (its heavy requires are lazy, so no load cycle).
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/UserBatchLoader.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CronScheduler.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/GuidanceLink.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/PlaceholderHelper.php';
require_once DHCC_PLUGIN_DIR . '/src/php/ajax/EmailPrefsAjaxHandler.php';

/**
 * Email service.
 */
final class EmailService {
	/**
	 * What the mail system said about the last send that failed ('' when it succeeded or said nothing).
	 *
	 * @var string
	 */
	private static string $last_mail_error = '';

	/**
	 * Option row that marks a weekly dispatch in flight (PHP-3). Listed in StoredNames::OPTIONS, so uninstall deletes it by name.
	 */
	private const DISPATCH_LOCK = 'dhcc_dispatch_lock';

	/**
	 * Age after which a dispatch lock is a crashed run's and may be reclaimed (30 minutes).
	 */
	private const LOCK_STALE_AFTER = 30 * MINUTE_IN_SECONDS;

	/**
	 * Single event that runs the next pass of a weekly dispatch that hit its batch cap (PHP-2).
	 * Its args are [ pass, emails sent so far, emails failed so far, course ids delivered so far ].
	 */
	public const HOOK_CONTINUE = 'dantian_course_cadence_weekly_dispatch_continue';

	/**
	 * The one muted (de-emphasised) text colour in outgoing email: the footer, the footer link and
	 * the preference links. 4.83:1 on white, and still distinct from the body text colour (#5B616F).
	 * The email shell template reads it too, so no email surface picks its own grey by eye.
	 */
	public const MUTED_TEXT_COLOUR = '#6B7280';

	/**
	 * Most passes one weekly run may take before it stops and records completion.
	 */
	private const MAX_PASSES = 20;

	/**
	 * Delay before the next pass of a capped run.
	 */
	private const CONTINUE_DELAY = 5 * MINUTE_IN_SECONDS;

	/**
	 * Transient: when the last finished dispatch started (Unix time). Kept for COOLDOWN seconds.
	 */
	private const COOLDOWN_TRANSIENT = 'dhcc_last_email_dispatch';

	/**
	 * How long the last run is remembered, to stop a second firing of the same weekly event.
	 */
	private const COOLDOWN = 23 * HOUR_IN_SECONDS;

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
	 * The session route of each course's trainer week this request, keyed by course id: written by
	 * owed_prompts_for_entry() (Pass 1) and read by the trainer send for its session line (D-15)
	 * and by the admin digest (D-04), so neither re-asks Training Hub nor re-derives the route.
	 *
	 * @var array<int, array>
	 */
	private array $session_routes = [];

	/**
	 * Initialize the class.
	 */
	public function __construct() {
		$this->timeline_service       = new TimelineService();
		$this->prompt_service         = new PromptService();
		$this->email_tracking_service = new EmailTrackingService();
	}

	/**
	 * Run the weekly dispatch while holding the in-flight lock (PHP-3).
	 *
	 * The cooldown transient is read before the send loop and written after it, and the
	 * manual trigger deletes it, so it cannot stop two runs that overlap: both read the per-prompt
	 * received-map before either records a send, and every recipient is emailed twice. The lock
	 * is taken first, before the transient check, and released in `finally` so a run that throws
	 * never leaves the week locked.
	 *
	 * @return array{sent:int,failed:int,courses?:int,running?:true} The run's real email counts; `courses`
	 *         is the number of courses this pass delivered to (set when the pass ran its send loop, absent on
	 *         an early exit); `running` only when another dispatch holds the lock.
	 */
	public function dispatch_weekly_emails(): array {
		return $this->run_locked( 1, 0, 0, [] );
	}

	/**
	 * Run the next pass of a weekly dispatch that hit its batch cap (the HOOK_CONTINUE handler).
	 *
	 * It is the same locked, eligibility- and dedup-gated dispatch: only the cooldown check
	 * is skipped, because the run it continues has not finished. A pass that finds the lock held
	 * is rescheduled with the same args rather than dropped.
	 *
	 * @param int   $pass             This pass's number (2 or more).
	 * @param int   $sent_so_far      Emails the earlier passes of this run sent.
	 * @param int   $failed_so_far    Emails the earlier passes of this run failed.
	 * @param int[] $delivered_so_far Course ids the earlier passes delivered to.
	 * @return array{sent:int,failed:int,courses?:int,running?:true} This pass's counts.
	 */
	public function continue_weekly_dispatch( int $pass, int $sent_so_far, int $failed_so_far, array $delivered_so_far ): array {
		$pass      = max( 2, $pass );
		$delivered = array_values( array_unique( array_map( 'intval', $delivered_so_far ) ) );
		$result    = $this->run_locked( $pass, $sent_so_far, $failed_so_far, $delivered );
		if ( ! empty( $result['running'] ) ) {
			self::schedule_continuation( [ $pass, $sent_so_far, $failed_so_far, $delivered ] );
		}
		return $result;
	}

	/**
	 * When the run that already served the current dispatch slot started, or 0 when none has.
	 *
	 * The one cooldown rule, read by the dispatch gate and by the Email Delivery status line: a
	 * scheduled run stands down only when a dispatch started at or after that run's own slot
	 * (CronScheduler::previous_occurrence()), so a second firing of the event sends nothing. A
	 * manual run before the slot never counts: the class week can turn in between, and no later
	 * automatic run would send the new week (H1, 2026-12-27). Repeats are the ledger's to stop.
	 *
	 * @return int Unix time, or 0 when the scheduled run may go ahead.
	 */
	public static function slot_served_at(): int {
		$started = (int) get_transient( self::COOLDOWN_TRANSIENT );
		$slot    = CronScheduler::previous_occurrence( current_datetime(), CronScheduler::get_dispatch_day(), CronScheduler::get_dispatch_time() );
		return $started >= $slot->getTimestamp() ? $started : 0;
	}

	/**
	 * Is a weekly dispatch run under way: a pass holding the in-flight lock, or a capped run
	 * waiting for its next pass (a pending HOOK_CONTINUE event)?
	 *
	 * Until such a run finishes, OPTION_LAST_COMPLETED still names the previous run, although the
	 * run is already sending the calendar week. PromptService's "has this week gone out" check
	 * (1.1.0, D-34a) asks this so a re-send is not accepted into a week being sent.
	 *
	 * @return bool
	 */
	public static function dispatch_in_progress(): bool {
		global $wpdb;
		// The lock row is written with a raw INSERT (insert_dispatch_lock()), so read the table, not the options cache.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the lock must be read from the table itself.
		$held = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::DISPATCH_LOCK ) );
		if ( null !== $held && (int) $held > time() - self::LOCK_STALE_AFTER ) {
			return true;
		}
		// A continuation's args change every pass, so wp_next_scheduled() (which needs them) cannot
		// find it. _get_cron_array() is core's reader of the cron option (WP 2.1+).
		foreach ( (array) _get_cron_array() as $hooks ) {
			if ( is_array( $hooks ) && ! empty( $hooks[ self::HOOK_CONTINUE ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Schedule the next pass, unless an event with the same args is already pending.
	 *
	 * @param array{0:int,1:int,2:int,3:int[]} $args [ pass, sent so far, failed so far, delivered course ids ].
	 * @return bool Whether a continuation is now pending.
	 */
	private static function schedule_continuation( array $args ): bool {
		if ( false !== wp_next_scheduled( self::HOOK_CONTINUE, $args ) ) {
			return true;
		}
		return true === wp_schedule_single_event( time() + self::CONTINUE_DELAY, self::HOOK_CONTINUE, $args );
	}

	/**
	 * One dispatch pass under the in-flight lock.
	 *
	 * @param int   $pass             Pass number; 1 is the weekly (or manual) run.
	 * @param int   $sent_so_far      Emails sent by the run's earlier passes.
	 * @param int   $failed_so_far    Emails failed by the run's earlier passes.
	 * @param int[] $delivered_so_far Course ids delivered to by the run's earlier passes.
	 * @return array{sent:int,failed:int,courses?:int,running?:true}
	 */
	private function run_locked( int $pass, int $sent_so_far, int $failed_so_far, array $delivered_so_far ): array {
		$lock = self::acquire_dispatch_lock();
		if ( null === $lock ) {
			Logger::log_info( 'dispatch_weekly_emails bailed — another dispatch is running' );
			return [
				'sent'    => 0,
				'failed'  => 0,
				'running' => true,
			];
		}

		try {
			return $this->run_weekly_dispatch( $pass, $sent_so_far, $failed_so_far, $delivered_so_far );
		} finally {
			self::release_dispatch_lock( $lock );
		}
	}

	/**
	 * Take the dispatch lock row, core's WP_Upgrader::create_lock() pattern.
	 *
	 * `add_option()` is not atomic (it checks with get_option() and then upserts), so two racing
	 * runs would both get true. `INSERT IGNORE` on the unique option_name is: exactly one caller
	 * inserts a row. A lock older than LOCK_STALE_AFTER belongs to a run that died without its
	 * `finally`; it is reclaimed with a compare-and-delete on the stale value just read, so two
	 * runs reclaiming at once cannot both succeed.
	 *
	 * @return string|null The value written (the run's token, passed to release), or null when
	 *                     another run holds a live lock.
	 */
	private static function acquire_dispatch_lock(): ?string {
		global $wpdb;

		$token = (string) time();
		if ( self::insert_dispatch_lock( $token ) ) {
			return $token;
		}

		// Read the holder's timestamp straight from the table: the row was written with a raw
		// INSERT, so the options cache knows nothing about it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the lock must be read from the table itself; a cached value is exactly the race this lock closes.
		$held = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::DISPATCH_LOCK ) );
		if ( null !== $held && (int) $held > time() - self::LOCK_STALE_AFTER ) {
			return null;
		}

		if ( null !== $held ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- compare-and-delete on the stale value: only one reclaiming run can remove it.
			$reclaimed = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, self::DISPATCH_LOCK, $held ) );
			if ( 1 !== $reclaimed ) {
				return null;
			}
			Logger::log_warning( 'dispatch_weekly_emails — reclaimed a stale dispatch lock', [ 'locked_at' => (int) $held ] );
		}

		return self::insert_dispatch_lock( $token ) ? $token : null;
	}

	/**
	 * Atomically insert the lock row; true only for the one caller whose row landed.
	 *
	 * @param string $token Value to store (the acquiring run's start time).
	 *
	 * @phpstan-impure It writes to the table, so a second call can return a different answer.
	 */
	private static function insert_dispatch_lock( string $token ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- INSERT IGNORE is the atomic test-and-set the lock needs; add_option() is not atomic. Autoload 'off' (WP 6.6+).
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $wpdb->options, self::DISPATCH_LOCK, $token ) );
		return 1 === $inserted;
	}

	/**
	 * Release the lock this run took. Compare-and-delete on the run's own token, so a run that
	 * outlived LOCK_STALE_AFTER and was reclaimed cannot delete its successor's lock.
	 *
	 * @param string $token The value acquire_dispatch_lock() wrote.
	 */
	private static function release_dispatch_lock( string $token ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- releases only this run's own lock row; delete_option() cannot compare the value.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, self::DISPATCH_LOCK, $token ) );
		wp_cache_delete( self::DISPATCH_LOCK, 'options' );
	}

	/**
	 * Dispatch weekly emails, once per scheduled slot.
	 *
	 * Consolidates all courses per user into a single digest email
	 * to reduce cognitive overload. Students and trainers each receive
	 * one email per week containing guidance for ALL their enrolled courses.
	 *
	 * Security fix: HIGH-006 - A repeat of a slot already served sends nothing (slot_served_at())
	 *
	 * Ordering contract, at BOTH exits: the durable completion marker and the served-slot
	 * transient are written as soon as the student work is done, and only then is the
	 * best-effort awareness work (totals cache + admin/trainer digest) run, inside its own
	 * try/catch. The digest reads providers, tracking and wp_mail; a Throwable there used to
	 * propagate after a genuinely completed dispatch, leaving the marker unwritten — so the
	 * watchdog reported "incomplete" the next day and the un-set transient left the run open
	 * to a re-send.
	 *
	 * Batch cap (PHP-2, ruling A): the cap is an attempt budget per pass, not a completion signal.
	 * A pass that reaches it writes neither marker and schedules the next pass (HOOK_CONTINUE),
	 * which skips only the served-slot check. The pass that ends below the cap, or the one that
	 * stops the chain (MAX_PASSES reached, or a capped pass that sent nothing), is the one that
	 * completes the run and sends the digest.
	 *
	 * @param int   $pass             Pass number; 1 is the weekly (or manual) run.
	 * @param int   $sent_so_far      Emails sent by the run's earlier passes.
	 * @param int   $failed_so_far    Emails failed by the run's earlier passes.
	 * @param int[] $delivered_so_far Course ids delivered to by the run's earlier passes.
	 * @return array{sent:int,failed:int,courses?:int} REAL emails wp_mail accepted / rejected this pass
	 *         (not delivery rows); zero for both on any early exit. `courses` is how many courses this pass
	 *         delivered at least one email to, read back from the delivery log; only the full path sets it.
	 */
	private function run_weekly_dispatch( int $pass = 1, int $sent_so_far = 0, int $failed_so_far = 0, array $delivered_so_far = [] ): array {
		// HIGH-006: one run per slot (slot_served_at()). A continuation pass skips the check: the run
		// it continues has not finished, so it never set the transient.
		$started   = time();
		$served_at = 1 === $pass ? self::slot_served_at() : 0;
		if ( $served_at > 0 ) {
			Logger::log_info(
				'dispatch_weekly_emails bailed — this slot has already been dispatched',
				[ 'last_dispatch_timestamp' => $served_at ]
			);
			return [
				'sent'   => 0,
				'failed' => 0,
			];
		}
		Logger::log_info( 'dispatch_weekly_emails started' );

		$courses              = $this->get_guidance_courses();
		$now                  = current_time( 'mysql' );
		$max_emails_per_batch = absint( apply_filters( 'dantian_course_cadence_max_emails_per_batch', 100 ) );
		// PHP-71: a non-int or non-positive filter return (null, false, '') would make the cap
		// test true on the first recipient and send nothing; fall back to the default instead.
		if ( $max_emails_per_batch < 1 ) {
			$max_emails_per_batch = 100;
		}

		// Compute the dispatch calendar week for the suppress_dispatch filter context.
		$now_date = substr( $now, 0, 10 );
		$monday   = new \DateTime( $now_date );
		$monday->modify( 'monday this week' );
		$dispatch_week_start = $monday->format( 'Y-m-d' );
		$dispatch_week_end   = ( clone $monday )->modify( '+6 days' )->format( 'Y-m-d' );

		// ── Phase 1: Gather per-course data (timeline, week, prompts, users) ──.
		$course_data = [];
		// Why each course was NOT included — reported in the admin digest and the bail log,
		// so a week where everything is held back never reads as "no timelines / no prompts".
		$skipped = [
			'no_timeline' => [],
			'paused'      => [],
			'break'       => [],
			'not_started' => [],
			'no_prompts'  => [],
		];

		// Batched reads for every course's display timeline, not one timelines-table SELECT per
		// course. Only an ACTIVE resolution is dispatched; that row is the active batch read's
		// (same rule as get_active_timeline()), so the send set is what it always was. ADV-01:
		// a course whose next timeline has not started is reported as not started, not as
		// having no timeline (classification only; records/decisions/email-features.md).
		$resolved_timelines = $this->timeline_service->resolve_display_timelines(
			array_map( static fn( $c ) => (int) $c->ID, $courses ),
			$now
		);

		foreach ( $courses as $course ) {
			$resolution = $resolved_timelines[ (int) $course->ID ] ?? null;
			if ( null !== $resolution && 'upcoming' === $resolution['status'] ) {
				$skipped['not_started'][] = $course->post_title;
				continue;
			}
			$timeline = ( null !== $resolution && 'active' === $resolution['status'] ) ? $resolution['timeline'] : null;
			if ( ! $timeline ) {
				$skipped['no_timeline'][] = $course->post_title;
				continue;
			}

			// C3: Skip courses with paused email dispatch.
			$meta = json_decode( $timeline['meta'] ?? '{}', true );
			if ( ! empty( $meta['email_paused'] ) ) {
				$skipped['paused'][] = $course->post_title;
				continue;
			}

			// C4: Skip courses whose break period covers the current date (Fixed timelines
			// only: a Rolling timeline has no breaks, H4).
			$break_periods = TimelineService::break_periods( $timeline );
			if ( ! empty( $break_periods ) ) {
				$now_date = substr( $now, 0, 10 ); // Y-m-d.
				foreach ( $break_periods as $break ) {
					$break_start = $break['start_date'] ?? '';
					$break_end   = $break['end_date'] ?? '';
					if ( $break_start && $break_end && $now_date >= $break_start && $now_date <= $break_end ) {
						Logger::log_info(
							'dispatch_weekly_emails — skipping course during break period',
							[
								'course_id'  => $course->ID,
								'break_name' => $break['name'] ?? '',
								'break'      => $break_start . ' – ' . $break_end,
							]
						);
						$break_name = (string) ( $break['name'] ?? '' );
						if ( '' !== $break_name ) {
							/* translators: 1: course title, 2: break name */
							$skipped['break'][] = sprintf( __( '%1$s (%2$s)', 'dantian-course-cadence' ), $course->post_title, $break_name );
						} else {
							$skipped['break'][] = $course->post_title;
						}
						continue 2;
					}
				}
			}

			$week = $this->timeline_service->calculate_week_number( $timeline, $now );
			if ( $week < 1 ) {
				$skipped['not_started'][] = $course->post_title;
				continue;
			}

			$student_ids = $this->get_users_for_course( $course->ID, 'student' );
			$trainer_ids = $this->get_users_for_course( $course->ID, 'trainer' );

			if ( TimelineService::is_rolling( $timeline ) ) {
				// Rolling: each student's week is anchored to their own enrollment date.
				// Load all prompts once; Phase 2 filters to the per-student week.
				$all_prompts = $this->prompt_service->get_all_prompts_for_timeline( $timeline['id'] );
				if ( empty( $all_prompts ) ) {
					$skipped['no_prompts'][] = $course->post_title;
					continue;
				}
				$course_data[] = [
					'course'      => $course,
					'timeline_id' => $timeline['id'],
					'timeline'    => $timeline,
					'is_rolling'  => true,
					'week'        => $week,         // timeline-age week — used for trainers only.
					'all_prompts' => $all_prompts,  // full set; filtered per student in Phase 2.
					'student_ids' => $student_ids,
					'trainer_ids' => $trainer_ids,
				];
			} else {
				$prompts = $this->prompt_service->get_prompts_for_timeline_week( $timeline['id'], $week );
				if ( empty( $prompts ) ) {
					/* translators: 1: course title, 2: week number */
					$skipped['no_prompts'][] = sprintf( __( '%1$s (week %2$d)', 'dantian-course-cadence' ), $course->post_title, $week );
					continue;
				}
				$course_data[] = [
					'course'      => $course,
					'timeline_id' => $timeline['id'],
					'timeline'    => $timeline,     // D-07: the session window is this timeline's week.
					'is_rolling'  => false,
					'week'        => $week,
					'prompts'     => $prompts,
					'student_ids' => $student_ids,
					'trainer_ids' => $trainer_ids,
				];
			}
		}

		if ( empty( $course_data ) ) {
			// Report the counts per reason, never a guessed cause: on 2026-09-21 every course was
			// held for a break and the old message blamed timelines and prompts.
			Logger::log_warning(
				'dispatch_weekly_emails — no eligible courses this week',
				[ 'courses' => count( $courses ) ] + array_map( 'count', $skipped )
			);

			// The dispatch is finished the moment the student work is: record the durable
			// completion marker and the rate limit BEFORE any awareness work, never after.
			update_option( DispatchAlertService::OPTION_LAST_COMPLETED, time(), false );
			set_transient( self::COOLDOWN_TRANSIENT, $started, self::COOLDOWN );

			try {
				PendingCatchupService::invalidate_totals_cache();
				// A continuation that finds nothing left still completes a run that took passes.
				$this->maybe_send_admin_trainer_digest(
					[],
					$skipped,
					$sent_so_far,
					$failed_so_far,
					$delivered_so_far,
					[
						'cap'     => $max_emails_per_batch,
						'passes'  => $pass,
						'stopped' => false,
					]
				);
			} catch ( \Throwable $e ) {
				// An awareness email must never un-complete a completed dispatch.
				Logger::log_error( 'dispatch_weekly_emails — admin digest failed', [ 'error' => $e->getMessage() ] );
			}
			return [
				'sent'   => 0,
				'failed' => 0,
			];
		}

		// ── Phase 2: Build per-user course map ──.
		// Structure: $user_courses[ $audience ][ $user_id ][] = course entry.
		$user_courses      = [
			'student' => [],
			'trainer' => [],
		];
		$dispatch_provider = Providers\LmsProviderRegistry::active();

		// PERF-L2: prime the user-meta cache for every candidate recipient in ONE
		// query, BEFORE the per-student opt-out checks below (is_opted_out ->
		// get_user_meta). Without this the opt-out loop lazy-loads meta one user at a
		// time; the PERF-G prime further down runs too late to help it. The candidate
		// IDs are already known — Phase 1 populated student_ids/trainer_ids per course.
		$candidate_ids = [];
		foreach ( $course_data as $cd_entry ) {
			$candidate_ids = array_merge( $candidate_ids, $cd_entry['student_ids'], $cd_entry['trainer_ids'] );
		}
		$candidate_ids = array_values( array_unique( array_filter( array_map( 'intval', $candidate_ids ) ) ) );
		if ( ! empty( $candidate_ids ) ) {
			update_meta_cache( 'user', $candidate_ids );
		}

		foreach ( $course_data as $entry ) {
			// The per-recipient owed-prompt predicate: one method, shared with the dispatch
			// preview (DispatchAlertService::dispatch_plan(), RF-06), so the two cannot drift.
			foreach ( $this->owed_prompts_for_entry( $entry, $dispatch_provider, $now )['owed'] as list( $audience, $uid, $eligible ) ) {
				$user_courses[ $audience ][ $uid ][] = $eligible;
			}
		}

		// Collect all unique user IDs for batch loading.
		$all_user_ids = array_unique(
			array_merge(
				array_keys( $user_courses['student'] ),
				array_keys( $user_courses['trainer'] )
			)
		);

		$users = UserBatchLoader::load_users_minimal( $all_user_ids );

		// PERF-G: top-up the user-meta cache for the eligible recipients. PERF-L2
		// already primed all candidates before the opt-out loop, so for students this
		// is mostly a no-op (already cached); it still covers any eligible user not
		// yet warmed and keeps the dispatch-policy checks below on cache.
		if ( ! empty( $all_user_ids ) ) {
			update_meta_cache( 'user', $all_user_ids );
		}

		// ── Phase 3: Send emails per user per audience ──.
		$consolidate = get_option( 'dhcc_email_consolidate', 'consolidated' ) === 'consolidated';

		// Three different numbers, and conflating them is what made a week of total
		// mail failure read as a clean sweep in the admin digest: $email_count counts
		// ATTEMPTS (it is the batch cap and the log line only), while $sent_count and
		// $failed_count carry the REAL wp_mail outcome the digest reports to the admin.
		// A failed send has already recorded a failed row for the retry cron.
		$email_count  = 0;
		$sent_count   = 0;
		$failed_count = 0;

		// Delivery-log snapshot taken before the send loop; the digest compares it with the
		// log afterwards to learn which courses actually delivered (the loop itself is untouched).
		$delivery_marker = DateHelper::get_current_mysql();
		$course_id_list  = array_map( static fn( $e ) => (int) $e['course']->ID, $course_data );
		$delivery_log    = new EmailTrackingRepository();
		$sent_before     = $delivery_log->get_sent_counts_by_course_since( $delivery_marker, $course_id_list );

		foreach ( [ 'student', 'trainer' ] as $audience ) {
			foreach ( $user_courses[ $audience ] as $user_id => $entries ) {
				if ( $email_count >= $max_emails_per_batch ) {
					break 2;
				}

				if ( ! isset( $users[ $user_id ] ) ) {
					continue;
				}

				try {
					$user = $users[ $user_id ];

					// B2: suppress_dispatch filter — let external plugins (e.g. TH digest) claim this send.
					$first_course_id  = (int) $entries[0]['course']->ID;
					$suppress_context = [
						'dispatch_type' => ( $consolidate && count( $entries ) > 1 ) ? 'consolidated' : 'weekly',
						'student_id'    => $user_id,
						'course_id'     => ( $consolidate && count( $entries ) > 1 ) ? 0 : $first_course_id,
						'week_start'    => $dispatch_week_start,
						'week_end'      => $dispatch_week_end,
						'audience'      => $audience,
					];
					if ( $this->is_dispatch_suppressed( $suppress_context ) ) {
						continue;
					}

					if ( ! $consolidate ) {
						// Individual mode — one email per course.
						foreach ( $entries as $entry ) {
							if ( $email_count >= $max_emails_per_batch ) {
								break 3;
							}
							// Gate the sent-record on the REAL send result. Recording sent
							// unconditionally erased the failure row the sender had just
							// written (the R-17 upsert converges failed → sent), so a failed
							// weekly send was marked delivered and the retry cron never saw
							// it — the student silently missed the content permanently.
							$sent = $this->send_guidance_email_batch(
								$user,
								$entry['course'],
								$entry['timeline_id'],
								$entry['prompts'],
								$entry['week'],
								$audience,
								! empty( $entry['top_up'] )
							);
							if ( $sent ) {
								// One row per prompt actually included (DB v6 content identity).
								$this->email_tracking_service->record_sent_prompts(
									$entry['course']->ID,
									$entry['timeline_id'],
									$entry['week'],
									$user_id,
									$entry['prompts']
								);
								++$sent_count;
							} else {
								++$failed_count;
							}
							++$email_count;
							usleep( 100000 );
						}
						continue;
					}

					// Consolidated mode (default).
					if ( count( $entries ) === 1 ) {
						// Single course — use existing single-course email format. On failure
						// the sender records the failed row itself; recording sent on top
						// would erase it (see the individual-mode note above).
						$entry = $entries[0];
						$sent  = $this->send_guidance_email_batch(
							$user,
							$entry['course'],
							$entry['timeline_id'],
							$entry['prompts'],
							$entry['week'],
							$audience,
							! empty( $entry['top_up'] )
						);
					} else {
						// Multiple courses — send consolidated digest. null = nothing to
						// send (no recording at all); false = the digest send failed.
						$sent = $this->send_consolidated_email( $user, $entries, $audience );
						if ( null === $sent ) {
							continue;
						}
					}

					// Record delivery state for every course included — one row per prompt
					// (DB v6 content identity), gated on the real send result. The
					// single-entry failure rows were already written inside
					// send_guidance_email_batch; the multi-course digest records its
					// failures here (the digest sender has no per-course tracking context).
					foreach ( $entries as $entry ) {
						if ( $sent ) {
							$this->email_tracking_service->record_sent_prompts(
								$entry['course']->ID,
								$entry['timeline_id'],
								$entry['week'],
								$user_id,
								$entry['prompts']
							);
						} elseif ( count( $entries ) > 1 ) {
							$this->email_tracking_service->record_failed_prompts(
								$entry['course']->ID,
								$entry['timeline_id'],
								$entry['week'],
								$user_id,
								$entry['prompts'],
								self::failure_reason( 'wp_mail returned false (consolidated digest)' )
							);
						}
					}

					if ( $sent ) {
						++$sent_count;
					} else {
						++$failed_count;
					}

					++$email_count;
					// HIGH-006: Small delay between sends (0.1 second).
					usleep( 100000 );
				} catch ( \Throwable $e ) {
					// One user's bad data (e.g. malformed opt-out meta) must not abort the
					// whole weekly dispatch batch — log and move to the next recipient.
					Logger::log_error(
						'dispatch_weekly_emails — per-user send failed, skipping user',
						[
							'user_id'  => $user_id,
							'audience' => $audience,
							'error'    => $e->getMessage(),
						]
					);
					continue;
				}
			}
		}

		// PHP-2: a pass that reached the cap has recipients it never attempted. It continues in
		// another pass unless the chain is bounded out: MAX_PASSES reached, or this capped pass
		// sent nothing at all (every attempt failed, so a re-run would only retry the same
		// failing recipients — those belong to the retry queue).
		$capped    = $email_count >= $max_emails_per_batch;
		$stopped   = $capped && ( $pass >= self::MAX_PASSES || 0 === $sent_count );
		$finished  = ! $capped || $stopped;
		$run_sent  = $sent_so_far + $sent_count;
		$run_fail  = $failed_so_far + $failed_count;
		$delivered = $delivered_so_far;
		// This pass's delivered courses, for the returned `courses` count; stays empty if the read-back below throws.
		$delivered_ids = [];

		if ( $finished ) {
			// The student sends are done — the dispatch is complete here. Durable completion
			// marker for the watchdog (the transient below is only a rate limit), both written
			// BEFORE the awareness work so a digest failure cannot un-complete the dispatch.
			update_option( DispatchAlertService::OPTION_LAST_COMPLETED, time(), false );

			// HIGH-006: remember this run, so its slot is not dispatched twice. Its start, not its
			// end: a run that began before the slot worked out its weeks before the slot.
			set_transient( self::COOLDOWN_TRANSIENT, $started, self::COOLDOWN );
		}

		// A delivered student email proves the site can send mail — ticks the setup checklist's email step (idempotent).
		if ( $sent_count > 0 ) {
			require_once DHCC_PLUGIN_DIR . '/src/php/services/SetupProgress.php';
			SetupProgress::record_test_email_sent();
		}

		try {
			// The dispatch just changed who is behind — drop the 5-minute totals cache so the
			// digest (and the next Overview load) count against the delivery log as it is now.
			PendingCatchupService::invalidate_totals_cache();

			// Which courses actually delivered, read back from the delivery log.
			$sent_after    = $delivery_log->get_sent_counts_by_course_since( $delivery_marker, $course_id_list );
			$delivered_ids = array_keys(
				array_filter(
					$sent_after,
					static fn( $n, $cid ) => $n > ( $sent_before[ $cid ] ?? 0 ),
					ARRAY_FILTER_USE_BOTH
				)
			);
			// The whole run's delivered courses, so the completing pass's digest lists them all.
			$delivered = array_values( array_unique( array_merge( $delivered_so_far, array_map( 'intval', $delivered_ids ) ) ) );
			sort( $delivered );

			// E1: Send admin trainer digest if enabled — once per run, on the pass that finishes it.
			// A re-run where dedup filtered every recipient has nothing new to report, so
			// an "all clear" digest would only be noise; a run that took several passes did send.
			if ( $finished && ( $pass > 1 || ! self::is_noop_dispatch( $course_data, $skipped, $sent_count, $failed_count ) ) ) {
				$this->maybe_send_admin_trainer_digest(
					$course_data,
					$skipped,
					$run_sent,
					$run_fail,
					$delivered,
					[
						'cap'     => $max_emails_per_batch,
						'passes'  => $pass,
						'stopped' => $stopped,
					]
				);
			}
		} catch ( \Throwable $e ) {
			// An awareness email must never un-complete a completed dispatch.
			Logger::log_error( 'dispatch_weekly_emails — admin digest failed', [ 'error' => $e->getMessage() ] );
		}

		$continuation_scheduled = ! $finished && self::schedule_continuation( [ $pass + 1, $run_sent, $run_fail, $delivered ] );

		$log_context = [
			'attempted'              => $email_count,
			'sent'                   => $sent_count,
			'failed'                 => $failed_count,
			'capped'                 => $capped,
			'cap'                    => $max_emails_per_batch,
			'pass'                   => $pass,
			'continuation_scheduled' => $continuation_scheduled,
		];
		if ( ! $finished && ! $continuation_scheduled ) {
			Logger::log_error( 'dispatch_weekly_emails hit the batch cap and could not schedule its next pass', $log_context );
		} elseif ( ! $finished ) {
			Logger::log_info( 'dispatch_weekly_emails hit the batch cap — continuing in another pass', $log_context );
		} elseif ( $stopped ) {
			Logger::log_warning( 'dispatch_weekly_emails hit the batch cap and stopped — remaining recipients were not attempted', $log_context );
		} else {
			Logger::log_info( 'dispatch_weekly_emails completed', $log_context );
		}

		return [
			'sent'    => $sent_count,
			'failed'  => $failed_count,
			'courses' => count( $delivered_ids ),
		];
	}

	/**
	 * Resolve enrollment dates for many users in one call where the provider supports it
	 * (a get_enrollment_dates() batch method), else fall back to a per-user loop (PERF-3).
	 *
	 * Keeps the money-path dispatch off an N+1 for providers that can batch (Native,
	 * Tutor) while staying correct for providers whose canonical lookup is per-user
	 * (LifterLMS resolves via the LLMS_Student object API).
	 *
	 * @param object|null $provider   Active LMS provider (may be null).
	 * @param int         $course_ref Opaque per-provider course reference.
	 * @param int[]       $user_ids   Candidate user IDs.
	 * @return array<int, string|null> Map of user_id => MySQL DATETIME or null.
	 */
	private function resolve_enrollment_dates( ?object $provider, int $course_ref, array $user_ids ): array {
		if ( null === $provider ) {
			return [];
		}
		if ( method_exists( $provider, 'get_enrollment_dates' ) ) {
			return $provider->get_enrollment_dates( $course_ref, $user_ids );
		}
		$map = [];
		foreach ( $user_ids as $uid ) {
			$map[ (int) $uid ] = $provider->get_enrollment_date( (int) $uid, $course_ref );
		}
		return $map;
	}

	/**
	 * The ONE week + audience predicate over a prompt pool.
	 *
	 * THREE callers share it — the send path (eligible_prompts_for()), the admin
	 * trainer digest (maybe_send_admin_trainer_digest()) and the retry cron
	 * (EmailRetryService::process_retries(), PHP-8) — and they must never diverge
	 * again: the digest once filtered the pool by audience alone, so for a rolling
	 * timeline (whose pool is the WHOLE timeline) it listed every week's trainer
	 * guidance under the current week's heading (PHP-A1).
	 *
	 * 'both' satisfies either audience; week_number is compared as an int because
	 * the storage layer may hand it back as a numeric string.
	 *
	 * @param array<int, array<string, mixed>> $pool     Prompt rows to select from.
	 * @param int                              $week     Week number to select.
	 * @param string                           $audience 'student' or 'trainer'.
	 * @return array<int, array<string, mixed>> Matching prompts, re-indexed.
	 */
	public static function prompts_for_week_and_audience( array $pool, int $week, string $audience ): array {
		return array_values(
			array_filter(
				$pool,
				static fn( $p ) => (int) $p['week_number'] === $week
					&& ( 'both' === $p['audience'] || $p['audience'] === $audience )
			)
		);
	}

	/**
	 * The prompts with the trainer notices moved to the front (D-24), each group in its order.
	 *
	 * @param array<int, array<string, mixed>> $prompts Prompt rows.
	 * @return array<int, array<string, mixed>> Re-indexed.
	 */
	public static function notices_first( array $prompts ): array {
		$notices = self::notices_in( $prompts );
		$plans   = array_filter( $prompts, static fn( $p ): bool => PromptRepository::TYPE_NOTICE !== PromptRepository::type_of( (array) $p ) );
		return array_merge( $notices, array_values( $plans ) );
	}

	/**
	 * The rendered sections of an email's prompts: one highlighted Notice block holding every
	 * notice, then one block per other prompt (D-24, D-36).
	 *
	 * @param array<int, array<string, mixed>> $prompts       Prompt rows, notices first (notices_first()).
	 * @param array                            $context       Placeholder context.
	 * @param int                              $lessons_level Heading level of a prompt's related lessons.
	 * @param string                           $notice_tag    The Notice heading tag ('h2' | 'h3'); the caller places
	 *                                                         the block above any session line (D-26).
	 * @return array{0: string, 1: string[]} [ the Notice block ('' when there is no notice), the other prompts' blocks ].
	 */
	private function prompt_sections( array $prompts, array $context, int $lessons_level, string $notice_tag ): array {
		$notices  = [];
		$sections = [];
		foreach ( $prompts as $prompt ) {
			// The prompt's Subject is its heading (Quick Start); the shared block renderer
			// prints it exactly as the multi-course and catch-up emails do.
			$block = EmailSectionRenderer::prompt_block(
				$this->prompt_service->render_prompt_subject( $prompt, $context ),
				$this->prompt_service->render_prompt_body( $prompt, $context, $lessons_level )
			);
			if ( PromptRepository::TYPE_NOTICE === PromptRepository::type_of( (array) $prompt ) ) {
				$notices[] = $block;
			} else {
				$sections[] = $block;
			}
		}
		return [ EmailSectionRenderer::notice_block( $notices, $notice_tag ), $sections ];
	}

	/**
	 * Whether some prompts hold anything besides notices: a session plan, or any non-trainer prompt.
	 * A notice-only trainer email carries no session line (its recipient may run no session).
	 *
	 * @param array<int, array<string, mixed>> $prompts Prompt rows.
	 */
	private static function has_plan( array $prompts ): bool {
		return count( self::notices_in( $prompts ) ) < count( $prompts );
	}

	/**
	 * The trainer notices among some prompts (DB v2, D-24), in their order.
	 *
	 * @param array<int, array<string, mixed>> $prompts Prompt rows.
	 * @return array<int, array<string, mixed>> The notices, re-indexed.
	 */
	public static function notices_in( array $prompts ): array {
		return array_values(
			array_filter( $prompts, static fn( $p ): bool => PromptRepository::TYPE_NOTICE === PromptRepository::type_of( (array) $p ) )
		);
	}

	/**
	 * Who is owed which prompts for one Phase-1 course entry: the per-recipient predicate of the
	 * weekly dispatch.
	 *
	 * ONE method, two callers: the weekly loop (run_weekly_dispatch(), Phase 2) and the pre-dispatch
	 * preview (DispatchAlertService::dispatch_plan( $at, true ), RF-06), so the preview's "already
	 * sent for this week" can never drift from what the dispatch will actually send. It is the
	 * loop's own code moved here unchanged (opt-out checks, rolling personal weeks, the batched
	 * received-map dedup, eligible_prompts_for()); the loop's order, dedup, served-slot check and
	 * retry rows are untouched. Read-only except for priming the rolling enrolment-date cache.
	 *
	 * @param array       $entry    Phase-1 course entry (fixed: 'prompts'; rolling: 'all_prompts'; plus course, timeline_id, student_ids, trainer_ids, week).
	 * @param object|null $dispatch_provider Active LMS provider.
	 * @param string      $now      Site-local datetime the week is resolved at (Y-m-d H:i:s).
	 * @param bool        $apply_route Whether the session route narrows the trainers (D-04). Only the
	 *                                 admin's manual send passes false (D-13): the route is still
	 *                                 recorded for the session line, but every given trainer is owed.
	 * @return array{owed: list<array{0: string, 1: int, 2: array}>, held: int, route: array} `route`: the trainer session route (SessionAllocation::route_for_entry(), D-04). `owed`: [ audience, user id, normalised entry ] in dispatch order. `held`: recipients who passed the opt-out and enrolment gates, have prompts for their audience that week, and already hold every one (the weekly loop ignores it; the preview reads it as "already sent").
	 */
	public function owed_prompts_for_entry( array $entry, ?object $dispatch_provider, string $now, bool $apply_route = true ): array {
		$course_id  = $entry['course']->ID;
		$is_rolling = (bool) $entry['is_rolling'];

		// PERF-3: batch the rolling enrollment-date reads for the whole student set
		// up front (per-user only for providers without a batch capability), instead
		// of one provider query per student inside the loop below.
		$enrollment_dates = $is_rolling
			? $this->resolve_enrollment_dates( $dispatch_provider, (int) $course_id, $entry['student_ids'] )
			: [];
		if ( $is_rolling ) {
			// Later per-student readers in this request (calculate_student_week(): the digest
			// sections, catch-up) reuse the batch answer instead of re-reading each date.
			TimelineService::prime_enrollment_dates( (int) $course_id, $enrollment_dates );
		}

		// Pass 1: resolve each candidate's (week, audience), applying opt-out / no-
		// enrollment / pre-start skips, and collect the user IDs to dedup per week.
		$candidates    = [];
		$weeks_to_uids = [];
		foreach ( $entry['student_ids'] as $uid ) {
			$uid = (int) $uid;
			// A7: Skip students who opted out of emails for this course.
			if ( EmailPrefsAjaxHandler::is_opted_out( $uid, $course_id ) ) {
				continue;
			}
			if ( $is_rolling ) {
				// Rolling: resolve each student's personal week from their enrollment date.
				$enrollment_date = $enrollment_dates[ $uid ] ?? null;
				if ( null === $enrollment_date ) {
					continue;
				}
				$student_week = $this->timeline_service->calculate_week_number(
					$entry['timeline'],
					$now,
					$enrollment_date
				);
				if ( $student_week < 1 ) {
					continue;
				}
			} else {
				$student_week = (int) $entry['week'];
			}
			$candidates[]                     = [ $uid, $student_week, 'student', false ];
			$weeks_to_uids[ $student_week ][] = $uid;
		}
		// D-04: session-linked routing narrows the trainer recipients here, at recipient selection
		// and outside the pinned loop (the PRIV-L4 precedent). Not session-linked → every trainer.
		$route                                    = SessionAllocation::route_for_entry( $this->timeline_service, $entry, $dispatch_provider, $now );
		$route['week']                            = (int) $entry['week'];
		$this->session_routes[ (int) $course_id ] = $route;
		$routed                                   = array_flip( $apply_route ? $route['recipients'] : array_map( 'intval', $entry['trainer_ids'] ) );
		$route['opted_out']                       = [];
		$route['notice_recipients']               = [];
		// D-24: the week's notices reach every trainer of the course, routed or not. Routing narrows
		// the session plans only.
		$week_has_notice = [] !== self::notices_in(
			self::prompts_for_week_and_audience( $is_rolling ? $entry['all_prompts'] : $entry['prompts'], (int) $entry['week'], 'trainer' )
		);
		foreach ( $entry['trainer_ids'] as $uid ) {
			// Trainers use the timeline-age week stored in $entry['week'].
			$uid = (int) $uid;
			// PRIV-L4: skip a trainer who opted out of the weekly trainer guidance. It wins over routing,
			// and over notices: the opt-out covers every weekly trainer email.
			if ( EmailPrefsAjaxHandler::is_trainer_opted_out( $uid, EmailPrefsAjaxHandler::TRAINER_WEEKLY_GUIDANCE ) ) {
				if ( isset( $routed[ $uid ] ) || $week_has_notice ) {
					$route['opted_out'][] = $uid;
				}
				continue;
			}
			// D-05/D-06: another trainer runs this week's session, and this one only gets their own
			// session plans, so they are owed the week's notices alone (D-24).
			$notices_only = ! isset( $routed[ $uid ] );
			if ( $notices_only && ! $week_has_notice ) {
				continue;
			}
			if ( $notices_only ) {
				// The digest names the week's notice-only recipients (D-28), as it names the routed ones.
				$route['notice_recipients'][] = $uid;
			}
			$trainer_week                     = (int) $entry['week'];
			$candidates[]                     = [ $uid, $trainer_week, 'trainer', $notices_only ];
			$weeks_to_uids[ $trainer_week ][] = $uid;
		}

		// PERF-3 shape preserved on the v6 content identity: batch the per-recipient
		// dedup reads — one map call per distinct week (typically one) instead of one
		// per candidate. Keyed "week:uid" => set of received prompt IDs (content
		// branch + timezone-exact legacy branch — see get_received_prompts_map).
		$received = [];
		foreach ( $weeks_to_uids as $wk => $uids ) {
			$week_prompts = $entry['is_rolling']
				? array_values( array_filter( $entry['all_prompts'], static fn( $p ) => (int) $p['week_number'] === (int) $wk ) )
				: $entry['prompts'];
			foreach ( $this->email_tracking_service->get_received_prompts_map( (int) $course_id, (int) $wk, $week_prompts, $uids ) as $got_uid => $got_set ) {
				$received[ $wk . ':' . $got_uid ] = $got_set;
			}
		}

		// Pass 2: the shared eligibility gate for BOTH timeline types (R2-3) — dedup
		// via the batched received-map + audience/week prompt filter + empty-skip. The
		// fixed branch once enqueued the raw entry with no dedupe and no audience
		// filter, so this single path is what keeps the branches from drifting.
		$owed = [];
		$held = 0;
		$pool = $is_rolling ? $entry['all_prompts'] : $entry['prompts'];
		foreach ( $candidates as list( $uid, $week, $audience, $notices_only ) ) {
			$eligible = $this->eligible_prompts_for( $entry, $week, $audience, $uid, $received, $notices_only );
			if ( null === $eligible ) {
				// Nothing owed: either they already hold every prompt of their week, or their
				// audience has no prompt that week at all. Only the first is "already sent".
				$week_prompts = self::prompts_for_week_and_audience( $pool, $week, $audience );
				if ( ! empty( $notices_only ? self::notices_in( $week_prompts ) : $week_prompts ) ) {
					++$held;
				}
				continue;
			}
			$owed[] = [ $audience, $uid, $eligible ];
		}

		// The admin lines (D-04, D-28) name who is actually owed the trainer guidance, after the
		// opt-out and the dedup, never the routed list alone: the session-plan recipients, and
		// separately the trainers owed the week's notices only.
		$route['owed_trainers'] = [];
		$route['notice_only']   = [];
		foreach ( $owed as list( $audience, $uid, $eligible ) ) {
			if ( 'trainer' === $audience ) {
				$route[ empty( $eligible['notices_only'] ) ? 'owed_trainers' : 'notice_only' ][] = (int) $uid;
			}
		}
		$this->session_routes[ (int) $course_id ] = $route;

		return [
			'owed'  => $owed,
			'held'  => $held,
			'route' => $route,
		];
	}

	/**
	 * The daily session-plan pass (D-12): after this week's weekly dispatch has completed, send
	 * the week's trainer guidance to a trainer on "only my sessions" who has since been allocated
	 * to one of its sessions.
	 *
	 * It runs only with Training Hub's allocation and a mode other than `all_weeks`, on fixed
	 * session-linked timelines, for the week the last dispatch sent while it is still the current
	 * week. It uses the weekly owed rule (routing, the opt-out, the per-prompt ledger dedup), and
	 * sends only to the trainers that rule narrows, so a trainer on every week gets exactly the
	 * mail the weekly dispatch gave them. Rows are `kind=weekly`, so a second run owes nothing.
	 * It holds the weekly dispatch's in-flight lock, so it never overlaps a dispatch.
	 *
	 * @param string|null $now Site-local datetime (Y-m-d H:i:s); defaults to now.
	 * @return array{sent: int, failed: int, skipped: string} `skipped`: why nothing ran ('' when it ran).
	 */
	public function dispatch_session_plans( ?string $now = null ): array {
		$result = [
			'sent'    => 0,
			'failed'  => 0,
			'skipped' => '',
		];
		$mode   = SessionAllocation::mode();
		if ( ! SessionAllocation::is_available() || SessionAllocation::MODE_ALL_WEEKS === $mode ) {
			$result['skipped'] = 'all_weeks';
			return $result;
		}

		$now        = $now ?? current_time( 'mysql' );
		$occurrence = CronScheduler::previous_occurrence(
			new \DateTimeImmutable( $now, wp_timezone() ),
			CronScheduler::get_dispatch_day(),
			CronScheduler::get_dispatch_time()
		);
		// The week's dispatch completed at or after its slot. A manual run before the slot does not
		// count: the scheduled run no longer stands down for it (slot_served_at()).
		$completed = DispatchAlertService::last_completed();
		if ( $completed < $occurrence->getTimestamp() ) {
			// A slot older than the current schedule never ran: the day or time was changed after it
			// (the watchdog exempts it too). Judge by the run that did complete; the per-class week
			// check below drops a class that run was not for.
			$slot_is_real = $occurrence->getTimestamp() >= (int) get_option( CronScheduler::OPTION_SCHEDULE_ANCHORED_AT, 0 );
			if ( $slot_is_real || $completed <= 0 ) {
				$result['skipped'] = 'not_dispatched';
				return $result;
			}
			$occurrence = ( new \DateTimeImmutable( '@' . $completed ) )->setTimezone( wp_timezone() );
		}

		$token = self::acquire_dispatch_lock();
		if ( null === $token ) {
			$result['skipped'] = 'running';
			return $result;
		}

		try {
			$dispatched_at = $occurrence->format( 'Y-m-d H:i:s' );
			$provider      = Providers\LmsProviderRegistry::active();
			foreach ( $this->get_guidance_courses() as $course ) {
				$entry = $this->trainer_entry_for( $course, $now );
				if ( ! is_array( $entry ) || $entry['is_rolling'] ) {
					continue;
				}
				// The week the slot sent, still current, and not held for a break at the slot.
				if ( $this->timeline_service->calculate_week_number( $entry['timeline'], $dispatched_at ) !== (int) $entry['week']
					|| null === $this->trainer_entry_for( $course, $dispatched_at ) ) {
					continue;
				}

				$owed = $this->owed_prompts_for_entry( $entry, $provider, $now );
				if ( empty( $owed['route']['linked'] ) ) {
					continue;
				}
				foreach ( $owed['owed'] as list( $audience, $uid, $eligible ) ) {
					// D-34: the daily pass owes session plans. A trainer owed only notices got them in the
					// weekly dispatch, so the pass never sends a notices-only email.
					if ( 'trainer' !== $audience || ! empty( $eligible['notices_only'] ) || ! SessionAllocation::wants_own_sessions_only( (int) $uid, (int) $course->ID, $mode ) ) {
						continue;
					}
					$outcome = $this->send_trainer_plan( (int) $uid, $eligible );
					if ( null !== $outcome ) {
						++$result[ $outcome ? 'sent' : 'failed' ];
					}
				}
			}
		} finally {
			self::release_dispatch_lock( $token );
		}

		Logger::log_info( 'dispatch_session_plans completed', $result );
		return $result;
	}

	/**
	 * Send one trainer this week's trainer guidance for one course now (D-13): the admin's
	 * manual send. It bypasses the session routing and honours the weekly-guidance opt-out and
	 * the per-prompt ledger, so a second send of the same week owes nothing and writes no row.
	 * The caller checks the capability, the nonce and that the trainer teaches the course.
	 *
	 * @param int $course_id  Course id.
	 * @param int $trainer_id A trainer of that course.
	 * @return array{status: string} `sent`, `failed`, `already` (holds every prompt), `opted_out`,
	 *         `none` (nothing is being sent for this course this week), `claimed` (an extension's
	 *         suppress_dispatch filter took the send) or `running` (a dispatch holds the lock).
	 */
	public function send_session_plan_now( int $course_id, int $trainer_id ): array {
		if ( EmailPrefsAjaxHandler::is_trainer_opted_out( $trainer_id, EmailPrefsAjaxHandler::TRAINER_WEEKLY_GUIDANCE ) ) {
			return [ 'status' => 'opted_out' ];
		}
		$course = null;
		foreach ( $this->get_guidance_courses() as $candidate ) {
			if ( (int) $candidate->ID === $course_id ) {
				$course = $candidate;
				break;
			}
		}
		$now   = current_time( 'mysql' );
		$entry = null !== $course ? $this->trainer_entry_for( $course, $now ) : null;
		if ( ! is_array( $entry ) ) {
			return [ 'status' => 'none' ];
		}
		$entry['trainer_ids'] = [ $trainer_id ];

		$token = self::acquire_dispatch_lock();
		if ( null === $token ) {
			return [ 'status' => 'running' ];
		}
		try {
			$owed = $this->owed_prompts_for_entry( $entry, Providers\LmsProviderRegistry::active(), $now, false );
			if ( empty( $owed['owed'] ) ) {
				return [ 'status' => $owed['held'] > 0 ? 'already' : 'none' ];
			}
			// The session line names the trainer's own session; a trainer sent the plan without one gets none.
			if ( empty( SessionAllocation::sessions_for( $owed['route']['sessions'] ?? [], $trainer_id ) ) ) {
				unset( $this->session_routes[ $course_id ] );
			}
			$outcome = $this->send_trainer_plan( $trainer_id, $owed['owed'][0][2] );
		} finally {
			self::release_dispatch_lock( $token );
		}

		if ( null === $outcome ) {
			return [ 'status' => 'claimed' ];
		}
		return [ 'status' => $outcome ? 'sent' : 'failed' ];
	}

	/**
	 * Send one trainer prompt now to the named trainers of its course (1.1.0, S3b Send now): a
	 * prompt moved into a week that already went out. The caller (SendNowService) has narrowed the
	 * trainers to the course's, not opted out of the weekly trainer guidance, without the prompt.
	 * Each send goes through send_trainer_plan(): the suppress_dispatch filter, the real send result,
	 * and the ledger (`kind=weekly`, in the prompt's week; a failed send is recorded `failed` by
	 * send_guidance_email_batch(), so the retry sends it). Held under the dispatch lock, as the
	 * manual session-plan send is, so it never overlaps a weekly run.
	 *
	 * @param array $prompt      Prompt row (trainer or both audience).
	 * @param int   $course_id   Its course.
	 * @param int[] $trainer_ids Trainers to send it to.
	 * @return array{sent:int, failed:int}|null Counts, or null when a dispatch holds the lock or the
	 *         course is gone.
	 */
	public function send_prompt_to_trainers_now( array $prompt, int $course_id, array $trainer_ids ): ?array {
		$course = CourseRef::resolve( $course_id );
		if ( null === $course ) {
			return null;
		}
		$token = self::acquire_dispatch_lock();
		if ( null === $token ) {
			return null;
		}
		$result = [
			'sent'   => 0,
			'failed' => 0,
		];
		try {
			// Who still lacks it is read again under the lock: a second Send now that waited for the
			// first one's lock owes nothing to the trainers the first one reached.
			// The week's other trainer prompts are read too: a trainer who holds one of them gets the
			// prompt framed as a top-up (D-41).
			$week      = (int) $prompt['week_number'];
			$week_pool = [ (int) $prompt['id'] => $prompt ];
			foreach ( self::prompts_for_week_and_audience( $this->prompt_service->get_prompts_for_timeline_week( (int) $prompt['timeline_id'], $week ), $week, 'trainer' ) as $other ) {
				$week_pool[ (int) $other['id'] ] = $other;
			}
			$trainer_ids = array_values( array_unique( array_map( 'intval', $trainer_ids ) ) );
			$received    = [] === $trainer_ids ? [] : ( new EmailTrackingRepository() )->get_received_prompts_map( $course_id, $week, array_values( $week_pool ), $trainer_ids );
			$trainer_ids = array_values( array_filter( $trainer_ids, static fn( int $uid ): bool => empty( $received[ $uid ][ (int) $prompt['id'] ] ) ) );
			$eligible    = [
				'course'      => $course,
				'timeline_id' => (int) $prompt['timeline_id'],
				'prompts'     => [ $prompt ],
				'week'        => $week,
			];
			foreach ( $trainer_ids as $trainer_id ) {
				$outcome = $this->send_trainer_plan( $trainer_id, $eligible + [ 'top_up' => ! empty( $received[ $trainer_id ] ) ] );
				if ( null !== $outcome ) {
					++$result[ $outcome ? 'sent' : 'failed' ];
				}
			}
		} finally {
			self::release_dispatch_lock( $token );
		}
		return $result;
	}

	/**
	 * One course's trainer entry for the session-plan sends, built as the weekly dispatch's
	 * Phase 1 builds it: the active timeline, not paused, not in a break at $at, week 1 or later,
	 * with that week's prompts (all of them for a rolling timeline).
	 *
	 * @param CourseRef $course Course.
	 * @param string    $at     Site-local datetime (Y-m-d H:i:s).
	 * @return array|null The entry, with no students; null when the course sends nothing at $at.
	 */
	private function trainer_entry_for( CourseRef $course, string $at ): ?array {
		$resolution = $this->timeline_service->resolve_display_timelines( [ (int) $course->ID ], $at )[ (int) $course->ID ] ?? null;
		if ( null === $resolution || 'active' !== $resolution['status'] ) {
			return null;
		}
		$timeline = $resolution['timeline'];
		$meta     = json_decode( $timeline['meta'] ?? '{}', true );
		if ( ! empty( $meta['email_paused'] ) ) {
			return null;
		}
		$day = substr( $at, 0, 10 );
		foreach ( TimelineService::break_periods( $timeline ) as $break ) {
			if ( ! empty( $break['start_date'] ) && ! empty( $break['end_date'] ) && $day >= $break['start_date'] && $day <= $break['end_date'] ) {
				return null;
			}
		}
		$week = $this->timeline_service->calculate_week_number( $timeline, $at );
		if ( $week < 1 ) {
			return null;
		}

		$entry = [
			'course'      => $course,
			'timeline_id' => (int) $timeline['id'],
			'timeline'    => $timeline,
			'is_rolling'  => TimelineService::is_rolling( $timeline ),
			'week'        => $week,
			'student_ids' => [],
			'trainer_ids' => $this->get_users_for_course( (int) $course->ID, 'trainer' ),
		];
		if ( $entry['is_rolling'] ) {
			$entry['all_prompts'] = $this->prompt_service->get_all_prompts_for_timeline( (int) $timeline['id'] );
		} else {
			$entry['prompts'] = $this->prompt_service->get_prompts_for_timeline_week( (int) $timeline['id'], $week );
		}
		return $entry;
	}

	/**
	 * Send one trainer one course's owed trainer guidance and record it in the ledger
	 * (`kind=weekly`), gated on the real send result as the weekly loop gates it.
	 *
	 * The suppress_dispatch context is the weekly single-course one: to an extension this is the
	 * week's trainer email, sent later.
	 *
	 * @param int   $trainer_id Trainer.
	 * @param array $eligible   Normalised entry from owed_prompts_for_entry().
	 * @return bool|null The send result; null when the trainer is gone or an extension claimed the send.
	 */
	private function send_trainer_plan( int $trainer_id, array $eligible ): ?bool {
		$user = UserBatchLoader::load_users_minimal( [ $trainer_id ] )[ $trainer_id ] ?? null;
		if ( null === $user ) {
			return null;
		}
		$monday = ( new \DateTime( current_time( 'Y-m-d' ) ) )->modify( 'monday this week' );
		if ( $this->is_dispatch_suppressed(
			[
				'dispatch_type' => 'weekly',
				'student_id'    => $trainer_id,
				'course_id'     => (int) $eligible['course']->ID,
				'week_start'    => $monday->format( 'Y-m-d' ),
				'week_end'      => ( clone $monday )->modify( '+6 days' )->format( 'Y-m-d' ),
				'audience'      => 'trainer',
			]
		) ) {
			return null;
		}
		$sent = $this->send_guidance_email_batch( $user, $eligible['course'], (int) $eligible['timeline_id'], $eligible['prompts'], (int) $eligible['week'], 'trainer', ! empty( $eligible['top_up'] ) );
		if ( $sent ) {
			$this->email_tracking_service->record_sent_prompts( (int) $eligible['course']->ID, (int) $eligible['timeline_id'], (int) $eligible['week'], $trainer_id, $eligible['prompts'] );
		}
		return $sent;
	}

	/**
	 * The session line of a trainer's weekly email for one course week (D-15), from the route
	 * Pass 1 recorded; '' when that week is not session-linked or no route was recorded for it.
	 *
	 * @param int $course_id Course id.
	 * @param int $week      The week being sent.
	 * @param int $user_id   The trainer.
	 * @return string Plain text, unescaped.
	 */
	private function session_line_for( int $course_id, int $week, int $user_id ): string {
		$route = $this->session_routes[ $course_id ] ?? null;
		if ( null === $route || $week !== $route['week'] ) {
			return '';
		}
		return SessionAllocation::header_text( $route, $user_id );
	}

	/**
	 * Shared per-user eligibility gate for the weekly dispatch (R2-3).
	 *
	 * Applies the three guards that must hold for EVERY send, regardless of
	 * timeline type: per-user dedupe against the tracking table, prompt
	 * filtering to the user's week AND audience ('both' included), and an
	 * empty-skip. Returns the normalized course entry to enqueue, or null
	 * when the user must not receive an email for this course/week.
	 *
	 * @param array                           $entry    Phase-1 course entry (fixed: 'prompts'; rolling: 'all_prompts').
	 * @param int                             $week     The week to send this user (personal week for rolling students).
	 * @param string                          $audience 'student' or 'trainer'.
	 * @param int                             $uid      User id.
	 * @param array<string, array<int, bool>> $received "week:uid" => set of prompt IDs already received (batched per course/week, PERF-3).
	 * @param bool                            $notices_only A trainer the session routing leaves out: owed the week's notices only (D-24).
	 * @return array|null Normalized entry [course, timeline_id, week, prompts, notices_only, top_up] or null to skip.
	 */
	private function eligible_prompts_for( array $entry, int $week, string $audience, int $uid, array $received, bool $notices_only = false ): ?array {
		// Per-user, PER-PROMPT dedup (DB v6 content identity) — prevents duplicate
		// sends when the cron re-fires or a catch-up already delivered, while still
		// sending prompts ADDED to a week after its original dispatch (previously an
		// all-or-nothing week skip hid them forever). The received-map was batched
		// per (course, week) by the caller (PERF-3); this is an O(1) lookup.
		$got = $received[ $week . ':' . $uid ] ?? [];

		$pool = $entry['is_rolling'] ? $entry['all_prompts'] : $entry['prompts'];

		// Week + audience via the shared predicate (never re-derived here — the digest
		// reads the same pool with the same rule), then the not-yet-received filter.
		// Audience-gating is load-bearing: trainer prompts are promised to never reach
		// students ("Only visible to you").
		$prompts = array_values(
			array_filter(
				self::prompts_for_week_and_audience( $pool, $week, $audience ),
				static fn( $p ) => ! isset( $got[ (int) $p['id'] ] )
			)
		);
		if ( $notices_only ) {
			$prompts = self::notices_in( $prompts );
		}
		if ( empty( $prompts ) ) {
			return null;
		}

		// D-41: a top-up when the user already holds a prompt of this week for this audience.
		$top_up = false;
		foreach ( self::prompts_for_week_and_audience( $pool, $week, $audience ) as $p ) {
			if ( isset( $got[ (int) $p['id'] ] ) ) {
				$top_up = true;
				break;
			}
		}

		return [
			'course'       => $entry['course'],
			'timeline_id'  => $entry['timeline_id'],
			'week'         => $week,
			'prompts'      => $prompts,
			'notices_only' => $notices_only,
			'top_up'       => $top_up,
		];
	}

	/**
	 * Send a consolidated multi-course digest email to a single user.
	 *
	 * @param object $user     User object with ID, user_email, display_name.
	 * @param array  $entries  Array of course data entries.
	 * @param string $audience 'student' or 'trainer'.
	 * @return bool|null Send result, or null when there was nothing to send
	 *                   (no audience-visible prompts across the entries).
	 */
	private function send_consolidated_email( object $user, array $entries, string $audience ): ?bool {
		$email_sections = [];

		foreach ( $entries as $entry ) {
			$course  = $entry['course'];
			$week    = $entry['week'];
			$prompts = $entry['prompts'];

			// Filter prompts by audience.
			$audience_prompts = array_filter(
				$prompts,
				static function ( $prompt ) use ( $audience ) {
					return 'both' === $prompt['audience'] || $prompt['audience'] === $audience;
				}
			);

			if ( empty( $audience_prompts ) ) {
				continue;
			}

			// R-1 (re-gate #2): the consolidated email still reaches a real student, so its
			// per-course prompt sections must resolve every placeholder — route through the
			// canonical single source rather than a hand-rolled partial context.
			$context = PlaceholderHelper::build_context( $user, $course, $week );

			// D-24/D-26: a trainer's notices lead the course section, in one highlighted Notice block
			// above the session line; a notice-only section has no session line.
			list( $notice_block, $prompt_blocks ) = $this->prompt_sections( self::notices_first( $audience_prompts ), $context, EmailSectionRenderer::COURSE_SECTION_LESSONS_LEVEL, 'h3' );
			$session_line                         = 'trainer' === $audience && self::has_plan( $audience_prompts )
				? EmailSectionRenderer::session_line( $this->session_line_for( (int) $course->ID, (int) $week, (int) $user->ID ) )
				: '';

			// A student is linked to the student guidance page; a trainer to the Trainer Editor, when its
			// page is set and viewable (never to the student page: R3-08, R-23).
			$view_url         = 'student' === $audience
				? GuidanceLink::for_course_week( (int) $course->ID, (int) $week )
				: GuidanceLink::for_trainer_week( (int) $course->ID, (int) $week );
			$email_sections[] = EmailSectionRenderer::course_section(
				$course->post_title,
				$week,
				$prompt_blocks,
				$view_url,
				'student' === $audience ? '' : EmailSectionRenderer::trainer_link_label(),
				( ! empty( $entry['top_up'] ) ? EmailSectionRenderer::top_up_line( (int) $week ) : '' ) . $notice_block . $session_line
			);
		}

		if ( empty( $email_sections ) ) {
			return null;
		}

		$courses_count = count( $email_sections );

		// Use multi-course intro from settings.
		$custom_intro = get_option( 'dhcc_email_intro_multi', '' );
		$intro_text   = '' !== trim( wp_strip_all_tags( $custom_intro ) )
			? $custom_intro
			: CourseHelper::labels()['digest_intro'];
		$intro_text   = apply_filters( "dantian_course_cadence_{$audience}_email_intro_multi", $intro_text, null, null );

		$body_html = '';
		if ( '' !== trim( wp_strip_all_tags( $intro_text ) ) ) {
			$body_html .= wpautop( wp_kses_post( $intro_text ) );
		}
		$body_html .= implode( '<hr style="border:0;border-top:1px solid #E0E2EA;margin:30px 0;" />', $email_sections );

		$heading = CourseHelper::count_label( $courses_count, 'weekly_guidance_heading' );
		$heading = apply_filters( "dantian_course_cadence_{$audience}_email_heading_multi", $heading, $courses_count );

		$subject = sanitize_text_field(
			apply_filters( "dantian_course_cadence_{$audience}_email_subject_multi", $heading, $courses_count )
		);

		$body    = $this->render_branded_email(
			$heading,
			$body_html,
			[
				'greeting_name' => PlaceholderHelper::resolve_greeting_name( $user ),
				'student_name'  => (string) $user->display_name,
				'course_name'   => CourseHelper::labels()['multiple_items'],
				'week_number'   => '',
				'audience'      => $audience,
			]
		);
		$headers = [ 'Content-Type: text/html; charset=UTF-8' ];

		return $this->send_with_plaintext_fallback( $user->user_email, $subject, $body, $headers );
	}

	/**
	 * Apply the suppress_dispatch filter before sending a guidance email.
	 * Returns true when an external consumer (e.g. Training Hub digest) has
	 * claimed this dispatch and TLG should skip its own send.
	 *
	 * @param array{dispatch_type:string,student_id:int,course_id:int,week_start:string,week_end:string,audience:string} $context Dispatch context array.
	 */
	public function is_dispatch_suppressed( array $context ): bool {
		$suppress = (bool) apply_filters( 'dantian_course_cadence_suppress_dispatch', false, $context );
		if ( $suppress ) {
			do_action( 'dantian_course_cadence_dispatch_suppressed_by', 'unknown', $context );
			Logger::log_info(
				'dispatch suppressed by filter',
				[ 'context' => $context ]
			);
		}
		return $suppress;
	}

	/**
	 * Get guidance courses.
	 */
	private function get_guidance_courses(): array {
		$provider = Providers\LmsProviderRegistry::active();
		$courses  = [];
		// PERF-2026-03: build lightweight CourseRef objects from provider data
		// ( id + title ) instead of one get_post() per course — get_post() is wrong
		// under Native anyway (a class id is not a post id). The email pipeline
		// type-hints CourseRef, so the dispatch path is provider-agnostic.
		foreach ( $provider?->get_courses() ?? [] as $c ) {
			$courses[] = CourseRef::from_provider_row( $c );
		}
		return $courses;
	}

	/**
	 * Get users for course.
	 *
	 * Public so the dispatch preview builds the same recipient set the weekly loop does (RF-06).
	 *
	 * @param int    $course_id Course ID.
	 * @param string $audience Audience.
	 */
	public function get_users_for_course( int $course_id, string $audience ): array {
		$provider = Providers\LmsProviderRegistry::active();
		if ( null === $provider ) {
			return [];
		}

		if ( 'trainer' === $audience ) {
			$users = $provider->get_course_instructors( $course_id );
		} elseif ( 'student' === $audience ) {
			$students    = $provider->get_enrolled_students( $course_id );
			$instructors = $provider->get_course_instructors( $course_id );
			$candidates  = array_values( array_unique( array_filter( array_map( 'absint', array_diff( $students, $instructors ) ) ) ) );
			// One batch question for the whole roster, not one is_user_instructor_account() query per student.
			$accounts = array_flip( array_map( 'intval', $provider->get_instructor_account_ids( $candidates ) ) );
			$users    = array_values(
				array_filter(
					$candidates,
					static fn( int $id ) => ! isset( $accounts[ $id ] )
				)
			);
		} else {
			$users = [];
		}

		return array_unique( array_filter( array_map( 'absint', $users ) ) );
	}

	/**
	 * Who receives the STUDENT email for a course — the one definition the weekly dispatch and
	 * every "test email" surface share, so a test can never reach a mailbox the real send leaves
	 * alone (R3-07): enrolled, not a course instructor, not an instructor-class account, and not
	 * opted out of this course's email.
	 *
	 * @param int $course_id Course ID.
	 * @return int[] User IDs.
	 */
	public function get_student_recipients( int $course_id ): array {
		return $this->without_opted_out( $this->get_users_for_course( $course_id, 'student' ), $course_id );
	}

	/**
	 * How many students are enrolled in a course, and how many of them receive its student email
	 * (O1-WARN). Read-only and built on the same roster and opt-out filter as
	 * {@see self::get_student_recipients()}, so the count and the send cannot drift: "enrolled" is the
	 * recipient roster before the opt-out filter, "recipients" after it. It lets the Timelines &
	 * Prompts warning tell an empty class from one whose students have all opted out.
	 *
	 * @param int $course_id Course ID.
	 * @return array{enrolled: int, recipients: int}
	 */
	public function student_roster_counts( int $course_id ): array {
		$ids = $this->get_users_for_course( $course_id, 'student' );
		return [
			'enrolled'   => count( $ids ),
			'recipients' => count( $this->without_opted_out( $ids, $course_id ) ),
		];
	}

	/**
	 * Drop the students who opted out of this course's email.
	 *
	 * @param int[] $ids       Student user IDs.
	 * @param int   $course_id Course ID.
	 * @return int[] User IDs, re-indexed.
	 */
	private function without_opted_out( array $ids, int $course_id ): array {
		if ( ! empty( $ids ) ) {
			// Prime the user rows and usermeta once: the opt-out read goes through get_user_option(),
			// which builds a WP_User (get_userdata()) and reads meta, per student.
			cache_users( $ids );
		}
		return array_values(
			array_filter(
				$ids,
				static fn( int $user_id ) => ! EmailPrefsAjaxHandler::is_opted_out( $user_id, $course_id )
			)
		);
	}

	/**
	 * Send email using pre-loaded user object (optimized for batch operations).
	 *
	 * @since 1.0.0
	 *
	 * @param object    $user        User object from UserBatchLoader with ID, user_email, display_name.
	 * @param CourseRef $course      The course reference (provider-agnostic).
	 * @param int       $timeline_id The timeline ID.
	 * @param array     $prompts     Array of prompt data.
	 * @param int       $week        The week number.
	 * @param string    $audience    The audience type ('student' or 'trainer').
	 * @return bool Whether the email was actually sent — callers MUST gate their
	 *              record_sent call on this, or they erase the failure row written
	 *              below (the R-17 upsert converges failed → sent).
	 */
	private function send_guidance_email_batch( object $user, CourseRef $course, int $timeline_id, array $prompts, int $week, string $audience, bool $top_up = false ): bool {
		if ( empty( $prompts ) ) {
			return false;
		}

		// R-1 (re-gate #2): build the placeholder context from the canonical single source
		// (fills all 7 advertised placeholders) rather than a hand-rolled partial set — else
		// {last_name}/{instructor_name}/{current_date}, and {first_name} in the subject, reach
		// students as literal {braces}. greeting_name is the salutation concept, added alongside.
		$context = array_merge(
			PlaceholderHelper::build_context( $user, $course, $week ),
			[ 'greeting_name' => PlaceholderHelper::resolve_greeting_name( $user ) ]
		);

		// D-15: a session-linked trainer week opens with its session line; a notice-only email has none.
		$session_line = 'trainer' === $audience && self::has_plan( $prompts ) ? $this->session_line_for( (int) $course->ID, $week, (int) $user->ID ) : '';

		// D-41: a top-up opens with one line saying so, and gets its own default subject.
		$subject = $this->build_subject( $course, $week, $audience, $context, $top_up );
		$body    = $this->build_body( $prompts, $context, $course, $week, $audience, $top_up ? EmailSectionRenderer::top_up_line( $week ) : '', EmailSectionRenderer::session_line( $session_line ) );
		$headers = [ 'Content-Type: text/html; charset=UTF-8' ];

		$sent = $this->send_with_plaintext_fallback( $user->user_email, $subject, $body, $headers );

		// D7: Track send failures for later retry — one failed row per prompt the
		// email carried (DB v6), so the retry cron re-sends by content identity.
		if ( ! $sent ) {
			$this->email_tracking_service->record_failed_prompts(
				$course->ID,
				$timeline_id,
				$week,
				$user->ID,
				$prompts,
				self::failure_reason( 'wp_mail returned false' )
			);
		}

		// Note: Successful email tracking is handled by the caller (dispatch_weekly_emails)
		// to support both single-course and consolidated multi-course paths — gated on
		// the result returned here.
		return $sent;
	}

	/**
	 * Build subject.
	 *
	 * @param CourseRef $course Course.
	 * @param int       $week Week.
	 * @param string    $audience Audience.
	 * @param array     $context Context.
	 * @param bool      $top_up  D-41: the user already received part of this week. With no saved
	 *                           subject the default becomes "More guidance for {course_name}"; a saved
	 *                           subject is kept as it is.
	 */
	public function build_subject( CourseRef $course, int $week, string $audience, array $context = [], bool $top_up = false ): string {
		// One source for the subject default (the Settings field shows the same string): an
		// absent or blank saved subject falls back to SettingsService::default_email_subject().
		$custom_subject = (string) get_option( 'dhcc_email_subject', '' );
		if ( '' !== trim( $custom_subject ) ) {
			$default = $custom_subject;
		} elseif ( $top_up ) {
			/* translators: {course_name} is a placeholder: keep it as it is */
			$default = __( 'More guidance for {course_name}', 'dantian-course-cadence' );
		} else {
			$default = SettingsService::default_email_subject();
		}

		$subject = apply_filters( "dantian_course_cadence_{$audience}_email_subject", $default, $course, $week );

		// {course_name} always resolves to the course being sent, even when the caller passed
		// no placeholder context; a caller-supplied context still wins. A subject is a plain-text
		// header, so values are substituted WITHOUT HTML escaping (no "&#039;" / "&amp;" in the
		// inbox); sanitize_text_field() below strips tags and CR/LF for header safety.
		$subject = PlaceholderHelper::replace_placeholders_plain(
			$subject,
			array_merge( [ 'course_name' => $course->post_title ], $context )
		);

		return sanitize_text_field( $subject );
	}

	/**
	 * Build body.
	 *
	 * @param array     $prompts Prompts.
	 * @param array     $context Context.
	 * @param CourseRef $course Course.
	 * @param int       $week Week.
	 * @param string    $audience Audience.
	 * @param string    $notice_html Optional notice HTML placed at the top of the body, after any
	 *                               Email Template is applied so a template cannot drop it. The test
	 *                               email passes its banner; the weekly send passes its top-up line
	 *                               (D-41) when the user already holds part of the week; the retry leaves it ''.
	 * @param string    $session_html Optional session line (D-15), placed below the Notice block and
	 *                                above the plan (D-26); the weekly trainer send passes it.
	 */
	public function build_body( array $prompts, array $context, CourseRef $course, int $week, string $audience, string $notice_html = '', string $session_html = '' ): string {
		// D-24/D-26: a trainer's notices come first, together in one highlighted Notice block above
		// the session line and the plan. The body filter sees the plan only.
		$prompts                         = self::notices_first( $prompts );
		list( $notice_block, $sections ) = $this->prompt_sections( $prompts, $context, 2, 'h2' );

		$sections_html = implode( "\n\n<hr style=\"border:0;border-top:1px solid #E0E2EA;margin:30px 0;\" />\n\n", $sections );
		$sections_html = apply_filters( "dantian_course_cadence_{$audience}_email_body", $sections_html, $course, $week, $prompts );

		// The Notice block and the session line lead the plan, below the greeting and intro: an
		// Email Template gets them at its {prompts} anchor, so they never sit above "Hello {first_name}".
		// A template without the anchor keeps them at the top of the body, so it cannot drop them.
		$lead = $notice_block . $session_html;

		// R-1: a saved "Email Template" (Settings → Emails) owns the body content region,
		// with the {prompts} anchor expanded to the rendered sections. An empty template
		// falls back to the built-in intro + sections composition. When a template is
		// active it supplies its own greeting/heading, so the branded shell suppresses its
		// own below (payload greeting_name/heading = ''). Templates apply to the standard
		// single-course weekly email; the multi-course consolidated + admin digest paths
		// keep their built-in layouts ({course_name}/{week_number} are meaningless there).
		$custom_template = get_option( 'dhcc_email_template', '' );
		$use_template    = '' !== trim( wp_strip_all_tags( $custom_template ) );

		if ( $use_template ) {
			$tpl_context = array_merge(
				$context,
				[
					'first_name'  => $context['first_name'] ?? ( $context['greeting_name'] ?? '' ),
					'course_name' => $context['course_name'] ?? $course->post_title,
					'week_number' => $context['week_number'] ?? (string) $week,
				]
			);
			$lead_inside = '' !== $lead && false !== strpos( $custom_template, '{prompts}' );
			$body_html   = PlaceholderHelper::apply_template( $custom_template, ( $lead_inside ? $lead : '' ) . $sections_html, $tpl_context );
			$lead        = $lead_inside ? '' : $lead;
		} else {
			$body_html    = $lead . $sections_html;
			$lead         = '';
			$custom_intro = get_option( 'dhcc_email_intro', '' );
			$intro_text   = '' !== trim( wp_strip_all_tags( $custom_intro ) )
				? $custom_intro
				: __( 'Here is your guidance for this week.', 'dantian-course-cadence' );
			$intro_text   = apply_filters( "dantian_course_cadence_{$audience}_email_intro", $intro_text, $course, $week );
			if ( '' !== trim( wp_strip_all_tags( $intro_text ) ) ) {
				$body_html = wpautop( wp_kses_post( $intro_text ) ) . $body_html;
			}
		}

		// Top to bottom: the test banner, then the template/intro composition, whose plan the Notice
		// block and session line lead ($lead is left over only for a template without {prompts}).
		$body_html = $notice_html . $lead . $body_html;

		$heading = sprintf(
			/* translators: %1$s: week number, %2$s: course name */
			__( 'Week %1$s: %2$s', 'dantian-course-cadence' ),
			$week,
			$course->post_title
		);
		$heading = apply_filters( "dantian_course_cadence_{$audience}_email_heading", $heading, $course, $week );

		// Deep-link to the student guidance page if configured (A8) — a STUDENT page, so only the
		// student email carries it: an instructor is told it is a page for students (R3-08). A
		// trainer email links to the Trainer Editor instead when its page is set (R-23).
		$deep_link = 'student' === $audience
			? GuidanceLink::for_course_week( (int) $course->ID, (int) $week )
			: GuidanceLink::for_trainer_week( (int) $course->ID, (int) $week );
		if ( '' !== $deep_link ) {
			$body_html .= EmailSectionRenderer::view_online_link( $deep_link, 'student' === $audience ? '' : EmailSectionRenderer::trainer_link_label() );
		}

		// A saved template supplies its own greeting/heading, so the shell suppresses both.
		return $this->render_branded_email(
			$use_template ? '' : $heading,
			$body_html,
			array_merge(
				$context,
				[
					'greeting_name' => $use_template ? '' : ( $context['greeting_name'] ?? $context['student_name'] ?? __( 'there', 'dantian-course-cadence' ) ),
					'course_name'   => $course->post_title,
					'week_number'   => (string) $week,
					'audience'      => $audience,
				]
			)
		);
	}

	/**
	 * Wrap a body in the branded email shell (greeting, heading, preferences link, footer).
	 *
	 * The single assembly point for every student-facing email — the weekly send, the
	 * consolidated digest, catch-up, pending catch-up, retry and test sends — so none of them
	 * can ship a bare, un-branded fragment. Appends the D1 email-preferences link when it is
	 * enabled, fills the footer default, and renders through dantian_course_cadence_render_email.
	 *
	 * @param string               $heading   Email heading ('' suppresses it).
	 * @param string               $body_html Body HTML, escaped upstream.
	 * @param array<string,string> $context   Recipient/course context: `greeting_name` (salutation; '' suppresses it,
	 *                                        absent falls back to `student_name`, then "there"), `student_name`,
	 *                                        `course_name`, `week_number` (the {student}/{course}/{week} shell tokens),
	 *                                        `audience` ('trainer' swaps the student email-preferences link for one to
	 *                                        the page's trainer section, PRIV-L4; default 'student').
	 * @return string Complete HTML email.
	 */
	public function render_branded_email( string $heading, string $body_html, array $context ): string {
		// D1: Unsubscribe / manage email preferences link. R3-08: a trainer never gets the
		// student link (per-course opt-outs are a student's); since PRIV-L4 the same page holds
		// the trainer opt-out, so a trainer email links to that section instead.
		if ( 'trainer' === ( $context['audience'] ?? 'student' ) ) {
			$body_html = $this->maybe_append_trainer_prefs_link( $body_html );
		} else {
			$body_html = $this->maybe_append_unsubscribe_link( $body_html );
		}

		$site_name   = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$footer_html = get_option( 'dhcc_email_footer', '' );
		if ( '' === trim( wp_strip_all_tags( $footer_html ) ) ) {
			$footer_html = sprintf(
				/* translators: %s: site name */
				__( 'This email was sent automatically from %s.', 'dantian-course-cadence' ),
				$site_name
			);
		}

		require_once DHCC_PLUGIN_DIR . '/src/php/templates/email-template.php';

		$payload = [
			'greeting_name' => $context['greeting_name'] ?? $context['student_name'] ?? __( 'there', 'dantian-course-cadence' ),
			'heading'       => $heading,
			'body_html'     => $body_html,
			'footer_html'   => $footer_html,
			'replacements'  => [
				'{course}'  => esc_html( $context['course_name'] ?? '' ),
				'{student}' => esc_html( $context['student_name'] ?? '' ),
				'{week}'    => esc_html( $context['week_number'] ?? '' ),
			],
		];

		return dantian_course_cadence_render_email( $payload );
	}

	/**
	 * Send an HTML email with the plain-text alternative the weekly path ships.
	 *
	 * The public counterpart of the weekly sender: catch-up, retry and test sends go through
	 * it so every student-facing message carries an AltBody and the standard Content-Type.
	 *
	 * @param string $to      Recipient email.
	 * @param string $subject Email subject.
	 * @param string $body    HTML body (already wrapped by render_branded_email()).
	 * @return bool True when wp_mail accepted the message.
	 */
	public function send_html_email( string $to, string $subject, string $body ): bool {
		return $this->send_with_plaintext_fallback( $to, $subject, $body, [ 'Content-Type: text/html; charset=UTF-8' ] );
	}

	/**
	 * Why the last send failed: the mail system's own message, or the given note when it gave none.
	 * Recorded on the failed row, where the repository masks the recipient's name and addresses.
	 *
	 * @param string $otherwise Internal note naming the send path.
	 * @return string
	 */
	public static function failure_reason( string $otherwise ): string {
		return '' !== self::$last_mail_error ? self::$last_mail_error : $otherwise;
	}

	/**
	 * Send email with automatic plain-text fallback.
	 *
	 * Hooks into PHPMailer to set AltBody with a plain-text version
	 * of the HTML content, improving deliverability and accessibility.
	 *
	 * The single owner of subject normalisation (PHP-83): every sender (weekly, catch-up,
	 * retry, test, admin) ends here, so no caller can put markup or a line break in the
	 * Subject header. sanitize_text_field() is idempotent on an already clean subject.
	 *
	 * @param string $to      Recipient email.
	 * @param string $subject Email subject.
	 * @param string $body    HTML body.
	 * @param array  $headers Email headers.
	 * @return bool True on success, false on failure.
	 */
	private function send_with_plaintext_fallback( string $to, string $subject, string $body, array $headers ): bool {
		$plain_text = $this->html_to_plain_text( $body );

		$set_alt_body = static function ( $phpmailer ) use ( $plain_text ) {
			$phpmailer->AltBody = $plain_text; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's property name.
		};

		// M6: wp_mail() only answers false; why is in this action, fired before it returns.
		self::$last_mail_error = '';
		$keep_error            = static function ( $error ): void {
			self::$last_mail_error = is_wp_error( $error ) ? trim( $error->get_error_message() ) : '';
		};

		add_action( 'wp_mail_failed', $keep_error );
		add_action( 'phpmailer_init', $set_alt_body, 10, 1 );
		$result = wp_mail( $to, sanitize_text_field( $subject ), $body, $headers );
		remove_action( 'phpmailer_init', $set_alt_body, 10 );
		remove_action( 'wp_mail_failed', $keep_error );

		return $result;
	}

	/**
	 * Append the unsubscribe / email preferences link if enabled in settings.
	 *
	 * @param string $body_html The email body HTML so far.
	 * @return string Modified body HTML.
	 */
	private function maybe_append_unsubscribe_link( string $body_html ): string {
		if ( 'yes' !== get_option( 'dhcc_unsubscribe_enabled', 'yes' ) ) {
			return $body_html;
		}

		// PRIV-M1: the stored URL, else the published [dhcc_email_prefs] page — a default install
		// never opens Settings -> Emails, so an unset option must not drop the opt-out link.
		$prefs_url = EmailPrefsLink::url();
		if ( '' === $prefs_url ) {
			return $body_html;
		}

		$body_html .= sprintf(
			'<p style="margin-top:30px;font-size:13px;color:%1$s;"><a href="%2$s" style="color:%1$s;">%3$s</a></p>',
			esc_attr( self::MUTED_TEXT_COLOUR ),
			esc_url( $prefs_url ),
			esc_html__( 'Manage your email preferences', 'dantian-course-cadence' )
		);

		return $body_html;
	}

	/**
	 * Append the trainer email preferences link (PRIV-L4), when there is a page to link to.
	 *
	 * @param string $body_html The email body HTML so far.
	 * @return string Modified body HTML.
	 */
	private function maybe_append_trainer_prefs_link( string $body_html ): string {
		$prefs_url = EmailPrefsAjaxHandler::trainer_prefs_url();
		if ( '' === $prefs_url ) {
			return $body_html;
		}

		return $body_html . sprintf(
			'<p style="margin-top:30px;font-size:13px;color:%1$s;"><a href="%2$s" style="color:%1$s;">%3$s</a></p>',
			esc_attr( self::MUTED_TEXT_COLOUR ),
			esc_url( $prefs_url ),
			esc_html__( 'Manage your trainer email preferences', 'dantian-course-cadence' )
		);
	}

	/**
	 * Whether a dispatch run was a pure no-op: courses had content due, yet nothing was
	 * sent, nothing failed and nothing is held back — everything due had already been
	 * delivered (or opted out). A run that held everything back (empty $course_data or a
	 * non-empty held-back bucket) is NOT a no-op: that digest is intentional.
	 *
	 * @param array                             $course_data  Course data entries built during dispatch Phase 1.
	 * @param array<string, array<int, string>> $skipped      Reason => course labels for everything held back.
	 * @param int                               $sent_count   Guidance emails wp_mail accepted this dispatch.
	 * @param int                               $failed_count Guidance emails that failed this dispatch.
	 */
	private static function is_noop_dispatch( array $course_data, array $skipped, int $sent_count, int $failed_count ): bool {
		return ! empty( $course_data )
			&& 0 === $sent_count
			&& 0 === $failed_count
			&& 0 === self::held_count( $skipped );
	}

	/**
	 * How many courses a dispatch held back, as the admin digest reports them. A course with no
	 * active timeline is unconfigured, not held back, so it is left out. The no-op test and the
	 * digest both use this so the two cannot disagree.
	 *
	 * @param array<string, array<int, string>> $skipped Reason => course labels for everything not included.
	 */
	private static function held_count( array $skipped ): int {
		return array_sum( array_map( 'count', $skipped ) ) - count( $skipped['no_timeline'] ?? [] );
	}

	/**
	 * The digest's batch-cap line (PHP-2): shown only when the run took more than one pass or
	 * stopped at the cap, so an ordinary week reads exactly as before. It names the cap and the
	 * pass count; it never claims an exact number of recipients left, which is not known.
	 *
	 * @param array<string, int|bool> $run Batch-cap outcome of the run: 'cap', 'passes', 'stopped'.
	 */
	private static function batch_cap_html( array $run ): string {
		$cap     = (int) ( $run['cap'] ?? 0 );
		$passes  = (int) ( $run['passes'] ?? 1 );
		$stopped = ! empty( $run['stopped'] );
		if ( $cap < 1 || ( $passes < 2 && ! $stopped ) ) {
			return '';
		}

		if ( $stopped ) {
			$line = sprintf(
				/* translators: 1: batch cap (emails per pass), 2: number of passes the dispatch ran */
				_n(
					'The dispatch hit its batch cap (%1$s per pass) and stopped after %2$s pass, so the recipients still remaining were not attempted this week.',
					'The dispatch hit its batch cap (%1$s per pass) and stopped after %2$s passes, so the recipients still remaining were not attempted this week.',
					$passes,
					'dantian-course-cadence'
				),
				number_format_i18n( $cap ),
				number_format_i18n( $passes )
			);
		} else {
			$line = sprintf(
				/* translators: 1: batch cap (emails per pass), 2: number of passes the dispatch ran */
				_n(
					'The dispatch hit its batch cap (%1$s per pass) and finished in %2$s pass.',
					'The dispatch hit its batch cap (%1$s per pass) and finished in %2$s passes.',
					$passes,
					'dantian-course-cadence'
				),
				number_format_i18n( $cap ),
				number_format_i18n( $passes )
			);
		}

		return '<p>' . esc_html( $line ) . '</p>';
	}

	/**
	 * Send a consolidated trainer guidance digest to the configured admin email address.
	 *
	 * Collects the trainer-audience prompts each course is dispatching THIS week — the
	 * same week + audience selection the send path makes — and sends a single digest
	 * email so administration is aware of what trainers will be teaching that week.
	 * Gated by the `dhcc_admin_digest_enabled` setting (default: off).
	 *
	 * @param array                             $course_data  Array of course data entries built during dispatch Phase 1.
	 * @param array<string, array<int, string>> $skipped      Reason => course labels for everything held back.
	 * @param int                               $sent_count   Guidance emails wp_mail accepted this dispatch.
	 * @param int                               $failed_count Guidance emails that failed and are queued for retry.
	 * @param int[]                             $delivered_ids IDs of the courses that delivered at least one email this dispatch (read back from the delivery log).
	 * @param array<string, int|bool>           $run          Batch-cap outcome of the run (PHP-2): 'cap' per pass, 'passes' taken, and 'stopped' when the chain ended with recipients left.
	 */
	private function maybe_send_admin_trainer_digest( array $course_data, array $skipped = [], int $sent_count = 0, int $failed_count = 0, array $delivered_ids = [], array $run = [] ): void {
		$to_email = $this->admin_alert_recipient();
		if ( '' === $to_email ) {
			return;
		}

		$email_sections = [];

		foreach ( $course_data as $entry ) {
			// Only courses that actually delivered: the section is introduced as guidance "being sent".
			if ( ! in_array( (int) $entry['course']->ID, $delivered_ids, true ) ) {
				continue;
			}

			$course  = $entry['course'];
			$week    = $entry['week'];
			$prompts = $entry['is_rolling'] ? $entry['all_prompts'] : $entry['prompts'];

			// The SAME week + audience predicate the send path applies (PHP-A1). Audience
			// alone is not enough: a rolling course's pool is the whole timeline, so an
			// audience-only filter listed weeks 1…M under this week's heading. $entry['week']
			// is the timeline-age week trainers are dispatched (see Phase 1); for a fixed
			// timeline the pool is already that week, so the week test is a no-op.
			$trainer_prompts = self::prompts_for_week_and_audience( $prompts, (int) $entry['week'], 'trainer' );

			if ( empty( $trainer_prompts ) ) {
				continue;
			}

			// NOTE (R-1 re-gate #2): the admin/trainer digest has NO student recipient — it is
			// an awareness summary for the admin. `student_name` is a deliberate 'Trainer' label,
			// not a person, so this path intentionally does NOT route through build_context()
			// (which would blank the label). Per-user placeholders are meaningless here.
			$context = [
				'student_name' => __( 'Trainer', 'dantian-course-cadence' ),
				'course_name'  => $course->post_title,
				'week_number'  => (string) $week,
			];

			// D-24: the digest shows the week as the trainers see it, the Notice block first.
			list( $notice_block, $prompt_blocks ) = $this->prompt_sections( self::notices_first( $trainer_prompts ), $context, EmailSectionRenderer::COURSE_SECTION_LESSONS_LEVEL, 'h3' );
			if ( '' !== $notice_block ) {
				array_unshift( $prompt_blocks, $notice_block );
			}

			// D-04/D-14: who the trainer guidance went to, and any plan that arrives after its session.
			$route   = $this->session_routes[ (int) $course->ID ] ?? null;
			$routing = null !== $route && (int) $week === $route['week']
				? EmailSectionRenderer::routing_note( SessionAllocation::admin_lines( $route, count( $entry['trainer_ids'] ), false ) )
				: '';

			$email_sections[] = EmailSectionRenderer::course_section( $course->post_title, $week, $prompt_blocks, '', '', $routing );
		}

		$courses_sent  = count( $delivered_ids );
		$courses_count = count( $email_sections );
		$site_name     = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$held          = self::held_count( $skipped );
		$totals        = ( new PendingCatchupService() )->get_pending_totals();

		// ── This week at a glance ──.
		// Courses held back never enter $course_data (they `continue` in Phase 1), so the rest of
		// it are courses that reached the send and had nothing new for anyone.
		$up_to_date = max( 0, count( $course_data ) - $courses_sent );
		$summary    = self::digest_summary_html( $courses_sent, $sent_count, $failed_count, $held, CourseHelper::labels()['noun'] ?? 'course', $up_to_date ) . self::batch_cap_html( $run ) . self::skipped_breakdown_html( $skipped, 'h2' );

		$body_html  = $summary;
		$body_html .= self::behind_totals_html( $totals, 'h2' );
		// D-35s: prompts moved into a week already sent, waiting for Send now on the Overview.
		require_once DHCC_PLUGIN_DIR . '/src/php/services/SendNowPanel.php';
		$body_html .= SendNowPanel::digest_html( 'h2' );
		// S2 (D-18): linked prompts whose session moved or is gone.
		require_once DHCC_PLUGIN_DIR . '/src/php/services/SessionFlagPanel.php';
		$body_html .= SessionFlagPanel::digest_html( 'h2' );

		if ( ! empty( $email_sections ) ) {
			$body_html .= wpautop(
				wp_kses_post(
					sprintf(
						/* translators: %s: site name */
						__( 'Below is a summary of all trainer guidance being sent out this week from %s. This digest is for your awareness only.', 'dantian-course-cadence' ),
						$site_name
					)
				)
			);
			$body_html .= implode( '<hr style="border:0;border-top:1px solid #E0E2EA;margin:30px 0;" />', $email_sections );
		}

		$heading = self::digest_heading( $courses_sent, $failed_count );

		$subject = sprintf(
			/* translators: 1: digest heading, 2: courses held back, 3: students behind */
			__( '%1$s — %2$d held, %3$d behind', 'dantian-course-cadence' ),
			$heading,
			$held,
			(int) $totals['total_students']
		);
		// Argument 2 stays $courses_count — the 2026-09-21 changelog promised consumers it
		// would not change. The subject itself names $courses_sent, so the real counts
		// arrive additively as argument 3 rather than by re-pointing an existing one.
		$counts  = [
			'courses_sent'                 => $courses_sent,
			'courses_with_trainer_prompts' => $courses_count,
			'sent'                         => $sent_count,
			'failed'                       => $failed_count,
			'held'                         => $held,
			'behind'                       => (int) $totals['total_students'],
		];
		$subject = sanitize_text_field(
			apply_filters( 'dantian_course_cadence_admin_digest_email_subject', $subject, $courses_count, $counts )
		);

		// B2: suppress_dispatch filter for admin digest.
		$now_date = substr( current_time( 'mysql' ), 0, 10 );
		$wstart   = ( new \DateTime( $now_date ) )->modify( 'monday this week' );
		if ( $this->is_dispatch_suppressed(
			[
				'dispatch_type' => 'admin_digest',
				'student_id'    => 0,
				'course_id'     => 0,
				'week_start'    => $wstart->format( 'Y-m-d' ),
				'week_end'      => ( clone $wstart )->modify( '+6 days' )->format( 'Y-m-d' ),
				'audience'      => 'admin',
			]
		) ) {
			return;
		}

		$sent = $this->send_admin_email( $subject, $heading, $body_html );

		Logger::log_info(
			'maybe_send_admin_trainer_digest completed',
			[
				'recipient_hash' => substr( md5( $to_email ), 0, 8 ),
				'courses_count'  => $courses_count,
				'courses_sent'   => $courses_sent,
				'held'           => $held,
				'behind'         => (int) $totals['total_students'],
				'sent'           => $sent,
			]
		);
	}

	/**
	 * The admin alert / digest recipient, or '' when the digest switch is off or the
	 * address is invalid. One switch and one address for the digest, the pre-dispatch
	 * preview and the watchdog.
	 *
	 * @return string Email address or ''.
	 */
	public function admin_alert_recipient(): string {
		if ( 'yes' !== get_option( 'dhcc_admin_digest_enabled', 'no' ) ) {
			return '';
		}

		$to_email = sanitize_email( get_option( 'dhcc_admin_digest_email', '' ) );
		if ( '' === $to_email ) {
			$to_email = sanitize_email( get_option( 'admin_email', '' ) );
		}

		if ( ! is_email( $to_email ) ) {
			Logger::log_warning( 'admin alert — no valid recipient email configured; skipping' );
			return '';
		}

		return $to_email;
	}

	/**
	 * Send one admin-facing email through the provider chrome with the plain-text fallback.
	 *
	 * @param string $subject   Subject (filtered by the caller; normalised by the shared sender).
	 * @param string $heading   Email heading.
	 * @param string $body_html Body HTML, escaped upstream.
	 * @return bool Whether wp_mail reported success.
	 */
	public function send_admin_email( string $subject, string $heading, string $body_html ): bool {
		$to_email = $this->admin_alert_recipient();
		if ( '' === $to_email ) {
			return false;
		}

		$site_name   = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$footer_html = get_option( 'dhcc_email_footer', '' );
		if ( '' === trim( wp_strip_all_tags( $footer_html ) ) ) {
			$footer_html = sprintf(
				/* translators: %s: site name */
				__( 'This email was sent automatically from %s.', 'dantian-course-cadence' ),
				$site_name
			);
		}

		require_once DHCC_PLUGIN_DIR . '/src/php/templates/email-template.php';

		$payload = [
			'greeting_name' => __( 'Administrator', 'dantian-course-cadence' ),
			'heading'       => $heading,
			'body_html'     => $body_html,
			'footer_html'   => $footer_html,
			'replacements'  => [
				'{course}'  => esc_html( CourseHelper::labels()['multiple_items'] ),
				'{student}' => esc_html__( 'Administrator', 'dantian-course-cadence' ),
				'{week}'    => '',
			],
		];

		$body    = dantian_course_cadence_render_email( $payload );
		$headers = [ 'Content-Type: text/html; charset=UTF-8' ];

		return $this->send_with_plaintext_fallback( $to_email, $subject, $body, $headers );
	}

	/**
	 * "This week at a glance" line for the admin digest — real outcomes, never attempts.
	 *
	 * Four genuinely different weeks, because the admin acts differently on each: a week
	 * that sent with failures (the retry cron owns those), a clean week, a week where every
	 * active course was deliberately held (the per-reason breakdown follows this line), and
	 * a week where no course had an active timeline at all. The last must NOT claim anything
	 * was held back — there is no breakdown under it to explain the claim. "Every" is only
	 * said when nothing else was due: if some courses were held back and the rest were simply
	 * up to date, the line says so (R-27).
	 *
	 * @param int    $courses_sent Courses that dispatched this week.
	 * @param int    $sent_count   Guidance emails wp_mail accepted.
	 * @param int    $failed_count Guidance emails that failed and are queued for retry.
	 * @param int    $held         Courses held back for a stated reason.
	 * @param string $noun         Untranslated `noun` label key ('class' | 'course'; unknown is 'course').
	 * @param int    $up_to_date   Courses that reached the send and had nothing new (not held, not sent).
	 * @return string Escaped paragraph of HTML.
	 */
	public static function digest_summary_html( int $courses_sent, int $sent_count, int $failed_count, int $held, string $noun = 'course', int $up_to_date = 0 ): string {
		$is_class = 'class' === $noun;
		if ( $courses_sent > 0 ) {
			// PHP-81: every count takes its own plural form; the outer sentence composes them
			// so translators can still reorder. The class/course phrase stays whole per noun.
			$emails = sprintf(
				/* translators: %d: number of guidance emails sent */
				_n( '%d guidance email', '%d guidance emails', $sent_count, 'dantian-course-cadence' ),
				$sent_count
			);
			$where = $is_class
				? sprintf(
					/* translators: %d: number of classes */
					_n( '%d class', '%d classes', $courses_sent, 'dantian-course-cadence' ),
					$courses_sent
				)
				: sprintf(
					/* translators: %d: number of courses */
					_n( '%d course', '%d courses', $courses_sent, 'dantian-course-cadence' ),
					$courses_sent
				);

			if ( $failed_count > 0 ) {
				$failed = sprintf(
					/* translators: %d: number of guidance emails that failed to send */
					_n( '%d failed', '%d failed', $failed_count, 'dantian-course-cadence' ),
					$failed_count
				);
				$line = sprintf(
					/* translators: 1: the guidance email count phrase, 2: the failed count phrase, 3: the course or class count phrase */
					__( 'This week\'s dispatch sent %1$s and %2$s (queued for retry) across %3$s.', 'dantian-course-cadence' ),
					$emails,
					$failed,
					$where
				);
			} else {
				$line = sprintf(
					/* translators: 1: the guidance email count phrase, 2: the course or class count phrase */
					__( 'This week\'s dispatch sent %1$s across %2$s.', 'dantian-course-cadence' ),
					$emails,
					$where
				);
			}
		} elseif ( $failed_count > 0 ) {
			// RF-02: nothing was delivered but sends failed. These courses reached the send, so they
			// are NOT "already up to date" — name the failures before any held/up-to-date branch.
			$line = sprintf(
				/* translators: %s: the failed guidance email count phrase, e.g. "4 guidance emails" */
				__( 'This week\'s dispatch delivered nothing — %s failed (queued for retry).', 'dantian-course-cadence' ),
				sprintf(
					/* translators: %d: number of guidance emails */
					_n( '%d guidance email', '%d guidance emails', $failed_count, 'dantian-course-cadence' ),
					$failed_count
				)
			);

			if ( $held > 0 ) {
				$held_phrase = $is_class
					? sprintf(
						/* translators: %d: number of classes held back */
						_n( '%d class', '%d classes', $held, 'dantian-course-cadence' ),
						$held
					)
					: sprintf(
						/* translators: %d: number of courses held back */
						_n( '%d course', '%d courses', $held, 'dantian-course-cadence' ),
						$held
					);
				$line .= ' ' . sprintf(
					/* translators: %s: the held-back class or course count phrase, e.g. "2 classes" */
					__( '%s held back (reasons below).', 'dantian-course-cadence' ),
					$held_phrase
				);
			}
		} elseif ( $held > 0 && $up_to_date > 0 ) {
			$held_phrase = $is_class
				? sprintf(
					/* translators: %d: number of classes held back */
					_n( '%d class', '%d classes', $held, 'dantian-course-cadence' ),
					$held
				)
				: sprintf(
					/* translators: %d: number of courses held back */
					_n( '%d course', '%d courses', $held, 'dantian-course-cadence' ),
					$held
				);
			$line = sprintf(
				/* translators: %s: the held-back class or course count phrase, e.g. "2 classes" */
				__( 'This week\'s dispatch sent nothing new — %s held back (reasons below); the rest were already up to date.', 'dantian-course-cadence' ),
				$held_phrase
			);
		} elseif ( $held > 0 ) {
			$line = $is_class
				? __( 'This week\'s dispatch sent nothing — every active class was held back. The reasons are listed below.', 'dantian-course-cadence' )
				: __( 'This week\'s dispatch sent nothing — every active course was held back. The reasons are listed below.', 'dantian-course-cadence' );
		} else {
			$line = $is_class
				? __( 'This week\'s dispatch sent nothing — no class has an active timeline this week, so nothing was due.', 'dantian-course-cadence' )
				: __( 'This week\'s dispatch sent nothing — no course has an active timeline this week, so nothing was due.', 'dantian-course-cadence' );
		}

		return '<p>' . esc_html( $line ) . '</p>';
	}

	/**
	 * The admin digest's heading (the subject composes it).
	 *
	 * RF-02: a run that delivered nothing but had failures says so, rather than "no new guidance".
	 *
	 * @param int $courses_sent  Courses that delivered at least one email this run.
	 * @param int $failed_count  Guidance emails that failed and are queued for retry.
	 * @return string Plain-text heading.
	 */
	public static function digest_heading( int $courses_sent, int $failed_count ): string {
		if ( $courses_sent > 0 ) {
			return CourseHelper::count_label( $courses_sent, 'digest_heading' );
		}

		if ( $failed_count > 0 ) {
			return sprintf(
				/* translators: %d: number of guidance emails that failed to send */
				_n( 'Weekly cadence: %d guidance email failed — queued for retry', 'Weekly cadence: %d guidance emails failed — queued for retry', $failed_count, 'dantian-course-cadence' ),
				$failed_count
			);
		}

		return __( 'Weekly cadence: no new guidance sent on this run', 'dantian-course-cadence' );
	}

	/**
	 * "Not sent this week" breakdown for the digest — one list per reason, empty reasons omitted.
	 *
	 * @param array<string, array<int, string>> $skipped     Reason => course labels.
	 * @param string                            $heading_tag Callout heading element; 'h2' when the callouts sit directly under the shell's h1.
	 * @return string HTML ('' when nothing was held back).
	 */
	public static function skipped_breakdown_html( array $skipped, string $heading_tag = 'h3' ): string {
		$labels = [
			'break'       => __( 'Held for a scheduled break', 'dantian-course-cadence' ),
			'no_prompts'  => __( 'No content authored for their week', 'dantian-course-cadence' ),
			'not_started' => __( 'Timeline not started yet', 'dantian-course-cadence' ),
			'paused'      => __( 'Email dispatch paused', 'dantian-course-cadence' ),
		];
		$html   = '';
		foreach ( $labels as $key => $label ) {
			$rows = $skipped[ $key ] ?? [];
			if ( empty( $rows ) ) {
				continue;
			}
			$items = '';
			foreach ( $rows as $row ) {
				$items .= '<li>' . esc_html( (string) $row ) . '</li>';
			}
			/* translators: 1: label, 2: count */
			$html .= EmailSectionRenderer::callout_block( sprintf( __( '%1$s (%2$d)', 'dantian-course-cadence' ), $label, count( $rows ) ), '<ul>' . $items . '</ul>', $heading_tag );
		}
		return $html;
	}

	/**
	 * "Students behind" block from PendingCatchupService::get_pending_totals() (due-week aware).
	 *
	 * @param array{total_students:int, courses:array<int, array{course_name:string, total_students:int, weeks:array<int,int>}>} $totals      Totals.
	 * @param string                                                                                                             $heading_tag Callout heading element; 'h2' when the block sits directly under the shell's h1.
	 * @return string HTML.
	 */
	public static function behind_totals_html( array $totals, string $heading_tag = 'h3' ): string {
		$total = (int) ( $totals['total_students'] ?? 0 );
		if ( $total < 1 ) {
			return EmailSectionRenderer::callout_block(
				__( 'Students behind on guidance', 'dantian-course-cadence' ),
				'<p>' . esc_html__( 'Nobody is behind — every enrolled student has received everything a dispatch has sent.', 'dantian-course-cadence' ) . '</p>',
				$heading_tag
			);
		}
		$items = '';
		foreach ( $totals['courses'] ?? [] as $course ) {
			$course_weeks = array_map( 'intval', (array) $course['weeks'] );
			$items       .= '<li>' . esc_html(
				sprintf(
					/* translators: 1: course name, 2: number of students, 3: comma-separated week numbers */
					_n(
						'%1$s — %2$d behind on week %3$s',
						'%1$s — %2$d behind on weeks %3$s',
						count( $course_weeks ),
						'dantian-course-cadence'
					),
					(string) $course['course_name'],
					(int) $course['total_students'],
					implode( ', ', $course_weeks )
				)
			) . '</li>';
		}
		$link = '<p><a href="' . esc_url( admin_url( 'admin.php?page=dantian-course-cadence' ) ) . '">' . esc_html__( 'Review and send catch-ups on the Overview', 'dantian-course-cadence' ) . '</a></p>';
		return EmailSectionRenderer::callout_block(
			sprintf(
				/* translators: %d: number of students */
				_n( '%d student behind on guidance', '%d students behind on guidance', $total, 'dantian-course-cadence' ),
				$total
			),
			'<ul>' . $items . '</ul>' . $link,
			$heading_tag
		);
	}

	/**
	 * Convert HTML email body to readable plain text.
	 *
	 * @param string $html HTML content.
	 * @return string Plain-text version.
	 */
	private function html_to_plain_text( string $html ): string {
		// Preserve links as "text (url)" format.
		$text = preg_replace( '/<a\s[^>]*href=["\']([^"\']+)["\'][^>]*>([^<]+)<\/a>/i', '$2 ($1)', $html );

		// Convert headings to uppercase with newlines.
		$text = preg_replace( '/<h[1-6][^>]*>(.*?)<\/h[1-6]>/i', "\n\n" . '$1' . "\n", $text );

		// Convert paragraphs and line breaks.
		$text = preg_replace( '/<br\s*\/?>/i', "\n", $text );
		$text = preg_replace( '/<\/p>/i', "\n\n", $text );

		// Convert list items.
		$text = preg_replace( '/<li[^>]*>/i', '  - ', $text );

		// Convert horizontal rules.
		$text = preg_replace( '/<hr[^>]*>/i', "\n" . str_repeat( '-', 40 ) . "\n", $text );

		// Strip remaining HTML tags.
		$text = wp_strip_all_tags( $text );

		// Decode HTML entities.
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );

		// Collapse excessive whitespace.
		$text = preg_replace( '/[ \t]+/', ' ', $text );
		$text = preg_replace( '/\n{3,}/', "\n\n", $text );

		return trim( $text );
	}
}
