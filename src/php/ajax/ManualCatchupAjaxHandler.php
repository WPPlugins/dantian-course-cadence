<?php
/**
 * AJAX handler for manually sending catch-up emails to specific students.
 *
 * @since 1.0.0
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CourseHelper.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/AjaxSecurity.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/EnrollmentService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PendingCatchupService.php';

/**
 * Class ManualCatchupAjaxHandler
 *
 * Handles admin-triggered manual catch-up email sends. The pre-flight is
 * PendingCatchupService::get_student_scope(), so the admin receives the same
 * refusal the modal previewed; the send reuses EnrollmentService's pipeline.
 */
final class ManualCatchupAjaxHandler {

	/**
	 * Register AJAX hooks.
	 */
	public function register_hooks(): void {
		add_action( 'wp_ajax_dhcc_send_manual_catchup', [ $this, 'handle_send' ] );
		add_action( 'wp_ajax_dhcc_get_manual_catchup_scope', [ $this, 'handle_scope' ] );
	}

	/**
	 * Read-only preview: which weeks a manual catch-up would send to this student.
	 *
	 * Delegates to PendingCatchupService::get_student_scope() — the same computation the
	 * Overview's "behind" numbers use — so the preview, the Overview and the send agree.
	 */
	public function handle_scope(): void {
		check_ajax_referer( 'dhcc_manual_catchup', '_ajax_nonce' );
		AjaxSecurity::require_capability( 'manage_options' );

		// R-30: validated, not coerced: absint() turned `-3` into record 3.
		$course_id = RequestInput::positive_id( $_POST, 'course_id' );
		$user_id   = RequestInput::positive_id( $_POST, 'user_id' );

		if ( ! $course_id || ! $user_id ) {
			wp_send_json_error( [ 'message' => CourseHelper::labels()['invalid_item_student'] ] );
		}

		if ( ! CourseHelper::exists( $course_id ) ) {
			wp_send_json_error( [ 'message' => sprintf( CourseHelper::labels()['id_not_found'], $course_id ) ] );
		}

		wp_send_json_success( ( new PendingCatchupService() )->get_student_scope( $course_id, $user_id ) );
	}

	/**
	 * Handle the manual catch-up send request.
	 *
	 * Validates the request, runs the scope pre-flight, and delegates the send to
	 * EnrollmentService: send_catchup_email() on a fixed timeline, send_pending_weeks()
	 * (the scoped weeks, enrolment-date cap) on a rolling one.
	 */
	public function handle_send(): void {
		check_ajax_referer( 'dhcc_manual_catchup', '_ajax_nonce' );
		AjaxSecurity::require_capability( 'manage_options' );

		// R-30: validated, not coerced: absint() turned `-3` into record 3.
		$course_id = RequestInput::positive_id( $_POST, 'course_id' );
		$user_id   = RequestInput::positive_id( $_POST, 'user_id' );

		if ( ! $course_id || ! $user_id ) {
			wp_send_json_error( [ 'message' => CourseHelper::labels()['invalid_item_student'] ] );
		}

		// Verify the course exists (provider-routed — a Native class id is not a post id).
		if ( ! CourseHelper::exists( $course_id ) ) {
			wp_send_json_error( [ 'message' => sprintf( CourseHelper::labels()['id_not_found'], $course_id ) ] );
		}
		$course_name = CourseHelper::name( $course_id );

		// Pre-flight: the read-only scope the modal previewed (PendingCatchupService, one rule for
		// every catch-up surface, ruling M2). It refuses a missing user, a non-member (a point
		// read, never a whole-roster load), an instructor, an opted-out student, a class with no
		// active timeline, no student prompts and nothing left to send, each with its message.
		$scope = ( new PendingCatchupService() )->get_student_scope( $course_id, $user_id );
		if ( ! $scope['eligible'] ) {
			wp_send_json_error( [ 'message' => $scope['message'] ] );
		}
		$current_week = $scope['due_week'];
		$user         = get_user_by( 'ID', $user_id );
		if ( ! $user ) {
			wp_send_json_error( [ 'message' => __( 'Student not found.', 'dantian-course-cadence' ) ] );
		}

		$enrollment_service = new EnrollmentService();
		$timeline           = ( new TimelineService() )->get_active_timeline( $course_id );
		if ( null !== $timeline && TimelineService::is_rolling( $timeline ) ) {
			// Rolling: the pending-weeks send, which caps at the student's enrolment-date due week.
			// The enrolment catch-up gather (prepare_catchup()) stays fixed-only, as the drain's
			// backstop.
			$result = $enrollment_service->send_pending_weeks( $course_id, $user_id, $scope['weeks'] );
		} else {
			// 'pending': the target is an existing student, so no new-enrolment welcome wording.
			$result = $enrollment_service->send_catchup_email( $course_id, $user_id, 'pending' );
		}

		if ( empty( $result['sent'] ) ) {
			switch ( $result['reason'] ) {
				case 'nothing_to_send':
					$message = sprintf(
						/* translators: 1: student display name, 2: week number */
						__( '%1$s has already received all guidance up to week %2$d. There is nothing to send.', 'dantian-course-cadence' ),
						$user->display_name,
						$current_week
					);
					break;
				case 'mail_failed':
					$message = __( 'The email could not be sent. Check your site\'s email settings. The failed delivery was recorded and will be retried automatically.', 'dantian-course-cadence' );
					break;
				default:
					$message = sprintf(
						/* translators: %s: student display name */
						__( '%s is not eligible for a catch-up email right now.', 'dantian-course-cadence' ),
						$user->display_name
					);
					break;
			}

			wp_send_json_error( [ 'message' => $message ] );
		}

		wp_send_json_success(
			[
				'message' => sprintf(
					/* translators: 1: student display name, 2: course title, 3: week number */
					__( 'Catch-up email sent to %1$s for "%2$s" (up to week %3$d).', 'dantian-course-cadence' ),
					$user->display_name,
					$course_name,
					$current_week
				),
			]
		);
	}
}
