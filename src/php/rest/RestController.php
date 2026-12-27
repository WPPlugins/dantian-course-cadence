<?php
/**
 * REST façade: wires the per-resource controllers (course, timeline, prompt,
 * workflow) onto the dhcc/v1 namespace (RestNamespace) and adds response-hardening
 * headers.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptEditService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineCopyService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/TestEmailSender.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptVersionService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/rest/RestNamespace.php';
require_once DHCC_PLUGIN_DIR . '/src/php/rest/BaseRestController.php';
require_once DHCC_PLUGIN_DIR . '/src/php/rest/CourseRestController.php';
require_once DHCC_PLUGIN_DIR . '/src/php/rest/TimelineRestController.php';
require_once DHCC_PLUGIN_DIR . '/src/php/rest/PromptRestController.php';
require_once DHCC_PLUGIN_DIR . '/src/php/rest/WorkflowRestController.php';
require_once DHCC_PLUGIN_DIR . '/src/php/rest/SessionLinkRestController.php';
require_once DHCC_PLUGIN_DIR . '/src/php/rest/SendNowRestController.php';

/**
 * REST controller façade.
 */
final class RestController {

	/**
	 * Register all plugin REST routes and response hardening hooks.
	 *
	 * Call from within a `rest_api_init` callback: the controllers register their routes
	 * immediately, so calling this earlier would register them before the REST server exists.
	 */
	public function register_routes(): void {
		$this->register_controllers();

		// Add security headers to REST responses.
		add_filter( 'rest_pre_serve_request', [ $this, 'add_rest_security_headers' ], 10, 4 );
	}

	/**
	 * Instantiate the per-resource controllers and register their routes.
	 */
	private function register_controllers(): void {
		$services = $this->make_services();

		( new CourseRestController( ...$services ) )->register_routes();
		( new TimelineRestController( ...$services ) )->register_routes();
		( new PromptRestController( ...$services ) )->register_routes();
		( new WorkflowRestController( ...$services ) )->register_routes();
		( new SessionLinkRestController( ...$services ) )->register_routes();
		( new SendNowRestController( ...$services ) )->register_routes();
	}

	/**
	 * Build the shared service set passed to every controller.
	 *
	 * Order matches BaseRestController::__construct().
	 *
	 * @return array{0:TimelineService,1:PromptService,2:TestEmailSender,3:PromptEditService,4:TimelineCopyService,5:PromptVersionService}
	 */
	private function make_services(): array {
		return [
			new TimelineService(),
			new PromptService(),
			new TestEmailSender(),
			new PromptEditService(),
			new TimelineCopyService(),
			new PromptVersionService(),
		];
	}

	/**
	 * Add security headers to REST API responses
	 * Security enhancement: LOW-003 - Add security hardening headers
	 *
	 * @param bool             $served  Whether the request has already been served.
	 * @param WP_HTTP_Response $result  Result to send to the client.
	 * @param WP_REST_Request  $request Request used to generate the response.
	 * @param WP_REST_Server   $server  Server instance.
	 * @return bool
	 */
	public function add_rest_security_headers( $served, $result, $request, $server ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $server required by WP REST API register_routes callback.
		// Only apply to our routes (either namespace).
		if ( ! RestNamespace::is_own_route( $request->get_route() ) ) {
			return $served;
		}

		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Frame-Options: DENY' );
		// PHP-5: the legacy XSS auditor is deprecated and can itself introduce
		// vulnerabilities; OWASP recommends disabling it (0) rather than `1; mode=block`.
		header( 'X-XSS-Protection: 0' );

		return $served;
	}
}
