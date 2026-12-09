<?php
/**
 * REST routes for the pending-catch-up review feature (FR-MODEL-002 / W2b).
 *
 * Five routes under dhcc/v1 (RestNamespace):
 *   GET  /dhcc/v1/pending-catchups/{course_id}          — summary of who is behind (+ dismissed weeks, live job)
 *   POST /dhcc/v1/pending-catchups/{course_id}/send     — queue a send of the approved gap-sets (202 + job id)
 *   GET  /dhcc/v1/pending-catchups/{course_id}/jobs/{job_id} — progress of a queued send
 *   POST /dhcc/v1/pending-catchups/{course_id}/dismiss  — waive gap-sets WITHOUT sending (W2c)
 *   POST /dhcc/v1/pending-catchups/{course_id}/restore  — undo waivers (weeks flag again)
 *
 * Nothing sends without an explicit POST carrying an operator-approved
 * selection. All routes require manage_options; the WP REST cookie-auth layer
 * enforces the X-WP-Nonce the admin app already sends.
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

require_once DHCC_PLUGIN_DIR . '/src/php/services/PendingCatchupService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PendingCatchupJobService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PendingCatchupPanel.php';
require_once DHCC_PLUGIN_DIR . '/src/php/rest/RestNamespace.php';

/**
 * Pending catch-up REST controller.
 */
final class PendingCatchupRestController {

	/**
	 * Most students one dismiss or restore request processes: each costs waiver writes inside the
	 * request. The rest are reported as `remaining` and handled by the next click (the calculator
	 * recomputes, so students already handled drop off the selection).
	 */
	private const MAX_STUDENTS_PER_REQUEST = 100;

	/**
	 * Pending catch-up calculator.
	 *
	 * @var PendingCatchupService
	 */
	private PendingCatchupService $service;

	/**
	 * Queued send jobs (PERF-16): the send route stores the selection, cron sends it.
	 *
	 * @var PendingCatchupJobService
	 */
	private PendingCatchupJobService $jobs;

	/**
	 * Initialize dependencies.
	 *
	 * @param PendingCatchupService|null    $service Calculator.
	 * @param PendingCatchupJobService|null $jobs    Queued send jobs.
	 */
	public function __construct(
		?PendingCatchupService $service = null,
		?PendingCatchupJobService $jobs = null
	) {
		$this->service = $service ?? new PendingCatchupService();
		$this->jobs    = $jobs ?? new PendingCatchupJobService();
	}

	/**
	 * Register the pending-catch-up routes.
	 */
	public function register_routes(): void {
		RestNamespace::register_route(
			'/pending-catchups/(?P<course_id>\d+)',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_summary' ],
				'permission_callback' => [ $this, 'check_permission' ],
				'args'                => [
					'course_id' => [ 'validate_callback' => static fn( $v ) => is_numeric( $v ) && (int) $v > 0 ],
				],
			]
		);

		RestNamespace::register_route(
			'/pending-catchups/(?P<course_id>\d+)/send',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'send_selected' ],
				'permission_callback' => [ $this, 'check_permission' ],
				'args'                => [
					'course_id' => [ 'validate_callback' => static fn( $v ) => is_numeric( $v ) && (int) $v > 0 ],
				],
			]
		);

		RestNamespace::register_route(
			'/pending-catchups/(?P<course_id>\d+)/jobs/(?P<job_id>[a-f0-9-]{36})',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_job' ],
				'permission_callback' => [ $this, 'check_permission' ],
				'args'                => [
					'course_id' => [ 'validate_callback' => static fn( $v ) => is_numeric( $v ) && (int) $v > 0 ],
					'scope'     => self::scope_arg(),
				],
			]
		);

		RestNamespace::register_route(
			'/pending-catchups/(?P<course_id>\d+)/dismiss',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'dismiss_selected' ],
				'permission_callback' => [ $this, 'check_permission' ],
				'args'                => [
					'course_id' => [ 'validate_callback' => static fn( $v ) => is_numeric( $v ) && (int) $v > 0 ],
					'scope'     => self::scope_arg(),
				],
			]
		);

		RestNamespace::register_route(
			'/pending-catchups/(?P<course_id>\d+)/restore',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'restore_selected' ],
				'permission_callback' => [ $this, 'check_permission' ],
				'args'                => [
					'course_id' => [ 'validate_callback' => static fn( $v ) => is_numeric( $v ) && (int) $v > 0 ],
					'scope'     => self::scope_arg(),
				],
			]
		);
	}

	/**
	 * Route argument: the Overview's class filter, as comma-separated class IDs.
	 *
	 * Optional. Absent means the Overview is unfiltered; present but empty means the filter selects no class.
	 * It only scopes the KPI count in the response's `counts`; no write reads it.
	 *
	 * @return array<string,mixed> Argument schema.
	 */
	private static function scope_arg(): array {
		return [
			'type'              => 'string',
			'required'          => false,
			'sanitize_callback' => static fn( $v ) => is_scalar( $v ) ? preg_replace( '/[^0-9,]/', '', (string) $v ) : '',
		];
	}

	/**
	 * The live counts for a response (R2-06), scoped to the request's optional `scope`.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return array<string,mixed> PendingCatchupPanel::live_counts().
	 */
	private function live_counts( WP_REST_Request $request ): array {
		$scope = $request->get_param( 'scope' );
		$ids   = null === $scope ? null : array_values( array_unique( array_filter( array_map( 'absint', explode( ',', (string) $scope ) ) ) ) );
		return PendingCatchupPanel::live_counts( $this->service, $ids );
	}

	/**
	 * Permission callback — all routes require manage_options.
	 *
	 * @return bool
	 */
	public function check_permission(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * GET — return the pending-catch-up summary for a course.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error REST response; a 404 error for an unknown course.
	 */
	public function get_summary( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$course_id = (int) $request->get_param( 'course_id' );
		// R20 (as L-15 for the other course-keyed reads): after the permission callback (manage_options
		// only, so no existence oracle), an unknown course is an error, not an empty summary.
		if ( ! CourseHelper::exists( $course_id ) ) {
			return new WP_Error(
				'dhcc_course_not_found',
				sprintf( CourseHelper::labels()['id_not_found'], $course_id ),
				[ 'status' => 404 ]
			);
		}

		$summary = $this->service->get_cached_pending_summary( $course_id );

		// L-13 / R12: the summary flags each student whose automatic catch-up is already queued
		// (`queued`), so the review panel offers no manual send for them, and counts them in
		// `total_queued`, apart from the sendable `total_students`.

		// W2c: dismissed (waived) weeks ride along so the review panel can show
		// a restorable "Dismissed" disclosure. Additive key — shape unchanged.
		$summary['dismissed'] = $this->service->get_dismissed_summary( $course_id );

		// PERF-16: a send still running for this course, so a reloaded panel resumes its progress.
		$job                   = $this->jobs->active_job( $course_id );
		$summary['active_job'] = null === $job ? null : [
			'job_id' => (string) $job['id'],
			'status' => (string) $job['status'],
		];

		return rest_ensure_response( $summary );
	}

	/**
	 * Parse the shared { "students": [ { "user_id": int, "weeks": [int,...] } ] }
	 * request body into a validated user_id => weeks selection map.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return array<int,array<int,int>> Selection map (may be empty).
	 */
	private function parse_selection( WP_REST_Request $request ): array {
		$raw = $request->get_param( 'students' );
		if ( ! is_array( $raw ) ) {
			return [];
		}

		$selection = [];
		foreach ( $raw as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$uid   = absint( $entry['user_id'] ?? 0 );
			$weeks = isset( $entry['weeks'] ) && is_array( $entry['weeks'] )
				? array_values( array_unique( array_filter( array_map( 'absint', $entry['weeks'] ) ) ) )
				: [];
			if ( $uid > 0 && ! empty( $weeks ) ) {
				$selection[ $uid ] = $weeks;
			}
		}

		return $selection;
	}

	/**
	 * POST — dismiss (waive) the selected weeks WITHOUT sending (W2c).
	 *
	 * Same body shape as /send. Writes per-content waivers, so the calculator
	 * stops flagging exactly the dismissed prompts; a new prompt added to a
	 * dismissed week later re-flags. Undone via /restore. At most
	 * MAX_STUDENTS_PER_REQUEST students per call; `remaining` counts the rest.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	public function dismiss_selected( WP_REST_Request $request ): WP_REST_Response {
		$course_id = (int) $request->get_param( 'course_id' );
		$selection = $this->parse_selection( $request );

		if ( empty( $selection ) ) {
			return new WP_REST_Response(
				[ 'error' => __( 'The selection contained no valid student/week pairs.', 'dantian-course-cadence' ) ],
				400
			);
		}

		$batch     = array_slice( $selection, 0, self::MAX_STUDENTS_PER_REQUEST, true );
		$remaining = count( $selection ) - count( $batch );

		$students_dismissed    = 0;
		$weeks_dismissed_total = 0;

		foreach ( $batch as $uid => $weeks ) {
			$result = $this->service->dismiss_pending_weeks( $course_id, (int) $uid, $weeks );
			if ( $result['dismissed'] ) {
				++$students_dismissed;
				$weeks_dismissed_total += count( $result['weeks_dismissed'] );
			}
		}

		return rest_ensure_response(
			[
				'students_dismissed'    => $students_dismissed,
				'weeks_dismissed_total' => $weeks_dismissed_total,
				'remaining'             => $remaining,
				'counts'                => $this->live_counts( $request ),
			]
		);
	}

	/**
	 * POST — restore (undo) dismissed weeks so they flag as pending again.
	 *
	 * Same body shape as /send and /dismiss, and the same per-request cap
	 * (`remaining` counts the students left for the next call).
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	public function restore_selected( WP_REST_Request $request ): WP_REST_Response {
		$course_id = (int) $request->get_param( 'course_id' );
		$selection = $this->parse_selection( $request );

		if ( empty( $selection ) ) {
			return new WP_REST_Response(
				[ 'error' => __( 'The selection contained no valid student/week pairs.', 'dantian-course-cadence' ) ],
				400
			);
		}

		$batch     = array_slice( $selection, 0, self::MAX_STUDENTS_PER_REQUEST, true );
		$remaining = count( $selection ) - count( $batch );

		$rows_restored = 0;
		foreach ( $batch as $uid => $weeks ) {
			$rows_restored += $this->service->restore_dismissed_weeks( $course_id, (int) $uid, $weeks );
		}

		return rest_ensure_response(
			[
				'rows_restored' => $rows_restored,
				'remaining'     => $remaining,
				'counts'        => $this->live_counts( $request ),
			]
		);
	}

	/**
	 * POST — queue a send of the approved gap-sets (PERF-16, R3).
	 *
	 * Body: { "students": [ { "user_id": int, "weeks": [int, ...] }, ... ] }, at most
	 * PendingCatchupJobService::MAX_STUDENTS_PER_JOB entries. Nothing is mailed in this request:
	 * the selection becomes a job WP-Cron sends in chunks. Each student receives ONE email of only
	 * their listed weeks; weeks already delivered are skipped server-side.
	 * Response 202: { job_id, status, total, existing }. While the course has a live job a second
	 * POST returns that job (existing: true) and queues nothing. Progress: GET …/jobs/{job_id}.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	public function send_selected( WP_REST_Request $request ): WP_REST_Response {
		$course_id = (int) $request->get_param( 'course_id' );
		$raw       = $request->get_param( 'students' );

		if ( ! is_array( $raw ) || empty( $raw ) ) {
			return new WP_REST_Response(
				[ 'error' => __( 'No students were selected to send to.', 'dantian-course-cadence' ) ],
				400
			);
		}

		$selection = $this->parse_selection( $request );

		if ( empty( $selection ) ) {
			return new WP_REST_Response(
				[ 'error' => __( 'The selection contained no valid student/week pairs.', 'dantian-course-cadence' ) ],
				400
			);
		}

		if ( count( $selection ) > PendingCatchupJobService::MAX_STUDENTS_PER_JOB ) {
			return new WP_REST_Response(
				[
					'error' => sprintf(
						/* translators: %s: the most students one send accepts */
						__( 'A send can include at most %s students. Select fewer and send again.', 'dantian-course-cadence' ),
						number_format_i18n( PendingCatchupJobService::MAX_STUDENTS_PER_JOB )
					),
				],
				400
			);
		}

		$queued = $this->jobs->queue( $course_id, $selection );
		if ( null === $queued ) {
			return new WP_REST_Response(
				[ 'error' => __( 'A send for this course is being set up right now. Try again in a moment.', 'dantian-course-cadence' ) ],
				409
			);
		}

		return new WP_REST_Response(
			[
				'job_id'   => (string) $queued['job']['id'],
				'status'   => (string) $queued['job']['status'],
				'total'    => (int) $queued['job']['total'],
				'existing' => $queued['existing'],
			],
			202
		);
	}

	/**
	 * GET — progress of a queued send. 404 when the job is gone or belongs to another course.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	public function get_job( WP_REST_Request $request ): WP_REST_Response {
		$course_id = (int) $request->get_param( 'course_id' );
		$job       = $this->jobs->get_job( (string) $request->get_param( 'job_id' ) );

		if ( null === $job || (int) $job['course_id'] !== $course_id ) {
			return new WP_REST_Response(
				[ 'error' => __( 'That send was not found.', 'dantian-course-cadence' ) ],
				404
			);
		}

		// A poll re-arms a live job whose next chunk event went missing.
		$this->jobs->ensure_scheduled( $job );

		$payload = PendingCatchupJobService::status_payload( $job );
		// R2-06: once the send has ended, hand the page the new behind-count to show. Not on every poll:
		// a live job's count has not settled, and the totals are the Overview's most expensive read.
		if ( in_array( $payload['status'], [ 'done', 'failed' ], true ) ) {
			$payload['counts'] = $this->live_counts( $request );
		}

		return rest_ensure_response( $payload );
	}
}
