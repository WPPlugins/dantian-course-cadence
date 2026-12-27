<?php
/**
 * AJAX Handler for Trainer Edit Suggestions
 *
 * Handles AJAX requests for suggesting prompt edits from trainers.
 *
 * @package DantianCourseCadence
 * @param ?PromptEditService $edit_service Edit service.
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptEditService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/AjaxSecurity.php';

/**
 * Class TrainerEditAjaxHandler
 */
final class TrainerEditAjaxHandler {
	/**
	 * Prompt edit service
	 *
	 * @var PromptEditService
	 */
	private PromptEditService $edit_service;

	/**
	 * Constructor
	 *
	 * @param PromptEditService|null $edit_service Optional service instance.
	 */
	public function __construct( ?PromptEditService $edit_service = null ) {
		$this->edit_service = $edit_service ?? new PromptEditService();
	}

	/**
	 * AJAX action the trainer "suggest an edit" form sends.
	 */
	public const ACTION = 'dhcc_suggest_edit';

	/**
	 * Register AJAX hooks
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'wp_ajax_' . self::ACTION, [ $this, 'handle_suggest_edit' ] );
	}

	/**
	 * Handle trainer edit suggestion AJAX request
	 * Security fix: CRIT-003 - Verify user is trainer for the course
	 *
	 * @return void
	 */
	public function handle_suggest_edit(): void {
		check_ajax_referer( 'dhcc_trainer_edit', 'nonce' );
		AjaxSecurity::require_logged_in();

		$prompt_id = isset( $_POST['prompt_id'] ) ? absint( wp_unslash( $_POST['prompt_id'] ) ) : 0;

		if ( ! $prompt_id ) {
			wp_send_json_error( [ 'message' => __( 'This prompt could not be found. Reload the page and try again.', 'dantian-course-cadence' ) ], 400 );
		}

		// Get the course ID for this prompt (0 when the prompt does not exist, or is another provider's).
		$course_id = (int) $this->get_course_id_for_prompt( $prompt_id );

		// Verify user is a trainer assigned to this course, BEFORE the not-found answer: with no
		// course only an administrator passes, so a trainer is refused alike for a missing and a
		// foreign id (no existence oracle), as the REST prompt routes already do.
		AjaxSecurity::ensure_trainer_for_course(
			$course_id,
			__( 'Only trainers assigned to this course can suggest edits.', 'dantian-course-cadence' )
		);

		if ( ! $course_id ) {
			// Only an administrator reaches this.
			wp_send_json_error( [ 'message' => __( 'Prompt not found.', 'dantian-course-cadence' ) ], 404 );
		}

		// A crafted list would be stored as the word "Array": only text is a suggestion.
		foreach ( [ 'subject', 'body', 'reason' ] as $field ) {
			if ( isset( $_POST[ $field ] ) && ! is_string( $_POST[ $field ] ) ) {
				wp_send_json_error( [ 'message' => __( 'All fields are required.', 'dantian-course-cadence' ) ], 400 );
			}
		}

		// The body is narrowed to the prompt allow-list (PromptContent, its one owner), so the
		// suggestion is checked and stored exactly as it would ship.
		$subject = isset( $_POST['subject'] ) ? sanitize_text_field( wp_unslash( $_POST['subject'] ) ) : '';
		$body    = isset( $_POST['body'] ) ? wp_kses( wp_unslash( $_POST['body'] ), PromptContent::ALLOWED_TAGS ) : '';
		$reason  = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '';

		if ( ! $subject || ! $body || ! $reason ) {
			wp_send_json_error( [ 'message' => __( 'All fields are required.', 'dantian-course-cadence' ) ], 400 );
		}

		// The suggested subject is a varchar(255) column: refuse an over-long one by name, before the
		// insert would fail as an unexplained save error.
		if ( mb_strlen( $subject ) > PromptContent::SUBJECT_MAX_LENGTH ) {
			wp_send_json_error(
				[
					'message' => sprintf(
						/* translators: %d: the longest subject allowed, in characters. */
						__( 'Subject must be %d characters or fewer.', 'dantian-course-cadence' ),
						PromptContent::SUBJECT_MAX_LENGTH
					),
				],
				400
			);
		}

		// The body is bounded too: this action is open to non-admin trainers, and an unbounded body
		// would be stored and later diffed and mailed whole. Measured after sanitising, as stored.
		if ( mb_strlen( $body ) > PromptContent::BODY_MAX_LENGTH ) {
			wp_send_json_error(
				[
					'message' => sprintf(
						/* translators: %d: the longest body allowed, in characters. */
						__( 'Body must be %d characters or fewer.', 'dantian-course-cadence' ),
						PromptContent::BODY_MAX_LENGTH
					),
				],
				400
			);
		}

		$edit_id = $this->edit_service->suggest_edit( $prompt_id, get_current_user_id(), $subject, $body, $reason );

		if ( is_wp_error( $edit_id ) ) {
			wp_send_json_error( [ 'message' => $edit_id->get_error_message() ], $this->error_status( $edit_id ) );
		}

		if ( $edit_id ) {
			// The same rule the service used for the write (SBF-2: administrators only), so a
			// suggestion held for review is never reported as applied.
			$auto_approve = $this->edit_service->should_auto_approve( get_current_user_id() );
			$message      = $auto_approve
				? __( 'Your edit has been applied.', 'dantian-course-cadence' )
				: __( 'Your edit suggestion has been submitted for review.', 'dantian-course-cadence' );

			wp_send_json_success(
				[
					'message'      => $message,
					'edit_id'      => $edit_id,
					'auto_applied' => $auto_approve,
				]
			);
		} else {
			// The suggestion was valid but not stored: a server failure, not a refusal of the request.
			wp_send_json_error( [ 'message' => __( 'Failed to submit suggestion.', 'dantian-course-cadence' ) ], 500 );
		}
	}

	/**
	 * The HTTP status for a refusal the edit service returned.
	 *
	 * The service carries its own status in the error data (week-locked is 409, a failed store is
	 * 500). A refusal that names none is a rejected request, so 400. Only an integer 4xx/5xx is
	 * trusted: nothing else is a valid refusal status.
	 *
	 * @param \WP_Error $error The service's refusal.
	 * @return int HTTP status, 400 to 599.
	 */
	private function error_status( \WP_Error $error ): int {
		$data   = $error->get_error_data();
		$status = is_array( $data ) ? ( $data['status'] ?? null ) : null;

		return ( is_int( $status ) && $status >= 400 && $status <= 599 ) ? $status : 400;
	}

	/**
	 * Get course ID for a given prompt
	 * Security fix: CRIT-003 - Helper for access control
	 *
	 * @param int $prompt_id Prompt ID.
	 * @return int|null Course ID or null if not found.
	 */
	private function get_course_id_for_prompt( int $prompt_id ): ?int {
		global $wpdb;

		$course_id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Single-row lookup by primary key; no applicable transient key; called once per request.
			$wpdb->prepare(
				'SELECT t.course_id
				 FROM %i p
				 JOIN %i t ON p.timeline_id = t.id
				 WHERE p.id = %d
				 AND t.provider = %s
				 LIMIT 1',
				$wpdb->prefix . 'dhcc_prompts',
				$wpdb->prefix . 'dhcc_timelines',
				$prompt_id,
				// PHP-22: another provider's timeline on the same course id is not this course; its
				// prompt resolves to no course, so the membership check (D0029) refuses it.
				TimelineRepository::scoped_provider_id()
			)
		);

		return $course_id ? (int) $course_id : null;
	}
}
