<?php
/**
 * AJAX handler for admin-triggered manual weekly dispatch.
 *
 * Allows a site administrator to re-run the weekly email dispatch
 * on demand — bypassing the rate-limit transient — without requiring
 * WP-CLI or direct database access.
 *
 * @since 1.0.0
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/helpers/AjaxSecurity.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/EmailService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/Logger.php';
require_once DHCC_PLUGIN_DIR . '/src/php/repositories/EmailTrackingRepository.php';

/**
 * Class DispatchAjaxHandler
 *
 * Exposes wp_ajax_dhcc_trigger_dispatch for the Email Dashboard "Trigger now" button.
 * Clears the rate-limit transient before dispatch so the call is never silently
 * blocked by a stuck or residual transient from a previous (failed) run.
 */
final class DispatchAjaxHandler {

	/**
	 * Tracking repository — used to read the all-time delivery totals after a
	 * manual dispatch (UXR-F3), so the page can refresh its KPI cards in place.
	 *
	 * @var EmailTrackingRepository
	 */
	private EmailTrackingRepository $tracking_repository;

	/**
	 * Initialize the class.
	 */
	public function __construct() {
		$this->tracking_repository = new EmailTrackingRepository();
	}

	/**
	 * Register AJAX hook.
	 */
	public function register_hooks(): void {
		add_action( 'wp_ajax_dhcc_trigger_dispatch', [ $this, 'handle_trigger_dispatch' ] );
	}

	/**
	 * Handle the manual dispatch trigger request.
	 *
	 * Security: nonce + manage_options capability verified before any work.
	 * The rate-limit transient is deleted so the dispatch is never silently skipped.
	 *
	 * @return void
	 */
	public function handle_trigger_dispatch(): void {
		check_ajax_referer( 'dhcc_trigger_dispatch', '_ajax_nonce' );
		AjaxSecurity::require_capability( 'manage_options' );

		// Clear any stuck rate-limit transient so dispatch_weekly_emails() proceeds.
		delete_transient( 'dhcc_last_email_dispatch' );

		// A manual run is a fresh run: drop any pending next pass of a capped run (PHP-2) so only
		// one chain exists and the week gets one digest. Dedup covers what the old chain sent.
		// wp_unschedule_hook(), not wp_clear_scheduled_hook(): the continuation carries args, and
		// the latter only clears events whose args match the ones passed.
		wp_unschedule_hook( EmailService::HOOK_CONTINUE );

		Logger::log_info( 'Manual dispatch triggered by admin', [ 'user_id' => get_current_user_id() ] );

		// The dispatch returns the REAL email counts (one email can carry several
		// delivery rows, so a tracking-table diff would over-count), and the number of
		// courses it delivered to. Only the refreshed all-time KPI totals are read from
		// the tracking table, after the run.
		$result = ( new EmailService() )->dispatch_weekly_emails();
		$after  = $this->tracking_repository->get_global_delivery_stats();

		// PHP-3: another dispatch (the weekly cron, or a second click) holds the in-flight lock,
		// so this one sent nothing. Report it as a conflict, never as "no emails were due".
		if ( ! empty( $result['running'] ) ) {
			wp_send_json_error(
				[ 'message' => __( 'A dispatch is already running. Wait a few minutes, then check the Analytics tab.', 'dantian-course-cadence' ) ],
				409
			);
		}

		$sent_delta   = (int) $result['sent'];
		$failed_delta = (int) $result['failed'];
		// Courses this run reached, from the run itself: a ledger diff misses a course that was
		// already partly sent this week (no new course-week pair), so it undercounts.
		$courses_reached = (int) ( $result['courses'] ?? 0 );

		if ( 0 === $sent_delta && 0 === $failed_delta ) {
			$message = __( 'Dispatch ran — no emails were due right now. See the Analytics tab for delivery history.', 'dantian-course-cadence' );
		} else {
			$message = sprintf(
				/* translators: %s: number of emails sent by this dispatch run. */
				_n( '%s email sent.', '%s emails sent.', $sent_delta, 'dantian-course-cadence' ),
				number_format_i18n( $sent_delta )
			);
			if ( $courses_reached > 0 ) {
				$message .= ' ' . CourseHelper::count_label( $courses_reached, 'item_dispatch_reached' );
			}
			if ( $failed_delta > 0 ) {
				$message .= ' ' . sprintf(
					/* translators: %s: number of emails that failed to send. */
					_n( '%s failed.', '%s failed.', $failed_delta, 'dantian-course-cadence' ),
					number_format_i18n( $failed_delta )
				);
			}
			$message .= ' ' . __( 'See the Analytics tab for the full breakdown.', 'dantian-course-cadence' );
		}

		wp_send_json_success(
			[
				'message' => $message,
				// All-time KPI totals after the run — same shape/source as the Activity-tab
				// cards — so the page can refresh them in place. They are lifetime figures, not
				// this run's: unchanged after a run that sent nothing new is correct.
				'stats'   => [
					'total'  => (int) $after['total'],
					'sent'   => (int) $after['sent'],
					'failed' => (int) $after['failed'],
				],
			]
		);
	}
}
