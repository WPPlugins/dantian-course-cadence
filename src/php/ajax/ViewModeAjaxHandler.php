<?php
/**
 * AJAX Handler for View Mode Preferences
 *
 * Handles AJAX requests for saving user view mode preferences.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/helpers/AjaxSecurity.php';

/**
 * Class ViewModeAjaxHandler
 */
final class ViewModeAjaxHandler {

	/**
	 * User option storing the trainer's view mode ('single' or 'multi').
	 *
	 * Per site (stored as `{blog_prefix}dhcc_trainer_view_mode`), like every preference this
	 * plugin keeps on a user. A value saved before it was per site sits under the bare key,
	 * which get_user_option() falls back to.
	 */
	public const META_KEY = 'dhcc_trainer_view_mode';

	/**
	 * AJAX action the trainer view toggle sends.
	 */
	public const ACTION = 'dhcc_save_view_mode';

	/**
	 * Register AJAX hooks
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'wp_ajax_' . self::ACTION, [ $this, 'handle_save_view_mode' ] );
	}

	/**
	 * Handle save view mode AJAX request
	 *
	 * @return void
	 */
	public function handle_save_view_mode(): void {
		check_ajax_referer( 'dhcc_trainer_edit', 'nonce' );
		AjaxSecurity::require_logged_in();

		// Trainers are membership-based (usually Subscribers), so authorise by
		// course assignment — the same rule as the trainer view — not a WP capability.
		$course_id = isset( $_POST['course_id'] ) ? absint( wp_unslash( $_POST['course_id'] ) ) : 0;

		if ( 0 === $course_id ) {
			wp_send_json_error( [ 'message' => __( 'Missing course.', 'dantian-course-cadence' ) ], 400 );
		}

		AjaxSecurity::ensure_trainer_for_course(
			$course_id,
			__( 'Only trainers assigned to this course can save this preference.', 'dantian-course-cadence' )
		);

		$mode = isset( $_POST['mode'] ) ? sanitize_text_field( wp_unslash( $_POST['mode'] ) ) : '';

		if ( ! in_array( $mode, [ 'single', 'multi' ], true ) ) {
			wp_send_json_error( [ 'message' => __( 'This request could not be read. Reload the page and try again.', 'dantian-course-cadence' ) ], 400 );
		}

		update_user_option( get_current_user_id(), self::META_KEY, $mode );
		wp_send_json_success( [ 'message' => __( 'View mode saved.', 'dantian-course-cadence' ) ] );
	}

	/**
	 * The view mode a user saved on the current site.
	 *
	 * @param int $user_id User ID.
	 * @return string 'single', 'multi', or '' when none is saved.
	 */
	public static function get_view_mode( int $user_id ): string {
		$mode = get_user_option( self::META_KEY, $user_id );
		return is_string( $mode ) ? $mode : '';
	}
}
