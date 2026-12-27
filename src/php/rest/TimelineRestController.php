<?php
/**
 * REST routes and handlers for timeline CRUD and the per-timeline email-pause
 * toggle, plus the course-timelines listing.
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
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/DateHelper.php';
require_once DHCC_PLUGIN_DIR . '/src/php/rest/RestNamespace.php';

/**
 * Timeline REST controller.
 */
final class TimelineRestController extends BaseRestController {

	/**
	 * Register timeline-related REST routes.
	 */
	public function register_routes(): void {
		RestNamespace::register_route(
			'/course-timelines/(?P<course_id>\d+)',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_course_timelines' ],
				'args'                => [
					'course_id' => [ 'validate_callback' => [ $this, 'validate_positive_int' ] ],
				],
				// Admins, or an instructor of this course. The course IS the resource
				// here, and the permission check and the listing read the same
				// course_id, so the response never reaches past the authorized course.
				'permission_callback' => [ $this, 'check_course_permission' ],
			]
		);

		RestNamespace::register_route(
			'/timelines',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'create_timeline' ],
				'permission_callback' => [ $this, 'check_course_permission' ],
				'args'                => [
					// A schema, not absint: "-5" would become 5 before the permission callback ran. A
					// type-only arg is parsed to an integer by WordPress after it validates.
					'course_id'     => [
						'required'          => true,
						'type'              => 'integer',
						'minimum'           => 1,
						'validate_callback' => 'rest_validate_request_arg',
					],
					'timeline_type' => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
					'start_date'    => $this->date_arg(),
					'end_date'      => $this->date_arg(),
					'meta'          => $this->meta_arg(),
				],
			]
		);

		RestNamespace::register_route(
			'/timelines/(?P<timeline_id>\d+)',
			[
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => [ $this, 'update_timeline' ],
				'permission_callback' => [ $this, 'check_timeline_permission' ],
				'args'                => [
					'timeline_id'   => [
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					// A schema, not absint: "-5" would become 5 before the permission callback ran. A
					// type-only arg is parsed to an integer by WordPress after it validates.
					'course_id'     => [
						'required'          => true,
						'type'              => 'integer',
						'minimum'           => 1,
						'validate_callback' => 'rest_validate_request_arg',
					],
					'timeline_type' => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
					'start_date'    => $this->date_arg(),
					'end_date'      => $this->date_arg(),
					'meta'          => $this->meta_arg(),
				],
			]
		);

		RestNamespace::register_route(
			'/timelines/(?P<timeline_id>\d+)',
			[
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => [ $this, 'delete_timeline' ],
				'permission_callback' => [ $this, 'check_timeline_permission' ],
				'args'                => [
					'timeline_id' => [
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
				],
			]
		);

		RestNamespace::register_route(
			'/timelines/(?P<timeline_id>\d+)/email-pause',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'toggle_email_pause' ],
				'permission_callback' => [ $this, 'check_timeline_permission' ],
				'args'                => [
					'timeline_id' => [
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					'paused'      => [
						'required' => true,
						'type'     => 'boolean',
					],
				],
			]
		);
	}

	/**
	 * Get timelines for a course.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error REST response; a 404 error for an unknown course.
	 */
	public function get_course_timelines( WP_REST_Request $request ): WP_REST_Response|WP_Error {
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

		$timelines = $this->timeline_service->get_course_timelines( $course_id );
		$now       = current_time( 'mysql' );
		$is_admin  = current_user_can( 'manage_options' );
		// R2-02: one batched read for every timeline of the course, not one per card.
		$student_weeks = ( new PromptRepository() )->student_weeks_by_timeline( array_map( 'intval', array_column( $timelines, 'id' ) ) );

		return rest_ensure_response(
			array_map(
				function ( $timeline ) use ( $now, $is_admin, $student_weeks ) {
					$is_running = self::is_running( $timeline, $now );

					return [
						'id'           => (int) $timeline['id'],
						'type'         => TimelineService::canonical_type( $timeline['timeline_type'] ),
						'start'        => $timeline['start_date'],
						'end'          => $timeline['end_date'],
						'course_id'    => (int) $timeline['course_id'],
						// H4: the breaks that apply (none for Rolling), so no screen draws a break
						// the server ignores, even before a stale one is cleared by a save.
						'meta'         => [ 'break_periods' => TimelineService::break_periods( $timeline ) ] + (array) json_decode( $timeline['meta'] ?? '[]', true ),
						// M-6: the state the delete confirm needs, from the server's own rules
						// (so the browser never re-derives the break-aware week arithmetic).
						'is_running'   => $is_running,
						'current_week' => $is_running && ! TimelineService::is_rolling( $timeline )
							? $this->timeline_service->calculate_week_number( $timeline, $now )
							: null,
						// False only where delete_timeline() would answer 403 dhcc_timeline_running.
						'can_delete'   => $is_admin || ! $is_running,
						// R2-02 (additive): which weeks have a student prompt. `total` is 0 for a rolling
						// timeline; `missing` is a list of inclusive [first, last] week ranges.
						'coverage'     => TimelineService::coverage( $timeline, $student_weeks[ (int) $timeline['id'] ] ?? [] ),
					];
				},
				$timelines
			)
		);
	}

	/**
	 * Whether a timeline is running: started and not yet ended (a rolling timeline never ends).
	 *
	 * The one rule behind the delete guard (SBF-7, D0047) and the `is_running` field of the
	 * course-timelines response.
	 *
	 * @param array  $timeline Timeline row.
	 * @param string $now      Site-local 'Y-m-d H:i:s' reference time.
	 * @return bool True when students are currently on the timeline.
	 */
	private static function is_running( array $timeline, string $now ): bool {
		return TimelineService::has_started( $timeline, $now ) && ! TimelineService::has_ended( $timeline, $now );
	}

	/**
	 * The `start_date` / `end_date` arg of the timeline write routes (PHP-6).
	 *
	 * Empty is accepted (a rolling timeline sends none, and an update that omits the dates
	 * keeps the stored ones); otherwise the value must be a real calendar date, 'Y-m-d' from
	 * a date input or 'Y-m-d H:i:s' as stored. Anything else is a 400 rest_invalid_param at
	 * the boundary instead of an exception inside the service.
	 *
	 * @return array REST arg definition.
	 */
	private function date_arg(): array {
		return [
			'default'           => '',
			'sanitize_callback' => 'sanitize_text_field',
			'validate_callback' => [ $this, 'validate_optional_date' ],
		];
	}

	/**
	 * REST validate_callback: '' or a real 'Y-m-d' / 'Y-m-d H:i:s' date.
	 *
	 * @param mixed $value Raw param value.
	 * @return bool True when acceptable.
	 */
	public function validate_optional_date( mixed $value ): bool {
		if ( null === $value || '' === $value ) {
			return true;
		}

		return is_string( $value )
			&& ( DateHelper::is_valid_date( $value, 'Y-m-d' ) || DateHelper::is_valid_date( $value, 'Y-m-d H:i:s' ) );
	}

	/**
	 * The `meta` arg of the timeline write routes: a closed REST schema (X-13).
	 *
	 * The schema publishes the contract in the route index, and
	 * sanitize_timeline_meta() applies it with rest_sanitize_value_from_schema(),
	 * which drops any key the schema does not name. There is deliberately no
	 * validate_callback: an unknown key or a malformed break period is stripped,
	 * not a reason to refuse the whole timeline save.
	 *
	 * @return array<string, mixed> REST arg definition.
	 */
	private function meta_arg(): array {
		return [
			'type'                 => 'object',
			'properties'           => [
				'break_periods' => [
					'type'  => 'array',
					'items' => [
						'type'                 => 'object',
						'properties'           => [
							'start_date' => [
								'type'    => 'string',
								'format'  => 'text-field',
								'pattern' => '^\d{4}-\d{2}-\d{2}$',
							],
							'end_date'   => [
								'type'    => 'string',
								'format'  => 'text-field',
								'pattern' => '^\d{4}-\d{2}-\d{2}$',
							],
							'name'       => [
								'type'   => 'string',
								'format' => 'text-field',
							],
						],
						'additionalProperties' => false,
					],
				],
				'email_paused'  => [ 'type' => 'boolean' ],
			],
			'additionalProperties' => false,
			'sanitize_callback'    => [ $this, 'sanitize_timeline_meta' ],
		];
	}

	/**
	 * Sanitize the `meta` REST param by rebuilding it from a whitelist (W-2, PHP-5, X-13).
	 *
	 * sanitize_json_field() (BaseRestController) only guarantees SHAPE — that the
	 * result is an array. Nothing it returns is trusted: the stored meta is rebuilt
	 * from the keys the plugin owns, and every other key is dropped.
	 *
	 * - `break_periods`: a list of { start_date, end_date, name }. A period whose
	 *   start/end date fails DateHelper::is_valid_date() against 'Y-m-d' (the format
	 *   the break-period date inputs submit) is dropped rather than rejecting the
	 *   whole request, because TimelineService parses those dates on the public
	 *   student render path. The name is plain text (sanitize_text_field), since it
	 *   is shown to students.
	 * - `email_paused`: a boolean. /email-pause owns it; it stays accepted here
	 *   because update_timeline() merges incoming meta over the stored meta.
	 *
	 * @param mixed $value Raw meta value.
	 * @return array{break_periods?: list<array{start_date: string, end_date: string, name: string}>, email_paused?: bool} Sanitized meta.
	 */
	public function sanitize_timeline_meta( $value ): array {
		$meta = rest_sanitize_value_from_schema( $this->sanitize_json_field( $value ), $this->meta_arg(), 'meta' );
		if ( ! is_array( $meta ) ) {
			return [];
		}
		$clean = [];

		if ( isset( $meta['break_periods'] ) && is_array( $meta['break_periods'] ) ) {
			$clean['break_periods'] = [];
			foreach ( $meta['break_periods'] as $break_period ) {
				if ( ! is_array( $break_period ) ) {
					continue;
				}
				$start_date = is_string( $break_period['start_date'] ?? null ) ? $break_period['start_date'] : '';
				$end_date   = is_string( $break_period['end_date'] ?? null ) ? $break_period['end_date'] : '';
				if ( ! DateHelper::is_valid_date( $start_date, 'Y-m-d' ) || ! DateHelper::is_valid_date( $end_date, 'Y-m-d' ) ) {
					continue;
				}
				$clean['break_periods'][] = [
					'start_date' => $start_date,
					'end_date'   => $end_date,
					'name'       => sanitize_text_field( $break_period['name'] ?? '' ),
				];
			}
		}

		if ( array_key_exists( 'email_paused', $meta ) ) {
			$clean['email_paused'] = rest_sanitize_boolean( $meta['email_paused'] );
		}

		return $clean;
	}

	/**
	 * The field error for a fixed timeline whose end date is before its start date.
	 *
	 * Core's rest_invalid_param shape, with the message under data.params.end_date so a
	 * client can attach it to the end-date field.
	 *
	 * @return WP_Error 400 rest_invalid_param.
	 */
	private function end_before_start_error(): WP_Error {
		$message = __( 'The end date cannot be before the start date.', 'dantian-course-cadence' );

		return new WP_Error(
			'rest_invalid_param',
			$message,
			[
				'status' => 400,
				'params' => [ 'end_date' => $message ],
			]
		);
	}

	/**
	 * The refusal for a non-administrator whose timeline would take over from the running one.
	 *
	 * The running timeline is protected from an instructor's delete (D0047) and change (DS-07);
	 * putting another one in front of it would have the same effect on students.
	 *
	 * @param int    $course_id   Course ID.
	 * @param string $type        Timeline type.
	 * @param string $start_date  Start date.
	 * @param string $end_date    End date.
	 * @param int    $timeline_id The timeline being changed; 0 for a new one.
	 * @return WP_Error|null 403 dhcc_timeline_running, or null when the write is allowed.
	 */
	private function replaces_running_error( int $course_id, string $type, string $start_date, string $end_date, int $timeline_id = 0 ): ?WP_Error {
		$candidate = [
			'timeline_type' => $type,
			'start_date'    => $start_date,
			'end_date'      => $end_date,
		];
		if ( current_user_can( 'manage_options' )
			|| ! $this->timeline_service->would_replace_running( $course_id, $candidate, current_time( 'mysql' ), $timeline_id ) ) {
			return null;
		}

		return new WP_Error(
			'dhcc_timeline_running',
			__( 'This change would make students follow a different timeline from the one running now. Change the dates so the running timeline stays the current one, or ask an administrator.', 'dantian-course-cadence' ),
			[ 'status' => 403 ]
		);
	}

	/**
	 * Create a timeline record.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error REST response or error.
	 */
	public function create_timeline( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		// After the permission callback (an arg validate_callback runs before it and would give a
		// non-admin an existence oracle, as get_course_timelines() records), a course that does not
		// exist is refused as a bad `course_id`, not stored as an orphan timeline.
		$course_id = (int) $request->get_param( 'course_id' );
		if ( ! CourseHelper::exists( $course_id ) ) {
			$message = sprintf( CourseHelper::labels()['id_not_found'], $course_id );
			return new WP_Error(
				'rest_invalid_param',
				$message,
				[
					'status' => 400,
					'params' => [ 'course_id' => $message ],
				]
			);
		}

		// `meta` arrives sanitized by its arg's sanitize_callback; absent, it is null.
		$meta       = $request->get_param( 'meta' );
		$meta       = is_array( $meta ) ? $meta : [];
		$type       = (string) $request->get_param( 'timeline_type' );
		$start_date = (string) $request->get_param( 'start_date' );
		$end_date   = (string) $request->get_param( 'end_date' );

		// A rolling timeline ignores both dates; a fixed one cannot exist without them.
		if ( 'rolling' !== TimelineService::canonical_type( $type ) && ( '' === $start_date || '' === $end_date ) ) {
			return new WP_Error(
				'rest_invalid_param',
				__( 'A fixed timeline needs a start date and an end date.', 'dantian-course-cadence' ),
				[ 'status' => 400 ]
			);
		}

		if ( 'rolling' !== TimelineService::canonical_type( $type ) && TimelineService::ends_before_start( $start_date, $end_date ) ) {
			return $this->end_before_start_error();
		}

		$replaces = $this->replaces_running_error( $course_id, $type, $start_date, $end_date );
		if ( $replaces instanceof WP_Error ) {
			return $replaces;
		}

		$timeline_id = $this->timeline_service->create_timeline(
			$course_id,
			$type,
			$start_date,
			$end_date,
			$meta
		);

		if ( $timeline_id < 1 ) {
			return new WP_Error(
				'timeline_create_failed',
				__( 'Unable to create the timeline.', 'dantian-course-cadence' ),
				[ 'status' => 500 ]
			);
		}

		return rest_ensure_response( [ 'id' => $timeline_id ] );
	}

	/**
	 * Update a timeline record.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error REST response or error.
	 */
	public function update_timeline( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$timeline_id = (int) $request->get_param( 'timeline_id' );

		// Merge incoming meta with existing meta so keys set by other endpoints.
		// (e.g. email_paused from toggle_email_pause) are not silently overwritten.
		$existing      = $this->permitted_timeline( $timeline_id );
		$existing_meta = is_array( $existing ) ? (array) json_decode( $existing['meta'] ?? '{}', true ) : [];
		$incoming_meta = $request->get_param( 'meta' ); // Sanitized by the arg's sanitize_callback.
		$incoming_meta = is_array( $incoming_meta ) ? $incoming_meta : [];
		$merged_meta   = array_merge( $existing_meta, $incoming_meta );

		// Guard (PHP-1, BOLA): course_id is immutable on update. check_timeline_permission()
		// authorizes the caller against the timeline's CURRENT course only — it never
		// re-authorizes a different destination. Allowing the body course_id to re-parent
		// the timeline would let a trainer move it (with its prompts + delivery cadence)
		// into a course they are not assigned to. Mirrors the prompt controller's
		// timeline_id/week_number guards; reject a mismatch rather than re-parent.
		$immutable = $this->reject_immutable_fk(
			$existing,
			(int) $request->get_param( 'course_id' ),
			'course_id',
			'course_id_immutable',
			CourseHelper::labels()['timeline_move_refused']
		);
		if ( $immutable instanceof WP_Error ) {
			return $immutable;
		}

		// An update that omits the dates keeps the stored ones: an empty value must never
		// reach the service, where it used to read as "now" and silently move the start.
		$start_date = (string) $request->get_param( 'start_date' );
		$end_date   = (string) $request->get_param( 'end_date' );
		$type       = (string) $request->get_param( 'timeline_type' );
		if ( 'rolling' !== TimelineService::canonical_type( $type ) ) {
			// Only a stored FIXED timeline has dates worth keeping: a rolling row holds a
			// creation time and a far-future sentinel, not a schedule.
			if ( is_array( $existing ) && 'fixed' === TimelineService::canonical_type( (string) ( $existing['timeline_type'] ?? '' ) ) ) {
				$start_date = '' !== $start_date ? $start_date : (string) ( $existing['start_date'] ?? '' );
				$end_date   = '' !== $end_date ? $end_date : (string) ( $existing['end_date'] ?? '' );
			}
			if ( '' === $start_date || '' === $end_date ) {
				return new WP_Error(
					'rest_invalid_param',
					__( 'A fixed timeline needs a start date and an end date.', 'dantian-course-cadence' ),
					[ 'status' => 400 ]
				);
			}
		}

		// Checked after the stored dates fill any omitted one, so a start moved past the stored end is caught too.
		if ( 'rolling' !== TimelineService::canonical_type( $type ) && TimelineService::ends_before_start( $start_date, $end_date ) ) {
			return $this->end_before_start_error();
		}

		// DS-07: the delete guard (D0047) and the past-week lock both read the timeline's dates, so
		// the dates of a running timeline are guarded with them.
		$now = current_time( 'mysql' );
		if ( is_array( $existing ) && ! current_user_can( 'manage_options' ) && self::is_running( $existing, $now )
			&& $this->timeline_service->change_unwinds_schedule(
				$existing,
				[
					'timeline_type' => $type,
					'start_date'    => $start_date,
					'end_date'      => $end_date,
					'meta'          => $merged_meta,
				],
				$now
			)
		) {
			return new WP_Error(
				'dhcc_timeline_running',
				__( 'Only an administrator can change the type of a running timeline, end it earlier or move its weeks back.', 'dantian-course-cadence' ),
				[ 'status' => 403 ]
			);
		}

		$replaces = is_array( $existing ) ? $this->replaces_running_error( (int) $existing['course_id'], $type, $start_date, $end_date, $timeline_id ) : null;
		if ( $replaces instanceof WP_Error ) {
			return $replaces;
		}

		$updated = $this->timeline_service->update_timeline(
			$timeline_id,
			[
				'course_id'     => (int) $request->get_param( 'course_id' ),
				'timeline_type' => $type,
				'start_date'    => $start_date,
				'end_date'      => $end_date,
				'meta'          => $merged_meta,
			]
		);

		if ( ! $updated ) {
			return new WP_Error(
				'timeline_update_failed',
				__( 'Unable to update the timeline.', 'dantian-course-cadence' ),
				[ 'status' => 500 ]
			);
		}

		return rest_ensure_response(
			[
				'updated' => true,
				'id'      => $timeline_id,
			]
		);
	}

	/**
	 * Delete a timeline record.
	 *
	 * Deleting a running timeline — started and not yet ended, per TimelineService
	 * (a rolling timeline never ends) — takes students off a schedule they are on,
	 * so it is administrator-only (SBF-7). A course instructor may still delete a
	 * timeline that has ended or not yet started.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error REST response or error.
	 */
	public function delete_timeline( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$timeline_id = (int) $request->get_param( 'timeline_id' );

		$timeline = $this->permitted_timeline( $timeline_id );
		if ( ! $timeline ) {
			return new WP_Error( 'timeline_not_found', __( 'Timeline not found.', 'dantian-course-cadence' ), [ 'status' => 404 ] );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			if ( self::is_running( $timeline, current_time( 'mysql' ) ) ) {
				return new WP_Error(
					'dhcc_timeline_running',
					__( 'Only an administrator can delete a timeline that is currently running.', 'dantian-course-cadence' ),
					[ 'status' => 403 ]
				);
			}
		}

		if ( ! $this->timeline_service->delete_timeline( $timeline_id ) ) {
			return new WP_Error(
				'timeline_delete_failed',
				__( 'Unable to delete the timeline.', 'dantian-course-cadence' ),
				[ 'status' => 500 ]
			);
		}

		return rest_ensure_response( [ 'deleted' => true ] );
	}

	/**
	 * Toggle email pause state for a timeline.
	 *
	 * Stores the paused flag in the timeline meta JSON field.
	 * When paused, the email dispatch cron skips this course.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error REST response or error.
	 */
	public function toggle_email_pause( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$timeline_id = (int) $request->get_param( 'timeline_id' );
		$paused      = (bool) $request->get_param( 'paused' );

		$timeline = $this->permitted_timeline( $timeline_id );
		if ( ! $timeline ) {
			return new WP_Error(
				'timeline_not_found',
				__( 'Timeline not found.', 'dantian-course-cadence' ),
				[ 'status' => 404 ]
			);
		}

		$meta = json_decode( $timeline['meta'] ?? '{}', true );
		if ( ! is_array( $meta ) ) {
			$meta = [];
		}

		$meta['email_paused'] = $paused;

		$updated = $this->timeline_service->update_timeline(
			$timeline_id,
			[
				'course_id'     => (int) $timeline['course_id'],
				'timeline_type' => $timeline['timeline_type'],
				'start_date'    => $timeline['start_date'],
				'end_date'      => $timeline['end_date'],
				'meta'          => $meta,
			]
		);

		if ( ! $updated ) {
			return new WP_Error(
				'toggle_pause_failed',
				__( 'Unable to update email pause state.', 'dantian-course-cadence' ),
				[ 'status' => 500 ]
			);
		}

		return rest_ensure_response(
			[
				'timeline_id'  => $timeline_id,
				'email_paused' => $paused,
			]
		);
	}
}
