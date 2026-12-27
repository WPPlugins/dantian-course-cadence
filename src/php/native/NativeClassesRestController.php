<?php
/**
 * Native Classes REST Controller
 *
 * Registers 5 REST routes under the existing dhcc/v1 namespace for
 * managing dthub_classes and dthub_class_members via the WP REST API.
 * Registered ONLY when NativeClassesAdminPage::should_register() is true
 * (Native is the active provider AND Training Hub is NOT active).
 *
 * Routes:
 *   GET    /dhcc/v1/classes                   — list active classes
 *   POST   /dhcc/v1/classes                   — create a class
 *   PUT    /dhcc/v1/classes/{id}              — update a class
 *   POST   /dhcc/v1/classes/{id}/members      — add member
 *   DELETE /dhcc/v1/classes/{id}/members/{uid} — remove member
 *
 * All routes require manage_options capability.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence\Native;

use DantianCourseCadence\DateHelper;
use DantianCourseCadence\RestNamespace;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/rest/RestNamespace.php';

/**
 * REST controller for the Native class and member management endpoints.
 */
final class NativeClassesRestController {

	/**
	 * Register all REST routes. Skipped unless Native provider is active.
	 */
	public function register_routes(): void {
		if ( ! NativeClassesAdminPage::should_register() ) {
			return;
		}

		RestNamespace::register_route(
			'/classes',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_classes' ],
					'permission_callback' => [ $this, 'check_permission' ],
				],
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'create_class' ],
					'permission_callback' => [ $this, 'check_permission' ],
					'args'                => [
						'label'             => [
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						],
						'short_code'        => [ 'sanitize_callback' => 'sanitize_text_field' ],
						'year_label'        => [ 'sanitize_callback' => 'sanitize_text_field' ],
						'status'            => [
							'sanitize_callback' => 'sanitize_key',
							'validate_callback' => [ $this, 'validate_status' ],
						],
						'notes'             => [ 'sanitize_callback' => 'wp_kses_post' ],
						'confirm_duplicate' => [
							'sanitize_callback' => 'rest_sanitize_boolean',
							'default'           => false,
						],
					],
				],
			]
		);

		RestNamespace::register_route(
			'/classes/(?P<id>\d+)',
			[
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => [ $this, 'update_class' ],
				'permission_callback' => [ $this, 'check_permission' ],
				'args'                => [
					'id'                => [ 'validate_callback' => static fn( $v ) => is_numeric( $v ) && (int) $v > 0 ],
					'label'             => [
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => [ $this, 'validate_label' ],
					],
					'short_code'        => [ 'sanitize_callback' => 'sanitize_text_field' ],
					'year_label'        => [ 'sanitize_callback' => 'sanitize_text_field' ],
					'status'            => [
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => [ $this, 'validate_status' ],
					],
					'notes'             => [ 'sanitize_callback' => 'wp_kses_post' ],
					// Renaming to a name in use answers 409 unless this is true.
					'confirm_duplicate' => [ 'sanitize_callback' => 'rest_sanitize_boolean' ],
				],
			]
		);

		RestNamespace::register_route(
			'/classes/(?P<id>\d+)/members',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'add_member' ],
				'permission_callback' => [ $this, 'check_permission' ],
				'args'                => [
					'id'         => [ 'validate_callback' => static fn( $v ) => is_numeric( $v ) && (int) $v > 0 ],
					'student_id' => [
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					'role'       => [
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => [ $this, 'validate_role' ],
						'default'           => 'student',
					],
				],
			]
		);

		RestNamespace::register_route(
			'/classes/(?P<id>\d+)/members/(?P<uid>\d+)',
			[
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => [ $this, 'remove_member' ],
				'permission_callback' => [ $this, 'check_permission' ],
				'args'                => [
					'id'   => [ 'validate_callback' => static fn( $v ) => is_numeric( $v ) && (int) $v > 0 ],
					'uid'  => [ 'validate_callback' => static fn( $v ) => is_numeric( $v ) && (int) $v > 0 ],
					'role' => [
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => [ $this, 'validate_role' ],
						'default'           => null,
					],
				],
			]
		);

		RestNamespace::register_route(
			'/classes/(?P<id>\d+)/user-search',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'user_search' ],
				'permission_callback' => [ $this, 'check_permission' ],
				'args'                => [
					'id'   => [ 'validate_callback' => static fn( $v ) => is_numeric( $v ) && (int) $v > 0 ],
					'term' => [ 'sanitize_callback' => 'sanitize_text_field' ],
				],
			]
		);
	}

	/**
	 * Shared permission callback — all routes require manage_options.
	 *
	 * @return bool True if current user can manage options.
	 */
	public function check_permission(): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP REST API permission_callback signature; $request not needed here
		return current_user_can( 'manage_options' );
	}

	/**
	 * Validate the `status` argument: active, archived, or the legacy `inactive` alias.
	 * The repository normalises the value (inactive becomes archived) on write.
	 *
	 * @param mixed $value Raw status parameter.
	 * @return bool
	 */
	public function validate_status( $value ): bool {
		return is_string( $value ) && in_array( sanitize_key( $value ), [ 'active', 'archived', 'inactive' ], true );
	}

	/**
	 * Validate the `role` argument: a role this class table stores. An unknown one is refused, never
	 * read as "student" on an add or as "every role" on a removal.
	 *
	 * @param mixed $value Raw role parameter.
	 * @return bool
	 */
	public function validate_role( $value ): bool {
		return is_string( $value ) && in_array( sanitize_key( $value ), [ 'student', 'instructor' ], true );
	}

	/**
	 * Validate the `label` argument of an update: when supplied, it must not sanitise to empty.
	 *
	 * @param mixed $value Raw label parameter.
	 * @return bool
	 */
	public function validate_label( $value ): bool {
		return is_string( $value ) && '' !== sanitize_text_field( $value );
	}

	/**
	 * The REST shape of one class row. The stamps are UTC instants (D0059), so they go out as
	 * ISO 8601 with their offset on every route (list, create, update): a bare "Y-m-d H:i:s" would
	 * leave a client to guess the frame, and one resource must not carry two date formats.
	 *
	 * @param array<string,mixed> $row Class row from NativeClassRepository.
	 * @return array<string,mixed>
	 */
	private static function present_class( array $row ): array {
		$row['id']         = (int) ( $row['id'] ?? 0 );
		$row['created_at'] = DateHelper::utc_to_iso8601( (string) ( $row['created_at'] ?? '' ) );
		$row['updated_at'] = DateHelper::utc_to_iso8601( (string) ( $row['updated_at'] ?? '' ) );
		return $row;
	}

	/**
	 * GET /dhcc/v1/classes — list all active classes.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response
	 */
	public function get_classes( WP_REST_Request $request ): WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- $request required by WP REST API dispatch signature.
		$rows = NativeClassRepository::find_all_active();
		$data = array_map(
			static function ( $r ) {
				$r = self::present_class( $r );
				return [
					'id'         => (int) $r['id'],
					'label'      => $r['label'],
					'short_code' => $r['short_code'],
					'year_label' => $r['year_label'],
					'status'     => $r['status'],
					'notes'      => $r['notes'],
					'created_at' => $r['created_at'],
					'updated_at' => $r['updated_at'],
				];
			},
			$rows
		);
		return rest_ensure_response( $data );
	}

	/**
	 * POST /dhcc/v1/classes — create a new class.
	 *
	 * FR-2: a same-label active class is a confusing duplicate (indistinguishable
	 * in the Classes list and every course dropdown), so warn instead of silently
	 * creating a second one. Pass `confirm_duplicate: true` to create anyway.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response
	 */
	public function create_class( WP_REST_Request $request ): WP_REST_Response {
		$duplicate = $this->duplicate_label_response( (string) $request->get_param( 'label' ), $request );
		if ( null !== $duplicate ) {
			return $duplicate;
		}

		$result = ( new NativeClassService() )->create( $request->get_params() );
		if ( is_wp_error( $result ) ) {
			return $this->error_response( $result );
		}
		$class = NativeClassRepository::find( $result );
		return new WP_REST_Response( is_array( $class ) ? self::present_class( $class ) : $class, 201 );
	}

	/**
	 * PUT /dhcc/v1/classes/{id} — update a class.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response
	 */
	public function update_class( WP_REST_Request $request ): WP_REST_Response {
		$class_id = (int) $request->get_param( 'id' );
		$class    = NativeClassRepository::find( $class_id );
		if ( ! $class ) {
			return $this->error_response( self::class_not_found() );
		}
		if ( NativeClassRepository::would_share_label( $class, $request->get_params() ) ) {
			$duplicate = $this->duplicate_label_response( (string) ( $request->get_param( 'label' ) ?? $class['label'] ), $request, $class_id );
			if ( null !== $duplicate ) {
				return $duplicate;
			}
		}
		$result = ( new NativeClassService() )->update( $class_id, $request->get_params() );
		if ( is_wp_error( $result ) ) {
			return $this->error_response( $result );
		}
		$updated = NativeClassRepository::find( $class_id );
		return rest_ensure_response( is_array( $updated ) ? self::present_class( $updated ) : $updated );
	}

	/**
	 * POST /dhcc/v1/classes/{id}/members — add a member to a class.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response
	 */
	public function add_member( WP_REST_Request $request ): WP_REST_Response {
		$class_id   = (int) $request->get_param( 'id' );
		$student_id = (int) $request->get_param( 'student_id' );
		$role       = in_array( $request->get_param( 'role' ), [ 'student', 'instructor' ], true )
			? $request->get_param( 'role' )
			: 'student';

		$result = ( new NativeClassService() )->add_member( $class_id, $student_id, $role );
		if ( is_wp_error( $result ) ) {
			return $this->error_response( $result );
		}

		return rest_ensure_response(
			[
				'success'    => true,
				'class_id'   => $class_id,
				'student_id' => $student_id,
				'role'       => $role,
			]
		);
	}

	/**
	 * DELETE /dhcc/v1/classes/{id}/members/{uid} — remove a member from a class.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response
	 */
	public function remove_member( WP_REST_Request $request ): WP_REST_Response {
		$class_id   = (int) $request->get_param( 'id' );
		$student_id = (int) $request->get_param( 'uid' );
		$role_param = $request->get_param( 'role' );
		$role       = in_array( $role_param, [ 'student', 'instructor' ], true ) ? $role_param : null;
		if ( null === NativeClassRepository::find( $class_id ) ) {
			return $this->error_response( self::class_not_found() );
		}
		$removed = ( new NativeClassService() )->remove_member( $class_id, $student_id, $role );
		if ( 0 === $removed ) {
			return $this->error_response( new \WP_Error( 'dhcc_member_not_found', __( 'That person is not in this class.', 'dantian-course-cadence' ), [ 'status' => 404 ] ) );
		}
		if ( false === $removed ) {
			return $this->error_response( new \WP_Error( 'dhcc_member_remove_failed', __( 'Could not remove the member from the class.', 'dantian-course-cadence' ), [ 'status' => 500 ] ) );
		}
		return rest_ensure_response( [ 'success' => true ] );
	}

	/**
	 * The 409 for a label another active class already has, unless the request confirms it.
	 *
	 * @param string          $label    Label as it would be stored.
	 * @param WP_REST_Request $request  REST request object.
	 * @param int             $class_id The class being changed; 0 for a new one.
	 * @return WP_REST_Response|null Null when the write may go ahead.
	 */
	private function duplicate_label_response( string $label, WP_REST_Request $request, int $class_id = 0 ): ?WP_REST_Response {
		if ( '' === $label || rest_sanitize_boolean( $request->get_param( 'confirm_duplicate' ) ?? false ) ) {
			return null;
		}
		$existing = NativeClassRepository::find_by_label( $label, $class_id );
		if ( null === $existing ) {
			return null;
		}
		return new WP_REST_Response(
			[
				'code'    => 'dhcc_duplicate_label',
				'message' => sprintf(
					/* translators: %s: existing class label */
					__( 'A class named "%s" already exists — resubmit with confirm_duplicate to go ahead anyway.', 'dantian-course-cadence' ),
					$label
				),
				'data'    => [
					'status'            => 409,
					'existing_class_id' => (int) $existing['id'],
				],
			],
			409
		);
	}

	/**
	 * The answer for a class id that matches no class.
	 *
	 * @return \WP_Error
	 */
	private static function class_not_found(): \WP_Error {
		return new \WP_Error( 'dhcc_class_not_found', __( 'Class not found.', 'dantian-course-cadence' ), [ 'status' => 404 ] );
	}

	/**
	 * Map a service WP_Error to WordPress's own REST error shape (`code`, `message`, `data.status`).
	 *
	 * `error` repeats the message for clients written against 1.0.
	 *
	 * @param \WP_Error $error Service error; its data may carry an HTTP `status`.
	 * @return WP_REST_Response
	 */
	private function error_response( \WP_Error $error ): WP_REST_Response {
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500;
		return new WP_REST_Response(
			[
				'code'    => $error->get_error_code(),
				'message' => $error->get_error_message(),
				'data'    => [ 'status' => $status ],
				'error'   => $error->get_error_message(),
			],
			$status
		);
	}

	/**
	 * GET /dhcc/v1/classes/{id}/user-search — typeahead user lookup.
	 *
	 * Returns up to 20 WP users whose login, email, nicename, or display name
	 * matches the term, each flagged with the roles they already hold in this
	 * class so the picker can show "already a student/trainer".
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response
	 */
	public function user_search( WP_REST_Request $request ): WP_REST_Response {
		$class_id = (int) $request->get_param( 'id' );
		$term     = trim( (string) $request->get_param( 'term' ) );

		// Require at least 2 characters so we never run an unbounded scan.
		if ( mb_strlen( $term ) < 2 ) {
			return rest_ensure_response( [] );
		}

		$students    = array_flip( NativeClassRepository::get_member_ids( $class_id, 'student' ) );
		$instructors = array_flip( NativeClassRepository::get_member_ids( $class_id, 'instructor' ) );

		$query = new \WP_User_Query(
			[
				'search'         => '*' . $term . '*',
				'search_columns' => [ 'user_login', 'user_email', 'user_nicename', 'display_name' ],
				'number'         => 20,
				'count_total'    => false, // The handler never reads the total: skip SQL_CALC_FOUND_ROWS.
				'orderby'        => 'display_name',
				'order'          => 'ASC',
				'fields'         => [ 'ID', 'display_name', 'user_email' ],
			]
		);

		$results = [];
		foreach ( $query->get_results() as $user ) {
			$uid      = (int) $user->ID;
			$in_class = [];
			if ( isset( $students[ $uid ] ) ) {
				$in_class[] = 'student';
			}
			if ( isset( $instructors[ $uid ] ) ) {
				$in_class[] = 'instructor';
			}
			$results[] = [
				'id'             => $uid,
				'name'           => $user->display_name,
				'email'          => $user->user_email,
				'roles_in_class' => $in_class,
			];
		}

		return rest_ensure_response( $results );
	}
}
