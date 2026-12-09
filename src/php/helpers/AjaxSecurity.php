<?php
/**
 * AJAX security helpers for Tutor Learning Guidance.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ajax security.
 *
 * @param string $action Action.
 * @param string $field Field.
 */
final class AjaxSecurity {
	/**
	 * Verify AJAX nonce for a request.
	 *
	 * @param string $action Nonce action.
	 * @param string $field  Request field containing nonce value.
	 */
	public static function verify_nonce( string $action, string $field = 'nonce' ): void {
		check_ajax_referer( $action, $field );
	}

	/**
	 * Require an authenticated user for AJAX access.
	 *
	 * @param string|null $message Optional response message.
	 */
	public static function require_logged_in( ?string $message = null ): void {
		if ( ! is_user_logged_in() ) {
			if ( null === $message ) {
				$message = __( 'Authentication required.', 'dantian-course-cadence' );
			}
			wp_send_json_error( [ 'message' => $message ], 401 );
		}
	}

	/**
	 * Require a specific capability for AJAX access.
	 *
	 * @param string      $capability Required capability.
	 * @param string|null $message    Optional response message.
	 */
	public static function require_capability( string $capability, ?string $message = null ): void {
		// $capability is a variable (this is a generic guard helper), so the sniff
		// cannot statically resolve it. Every caller passes a valid literal WP
		// capability — 'manage_options' (CourseStudents, ManualCatchup, Dispatch); no
		// dynamic/invalid capability reaches this method.
		if ( ! current_user_can( $capability ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- verified-safe indirection: all call sites pass a valid literal capability (manage_options).
			if ( null === $message ) {
				$message = __( 'Permission denied.', 'dantian-course-cadence' );
			}
			wp_send_json_error( [ 'message' => $message ], 403 );
		}
	}

	/**
	 * Ensure current user is assigned trainer for a course (or admin).
	 *
	 * @param int         $course_id Course ID.
	 * @param string|null $message   Optional response message.
	 */
	public static function ensure_trainer_for_course( int $course_id, ?string $message = null ): void {
		if ( ! self::user_is_trainer_for_course( get_current_user_id(), $course_id ) ) {
			if ( null === $message ) {
				$message = __( 'Only assigned trainers can access this resource.', 'dantian-course-cadence' );
			}
			wp_send_json_error( [ 'message' => $message ], 403 );
		}
	}

	/**
	 * Whether a user is an assigned trainer for a course, or an administrator.
	 *
	 * The single source of the "trainer for this course" rule: administrators
	 * (manage_options) are always exempt; anyone else must be one of the active LMS
	 * provider's instructors for the course. Used by the AJAX gate
	 * (ensure_trainer_for_course) and by PromptEditService's auto-approve check, so
	 * the control, the transport gate and the service can never disagree.
	 *
	 * @param int $user_id   User ID (0 / unknown users are never trainers).
	 * @param int $course_id Course ID.
	 * @return bool True when the user is an administrator or an assigned instructor.
	 */
	public static function user_is_trainer_for_course( int $user_id, int $course_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}

		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}

		$instructors = Providers\LmsProviderRegistry::active()?->get_course_instructors( $course_id ) ?? [];

		return in_array( $user_id, array_map( 'intval', $instructors ), true );
	}
}
