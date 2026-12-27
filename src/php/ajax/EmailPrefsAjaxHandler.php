<?php
/**
 * AJAX handler for email preference toggles.
 *
 * Allows students to opt out of (or back into) guidance emails on a
 * per-course basis, and trainers to opt out of each kind of trainer email,
 * via the [dhcc_email_prefs] shortcode. Owns both stored preferences.
 *
 * @since 1.0.0
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/helpers/AjaxSecurity.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/EmailPrefsLink.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CourseHelper.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/SessionAllocation.php';

/**
 * Class EmailPrefsAjaxHandler
 */
final class EmailPrefsAjaxHandler {

	/**
	 * User option storing opted-out course IDs, as a JSON list.
	 *
	 * Course IDs are per site, so the list is a per-site user option (stored as
	 * `{blog_prefix}dhcc_email_prefs_optout`). A value written before it was per site sits
	 * under the bare key; get_user_option() falls back to it, so a legacy opt-out keeps
	 * suppressing until the user's first save on a site.
	 */
	public const META_KEY = 'dhcc_email_prefs_optout';

	/**
	 * User option storing the trainer email kinds a trainer opted out of, as a JSON list.
	 *
	 * Per site, like the student opt-out (stored as `{blog_prefix}dhcc_trainer_email_optout`).
	 */
	public const TRAINER_META_KEY = 'dhcc_trainer_email_optout';

	/**
	 * Trainer email kind: the weekly trainer guidance sent by the dispatch.
	 */
	public const TRAINER_WEEKLY_GUIDANCE = 'weekly_guidance';

	/**
	 * Trainer email kind: the edit-review notices (a suggestion received, approved or not approved).
	 */
	public const TRAINER_EDIT_REVIEW = 'edit_review';

	/**
	 * Every trainer email kind a trainer can opt out of.
	 */
	public const TRAINER_CATEGORIES = [ self::TRAINER_WEEKLY_GUIDANCE, self::TRAINER_EDIT_REVIEW ];

	/**
	 * Element id of the trainer section on the [dhcc_email_prefs] page, the fragment trainer
	 * emails link to.
	 */
	public const TRAINER_SECTION_ID = 'dcc-email-prefs-trainer-heading';

	/**
	 * AJAX action a student's email-preference toggle sends.
	 */
	public const ACTION = 'dhcc_update_email_prefs';

	/**
	 * AJAX action a trainer's email-preference toggle sends.
	 */
	public const TRAINER_ACTION = 'dhcc_update_trainer_email_prefs';

	/**
	 * AJAX action a trainer's per-course session choice sends (D-09).
	 */
	public const TRAINER_COURSE_MODE_ACTION = 'dhcc_update_trainer_course_mode';

	/**
	 * User option (per site, like the trainer opt-out) holding a trainer's per-course choice under
	 * the `trainer_choice` mode (D-09): a JSON object course_ref → 'mine'. A course that is absent
	 * is on all weeks.
	 */
	public const TRAINER_COURSE_MODE_KEY = 'dhcc_trainer_course_mode';

	/**
	 * Per-course choice: every week's trainer guidance (the default).
	 */
	public const COURSE_MODE_ALL = 'all';

	/**
	 * Per-course choice: only the weeks the trainer runs a tutorial or clinic.
	 */
	public const COURSE_MODE_MINE = 'mine';

	/**
	 * Register AJAX hooks.
	 */
	public function register_hooks(): void {
		add_action( 'wp_ajax_' . self::ACTION, [ $this, 'handle_update' ] );
		add_action( 'wp_ajax_' . self::TRAINER_ACTION, [ $this, 'handle_trainer_update' ] );
		add_action( 'wp_ajax_' . self::TRAINER_COURSE_MODE_ACTION, [ $this, 'handle_trainer_course_mode_update' ] );
	}

	/**
	 * Handle the AJAX request to set a trainer's per-course session choice (D-09).
	 *
	 * The nonce is the preferences page's; the write applies only to the current user's own meta;
	 * and the course must be one the user currently teaches (BOLA), else 403. Refused when the
	 * page does not offer the choice (no Training Hub allocation, or a site mode other than
	 * `trainer_choice`), where it has no meaning (D-09, D-17).
	 */
	public function handle_trainer_course_mode_update(): void {
		check_ajax_referer( 'dhcc_email_prefs', 'nonce' );
		AjaxSecurity::require_logged_in();

		$user_id   = get_current_user_id();
		$course_id = isset( $_POST['course_id'] ) ? absint( wp_unslash( $_POST['course_id'] ) ) : 0;
		$mode      = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '';

		if ( ! $course_id || ! in_array( $mode, [ self::COURSE_MODE_ALL, self::COURSE_MODE_MINE ], true ) || ! SessionAllocation::offers_trainer_choice() ) {
			wp_send_json_error( [ 'message' => __( 'This request could not be read. Reload the page and try again.', 'dantian-course-cadence' ) ], 400 );
		}

		$taught = array_map( static fn( array $c ): int => (int) $c['id'], CourseHelper::instructor_courses_for( $user_id ) );
		if ( ! in_array( $course_id, $taught, true ) ) {
			wp_send_json_error( [ 'message' => __( 'You can only choose for what you teach.', 'dantian-course-cadence' ) ], 403 );
		}

		$mine = self::get_trainer_own_session_courses( $user_id );
		$mine = self::COURSE_MODE_MINE === $mode ? array_merge( $mine, [ $course_id ] ) : array_diff( $mine, [ $course_id ] );
		self::set_trainer_own_session_courses( $user_id, $mine );

		wp_send_json_success(
			[
				'message' => self::COURSE_MODE_MINE === $mode
					? __( 'You will receive the session plan only in the weeks you run a session. Notices for the whole class still arrive.', 'dantian-course-cadence' )
					: __( 'You will receive every week.', 'dantian-course-cadence' ),
				'mode'    => $mode,
			]
		);
	}

	/**
	 * The courses a trainer set to "only my sessions" on this site (D-09).
	 *
	 * @param int $user_id User ID.
	 * @return int[] Course refs.
	 */
	public static function get_trainer_own_session_courses( int $user_id ): array {
		$raw = get_user_option( self::TRAINER_COURSE_MODE_KEY, $user_id );
		if ( is_string( $raw ) && '' !== $raw ) {
			$raw = json_decode( $raw, true );
		}
		if ( ! is_array( $raw ) ) {
			return [];
		}
		$mine = [];
		foreach ( $raw as $course_ref => $mode ) {
			if ( self::COURSE_MODE_MINE === $mode && absint( $course_ref ) > 0 ) {
				$mine[] = absint( $course_ref );
			}
		}
		return $mine;
	}

	/**
	 * Store the courses a trainer set to "only my sessions" on this site. The only writer: the
	 * AJAX choice and the no-JS form both save through it. An empty set deletes the option, so a
	 * trainer on all weeks everywhere stores nothing.
	 *
	 * @param int   $user_id     User ID.
	 * @param int[] $course_refs Courses on "only my sessions".
	 */
	public static function set_trainer_own_session_courses( int $user_id, array $course_refs ): void {
		$course_refs = array_values( array_unique( array_filter( array_map( 'absint', $course_refs ) ) ) );
		if ( empty( $course_refs ) ) {
			delete_user_option( $user_id, self::TRAINER_COURSE_MODE_KEY );
			return;
		}
		$map = [];
		foreach ( $course_refs as $course_ref ) {
			$map[ (string) $course_ref ] = self::COURSE_MODE_MINE;
		}
		update_user_option( $user_id, self::TRAINER_COURSE_MODE_KEY, wp_json_encode( $map ) );
	}

	/**
	 * Whether a trainer set a course to "only my sessions" (D-09).
	 *
	 * @param int $user_id    User ID.
	 * @param int $course_ref Course ref.
	 */
	public static function wants_own_sessions_only( int $user_id, int $course_ref ): bool {
		return in_array( $course_ref, self::get_trainer_own_session_courses( $user_id ), true );
	}

	/**
	 * Handle the AJAX request to toggle email preference for a course.
	 */
	public function handle_update(): void {
		check_ajax_referer( 'dhcc_email_prefs', 'nonce' );
		AjaxSecurity::require_logged_in();

		$user_id   = get_current_user_id();
		$course_id = isset( $_POST['course_id'] ) ? absint( wp_unslash( $_POST['course_id'] ) ) : 0;
		$opted_in  = isset( $_POST['opted_in'] ) && 'true' === sanitize_text_field( wp_unslash( $_POST['opted_in'] ) );

		if ( ! $course_id ) {
			wp_send_json_error( [ 'message' => __( 'This request could not be read. Reload the page and try again.', 'dantian-course-cadence' ) ], 400 );
		}

		$provider = Providers\LmsProviderRegistry::active();
		if ( $provider && ! $provider->is_user_enrolled( $user_id, $course_id ) ) {
			wp_send_json_error( [ 'message' => __( 'You are not enrolled in this course.', 'dantian-course-cadence' ) ], 403 );
		}

		$optout_ids = self::get_optout_course_ids( $user_id );

		if ( $opted_in ) {
			// Remove from opt-out list.
			$optout_ids = array_diff( $optout_ids, [ $course_id ] );
		} else {
			// Add to opt-out list.
			$optout_ids[] = $course_id;
		}

		self::set_optout_course_ids( $user_id, $optout_ids );

		wp_send_json_success(
			[
				'message'  => $opted_in
					? __( 'Emails re-enabled for this course.', 'dantian-course-cadence' )
					: __( 'Emails paused for this course.', 'dantian-course-cadence' ),
				'opted_in' => $opted_in,
			]
		);
	}

	/**
	 * Handle the AJAX request to toggle one kind of trainer email.
	 */
	public function handle_trainer_update(): void {
		check_ajax_referer( 'dhcc_email_prefs', 'nonce' );
		AjaxSecurity::require_logged_in();

		$user_id  = get_current_user_id();
		$category = isset( $_POST['category'] ) ? sanitize_key( wp_unslash( $_POST['category'] ) ) : '';
		$opted_in = isset( $_POST['opted_in'] ) && 'true' === sanitize_text_field( wp_unslash( $_POST['opted_in'] ) );

		if ( ! in_array( $category, self::TRAINER_CATEGORIES, true ) ) {
			wp_send_json_error( [ 'message' => __( 'This request could not be read. Reload the page and try again.', 'dantian-course-cadence' ) ], 400 );
		}

		// Trainers are membership-based (D0029): a trainer of any course here may choose.
		if ( ! CourseHelper::is_trainer( $user_id ) ) {
			wp_send_json_error( [ 'message' => __( 'Only trainers can change trainer email preferences.', 'dantian-course-cadence' ) ], 403 );
		}

		$optout = self::get_trainer_optout_categories( $user_id );
		$optout = $opted_in ? array_diff( $optout, [ $category ] ) : array_merge( $optout, [ $category ] );
		self::set_trainer_optout_categories( $user_id, $optout );

		wp_send_json_success(
			[
				'message'  => $opted_in
					? __( 'Trainer emails re-enabled.', 'dantian-course-cadence' )
					: __( 'Trainer emails paused.', 'dantian-course-cadence' ),
				'opted_in' => $opted_in,
			]
		);
	}

	/**
	 * Get the array of course IDs a user has opted out of on the current site (or, when
	 * nothing is saved for this site yet, in the legacy network-wide value).
	 *
	 * get_user_option() reads the per-site key first and falls back to the bare one.
	 *
	 * @param int $user_id User ID.
	 * @return int[] Array of opted-out course IDs.
	 */
	public static function get_optout_course_ids( int $user_id ): array {
		return self::decode_course_ids( get_user_option( self::META_KEY, $user_id ) );
	}

	/**
	 * Decode a stored opt-out list, in either stored form.
	 *
	 * @param mixed $raw The stored value: a JSON list, a native array, or nothing.
	 * @return int[] Course IDs.
	 */
	public static function decode_course_ids( mixed $raw ): array {
		if ( empty( $raw ) ) {
			return [];
		}

		// A value stored as a native array (WP serialises arrays into meta transparently)
		// must not reach the JSON-decode step below — decoding a non-string argument is an
		// uncaught TypeError on PHP 8. Honour it instead of dropping it: returning [] here
		// would quietly treat an opted-OUT user as opted IN.
		if ( is_array( $raw ) ) {
			return array_map( 'absint', $raw );
		}

		if ( ! is_string( $raw ) ) {
			return [];
		}

		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			return [];
		}

		return array_map( 'absint', $decoded );
	}

	/**
	 * Store the course IDs a user has opted out of on the current site.
	 *
	 * The only writer of the opt-out list: the AJAX toggle and the no-JS form both save
	 * through it, so the list always has one shape and one per-site home.
	 *
	 * @param int   $user_id    User ID.
	 * @param int[] $course_ids Opted-out course IDs.
	 */
	public static function set_optout_course_ids( int $user_id, array $course_ids ): void {
		$course_ids = array_values( array_unique( array_filter( array_map( 'absint', $course_ids ) ) ) );
		update_user_option( $user_id, self::META_KEY, wp_json_encode( $course_ids ) );
	}

	/**
	 * The trainer email kinds a user opted out of on the current site.
	 *
	 * @param int $user_id User ID.
	 * @return string[] A subset of TRAINER_CATEGORIES.
	 */
	public static function get_trainer_optout_categories( int $user_id ): array {
		$raw = get_user_option( self::TRAINER_META_KEY, $user_id );
		if ( is_string( $raw ) && '' !== $raw ) {
			$raw = json_decode( $raw, true );
		}
		if ( ! is_array( $raw ) ) {
			return [];
		}
		return array_values( array_intersect( self::TRAINER_CATEGORIES, $raw ) );
	}

	/**
	 * Store the trainer email kinds a user opted out of on the current site.
	 *
	 * The only writer: the AJAX toggle and the no-JS form both save through it.
	 *
	 * @param int      $user_id    User ID.
	 * @param string[] $categories Opted-out kinds; anything not in TRAINER_CATEGORIES is dropped.
	 */
	public static function set_trainer_optout_categories( int $user_id, array $categories ): void {
		update_user_option( $user_id, self::TRAINER_META_KEY, wp_json_encode( array_values( array_intersect( self::TRAINER_CATEGORIES, $categories ) ) ) );
	}

	/**
	 * Where a trainer manages trainer emails: the preferences page's trainer section.
	 *
	 * Empty when the email-preferences link is switched off in Settings, or no preferences
	 * page is set or published — the caller then omits the line.
	 *
	 * @return string Unescaped URL, or ''.
	 */
	public static function trainer_prefs_url(): string {
		if ( 'yes' !== get_option( 'dhcc_unsubscribe_enabled', 'yes' ) ) {
			return '';
		}
		$url = EmailPrefsLink::url();
		return '' === $url ? '' : $url . '#' . self::TRAINER_SECTION_ID;
	}

	/**
	 * Check whether a trainer opted out of one kind of trainer email.
	 *
	 * @param int    $user_id  User ID.
	 * @param string $category One of TRAINER_CATEGORIES.
	 * @return bool True if the trainer has opted out.
	 */
	public static function is_trainer_opted_out( int $user_id, string $category ): bool {
		return in_array( $category, self::get_trainer_optout_categories( $user_id ), true );
	}

	/**
	 * Check whether a user has opted out of emails for a given course.
	 *
	 * @param int $user_id   User ID.
	 * @param int $course_id Course ID.
	 * @return bool True if the user has opted out.
	 */
	public static function is_opted_out( int $user_id, int $course_id ): bool {
		return in_array( $course_id, self::get_optout_course_ids( $user_id ), true );
	}
}
