<?php
/**
 * Retries failed guidance email sends on a scheduled cron hook.
 *
 * @since 1.0.0
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/EmailTrackingService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/EmailService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/UserBatchLoader.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CourseHelper.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CourseRef.php';

/**
 * Email retry service.
 */
final class EmailRetryService {

	/**
	 * Retry attempts before a failed delivery is exhausted. Public so callers can ask
	 * "is this failure terminal?"; the value is defined once, in
	 * EmailTrackingRepository, which also owns the retryable/exhausted query split.
	 */
	public const MAX_RETRIES = EmailTrackingRepository::MAX_RETRIES;

	private const BATCH_SIZE = 25;
	private const CRON_HOOK  = 'dantian_course_cadence_retry_failed_emails';

	/**
	 * Tracking.
	 *
	 * @var EmailTrackingService
	 */
	private EmailTrackingService $tracking;
	/**
	 * Email service.
	 *
	 * @var EmailService
	 */
	private EmailService $email_service;
	/**
	 * Catch-up renderer, built on the first retried catch-up.
	 *
	 * @var EnrollmentService
	 */
	private EnrollmentService $enrollment_service;

	/**
	 * Build the tracking and email services on the first retry run, not at construction.
	 *
	 * PERF-28(h): this service is constructed on every admin, AJAX and cron request only to
	 * register its cron callback, so its dependencies are resolved when the handler runs.
	 * An uninitialized typed property is not isset().
	 *
	 * @return void
	 */
	private function boot(): void {
		if ( ! isset( $this->tracking ) ) {
			$this->tracking = new EmailTrackingService();
		}
		if ( ! isset( $this->email_service ) ) {
			$this->email_service = new EmailService();
		}
	}

	/**
	 * Register the retry cron hook.
	 */
	public function register_hooks(): void {
		add_action( self::CRON_HOOK, [ $this, 'process_retries' ] );
	}

	/**
	 * Schedule the retry cron event (called on activation).
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON_HOOK );
		}
	}

	/**
	 * Unschedule every instance of the retry cron event (called on deactivation).
	 */
	public static function unschedule(): void {
		wp_unschedule_hook( self::CRON_HOOK );
	}

	/**
	 * Process failed emails eligible for retry.
	 *
	 * DB v6: failed rows are per PROMPT, so one failed email yields several rows
	 * sharing (user, course, week). They are grouped back into one retry email —
	 * per-row processing would send the same week multiple times. Content is
	 * re-resolved by the rows' prompt_ids; legacy pre-v6 rows (prompt_id NULL)
	 * fall back to week resolution WITH the student/both audience filter the old
	 * path omitted (a failed student email retried against a week containing
	 * trainer prompts must not mail trainer-only content to a student).
	 *
	 * The resolved content is then re-scoped (PHP-8) to the rows' own timeline
	 * and the shared week + audience predicate the weekly path uses: a prompt that has
	 * since become trainer-only, moved to another timeline or another week is no longer
	 * this email's content, so its row is superseded rather than sent (a superseded row
	 * claims no delivery, so the prompt still goes out in its new week).
	 *
	 * DB v10 (R-08): rows a catch-up wrote (kind 'catchup') group per (user, course, timeline) instead and
	 * retry as one catch-up email (retry_catchup_group()), each week still re-scoped the same way.
	 *
	 * Batch note: get_retryable_emails is ordered by sent_at with a LIMIT, so a
	 * group CAN straddle the batch boundary — the remainder retries on the next
	 * hourly run as its own (smaller) email. Safe, at worst slightly chatty.
	 */
	public function process_retries(): void {
		$this->boot();
		// Without a course source no course or role can be read. Leave the rows failed, no attempt
		// used, for a run that has one; every one would otherwise be waived as "Course not found".
		$provider = Providers\LmsProviderRegistry::active();
		if ( null === $provider ) {
			return;
		}
		$failed = $this->tracking->get_retryable_emails( self::MAX_RETRIES, self::BATCH_SIZE );

		if ( empty( $failed ) ) {
			return;
		}

		// Collect unique user IDs for batch loading.
		$user_ids = array_unique( array_map( static fn( $row ) => (int) $row['user_id'], $failed ) );
		$users    = UserBatchLoader::load_users_minimal( $user_ids );
		if ( ! empty( $user_ids ) ) {
			// The projection above primes nothing; each group then reads its user's meta (names,
			// greeting) and builds a WP_User for the opt-out check (get_user_option()). Prime both once.
			cache_users( $user_ids );
		}

		// Resolve courses through the provider (provider-routed, never get_post() —
		// a Native class id is not a post id). Map course_id => CourseRef|null.
		$course_ids = array_unique( array_map( static fn( $row ) => (int) $row['course_id'], $failed ) );
		$courses    = [];
		foreach ( $course_ids as $cid ) {
			$courses[ $cid ] = CourseRef::resolve( $cid );
		}

		$timeline_service = new TimelineService();
		$prompt_service   = new PromptService();

		// Group per (user, course, timeline, week) — the unit of one weekly retry email. A user's
		// failed catch-up rows for a course's timeline are one group across their weeks (R-08): the
		// catch-up was one email, so its retry is one email too. The timeline is part of the key
		// because week numbers belong to a timeline: a class's two runs never share an email.
		$groups = [];
		foreach ( $failed as $row ) {
			$key = (int) $row['user_id'] . ':' . (int) $row['course_id'] . ':' . (int) $row['timeline_id'] . ':';
			if ( EmailTrackingRepository::KIND_CATCHUP === ( $row['kind'] ?? '' ) ) {
				$key .= 'catchup';
			} else {
				$key .= (int) $row['week_number'];
			}
			$groups[ $key ][] = $row;
		}

		// Per-batch caches keyed by timeline_id and "timeline_id:week_number".
		$timeline_cache = [];
		$prompt_cache   = [];
		// The class's instructors per course: the recipient's role there decides which email is retried.
		$instructors = [];

		foreach ( $groups as $group ) {
			$row     = $group[0];
			$row_ids = array_map( static fn( $r ) => (int) $r['id'], $group );

			// Mark every row of the group with one status in one UPDATE (the group shares one user).
			// By reference: the content re-scope below narrows $row_ids to the rows still being retried.
			$group_user = (int) $row['user_id'];
			$mark       = function ( string $status, string $error = '' ) use ( &$row_ids, $group_user ): void {
				$this->tracking->update_retry_statuses( $row_ids, $status, $error, $group_user );
			};

			$user = $users[ (int) $row['user_id'] ] ?? null;
			if ( ! $user || empty( $user->user_email ) ) {
				$mark( 'waived', 'User not found' );
				continue;
			}

			$course = $courses[ (int) $row['course_id'] ] ?? null;
			if ( ! $course ) {
				$mark( 'waived', 'Course not found' );
				continue;
			}

			// The row's own timeline, not the course's active one: a failed Send now from another
			// run of the class is retried with that run's content. A timeline that no longer exists
			// can never be sent from, so its rows are waived rather than retried until exhausted.
			$course_id          = (int) $row['course_id'];
			$timeline_cache_key = (int) $row['timeline_id'];
			if ( ! array_key_exists( $timeline_cache_key, $timeline_cache ) ) {
				$timeline_cache[ $timeline_cache_key ] = $timeline_service->get_timeline_by_id( $timeline_cache_key );
			}
			$timeline = $timeline_cache[ $timeline_cache_key ];
			if ( ! $timeline ) {
				$mark( 'waived', 'Timeline not found' );
				continue;
			}
			// A row's timeline must be its own class's: never send one class's content to a member
			// of another, whatever the row says.
			if ( (int) $timeline['course_id'] !== $course_id ) {
				$mark( 'waived', 'Timeline belongs to another class' );
				continue;
			}

			if ( EmailTrackingRepository::KIND_CATCHUP === ( $row['kind'] ?? '' ) ) {
				$this->retry_catchup_group( $group, $user, $course, $timeline, $prompt_service, $prompt_cache );
				continue;
			}

			$prompts = $this->resolve_group_prompts( $group, $timeline, (int) $row['week_number'], $prompt_service, $prompt_cache );
			if ( null === $prompts ) {
				$mark( 'failed', 'No prompts for week' );
				continue;
			}

			// Audience: rows don't record it, so the recipient's role decides, by the weekly path's own
			// rule (EmailService::get_users_for_course()): an instructor of the class gets the trainer
			// email and never the student one, whatever the week's prompts are (H3). Trainer-only
			// content for anyone else is a former trainer's, which skip_reason() then says.
			if ( ! isset( $instructors[ $course_id ] ) ) {
				$instructors[ $course_id ] = array_fill_keys( array_map( 'intval', $provider->get_course_instructors( $course_id ) ), true );
			}
			$audiences = array_unique( array_map( static fn( $p ) => (string) ( $p['audience'] ?? 'student' ), $prompts ) );
			$audience  = ( isset( $instructors[ $course_id ][ (int) $row['user_id'] ] ) || [ 'trainer' ] === $audiences ) ? 'trainer' : 'student';

			// Keep only what passes the weekly path's own week + audience predicate, so a mixed
			// group sent as student cannot carry a prompt that has since become trainer-only. A
			// filtered-out prompt is no longer this email's content, so its row is superseded — not
			// waived: a waiver claims the delivery, and the prompt must still reach the student in
			// its new week. Legacy rows ride with the survivors.
			$prompts = EmailService::prompts_for_week_and_audience( $prompts, (int) $row['week_number'], $audience );
			if ( empty( $prompts ) ) {
				$mark( EmailTrackingRepository::STATUS_SUPERSEDED, 'Skipped: content no longer applicable' );
				continue;
			}
			[ $kept_ids, $superseded_ids ] = $this->split_applicable( $group, $prompts );
			if ( ! empty( $superseded_ids ) ) {
				$this->tracking->update_retry_statuses( $superseded_ids, EmailTrackingRepository::STATUS_SUPERSEDED, 'Skipped: content no longer applicable', $group_user );
			}
			$row_ids = $kept_ids;

			// Re-check what the original send checked — the world may have changed since the
			// first failed attempt (paused dispatch, opt-out, un-enrolment).
			// A terminal skip can never become sendable, so it is waived (neither sent nor failed,
			// ignored by retry) rather than failed — a failure would inflate the failed KPI and keep
			// being retried. A student's opt-out or lapsed enrolment releases the rows instead
			// (superseded): the student can opt back in or enrol again, and the missed weeks must
			// then surface as a pending catch-up rather than stay claimed by a waiver (RULINGS J1,
			// Q-1). A skip that can change stays failed, so an
			// exhausted one still surfaces as a pending catch-up for the operator.
			[ $skip_reason, $skip_status ] = $this->skip_reason( (int) $row['user_id'], $course_id, $audience, $timeline );
			if ( '' !== $skip_reason ) {
				$mark( $skip_status, $skip_reason );
				continue;
			}

			// R-1 (re-gate #2): retries send real guidance to real students — build the full
			// placeholder context from the canonical single source, not a hand-rolled partial set.
			// greeting_name is the salutation concept the weekly path adds alongside it.
			$context = array_merge(
				PlaceholderHelper::build_context( $user, $course, (int) $row['week_number'] ),
				[ 'greeting_name' => PlaceholderHelper::resolve_greeting_name( $user ) ]
			);

			// D-41: a retried top-up keeps the weekly path's framing. It is a top-up when the user
			// already holds another prompt of this week for this audience.
			$top_up  = $this->is_top_up( (int) $row['user_id'], $course_id, $timeline, (int) $row['week_number'], $audience, $prompts, $prompt_service );
			$subject = $this->email_service->build_subject( $course, (int) $row['week_number'], $audience, $context, $top_up );
			$body    = $this->email_service->build_body( $prompts, $context, $course, (int) $row['week_number'], $audience, $top_up ? EmailSectionRenderer::top_up_line( (int) $row['week_number'] ) : '' );

			// Same plain-text-alternative sender as the weekly path.
			$sent = $this->email_service->send_html_email( $user->user_email, $subject, $body );

			if ( $sent ) {
				$mark( 'sent' );
			} else {
				$mark( 'failed', EmailService::failure_reason( 'Retry wp_mail returned false' ) );
			}

			// Throttle: 0.2s between retries.
			usleep( 200000 );
		}
	}

	/**
	 * D-41: does the user already hold another prompt of this week for this audience? The weekly
	 * path's rule (EmailService::eligible_prompts_for()), asked of the prompts this retry is not
	 * carrying: a retry of a first send is a first send, a retry of a top-up a top-up.
	 *
	 * @param int                 $user_id        Recipient.
	 * @param int                 $course_id      Course ID.
	 * @param array<string,mixed> $timeline       The failed rows' own timeline row.
	 * @param int                 $week           Week number.
	 * @param string              $audience       'student' or 'trainer'.
	 * @param array<int,array>    $prompts        The prompts this retry sends.
	 * @param PromptService       $prompt_service Prompt reads.
	 * @return bool True when the email adds to a week the user already received part of.
	 */
	private function is_top_up( int $user_id, int $course_id, array $timeline, int $week, string $audience, array $prompts, PromptService $prompt_service ): bool {
		$carried = array_flip( array_map( static fn( $p ) => (int) $p['id'], $prompts ) );
		$others  = array_values(
			array_filter(
				EmailService::prompts_for_week_and_audience( $prompt_service->get_prompts_for_timeline_week( (int) $timeline['id'], $week ), $week, $audience ),
				static fn( $p ) => ! isset( $carried[ (int) $p['id'] ] )
			)
		);
		if ( empty( $others ) ) {
			return false;
		}

		return ! empty( $this->tracking->get_received_prompts_map( $course_id, $week, $others, [ $user_id ] )[ $user_id ] );
	}

	/**
	 * Retry one user's failed catch-up for one course as ONE catch-up email (R-08, RULINGS J2).
	 *
	 * Each week keeps the weekly retry's checks: its content is re-resolved and re-scoped to the
	 * rows' timeline and the student week + audience predicate, a week with no content left fails
	 * as 'No prompts for week', and a row whose prompt is no longer applicable is superseded. The
	 * recipient is re-checked once (the checks are per user and course, not per week). The rows
	 * still being retried are marked with one status in one update.
	 *
	 * @param array<int,array<string,mixed>> $group          The failed catch-up rows (one user, one course).
	 * @param object                         $user           The recipient.
	 * @param CourseRef                      $course         The course.
	 * @param array<string,mixed>            $timeline       The failed rows' own timeline row.
	 * @param PromptService                  $prompt_service Prompt reads.
	 * @param array<string,array>            $prompt_cache   Per-batch legacy-week prompt cache, by reference.
	 */
	private function retry_catchup_group( array $group, object $user, CourseRef $course, array $timeline, PromptService $prompt_service, array &$prompt_cache ): void {
		$user_id   = (int) $group[0]['user_id'];
		$course_id = (int) $course->ID;

		$by_week = [];
		foreach ( $group as $r ) {
			$by_week[ (int) $r['week_number'] ][] = $r;
		}
		ksort( $by_week );

		$prompts_by_week = [];
		$kept_ids        = [];
		$superseded_ids  = [];
		$no_prompt_ids   = [];
		foreach ( $by_week as $week => $rows ) {
			$week_row_ids = array_map( static fn( $r ) => (int) $r['id'], $rows );
			$prompts      = $this->resolve_group_prompts( $rows, $timeline, $week, $prompt_service, $prompt_cache );
			if ( null === $prompts ) {
				$no_prompt_ids = array_merge( $no_prompt_ids, $week_row_ids );
				continue;
			}
			// A catch-up is student content only.
			$prompts = EmailService::prompts_for_week_and_audience( $prompts, $week, 'student' );
			if ( empty( $prompts ) ) {
				$superseded_ids = array_merge( $superseded_ids, $week_row_ids );
				continue;
			}
			[ $week_kept, $week_superseded ] = $this->split_applicable( $rows, $prompts );
			$kept_ids                        = array_merge( $kept_ids, $week_kept );
			$superseded_ids                  = array_merge( $superseded_ids, $week_superseded );
			$prompts_by_week[ $week ]        = array_values( $prompts );
		}

		if ( ! empty( $no_prompt_ids ) ) {
			$this->tracking->update_retry_statuses( $no_prompt_ids, 'failed', 'No prompts for week', $user_id );
		}
		if ( ! empty( $superseded_ids ) ) {
			$this->tracking->update_retry_statuses( $superseded_ids, EmailTrackingRepository::STATUS_SUPERSEDED, 'Skipped: content no longer applicable', $user_id );
		}
		if ( empty( $prompts_by_week ) || empty( $kept_ids ) ) {
			return;
		}

		// The same recipient re-check, and the same dispositions, as a weekly retry.
		[ $skip_reason, $skip_status ] = $this->skip_reason( $user_id, $course_id, 'student', $timeline );
		if ( '' !== $skip_reason ) {
			$this->tracking->update_retry_statuses( $kept_ids, $skip_status, $skip_reason, $user_id );
			return;
		}

		require_once DHCC_PLUGIN_DIR . '/src/php/services/EnrollmentService.php';
		if ( ! isset( $this->enrollment_service ) ) {
			$this->enrollment_service = new EnrollmentService();
		}
		$email = $this->enrollment_service->render_retry_catchup( $user, $course, $prompts_by_week );

		$sent = $this->email_service->send_html_email( $user->user_email, $email['subject'], $email['body'] );
		if ( $sent ) {
			$this->tracking->update_retry_statuses( $kept_ids, 'sent', '', $user_id );
		} else {
			$this->tracking->update_retry_statuses( $kept_ids, 'failed', EmailService::failure_reason( 'Retry wp_mail returned false (catch-up)' ), $user_id );
		}

		// Throttle: 0.2s between retries.
		usleep( 200000 );
	}

	/**
	 * Resolve one week's content for a retry group, re-scoped to the rows' own timeline.
	 *
	 * Prompt-keyed rows resolve by identity; a legacy (prompt_id NULL) row resolves its week's
	 * student-visible prompts, merged unique by id. PHP-8: prompt-keyed content was resolved by
	 * bare id, unscoped, so only prompts still on the rows' timeline are kept. The caller
	 * decides the audience, from the recipient's role in the class.
	 *
	 * @param array<int,array<string,mixed>> $rows           Failed rows of one week.
	 * @param array<string,mixed>            $timeline       The failed rows' own timeline row.
	 * @param int                            $week           The rows' week.
	 * @param PromptService                  $prompt_service Prompt reads.
	 * @param array<string,array>            $prompt_cache   Per-batch legacy-week prompt cache, by reference.
	 * @return array<int,array<string,mixed>>|null The week's prompts on the rows' timeline (empty
	 *                                             when every one has moved off it), or null when the
	 *                                             rows resolve to no prompt at all.
	 */
	private function resolve_group_prompts( array $rows, array $timeline, int $week, PromptService $prompt_service, array &$prompt_cache ): ?array {
		$prompt_ids = array_values( array_filter( array_map( static fn( $r ) => (int) ( $r['prompt_id'] ?? 0 ), $rows ) ) );
		$prompts    = [];
		if ( ! empty( $prompt_ids ) ) {
			$prompts = $prompt_service->get_prompts_by_ids( $prompt_ids );
		}
		if ( count( $prompt_ids ) < count( $rows ) ) {
			// At least one legacy (prompt_id NULL) row — resolve its week's
			// student-visible prompts and merge (unique by id).
			$prompt_cache_key = $timeline['id'] . ':' . $week;
			if ( ! array_key_exists( $prompt_cache_key, $prompt_cache ) ) {
				$prompt_cache[ $prompt_cache_key ] = $prompt_service->get_prompts_for_timeline_week(
					(int) $timeline['id'],
					$week,
					'student'
				);
			}
			$seen = array_flip( array_map( static fn( $p ) => (int) $p['id'], $prompts ) );
			foreach ( $prompt_cache[ $prompt_cache_key ] as $p ) {
				if ( ! isset( $seen[ (int) $p['id'] ] ) ) {
					$prompts[] = $p;
				}
			}
		}

		if ( empty( $prompts ) ) {
			return null;
		}

		return array_filter( $prompts, static fn( $p ) => (int) ( $p['timeline_id'] ?? 0 ) === (int) $timeline['id'] );
	}

	/**
	 * Split a group's rows into those still being retried and those whose prompt is no longer
	 * applicable (superseded). Legacy rows (no prompt_id) ride with the survivors.
	 *
	 * @param array<int,array<string,mixed>> $rows    Failed rows.
	 * @param array<int,array<string,mixed>> $prompts The applicable prompts.
	 * @return array{0:int[],1:int[]} Kept row ids, superseded row ids.
	 */
	private function split_applicable( array $rows, array $prompts ): array {
		$applicable     = array_flip( array_map( static fn( $p ) => (int) $p['id'], $prompts ) );
		$kept_ids       = [];
		$superseded_ids = [];
		foreach ( $rows as $r ) {
			$prompt_id = (int) ( $r['prompt_id'] ?? 0 );
			if ( $prompt_id > 0 && ! isset( $applicable[ $prompt_id ] ) ) {
				$superseded_ids[] = (int) $r['id'];
				continue;
			}
			$kept_ids[] = (int) $r['id'];
		}
		return [ $kept_ids, $superseded_ids ];
	}

	/**
	 * Why a failed delivery must NOT be retried right now ('' = eligible).
	 *
	 * Mirrors the gates the original send passed, which may no longer hold: the
	 * timeline's email dispatch was paused (the `email_paused` meta the weekly dispatch
	 * honours), the student opted out of the course, the student has left the course, or a
	 * trainer-only recipient is no longer an instructor of it or opted out of the weekly
	 * trainer guidance. Enrolment /
	 * instructor membership is checked per group via the provider — bounded by BATCH_SIZE.
	 *
	 * Each reason carries the status its rows take. A trainer who is no longer one or opted out
	 * of the weekly guidance will not change back on their own, so the row is waived. A student's
	 * course opt-out or lapsed enrolment can be undone (a late renewal), so the row is released
	 * (superseded: no delivery claim, not failed, not retried) and the week returns to Pending
	 * catch-ups once they opt back in or enrol again. A paused dispatch or a missing course source
	 * can change, so the row stays failed.
	 *
	 * @param int                  $user_id   Recipient user ID.
	 * @param int                  $course_id Course / class reference.
	 * @param string               $audience  'student' or 'trainer'.
	 * @param array<string, mixed> $timeline  The failed rows' own timeline row.
	 * @return array{0: string, 1: string} Skip reason recorded on the row ('' to proceed with the
	 *                                     retry), and the status the skipped rows take.
	 */
	private function skip_reason( int $user_id, int $course_id, string $audience, array $timeline ): array {
		$meta = json_decode( (string) ( $timeline['meta'] ?? '{}' ), true );
		if ( is_array( $meta ) && ! empty( $meta['email_paused'] ) ) {
			return [ 'Skipped: dispatch paused', 'failed' ];
		}

		$provider = Providers\LmsProviderRegistry::active();

		if ( 'student' !== $audience ) {
			// Trainer-only content: the recipient must still be an instructor of the course.
			// Plain provider membership, not the admin-exempt AjaxSecurity predicate — an
			// admin who isn't an instructor never received trainer dispatch.
			if ( null === $provider ) {
				return [ 'Skipped: no course source', 'failed' ];
			}
			if ( ! in_array( $user_id, array_map( 'intval', $provider->get_course_instructors( $course_id ) ), true ) ) {
				return [ 'Skipped: no longer a trainer', 'waived' ];
			}
			// PRIV-L4: the weekly dispatch skips a trainer who opted out of weekly guidance; so
			// must its retry.
			if ( EmailPrefsAjaxHandler::is_trainer_opted_out( $user_id, EmailPrefsAjaxHandler::TRAINER_WEEKLY_GUIDANCE ) ) {
				return [ 'Skipped: recipient opted out', 'waived' ];
			}
			return [ '', '' ];
		}

		if ( EmailPrefsAjaxHandler::is_opted_out( $user_id, $course_id ) ) {
			return [ 'Skipped: recipient opted out', EmailTrackingRepository::STATUS_SUPERSEDED ];
		}

		if ( null === $provider ) {
			return [ 'Skipped: no course source', 'failed' ];
		}
		if ( ! $provider->is_user_enrolled( $user_id, $course_id ) ) {
			// Q-1: access can lapse and come back (a late renewal), so the week is released, not
			// claimed. Nothing is pending for a student who is not enrolled.
			return [ 'Skipped: no longer enrolled', EmailTrackingRepository::STATUS_SUPERSEDED ];
		}

		return [ '', '' ];
	}
}
