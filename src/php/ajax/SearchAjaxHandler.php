<?php
/**
 * AJAX handler for searching guidance prompts across weeks.
 *
 * @since 1.0.0
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/helpers/AjaxSecurity.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/GuidanceSearchService.php';

/**
 * Class SearchAjaxHandler
 */
final class SearchAjaxHandler {

	/**
	 * AJAX action the front-end guidance search sends.
	 */
	public const ACTION = 'dhcc_search_guidance';

	/**
	 * Register AJAX hooks.
	 */
	public function register_hooks(): void {
		add_action( 'wp_ajax_' . self::ACTION, [ $this, 'handle_search' ] );
	}

	/**
	 * Handle the search request.
	 *
	 * Supports both a single timeline_id and a comma-separated timeline_ids
	 * string for the multi-course all-courses view.
	 */
	public function handle_search(): void {
		check_ajax_referer( 'dhcc_guidance_search', 'nonce' );
		AjaxSecurity::require_logged_in();

		$keyword = isset( $_POST['keyword'] ) ? sanitize_text_field( wp_unslash( $_POST['keyword'] ) ) : '';

		if ( mb_strlen( $keyword ) < 2 ) {
			wp_send_json_error( [ 'message' => __( 'Please enter at least 2 characters.', 'dantian-course-cadence' ) ], 400 );
		}

		// Accept comma-separated timeline_ids (multi-course) or single timeline_id.
		$raw_ids      = isset( $_POST['timeline_ids'] ) ? sanitize_text_field( wp_unslash( $_POST['timeline_ids'] ) ) : '';
		$timeline_ids = $raw_ids ? array_filter( array_map( 'absint', explode( ',', $raw_ids ) ) ) : [];

		if ( empty( $timeline_ids ) ) {
			$single_id = isset( $_POST['timeline_id'] ) ? absint( wp_unslash( $_POST['timeline_id'] ) ) : 0;
			if ( $single_id ) {
				$timeline_ids = [ $single_id ];
			}
		}

		if ( empty( $timeline_ids ) ) {
			wp_send_json_error( [ 'message' => __( 'No timeline specified.', 'dantian-course-cadence' ) ], 400 );
		}

		// JSON is data, not an HTML context: the strings go out raw and the module
		// writes them with textContent, which is the escape. Escaping here as well
		// would show entities literally (Teacher&#039;s Q&amp;A). The server-rendered
		// no-JS results escape once, at their own HTML output.
		$results = ( new GuidanceSearchService() )->search( $timeline_ids, $keyword, get_current_user_id() );

		$count = count( $results );

		wp_send_json_success(
			[
				'results' => $results,
				// Built here because only the server has the locale's plural rules; the
				// module announces it as is. Same msgids as the server-rendered summary.
				'summary' => sprintf(
					/* translators: %d: number of search results */
					_n( '%d result found.', '%d results found.', $count, 'dantian-course-cadence' ),
					$count
				),
			]
		);
	}
}
