<?php
/**
 * AJAX handlers for admin test-email tooling.
 *
 * Provides student-list retrieval and multi-course consolidated test-email
 * dispatch. Extracted from SettingsService to keep admin-page concerns separate
 * from AJAX-handler concerns.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/EmailService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/SetupProgress.php';

/**
 * Class TestEmailAjaxService
 */
final class TestEmailAjaxService {

	/**
	 * Register AJAX hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'wp_ajax_dhcc_test_all_courses', [ $this, 'handle_test_all_courses' ] );
		add_action( 'wp_ajax_dhcc_get_students', [ $this, 'handle_get_students' ] );
	}

	/**
	 * Return all enrolled students for the admin dropdown.
	 *
	 * @return void
	 */
	public function handle_get_students(): void {
		check_ajax_referer( 'dhcc_admin', 'security' );

		AjaxSecurity::require_capability( 'manage_options' );

		$students = $this->get_all_enrolled_students();

		wp_send_json_success( [ 'students' => $students ] );
	}

	/**
	 * Send a consolidated multi-course test email to a chosen student.
	 *
	 * @return void
	 */
	public function handle_test_all_courses(): void {
		check_ajax_referer( 'dhcc_admin', 'security' );

		AjaxSecurity::require_capability( 'manage_options' );

		$user_id   = isset( $_POST['user_id'] ) ? absint( wp_unslash( $_POST['user_id'] ) ) : 0;
		$test_date = isset( $_POST['test_date'] ) ? sanitize_text_field( wp_unslash( $_POST['test_date'] ) ) : '';

		if ( ! $user_id || ! $test_date ) {
			wp_send_json_error( [ 'message' => __( 'Choose a recipient and a test date, then try again.', 'dantian-course-cadence' ) ] );
		}

		// Validate at the boundary: downstream DateTime parsing throws on a malformed string.
		// A date-only value is normalised by string to midnight — no timezone conversion.
		$test_date = TestEmailSender::normalise_test_date( $test_date );
		if ( null === $test_date ) {
			wp_send_json_error(
				[ 'message' => __( 'Please enter a valid date (YYYY-MM-DD).', 'dantian-course-cadence' ) ],
				400
			);
		}

		$user = get_user_by( 'ID', $user_id );
		if ( ! $user ) {
			wp_send_json_error( [ 'message' => __( 'User not found', 'dantian-course-cadence' ) ] );
		}

		// R3-07: the courses this person actually receives student guidance for — the real
		// dispatch's rule, so an instructor / opted-out / expired user has none.
		$provider   = Providers\LmsProviderRegistry::active();
		$course_ids = [];
		if ( $provider ) {
			$email_service = new EmailService();
			foreach ( $provider->get_courses() as $course ) {
				$cid = (int) $course['id'];
				if ( $cid > 0 && in_array( $user_id, $email_service->get_student_recipients( $cid ), true ) ) {
					$course_ids[] = $cid;
				}
			}
		}

		if ( empty( $course_ids ) ) {
			wp_send_json_error( [ 'message' => __( 'This student has no enrolments.', 'dantian-course-cadence' ) ] );
		}

		Logger::log_debug(
			sprintf( 'Student %d enrolled in %d courses', $user_id, count( $course_ids ) ),
			[ 'course_ids' => $course_ids ]
		);

		$timeline_service = new TimelineService();
		$prompt_service   = new PromptService();

		$email_sections       = [];
		$courses_with_prompts = 0;

		foreach ( $course_ids as $course_id ) {
			// Provider-routed — get_post() is wrong under Native (a class id is not a post id).
			if ( ! CourseHelper::exists( $course_id ) ) {
				Logger::log_debug(
					sprintf( 'Skipping course %d - invalid or unknown course reference', $course_id )
				);
				continue;
			}
			$course_name = CourseHelper::name( $course_id );

			$timeline = $timeline_service->get_active_timeline( $course_id, $test_date );
			if ( ! $timeline ) {
				Logger::log_debug(
					sprintf( 'Course %d (%s) - no active timeline', $course_id, $course_name )
				);
				continue;
			}

			// The recipient's own week on a Rolling timeline (from their enrolment); falls back
			// to the course-level week when they have no enrolment date.
			$enrollment_date = ( $provider && TimelineService::is_rolling( $timeline ) )
				? $provider->get_enrollment_date( $user_id, (int) $course_id )
				: null;
			$week            = $timeline_service->calculate_week_number( $timeline, $test_date, $enrollment_date );
			if ( $week < 1 ) {
				Logger::log_debug(
					sprintf( 'Course %d (%s) - week %d is invalid', $course_id, $course_name, $week )
				);
				continue;
			}

			$prompts = $prompt_service->get_prompts_for_timeline_week( $timeline['id'], $week, 'student' );
			if ( empty( $prompts ) ) {
				Logger::log_debug(
					sprintf( 'Course %d (%s) - no prompts for week %d', $course_id, $course_name, $week )
				);
				continue;
			}

			Logger::log_debug(
				sprintf( 'Course %d (%s) - Adding %d prompts for week %d', $course_id, $course_name, count( $prompts ), $week )
			);

			// Canonical single-source context (EMF-02) so the test previews exactly what students receive.
			$context = PlaceholderHelper::build_context( $user, $course_id, $week );

			$prompt_blocks = [];

			foreach ( $prompts as $prompt ) {
				$prompt_blocks[] = EmailSectionRenderer::prompt_block(
					$prompt_service->render_prompt_subject( $prompt, $context ),
					$prompt_service->render_prompt_body( $prompt, $context, EmailSectionRenderer::COURSE_SECTION_LESSONS_LEVEL )
				);
			}

			$course_section = EmailSectionRenderer::course_section( $course_name, $week, $prompt_blocks, GuidanceLink::for_course_week( (int) $course_id, (int) $week ) );

			$email_sections[] = $course_section;
			++$courses_with_prompts;
		}

		if ( empty( $email_sections ) ) {
			wp_send_json_error( [ 'message' => __( 'No prompts are available for this student\'s enrolments on this date.', 'dantian-course-cadence' ) ] );
		}

		// Whole counted phrase from the active provider (real plural forms, no spliced noun).
		$heading = CourseHelper::count_label( $courses_with_prompts, 'weekly_guidance_heading' );
		$labels  = CourseHelper::labels();
		$subject = sprintf(
			/* translators: %s: the email subject line being previewed */
			__( '[TEST] %s', 'dantian-course-cadence' ),
			$heading
		);

		// One whole sentence: the name and date are escaped, then wrapped in <strong>; the markup
		// is limited to <strong> after translation. The date is a calendar date, so it stays UTC (D0009).
		$test_date_ts  = ( new \DateTimeImmutable( $test_date, new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
		$combined_line = sprintf(
			/* translators: 1: the student's display name, 2: the test date */
			__( 'Combined test for %1$s on %2$s', 'dantian-course-cadence' ),
			'<strong>' . esc_html( $user->display_name ) . '</strong>',
			'<strong>' . esc_html( wp_date( get_option( 'date_format' ), $test_date_ts, new \DateTimeZone( 'UTC' ) ) ) . '</strong>'
		);

		$warning_block = EmailSectionRenderer::test_banner( $combined_line );

		$custom_intro = get_option( 'dhcc_email_intro_multi', '' );
		$intro_text   = '' !== trim( wp_strip_all_tags( $custom_intro ) )
			? $custom_intro
			: $labels['digest_intro'];
		$intro_text   = apply_filters( 'dantian_course_cadence_student_email_intro_multi', $intro_text, null, null );
		$intro_html   = '';
		if ( '' !== trim( wp_strip_all_tags( $intro_text ) ) ) {
			$intro_html = wpautop( wp_kses_post( $intro_text ) );
		}

		$body_html  = $warning_block;
		$body_html .= $intro_html;
		$body_html .= implode( '<hr style="border:0;border-top:1px solid #E0E2EA;margin:30px 0;" />', $email_sections );

		$email_service = new EmailService();

		$body = $email_service->render_branded_email(
			$heading,
			$body_html,
			[
				'greeting_name' => PlaceholderHelper::resolve_greeting_name( $user ),
				'student_name'  => (string) $user->display_name,
				'course_name'   => $labels['multiple_items'],
				'week_number'   => '',
			]
		);

		$sent = $email_service->send_html_email( $user->user_email, $subject, $body );

		if ( $sent ) {
			SetupProgress::record_test_email_sent(); // A delivered test proves the site can send mail (setup checklist).
			wp_send_json_success(
				[
					'message' => sprintf(
						/* translators: 1: display name, 2: email address, 3: counted phrase, e.g. "3 classes" */
						__( 'Combined test email sent to %1$s (%2$s) with prompts from %3$s', 'dantian-course-cadence' ),
						$user->display_name,
						$user->user_email,
						CourseHelper::count_label( $courses_with_prompts )
					),
				]
			);
		} else {
			wp_send_json_error( [ 'message' => __( 'Failed to send email. Check WordPress mail configuration.', 'dantian-course-cadence' ) ] );
		}
	}

	/**
	 * Collect all enrolled students across every course for the admin dropdown.
	 *
	 * @return array<int, array{ID: int, display_name: string, user_email: string}>
	 */
	private function get_all_enrolled_students(): array {
		$provider = Providers\LmsProviderRegistry::active();
		if ( ! $provider ) {
			return [];
		}

		// R3-07: only people the real dispatch would mail for at least one course.
		$email_service = new EmailService();
		$seen_ids      = [];
		foreach ( $provider->get_courses() as $course ) {
			foreach ( $email_service->get_student_recipients( (int) $course['id'] ) as $uid ) {
				$seen_ids[ (int) $uid ] = true;
			}
		}

		if ( empty( $seen_ids ) ) {
			return [];
		}

		// PERF-2026-F1: prime the WP user object cache in one batch query so the
		// foreach below resolves get_user_by() from cache rather than per-user queries.
		cache_users( array_keys( $seen_ids ) );

		$students = [];
		foreach ( array_keys( $seen_ids ) as $uid ) {
			$user = get_user_by( 'ID', $uid );
			if ( $user ) {
				$students[] = [
					'ID'           => $user->ID,
					'display_name' => $user->display_name,
					'user_email'   => $user->user_email,
				];
			}
		}

		usort( $students, static fn( $a, $b ) => strcmp( $a['display_name'], $b['display_name'] ) );

		return $students;
	}
}
