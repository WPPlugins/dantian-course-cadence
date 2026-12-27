<?php
/**
 * REST routes for session-linked prompts (1.1.0): list a timeline's sessions, link and unlink.
 *
 * Every route is administrator-only through the `dhcc_link_sessions` meta capability (D-17).
 *
 * @package DantianCourseCadence
 */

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
 * Session link REST controller.
 */
final class SessionLinkRestController extends BaseRestController {

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$positive = [
			'required'          => true,
			'sanitize_callback' => 'absint',
			'validate_callback' => [ $this, 'validate_positive_int' ],
		];

		RestNamespace::register_route(
			'/timelines/(?P<timeline_id>\d+)/sessions',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_sessions' ],
				'permission_callback' => [ $this, 'check_link_permission' ],
				'args'                => [ 'timeline_id' => $positive ],
			]
		);

		RestNamespace::register_route(
			'/prompts/(?P<prompt_id>\d+)/session-link',
			[
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'link_prompt' ],
					'permission_callback' => [ $this, 'check_link_permission' ],
					'args'                => [
						'prompt_id'     => $positive,
						'session_id'    => $positive,
						'expected_week' => $positive,
						// D-31: send it again in the session's later week (administrators only, D-32).
						'resend'        => [
							'type'    => 'boolean',
							'default' => false,
						],
					],
				],
				[
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => [ $this, 'unlink_prompt' ],
					'permission_callback' => [ $this, 'check_link_permission' ],
					'args'                => [ 'prompt_id' => $positive ],
				],
			]
		);

		// S2 (D-25): the session flag choices. Unlink is the DELETE above.
		RestNamespace::register_route(
			'/prompts/(?P<prompt_id>\d+)/session-link/(?P<choice>keep|follow)',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'resolve_flag' ],
				'permission_callback' => [ $this, 'check_link_permission' ],
				'args'                => [
					'prompt_id' => $positive,
					'choice'    => [
						'required' => true,
						'type'     => 'string',
						'enum'     => [ 'keep', 'follow' ],
					],
					// D-26/D-31: Move also sends it again in the session's later week (administrators only).
					'resend'    => [
						'type'    => 'boolean',
						'default' => false,
					],
				],
			]
		);
	}

	/**
	 * Act on a session flag: keep the prompt's week, or move it to its session's week.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function resolve_flag( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		require_once DHCC_PLUGIN_DIR . '/src/php/services/SessionDriftService.php';
		$prompt_id = (int) $request->get_param( 'prompt_id' );
		$drift     = new SessionDriftService( $this->timeline_service, $this->prompt_service );
		if ( 'keep' === $request->get_param( 'choice' ) ) {
			$prompt = $this->prompt_service->get_prompt_by_id( $prompt_id );
			$result = $drift->keep( $prompt_id );
			if ( true !== $result ) {
				return $this->error( $result );
			}
			return rest_ensure_response(
				[
					'kept'    => true,
					/* translators: %d: the prompt's week */
					'message' => sprintf( __( 'Kept in week %d. It is flagged again only if the session changes.', 'dantian-course-cadence' ), (int) ( $prompt['week_number'] ?? 0 ) ),
				]
			);
		}

		$resend = (bool) $request->get_param( 'resend' );
		if ( $resend && ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'dhcc_resend_forbidden', __( 'Only an administrator can send a prompt again.', 'dantian-course-cadence' ), [ 'status' => rest_authorization_required_code() ] );
		}
		$locked = null;
		// The same week locks as /move (source and target).
		$weeks_open = function ( array $timeline, int $to_week ) use ( $prompt_id, &$locked ): bool {
			$locked = $this->reject_trainer_locked_week( $prompt_id ) ?? $this->reject_trainer_locked_weeks( $timeline, $to_week, $to_week );
			return null === $locked;
		};
		$result     = $drift->follow( $prompt_id, $weeks_open, $resend );
		if ( 'week_locked' === $result && $locked instanceof WP_Error ) {
			return $locked;
		}
		if ( ! is_array( $result ) ) {
			return $this->error( 'move_failed' === $result ? 'follow_failed' : (string) $result );
		}
		/* translators: %d: destination week */
		$message = sprintf( __( 'Moved to week %d.', 'dantian-course-cadence' ), (int) $result['to_week'] );
		if ( ! empty( $result['target_dispatched'] ) ) {
			$message .= ' ' . __( 'That week’s emails have already gone out, so it was not sent automatically. It is listed under Send now.', 'dantian-course-cadence' );
		} elseif ( (int) ( $result['resent_count'] ?? 0 ) > 0 ) {
			$resent   = (int) $result['resent_count'];
			$message .= ' ' . sprintf(
				/* translators: %d: number of people */
				_n( 'It will be sent again to %d person with that week’s emails.', 'It will be sent again to %d people with that week’s emails.', $resent, 'dantian-course-cadence' ),
				$resent
			);
		}
		return rest_ensure_response( $result + [ 'message' => $message ] );
	}

	/**
	 * Linking needs the link capability (D-17) AND the route's own scoping (D-20): the timeline
	 * or prompt must be one the user may manage. Administrators pass both; a later role setting
	 * that widens the capability still cannot reach another course's sessions or prompts.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function check_link_permission( WP_REST_Request $request ): bool|WP_Error {
		if ( ! current_user_can( SessionLinkService::CAP ) ) {
			return new WP_Error(
				'forbidden',
				__( 'You do not have permission to link prompts to sessions.', 'dantian-course-cadence' ),
				[ 'status' => rest_authorization_required_code() ]
			);
		}
		return null !== $request->get_param( 'prompt_id' )
			? $this->check_prompt_permission( $request )
			: $this->check_timeline_permission( $request );
	}

	/**
	 * A timeline's linkable sessions, for the prompt editor's picker.
	 *
	 * Trainer ids are left out: the picker shows date, time and place only (D-20).
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function get_sessions( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$timeline = $this->timeline_service->get_timeline_by_id( (int) $request->get_param( 'timeline_id' ) );
		if ( ! $timeline ) {
			return $this->error( 'timeline_not_found' );
		}
		if ( TimelineService::is_rolling( $timeline ) ) {
			return $this->error( 'rolling_timeline' );
		}
		$sessions = ( new SessionLinkService( $this->timeline_service, $this->prompt_service ) )->sessions_for_timeline( $timeline );
		if ( null === $sessions ) {
			return $this->error( 'session_lookup_unavailable' );
		}
		return rest_ensure_response( [ 'sessions' => $sessions ] );
	}

	/**
	 * Link a prompt to a session; it moves to the session's week.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function link_prompt( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$prompt_id = (int) $request->get_param( 'prompt_id' );
		$resend    = (bool) $request->get_param( 'resend' );
		// D-32: sending a prompt again is a delivery decision, kept to administrators.
		if ( $resend && ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'dhcc_resend_forbidden', __( 'Only an administrator can send a prompt again.', 'dantian-course-cadence' ), [ 'status' => rest_authorization_required_code() ] );
		}
		$locked = null;
		// D-17: a link is a move, so it takes /move's week locks (source and target).
		$weeks_open = function ( array $timeline, int $to_week ) use ( $prompt_id, &$locked ): bool {
			$locked = $this->reject_trainer_locked_week( $prompt_id ) ?? $this->reject_trainer_locked_weeks( $timeline, $to_week, $to_week );
			return null === $locked;
		};
		$result     = ( new SessionLinkService( $this->timeline_service, $this->prompt_service ) )->link(
			$prompt_id,
			(int) $request->get_param( 'session_id' ),
			(int) $request->get_param( 'expected_week' ),
			$weeks_open,
			$resend
		);
		if ( 'week_locked' === $result && $locked instanceof WP_Error ) {
			return $locked;
		}
		return is_array( $result ) ? rest_ensure_response( $result ) : $this->error( $result );
	}

	/**
	 * Remove a prompt's session link; the prompt keeps its week.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function unlink_prompt( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = ( new SessionLinkService( $this->timeline_service, $this->prompt_service ) )->unlink( (int) $request->get_param( 'prompt_id' ) );
		return true === $result ? rest_ensure_response( [ 'unlinked' => true ] ) : $this->error( $result );
	}

	/**
	 * Map a service refusal code to a REST error.
	 *
	 * @param string $code Refusal code.
	 */
	private function error( string $code ): WP_Error {
		$errors = [
			'timeline_not_found'          => [ 404, __( 'The specified timeline does not exist.', 'dantian-course-cadence' ) ],
			'prompt_not_found'            => [ 404, __( 'The specified prompt does not exist.', 'dantian-course-cadence' ) ],
			'not_linked'                  => [ 409, __( 'This prompt is not linked to a session.', 'dantian-course-cadence' ) ],
			'session_unconfirmed'         => [ 409, __( 'Training Hub no longer reports this session as on, so nothing was changed. Cadence checks it again on its next pass: if it is still off, the prompt is flagged as cancelled or removed.', 'dantian-course-cadence' ) ],
			'not_keepable'                => [ 409, __( 'This prompt is not waiting for a decision about its session. Reload the Overview.', 'dantian-course-cadence' ) ],
			'not_followable'              => [ 409, __( 'This prompt’s session is not in another week of the timeline any more. Reload the Overview.', 'dantian-course-cadence' ) ],
			'keep_failed'                 => [ 500, __( 'Unable to keep the prompt’s week. No changes were made.', 'dantian-course-cadence' ) ],
			'follow_failed'               => [ 500, __( 'Unable to move the prompt. It was left in its week.', 'dantian-course-cadence' ) ],
			'rolling_timeline'            => [ 422, __( 'Prompts on a rolling timeline cannot be linked to a session: each student’s weeks start from their own enrolment.', 'dantian-course-cadence' ) ],
			'invalid_session'             => [ 400, __( 'That session is not one of this course’s tutorials or clinics within the timeline.', 'dantian-course-cadence' ) ],
			'session_outside_timeline'    => [ 422, __( 'That session falls outside the timeline’s weeks.', 'dantian-course-cadence' ) ],
			'session_lookup_unavailable'  => [ 503, __( 'Training Hub’s sessions cannot be read right now, so nothing was changed. Try again shortly.', 'dantian-course-cadence' ) ],
			'week_changed'                => [ 409, __( 'This prompt has moved since you opened it. Reload the timeline and try again.', 'dantian-course-cadence' ) ],
			'legacy_rows_ambiguous'       => [ 422, __( 'This prompt cannot be moved to the session’s week: its week has delivery records from before the tracking upgrade that cannot be tied to just this prompt. To place it elsewhere, recreate it at the week you want.', 'dantian-course-cadence' ) ],
			'link_failed'                 => [ 500, __( 'Unable to save the prompt’s session link. The prompt was left in its week.', 'dantian-course-cadence' ) ],
			'resend_not_later'            => [ 422, __( 'A prompt can be sent again only when the session moves it to a later week.', 'dantian-course-cadence' ) ],
			'resend_legacy_rows'          => [ 422, __( 'This prompt cannot be sent again: its week has delivery records from before the tracking upgrade that cannot be tied to just this prompt. Leave “Send it again” unticked to go ahead without sending it again.', 'dantian-course-cadence' ) ],
			'resend_rolling'              => [ 422, __( 'A prompt on a rolling timeline cannot be sent again: each student has their own week. Leave “Send it again” unticked to go ahead without sending it again.', 'dantian-course-cadence' ) ],
			'resend_target_dispatched'    => [ 422, __( 'The session’s week has already gone out, so the prompt cannot be sent again with it. Leave “Send it again” unticked to go ahead without sending it again.', 'dantian-course-cadence' ) ],
			'role_resolution_unavailable' => [ 422, __( 'This prompt cannot be moved right now because no LMS provider is active. Activate the course’s LMS and try again.', 'dantian-course-cadence' ) ],
		];
		$error  = $errors[ $code ] ?? [ 500, __( 'Unable to change the prompt’s session link. No changes were made.', 'dantian-course-cadence' ) ];
		return new WP_Error( $code, $error[1], [ 'status' => $error[0] ] );
	}
}
