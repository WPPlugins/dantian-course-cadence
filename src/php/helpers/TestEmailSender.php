<?php
/**
 * Helper class for sending test emails to verify email delivery.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

use DantianCourseCadence\Providers\LmsProviderRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CourseHelper.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CourseRef.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/EmailService.php';

/**
 * Test email sender.
 */
final class TestEmailSender {
	/**
	 * The audiences a test email can preview. The one allow-list both entry points (AJAX and
	 * REST) share; "both" is a prompt-route value that means nothing for a single recipient.
	 *
	 * @var string[]
	 */
	public const AUDIENCES = [ 'student', 'trainer' ];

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
	 * Initialize the class.
	 */
	public function __construct() {
		$this->timeline_service = new TimelineService();
		$this->prompt_service   = new PromptService();
	}

	/**
	 * Register AJAX handler for sending test emails.
	 */
	public function register_ajax_handler(): void {
		add_action( 'wp_ajax_dhcc_send_test_email', [ $this, 'handle_ajax_request' ] );
	}

	/**
	 * Handle AJAX request to send test email.
	 */
	public function handle_ajax_request(): void {
		check_ajax_referer( 'dhcc_send_test_email', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Unauthorized', 'dantian-course-cadence' ), 403 );
		}

		$course_id = isset( $_POST['course_id'] ) ? absint( wp_unslash( $_POST['course_id'] ) ) : 0;
		$user_id   = isset( $_POST['user_id'] ) ? absint( wp_unslash( $_POST['user_id'] ) ) : 0;
		$test_date = isset( $_POST['test_date'] ) ? sanitize_text_field( wp_unslash( $_POST['test_date'] ) ) : '';
		$audience  = isset( $_POST['audience'] ) ? sanitize_text_field( wp_unslash( $_POST['audience'] ) ) : 'student';

		if ( ! $course_id || ! $user_id ) {
			wp_send_json_error( __( 'Missing course_id or user_id', 'dantian-course-cadence' ), 400 );
		}

		if ( ! in_array( $audience, self::AUDIENCES, true ) ) {
			wp_send_json_error( __( 'Unknown test email audience', 'dantian-course-cadence' ), 400 );
		}

		$test_date = self::normalise_test_date( $test_date );
		if ( null === $test_date ) {
			wp_send_json_error( __( 'Please enter a valid date (YYYY-MM-DD).', 'dantian-course-cadence' ), 400 );
		}

		$result = $this->send_test_email( $course_id, $user_id, $test_date, $audience );

		if ( isset( $result['error'] ) ) {
			wp_send_json_error( $result['error'], 422 );
		}

		wp_send_json_success( $result );
	}

	/**
	 * Normalise a user-supplied test date at the request boundary.
	 *
	 * Downstream DateTime parsing throws on a malformed string, so every entry point
	 * (AJAX and REST) validates here first. Empty means "now"; a date-only value is
	 * normalised by string to midnight (already site-local — no timezone conversion).
	 *
	 * @param string $test_date Raw 'Y-m-d' or 'Y-m-d H:i:s' value (already sanitised); empty for now.
	 * @return string|null 'Y-m-d H:i:s' site-local date, or null when the value is not a valid date.
	 */
	public static function normalise_test_date( string $test_date ): ?string {
		if ( '' === $test_date ) {
			return current_time( 'Y-m-d H:i:s' );
		}

		if ( DateHelper::is_valid_date( $test_date, 'Y-m-d' ) ) {
			return $test_date . ' 00:00:00';
		}

		return DateHelper::is_valid_date( $test_date, 'Y-m-d H:i:s' ) ? $test_date : null;
	}

	/**
	 * Send a test email to a specific user.
	 * Security fix: HIGH-007 - Add course access check
	 *
	 * @param int    $course_id The course ID.
	 * @param int    $user_id   The user ID.
	 * @param string $test_date The date to simulate.
	 * @param string $audience  Either 'student' or 'trainer'.
	 * @return array Results with success/error message.
	 */
	public function send_test_email( int $course_id, int $user_id, string $test_date, string $audience = 'student' ): array {
		// PHP-39: the audience names the prompts queried and the hooks fired, so it is
		// allow-listed here, the boundary both the AJAX and the REST entry points share.
		if ( ! in_array( $audience, self::AUDIENCES, true ) ) {
			return [ 'error' => __( 'Unknown test email audience', 'dantian-course-cadence' ) ];
		}

		// HIGH-007 (multisite): no explicit blog check is needed — posts, postmeta,
		// and the shared class tables are all per-site, so another site's course ID
		// simply fails to resolve below and returns "Course not found".
		$course = CourseRef::resolve( $course_id );
		if ( null === $course ) {
			return [ 'error' => sprintf( CourseHelper::labels()['id_not_found'], $course_id ) ];
		}

		// HIGH-007: manage_options is the plugin's admin gate and the operative
		// capability. A per-post edit_post check was dropped: LMS plugins map it to
		// their own caps (Tutor: edit_tutor_course), which an administrator lacks for
		// another author's course, and those caps do not govern previewing guidance
		// email. A missing course is already caught by CourseRef::resolve above.
		$provider = LmsProviderRegistry::active();
		if ( ! current_user_can( 'manage_options' ) ) {
			return [ 'error' => CourseHelper::labels()['test_forbidden'] ];
		}

		$user = get_user_by( 'ID', $user_id );
		if ( ! $user ) {
			return [ 'error' => __( 'User not found', 'dantian-course-cadence' ) ];
		}

		// A trainer preview may go only to an instructor of THIS course, or to the admin
		// testing to themself ("send to me"). Never to an arbitrary user such as a student.
		$is_trainer = 'trainer' === $audience;
		if ( $is_trainer && get_current_user_id() !== $user_id ) {
			$instructor_ids = array_map( 'intval', $provider ? $provider->get_course_instructors( $course_id ) : [] );
			if ( ! in_array( $user_id, $instructor_ids, true ) ) {
				return [ 'error' => CourseHelper::labels()['trainer_test_recipient'] ];
			}
		}

		// R3-07: a student preview goes only to someone the real dispatch would mail (enrolled, not
		// an instructor, not opted out) or to the admin testing to themself — the same rule, held in
		// ONE place (EmailService::get_student_recipients()), that the pickers list.
		if ( ! $is_trainer && get_current_user_id() !== $user_id ) {
			if ( ! in_array( $user_id, ( new EmailService() )->get_student_recipients( $course_id ), true ) ) {
				return [ 'error' => CourseHelper::labels()['student_test_recipient'] ];
			}
		}

		$timeline = $this->timeline_service->get_active_timeline( $course_id, $test_date );
		if ( ! $timeline ) {
			return [ 'error' => __( 'No active timeline for this date', 'dantian-course-cadence' ) ];
		}

		// Preview what THIS recipient receives: on a Rolling timeline their week counts from
		// their own enrolment. A recipient with no enrolment (an admin testing to themselves)
		// falls back to the course-level week so the test send still works. A trainer has no
		// enrolment date, so the trainer audience always uses the course-level week.
		$enrollment_date = ( $provider && ! $is_trainer && TimelineService::is_rolling( $timeline ) )
			? $provider->get_enrollment_date( $user_id, $course_id )
			: null;
		$week            = $this->timeline_service->calculate_week_number( $timeline, $test_date, $enrollment_date );
		$prompts         = $this->prompt_service->get_prompts_for_timeline_week( $timeline['id'], $week, $audience );

		if ( empty( $prompts ) ) {
			// PHP-40: two whole sentences, not one with the audience slug spliced in — the allow-list
			// above guarantees $audience is one of the two.
			return [
				'error' => $is_trainer
					/* translators: %d: week number */
					? sprintf( __( 'No trainer prompts found for week %d', 'dantian-course-cadence' ), $week )
					/* translators: %d: week number */
					: sprintf( __( 'No student prompts found for week %d', 'dantian-course-cadence' ), $week ),
			];
		}

		// R-1 (re-gate #2): build the full placeholder context from the canonical single
		// source so the test email previews EXACTLY what students receive — including the
		// subject. Previously the subject got no context at all (literal {braces}).
		// greeting_name is the salutation concept the weekly path adds alongside it.
		$context = array_merge(
			PlaceholderHelper::build_context( $user, $course, $week ),
			[ 'greeting_name' => PlaceholderHelper::resolve_greeting_name( $user ) ]
		);

		// Build email via main email service for consistent rendering.
		$email_service = new EmailService();

		// RF-20: the real weekly subject is one shared setting for both audiences, so the test
		// previews that subject unchanged and names the audience in the MARKER only. Two whole
		// strings, not the audience spliced in (PHP-40). "Trainer Guidance" is the Email Type label.
		$preview_subject = $email_service->build_subject( $course, $week, $audience, $context );
		$subject         = $is_trainer
			? sprintf(
				/* translators: %s: the email subject line being previewed; "Trainer Guidance" is the Email Type the admin picked */
				__( '[TEST: Trainer Guidance] %s', 'dantian-course-cadence' ),
				$preview_subject
			)
			: sprintf(
				/* translators: %s: the email subject line being previewed */
				__( '[TEST] %s', 'dantian-course-cadence' ),
				$preview_subject
			);
		$body = $this->build_email_body( $prompts, $context, $course, $week, $test_date, $audience );

		// Send through the weekly path's plain-text-alternative sender.
		$sent = $email_service->send_html_email( $user->user_email, $subject, $body );

		if ( ! $sent ) {
			return [ 'error' => __( 'Failed to send email. Check your WordPress mail configuration.', 'dantian-course-cadence' ) ];
		}

		// A delivered test email proves the go-live "can send email" step.
		require_once DHCC_PLUGIN_DIR . '/src/php/services/SetupProgress.php';
		SetupProgress::record_test_email_sent();

		return [
			'success' => true,
			'message' => sprintf(
				/* translators: 1: display name, 2: email address, 3: week number */
				__( 'Test email sent to %1$s (%2$s) for week %3$d', 'dantian-course-cadence' ),
				$user->display_name,
				$user->user_email,
				$week
			),
			'details' => [
				'recipient' => $user->user_email,
				'week'      => $week,
				'prompts'   => count( $prompts ),
				'test_date' => $test_date,
			],
		];
	}

	/**
	 * Build the email body HTML.
	 *
	 * @param array     $prompts   Array of prompts.
	 * @param array     $context   Placeholder context.
	 * @param CourseRef $course    The course reference (provider-agnostic).
	 * @param int       $week      The week number.
	 * @param string    $test_date The test date.
	 * @param string    $audience Audience.
	 * @return string The email body HTML.
	 */
	private function build_email_body( array $prompts, array $context, CourseRef $course, int $week, string $test_date, string $audience ): string {
		// The same in-body "TEST EMAIL" banner the combined test carries (R2-11), as one sentence:
		// the course name and date are escaped, then wrapped in <strong>. The date is a calendar date,
		// so it stays UTC (D0009). Only the test passes a notice; the weekly send and retry do not.
		$test_date_ts = ( new \DateTimeImmutable( $test_date, new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
		$banner       = EmailSectionRenderer::test_banner(
			sprintf(
				/* translators: 1: week number, 2: the course name, 3: the test date */
				__( 'Test of week %1$d for %2$s, as on %3$s', 'dantian-course-cadence' ),
				$week,
				'<strong>' . esc_html( $course->post_title ) . '</strong>',
				'<strong>' . esc_html( wp_date( get_option( 'date_format' ), $test_date_ts, new \DateTimeZone( 'UTC' ) ) ) . '</strong>'
			)
		);

		// Reuse the main email rendering pipeline for consistency.
		$email_service = new EmailService();
		return $email_service->build_body( $prompts, $context, $course, $week, $audience, $banner );
	}

	/**
	 * Get the students a test email can go to for a course — those the real dispatch would mail
	 * (R3-07: not instructors, not opted-out), never the raw enrolled set.
	 * Security fix: HIGH-008 - Filter sensitive student data
	 *
	 * @param int $course_id The course ID.
	 * @return array Array of user objects with limited data.
	 */
	public function get_enrolled_students( int $course_id ): array {
		return $this->students_by_id( $course_id, ( new EmailService() )->get_student_recipients( $course_id ) );
	}

	/**
	 * Every enrolled student of a course, with whether they opted out of its email (R-04).
	 *
	 * For the Manual Catch-up picker, which says why an opted-out student cannot be sent to: leaving
	 * them out of the list gave no reason. Sending is still refused by the catch-up's own rule.
	 *
	 * @param int $course_id The course ID.
	 * @return array<int, array{id:int, name:string, opted_out:bool}> Students, the opted-out ones last.
	 */
	public function get_enrolled_students_with_opt_out( int $course_id ): array {
		$email      = new EmailService();
		$recipients = array_map( 'intval', $email->get_student_recipients( $course_id ) );
		$opted_out  = array_diff( array_map( 'intval', $email->get_users_for_course( $course_id, 'student' ) ), $recipients );
		$is_out     = array_fill_keys( $opted_out, true );

		return array_map(
			static fn( array $student ): array => $student + [ 'opted_out' => isset( $is_out[ $student['id'] ] ) ],
			$this->students_by_id( $course_id, array_merge( $recipients, $opted_out ) )
		);
	}

	/**
	 * ID and display name of the given students, in the given order.
	 *
	 * @param int   $course_id   The course ID, for the log.
	 * @param int[] $student_ids Student user IDs.
	 * @return array<int, array{id:int, name:string}> Students; an ID with no user drops out.
	 */
	private function students_by_id( int $course_id, array $student_ids ): array {

		// Debug logging — data minimisation: log only the count, not the user-ID list.
		Logger::log_debug(
			sprintf( 'Course %d has %d enrolled students', $course_id, count( $student_ids ) )
		);

		// PHP-41: one batched lookup, then read the map in the recipient order (missing users drop out).
		$users    = UserBatchLoader::load_users_minimal( $student_ids );
		$students = [];

		foreach ( $student_ids as $student_id ) {
			$user = $users[ (int) $student_id ] ?? null;
			if ( $user ) {
				// HIGH-008: Only return ID and display name (no email, username, etc.).
				$students[] = [
					'id'   => (int) $user->ID,
					'name' => $user->display_name,
				];
			}
		}

		return $students;
	}

	/**
	 * Get the trainers (instructors) of a course.
	 * HIGH-008: only ID and display name are returned (no email).
	 *
	 * @param int $course_id The course ID.
	 * @return array<int, array{id:int, name:string}> Trainers.
	 */
	public function get_course_trainers( int $course_id ): array {
		$provider = LmsProviderRegistry::active();
		if ( ! $provider ) {
			return [];
		}

		// PHP-41: one batched lookup, then read the map in the provider's order (missing users drop out).
		$trainer_ids = array_map( 'intval', $provider->get_course_instructors( $course_id ) );
		$users       = UserBatchLoader::load_users_minimal( $trainer_ids );
		$trainers    = [];
		foreach ( $trainer_ids as $trainer_id ) {
			$user = $users[ $trainer_id ] ?? null;
			if ( $user ) {
				$trainers[] = [
					'id'   => (int) $user->ID,
					'name' => $user->display_name,
				];
			}
		}

		return $trainers;
	}
}
