<?php
/**
 * REST routes and handlers for course-level reads (courses, students, lessons)
 * and the send-test-email action.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/rest/BaseRestController.php';
require_once DHCC_PLUGIN_DIR . '/src/php/rest/RestNamespace.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/CourseYearResolver.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/LessonDurationService.php';

/**
 * Course REST controller.
 */
final class CourseRestController extends BaseRestController {

	/**
	 * Register course-related REST routes.
	 */
	public function register_routes(): void {
		RestNamespace::register_route(
			'/courses',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_courses' ],
				'permission_callback' => [ $this, 'check_admin_permission' ],
			]
		);

		RestNamespace::register_route(
			'/course-students/(?P<course_id>\d+)',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_course_students' ],
				'args'                => [
					'course_id' => [ 'validate_callback' => [ $this, 'validate_positive_int' ] ],
				],
				'permission_callback' => [ $this, 'check_admin_permission' ],
			]
		);

		// O1-WARN: head-counts only (no names), so the workspace can tell an empty class from one whose
		// students have all opted out. Additive: the list route above keeps its array contract.
		RestNamespace::register_route(
			'/course-students/(?P<course_id>\d+)/summary',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_course_students_summary' ],
				'args'                => [
					'course_id' => [ 'validate_callback' => [ $this, 'validate_positive_int' ] ],
				],
				'permission_callback' => [ $this, 'check_admin_permission' ],
			]
		);

		RestNamespace::register_route(
			'/send-test-email',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'send_test_email' ],
				'args'                => [
					'course_id' => [ 'validate_callback' => [ $this, 'validate_positive_int' ] ],
					'user_id'   => [ 'validate_callback' => [ $this, 'validate_positive_int' ] ],
					'test_date' => [ 'validate_callback' => [ $this, 'validate_non_empty' ] ],
					'audience'  => [
						'type'    => 'string',
						'enum'    => TestEmailSender::AUDIENCES,
						'default' => 'student',
					],
				],
				'permission_callback' => [ $this, 'check_admin_permission' ],
			]
		);

		RestNamespace::register_route(
			'/course-lessons/(?P<course_id>\d+)',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_course_lessons' ],
				'args'                => [
					'course_id' => [
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
				],
				'permission_callback' => [ $this, 'check_admin_permission' ],
			]
		);

		// 1.1.0 (D-29): the lesson picker's duration field, for a lesson whose LMS stores none.
		RestNamespace::register_route(
			'/lessons/(?P<lesson_id>\d+)/minutes',
			[
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => [ $this, 'set_lesson_minutes' ],
				'args'                => [
					'lesson_id' => [
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => [ $this, 'validate_positive_int' ],
					],
					'course_id' => [
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => [ $this, 'validate_positive_int' ],
					],
					// 0 clears the value.
					'minutes'   => [
						'required' => true,
						'type'     => 'integer',
						'minimum'  => 0,
						'maximum'  => LessonDurationService::MAX_MINUTES,
					],
				],
				'permission_callback' => [ $this, 'check_admin_permission' ],
			]
		);
	}

	/**
	 * Get Tutor LMS courses available to the current admin user.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response REST response.
	 */
	public function get_courses( WP_REST_Request $request ): WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- $request required by WP REST API handler callback signature.
		$raw_courses = Providers\LmsProviderRegistry::active()?->get_courses() ?? [];

		// Batch-check which courses have timelines (single query).
		$course_ids             = array_column( $raw_courses, 'id' );
		$courses_with_timelines = $this->timeline_service->get_courses_with_timelines( $course_ids );

		// PERF-14: one batched read resolves every course's timeline running today, instead of a
		// get_active_timeline() query per course on a cold object cache.
		$active_timelines = $this->timeline_service->get_active_timelines_for_courses( array_map( 'intval', $courses_with_timelines ) );

		// R-04: the year is resolved here, once, by the same resolver the PHP year filters use, so the
		// workspace picker no longer regexes titles. The class-year map is built once per request and is
		// empty outside the native provider (native_class_years() gates itself).
		$native_year_map = CourseYearResolver::native_class_years();

		// R7: the year the picker opens on is the site's rule (CourseYearResolver::default_year(), the
		// site timezone), not the browser's clock. The response is a bare list, so each row carries it.
		$default_year = CourseYearResolver::default_year( CourseYearResolver::extract_years_from_courses( $raw_courses, $native_year_map ), count( $raw_courses ) );

		$data = array_map(
			static function ( array $course ) use ( $courses_with_timelines, $active_timelines, $native_year_map, $default_year ) {
				$has_timeline = in_array( $course['id'], $courses_with_timelines, true );
				$email_paused = false;
				// UXR-01: has_timeline is true for any timeline (past/future);
				// is_active_now is true only when a timeline is running *today*
				// (no active timeline for a not-yet-started course).
				// Lets the workspace default to the live course, not first-alphabetical.
				$is_active_now = false;

				if ( $has_timeline ) {
					$timeline = $active_timelines[ (int) $course['id'] ] ?? null;
					if ( $timeline ) {
						$is_active_now = true;
						$meta          = json_decode( $timeline['meta'] ?? '{}', true );
						$email_paused  = ! empty( $meta['email_paused'] );
					}
				}

				return [
					'id'            => $course['id'],
					'title'         => $course['title'],
					'has_timeline'  => $has_timeline,
					'is_active_now' => $is_active_now,
					'email_paused'  => $email_paused,
					'years'         => array_values( array_unique( CourseYearResolver::course_years( $course, $native_year_map ) ) ),
					'default_year'  => $default_year,
				];
			},
			$raw_courses
		);

		return rest_ensure_response( $data );
	}

	/**
	 * Get enrolled students for a course.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error REST response; a 404 error for an unknown course.
	 */
	public function get_course_students( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$course_id = (int) $request->get_param( 'course_id' );

		// L-15: after the permission callback (a trainer of another course is already refused 403,
		// so this 404 is no existence oracle), an unknown course is an error, not an empty list.
		if ( ! CourseHelper::exists( $course_id ) ) {
			return new WP_Error(
				'dhcc_course_not_found',
				sprintf( CourseHelper::labels()['id_not_found'], $course_id ),
				[ 'status' => 404 ]
			);
		}

		$students = $this->test_email_sender->get_enrolled_students( $course_id );

		return rest_ensure_response( $students );
	}

	/**
	 * Head-counts for a course's students: how many are enrolled and how many receive its email.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error REST response `{ enrolled, recipients }`; a 404 error for an unknown course.
	 */
	public function get_course_students_summary( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$course_id = (int) $request->get_param( 'course_id' );

		// L-15: same order as the list route: permission first, then an unknown course is a 404.
		if ( ! CourseHelper::exists( $course_id ) ) {
			return new WP_Error(
				'dhcc_course_not_found',
				sprintf( CourseHelper::labels()['id_not_found'], $course_id ),
				[ 'status' => 404 ]
			);
		}

		return rest_ensure_response( ( new EmailService() )->student_roster_counts( $course_id ) );
	}

	/**
	 * Send a test guidance email.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error REST response; a 400 error for an invalid test date, a 422 error when the send fails.
	 */
	public function send_test_email( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$course_id = (int) $request->get_param( 'course_id' );
		$user_id   = (int) $request->get_param( 'user_id' );
		$test_date = TestEmailSender::normalise_test_date( sanitize_text_field( (string) $request->get_param( 'test_date' ) ) );
		$audience  = sanitize_text_field( $request->get_param( 'audience' ) );

		if ( null === $test_date ) {
			return new WP_Error(
				'dhcc_invalid_test_date',
				__( 'Please enter a valid date (YYYY-MM-DD).', 'dantian-course-cadence' ),
				[ 'status' => 400 ]
			);
		}

		$result = $this->test_email_sender->send_test_email( $course_id, $user_id, $test_date, $audience );

		if ( ! empty( $result['success'] ) ) {
			return rest_ensure_response( $result );
		}

		// PHP-66: a failed send is an error status (the AJAX twin answers 422), not a 200 with success:false.
		return new WP_Error(
			'dhcc_test_email_failed',
			$result['error'] ?? __( 'Unknown error', 'dantian-course-cadence' ),
			[ 'status' => 422 ]
		);
	}

	/**
	 * Return lessons for a course grouped by topic (F7).
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error REST response; a 404 error for an unknown course.
	 */
	public function get_course_lessons( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$course_id = (int) $request->get_param( 'course_id' );

		// L-15: after the permission callback (a trainer of another course is already refused 403,
		// so this 404 is no existence oracle), an unknown course is an error, not an empty list.
		if ( ! CourseHelper::exists( $course_id ) ) {
			return new WP_Error(
				'dhcc_course_not_found',
				sprintf( CourseHelper::labels()['id_not_found'], $course_id ),
				[ 'status' => 404 ]
			);
		}

		$lessons = Providers\LmsProviderRegistry::active()?->get_course_lessons( $course_id ) ?? [];

		// D-29: each lesson carries its duration and where it comes from (lms | cadence | none).
		return rest_ensure_response( LessonDurationService::decorate( $lessons ) );
	}

	/**
	 * Set or clear (minutes 0) the Cadence duration of one of a course's lessons (D-29).
	 *
	 * The lesson must be one the course lists, so the route writes no other post's meta. A lesson
	 * whose LMS stores a duration is refused: that value is edited in the LMS.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error The lesson's duration after the write, or an error.
	 */
	public function set_lesson_minutes( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$lesson_id = (int) $request->get_param( 'lesson_id' );
		$course_id = (int) $request->get_param( 'course_id' );
		$minutes   = (int) $request->get_param( 'minutes' );

		$in_course = false;
		foreach ( Providers\LmsProviderRegistry::active()?->get_course_lessons( $course_id ) ?? [] as $topic ) {
			foreach ( $topic['lessons'] ?? [] as $lesson ) {
				if ( (int) ( $lesson['id'] ?? 0 ) === $lesson_id ) {
					$in_course = true;
					break 2;
				}
			}
		}
		if ( ! $in_course ) {
			return new WP_Error( 'dhcc_lesson_not_in_course', __( 'That lesson is not one of this course’s lessons.', 'dantian-course-cadence' ), [ 'status' => 400 ] );
		}

		$result = LessonDurationService::set_cadence_minutes( $lesson_id, $minutes > 0 ? $minutes : null );
		if ( 'set_in_lms' === $result ) {
			return new WP_Error(
				'dhcc_lesson_minutes_set_in_lms',
				sprintf(
					/* translators: %s: LMS name, e.g. "Tutor LMS" */
					__( 'This lesson’s length is set in %s. Change it there.', 'dantian-course-cadence' ),
					Providers\LmsProviderRegistry::active()?->get_label() ?? ''
				),
				[ 'status' => 409 ]
			);
		}
		if ( true !== $result ) {
			return new WP_Error( 'dhcc_lesson_minutes_failed', __( 'Unable to save the lesson’s length. Nothing was changed.', 'dantian-course-cadence' ), [ 'status' => 'invalid_minutes' === $result ? 400 : 500 ] );
		}

		return rest_ensure_response( LessonDurationService::of( $lesson_id ) );
	}
}
