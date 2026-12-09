<?php
/**
 * AJAX Handler for Course Students
 *
 * Handles AJAX requests for retrieving enrolled students for a course.
 *
 * @package DantianCourseCadence
 * @param ?TestEmailSender $test_sender Test sender.
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/helpers/TestEmailSender.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/AjaxSecurity.php';

/**
 * Class CourseStudentsAjaxHandler
 */
final class CourseStudentsAjaxHandler {
	/**
	 * Test email sender
	 *
	 * @var TestEmailSender
	 */
	private TestEmailSender $test_sender;

	/**
	 * Constructor
	 *
	 * @param TestEmailSender|null $test_sender Optional sender instance.
	 */
	public function __construct( ?TestEmailSender $test_sender = null ) {
		$this->test_sender = $test_sender ?? new TestEmailSender();
	}

	/**
	 * Register AJAX hooks
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'wp_ajax_dhcc_get_course_students', [ $this, 'handle_get_course_students' ] );
	}

	/**
	 * Handle get course students AJAX request
	 *
	 * @return void
	 */
	public function handle_get_course_students(): void {
		check_ajax_referer( 'dhcc_admin', '_ajax_nonce' );
		AjaxSecurity::require_logged_in();
		AjaxSecurity::require_capability( 'manage_options' );

		$course_id = isset( $_POST['course_id'] ) ? absint( wp_unslash( $_POST['course_id'] ) ) : 0;
		if ( ! $course_id ) {
			wp_send_json_error( [ 'message' => __( 'Invalid selection', 'dantian-course-cadence' ) ] );
		}

		// L-15: an unknown course is an error, not an empty recipient list. The capability check above
		// already ran, so this 404 is no existence oracle.
		if ( ! CourseHelper::exists( $course_id ) ) {
			wp_send_json_error( [ 'message' => sprintf( CourseHelper::labels()['id_not_found'], $course_id ) ], 404 );
		}

		$audience = isset( $_POST['audience'] ) ? sanitize_key( wp_unslash( $_POST['audience'] ) ) : 'student';

		$recipients = 'trainer' === $audience
			? $this->test_sender->get_course_trainers( $course_id )
			: $this->test_sender->get_enrolled_students( $course_id );

		wp_send_json_success( $recipients );
	}
}
