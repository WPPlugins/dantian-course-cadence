<?php
/**
 * Admin cadence alerts — the pre-dispatch preview and the late-dispatch watchdog.
 *
 * Two awareness emails to the admin digest recipient, gated by the same
 * `dhcc_admin_digest_enabled` switch as the post-dispatch digest so there is one
 * place to turn "tell me about the cadence" on or off:
 *
 * - **Preview** — runs `dhcc_alert_preview_lead_days` before each weekly dispatch
 *   occurrence and says what that dispatch WILL do: which courses send (and for
 *   which week), which are held for a break, which have no content authored for
 *   their week, and who is behind right now — while there is still time to act.
 * - **Watchdog** — runs daily and mails the admin when the weekly dispatch is more
 *   than a day late (WP-Cron never fired it), when it fired but never completed,
 *   or when the event is missing altogether (which it also restores).
 *
 * The 2026-09-21 mid-semester break is the motivating case: the dispatcher held
 * every course back, correctly, and nothing said so — the digest only ever went
 * out when something was sent. See records/audits/2026-09-21-debug-cadence-emails-not-sending.md.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CronScheduler.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/Logger.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/SessionAllocation.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/renderers/EmailSectionRenderer.php';
// PromptService / PendingCatchupService / EmailService are required in boot(), when a handler
// runs: the pure static logic in this file (watchdog verdict, preview timing, classify) is
// unit-guarded without a WordPress bootstrap, and those three pull in the AJAX layer.

/**
 * Dispatch alert service.
 */
final class DispatchAlertService {

	/** WP-Cron hook: pre-dispatch preview (weekly). */
	const HOOK_PREVIEW = 'dantian_course_cadence_dispatch_preview';

	/** WP-Cron hook: late-dispatch watchdog (daily). */
	const HOOK_WATCHDOG = 'dantian_course_cadence_dispatch_watchdog';

	/** Option: Unix timestamp (UTC epoch, as time()) of the last COMPLETED weekly dispatch — either exit. */
	const OPTION_LAST_COMPLETED = 'dhcc_last_dispatch_completed';

	/** Option: the occurrence timestamp the watchdog last alerted for (one alert per occurrence). */
	const OPTION_WATCHDOG_ALERTED = 'dhcc_alert_watchdog_alerted_for';

	/** Option: the dispatch timestamp the preview last went out for (one preview per occurrence). */
	const OPTION_PREVIEW_SENT_FOR = 'dhcc_alert_preview_sent_for';

	/** Option: days before the dispatch the preview goes out (0 = no preview). */
	const OPTION_PREVIEW_LEAD_DAYS = 'dhcc_alert_preview_lead_days';

	/** Default preview lead, in days. */
	const DEFAULT_PREVIEW_LEAD_DAYS = 3;

	/** Longest preview lead accepted (must stay inside one weekly cycle). */
	const MAX_PREVIEW_LEAD_DAYS = 6;

	/** Grace before a scheduled occurrence counts as late. */
	const LATE_AFTER = DAY_IN_SECONDS;

	/**
	 * Email service (recipient resolution + the shared admin send path).
	 *
	 * @var EmailService
	 */
	private EmailService $email_service;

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
	 * Initialise dependencies.
	 *
	 * @param EmailService|null    $email_service    Email service.
	 * @param TimelineService|null $timeline_service Timeline service.
	 * @param PromptService|null   $prompt_service   Prompt service.
	 */
	public function __construct( ?EmailService $email_service = null, ?TimelineService $timeline_service = null, ?PromptService $prompt_service = null ) {
		// Store only what was injected; the defaults are built by boot() when a handler runs
		// (PERF-28h: this service is constructed on every admin, AJAX and cron request).
		if ( null !== $email_service ) {
			$this->email_service = $email_service;
		}
		if ( null !== $timeline_service ) {
			$this->timeline_service = $timeline_service;
		}
		if ( null !== $prompt_service ) {
			$this->prompt_service = $prompt_service;
		}
	}

	/**
	 * Load the handler dependencies and build any that were not injected.
	 *
	 * Called first by every instance method that uses them. An uninitialized typed property is
	 * not isset(), so an injected instance is kept and only a missing one is built.
	 *
	 * @return void
	 */
	private function boot(): void {
		require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptService.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/services/PendingCatchupService.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/services/EmailService.php';
		if ( ! isset( $this->email_service ) ) {
			$this->email_service = new EmailService();
		}
		if ( ! isset( $this->timeline_service ) ) {
			$this->timeline_service = new TimelineService();
		}
		if ( ! isset( $this->prompt_service ) ) {
			$this->prompt_service = new PromptService();
		}
	}

	/**
	 * Register cron callbacks.
	 *
	 * These two events are NOT ensured here. A per-feature `init` ensure only heals the
	 * events the feature that happens to be loaded knows about — the weekly dispatch, the
	 * money path, was left out of it. The single enumeration in
	 * `Activation::ensure_cron_events()` covers every recurring event the plugin registers
	 * and is what runs on `init` (TOOLKIT-PATTERNS 2026-07-27); `schedule()` below stays
	 * public because that enumeration calls it.
	 */
	public function register_hooks(): void {
		add_action( self::HOOK_PREVIEW, [ $this, 'handle_preview' ] );
		add_action( self::HOOK_WATCHDOG, [ $this, 'handle_watchdog' ] );
	}

	// ── Scheduling ─────────────────────────────────────────────────────────────

	/**
	 * Schedule both events if they are not already scheduled (activation + init).
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK_WATCHDOG ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK_WATCHDOG );
		}
		// Cron array first: it's already autoloaded, while the lead option may not exist
		// until Settings → Emails is saved once, so checking it first risks an extra read.
		if ( ! wp_next_scheduled( self::HOOK_PREVIEW ) && self::preview_lead_days() > 0 ) {
			wp_schedule_event( self::next_preview_timestamp(), 'weekly', self::HOOK_PREVIEW );
		}
	}

	/**
	 * Unschedule both events (deactivation / uninstall).
	 */
	public static function unschedule(): void {
		wp_unschedule_hook( self::HOOK_PREVIEW );
		wp_unschedule_hook( self::HOOK_WATCHDOG );
	}

	/**
	 * Re-anchor the preview to the current dispatch schedule and lead setting.
	 *
	 * Called after each preview run (WP core reschedules from when it actually ran —
	 * the ADV-1 drift, applied here) and whenever the dispatch day/time or the lead
	 * setting changes. A lead of 0 removes the event.
	 */
	public static function reschedule_preview(): void {
		wp_unschedule_hook( self::HOOK_PREVIEW );
		// Checked only on the path that schedules. During a deactivation that is clearing this
		// event, an in-flight preview run must not re-arm it.
		if ( self::preview_lead_days() > 0 && ! CronScheduler::deactivating() ) {
			wp_schedule_event( self::next_preview_timestamp(), 'weekly', self::HOOK_PREVIEW );
		}
	}

	/**
	 * When a weekly dispatch last completed (Unix time), or 0 when never recorded. Readers outside
	 * this class use it; EmailService's two dispatch exits are the only writers.
	 */
	public static function last_completed(): int {
		return (int) get_option( self::OPTION_LAST_COMPLETED, 0 );
	}

	/**
	 * The configured preview lead in days, clamped to 0…MAX.
	 *
	 * @return int
	 */
	public static function preview_lead_days(): int {
		return self::sanitize_lead_days( get_option( self::OPTION_PREVIEW_LEAD_DAYS, self::DEFAULT_PREVIEW_LEAD_DAYS ) );
	}

	/**
	 * Settings sanitize callback for the lead-days option.
	 *
	 * @param mixed $value Raw value.
	 * @return int 0…MAX_PREVIEW_LEAD_DAYS.
	 */
	public static function sanitize_lead_days( $value ): int {
		return max( 0, min( self::MAX_PREVIEW_LEAD_DAYS, (int) $value ) );
	}

	/**
	 * Next preview moment: the next dispatch occurrence minus the lead, pushed a week
	 * out when that moment has already passed.
	 *
	 * @return int Unix timestamp.
	 */
	private static function next_preview_timestamp(): int {
		return self::preview_timestamp( CronScheduler::get_next_timestamp(), self::preview_lead_days(), time() );
	}

	/**
	 * Pure form of next_preview_timestamp() for the unit guard.
	 *
	 * @param int $dispatch_ts Next dispatch occurrence (Unix).
	 * @param int $lead_days   Lead in days.
	 * @param int $now_ts      Now (Unix).
	 * @return int Unix timestamp strictly after $now_ts.
	 */
	public static function preview_timestamp( int $dispatch_ts, int $lead_days, int $now_ts ): int {
		// Calendar arithmetic in the site timezone, so the preview keeps the dispatch's
		// wall-clock time across a DST change (a fixed-seconds day would drift an hour).
		$candidate = ( new \DateTimeImmutable( '@' . $dispatch_ts ) )
			->setTimezone( wp_timezone() )
			->modify( '-' . $lead_days . ' days' );
		while ( $candidate->getTimestamp() <= $now_ts ) {
			$candidate = $candidate->modify( '+1 week' );
		}
		return $candidate->getTimestamp();
	}

	// ── Watchdog ───────────────────────────────────────────────────────────────

	/**
	 * Decide whether the weekly dispatch is healthy — pure, for the unit guard.
	 *
	 * @param int|false $next_run_ts            wp_next_scheduled() for the dispatch hook.
	 * @param int       $now_ts                 Now (Unix).
	 * @param int|null  $last_completed_ts      OPTION_LAST_COMPLETED, or null when never recorded.
	 * @param int       $previous_occurrence_ts The most recent scheduled occurrence at or before now.
	 * @param int|null  $schedule_anchored_ts   CronScheduler::OPTION_SCHEDULE_ANCHORED_AT, or null when
	 *                                          never recorded. An occurrence before this moment predates
	 *                                          the schedule in force and is never judged `incomplete`.
	 * @return string 'ok' | 'unscheduled' | 'overdue' | 'incomplete'.
	 */
	public static function watchdog_verdict( $next_run_ts, int $now_ts, ?int $last_completed_ts, int $previous_occurrence_ts, ?int $schedule_anchored_ts = null ): string {
		if ( ! $next_run_ts ) {
			return 'unscheduled';
		}
		if ( $next_run_ts + self::LATE_AFTER < $now_ts ) {
			return 'overdue'; // WP-Cron never fired the occurrence; the event still points at it.
		}
		if (
			null !== $last_completed_ts
			&& $previous_occurrence_ts + self::LATE_AFTER < $now_ts
			&& $last_completed_ts < $previous_occurrence_ts
			&& ( null === $schedule_anchored_ts || $previous_occurrence_ts >= $schedule_anchored_ts )
		) {
			return 'incomplete'; // The event advanced past an occurrence that never recorded completion.
		}
		return 'ok';
	}

	/**
	 * Daily check; one alert per missed occurrence.
	 */
	public function handle_watchdog(): void {
		try {
			$this->boot();
			$this->run_watchdog();
		} catch ( \Throwable $e ) {
			// An awareness email must never take the site down with it.
			Logger::log_error( 'dispatch watchdog failed', [ 'error' => $e->getMessage() ] );
		}
	}

	/**
	 * The watchdog body (see handle_watchdog()).
	 *
	 * Repair before reporting: the health check and the `unscheduled` restore run on every
	 * install, and only the EMAIL is gated on a configured recipient. The recipient gate used
	 * to sit at the top, so on the default install (`dhcc_admin_digest_enabled` unset) the daily
	 * watchdog returned immediately and a dropped dispatch event — after a zip-replace update,
	 * a corrupted cron array, or a cleanup plugin — was never restored. Restoring the plugin's
	 * own event sends nothing, so the "no unexpected email" decision does not reach it.
	 */
	private function run_watchdog(): void {
		$tz      = wp_timezone();
		$now     = new \DateTimeImmutable( 'now', $tz );
		$prev    = CronScheduler::previous_occurrence( $now, CronScheduler::get_dispatch_day(), CronScheduler::get_dispatch_time() );
		$next    = wp_next_scheduled( CronScheduler::HOOK );
		$last    = get_option( self::OPTION_LAST_COMPLETED, 0 );
		$last_ts = $last ? (int) $last : null;

		$verdict = self::watchdog_verdict( $next, $now->getTimestamp(), $last_ts, $prev->getTimestamp(), (int) get_option( CronScheduler::OPTION_SCHEDULE_ANCHORED_AT, 0 ) ?: null );
		if ( 'ok' === $verdict ) {
			return;
		}

		// Restore a missing event BEFORE the one-alert-per-occurrence check, so a failed
		// restore is retried daily even though the admin is told only once.
		$restored = false;
		if ( 'unscheduled' === $verdict ) {
			if ( CronScheduler::deactivating() ) {
				// The event is missing because the plugin is being deactivated: no re-anchor, no alert.
				return;
			}
			CronScheduler::schedule();
			$restored = (bool) wp_next_scheduled( CronScheduler::HOOK );
		}

		// Nobody to tell. The repair above has already happened; record the verdict so the
		// state is recoverable from the log, and leave OPTION_WATCHDOG_ALERTED untouched so
		// the alert still goes out for this occurrence if a recipient is configured later.
		$recipient = $this->email_service->admin_alert_recipient();
		if ( '' === $recipient ) {
			Logger::log_warning(
				'dispatch watchdog: no recipient configured',
				[
					'verdict'  => $verdict,
					'restored' => $restored,
				]
			);
			return;
		}

		// One alert per occurrence: key on what is late, not on the day the watchdog ran.
		$key = 'overdue' === $verdict ? (int) $next : $prev->getTimestamp();
		if ( (int) get_option( self::OPTION_WATCHDOG_ALERTED, 0 ) === $key ) {
			return;
		}

		$fmt   = static fn( int $ts ): string => wp_date( 'D j M Y, H:i', $ts );
		$lines = [];
		switch ( $verdict ) {
			case 'unscheduled':
				$lines[] = __( 'The weekly guidance dispatch event was not scheduled at all, so no guidance would have gone out.', 'dantian-course-cadence' );
				$lines[] = $restored
					? __( 'It has been re-scheduled automatically; the next run is shown below.', 'dantian-course-cadence' )
					: __( 'Re-scheduling it automatically failed — deactivate and reactivate the plugin to re-register it.', 'dantian-course-cadence' );
				break;
			case 'overdue':
				$lines[] = sprintf(
					/* translators: %s: the scheduled date/time that has passed */
					__( 'The weekly guidance dispatch scheduled for %s has not run. It is more than a day late.', 'dantian-course-cadence' ),
					$fmt( (int) $next )
				);
				$lines[] = __( 'WordPress runs scheduled tasks only when the site receives visits, so a quiet site can miss its slot. Loading any page on the site normally triggers the overdue run; a system cron pointed at wp-cron.php removes the dependence on traffic.', 'dantian-course-cadence' );
				break;
			default:
				$lines[] = sprintf(
					/* translators: 1: the occurrence that should have completed, 2: when a dispatch last completed */
					__( 'The weekly guidance dispatch for %1$s never recorded completion (last completed dispatch: %2$s). It stopped part-way, or another dispatch was still running when it started. Some students may not have received this week\'s guidance.', 'dantian-course-cadence' ),
					$fmt( $prev->getTimestamp() ),
					$last_ts ? $fmt( $last_ts ) : __( 'never', 'dantian-course-cadence' )
				);
				$lines[] = __( 'Check Course Cadence → Email Delivery for that week\'s sends and the debug log for a fatal error around that time; "Trigger weekly dispatch now" is safe either way — already-delivered guidance is never re-sent.', 'dantian-course-cadence' );
		}
		$scheduled = (int) wp_next_scheduled( CronScheduler::HOOK );
		$lines[]   = $scheduled > 0 && $scheduled <= $now->getTimestamp()
			// A3: the event still holds the time that was missed, which is not a next run.
			/* translators: %s: date and time of the next regular weekly run */
			? sprintf( __( 'The next regular run is %s.', 'dantian-course-cadence' ), $fmt( CronScheduler::get_next_timestamp() ) )
			/* translators: %s: next scheduled run, or "none" */
			: sprintf( __( 'Next scheduled run: %s.', 'dantian-course-cadence' ), $scheduled > 0 ? $fmt( $scheduled ) : __( 'none', 'dantian-course-cadence' ) );

		$body = '';
		foreach ( $lines as $line ) {
			$body .= '<p>' . esc_html( $line ) . '</p>';
		}
		$body .= '<p>' . sprintf(
			/* translators: %s: link to Site Health */
			esc_html__( 'Site Health also reports the cadence schedule: %s', 'dantian-course-cadence' ),
			'<a href="' . esc_url( admin_url( 'site-health.php' ) ) . '">' . esc_html__( 'Tools → Site Health', 'dantian-course-cadence' ) . '</a>'
		) . '</p>';

		$heading = __( 'Course Cadence: the weekly guidance dispatch is late', 'dantian-course-cadence' );
		$sent    = $this->email_service->send_admin_email( $heading, $heading, $body );

		// Mark the occurrence alerted only once the email went out: a failed send leaves it
		// unmarked so tomorrow's run tries again. The repair above is idempotent, so a retry
		// repeats only the email.
		if ( $sent ) {
			update_option( self::OPTION_WATCHDOG_ALERTED, $key, false );
		}
		Logger::log_warning(
			'dispatch watchdog alerted',
			[
				'verdict'  => $verdict,
				'next_run' => $next ? gmdate( 'Y-m-d H:i:s', (int) $next ) : null,
				'sent'     => $sent,
				'restored' => $restored,
			]
		);
	}

	// ── Preview ────────────────────────────────────────────────────────────────

	/**
	 * Classify what the dispatch at $dispatch_at will do with one course — pure given
	 * the timeline row and a prompt counter, for the unit guard.
	 *
	 * @param array|null      $timeline       Active or not-yet-started timeline row at $dispatch_at, or null.
	 * @param string          $dispatch_at    Site-local datetime of the dispatch (Y-m-d H:i:s).
	 * @param TimelineService $timelines      Week math.
	 * @param callable        $prompt_count   fn( int $timeline_id, int $week ): int — that week's prompts, every audience: the
	 *                                        weekly loop holds a week back only when it has none (a trainer-only week sends).
	 * @return array{status:string, week:int, detail:string} status: sends | rolling | break | paused | no_timeline | not_started (detail: start date) | no_content.
	 */
	public static function classify( ?array $timeline, string $dispatch_at, TimelineService $timelines, callable $prompt_count ): array {
		if ( ! $timeline ) {
			return [
				'status' => 'no_timeline',
				'week'   => 0,
				'detail' => '',
			];
		}
		$meta = json_decode( $timeline['meta'] ?? '{}', true );
		$meta = is_array( $meta ) ? $meta : [];
		if ( ! empty( $meta['email_paused'] ) ) {
			return [
				'status' => 'paused',
				'week'   => 0,
				'detail' => '',
			];
		}
		$break = TimelineService::break_at( $timeline, substr( $dispatch_at, 0, 10 ) );
		if ( null !== $break ) {
			return [
				'status' => 'break',
				'week'   => 0,
				'detail' => (string) ( $break['name'] ?? '' ),
			];
		}
		$week = $timelines->calculate_week_number( $timeline, $dispatch_at );
		if ( $week < 1 ) {
			// ADV-01: the detail is the start date (Y-m-d), which the preview shows.
			return [
				'status' => 'not_started',
				'week'   => 0,
				'detail' => substr( (string) ( $timeline['start_date'] ?? '' ), 0, 10 ),
			];
		}
		if ( TimelineService::is_rolling( $timeline ) ) {
			// A rolling cohort has no shared week: each student is in their own personal week.
			return [
				'status' => 'rolling',
				'week'   => 0,
				'detail' => '',
			];
		}
		$count = (int) $prompt_count( (int) $timeline['id'], $week );
		if ( $count < 1 ) {
			return [
				'status' => 'no_content',
				'week'   => $week,
				'detail' => '',
			];
		}
		return [
			'status' => 'sends',
			'week'   => $week,
			'detail' => (string) $count,
		];
	}

	/**
	 * Sort every course by what a dispatch run at $dispatch_at would do with it.
	 *
	 * The one rule behind both the admin preview email (at the next dispatch time) and the
	 * Emails page's "Trigger weekly dispatch now" confirmation (at the current time), so the
	 * two cannot drift. Read-only: it sends nothing and records nothing.
	 *
	 * With `$with_delivery`, a fixed-timeline class that would send is checked against the
	 * recipient ledger through the weekly loop's own owed-prompt predicate
	 * (EmailService::owed_prompts_for_entry(), RF-06): when it has recipients and every one of
	 * them already holds the week's prompts, it moves to `up_to_date`. The preview and the
	 * Trigger-now confirmation both ask for it.
	 *
	 * @param string $dispatch_at   Site-local datetime of the dispatch (Y-m-d H:i:s).
	 * @param bool   $with_delivery Also sort out classes whose recipients already hold the week (adds the `up_to_date` group)
	 *                              and classes whose week nobody can receive (adds the `no_recipients` group, D-39).
	 * @return array<string, list<array{title:string, status:string, week:int, detail:string, owed_trainers?:list<int>, notice_only?:list<int>, routing?:string[], trainer_week?:int, trainer_count?:int}>> Rows keyed by status: sends, rolling, no_content, break, paused, not_started (and up_to_date and no_recipients with `$with_delivery`). A course with no timeline is left out. With `$with_delivery`, a `sends` row also carries `owed_trainers` (the trainer ids the weekly loop owes) and `routing` (the session-routing lines, D-04/D-14; none when not session-linked), and a `rolling` row `trainer_week` and `trainer_count` (the week its trainers are owed and how many are owed it; absent when none is).
	 */
	public function dispatch_plan( string $dispatch_at, bool $with_delivery = false ): array {
		$this->boot();
		$provider = Providers\LmsProviderRegistry::active();
		$courses  = [];
		foreach ( $provider?->get_courses() ?? [] as $row ) {
			$courses[] = CourseRef::from_provider_row( $row );
		}

		$ids = array_map( static fn( CourseRef $c ): int => (int) $c->ID, $courses );
		// ADV-01: the one display-timeline rule the dispatch reads. An active row is classified
		// as the dispatch will treat it; an upcoming one is handed over too, so classify()
		// reports it as not started. An ended one is left out, as "no timeline".
		$timelines = [];
		foreach ( $this->timeline_service->resolve_display_timelines( $ids, $dispatch_at ) as $course_id => $resolution ) {
			if ( 'ended' !== $resolution['status'] ) {
				$timelines[ $course_id ] = $resolution['timeline'];
			}
		}

		// PHP-A8: pre-compute the week each non-rolling timeline lands on and batch the
		// prompt read in one call, instead of classify()'s per-course counter querying
		// once per course. calculate_week_number() is pure over ( $timeline, $dispatch_at ),
		// the same two arguments classify() itself calls it with, so recomputing it here
		// yields the identical week — no drift risk.
		$weeks_by_timeline = [];
		foreach ( $timelines as $timeline ) {
			$timeline_id = (int) $timeline['id'];
			if ( TimelineService::is_rolling( $timeline ) || isset( $weeks_by_timeline[ $timeline_id ] ) ) {
				continue;
			}
			$week = $this->timeline_service->calculate_week_number( $timeline, $dispatch_at );
			if ( $week < 1 ) {
				continue;
			}
			$weeks_by_timeline[ $timeline_id ] = $week;
		}

		$prompt_counts = [];
		if ( ! empty( $weeks_by_timeline ) ) {
			$pairs = [];
			foreach ( $weeks_by_timeline as $timeline_id => $week ) {
				// Both audiences: the weekly loop sends a week that has any prompt, so a week with
				// trainer prompts only (a session plan or a notice) is not "no content".
				foreach ( [ 'student', 'trainer' ] as $audience ) {
					$pairs[] = [
						'timeline_id' => $timeline_id,
						'week'        => $week,
						'audience'    => $audience,
					];
				}
			}
			// get_prompts_for_timeline_weeks() groups rows by their OWN audience (each pair matches
			// its audience or 'both'; one query returns each row once), so the week's rows are split
			// across the "_student", "_trainer" and "_both" keys and are summed (LEARNING-LOG 2026-07-05).
			$prompt_groups = $this->prompt_service->get_prompts_for_timeline_weeks( $pairs );
			foreach ( $weeks_by_timeline as $timeline_id => $week ) {
				$prompt_counts[ "{$timeline_id}:{$week}" ] =
					count( $prompt_groups[ "{$timeline_id}_{$week}_student" ] ?? [] )
					+ count( $prompt_groups[ "{$timeline_id}_{$week}_trainer" ] ?? [] )
					+ count( $prompt_groups[ "{$timeline_id}_{$week}_both" ] ?? [] );
			}
		}

		// classify() calls the counter only for a non-rolling timeline whose week is >= 1,
		// and those are exactly the pairs pre-computed into $prompt_counts above.
		$counter = static function ( int $timeline_id, int $week ) use ( $prompt_counts ): int {
			return $prompt_counts[ "{$timeline_id}:{$week}" ] ?? 0;
		};

		$groups = [
			'sends'       => [],
			'rolling'     => [],
			'no_content'  => [],
			'break'       => [],
			'paused'      => [],
			'not_started' => [],
		];
		if ( $with_delivery ) {
			$groups['up_to_date']    = [];
			$groups['no_recipients'] = [];
		}
		foreach ( $courses as $course ) {
			$r = self::classify( $timelines[ (int) $course->ID ] ?? null, $dispatch_at, $this->timeline_service, $counter );
			if ( $with_delivery && 'sends' === $r['status'] ) {
				$owed = [];
				if ( $this->recipients_hold_the_week( $course, $timelines[ (int) $course->ID ], $r['week'], $dispatch_at, $provider, $owed ) ) {
					$r['status'] = 'up_to_date';
				} else {
					// D-39: the week has content but nobody can receive it (no member, everyone opted
					// out, or a trainer-only week with no trainer reached): it will send nothing.
					if ( 0 === (int) $owed['held'] && empty( $owed['owed'] ) ) {
						$r['status'] = 'no_recipients';
					}
					// D-04: the trainers the weekly loop will owe, from its own predicate, and the
					// session routing behind them (D-14 warns of a plan arriving after its session).
					$r['owed_trainers'] = $owed['route']['owed_trainers'];
					$r['notice_only']   = $owed['route']['notice_only'] ?? [];
					$r['routing']       = SessionAllocation::admin_lines( $owed['route'], $owed['trainer_count'] );
				}
			}
			// A rolling class's students share no week, but its trainers are mailed the timeline's own.
			if ( $with_delivery && 'rolling' === $r['status'] ) {
				$r += $this->rolling_trainers_owed( $course, $timelines[ (int) $course->ID ], $dispatch_at, $provider );
			}
			// Finished / not-yet-created timelines are the normal majority; not news. A
			// not-started timeline is: the admin is told the class is waiting and when it begins.
			if ( 'no_timeline' === $r['status'] ) {
				continue;
			}
			$groups[ $r['status'] ][] = [ 'title' => (string) $course->post_title ] + $r;
		}

		return $groups;
	}

	/**
	 * The week a dispatch would mail a rolling class's trainers, and how many of them it owes.
	 *
	 * Reads the weekly loop's own predicate (EmailService::owed_prompts_for_entry()), so a trainer who
	 * opted out or already has the week is not counted. The students are left
	 * out: each is in their own week, and this answers for the trainers alone.
	 *
	 * @param CourseRef   $course      Class.
	 * @param array       $timeline    Its rolling timeline row at $dispatch_at.
	 * @param string      $dispatch_at Site-local datetime of the dispatch.
	 * @param object|null $provider    Active LMS provider.
	 * @return array{}|array{trainer_week:int, trainer_count:int} Empty when no trainer is owed anything.
	 */
	private function rolling_trainers_owed( CourseRef $course, array $timeline, string $dispatch_at, ?object $provider ): array {
		$trainer_ids = $this->email_service->get_users_for_course( (int) $course->ID, 'trainer' );
		if ( empty( $trainer_ids ) ) {
			return [];
		}
		// The opt-out checks read user meta: one query for the class's trainers, not one each.
		update_meta_cache( 'user', $trainer_ids );
		$week = $this->timeline_service->calculate_week_number( $timeline, $dispatch_at );
		$owed = $this->email_service->owed_prompts_for_entry(
			[
				'course'      => $course,
				'timeline_id' => (int) $timeline['id'],
				'timeline'    => $timeline,
				'is_rolling'  => true,
				'week'        => $week,
				'all_prompts' => $this->prompt_service->get_prompts_for_timeline_week( (int) $timeline['id'], $week ),
				'student_ids' => [],
				'trainer_ids' => $trainer_ids,
			],
			$provider,
			$dispatch_at
		)['owed'];

		return empty( $owed ) ? [] : [
			'trainer_week'  => $week,
			'trainer_count' => count( $owed ),
		];
	}

	/**
	 * "week 2 goes to 3 trainers", for a rolling row that carries it.
	 *
	 * One sentence for the preview email and the Trigger-now dialog.
	 *
	 * @param array<string, mixed> $row A `rolling` row of dispatch_plan().
	 * @return string '' when no trainer is owed anything.
	 */
	public static function rolling_trainers_label( array $row ): string {
		$count = (int) ( $row['trainer_count'] ?? 0 );
		if ( $count < 1 ) {
			return '';
		}
		return sprintf(
			/* translators: 1: week number, 2: number of trainers */
			_n( 'week %1$d goes to %2$d trainer', 'week %1$d goes to %2$d trainers', $count, 'dantian-course-cadence' ),
			(int) $row['trainer_week'],
			$count
		);
	}

	/**
	 * Whether a fixed-timeline class has delivered its week: nobody is owed a prompt and at least
	 * one recipient already holds the week's prompts.
	 *
	 * Reads the weekly loop's own predicate (EmailService::owed_prompts_for_entry(), RF-06), never
	 * a copy of it, so session routing is included (D-04). "Nothing owed" alone is not "already
	 * sent": with no recipient, every student opted out, or only trainers and no trainer prompt,
	 * nothing was ever sent, so it is not "already sent": dispatch_plan() lists it as `no_recipients`
	 * (D-39) from the `held` and `owed` this fills in.
	 *
	 * @param CourseRef   $course      Class.
	 * @param array       $timeline    Its timeline row at $dispatch_at.
	 * @param int         $week        Week the dispatch lands on.
	 * @param string      $dispatch_at Site-local datetime of the dispatch.
	 * @param object|null $provider    Active LMS provider.
	 * @param array       $owed        Out: the predicate's answer (owed, held, route) plus `trainer_count`.
	 */
	private function recipients_hold_the_week( CourseRef $course, array $timeline, int $week, string $dispatch_at, ?object $provider, array &$owed = [] ): bool {
		$timeline_id = (int) $timeline['id'];
		$student_ids = $this->email_service->get_users_for_course( (int) $course->ID, 'student' );
		$trainer_ids = $this->email_service->get_users_for_course( (int) $course->ID, 'trainer' );
		$everyone    = array_values( array_unique( array_merge( $student_ids, $trainer_ids ) ) );
		if ( ! empty( $everyone ) ) {
			// The opt-out checks read user meta: one query for the roster, not one per user.
			update_meta_cache( 'user', $everyone );
		}
		$result = $this->email_service->owed_prompts_for_entry(
			[
				'course'      => $course,
				'timeline_id' => $timeline_id,
				'timeline'    => $timeline,
				'is_rolling'  => false,
				'week'        => $week,
				'prompts'     => $this->prompt_service->get_prompts_for_timeline_week( $timeline_id, $week ),
				'student_ids' => $student_ids,
				'trainer_ids' => $trainer_ids,
			],
			$provider,
			$dispatch_at
		);

		$owed = $result + [ 'trainer_count' => count( $trainer_ids ) ];

		return $result['held'] > 0 && empty( $result['owed'] );
	}

	/**
	 * Send the preview of the next dispatch.
	 */
	public function handle_preview(): void {
		try {
			$this->boot();
			$recipient = $this->email_service->admin_alert_recipient();
			if ( '' === $recipient || self::preview_lead_days() < 1 ) {
				return;
			}

			$dispatch_ts = CronScheduler::get_next_timestamp();

			// One preview per occurrence: a "Run now" or an overlapping cron spawn must not mail
			// it again. The marker is written only after a delivered send (below), so a failed
			// mail is retried; a changed dispatch day or time is a new occurrence. The finally
			// block still re-anchors the schedule.
			if ( (int) get_option( self::OPTION_PREVIEW_SENT_FOR, 0 ) === $dispatch_ts ) {
				return;
			}

			$dispatch_at = wp_date( 'Y-m-d H:i:s', $dispatch_ts );
			$groups      = $this->dispatch_plan( $dispatch_at, true );

			$totals = ( new PendingCatchupService() )->get_pending_totals();

			$body  = self::preview_section( __( 'Will send', 'dantian-course-cadence' ), $groups['sends'], 'sends' );
			$body .= self::preview_section( __( 'Already sent for this week — every recipient has it', 'dantian-course-cadence' ), $groups['up_to_date'], 'up_to_date' );
			$body .= self::preview_section( __( 'No recipients — the week has content but nobody can receive it, so nothing will be sent', 'dantian-course-cadence' ), $groups['no_recipients'], 'no_recipients' );
			$body .= self::preview_section( __( 'Rolling cohorts — each student receives their own week', 'dantian-course-cadence' ), $groups['rolling'], 'rolling' );
			$body .= self::preview_section( __( 'No content authored for their week — nothing will be sent', 'dantian-course-cadence' ), $groups['no_content'], 'no_content' );
			$body .= self::preview_section( __( 'Held for a scheduled break', 'dantian-course-cadence' ), $groups['break'], 'break' );
			$body .= self::preview_section( __( 'Email dispatch paused', 'dantian-course-cadence' ), $groups['paused'], 'paused' );
			$body .= self::preview_section( __( 'Not started yet', 'dantian-course-cadence' ), $groups['not_started'], 'not_started' );
			$body .= EmailService::behind_totals_html( $totals, 'h2' );

			$heading = sprintf(
				/* translators: %s: dispatch date */
				__( 'Cadence preview for %s', 'dantian-course-cadence' ),
				wp_date( 'l j F', $dispatch_ts )
			);
			// Each subject count mirrors the body section of the same name, so "sending" is the
			// "Will send" list alone and rolling cohorts, which have their own section, are
			// counted apart. The rolling term is left out when there is none.
			$sending_count = count( $groups['sends'] );
			$rolling_count = count( $groups['rolling'] );
			$sent_count    = count( $groups['up_to_date'] );
			$no_content    = count( $groups['no_content'] );
			$on_break      = count( $groups['break'] );
			$behind        = (int) $totals['total_students'];
			$date_label    = wp_date( 'D j M', $dispatch_ts );
			// The rolling and "already sent" terms are left out when there are none, so the
			// common subject reads as it always has.
			if ( $rolling_count > 0 && $sent_count > 0 ) {
				$subject = sprintf(
					/* translators: 1: dispatch date, 2: courses sending, 3: courses already sent for the week, 4: rolling cohorts, 5: courses without content, 6: courses on break, 7: students behind */
					__( 'Cadence preview for %1$s: %2$d sending, %3$d already sent, %4$d rolling, %5$d without content, %6$d on break, %7$d behind', 'dantian-course-cadence' ),
					$date_label,
					$sending_count,
					$sent_count,
					$rolling_count,
					$no_content,
					$on_break,
					$behind
				);
			} elseif ( $rolling_count > 0 ) {
				$subject = sprintf(
					/* translators: 1: dispatch date, 2: courses sending, 3: rolling cohorts, 4: courses without content, 5: courses on break, 6: students behind */
					__( 'Cadence preview for %1$s: %2$d sending, %3$d rolling, %4$d without content, %5$d on break, %6$d behind', 'dantian-course-cadence' ),
					$date_label,
					$sending_count,
					$rolling_count,
					$no_content,
					$on_break,
					$behind
				);
			} elseif ( $sent_count > 0 ) {
				$subject = sprintf(
					/* translators: 1: dispatch date, 2: courses sending, 3: courses already sent for the week, 4: courses without content, 5: courses on break, 6: students behind */
					__( 'Cadence preview for %1$s: %2$d sending, %3$d already sent, %4$d without content, %5$d on break, %6$d behind', 'dantian-course-cadence' ),
					$date_label,
					$sending_count,
					$sent_count,
					$no_content,
					$on_break,
					$behind
				);
			} else {
				$subject = sprintf(
					/* translators: 1: dispatch date, 2: courses sending, 3: courses without content, 4: courses on break, 5: students behind */
					__( 'Cadence preview for %1$s: %2$d sending, %3$d without content, %4$d on break, %5$d behind', 'dantian-course-cadence' ),
					$date_label,
					$sending_count,
					$no_content,
					$on_break,
					$behind
				);
			}

			// D-39: the count is added only when there is one, so the common subject is unchanged.
			$no_recipients = count( $groups['no_recipients'] );
			if ( $no_recipients > 0 ) {
				$subject .= sprintf(
					/* translators: %d: classes whose week has content but no one to receive it */
					_n( ' (%d with no recipients)', ' (%d with no recipients)', $no_recipients, 'dantian-course-cadence' ),
					$no_recipients
				);
			}

			$sent = $this->email_service->send_admin_email( $subject, $heading, $body );
			if ( $sent ) {
				update_option( self::OPTION_PREVIEW_SENT_FOR, $dispatch_ts, false );
			}
			Logger::log_info(
				'dispatch preview sent',
				[
					'dispatch_at'   => $dispatch_at,
					'sends'         => $sending_count,
					'rolling'       => $rolling_count,
					'up_to_date'    => $sent_count,
					'no_recipients' => $no_recipients,
					'no_content'    => count( $groups['no_content'] ),
					'break'         => count( $groups['break'] ),
					'behind'        => (int) $totals['total_students'],
					'sent'          => $sent,
				]
			);
		} catch ( \Throwable $e ) {
			// An awareness email must never take the site down with it.
			Logger::log_error( 'dispatch preview failed', [ 'error' => $e->getMessage() ] );
		} finally {
			self::reschedule_preview();
		}
	}

	/**
	 * One preview section as a callout with a list; empty groups render nothing.
	 *
	 * @param string $title  Section title.
	 * @param array  $rows   Rows from classify() plus 'title'.
	 * @param string $status Group status, drives the per-row detail.
	 * @return string HTML.
	 */
	private static function preview_section( string $title, array $rows, string $status ): string {
		if ( empty( $rows ) ) {
			return '';
		}
		$items = '';
		foreach ( $rows as $row ) {
			switch ( $status ) {
				case 'sends':
					/* translators: %d: number of prompts */
					$prompts = sprintf( _n( '%d prompt', '%d prompts', (int) $row['detail'], 'dantian-course-cadence' ), (int) $row['detail'] );
					/* translators: 1: week number, 2: e.g. "3 prompts" */
					$detail = sprintf( __( 'week %1$d, %2$s', 'dantian-course-cadence' ), $row['week'], $prompts );
					break;
				case 'up_to_date':
				case 'no_recipients':
				case 'no_content':
					/* translators: %d: week number */
					$detail = sprintf( __( 'week %d', 'dantian-course-cadence' ), $row['week'] );
					break;
				case 'rolling':
					$detail = self::rolling_trainers_label( $row );
					break;
				case 'break':
					$detail = $row['detail'];
					break;
				case 'not_started':
					$start  = strtotime( (string) $row['detail'] );
					$detail = false !== $start ? date_i18n( get_option( 'date_format' ), $start ) : '';
					break;
				default:
					$detail = '';
			}
			// D-04/D-14: a session-linked class says who gets the trainer guidance, and warns of a
			// plan that arrives after its session.
			$routing = '';
			if ( ! empty( $row['routing'] ) ) {
				$routing = '<ul>' . implode( '', array_map( static fn( $line ): string => '<li>' . esc_html( (string) $line ) . '</li>', $row['routing'] ) ) . '</ul>';
			}
			if ( '' !== $detail ) {
				/* translators: 1: course title, 2: detail (week and prompt count, break name, or start date) */
				$items .= '<li>' . sprintf( __( '%1$s — %2$s', 'dantian-course-cadence' ), esc_html( $row['title'] ), esc_html( $detail ) ) . $routing . '</li>';
			} else {
				$items .= '<li>' . esc_html( $row['title'] ) . $routing . '</li>';
			}
		}
		/* translators: 1: label, 2: count */
		return EmailSectionRenderer::callout_block( sprintf( __( '%1$s (%2$d)', 'dantian-course-cadence' ), $title, count( $rows ) ), '<ul>' . $items . '</ul>', 'h2' );
	}
}
