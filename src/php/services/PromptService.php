<?php
/**
 * Business logic for prompts, including placeholder rendering and audience helpers.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/repositories/PromptRepository.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/CacheService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/LessonDurationService.php';

/**
 * Prompt service.
 *
 * @param ?CacheService $cache Cache.
 */
final class PromptService {
	/**
	 * Highest week number a prompt route accepts: ten years of weekly slots. A sanity cap, not the
	 * timeline length (weeks are stable slots that may outrun a fixed timeline, and rolling timelines
	 * are open-ended); it keeps a value inside the signed `smallint(5)` `week_number` column.
	 *
	 * @var int
	 */
	public const MAX_WEEK_NUMBER = 520;

	/**
	 * Repository.
	 *
	 * @var PromptRepository
	 */
	private PromptRepository $repository;
	/**
	 * Cache.
	 *
	 * @var CacheService
	 */
	private CacheService $cache;

	/**
	 * Initialize prompt service dependencies.
	 *
	 * @param CacheService|null $cache Optional cache service.
	 */
	public function __construct( ?CacheService $cache = null ) {
		$this->repository = new PromptRepository();
		$this->cache      = $cache ?? new CacheService();
	}

	/**
	 * Create a prompt record and invalidate related cache.
	 *
	 * @param array $data Prompt data payload.
	 * @return int Created prompt ID, or 0 on failure.
	 */
	public function create_prompt( array $data ): int {
		$prompt_id = $this->repository->create_prompt( $data );

		// Invalidate cache after successful creation.
		if ( $prompt_id > 0 && isset( $data['timeline_id'] ) ) {
			$this->invalidate_prompt_caches( (int) $data['timeline_id'] );
		}

		if ( $prompt_id > 0 ) {
			$this->log_audit(
				'created',
				$prompt_id,
				[
					'timeline_id' => (int) ( $data['timeline_id'] ?? 0 ),
					'week_number' => (int) ( $data['week_number'] ?? 0 ),
				]
			);
		}

		return $prompt_id;
	}

	/**
	 * Update a prompt record and invalidate related cache.
	 *
	 * @param int    $prompt_id    Prompt ID.
	 * @param array  $data         Prompt update data.
	 * @param string $audit_action Audit action to log for the write ('updated' for an ordinary edit;
	 *                             a restore passes 'version_restored' so it is not logged as a plain update).
	 * @param array  $audit_meta   Extra audit metadata, merged over the default timeline/week keys.
	 * @return bool True on success, false otherwise.
	 */
	public function update_prompt( int $prompt_id, array $data, string $audit_action = 'updated', array $audit_meta = [] ): bool {
		$result = $this->repository->update_prompt( $prompt_id, $data );

		// Invalidate cache after successful update.
		if ( $result ) {
			// First try to use data passed in (for updates, timeline_id might be in $data).
			if ( isset( $data['timeline_id'] ) ) {
				$this->invalidate_prompt_caches( (int) $data['timeline_id'] );
			} else {
				// Fall back to fetching the prompt if the timeline is not in data.
				$prompt = $this->repository->get_prompt_by_id( $prompt_id );
				if ( $prompt ) {
					$this->invalidate_prompt_caches( (int) $prompt['timeline_id'] );
				}
			}

			$this->log_audit(
				$audit_action,
				$prompt_id,
				array_merge(
					[
						'timeline_id' => (int) ( $data['timeline_id'] ?? 0 ),
						'week_number' => (int) ( $data['week_number'] ?? 0 ),
					],
					$audit_meta
				)
			);
		}

		return $result;
	}

	/**
	 * Invalidate every prompt object cache for a timeline.
	 *
	 * The single place a prompt write invalidates the prompt caches: the per-week/per-audience
	 * and the all-prompts caches (PERF-009), which share one per-timeline version in
	 * CacheService, so one bump orphans every week of the timeline. Every write path
	 * that changes a prompt row (this service's create/update/delete/insert_week/move_prompt
	 * AND PromptEditService::apply_edit(),
	 * which writes through the repository directly) calls this so a persistent object
	 * cache can never keep serving superseded wording to the dispatch, catch-ups,
	 * retries or the student/trainer pages.
	 *
	 * @since 1.0.0
	 * @param int $timeline_id Timeline ID.
	 * @return void
	 */
	public function invalidate_prompt_caches( int $timeline_id ): void {
		$this->cache->invalidate_timeline_prompts( $timeline_id );
	}

	/**
	 * Retrieve prompts for a specific timeline week and audience.
	 *
	 * @param int         $timeline_id Timeline ID.
	 * @param int         $week        Week number.
	 * @param string|null $audience    Optional audience filter.
	 * @return array List of prompt rows.
	 */
	public function get_prompts_for_timeline_week( int $timeline_id, int $week, ?string $audience = null ): array {
		// Use caching for prompt lookups.
		return $this->cache->get_timeline_prompts(
			$timeline_id,
			$week,
			$audience,
			fn() => $this->repository->get_for_week( $timeline_id, $week, $audience )
		);
	}

	/**
	 * Keep only the prompts whose own audience is exactly $audience (PHP-100).
	 *
	 * The audience reads (get_prompts_for_timeline_week(), get_prompts_for_timeline_weeks())
	 * return `audience = X OR audience = 'both'`. A section that must hold strictly one
	 * audience, such as a trainer-only section rendered beside the student section that
	 * already shows the 'both' prompts, narrows the rows here so they are not rendered twice.
	 *
	 * @param array  $prompts  Prompt rows.
	 * @param string $audience Audience to keep ('student', 'trainer' or 'both').
	 * @return array Re-indexed prompt rows whose audience equals $audience.
	 */
	public static function only_audience( array $prompts, string $audience ): array {
		return array_values(
			array_filter(
				$prompts,
				static fn( $prompt ): bool => $audience === ( $prompt['audience'] ?? '' )
			)
		);
	}

	/**
	 * Retrieve all prompts for a timeline with caching.
	 *
	 * PERF-009: Cache layer added to avoid re-fetching the full prompt set on
	 * every catch-up email send (EnrollmentService calls this per enrollment
	 * event). Cached in CacheService under the timeline's prompt-cache version, so
	 * every write path's invalidate_prompt_caches() orphans it with the per-week caches.
	 *
	 * @param int $timeline_id Timeline ID.
	 * @return array List of prompt rows.
	 */
	public function get_all_prompts_for_timeline( int $timeline_id ): array {
		return $this->cache->get_all_timeline_prompts(
			$timeline_id,
			fn() => $this->repository->get_by_timeline( $timeline_id )
		);
	}

	/**
	 * Get maximum configured week number for a timeline.
	 *
	 * @param int $timeline_id Timeline ID.
	 * @return int Maximum week number.
	 */
	public function get_max_week_number( int $timeline_id ): int {
		return $this->repository->get_max_week_number( $timeline_id );
	}

	/**
	 * Batch variant of get_max_week_number — max week per timeline in one query (PERF-H).
	 *
	 * @param int[] $timeline_ids Timeline IDs.
	 * @return array<int,int> Map of timeline_id => max week number.
	 */
	public function get_max_week_numbers_for_timelines( array $timeline_ids ): array {
		return $this->repository->get_max_week_numbers_for_timelines( $timeline_ids );
	}

	/**
	 * Batch-load prompts for many timeline/week/audience combinations (PHP-3).
	 *
	 * @param array<int, array{timeline_id:int, week:int, audience?:string}> $timeline_week_pairs Combinations.
	 * @return array<string, array> Map of "{timeline_id}_{week_number}_{audience}" => prompt rows.
	 */
	public function get_prompts_for_timeline_weeks( array $timeline_week_pairs ): array {
		return $this->repository->get_prompts_for_timeline_weeks( $timeline_week_pairs );
	}

	/**
	 * Get a single prompt by ID.
	 *
	 * @param int $prompt_id Prompt ID.
	 * @return array|null Prompt data or null if not found.
	 */
	public function get_prompt_by_id( int $prompt_id ): ?array {
		return $this->repository->get_prompt_by_id( $prompt_id );
	}

	/**
	 * Batch-load prompts by ID (v6 retry path — content re-resolved by identity).
	 *
	 * @param int[] $prompt_ids Prompt IDs.
	 * @return array Prompt rows.
	 */
	public function get_prompts_by_ids( array $prompt_ids ): array {
		return $this->repository->get_prompts_by_ids( $prompt_ids );
	}

	/**
	 * Delete a prompt and invalidate related cache.
	 *
	 * @param int $prompt_id Prompt ID.
	 * @return bool True on success, false otherwise.
	 */
	public function delete_prompt( int $prompt_id ): bool {
		// Get prompt before deletion to invalidate cache.
		$prompt = $this->repository->get_prompt_by_id( $prompt_id );

		// The prompt is an aggregate root for its version history and pending trainer
		// suggestions: they go with it, atomically. Delivery records are kept.
		require_once DHCC_PLUGIN_DIR . '/src/php/repositories/PromptEditRepository.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/repositories/PromptVersionRepository.php';
		$edits    = new PromptEditRepository();
		$versions = new PromptVersionRepository();

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control for the atomic aggregate delete.
		$wpdb->query( 'START TRANSACTION' );

		$deleted_edits = $edits->delete_by_prompt_ids( [ $prompt_id ] );
		$deleted_vers  = $versions->delete_by_prompt_ids( [ $prompt_id ] );
		$result        = false !== $deleted_edits && false !== $deleted_vers
			&& $this->repository->delete_prompt( $prompt_id );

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

		// D-35s: a deleted prompt leaves the Send now list.
		require_once DHCC_PLUGIN_DIR . '/src/php/services/SendNowService.php';
		SendNowService::forget( $prompt_id );
		// S2: and its drift check, if it was linked.
		require_once DHCC_PLUGIN_DIR . '/src/php/services/SessionDriftService.php';
		SessionDriftService::forget( $prompt_id );
		SessionDriftService::links_changed();

		// Invalidate cache after successful deletion.
		if ( $prompt ) {
			$this->invalidate_prompt_caches( (int) $prompt['timeline_id'] );

			$this->log_audit(
				'deleted',
				$prompt_id,
				[
					'timeline_id' => (int) ( $prompt['timeline_id'] ?? 0 ),
					'week_number' => (int) ( $prompt['week_number'] ?? 0 ),
				]
			);
		}

		return true;
	}

	/**
	 * Insert an empty week at a position, shifting every later week up by one
	 * (DB v6 — the operation the prompt_id re-key exists to make safe).
	 *
	 * Atomic: the prompt shift and the LOCKSTEP legacy delivery-row shift
	 * (EmailTrackingRepository::shift_legacy_week_rows — pre-v6 rows vouch for
	 * position, so they must follow their content) commit or roll back together.
	 * Prompt-keyed delivery rows are untouched: their week_number is
	 * position-at-send-time history and their dedupe runs on prompt_id.
	 *
	 * The new week N is created EMPTY — the trainer then adds its prompt(s) via
	 * the normal create path; catch-up picks the new content up automatically
	 * (a new prompt has no delivery rows, so every eligible student shows it
	 * as pending).
	 *
	 * @param int $timeline_id Timeline ID.
	 * @param int $position    Week number the new empty week takes (1..max_week+1).
	 * @return array{shifted:int, max_week:int}|null Result, or null on failure/invalid position.
	 */
	public function insert_week( int $timeline_id, int $position ): ?array {
		$max_week = $this->repository->get_max_week_number( $timeline_id );
		if ( $position < 1 || $position > $max_week + 1 ) {
			return null;
		}

		require_once DHCC_PLUGIN_DIR . '/src/php/repositories/EmailTrackingRepository.php';
		$tracking = new EmailTrackingRepository();

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control for the atomic two-table shift.
		$wpdb->query( 'START TRANSACTION' );

		$shifted = $this->repository->shift_weeks_up( $timeline_id, $position );
		$legacy  = $tracking->shift_legacy_week_rows( $timeline_id, $position );

		if ( false === $shifted || false === $legacy ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
			$wpdb->query( 'ROLLBACK' );
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
		$wpdb->query( 'COMMIT' );

		// Whole-timeline invalidation: every week at/after $position moved.
		$this->invalidate_prompt_caches( $timeline_id );

		require_once DHCC_PLUGIN_DIR . '/src/php/services/AuditService.php';
		( new AuditService() )->log(
			'dhcc_week_inserted',
			'timeline',
			$timeline_id,
			[
				'position'            => $position,
				'prompts_shifted'     => (int) $shifted,
				'legacy_rows_shifted' => (int) $legacy,
			],
			get_current_user_id()
		);

		return [
			'shifted'  => (int) $shifted,
			'max_week' => $max_week + 1,
		];
	}

	/**
	 * Decide whether ONE prompt may move week, and by which mechanism.
	 *
	 * The rule (Jason-approved 2026-07-21, extended 2026-07-22) turns on
	 * DELIVERY-ROW SHAPE, not on "has it been sent" — under the DB v6
	 * content-identity model a sent prompt carries its history with it, because
	 * dedupe runs on prompt_id. The returned `mode` names how the move handles
	 * the pre-v6 legacy (prompt_id IS NULL, position-keyed) rows:
	 *
	 *   - 'none'           no legacy rows → plain move (every cloned/unsent cadence)
	 *   - 'lockstep_all'   legacy rows + this prompt is ALONE in its week → all
	 *                      legacy rows follow it wholesale
	 *   - 'audience_split' legacy rows + the week is exactly one 'student' + one
	 *                      'trainer' prompt → each legacy row belongs to exactly
	 *                      one prompt (by the recipient's role: instructors got the
	 *                      trainer email, everyone else the student email — the two
	 *                      sets are disjoint by dispatch's own definition), so only
	 *                      the moving prompt's audience rows follow
	 *   - 'ambiguous'      legacy rows + a shared week that does NOT partition (a
	 *                      'both' prompt reaches everyone, or two same-audience
	 *                      prompts) → REFUSED; a row vouches for more than one
	 *                      prompt and cannot be split
	 *
	 * `mode` is decided from the week's prompt audiences alone (no LMS query) so
	 * the modal stays cheap; the per-row role resolution happens only inside an
	 * actual 'audience_split' move.
	 *
	 * @since 1.0.0
	 * @param int $prompt_id Prompt ID.
	 * 1.1.0 (D-31) adds what the "Send it again" choice needs: `resendable_count` (the deliveries
	 * a re-send would mark, see EmailTrackingRepository::count_resendable_for_prompt()) and
	 * `due_week` (the fixed timeline's last dispatched week; null on a rolling timeline, where
	 * no re-send is offered).
	 *
	 * @return array{can_move:bool, mode:string, reason:string, audience:string, sent_count:int, resendable_count:int, due_week:int|null, legacy_rows:int, week_number:int, max_week:int}|null
	 *         Preflight verdict, or null when the prompt does not exist.
	 */
	public function get_move_preflight( int $prompt_id ): ?array {
		$prompt = $this->get_prompt_by_id( $prompt_id );
		if ( ! $prompt ) {
			return null;
		}

		require_once DHCC_PLUGIN_DIR . '/src/php/repositories/EmailTrackingRepository.php';
		$tracking = new EmailTrackingRepository();

		$timeline_id = (int) $prompt['timeline_id'];
		$week_number = (int) $prompt['week_number'];
		$audience    = (string) $prompt['audience'];

		$legacy_rows     = $tracking->count_legacy_rows_for_week( $timeline_id, $week_number );
		$sent_count      = $tracking->count_sent_for_prompt( $prompt_id );
		$prompts_in_week = $this->repository->count_prompts_in_week( $timeline_id, $week_number );

		$reason = '';
		if ( 0 === $legacy_rows ) {
			$mode = 'none';
		} elseif ( $prompts_in_week <= 1 ) {
			$mode = 'lockstep_all';
		} else {
			// Shared legacy week: movable only if the audiences partition cleanly
			// (one student + one trainer, no 'both') AND this prompt carries one of
			// those partitioning audiences.
			$week_audiences = $this->repository->get_week_audiences( $timeline_id, $week_number );
			if ( $this->legacy_week_partitions_cleanly( $week_audiences ) && in_array( $audience, [ 'student', 'trainer' ], true ) ) {
				$mode = 'audience_split';
			} else {
				$mode   = 'ambiguous';
				$reason = 'legacy_rows_ambiguous';
			}
		}

		return [
			'can_move'         => 'ambiguous' !== $mode,
			'mode'             => $mode,
			'reason'           => $reason,
			'audience'         => $audience,
			'sent_count'       => $sent_count,
			'resendable_count' => $tracking->count_resendable_for_prompt( $prompt_id ),
			'due_week'         => $this->fixed_due_week( $timeline_id ),
			'legacy_rows'      => $legacy_rows,
			'week_number'      => $week_number,
			'max_week'         => $this->repository->get_max_week_number( $timeline_id ),
		];
	}

	/**
	 * A fixed timeline's last dispatched week as at now.
	 *
	 * The later of the scheduled due week (TimelineService::calculate_due_week()) and the week the
	 * last completed dispatch sent (DispatchAlertService::last_completed()): a manual run before
	 * the slot sends the calendar week at run time, so that week has gone out although the
	 * schedule says it is still to come. While a run is under way
	 * (EmailService::dispatch_in_progress(): a pass running, or a capped run waiting for its next
	 * pass) the calendar week is being sent, so it counts as gone out too. Neither run counts for
	 * a timeline on a break that day: the dispatch skips it, and its week goes out after the break.
	 *
	 * @param int $timeline_id Timeline ID.
	 * @return int|null The week (0 = nothing sent yet), or null for a rolling or missing timeline,
	 *                  where each student has their own week.
	 */
	private function fixed_due_week( int $timeline_id ): ?int {
		require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/services/DispatchAlertService.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/services/EmailService.php';
		$timelines = new TimelineService();
		$timeline  = $timelines->get_timeline_by_id( $timeline_id );
		if ( ! is_array( $timeline ) || TimelineService::is_rolling( $timeline ) ) {
			return null;
		}
		$due       = $timelines->calculate_due_week( $timeline, current_time( 'mysql' ) );
		$completed = DispatchAlertService::last_completed();
		$ran_at    = $completed > 0 ? (string) wp_date( 'Y-m-d H:i:s', $completed ) : '';
		if ( '' !== $ran_at && null === TimelineService::break_at( $timeline, $ran_at ) ) { // A run before the timeline started gives week 0.
			$due = max( $due, $timelines->calculate_week_number( $timeline, $ran_at ) );
		}
		if ( EmailService::dispatch_in_progress() && null === TimelineService::break_at( $timeline, current_time( 'mysql' ) ) ) {
			$due = max( $due, $timelines->calculate_week_number( $timeline, current_time( 'mysql' ) ) );
		}
		return $due;
	}

	/**
	 * Whether a week of a fixed timeline has gone out, as the timeline stands now. The one question
	 * that puts a moved prompt on the Send now list and that Send now asks again before it sends.
	 *
	 * @param int $timeline_id Timeline ID.
	 * @param int $week        Week number.
	 * @return bool False for a rolling or missing timeline.
	 */
	public function week_has_gone_out( int $timeline_id, int $week ): bool {
		$due_week = $this->fixed_due_week( $timeline_id );
		return null !== $due_week && $week <= $due_week;
	}

	/**
	 * Why a "Send it again" move from $from_week to $target_week is refused, if it is (1.1.0).
	 *
	 * A re-send is the next dispatch of a later week sending the prompt again (D-31), so it is
	 * offered only where that dispatch is still to come: a later week (resend_not_later) of a
	 * fixed timeline (resend_rolling: on a rolling timeline students already past the week would
	 * lose their claim and never be sent it) that has not gone out yet (resend_target_dispatched:
	 * that is the manual Send now, D-35s). Rows from before the tracking upgrade cannot be tied
	 * to this prompt (resend_legacy_rows, D-32).
	 *
	 * @param array $preflight   get_move_preflight() for the prompt.
	 * @param int   $from_week   The week it is in.
	 * @param int   $target_week The week it moves to.
	 * @return string|null The refusal code, or null when a re-send is allowed.
	 */
	public function resend_refusal( array $preflight, int $from_week, int $target_week ): ?string {
		if ( $target_week <= $from_week ) {
			return 'resend_not_later';
		}
		if ( (int) $preflight['legacy_rows'] > 0 ) {
			return 'resend_legacy_rows';
		}
		if ( null === $preflight['due_week'] ) {
			return 'resend_rolling';
		}
		if ( $target_week <= (int) $preflight['due_week'] ) {
			return 'resend_target_dispatched';
		}
		return null;
	}

	/**
	 * Do a shared legacy week's prompt audiences partition its recipients so that
	 * each pre-v6 legacy row belongs to exactly one prompt?
	 *
	 * True iff there is no 'both' prompt (a 'both' reaches every recipient, so its
	 * rows overlap the others') and neither 'student' nor 'trainer' appears more
	 * than once (two same-audience prompts share the same recipients). For a
	 * shared (≥2 prompt) week that resolves to exactly {one student, one trainer}.
	 *
	 * @since 1.0.0
	 * @param string[] $audiences Audience of each prompt in the week.
	 * @return bool
	 */
	private function legacy_week_partitions_cleanly( array $audiences ): bool {
		$student = 0;
		$trainer = 0;
		foreach ( $audiences as $a ) {
			if ( 'student' === $a ) {
				++$student;
			} elseif ( 'trainer' === $a ) {
				++$trainer;
			} else {
				// 'both' (reaches everyone) or an unknown audience — not splittable.
				return false;
			}
		}
		return $student <= 1 && $trainer <= 1;
	}

	/**
	 * Resolve the trainer (instructor) user IDs for a course via the active LMS
	 * provider — the role oracle for an audience-split move.
	 *
	 * Returns null (not []) when no provider is active, so the caller can refuse
	 * to guess: a legacy row's audience cannot be resolved without the provider,
	 * and mis-attributing it would re-send or wrongly suppress content. An empty
	 * array is a valid answer (a course with no instructors sent no trainer email,
	 * so every legacy row is a student's).
	 *
	 * @since 1.0.0
	 * @param int $course_id Course ID.
	 * @return int[]|null Trainer user IDs, or null when unresolvable.
	 */
	private function get_course_trainer_ids( int $course_id ): ?array {
		if ( $course_id < 1 ) {
			return null;
		}
		$provider = Providers\LmsProviderRegistry::active();
		if ( null === $provider ) {
			return null;
		}
		return array_values( array_unique( array_filter( array_map( 'intval', (array) $provider->get_course_instructors( $course_id ) ) ) ) );
	}

	/**
	 * Move ONE prompt to a different week — the sanctioned alternative to the
	 * week_number 422 on plain PUT.
	 *
	 * Explicit, atomic and audited, mirroring insert_week(): the caller states
	 * the week it believes the prompt is at ($expected_week), so a stale edit
	 * modal cannot silently renumber content that moved underneath it. No shift
	 * is performed — post-v6 a gap and a shared week are both legal.
	 *
	 * Atomic: the prompt's week and any LOCKSTEP legacy delivery rows commit or
	 * roll back together, for the same reason insert_week() pairs its two writes
	 * (legacy rows vouch for position, so they must follow their content).
	 *
	 * @since 1.0.0
	 * For a shared {student, trainer} legacy week the move is audience-aware: only
	 * the moving prompt's audience rows follow it (see get_move_preflight()).
	 *
	 * @param int   $prompt_id     Prompt ID.
	 * @param int   $target_week   Destination week (>= 1).
	 * @param int   $expected_week Week the caller believes the prompt is at (concurrency check).
	 * @param bool  $resend        1.1.0 (D-31): send it again in the later week to the people who
	 *                             already had it — its deliveries become superseded in the same
	 *                             transaction. The caller has checked the user may ask for this.
	 * @param array $also_write    1.1.0: other prompt columns to write in the same transaction (a
	 *                             session link, SessionLinkService::link()), so the move, the link and
	 *                             the re-send commit or roll back together.
	 * @return array{moved:bool, from_week:int, to_week:int, mode:string, legacy_rows_moved:int, sent_count:int, resent_count:int, target_dispatched:bool}|string
	 *         Result array on success, or an error code string on refusal
	 *         (prompt_not_found | week_changed | no_change | invalid_target_week |
	 *         legacy_rows_ambiguous | role_resolution_unavailable | move_failed |
	 *         or a resend_refusal() code).
	 */
	public function move_prompt( int $prompt_id, int $target_week, int $expected_week, bool $resend = false, array $also_write = [] ) {
		if ( $target_week < 1 ) {
			return 'invalid_target_week';
		}

		$preflight = $this->get_move_preflight( $prompt_id );
		if ( null === $preflight ) {
			return 'prompt_not_found';
		}

		$from_week = $preflight['week_number'];

		// Optimistic concurrency: refuse if the prompt moved since the caller read it.
		if ( $from_week !== $expected_week ) {
			return 'week_changed';
		}

		if ( $from_week === $target_week ) {
			return 'no_change';
		}

		if ( ! $preflight['can_move'] ) {
			return $preflight['reason'];
		}

		// D-31/D-32: a re-send only where a later dispatch will send it, for rows tied to this prompt.
		$refusal = $resend ? $this->resend_refusal( $preflight, $from_week, $target_week ) : null;
		if ( null !== $refusal ) {
			return $refusal;
		}

		$prompt      = $this->get_prompt_by_id( $prompt_id );
		$timeline_id = (int) $prompt['timeline_id'];

		require_once DHCC_PLUGIN_DIR . '/src/php/repositories/EmailTrackingRepository.php';
		$tracking = new EmailTrackingRepository();

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control for the atomic two-table move.
		$wpdb->query( 'START TRANSACTION' );

		// First write in the transaction: conditional on the week the caller read, so a
		// concurrent mover that committed since the preflight matches no row (its row
		// lock serialises us behind it) and we refuse rather than overwrite it or move
		// the legacy rows from a stale from_week.
		if ( ! $this->repository->set_week_number( $prompt_id, $from_week, $target_week ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
			$wpdb->query( 'ROLLBACK' );
			// Zero rows matched = lost the race (or the prompt is gone); anything else is a write error.
			$now = $this->get_prompt_by_id( $prompt_id );
			return ( null === $now || (int) $now['week_number'] !== $from_week ) ? 'week_changed' : 'move_failed';
		}

		// Move the legacy (position-keyed) delivery rows that belong to this
		// prompt, per the preflight mode. lockstep_all: the prompt is alone in its
		// week, so every legacy row is its own — move them all. audience_split: the
		// week is {student, trainer}, so move only the rows of THIS prompt's
		// audience (instructors = trainer rows, everyone else = student rows) and
		// leave the sibling's.
		$legacy_moved = 0;
		if ( $preflight['legacy_rows'] > 0 ) {
			if ( 'audience_split' === $preflight['mode'] ) {
				require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
				$timeline  = ( new TimelineService() )->get_timeline_by_id( $timeline_id );
				$course_id = (int) ( $timeline['course_id'] ?? 0 );
				$trainers  = $this->get_course_trainer_ids( $course_id );

				if ( null === $trainers ) {
					// No active provider → cannot attribute rows to a role without
					// guessing. Refuse rather than risk a re-send / wrong-suppress.
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
					$wpdb->query( 'ROLLBACK' );
					return 'role_resolution_unavailable';
				}

				$legacy_users = $tracking->get_legacy_user_ids( $timeline_id, $from_week );
				$move_users   = 'trainer' === $preflight['audience']
					? array_values( array_intersect( $legacy_users, $trainers ) )
					: array_values( array_diff( $legacy_users, $trainers ) );

				$legacy_moved = $tracking->move_legacy_rows_for_users( $timeline_id, $from_week, $target_week, $move_users );
			} else {
				$legacy_moved = $tracking->move_legacy_rows_for_week( $timeline_id, $from_week, $target_week );
			}

			if ( false === $legacy_moved ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
				$wpdb->query( 'ROLLBACK' );
				return 'move_failed';
			}
		}

		if ( [] !== $also_write && ! $this->repository->update_prompt( $prompt_id, $also_write ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
			$wpdb->query( 'ROLLBACK' );
			return 'move_failed';
		}

		$resent = 0;
		if ( $resend ) {
			$resent = $tracking->supersede_prompt_deliveries( $prompt_id, $target_week );
			if ( false === $resent ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
				$wpdb->query( 'ROLLBACK' );
				return 'move_failed';
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
		$wpdb->query( 'COMMIT' );

		// The source and destination week caches are now stale; one bump covers both.
		$this->invalidate_prompt_caches( $timeline_id );

		require_once DHCC_PLUGIN_DIR . '/src/php/services/AuditService.php';
		( new AuditService() )->log(
			'dhcc_prompt_moved',
			'prompt',
			$prompt_id,
			[
				'timeline_id'       => $timeline_id,
				'from_week'         => $from_week,
				'to_week'           => $target_week,
				'mode'              => $preflight['mode'],
				'legacy_rows_moved' => (int) $legacy_moved,
				'sent_count'        => $preflight['sent_count'],
				'resent_count'      => $resent,
			],
			get_current_user_id()
		);

		// D-34: on a fixed timeline, a week already dispatched gets no automatic send. D-35s: it goes
		// on the Send now list instead; any other move takes it off.
		$dispatched = $this->week_has_gone_out( $timeline_id, $target_week );
		require_once DHCC_PLUGIN_DIR . '/src/php/services/SendNowService.php';
		if ( $dispatched ) {
			SendNowService::record( $prompt_id, $timeline_id, $target_week );
		} else {
			SendNowService::forget( $prompt_id );
		}

		// D-28: a linked prompt moved by hand keeps its link; the move is the admin's choice, so the
		// drift check re-reads its session and keeps (or clears) the flag rather than raising one.
		// It reads the row once and does nothing for a prompt that is not linked.
		try {
			require_once DHCC_PLUGIN_DIR . '/src/php/services/SessionDriftService.php';
			( new SessionDriftService() )->after_manual_move( $prompt_id );
		} catch ( \Throwable $e ) {
			// The move has committed; the daily pass re-checks the link (D-02′).
			unset( $e );
		}

		return [
			'moved'             => true,
			'from_week'         => $from_week,
			'to_week'           => $target_week,
			'mode'              => $preflight['mode'],
			'legacy_rows_moved' => (int) $legacy_moved,
			'sent_count'        => $preflight['sent_count'],
			'resent_count'      => $resent,
			'target_dispatched' => $dispatched,
		];
	}

	/**
	 * Record an audit-log entry for a prompt write. Shared by create/update/delete
	 * so every prompt mutation through this service is logged (R-9: previously only
	 * the suggestion/approval workflow wrote audit rows).
	 *
	 * @param string $action    'created' | 'updated' | 'deleted'.
	 * @param int    $prompt_id Prompt ID.
	 * @param array  $metadata  Extra context (timeline_id, week_number).
	 */
	private function log_audit( string $action, int $prompt_id, array $metadata = [] ): void {
		require_once DHCC_PLUGIN_DIR . '/src/php/services/AuditService.php';
		( new AuditService() )->log( $action, 'prompt', $prompt_id, $metadata, get_current_user_id() );
	}

	/**
	 * Render prompt body with placeholder substitution.
	 *
	 * Output contract: the author body is narrowed to the prompt allow-list
	 * (PromptContent) after placeholder substitution, and only then is the trusted,
	 * pre-escaped linked-lessons markup appended. The result is safe to print as is.
	 * Sanitising here also narrows a legacy row stored before every writer used the
	 * allow-list.
	 *
	 * @param array $prompt         Prompt row.
	 * @param array $context        Placeholder context.
	 * @param int   $lessons_level  Heading level (2-6) of the "Related Lessons" heading. The caller
	 *                              passes the level one below the nearest heading above the prompt in
	 *                              its own outline, so the heading never skips a level.
	 * @return string Rendered body HTML.
	 */
	public function render_prompt_body( array $prompt, array $context = [], int $lessons_level = 4 ): string {
		$body     = (string) ( $prompt['body'] ?? '' );
		$rendered = PromptContent::sanitize_body( PlaceholderHelper::replace_placeholders( $body, $context ) );

		return $rendered . $this->render_linked_lessons( $prompt, $lessons_level );
	}

	/**
	 * Decode a prompt's stored linked-lesson ids.
	 *
	 * @param array $prompt Prompt row from DB.
	 * @return int[] Positive post ids in stored order (may repeat); empty when none are linked.
	 */
	private function linked_lesson_ids( array $prompt ): array {
		$raw = $prompt['linked_lessons'] ?? '';
		$ids = is_string( $raw ) ? json_decode( $raw, true ) : $raw;

		if ( empty( $ids ) || ! is_array( $ids ) ) {
			return [];
		}

		return array_values( array_filter( array_map( 'absint', $ids ) ) );
	}

	/**
	 * Prime the post cache for every lesson linked from a list of prompts, in one query.
	 *
	 * Called before rendering a list so each prompt's lesson reads are cache hits.
	 *
	 * @since 1.0.0
	 *
	 * @param array[] $prompts Prompt rows.
	 */
	public function prime_linked_lessons( array $prompts ): void {
		$ids = [];
		foreach ( $prompts as $prompt ) {
			if ( is_array( $prompt ) ) {
				$ids = array_merge( $ids, $this->linked_lesson_ids( $prompt ) );
			}
		}

		if ( $ids ) {
			// With the meta cache: each lesson's length is read too (D-29, LessonDurationService).
			_prime_post_caches( array_values( array_unique( $ids ) ), false, true );
		}
	}

	/**
	 * Build HTML block for linked lessons attached to a prompt.
	 *
	 * @since 1.0.0
	 *
	 * @param array $prompt Prompt row from DB.
	 * @param int   $level  Heading level (2-6) of the "Related Lessons" heading; clamped to that range.
	 * @return string HTML string (empty when no lessons linked).
	 */
	private function render_linked_lessons( array $prompt, int $level = 4 ): string {
		$ids = $this->linked_lesson_ids( $prompt );

		if ( empty( $ids ) ) {
			return '';
		}

		$items = [];

		// Read every uncached lesson in one query so get_post() below is a cache hit rather than
		// one SELECT per lesson.
		// The meta cache too: D-29 reads each lesson's length (LessonDurationService).
		_prime_post_caches( $ids, false, true );

		foreach ( $ids as $lesson_id ) {
			$post = get_post( $lesson_id );
			if ( ! $post || 'publish' !== $post->post_status ) {
				continue;
			}

			$title   = esc_html( $post->post_title );
			$url     = esc_url( get_permalink( $post ) );
			$minutes = LessonDurationService::of( (int) $post->ID )['minutes'];
			$length  = null === $minutes ? '' : ' <span class="dcc-lesson-length">(' . esc_html( LessonDurationService::format( $minutes ) ) . ')</span>';

			$items[] = '<li><a href="' . $url . '">' . $title . '</a>' . $length . '</li>';
		}

		if ( empty( $items ) ) {
			return '';
		}

		$heading = esc_html__( 'Related Lessons', 'dantian-course-cadence' );
		$tag     = 'h' . max( 2, min( 6, $level ) );

		return "\n" . '<div class="dcc-linked-lessons">'
			. '<' . $tag . '>' . $heading . '</' . $tag . '>'
			. '<ul>' . implode( '', $items ) . '</ul>'
			. '</div>';
	}

	/**
	 * Render prompt subject with placeholder substitution.
	 *
	 * Built as plain text (values are not HTML-escaped); callers escape once at output.
	 *
	 * @param array $prompt  Prompt row.
	 * @param array $context Placeholder context.
	 * @return string Sanitized plain-text rendered subject.
	 */
	public function render_prompt_subject( array $prompt, array $context = [] ): string {
		$subject  = $prompt['subject'] ?? '';
		$replaced = PlaceholderHelper::replace_placeholders_plain( $subject, $context );
		return sanitize_text_field( $replaced );
	}

	/**
	 * Parse prompt attachments from storage format.
	 *
	 * @param array $prompt Prompt row.
	 * @return array Attachment list.
	 */
	public function get_attachments( array $prompt ): array {
		$attachments = $prompt['attachments'] ?? '[]';

		// If already an array, return it.
		if ( is_array( $attachments ) ) {
			return $attachments;
		}

		// If it's a string, try to decode it.
		if ( is_string( $attachments ) ) {
			$decoded = json_decode( $attachments, true );
			return is_array( $decoded ) ? $decoded : [];
		}

		return [];
	}
}
