<?php
/**
 * REST routes for Send now (1.1.0, S3b, D-35s): send, or dismiss, a prompt moved into a week
 * whose emails already went out.
 *
 * Both routes are administrator-only (`manage_options`): sending is a delivery decision.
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
require_once DHCC_PLUGIN_DIR . '/src/php/services/SendNowService.php';

/**
 * Send now REST controller.
 */
final class SendNowRestController extends BaseRestController {

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$prompt_id = [
			'prompt_id' => [
				'required'          => true,
				'sanitize_callback' => 'absint',
				'validate_callback' => [ $this, 'validate_positive_int' ],
			],
		];

		RestNamespace::register_route(
			'/send-now/(?P<prompt_id>\d+)',
			[
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'send' ],
					'permission_callback' => [ $this, 'check_admin_permission' ],
					'args'                => $prompt_id,
				],
				[
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => [ $this, 'dismiss' ],
					'permission_callback' => [ $this, 'check_admin_permission' ],
					'args'                => $prompt_id,
				],
			]
		);
	}

	/**
	 * Send the prompt to the people in its audience who have not had it.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function send( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = ( new SendNowService() )->send( (int) $request->get_param( 'prompt_id' ) );
		if ( is_array( $result ) ) {
			require_once DHCC_PLUGIN_DIR . '/src/php/services/SendNowPanel.php';
			return rest_ensure_response( $result + [ 'message' => SendNowPanel::outcome_text( $result ) ] );
		}
		$errors = [
			'not_listed'          => [ 404, __( 'This prompt is not waiting to be sent. It may already have been sent or dismissed.', 'dantian-course-cadence' ) ],
			'not_active_timeline' => [ 422, __( 'This prompt is not on its course’s current timeline, so it cannot be sent from here. Dismiss it, or send it from Email Delivery.', 'dantian-course-cadence' ) ],
			'catchup_running'     => [ 409, __( 'A catch-up send is already running for this course. Any trainers have been sent it; try again when the catch-up has finished to send it to the students.', 'dantian-course-cadence' ) ],
			'dispatch_running'    => [ 409, __( 'A dispatch is running right now, so nothing was sent. Try again in a few minutes.', 'dantian-course-cadence' ) ],
		];
		$error  = $errors[ $result ] ?? [ 500, __( 'The prompt could not be sent.', 'dantian-course-cadence' ) ];
		return new WP_Error( 'dhcc_send_now_' . $result, $error[1], [ 'status' => $error[0] ] );
	}

	/**
	 * Take the prompt off the Send now list without sending it.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function dismiss( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! ( new SendNowService() )->dismiss( (int) $request->get_param( 'prompt_id' ) ) ) {
			return new WP_Error( 'dhcc_send_now_not_listed', __( 'This prompt is not waiting to be sent. It may already have been sent or dismissed.', 'dantian-course-cadence' ), [ 'status' => 404 ] );
		}
		return rest_ensure_response( [ 'dismissed' => true ] );
	}
}
