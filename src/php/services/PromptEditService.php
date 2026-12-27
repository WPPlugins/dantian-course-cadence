<?php
/**
 * Manages trainer edit suggestions and audit logging.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/repositories/PromptEditRepository.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/DateHelper.php';
require_once DHCC_PLUGIN_DIR . '/src/php/repositories/TimelineRepository.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/EmailTrackingService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PendingCatchupService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/AjaxSecurity.php';

/**
 * Prompt edit service.
 *
 * @param ?PromptEditRepository $repository Repository.
 */
final class PromptEditService {
	/**
	 * Repository for edit operations
	 *
	 * @var PromptEditRepository
	 */
	private PromptEditRepository $repository;

	/**
	 * Constructor with dependency injection
	 *
	 * @param PromptEditRepository|null $repository Optional repository instance.
	 */
	public function __construct( ?PromptEditRepository $repository = null ) {
		$this->repository = $repository ?? new PromptEditRepository();
	}

	/**
	 * Pure FIXED-timeline week-lock rule: which kind of lock a week is under.
	 *
	 * A week is locked once its emails have gone out (the content has already been
	 * delivered) or once it is before the current week. Sent takes precedence so the
	 * kind names the stronger cause. This is the one place the rule lives: lock_reason_for()
	 * words it for trainers, and the admin workspace words it for administrators from the
	 * kind. Callers that hold a timeline use lock_kind_for_timeline(), which adds the
	 * Rolling exemption; do not call this directly for a timeline that may be Rolling.
	 *
	 * @param int  $week         Week number of the prompt.
	 * @param int  $current_week Current week of the timeline (floored at 1).
	 * @param bool $emails_sent  Whether emails have been sent for that week.
	 * @return string 'delivered', 'past', or '' when the week is editable.
	 */
	public static function lock_kind_for( int $week, int $current_week, bool $emails_sent ): string {
		if ( $emails_sent ) {
			return 'delivered';
		}

		return $week < $current_week ? 'past' : '';
	}

	/**
	 * Pure FIXED-timeline week-lock predicate: why a week's guidance can no longer be edited.
	 *
	 * The trainer-facing wording of lock_kind_for(). This is the Fixed-timeline rule and its
	 * wording; callers that hold a timeline use lock_reason_for_timeline(), which adds the
	 * Rolling exemption — do not call this directly for a timeline that may be Rolling.
	 *
	 * @param int  $week         Week number of the prompt.
	 * @param int  $current_week Current week of the timeline (floored at 1).
	 * @param bool $emails_sent  Whether emails have been sent for that week.
	 * @return string Translated lock reason, or '' when the week is editable.
	 */
	public static function lock_reason_for( int $week, int $current_week, bool $emails_sent ): string {
		$kind = self::lock_kind_for( $week, $current_week, $emails_sent );

		if ( 'delivered' === $kind ) {
			/* translators: %d: week number. */
			return sprintf( __( 'Week %d has already been delivered, so its guidance can\'t be edited.', 'dantian-course-cadence' ), $week );
		}

		if ( 'past' === $kind ) {
			return __( 'Past weeks can\'t be edited.', 'dantian-course-cadence' );
		}

		return '';
	}

	/**
	 * Timeline-aware week-lock predicate — the single rule the trainer renderer (UI) and
	 * the server-side suggest/approve guards both call, so the control and the enforcement
	 * can never disagree.
	 *
	 * Rolling timelines are never locked: every week keeps being sent to each new enrolee as
	 * they reach it, so "past" or "already sent" describes the calendar, not any one
	 * student's position, and an approved edit applies to students who have not reached the
	 * week yet (version history keeps what earlier students received). Fixed timelines keep
	 * the D-4 lock via lock_reason_for().
	 *
	 * @param array $timeline     Timeline row.
	 * @param int   $week         Week number of the prompt.
	 * @param int   $current_week Current week of the timeline (floored at 1).
	 * @param bool  $emails_sent  Whether emails have been sent for that week.
	 * @return string Translated lock reason, or '' when the week is editable.
	 */
	public static function lock_reason_for_timeline( array $timeline, int $week, int $current_week, bool $emails_sent ): string {
		if ( TimelineService::is_rolling( $timeline ) ) {
			return '';
		}

		return self::lock_reason_for( $week, self::furthest_week( $timeline, $current_week ), $emails_sent );
	}

	/**
	 * The furthest week the class has reached: a short break must not unlock a past week.
	 *
	 * @param array $timeline     Timeline row.
	 * @param int   $current_week Current week of the timeline (floored at 1).
	 * @return int Week number.
	 */
	private static function furthest_week( array $timeline, int $current_week ): int {
		static $service = null;
		$service      ??= new TimelineService(); // Called once per week in a list.
		return max( $current_week, $service->furthest_week( $timeline, current_time( 'Y-m-d' ) ) );
	}

	/**
	 * The kind of lock lock_reason_for_timeline() words, with the same Rolling exemption.
	 *
	 * @param array $timeline     Timeline row.
	 * @param int   $week         Week number of the prompt.
	 * @param int   $current_week Current week of the timeline (floored at 1).
	 * @param bool  $emails_sent  Whether emails have been sent for that week.
	 * @return string 'delivered', 'past', or '' when the week is editable.
	 */
	public static function lock_kind_for_timeline( array $timeline, int $week, int $current_week, bool $emails_sent ): string {
		if ( TimelineService::is_rolling( $timeline ) ) {
			return '';
		}

		return self::lock_kind_for( $week, self::furthest_week( $timeline, $current_week ), $emails_sent );
	}

	/**
	 * Why a prompt's week is locked against trainer edits (server-side enforcement).
	 *
	 * Resolves the prompt and its timeline; a Rolling timeline is never locked. Otherwise
	 * resolves the timeline's current week (floored at 1) and whether the week's emails
	 * have been sent, then applies lock_reason_for_timeline(). An unknown prompt or
	 * timeline is not a lock — those cases keep their existing handling.
	 *
	 * @param int $prompt_id Prompt ID.
	 * @return string Translated lock reason, or '' when the week is editable.
	 */
	public function get_week_lock_reason( int $prompt_id ): string {
		$prompt   = $this->repository->get_prompt_for_edit( $prompt_id );
		$timeline = $prompt ? $this->timeline_of_prompt( $prompt ) : null;

		return $this->week_lock_reason_for_rows( $prompt, $timeline );
	}

	/**
	 * The week-lock rule of get_week_lock_reason(), for a caller that already holds the rows.
	 *
	 * An unknown prompt or timeline is not a lock: those cases keep their existing handling.
	 *
	 * @param array|null $prompt   Prompt row, or null when it does not exist.
	 * @param array|null $timeline The prompt's timeline row, or null when it does not exist.
	 * @return string Translated lock reason, or '' when the week is editable.
	 */
	private function week_lock_reason_for_rows( ?array $prompt, ?array $timeline ): string {
		if ( ! $prompt || ! $timeline ) {
			return '';
		}

		return $this->get_timeline_week_lock_reason( $timeline, (int) ( $prompt['week_number'] ?? 0 ) );
	}

	/**
	 * The timeline row a prompt belongs to.
	 *
	 * @param array $prompt Prompt row.
	 * @return array|null Timeline row, or null when it does not exist.
	 */
	private function timeline_of_prompt( array $prompt ): ?array {
		return ( new TimelineRepository() )->get_by_id( (int) ( $prompt['timeline_id'] ?? 0 ) );
	}

	/**
	 * Why a week of a timeline is locked against trainer changes (server-side enforcement).
	 *
	 * The week-position form of get_week_lock_reason(), for a write that names a week rather
	 * than a prompt: moving a prompt INTO a week, or inserting a week that shifts later ones.
	 * A Rolling timeline is never locked. Otherwise resolves the timeline's current week
	 * (floored at 1) and whether the week's emails have been sent, then applies
	 * lock_reason_for_timeline().
	 *
	 * @param array $timeline Timeline row.
	 * @param int   $week     Week number.
	 * @return string Translated lock reason, or '' when the week is editable.
	 */
	public function get_timeline_week_lock_reason( array $timeline, int $week ): string {
		// Rolling weeks are never locked — skip the week/sent lookups entirely.
		if ( TimelineService::is_rolling( $timeline ) ) {
			return '';
		}

		$current_week = ( new TimelineService() )->calculate_week_number( $timeline, current_time( 'Y-m-d' ) );
		if ( $current_week < 1 ) {
			$current_week = 1;
		}

		$emails_sent = ( new EmailTrackingService() )->has_sent_for_timeline_week( (int) $timeline['id'], $week );

		return self::lock_reason_for_timeline( $timeline, $week, $current_week, $emails_sent );
	}

	/**
	 * Why each of a set of prompts' weeks is locked, for a list that shows many at once.
	 *
	 * The same rule as get_week_lock_reason(), resolved once per prompt, once per timeline and
	 * once per (timeline, week), so a page of suggestions that share a week checks it once.
	 *
	 * @param int[] $prompt_ids Prompt IDs.
	 * @return array<int,string> Prompt ID => translated lock reason, '' when the week is editable
	 *                           (or the prompt or timeline no longer exists).
	 */
	public function get_week_lock_reasons_for_prompts( array $prompt_ids ): array {
		$reasons   = [];
		$timelines = [];
		$by_week   = [];

		foreach ( array_unique( array_filter( array_map( 'intval', $prompt_ids ) ) ) as $prompt_id ) {
			$reasons[ $prompt_id ] = '';

			$prompt = $this->repository->get_prompt_for_edit( $prompt_id );
			if ( ! $prompt ) {
				continue;
			}

			$timeline_id = (int) ( $prompt['timeline_id'] ?? 0 );
			if ( ! array_key_exists( $timeline_id, $timelines ) ) {
				$timelines[ $timeline_id ] = $this->timeline_of_prompt( $prompt );
			}
			if ( ! $timelines[ $timeline_id ] ) {
				continue;
			}

			$week = (int) ( $prompt['week_number'] ?? 0 );
			$key  = $timeline_id . ':' . $week;
			if ( ! array_key_exists( $key, $by_week ) ) {
				$by_week[ $key ] = $this->get_timeline_week_lock_reason( $timelines[ $timeline_id ], $week );
			}

			$reasons[ $prompt_id ] = $by_week[ $key ];
		}

		return $reasons;
	}

	/**
	 * Create a new edit suggestion from a trainer.
	 * Security fix: HIGH-009 - Enhanced validation for auto-approve mode
	 *
	 * Under auto-approve only an administrator's suggestion is applied immediately (SBF-2):
	 * trainers are course members with no capability floor, so every other trainer's
	 * suggestion is stored pending and goes through review exactly as under require-approval.
	 *
	 * @param int         $prompt_id Prompt ID.
	 * @param int         $user_id User ID.
	 * @param string|null $subject Suggested subject.
	 * @param string|null $body Suggested body.
	 * @param string      $reason Reason for edit.
	 * @return int|\WP_Error Edit ID on success; WP_Error `dhcc_week_locked` (HTTP 409) when the
	 *                       prompt's week is past or already sent; WP_Error if prompt or
	 *                       timeline could not be validated, or the trainer lacks access,
	 *                       during auto-approve validation; WP_Error `dhcc_suggest_failed` (HTTP 500)
	 *                       when the suggestion could not be stored; WP_Error `dhcc_apply_failed` when
	 *                       an auto-approved edit could not be written to the prompt.
	 */
	public function suggest_edit( int $prompt_id, int $user_id, ?string $subject, ?string $body, string $reason = '' ): int|\WP_Error {
		// The prompt and its timeline, read once: the week lock, the auto-approve access check
		// and the notification context all decide on these same rows.
		$prompt   = $this->repository->get_prompt_for_edit( $prompt_id );
		$timeline = $prompt ? $this->timeline_of_prompt( $prompt ) : null;

		// D-4: enforce the week lock on the server — hiding the control in the trainer
		// view is not an authorisation. Checked before any validation or write.
		$lock_reason = $this->week_lock_reason_for_rows( $prompt, $timeline );
		if ( '' !== $lock_reason ) {
			return new \WP_Error( 'dhcc_week_locked', $lock_reason, [ 'status' => 409 ] );
		}

		$auto_approve = $this->should_auto_approve( $user_id );

		// HIGH-009: Enhanced validation when auto-approve mode is enabled. Kept on the site
		// setting, not on the per-user decision, so the access check still refuses an outsider
		// in this mode whether or not their suggestion would be applied.
		if ( $this->is_auto_approve_mode() ) {
			// Verify user is actually a trainer for this prompt's course.
			if ( ! $prompt ) {
				return new \WP_Error( 'dhcc_invalid_prompt', __( 'This prompt could not be found. Reload the page and try again.', 'dantian-course-cadence' ) );
			}

			// The course_id comes from the timeline (prompts don't have a direct course_id).
			if ( ! $timeline ) {
				return new \WP_Error( 'dhcc_timeline_not_found', __( 'Timeline not found for this prompt.', 'dantian-course-cadence' ) );
			}

			// Verify trainer access for this course. Same predicate as the AJAX gate
			// (assigned instructor, or an administrator) so the two can never disagree.
			if ( ! AjaxSecurity::user_is_trainer_for_course( $user_id, (int) $timeline['course_id'] ) ) {
				return new \WP_Error( 'dhcc_no_permission', __( 'You do not have permission to edit this course\'s prompts.', 'dantian-course-cadence' ) );
			}
		}

		// R21: a suggestion this trainer already has waiting, word for word, is not a second
		// suggestion. Hand back the one on file; store, audit and announce nothing. Only the
		// pending path: re-applying identical content under auto-approve is harmless. Two truly
		// simultaneous requests can still both insert (closing that takes a unique content-hash
		// column, a DB bump).
		if ( ! $auto_approve ) {
			$existing_id = $this->repository->find_identical_pending( $prompt_id, $user_id, $subject, $body );
			if ( null !== $existing_id ) {
				return $existing_id;
			}
		}

		$data = [
			'prompt_id'         => $prompt_id,
			'suggested_by'      => $user_id,
			'suggested_subject' => $subject,
			'suggested_body'    => $body,
			'reason'            => $reason,
			'status'            => $auto_approve ? 'approved' : 'pending',
			'created_at'        => DateHelper::get_current_mysql(),
		];

		if ( $auto_approve ) {
			$data['reviewed_by'] = $user_id;
			$data['reviewed_at'] = DateHelper::get_current_mysql();
			// No review_note: the fact (the reviewer is the submitter, the status is approved) is
			// the record. The personal-data export words it through the translation functions;
			// an English literal stored here could never be translated.
		}

		$edit_id = $this->repository->create_edit( $data );

		// A suggestion that was not stored must not be audited, announced or applied.
		if ( $edit_id < 1 ) {
			return new \WP_Error(
				'dhcc_suggest_failed',
				__( 'Your suggestion could not be saved. Please try again.', 'dantian-course-cadence' ),
				[ 'status' => 500 ]
			);
		}

		// Resolve course/week context once and reuse it for both the audit log
		// and the notification action (L6 / 2E-307: audit rows otherwise carry
		// no course_id/week_number and render "—" in the audit log).
		$notify_context = $this->build_notification_context( $prompt_id, $user_id, $prompt, $timeline );

		// Log the suggestion.
		$this->log_audit(
			'prompt_edit',
			$edit_id,
			'suggested',
			$user_id,
			// The reason is not copied here: it stays on the edit row (edit_id is this row's
			// entity_id), which the personal-data eraser already handles (PRIV-H1).
			[
				'prompt_id'    => $prompt_id,
				'auto_approve' => $auto_approve,
				'course_id'    => $notify_context['course_id'],
				'week_number'  => $notify_context['week_number'],
			]
		);

		$this->invalidate_pending_count_cache();

		if ( $auto_approve ) {
			// Apply first: the outcome decides what is announced. A failed apply must not
			// report success, and an applied edit is "approved", never "awaiting review".
			if ( ! $this->apply_edit( $edit_id, $user_id ) ) {
				// The row was stored as approved before the apply was attempted. Hand it back to
				// the review queue so nothing records an approval that never took effect and the
				// suggestion is not lost. The review columns are cleared to NULL so the row is
				// identical to one created under require-approval.
				$this->repository->update_edit(
					$edit_id,
					[
						'status'      => 'pending',
						'reviewed_by' => null,
						'reviewed_at' => null,
						'review_note' => null,
					]
				);
				$this->invalidate_pending_count_cache();
				do_action( 'dantian_course_cadence_edit_suggested', $edit_id, $notify_context );

				return new \WP_Error(
					'dhcc_apply_failed',
					__( 'Your edit could not be applied automatically, so it has been sent for review instead.', 'dantian-course-cadence' )
				);
			}

			// Auto-approval is the suggesting administrator's own approval: they are the
			// reviewer. The `auto_approved` flag lets listeners tell it apart from a review.
			$notify_context['reviewer_id']   = $user_id;
			$notify_context['auto_approved'] = true;
			do_action( 'dantian_course_cadence_edit_approved', $edit_id, $notify_context );
		} else {
			// Awaiting review: tell the trainer it was received and the admin it is pending.
			do_action( 'dantian_course_cadence_edit_suggested', $edit_id, $notify_context );
		}

		return $edit_id;
	}

	/**
	 * Whether the site is in auto-approve mode (`dhcc_edit_approval` = `auto_approve`).
	 *
	 * @return bool
	 */
	private function is_auto_approve_mode(): bool {
		return get_option( 'dhcc_edit_approval', 'require_approval' ) === 'auto_approve';
	}

	/**
	 * Whether a suggestion by this user is applied without review.
	 *
	 * Only in auto-approve mode, and only for a suggester who can manage the site (SBF-2,
	 * owner ruling 2026-11-08). The suggester's own capability is checked, not the request
	 * user's, so the decision follows whoever the suggestion is recorded against. Public so a
	 * caller reporting the outcome (e.g. the AJAX handler) uses the same rule as the write.
	 *
	 * @param int $user_id Suggesting user ID.
	 * @return bool
	 */
	public function should_auto_approve( int $user_id ): bool {
		return $this->is_auto_approve_mode() && user_can( $user_id, 'manage_options' );
	}

	/**
	 * Fingerprint of a prompt's live subject and body, as a reviewer saw them.
	 *
	 * Not a secret: it only lets approve_edit() tell whether the live content changed between
	 * the review page loading and the approval (optimistic concurrency, M-11).
	 *
	 * @param string $subject Live subject.
	 * @param string $body    Live body.
	 * @return string 32-character lowercase hex hash.
	 */
	public static function live_content_hash( string $subject, string $body ): string {
		return md5( $subject . "\0" . $body );
	}

	/**
	 * Approve an edit suggestion and apply changes.
	 *
	 * Only a pending suggestion can be approved. The row is claimed first (atomically, so a
	 * concurrent reject or second approve loses and nothing is written), then the change is applied.
	 * If the apply fails the claim is reverted and the suggestion is pending again; it is audited
	 * and announced only once the apply has succeeded, so nothing is recorded or announced for an
	 * edit that never took effect.
	 *
	 * @param int         $edit_id       Edit ID.
	 * @param int         $reviewer_id   Reviewer user ID.
	 * @param string      $note          Review note.
	 * @param string|null $expected_live live_content_hash() of the prompt's subject and body as the
	 *                                   reviewer saw them, or null when the caller does not review
	 *                                   against a loaded copy. A suggestion carries the trainer's
	 *                                   whole text, so approving it over live content changed since
	 *                                   the review page loaded would silently revert that change.
	 * @return bool|\WP_Error True on success; WP_Error `dhcc_edit_not_found` (HTTP 404) when the
	 *                        edit does not exist; `dhcc_edit_not_pending` (HTTP 409) when it has
	 *                        already been reviewed (including a concurrent review that claimed it
	 *                        first); `dhcc_week_locked` (HTTP 409) when the edit's week
	 *                        has since been sent or is now in the past; `dhcc_edit_stale` (HTTP 409)
	 *                        when `$expected_live` is given and the live prompt no longer matches it;
	 *                        `dhcc_apply_failed` when the change could not be written. In every
	 *                        WP_Error case nothing is changed and the suggestion keeps its status.
	 */
	public function approve_edit( int $edit_id, int $reviewer_id, string $note = '', ?string $expected_live = null ): bool|\WP_Error {
		$edit = $this->repository->get_edit_by_id( $edit_id );

		if ( ! $edit ) {
			return new \WP_Error( 'dhcc_edit_not_found', __( 'That suggestion could not be found.', 'dantian-course-cadence' ), [ 'status' => 404 ] );
		}

		// A rejected or already-applied suggestion must not be re-applied over later changes.
		if ( 'pending' !== $edit['status'] ) {
			return new \WP_Error( 'dhcc_edit_not_pending', __( 'This suggestion has already been reviewed.', 'dantian-course-cadence' ), [ 'status' => 409 ] );
		}

		// D-4: a suggestion can wait for review while its week is emailed or passes;
		// approving it then would rewrite content that has already been delivered.
		$lock_reason = $this->get_week_lock_reason( (int) $edit['prompt_id'] );
		if ( '' !== $lock_reason ) {
			return new \WP_Error( 'dhcc_week_locked', $lock_reason, [ 'status' => 409 ] );
		}

		// Optimistic concurrency (M-11): the reviewer decided on a diff against the live content as
		// the page loaded it. If that content has changed since (an admin edit or restore), applying
		// the suggestion's full text would silently revert the newer change, so refuse and let the
		// reviewer look again.
		if ( null !== $expected_live ) {
			$prompt = $this->repository->get_prompt_for_edit( (int) $edit['prompt_id'] );
			$live   = $prompt ? self::live_content_hash( (string) ( $prompt['subject'] ?? '' ), (string) ( $prompt['body'] ?? '' ) ) : '';
			if ( ! hash_equals( $live, $expected_live ) ) {
				return new \WP_Error(
					'dhcc_edit_stale',
					__( 'This guidance changed after the page loaded. Review the updated changes and approve again.', 'dantian-course-cadence' ),
					[ 'status' => 409 ]
				);
			}
		}

		// Claim the row first (UPDATE ... WHERE status = 'pending'): of two concurrent reviewers
		// only one wins, and the loser writes nothing. Applying before the claim let a reject that
		// claimed the row in between leave a rejected suggestion's text live.
		$claimed = $this->repository->claim_pending(
			$edit_id,
			[
				'status'      => 'approved',
				'reviewed_by' => $reviewer_id,
				'reviewed_at' => gmdate( 'Y-m-d H:i:s' ),
				'review_note' => $note,
			]
		);

		if ( ! $claimed ) {
			return new \WP_Error( 'dhcc_edit_not_pending', __( 'This suggestion has already been reviewed.', 'dantian-course-cadence' ), [ 'status' => 409 ] );
		}

		// The row is ours: apply it. A failed apply is compensated by handing the row back to the
		// review queue (the same revert suggest_edit() uses), so nothing records an approval that
		// never took effect. No other reviewer can have changed it meanwhile: it is not pending.
		if ( ! $this->apply_edit( $edit_id, $reviewer_id ) ) {
			$this->repository->update_edit(
				$edit_id,
				[
					'status'      => 'pending',
					'reviewed_by' => null,
					'reviewed_at' => null,
					'review_note' => null,
				]
			);
			$this->invalidate_pending_count_cache();

			return new \WP_Error(
				'dhcc_apply_failed',
				__( 'The suggestion could not be applied, so it is still pending.', 'dantian-course-cadence' ),
				[ 'status' => 500 ]
			);
		}

		$this->invalidate_pending_count_cache();

		// Resolve course/week context from the edit's prompt (L6 / 2E-307: the
		// audit log otherwise carries no course_id/week_number for this row).
		$notify_context = $this->build_notification_context( (int) $edit['prompt_id'], (int) $edit['suggested_by'] );

		$this->log_audit(
			'prompt_edit',
			$edit_id,
			'approved',
			$reviewer_id,
			// The review note stays on the edit row, not in the audit metadata (PRIV-H1).
			[
				'course_id'   => $notify_context['course_id'] ?? 0,
				'week_number' => $notify_context['week_number'] ?? 0,
			]
		);

		// Fire notification action.
		$notify_context['reviewer_id'] = $reviewer_id;
		do_action( 'dantian_course_cadence_edit_approved', $edit_id, $notify_context );

		return true;
	}

	/**
	 * Reject an edit suggestion.
	 *
	 * Only a pending suggestion can be rejected — an approved (applied) or already-rejected one is
	 * left untouched. The row is claimed atomically, so a concurrent second review changes nothing
	 * and sends no notification or audit entry.
	 *
	 * @param int    $edit_id Edit ID.
	 * @param int    $reviewer_id Reviewer user ID.
	 * @param string $note Review note.
	 * @return bool|\WP_Error True on success; false if the rejection could not be recorded;
	 *                        WP_Error `dhcc_edit_not_found` (HTTP 404) when the edit does not exist;
	 *                        `dhcc_edit_not_pending` (HTTP 409) when it has already been reviewed.
	 */
	public function reject_edit( int $edit_id, int $reviewer_id, string $note = '' ): bool|\WP_Error {
		$edit = $this->repository->get_edit_by_id( $edit_id );

		if ( ! $edit ) {
			return new \WP_Error( 'dhcc_edit_not_found', __( 'That suggestion could not be found.', 'dantian-course-cadence' ), [ 'status' => 404 ] );
		}

		if ( 'pending' !== $edit['status'] ) {
			return new \WP_Error( 'dhcc_edit_not_pending', __( 'This suggestion has already been reviewed.', 'dantian-course-cadence' ), [ 'status' => 409 ] );
		}

		$claimed = $this->repository->claim_pending(
			$edit_id,
			[
				'status'      => 'rejected',
				'reviewed_by' => $reviewer_id,
				'reviewed_at' => gmdate( 'Y-m-d H:i:s' ),
				'review_note' => $note,
			]
		);

		if ( ! $claimed ) {
			// Lost the race (or the write failed): re-read to tell "reviewed concurrently" from a failure.
			$current = $this->repository->get_edit_by_id( $edit_id );
			if ( ! $current || 'pending' !== $current['status'] ) {
				return new \WP_Error( 'dhcc_edit_not_pending', __( 'This suggestion has already been reviewed.', 'dantian-course-cadence' ), [ 'status' => 409 ] );
			}

			return false;
		}

		$this->invalidate_pending_count_cache();

		// Resolve course/week context from the edit's prompt (L6 / 2E-307: the
		// audit log otherwise carries no course_id/week_number for this row).
		$notify_context = $this->build_notification_context( (int) $edit['prompt_id'], (int) $edit['suggested_by'] );

		$this->log_audit(
			'prompt_edit',
			$edit_id,
			'rejected',
			$reviewer_id,
			// The review note stays on the edit row, not in the audit metadata (PRIV-H1).
			[
				'course_id'   => $notify_context['course_id'] ?? 0,
				'week_number' => $notify_context['week_number'] ?? 0,
			]
		);

		// Fire notification action.
		$notify_context['reviewer_id'] = $reviewer_id;
		do_action( 'dantian_course_cadence_edit_rejected', $edit_id, $notify_context );

		return true;
	}

	/**
	 * Apply an edit's changes to the prompt.
	 *
	 * Accepts an approved edit (auto-approve path, stored approved before applying) or a pending
	 * one (manual approval applies first and marks the row approved only on success). A rejected
	 * edit is never applied.
	 *
	 * @param int $edit_id Edit ID.
	 * @param int $user_id User ID applying the edit.
	 * @return bool Success status.
	 */
	private function apply_edit( int $edit_id, int $user_id ): bool {
		$edit = $this->repository->get_edit_by_id( $edit_id );

		if ( ! $edit || ! in_array( $edit['status'], [ 'pending', 'approved' ], true ) ) {
			return false;
		}

		// Get original prompt.
		$prompt = $this->repository->get_prompt_for_edit( $edit['prompt_id'] );

		if ( ! $prompt ) {
			return false;
		}

		$updates    = [];
		$new_values = [];

		if ( null !== $edit['suggested_subject'] && $edit['suggested_subject'] !== $prompt['subject'] ) {
			$updates['subject']    = $edit['suggested_subject'];
			$new_values['subject'] = $edit['suggested_subject'];
		}

		if ( null !== $edit['suggested_body'] && $edit['suggested_body'] !== $prompt['body'] ) {
			$updates['body']    = $edit['suggested_body'];
			$new_values['body'] = $edit['suggested_body'];
		}

		if ( empty( $updates ) ) {
			return true; // No changes needed.
		}

		// R-4: snapshot the current prompt content before an approved edit overwrites
		// it, so the version history is complete (the manual-edit REST path already
		// snapshots; the approval path previously did not).
		require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptVersionService.php';
		( new PromptVersionService() )->snapshot_before_update( (int) $edit['prompt_id'], $user_id, 'approval' );

		// Apply the changes. PHP-1: write through the prompt repository's merge-update (D0018),
		// the one writer of dhcc_prompts, so the approved body is narrowed to the prompt
		// allow-list (PromptContent) exactly as every other prompt write is.
		require_once DHCC_PLUGIN_DIR . '/src/php/repositories/PromptRepository.php';
		$result = ( new PromptRepository() )->update_prompt( (int) $edit['prompt_id'], $updates );

		if ( $result ) {
			// D-13: a repository write does not go through PromptService, so nothing else
			// clears the prompt object caches: a persistent object cache would keep serving
			// the old wording (page views AND the weekly dispatch) for up to an hour. Use the
			// shared invalidator rather than PromptService::update_prompt(), which would write
			// a second audit row for this change (it is audited below, with the edit context).
			require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptService.php';
			( new PromptService() )->invalidate_prompt_caches( (int) $prompt['timeline_id'] );

			// Log the change to audit.
			$this->log_audit(
				'prompt',
				$edit['prompt_id'],
				'updated',
				$user_id,
				[
					'new_values'         => $new_values,
					'edit_id'            => $edit_id,
					'changed_by_trainer' => $edit['suggested_by'],
				]
			);
		}

		return $result;
	}

	/**
	 * Get pending edit suggestions.
	 *
	 * @param int|null $course_id Optional course ID to filter by.
	 * @param string   $order     Sort direction on created_at: 'ASC' or 'DESC' (default).
	 * @return array Array of pending edits.
	 */
	public function get_pending_edits( ?int $course_id = null, string $order = 'DESC' ): array {
		return $this->repository->get_pending_edits( $course_id, $order );
	}

	/**
	 * One page of pending edit suggestions, paged in SQL (Pending Suggestions screen).
	 *
	 * @param string $order  Sort direction on created_at: 'ASC' or 'DESC'.
	 * @param int    $limit  Rows per page.
	 * @param int    $offset Rows to skip.
	 * @return array<int, array<string, mixed>> Pending edits on the page.
	 */
	public function get_pending_edits_page( string $order, int $limit, int $offset ): array {
		return $this->repository->get_pending_edits_page( $order, $limit, $offset );
	}

	/**
	 * Queue-wide pending suggestion count per prompt, for the given prompts (UXR-F10: a row's
	 * competing suggestions are its prompt's count minus one).
	 *
	 * @param int[] $prompt_ids Prompt IDs.
	 * @return array<int, int> Pending suggestion count keyed by prompt ID.
	 */
	public function competing_pending_counts( array $prompt_ids ): array {
		return $this->repository->competing_pending_counts( $prompt_ids );
	}

	/**
	 * Live (uncached) count of pending edit suggestions, for pagination totals.
	 *
	 * The menu badge and the dashboard card read get_pending_count(), which is transient-cached.
	 *
	 * @return int Pending count.
	 */
	public function get_pending_count_live(): int {
		return $this->repository->get_pending_count();
	}

	/**
	 * Get count of pending edit suggestions (transient-cached, 5 min TTL).
	 *
	 * @return int Pending count.
	 */
	public function get_pending_count(): int {
		// The admin menu reads this on every wp-admin page: the autoloaded badge-counts option
		// (R42) answers without a query; the transient and the live count back it up.
		$stored = PendingCatchupService::cached_badge_count( 'edits' );
		if ( null !== $stored ) {
			return $stored;
		}
		$cached = get_transient( PromptEditRepository::PENDING_COUNT_TRANSIENT );
		if ( false !== $cached ) {
			$count = (int) $cached;
		} else {
			$count = $this->repository->get_pending_count();
			set_transient( PromptEditRepository::PENDING_COUNT_TRANSIENT, $count, 5 * MINUTE_IN_SECONDS );
		}
		PendingCatchupService::remember_badge_count( 'edits', $count );
		return $count;
	}

	/**
	 * Invalidate the pending-count transient.
	 *
	 * Call after any status change so the badge reflects reality immediately.
	 */
	public function invalidate_pending_count_cache(): void {
		PromptEditRepository::invalidate_pending_count();
		PendingCatchupService::forget_badge_counts();
	}

	/**
	 * Get edit history for a prompt.
	 *
	 * @param int $prompt_id Prompt ID.
	 * @return array Array of edit history.
	 */
	public function get_prompt_edit_history( int $prompt_id ): array {
		return $this->repository->get_edits_for_prompt( $prompt_id );
	}

	/**
	 * The newest approved edit suggestion of each of the given prompts, in one query.
	 *
	 * @param int[] $prompt_ids Prompt IDs.
	 * @return array<int, array<string, mixed>> Edit row keyed by prompt ID.
	 */
	public function get_latest_approved_edits_for_prompts( array $prompt_ids ): array {
		return $this->repository->get_latest_approved_edits_for_prompts( $prompt_ids );
	}

	/**
	 * Get edit statistics.
	 *
	 * @param int|int[]|null $course_id Optional course ID, or list of course IDs, to filter by.
	 * @return array Statistics array.
	 */
	public function get_edit_stats( int|array|null $course_id = null ): array {
		return $this->repository->get_edit_stats( $course_id );
	}

	/**
	 * Get audit log for an entity.
	 *
	 * @param string $entity_type Entity type.
	 * @param int    $entity_id Entity ID.
	 * @param int    $limit Limit of records.
	 * @return array Array of audit logs.
	 */
	public function get_audit_log( string $entity_type, int $entity_id, int $limit = 50 ): array {
		// Load audit service for backward compatibility.
		require_once DHCC_PLUGIN_DIR . '/src/php/services/AuditService.php';
		$audit_service = new AuditService();
		return $audit_service->get_logs(
			[
				'entity_type' => $entity_type,
				'entity_id'   => $entity_id,
				'limit'       => $limit,
			]
		);
	}

	/**
	 * Log an audit entry.
	 *
	 * @param string $entity_type Entity type.
	 * @param int    $entity_id Entity ID.
	 * @param string $action Action performed.
	 * @param int    $user_id User ID.
	 * @param array  $metadata Metadata.
	 * @return void
	 */
	public function log_audit( string $entity_type, int $entity_id, string $action, int $user_id, array $metadata = [] ): void {
		// Load audit service for backward compatibility.
		require_once DHCC_PLUGIN_DIR . '/src/php/services/AuditService.php';
		$audit_service = new AuditService();
		$audit_service->log( $action, $entity_type, $entity_id, $metadata, $user_id );
	}

	/**
	 * Build notification context from a prompt ID and user ID.
	 *
	 * A caller that has already read the prompt and its timeline passes them, so they are not
	 * read again; a row not passed is read here.
	 *
	 * @param int        $prompt_id Prompt ID.
	 * @param int        $user_id   Trainer user ID.
	 * @param array|null $prompt    The prompt row, when the caller already holds it.
	 * @param array|null $timeline  The prompt's timeline row, when the caller already holds it.
	 * @return array { prompt_id, user_id, course_id, course_name, subject, week_number }
	 */
	private function build_notification_context( int $prompt_id, int $user_id, ?array $prompt = null, ?array $timeline = null ): array {
		$context = [
			'prompt_id'   => $prompt_id,
			'user_id'     => $user_id,
			'course_id'   => 0,
			'course_name' => '',
			'subject'     => '',
			'week_number' => 0,
		];

		$prompt ??= $this->repository->get_prompt_for_edit( $prompt_id );
		if ( $prompt ) {
			$context['subject']     = $prompt['subject'] ?? '';
			$context['week_number'] = (int) ( $prompt['week_number'] ?? 0 );

			$timeline ??= $this->timeline_of_prompt( $prompt );
			if ( $timeline ) {
				$context['course_id']   = (int) $timeline['course_id'];
				$context['course_name'] = CourseHelper::name( (int) $timeline['course_id'] );
			}
		}

		return $context;
	}
}
