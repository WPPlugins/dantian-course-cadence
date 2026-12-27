<?php
/**
 * Hooks the weekly WP-Cron event to the email dispatcher and runs the cron self-heal.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/EmailService.php';
// Activation holds the one enumeration of every recurring event (ensure_cron_events());
// init.php only requires it on a DB-version mismatch, so this context must require it itself.
require_once DHCC_PLUGIN_DIR . '/src/php/Activation.php';

/**
 * Cron service.
 */
final class CronService {
	/**
	 * Email service.
	 *
	 * @var EmailService
	 */
	private EmailService $email_service;

	/**
	 * Build the email service on the first handler call, not at construction.
	 *
	 * PERF-28(h): this service is constructed on every admin, AJAX and cron request only to
	 * register its cron callbacks, and EmailService builds its own graph, so the dependency is
	 * resolved when a handler runs. An uninitialized typed property is not isset().
	 *
	 * @return void
	 */
	private function boot(): void {
		if ( ! isset( $this->email_service ) ) {
			$this->email_service = new EmailService();
		}
	}

	/**
	 * Register the weekly dispatch hook and the cron self-heal.
	 *
	 * The self-heal runs on `init` at priority 20 and re-schedules any recurring event that
	 * has gone missing — a zip-replace update never fires the activation hook, and a cron
	 * array can be truncated by a cleanup plugin or a failed write. It enumerates EVERY
	 * event via Activation::ensure_cron_events() rather than just this service's own
	 * (TOOLKIT-PATTERNS 2026-07-27). This service is loaded in the cron, admin and AJAX
	 * contexts, which is where an install has the chance to repair itself.
	 */
	public function register_hooks(): void {
		add_action( 'dantian_course_cadence_weekly_guidance_dispatch', [ $this, 'handle_weekly_dispatch' ] );
		add_action( EmailService::HOOK_CONTINUE, [ $this, 'handle_dispatch_continuation' ], 10, 4 );
		add_action( 'dantian_course_cadence_session_plan_daily', [ $this, 'handle_session_plan_pass' ] );
		add_action( 'init', [ Activation::class, 'ensure_cron_events' ], 20 );
	}

	/**
	 * Dispatch weekly guidance emails.
	 *
	 * Re-anchors the recurring cron event to the configured day/time after the
	 * dispatch runs. WP core reschedules a recurring event from the moment it
	 * actually ran, so on a low-traffic site where WP-Cron fires late, the cadence
	 * would otherwise drift forward every week with no self-correction.
	 *
	 * The re-anchor sits in a `finally`: it is what keeps the schedule honest, so a
	 * dispatch that throws must not also cost the site its cadence — the next run
	 * would otherwise stay pinned to whatever late slot core last recorded.
	 * `CronScheduler::reschedule()` moves the pre-dispatch preview with the dispatch it
	 * is anchored to, so this path re-anchors both. It is not a schedule change, so the
	 * watchdog's anchor stays: a run that sent nothing or threw is still reported.
	 */
	public function handle_weekly_dispatch(): void {
		try {
			// Inside the try: a failed boot must still re-anchor the schedule in `finally`.
			$this->boot();
			$this->check_session_links();
			$this->email_service->dispatch_weekly_emails();
		} finally {
			require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CronScheduler.php';
			CronScheduler::reschedule( null, null, false );
		}
	}

	/**
	 * Run the daily session-plan pass (D-12): the session drift check (S2), then the week's trainer
	 * guidance for a trainer on "only my sessions" allocated after the weekly dispatch (a no-op
	 * until that dispatch completed).
	 */
	public function handle_session_plan_pass(): void {
		$this->boot();
		$this->check_session_links();
		$this->email_service->dispatch_session_plans();
	}

	/**
	 * The session drift check (S2, D-02′): daily and before each weekly dispatch. It only flags,
	 * so a failure must never hold up a send; the next pass tries again.
	 */
	private function check_session_links(): void {
		require_once DHCC_PLUGIN_DIR . '/src/php/services/SessionDriftService.php';
		SessionDriftService::check_before_dispatch();
	}

	/**
	 * Run the next pass of a weekly dispatch that hit its batch cap (PHP-2).
	 *
	 * Never re-anchors the recurring event: a continuation is not a weekly occurrence. The cron
	 * args are cast here because they arrive from the stored cron array.
	 *
	 * @param mixed $pass             Pass number.
	 * @param mixed $sent_so_far      Emails the earlier passes sent.
	 * @param mixed $failed_so_far    Emails the earlier passes failed.
	 * @param mixed $delivered_so_far Course ids the earlier passes delivered to.
	 */
	public function handle_dispatch_continuation( $pass = 2, $sent_so_far = 0, $failed_so_far = 0, $delivered_so_far = [] ): void {
		$this->boot();
		$this->email_service->continue_weekly_dispatch(
			(int) $pass,
			(int) $sent_so_far,
			(int) $failed_so_far,
			is_array( $delivered_so_far ) ? $delivered_so_far : []
		);
	}
}
