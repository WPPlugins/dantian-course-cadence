<?php
/**
 * REST routes and handlers for prompt CRUD, the timeline-prompts listing, and
 * prompt version history / rollback.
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
require_once DHCC_PLUGIN_DIR . '/src/php/services/SessionLinkService.php';

/**
 * Prompt REST controller.
 */
final class PromptRestController extends BaseRestController {

	/**
	 * Register prompt-related REST routes.
	 */
	public function register_routes(): void {
		RestNamespace::register_route(
			'/timeline-prompts/(?P<timeline_id>\d+)',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_timeline_prompts' ],
				'args'                => [
					'timeline_id' => [ 'validate_callback' => [ $this, 'validate_positive_int' ] ],
				],
				// Admins, or an instructor of the course that owns this timeline — the
				// course is resolved server-side from the stored timeline, and the
				// listing is filtered by the same timeline_id.
				'permission_callback' => [ $this, 'check_timeline_permission' ],
			]
		);

		RestNamespace::register_route(
			'/prompts',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'create_prompt' ],
				// Admins, or an instructor of the course that owns the requested
				// timeline — the course is resolved server-side from the stored
				// timeline, so a trainer cannot author into another course.
				'permission_callback' => [ $this, 'check_timeline_permission' ],
				'args'                => [
					'timeline_id'    => [
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					// A schema, not absint: week 0, "abc" or a negative number would store a
					// prompt no dispatch ever reaches. WP answers 400 rest_invalid_param.
					'week_number'    => [
						'required'          => true,
						'type'              => 'integer',
						'minimum'           => 1,
						'maximum'           => PromptService::MAX_WEEK_NUMBER,
						'validate_callback' => 'rest_validate_request_arg',
					],
					'audience'       => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => [ $this, 'validate_audience' ],
					],
					// D-21/D-31: an allow-list, so an unknown type is a 400; the repository still
					// stores a Notice only on a trainer prompt (D-23). Optional: absent keeps the type.
					'prompt_type'    => [
						'required'          => false,
						'type'              => 'string',
						'enum'              => [ PromptRepository::TYPE_GUIDANCE, PromptRepository::TYPE_NOTICE ],
						'validate_callback' => 'rest_validate_request_arg',
					],
					// maxLength is the varchar(255) column (PromptContent::SUBJECT_MAX_LENGTH). An arg with its
					// own sanitize_callback is only schema-checked when rest_validate_request_arg is named.
					'subject'        => [
						'required'          => true,
						'type'              => 'string',
						'minLength'         => 1,
						'maxLength'         => PromptContent::SUBJECT_MAX_LENGTH,
						'validate_callback' => [ $this, 'validate_required_text' ],
						'sanitize_callback' => 'sanitize_text_field',
					],
					'body'           => [
						'required'          => true,
						'type'              => 'string',
						'minLength'         => 1,
						'maxLength'         => PromptContent::BODY_MAX_LENGTH,
						'validate_callback' => [ $this, 'validate_required_text' ],
						'sanitize_callback' => 'wp_kses_post',
					],
					'attachments'    => [
						'validate_callback' => [ $this, 'validate_attachments' ],
						'sanitize_callback' => [ $this, 'sanitize_attachments' ],
					],
					'linked_lessons' => [ 'sanitize_callback' => [ $this, 'sanitize_json_field' ] ],
					'day_offset'     => [ 'sanitize_callback' => 'absint' ],
				],
			]
		);

		RestNamespace::register_route(
			'/prompts/(?P<prompt_id>\d+)',
			[
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => [ $this, 'update_prompt' ],
				'permission_callback' => [ $this, 'check_prompt_permission' ],
				'args'                => [
					'prompt_id'      => [
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					'timeline_id'    => [
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					'week_number'    => [
						'required'          => true,
						'type'              => 'integer',
						'minimum'           => 1,
						'maximum'           => PromptService::MAX_WEEK_NUMBER,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'absint',
					],
					'audience'       => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => [ $this, 'validate_audience' ],
					],
					// D-21/D-31: an allow-list, so an unknown type is a 400; the repository still
					// stores a Notice only on a trainer prompt (D-23). Optional: absent keeps the type.
					'prompt_type'    => [
						'required'          => false,
						'type'              => 'string',
						'enum'              => [ PromptRepository::TYPE_GUIDANCE, PromptRepository::TYPE_NOTICE ],
						'validate_callback' => 'rest_validate_request_arg',
					],
					// maxLength is the varchar(255) column (PromptContent::SUBJECT_MAX_LENGTH). An arg with its
					// own sanitize_callback is only schema-checked when rest_validate_request_arg is named.
					'subject'        => [
						'required'          => true,
						'type'              => 'string',
						'minLength'         => 1,
						'maxLength'         => PromptContent::SUBJECT_MAX_LENGTH,
						'validate_callback' => [ $this, 'validate_required_text' ],
						'sanitize_callback' => 'sanitize_text_field',
					],
					'body'           => [
						'required'          => true,
						'type'              => 'string',
						'minLength'         => 1,
						'maxLength'         => PromptContent::BODY_MAX_LENGTH,
						'validate_callback' => [ $this, 'validate_required_text' ],
						'sanitize_callback' => 'wp_kses_post',
					],
					'attachments'    => [
						'validate_callback' => [ $this, 'validate_attachments' ],
						'sanitize_callback' => [ $this, 'sanitize_attachments' ],
					],
					'linked_lessons' => [ 'sanitize_callback' => [ $this, 'sanitize_json_field' ] ],
					'day_offset'     => [ 'sanitize_callback' => 'absint' ],
				],
			]
		);

		RestNamespace::register_route(
			'/prompts/(?P<prompt_id>\d+)',
			[
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => [ $this, 'delete_prompt' ],
				'permission_callback' => [ $this, 'check_prompt_permission' ],
				'args'                => [
					'prompt_id' => [
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
				],
			]
		);

		// Insert-with-pushback (DB v6): the ONLY sanctioned way to move weeks.
		// Free-form week_number renumbering via PUT /prompts stays a 422 — an
		// explicit, atomic, audited operation is the guard against a stale edit
		// modal silently corrupting the series (see update_prompt()).
		RestNamespace::register_route(
			'/timelines/(?P<timeline_id>\d+)/weeks/insert',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'insert_week' ],
				'permission_callback' => [ $this, 'check_timeline_permission' ],
				'args'                => [
					'timeline_id' => [
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => [ $this, 'validate_positive_int' ],
					],
					'position'    => [
						'required'          => true,
						'type'              => 'integer',
						'minimum'           => 1,
						'maximum'           => PromptService::MAX_WEEK_NUMBER,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'absint',
					],
				],
			]
		);

		// Single-prompt move (DB v6). Explicit, atomic, audited — the sanctioned
		// alternative to the week_number 422 on plain PUT. Same permission as the
		// other prompt writes: authorization is scoped to the prompt's timeline,
		// and a move never leaves that timeline.
		RestNamespace::register_route(
			'/prompts/(?P<prompt_id>\d+)/move-preflight',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_move_preflight' ],
				'permission_callback' => [ $this, 'check_prompt_permission' ],
				'args'                => [
					'prompt_id' => [
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => [ $this, 'validate_positive_int' ],
					],
				],
			]
		);

		RestNamespace::register_route(
			'/prompts/(?P<prompt_id>\d+)/move',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'move_prompt' ],
				'permission_callback' => [ $this, 'check_prompt_permission' ],
				'args'                => [
					'prompt_id'     => [
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => [ $this, 'validate_positive_int' ],
					],
					'target_week'   => [
						'required'          => true,
						'type'              => 'integer',
						'minimum'           => 1,
						'maximum'           => PromptService::MAX_WEEK_NUMBER,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'absint',
					],
					'expected_week' => [
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => [ $this, 'validate_positive_int' ],
					],
					// 1.1.0 (D-31): send it again in the later week. Administrators only (D-32).
					'resend'        => [
						'type'    => 'boolean',
						'default' => false,
					],
				],
			]
		);

		RestNamespace::register_route(
			'/prompts/(?P<prompt_id>\d+)/versions',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_prompt_versions' ],
				// Same scope as rollback: the course is resolved from the stored
				// prompt's timeline, and the history is filtered by that prompt_id.
				'permission_callback' => [ $this, 'check_prompt_permission' ],
				'args'                => [
					'prompt_id' => [
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					// Keyset cursor: the previous page's `next_before`; absent for the newest page.
					'before'    => [
						'required'          => false,
						'default'           => 0,
						'sanitize_callback' => 'absint',
					],
				],
			]
		);

		RestNamespace::register_route(
			'/prompts/(?P<prompt_id>\d+)/versions/(?P<version_id>\d+)',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_prompt_version' ],
				// Same scope as the list; the version must belong to this prompt.
				'permission_callback' => [ $this, 'check_prompt_permission' ],
				'args'                => [
					'prompt_id'  => [
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					'version_id' => [
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
				],
			]
		);

		RestNamespace::register_route(
			'/prompts/(?P<prompt_id>\d+)/rollback/(?P<version_id>\d+)',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'rollback_prompt' ],
				// Scoped to the prompt's own course; rollback() refuses a version
				// that does not belong to this prompt.
				'permission_callback' => [ $this, 'check_prompt_permission' ],
				'args'                => [
					'prompt_id'  => [
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					'version_id' => [
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
				],
			]
		);
	}

	/**
	 * Validate a required prompt text field (subject or body): the arg's schema first, then that the
	 * value is not empty once it has been sanitised the way the route will store it. A value of
	 * only whitespace, or one the sanitiser strips to nothing, is an empty prompt, which no authoring
	 * surface produces. The 400 names the field so the client can map it beside the input.
	 *
	 * @param mixed           $value   Submitted value.
	 * @param WP_REST_Request $request REST request.
	 * @param string          $param   Argument name.
	 * @return true|WP_Error True when valid.
	 */
	public function validate_required_text( $value, WP_REST_Request $request, string $param ): bool|WP_Error {
		$valid = rest_validate_request_arg( $value, $request, $param );
		if ( true !== $valid ) {
			return $valid;
		}

		$clean = 'body' === $param ? wp_kses_post( (string) $value ) : sanitize_text_field( (string) $value );
		if ( '' === trim( $clean ) ) {
			return new WP_Error(
				'rest_invalid_param',
				sprintf(
					/* translators: %s: the name of the field that was left empty (subject or body). */
					__( '%s must not be empty.', 'dantian-course-cadence' ),
					$param
				)
			);
		}

		return true;
	}

	/**
	 * Get prompts for a timeline.
	 *
	 * Each prompt carries the state of its week so the workspace list can show it: `week_start`
	 * (Y-m-d, break-aware; null on a Rolling timeline, whose weeks start per student),
	 * `is_current_week`, `lock_reason` (the reason trainers cannot edit the week, '' when
	 * they can; administrators are exempt from the lock) and `lock_kind` ('delivered'|'past'|'',
	 * the kind of lock behind that sentence, so the admin UI can word it for its own reader). The state is worked out once per
	 * request, one read of the sent weeks and one date per distinct week, never per prompt.
	 * D-44 (1.1.0) adds `sent` (someone was sent this timeline's week, Rolling included) and
	 * `send_date`, `send_past`, `received`, `recipients`, filled in for a fixed timeline (null, false,
	 * 0 and 0 on Rolling): `send_date` (the week's dispatch, site-local
	 * Y-m-d H:i:s, from TimelineService::dispatch_at_for_week(); null when no dispatch sends it),
	 * `send_past` (that dispatch time has passed, in site time, so the list words it in the past),
	 * and `received` of `recipients` (the class's
	 * current recipients for that week's audiences, and how many of them were sent it). Counts only.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response REST response.
	 */
	public function get_timeline_prompts( WP_REST_Request $request ): WP_REST_Response {
		$timeline_id = (int) $request->get_param( 'timeline_id' );
		$prompts     = $this->prompt_service->get_all_prompts_for_timeline( $timeline_id );
		$week_state  = $this->week_state_for_prompts( $this->permitted_timeline( $timeline_id ), $prompts );

		return rest_ensure_response(
			array_map(
				static fn( $prompt ) => [
					'id'              => (int) $prompt['id'],
					'week'            => (int) $prompt['week_number'],
					'audience'        => $prompt['audience'],
					'prompt_type'     => PromptRepository::type_of( $prompt ),
					'subject'         => $prompt['subject'],
					'body'            => $prompt['body'],
					'day_offset'      => (int) $prompt['day_offset'],
					'timeline_id'     => (int) $prompt['timeline_id'],
					'attachments'     => (array) json_decode( $prompt['attachments'] ?? '[]', true ),
					'placeholders'    => (array) json_decode( $prompt['placeholders'] ?? '[]', true ),
					'linked_lessons'  => (array) json_decode( $prompt['linked_lessons'] ?? '[]', true ),
					'session_link'    => SessionLinkService::link_of( $prompt ),
					'week_start'      => $week_state[ (int) $prompt['week_number'] ]['week_start'] ?? null,
					'is_current_week' => $week_state[ (int) $prompt['week_number'] ]['is_current_week'] ?? false,
					'lock_reason'     => $week_state[ (int) $prompt['week_number'] ]['lock_reason'] ?? '',
					'lock_kind'       => $week_state[ (int) $prompt['week_number'] ]['lock_kind'] ?? '',
					'send_date'       => $week_state[ (int) $prompt['week_number'] ]['send_date'] ?? null,
					'send_past'       => $week_state[ (int) $prompt['week_number'] ]['send_past'] ?? false,
					'send_paused'     => $week_state[ (int) $prompt['week_number'] ]['send_paused'] ?? false,
					'sent'            => $week_state[ (int) $prompt['week_number'] ]['sent'] ?? false,
					'received'        => $week_state[ (int) $prompt['week_number'] ]['received'] ?? 0,
					'recipients'      => $week_state[ (int) $prompt['week_number'] ]['recipients'] ?? 0,
				],
				$prompts
			)
		);
	}

	/**
	 * The calendar state of every week the given prompts sit in.
	 *
	 * Uses the same rules the trainer view and the suggest/approve guards apply: the break-aware
	 * week start, the current week floored at 1 for the lock, and the delivered weeks read once
	 * for the course, so the list can never disagree with the enforcement.
	 *
	 * @param array|null $timeline Timeline row, or null when it does not exist.
	 * @param array      $prompts  Prompt rows of the timeline.
	 * @return array<int, array{week_start: string|null, is_current_week: bool, lock_reason: string, lock_kind: string, sent: bool, send_date?: string|null, send_past?: bool, send_paused?: bool, received?: int, recipients?: int}> State keyed by week number; the last five only for a fixed timeline.
	 */
	private function week_state_for_prompts( ?array $timeline, array $prompts ): array {
		if ( ! $timeline || ! $prompts ) {
			return [];
		}

		$is_rolling = TimelineService::is_rolling( $timeline );
		$current    = $is_rolling ? 0 : $this->timeline_service->calculate_week_number( $timeline, current_time( 'Y-m-d' ) );
		$sent_users = ( new EmailTrackingRepository() )->get_sent_users_by_week( (int) $timeline['id'] );
		$delivery   = $is_rolling ? null : $this->delivery_by_week( $timeline, $prompts, $sent_users );
		$now        = current_time( 'mysql' );
		$meta       = json_decode( $timeline['meta'] ?? '{}', true );
		$paused     = is_array( $meta ) && ! empty( $meta['email_paused'] );

		$state = [];
		foreach ( $prompts as $prompt ) {
			$week = (int) $prompt['week_number'];
			if ( isset( $state[ $week ] ) ) {
				continue;
			}

			$start = $is_rolling ? null : $this->timeline_service->week_start_date( $timeline, $week );

			$state[ $week ] = [
				'week_start'      => $start ? $start->format( 'Y-m-d' ) : null,
				'is_current_week' => ! $is_rolling && $current === $week,
				'lock_reason'     => PromptEditService::lock_reason_for_timeline( $timeline, $week, max( 1, $current ), ! empty( $sent_users[ $week ] ) ),
				'lock_kind'       => PromptEditService::lock_kind_for_timeline( $timeline, $week, max( 1, $current ), ! empty( $sent_users[ $week ] ) ),
			];
			// D-44: `sent` for every timeline (the edit dialog warns on a Rolling week too); the
			// date and the counts only for a fixed one, whose weeks have one shared dispatch.
			$state[ $week ]['sent'] = ! empty( $sent_users[ $week ] );
			if ( null !== $delivery ) {
				$send_date       = $this->timeline_service->dispatch_at_for_week( $timeline, $week );
				$state[ $week ] += [
					'send_date'   => $send_date,
					'send_past'   => null !== $send_date && $send_date <= $now,
					// The timeline's email is paused: no week has a dispatch until it resumes.
					'send_paused' => $paused,
					'received'    => count( array_intersect_key( $delivery['sent'][ $week ] ?? [], $delivery['recipients'][ $week ] ) ),
					'recipients'  => count( $delivery['recipients'][ $week ] ),
				];
			}
		}

		return $state;
	}

	/**
	 * D-44: per week of a fixed timeline, who was sent it (one ledger read for the timeline) and
	 * who its recipients are now: the class's students when the week has a student prompt, its
	 * trainers when it has a trainer prompt, less anyone opted out, as the weekly dispatch counts them.
	 *
	 * @param array $timeline Timeline row.
	 * @param array $prompts  Prompt rows of the timeline.
	 * @param array $sent     EmailTrackingRepository::get_sent_users_by_week() for the timeline.
	 * @return array{sent: array<int, array<int, true>>, recipients: array<int, array<int, true>>}
	 */
	private function delivery_by_week( array $timeline, array $prompts, array $sent ): array {
		$course_id = (int) $timeline['course_id'];
		$email     = new EmailService();
		$students  = $email->get_users_for_course( $course_id, 'student' );
		$trainers  = $email->get_users_for_course( $course_id, 'trainer' );
		$everyone  = array_values( array_unique( array_merge( $students, $trainers ) ) );
		if ( [] !== $everyone ) {
			update_meta_cache( 'user', $everyone );
		}
		$students = array_fill_keys( array_filter( $students, static fn( int $uid ): bool => ! EmailPrefsAjaxHandler::is_opted_out( $uid, $course_id ) ), true );
		$trainers = array_fill_keys( array_filter( $trainers, static fn( int $uid ): bool => ! EmailPrefsAjaxHandler::is_trainer_opted_out( $uid, EmailPrefsAjaxHandler::TRAINER_WEEKLY_GUIDANCE ) ), true );

		$audiences = [];
		foreach ( $prompts as $prompt ) {
			$week = (int) $prompt['week_number'];
			if ( in_array( $prompt['audience'], [ 'student', 'both' ], true ) ) {
				$audiences[ $week ]['student'] = true;
			}
			if ( in_array( $prompt['audience'], [ 'trainer', 'both' ], true ) ) {
				$audiences[ $week ]['trainer'] = true;
			}
		}
		$recipients = [];
		foreach ( $audiences as $week => $for ) {
			$recipients[ $week ] = ( isset( $for['student'] ) ? $students : [] ) + ( isset( $for['trainer'] ) ? $trainers : [] );
		}

		return [
			'sent'       => $sent,
			'recipients' => $recipients,
		];
	}

	/**
	 * Create a prompt record.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response REST response.
	 */
	public function create_prompt( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		// Guard: verify the target timeline exists before inserting — mirrors the
		// check_timeline_permission() guard used on update/delete routes.
		$timeline_id = (int) $request->get_param( 'timeline_id' );
		$timeline    = $this->permitted_timeline( $timeline_id );
		if ( ! $timeline ) {
			return new WP_Error(
				'timeline_not_found',
				__( 'The specified timeline does not exist.', 'dantian-course-cadence' ),
				[ 'status' => 404 ]
			);
		}

		// D-4: an instructor cannot add content to a past or already-sent week, the same lock
		// update, delete, move, insert and rollback enforce. Administrators and Rolling pass.
		$week_number = (int) $request->get_param( 'week_number' );
		$locked      = $this->reject_trainer_locked_weeks( $timeline, $week_number, $week_number );
		if ( $locked ) {
			return $locked;
		}

		// Attachments come as an array from the REST API.
		$attachments = $request->get_param( 'attachments' );
		$audience    = $request->get_param( 'audience' );

		$prompt_id = $this->prompt_service->create_prompt(
			[
				'timeline_id'    => $timeline_id,
				'week_number'    => $week_number,
				'day_offset'     => (int) $request->get_param( 'day_offset' ),
				'audience'       => sanitize_text_field( $audience ),
				'subject'        => $request->get_param( 'subject' ),
				'body'           => $request->get_param( 'body' ),
				'attachments'    => is_array( $attachments ) ? $attachments : [],
				// Nothing renders from placeholders and the route does not accept them.
				'placeholders'   => [],
				'linked_lessons' => $this->sanitize_linked_lessons( $request->get_param( 'linked_lessons' ), (int) $timeline['course_id'] ),
				'prompt_type'    => (string) $request->get_param( 'prompt_type' ),
			]
		);

		if ( ! $prompt_id ) {
			return new WP_Error(
				'prompt_save_failed',
				'' !== (string) get_option( 'dhcc_migration_incomplete', '' )
					? self::incomplete_update_message()
					: __( 'Unable to save the prompt. Check there are no database constraints blocking this timeline.', 'dantian-course-cadence' ),
				[ 'status' => 500 ]
			);
		}

		return rest_ensure_response( [ 'id' => $prompt_id ] );
	}

	/**
	 * Update a prompt record.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error REST response or error.
	 */
	public function update_prompt( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$prompt_id = (int) $request->get_param( 'prompt_id' );

		// Guard: week_number stays immutable on plain update even under the DB v6
		// content-identity model — free-form renumbering from a (possibly stale)
		// edit modal is a mass-assignment hazard. Movement goes through the
		// explicit, atomic, audited POST /prompts/{id}/move (one prompt, with an
		// expected-week concurrency check) or POST /timelines/{id}/weeks/insert
		// (whole-series pushback).
		$existing_prompt = $this->permitted_prompt( $prompt_id );
		if ( ! $existing_prompt ) {
			// Only an administrator reaches this (check_prompt_permission() answers a non-admin
			// the same "forbidden" for a missing and a foreign id), so there is no existence oracle.
			return new WP_Error(
				'prompt_not_found',
				__( 'The specified prompt does not exist.', 'dantian-course-cadence' ),
				[ 'status' => 404 ]
			);
		}

		// D-4: an instructor cannot rewrite a sent or past week (after the 404, so no oracle).
		$locked = $this->reject_trainer_locked_week( $prompt_id );
		if ( $locked ) {
			return $locked;
		}

		if ( (int) $existing_prompt['week_number'] !== (int) $request->get_param( 'week_number' ) ) {
			return new WP_Error(
				'week_number_immutable',
				__( 'The week number cannot be changed while editing a prompt. Use “Move to another week” on this prompt, or insert a week from the timeline workspace to shift the whole series.', 'dantian-course-cadence' ),
				[ 'status' => 422 ]
			);
		}

		// Guard (MED-1): timeline_id is immutable on update. check_prompt_permission()
		// authorizes the caller against the prompt's CURRENT timeline/course only — it
		// never re-authorizes a different destination. Allowing the body timeline_id to
		// re-parent the prompt would let a trainer move it into a timeline (course) they
		// are not assigned to (object-level authorization / BOLA). Cross-timeline
		// reassignment also has no product use case under the position-keyed delivery
		// model (DECISIONS 2026-06-11). Reject a mismatch rather than re-parent.
		if ( (int) $existing_prompt['timeline_id'] !== (int) $request->get_param( 'timeline_id' ) ) {
			return new WP_Error(
				'timeline_id_immutable',
				__( 'A prompt cannot be moved to a different timeline after it has been created. Delete and recreate the prompt in the target timeline.', 'dantian-course-cadence' ),
				[ 'status' => 422 ]
			);
		}

		// Linked lessons are scoped to the course that owns the prompt's (immutable) timeline.
		$timeline  = $this->permitted_timeline( (int) $existing_prompt['timeline_id'] );
		$course_id = (int) ( $timeline['course_id'] ?? 0 );

		// Attachments come as an array from the REST API.
		$attachments = $request->get_param( 'attachments' );
		$audience    = $request->get_param( 'audience' );

		$fields = [
			'timeline_id'    => (int) $request->get_param( 'timeline_id' ),
			'week_number'    => (int) $request->get_param( 'week_number' ),
			'day_offset'     => (int) $request->get_param( 'day_offset' ),
			'audience'       => sanitize_text_field( $audience ),
			'subject'        => $request->get_param( 'subject' ),
			'body'           => $request->get_param( 'body' ),
			'attachments'    => is_array( $attachments ) ? $attachments : [],
			'linked_lessons' => $this->sanitize_linked_lessons( $request->get_param( 'linked_lessons' ), $course_id, $this->sanitize_json_field( $existing_prompt['linked_lessons'] ?? [] ) ),
		];
		// D-21: an update that does not name the type keeps it (an older editor, a partial client).
		if ( null !== $request->get_param( 'prompt_type' ) ) {
			$fields['prompt_type'] = (string) $request->get_param( 'prompt_type' );
		}

		// F1: snapshot and write as one unit, so a failed write leaves no version row.
		$updated = $this->version_service->update_with_snapshot( $prompt_id, $fields );

		if ( ! $updated ) {
			return new WP_Error(
				'prompt_update_failed',
				'' !== (string) get_option( 'dhcc_migration_incomplete', '' )
					? self::incomplete_update_message()
					: __( 'Unable to update the prompt.', 'dantian-course-cadence' ),
				[ 'status' => 500 ]
			);
		}

		return rest_ensure_response( [ 'updated' => true ] );
	}

	/**
	 * Why a save failed while the plugin's database update is incomplete (D-35): a Notice needs
	 * the DB v2 column, and the admin notice already names the failing step.
	 */
	private static function incomplete_update_message(): string {
		return __( 'Unable to save the prompt: the plugin\'s database update has not completed, so a Notice cannot be stored yet. Ordinary prompts still save. An administrator can see the database update notice in the dashboard.', 'dantian-course-cadence' );
	}

	/**
	 * Delete a prompt record.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error REST response or error.
	 */
	public function delete_prompt( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$prompt_id = (int) $request->get_param( 'prompt_id' );

		// D-4: an instructor cannot delete a sent or past week's prompt.
		$locked = $this->reject_trainer_locked_week( $prompt_id );
		if ( $locked ) {
			return $locked;
		}

		// Only an administrator reaches this for a missing id (check_prompt_permission() refuses the rest).
		if ( ! $this->permitted_prompt( $prompt_id ) ) {
			return new WP_Error(
				'prompt_not_found',
				__( 'The specified prompt does not exist.', 'dantian-course-cadence' ),
				[ 'status' => 404 ]
			);
		}

		$deleted = $this->prompt_service->delete_prompt( $prompt_id );

		if ( ! $deleted ) {
			return new WP_Error(
				'prompt_delete_failed',
				__( 'Unable to delete the prompt.', 'dantian-course-cadence' ),
				[ 'status' => 500 ]
			);
		}

		return rest_ensure_response( [ 'deleted' => true ] );
	}

	/**
	 * Insert an empty week at a position, shifting later weeks up by one.
	 *
	 * DB v6 insert-with-pushback. Admins or the timeline course's instructor
	 * (check_timeline_permission); atomic (prompts + legacy delivery
	 * rows shift in one transaction); audit-logged as dhcc_week_inserted. Returns
	 * the new max week and a weeks_exceed_timeline flag so the UI can prompt the
	 * trainer to extend the timeline end date when the shift pushes content past
	 * the date-derived boundary (weeks past it simply never dispatch). A non-admin is
	 * refused (409 `dhcc_week_locked`) at or below a sent or past week of a Fixed timeline.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error REST response or error.
	 */
	public function insert_week( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$timeline_id = (int) $request->get_param( 'timeline_id' );
		$position    = (int) $request->get_param( 'position' );

		$timeline = $this->permitted_timeline( $timeline_id );
		if ( ! $timeline ) {
			return new WP_Error(
				'timeline_not_found',
				__( 'The specified timeline does not exist.', 'dantian-course-cadence' ),
				[ 'status' => 404 ]
			);
		}

		// D-4: inserting at a position shifts every week from it upward, delivery rows
		// included, so an instructor may not insert at or below a sent or past week.
		$locked = $this->reject_trainer_locked_weeks( $timeline, $position, $this->prompt_service->get_max_week_number( $timeline_id ) );
		if ( $locked ) {
			return $locked;
		}

		$result = $this->prompt_service->insert_week( $timeline_id, $position );
		if ( null === $result ) {
			return new WP_Error(
				'week_insert_failed',
				__( 'Could not insert the week. The position must be between 1 and the week after the last existing week.', 'dantian-course-cadence' ),
				[ 'status' => 422 ]
			);
		}

		// Does the shifted series still fit inside the timeline's date range?
		// A Rolling timeline has no end (get_total_weeks() is 0), so there is nothing to exceed.
		$total_weeks = TimelineService::get_total_weeks( $timeline );

		return rest_ensure_response(
			[
				'inserted_at'           => $position,
				'prompts_shifted'       => $result['shifted'],
				'max_week'              => $result['max_week'],
				'weeks_exceed_timeline' => $total_weeks > 0 && $result['max_week'] > $total_weeks,
			]
		);
	}

	/**
	 * Preflight a single-prompt week move: may it move, and with what advisory?
	 *
	 * Lets the move dialog tell the trainer the truth BEFORE they commit — how
	 * many students already received this prompt (they will not receive it
	 * again — dedupe runs on prompt_id), or why the move is refused.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error REST response or error.
	 */
	public function get_move_preflight( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$prompt_id = (int) $request->get_param( 'prompt_id' );

		$preflight = $this->prompt_service->get_move_preflight( $prompt_id );
		if ( null === $preflight ) {
			return new WP_Error(
				'prompt_not_found',
				__( 'The specified prompt does not exist.', 'dantian-course-cadence' ),
				[ 'status' => 404 ]
			);
		}

		$preflight['blocked_message'] = $preflight['can_move']
			? ''
			: __( 'This prompt cannot be moved: its week has delivery records from before the tracking upgrade that were shared by prompts sent to the same people (an “everyone” prompt, or two prompts for the same audience), so a record cannot be tied to just this one. To place it elsewhere, recreate it at the week you want.', 'dantian-course-cadence' );

		// A note the modal can show when the move IS allowed but will re-point some
		// pre-upgrade delivery records (audience-split or sole-prompt lockstep).
		$preflight['legacy_note'] = ( $preflight['can_move'] && $preflight['legacy_rows'] > 0 )
			? __( 'This week has delivery records from before the tracking upgrade; the ones for this prompt will move with it so past recipients are not emailed again.', 'dantian-course-cadence' )
			: '';

		return rest_ensure_response( $preflight );
	}

	/**
	 * Move one prompt to a different week.
	 *
	 * The sanctioned alternative to the week_number 422 on plain PUT: an
	 * explicit, atomic, audited operation carrying an expected_week so a stale
	 * edit modal cannot renumber content that moved underneath it. Refusals are
	 * mapped to 409 for a concurrency loss or a locked week (D-4, non-admins) and 422 for a
	 * rule violation.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error REST response or error.
	 */
	public function move_prompt( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$prompt_id     = (int) $request->get_param( 'prompt_id' );
		$target_week   = (int) $request->get_param( 'target_week' );
		$expected_week = (int) $request->get_param( 'expected_week' );
		$resend        = (bool) $request->get_param( 'resend' );

		// D-32: sending a prompt again is a delivery decision, kept to administrators.
		if ( $resend && ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'dhcc_resend_forbidden', __( 'Only an administrator can send a prompt again.', 'dantian-course-cadence' ), [ 'status' => rest_authorization_required_code() ] );
		}

		// D-4: an instructor cannot move a prompt out of, or into, a sent or past week.
		$locked = $this->reject_trainer_locked_week( $prompt_id );
		if ( ! $locked ) {
			$prompt   = $this->permitted_prompt( $prompt_id );
			$timeline = $prompt ? $this->permitted_timeline( (int) $prompt['timeline_id'] ) : null;
			$locked   = $timeline ? $this->reject_trainer_locked_weeks( $timeline, $target_week, $target_week ) : null;
		}
		if ( $locked ) {
			return $locked;
		}

		$result = $this->prompt_service->move_prompt( $prompt_id, $target_week, $expected_week, $resend );

		if ( is_array( $result ) ) {
			return rest_ensure_response( $result );
		}

		$errors = [
			'prompt_not_found'            => [
				404,
				__( 'The specified prompt does not exist.', 'dantian-course-cadence' ),
			],
			'week_changed'                => [
				409,
				__( 'This prompt has moved since you opened it. Reload the timeline and try again.', 'dantian-course-cadence' ),
			],
			'no_change'                   => [
				422,
				__( 'The prompt is already at that week.', 'dantian-course-cadence' ),
			],
			'invalid_target_week'         => [
				422,
				__( 'The destination week must be 1 or higher.', 'dantian-course-cadence' ),
			],
			'legacy_rows_ambiguous'       => [
				422,
				__( 'This prompt cannot be moved: its week has delivery records from before the tracking upgrade that were shared by prompts sent to the same people (an “everyone” prompt, or two prompts for the same audience), so a record cannot be tied to just this one. To place it elsewhere, recreate it at the week you want.', 'dantian-course-cadence' ),
			],
			'role_resolution_unavailable' => [
				422,
				__( 'This prompt can normally be moved, but its recipients cannot be determined right now because no LMS provider is active. Activate the course’s LMS and try again.', 'dantian-course-cadence' ),
			],
			'move_failed'                 => [
				500,
				__( 'Unable to move the prompt. No changes were made.', 'dantian-course-cadence' ),
			],
			'resend_not_later'            => [
				422,
				__( 'A prompt can be sent again only when it moves to a later week.', 'dantian-course-cadence' ),
			],
			'resend_legacy_rows'          => [
				422,
				__( 'This prompt cannot be sent again: its week has delivery records from before the tracking upgrade that cannot be tied to just this prompt. Move it without sending it again.', 'dantian-course-cadence' ),
			],
			'resend_rolling'              => [
				422,
				__( 'A prompt on a rolling timeline cannot be sent again: each student has their own week. Move it without sending it again.', 'dantian-course-cadence' ),
			],
			'resend_target_dispatched'    => [
				422,
				__( 'That week’s emails have already gone out, so the prompt cannot be sent again with them. Move it without sending it again.', 'dantian-course-cadence' ),
			],
		];

		$error = $errors[ $result ] ?? [ 500, __( 'Unable to move the prompt.', 'dantian-course-cadence' ) ];

		return new WP_Error( (string) $result, $error[1], [ 'status' => $error[0] ] );
	}

	/**
	 * Get one page of a prompt's version history, newest first.
	 *
	 * The response is `{ versions, has_more, next_before }`: pass `next_before` back as
	 * `before` for the next (older) page. Versions leave the body out; read it from
	 * get_prompt_version().
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error REST response or error.
	 */
	public function get_prompt_versions( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$prompt_id = (int) $request->get_param( 'prompt_id' );
		if ( ! $this->permitted_prompt( $prompt_id ) ) {
			return $this->prompt_not_found_error();
		}

		return rest_ensure_response(
			$this->version_service->get_history_page( $prompt_id, (int) $request->get_param( 'before' ) )
		);
	}

	/**
	 * Get one version of a prompt, with its body.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error REST response or error.
	 */
	public function get_prompt_version( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$prompt_id = (int) $request->get_param( 'prompt_id' );
		if ( ! $this->permitted_prompt( $prompt_id ) ) {
			return $this->prompt_not_found_error();
		}

		$version = $this->version_service->get_version( $prompt_id, (int) $request->get_param( 'version_id' ) );
		if ( null === $version ) {
			return new WP_Error(
				'version_not_found',
				__( 'The specified version does not exist for this prompt.', 'dantian-course-cadence' ),
				[ 'status' => 404 ]
			);
		}

		return rest_ensure_response( $version );
	}

	/**
	 * Rollback a prompt to a previous version.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error REST response or error.
	 */
	public function rollback_prompt( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$prompt_id  = (int) $request->get_param( 'prompt_id' );
		$version_id = (int) $request->get_param( 'version_id' );

		if ( ! $this->permitted_prompt( $prompt_id ) ) {
			return $this->prompt_not_found_error();
		}

		// D-4: an instructor cannot roll back a sent or past week's prompt.
		$locked = $this->reject_trainer_locked_week( $prompt_id );
		if ( $locked ) {
			return $locked;
		}

		$success = $this->version_service->rollback( $prompt_id, $version_id );

		if ( $success ) {
			return rest_ensure_response(
				[
					'success' => true,
					'message' => __( 'Prompt rolled back successfully.', 'dantian-course-cadence' ),
				]
			);
		}

		return new WP_Error(
			'rollback_failed',
			__( 'Failed to rollback prompt. Version not found or does not belong to this prompt.', 'dantian-course-cadence' ),
			[ 'status' => 400 ]
		);
	}

	/**
	 * The 404 returned when a prompt no longer exists.
	 *
	 * @return WP_Error Error.
	 */
	private function prompt_not_found_error(): WP_Error {
		return new WP_Error(
			'prompt_not_found',
			__( 'The specified prompt does not exist.', 'dantian-course-cadence' ),
			[ 'status' => 404 ]
		);
	}
}
