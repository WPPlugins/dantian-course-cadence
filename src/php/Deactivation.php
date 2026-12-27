<?php
/**
 * Handles deactivation cleanup (unscheduling cron jobs).
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Deactivation.
 */
final class Deactivation {
	/**
	 * Run.
	 */
	public static function run(): void {
		// First: every unschedule below is its own write of the `cron` option and core writes
		// `active_plugins` last, so a request in flight sees the plugin active and re-arms the
		// events from its init self-heal unless it finds this marker.
		require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CronScheduler.php';
		CronScheduler::mark_deactivating();

		self::unschedule_cron();
	}

	/**
	 * Unschedule cron.
	 */
	private static function unschedule_cron(): void {
		require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CronScheduler.php';
		CronScheduler::unschedule();
		wp_unschedule_hook( CronScheduler::SESSION_PLAN_HOOK );

		// The hourly email-retry queue is scheduled on activation — clear it too,
		// or it orphans on deactivation (uninstall.php clears it, but uninstall only
		// runs on delete-with-data-removal, not on a plain deactivate).
		require_once DHCC_PLUGIN_DIR . '/src/php/services/EmailRetryService.php';
		EmailRetryService::unschedule();

		require_once DHCC_PLUGIN_DIR . '/src/php/services/PrivacyService.php';
		PrivacyService::unschedule_cleanup();

		require_once DHCC_PLUGIN_DIR . '/src/php/services/DispatchAlertService.php';
		DispatchAlertService::unschedule();

		// ADV-2: the four unschedulers above cover the RECURRING events. EnrollmentService
		// also schedules SINGLE events (wp_schedule_single_event) for catch-up delivery, and
		// nothing cleared those — a pending catch-up survived deactivation as an orphan
		// (observed: 4 events -> deactivate -> 1 survivor). Same orphan class the retry queue
		// above was added to fix.
		//
		// wp_unschedule_hook(), NOT wp_clear_scheduled_hook(): some of these hooks are scheduled
		// WITH args, and wp_clear_scheduled_hook() only unschedules events whose args match
		// those passed — called with no args it would match nothing and clear nothing,
		// silently. wp_unschedule_hook() removes every
		// event for the hook regardless of args (WP 4.9+; plugin floor is 6.7).
		// PERF-16: the per-course catch-up queue's drain (one args-less single event).
		wp_unschedule_hook( 'dantian_course_cadence_catchup_queue_drain' );

		// PHP-2: a weekly run that hit its batch cap leaves its next pass as a single event
		// (scheduled with args, hence wp_unschedule_hook() again).
		require_once DHCC_PLUGIN_DIR . '/src/php/services/EmailService.php';
		wp_unschedule_hook( EmailService::HOOK_CONTINUE );

		// PERF-16: a queued pending catch-up send's chunk and cleanup events (single events
		// scheduled with the job id, hence wp_unschedule_hook() once more).
		require_once DHCC_PLUGIN_DIR . '/src/php/services/PendingCatchupJobService.php';
		PendingCatchupJobService::unschedule();
	}
}
