<?php
/**
 * REST routes and handlers for the edit-approval workflow (pending / approve /
 * reject) and timeline-copy operations (copy / preview / copyable).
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

/**
 * Workflow REST controller.
 */
final class WorkflowRestController extends BaseRestController {

	/**
	 * Register edit-approval and timeline-copy REST routes.
	 */
	public function register_routes(): void {
		RestNamespace::register_route(
			'/edits/pending',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_pending_edits' ],
				'permission_callback' => [ $this, 'check_admin_permission' ],
			]
		);

		RestNamespace::register_route(
			'/edits/pending/count',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_pending_edits_count' ],
				'permission_callback' => [ $this, 'check_admin_permission' ],
			]
		);

		RestNamespace::register_route(
			'/edits/(?P<edit_id>\d+)/approve',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'approve_edit' ],
				'permission_callback' => [ $this, 'check_admin_permission' ],
				'args'                => [
					'note'               => [ 'sanitize_callback' => 'sanitize_textarea_field' ],
					// M-11: PromptEditService::live_content_hash() of the live subject and body the
					// reviewer decided on. Optional; when sent, a changed prompt refuses the approval.
					'expected_live_hash' => [
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_key',
					],
				],
			]
		);

		RestNamespace::register_route(
			'/edits/(?P<edit_id>\d+)/reject',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'reject_edit' ],
				'permission_callback' => [ $this, 'check_admin_permission' ],
				'args'                => [
					'note' => [ 'sanitize_callback' => 'sanitize_textarea_field' ],
				],
			]
		);

		RestNamespace::register_route(
			'/timelines/(?P<timeline_id>\d+)/copy',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'copy_timeline' ],
				'permission_callback' => [ $this, 'check_admin_permission' ],
				'args'                => [
					'target_course_id'       => [
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					'start_date'             => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
					'include_approved_edits' => [
						'sanitize_callback' => 'rest_sanitize_boolean',
						'default'           => false,
					],
				],
			]
		);

		RestNamespace::register_route(
			'/timelines/(?P<timeline_id>\d+)/preview',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_copy_preview' ],
				'permission_callback' => [ $this, 'check_admin_permission' ],
				'args'                => [
					'start_date'             => [
						'required'          => false,
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'include_approved_edits' => [
						'sanitize_callback' => 'rest_sanitize_boolean',
						'default'           => false,
					],
				],
			]
		);

		RestNamespace::register_route(
			'/timelines/copyable',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_copyable_timelines' ],
				'permission_callback' => [ $this, 'check_admin_permission' ],
				'args'                => [
					'course_id' => [
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
				],
			]
		);
	}

	/**
	 * Get pending trainer edit suggestions.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response REST response.
	 */
	public function get_pending_edits( WP_REST_Request $request ): WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- $request required by WP REST API handler callback signature.
		$pending = $this->edit_service->get_pending_edits();

		// Resolve course titles via the active LMS provider so names are correct in every
		// mode — native course refs are class IDs, not WP post IDs, so get_post() is wrong.
		$course_titles = [];
		foreach ( Providers\LmsProviderRegistry::active()?->get_courses() ?? [] as $c ) {
			$course_titles[ (int) $c['id'] ] = (string) ( $c['title'] ?? '' );
		}

		// PERF-2026-F2: prime the WP user object cache in one batch query so each
		// get_user_by() below resolves from cache rather than issuing per-edit queries.
		$suggested_by_ids = array_unique( array_column( $pending, 'suggested_by' ) );
		cache_users( $suggested_by_ids );

		// Enrich with user data.
		$unknown_item = CourseHelper::labels()['unknown_item'];
		foreach ( $pending as &$edit ) {
			$suggested_by              = get_user_by( 'ID', $edit['suggested_by'] );
			$edit['suggested_by_name'] = $suggested_by ? $suggested_by->display_name : __( 'Unknown', 'dantian-course-cadence' );

			$edit['course_name'] = $course_titles[ (int) $edit['course_id'] ] ?? $unknown_item;
		}

		return rest_ensure_response( [ 'edits' => $pending ] );
	}

	/**
	 * Get the number of pending trainer edit suggestions, without the rows.
	 *
	 * The dashboard summary only needs a count; returning it alone keeps the suggesters'
	 * identities and the suggested text out of that payload (data minimisation).
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response REST response with `count`.
	 */
	public function get_pending_edits_count( WP_REST_Request $request ): WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- $request required by WP REST API handler callback signature.
		return rest_ensure_response( [ 'count' => $this->edit_service->get_pending_count() ] );
	}

			/**
			 * Approve a pending trainer edit suggestion.
			 *
			 * @param WP_REST_Request $request REST request.
			 * @return WP_REST_Response|WP_Error REST response, or the service's coded WP_Error
			 *                                   (`dhcc_week_locked`, HTTP 409) when the edit's week
			 *                                   is already sent or in the past, or (`dhcc_edit_stale`,
			 *                                   HTTP 409) when `expected_live_hash` no longer matches
			 *                                   the live prompt.
			 */
	public function approve_edit( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$edit_id = (int) $request->get_param( 'edit_id' );
		$note    = $request->get_param( 'note' ) ?? '';
		$live    = $request->get_param( 'expected_live_hash' );

		$success = $this->edit_service->approve_edit( $edit_id, get_current_user_id(), $note, is_string( $live ) ? $live : null );

		if ( is_wp_error( $success ) ) {
			return $success;
		}

		if ( $success ) {
			return rest_ensure_response(
				[
					'success' => true,
					'message' => __( 'Edit approved and applied.', 'dantian-course-cadence' ),
				]
			);
		}

		return new WP_Error( 'approve_failed', __( 'Failed to approve edit.', 'dantian-course-cadence' ), [ 'status' => 500 ] );
	}

			/**
			 * Reject a pending trainer edit suggestion.
			 *
			 * @param WP_REST_Request $request REST request.
			 * @return WP_REST_Response|WP_Error REST response, or the service's coded WP_Error
			 *                                   (`dhcc_edit_not_found` 404 / `dhcc_edit_not_pending` 409).
			 */
	public function reject_edit( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$edit_id = (int) $request->get_param( 'edit_id' );
		$note    = $request->get_param( 'note' ) ?? '';

		$success = $this->edit_service->reject_edit( $edit_id, get_current_user_id(), $note );

		if ( is_wp_error( $success ) ) {
			return $success;
		}

		if ( $success ) {
			return rest_ensure_response(
				[
					'success' => true,
					'message' => __( 'Edit rejected.', 'dantian-course-cadence' ),
				]
			);
		}

		return new WP_Error( 'reject_failed', __( 'Failed to reject edit.', 'dantian-course-cadence' ), [ 'status' => 500 ] );
	}

			/**
			 * Copy a timeline into another course.
			 *
			 * @param WP_REST_Request $request REST request.
			 * @return WP_REST_Response REST response.
			 */
	public function copy_timeline( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$timeline_id      = (int) $request->get_param( 'timeline_id' );
		$target_course_id = (int) $request->get_param( 'target_course_id' );
		$start_date       = $request->get_param( 'start_date' );
		$include_edits    = $request->get_param( 'include_approved_edits' ) ?? false;

		$new_timeline_id = $this->copy_service->copy_timeline(
			$timeline_id,
			$target_course_id,
			$start_date,
			$include_edits,
			get_current_user_id()
		);

		if ( is_wp_error( $new_timeline_id ) ) {
			return $new_timeline_id;
		}

		if ( $new_timeline_id ) {
			return rest_ensure_response(
				[
					'success'     => true,
					'timeline_id' => $new_timeline_id,
					'message'     => __( 'Timeline copied successfully.', 'dantian-course-cadence' ),
				]
			);
		}

		return new WP_Error( 'copy_failed', __( 'Failed to copy timeline.', 'dantian-course-cadence' ), [ 'status' => 500 ] );
	}

			/**
			 * Preview timeline copy result.
			 *
			 * @param WP_REST_Request $request REST request.
			 * @return WP_REST_Response REST response.
			 */
	public function get_copy_preview( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$timeline_id   = (int) $request->get_param( 'timeline_id' );
		$include_edits = $request->get_param( 'include_approved_edits' ) ?? false;
		$start_date    = (string) $request->get_param( 'start_date' );

		$preview = $this->copy_service->get_copy_preview( $timeline_id, $include_edits, $start_date );

		if ( empty( $preview ) ) {
			return new WP_Error( 'preview_failed', __( 'Timeline not found.', 'dantian-course-cadence' ), [ 'status' => 404 ] );
		}

		return rest_ensure_response( $preview );
	}

			/**
			 * Get timelines available for copy into a course.
			 *
			 * @param WP_REST_Request $request REST request.
			 * @return WP_REST_Response REST response.
			 */
	public function get_copyable_timelines( WP_REST_Request $request ): WP_REST_Response {
		$course_id = (int) $request->get_param( 'course_id' );
		$timelines = $this->copy_service->get_copyable_timelines( $course_id );

		return rest_ensure_response( $timelines );
	}
}
