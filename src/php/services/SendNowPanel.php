<?php
/**
 * The Overview's Send now panel (1.1.0, S3b, D-35s): prompts moved into a week whose emails had
 * already gone out, each with Send now and Dismiss.
 *
 * Rendered only when the list holds something. The buttons post to SendNowRestController's
 * administrator-only routes (cross-course-dashboard.js); without the script they are not shown.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/SendNowService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/renderers/EmailSectionRenderer.php';

/**
 * Renders the Send now panel.
 */
final class SendNowPanel {

	/**
	 * Who has not had the prompt yet, as one line.
	 *
	 * @param int $students Students owed.
	 * @param int $trainers Trainers owed.
	 * @return string Plain text.
	 */
	public static function owed_text( int $students, int $trainers ): string {
		if ( $students < 1 && $trainers < 1 ) {
			return __( 'Everyone it is for already has it.', 'dantian-course-cadence' );
		}
		$parts = [];
		if ( $students > 0 ) {
			/* translators: %d: number of students */
			$parts[] = sprintf( _n( '%d student', '%d students', $students, 'dantian-course-cadence' ), $students );
		}
		if ( $trainers > 0 ) {
			/* translators: %d: number of trainers */
			$parts[] = sprintf( _n( '%d trainer', '%d trainers', $trainers, 'dantian-course-cadence' ), $trainers );
		}
		/* translators: %s: who has not had the prompt, e.g. "12 students and 2 trainers" */
		return sprintf( __( 'Not sent yet to %s.', 'dantian-course-cadence' ), implode( __( ' and ', 'dantian-course-cadence' ), $parts ) );
	}

	/**
	 * What a Send now did, as one sentence for the row's status line.
	 *
	 * @param array{students_queued:int, trainers_sent:int, trainers_failed:int} $result SendNowService::send().
	 * @return string Plain text.
	 */
	public static function outcome_text( array $result ): string {
		$parts = [];
		if ( $result['students_queued'] > 0 ) {
			/* translators: %d: number of students */
			$parts[] = sprintf( _n( 'Queued for %d student; it goes out in the next few minutes.', 'Queued for %d students; they go out in the next few minutes.', $result['students_queued'], 'dantian-course-cadence' ), $result['students_queued'] );
		}
		if ( $result['trainers_sent'] > 0 ) {
			/* translators: %d: number of trainers */
			$parts[] = sprintf( _n( 'Sent to %d trainer.', 'Sent to %d trainers.', $result['trainers_sent'], 'dantian-course-cadence' ), $result['trainers_sent'] );
		}
		if ( $result['trainers_failed'] > 0 ) {
			/* translators: %d: number of trainers */
			$parts[] = sprintf( _n( 'It could not be sent to %d trainer; that delivery will be retried automatically.', 'It could not be sent to %d trainers; those deliveries will be retried automatically.', $result['trainers_failed'], 'dantian-course-cadence' ), $result['trainers_failed'] );
		}
		return [] === $parts ? __( 'Nothing was sent: everyone it is for already has it.', 'dantian-course-cadence' ) : implode( ' ', $parts );
	}

	/**
	 * The admin digest's Send now block: each prompt still waiting, and a link to the Overview.
	 * Empty when nothing is waiting.
	 *
	 * @param string $heading_tag Heading element for the block.
	 * @return string Escaped HTML.
	 */
	public static function digest_html( string $heading_tag = 'h2' ): string {
		$entries = ( new SendNowService() )->entries();
		if ( [] === $entries ) {
			return '';
		}
		$items = '';
		foreach ( $entries as $entry ) {
			$items .= '<li>' . esc_html(
				sprintf(
					/* translators: 1: course name, 2: week number, 3: prompt subject, 4: who has not had it, e.g. "Not sent yet to 12 students." */
					__( '%1$s — week %2$d: %3$s. %4$s', 'dantian-course-cadence' ),
					$entry['course_name'],
					$entry['week'],
					$entry['subject'],
					self::owed_text( $entry['students'], $entry['trainers'] )
				)
			) . '</li>';
		}
		$link = '<p><a href="' . esc_url( admin_url( 'admin.php?page=dantian-course-cadence#dcc-send-now' ) ) . '">' . esc_html__( 'Send or dismiss them on the Overview', 'dantian-course-cadence' ) . '</a></p>';
		return EmailSectionRenderer::callout_block(
			sprintf(
				/* translators: %d: number of prompts */
				_n( '%d prompt moved into a week already sent', '%d prompts moved into weeks already sent', count( $entries ), 'dantian-course-cadence' ),
				count( $entries )
			),
			'<p>' . esc_html__( 'They were not sent automatically.', 'dantian-course-cadence' ) . '</p><ul>' . $items . '</ul>' . $link,
			$heading_tag
		);
	}

	/**
	 * Render the panel, if there is anything on the list. Administrators only.
	 *
	 * @param int[]|null $scope_ids The Overview's class filter (null when unfiltered).
	 * @param bool       $read_only The print view: the list only, no buttons and no script data.
	 */
	public static function render( ?array $scope_ids = null, bool $read_only = false ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$entries = ( new SendNowService() )->entries();
		if ( null !== $scope_ids ) {
			$scope   = array_map( 'intval', $scope_ids );
			$entries = array_values( array_filter( $entries, static fn( array $e ): bool => in_array( $e['course_id'], $scope, true ) ) );
		}
		if ( [] === $entries ) {
			return;
		}

		if ( ! $read_only ) {
			$payload = [
				'restNonce'      => wp_create_nonce( 'wp_rest' ),
				'restRoot'       => rest_url( 'dhcc/v1/' ),
				'sessionExpired' => __( 'Your session has expired. Reload the page and try again.', 'dantian-course-cadence' ),
				'sendNow'        => [
					'working'      => __( 'Working…', 'dantian-course-cadence' ),
					'dismissed'    => __( 'Dismissed. Nothing was sent.', 'dantian-course-cadence' ),
					'networkError' => __( 'A network error occurred. Please try again.', 'dantian-course-cadence' ),
					'error'        => __( 'The prompt could not be sent.', 'dantian-course-cadence' ),
				],
			];
			add_filter(
				'script_module_data_dhcc-cross-course-dashboard',
				static fn( array $data ): array => array_merge( $data, $payload )
			);
		}

		echo '<section class="dcc-settings-panel dcc-send-now" id="dcc-send-now" tabindex="-1" aria-labelledby="dcc-send-now-title">';
		printf(
			'<h2 class="dcc-send-now__title" id="dcc-send-now-title">%s</h2>',
			esc_html(
				sprintf(
					/* translators: %d: number of prompts */
					_n( '%d prompt moved into a week already sent', '%d prompts moved into weeks already sent', count( $entries ), 'dantian-course-cadence' ),
					count( $entries )
				)
			)
		);
		$description = $read_only
			? __( 'These prompts were moved into a week whose emails had already gone out, so they were not sent automatically.', 'dantian-course-cadence' )
			: __( 'These prompts were moved into a week whose emails had already gone out, so they were not sent automatically. Send now emails each one to the people it is for who have not had it, respecting their email preferences. Dismiss leaves it unsent.', 'dantian-course-cadence' );
		echo '<p class="description">' . esc_html( $description ) . '</p>';
		echo '<ul class="dcc-send-now__list">';
		foreach ( $entries as $entry ) {
			$owed  = $entry['students'] + $entry['trainers'];
			$title = sprintf(
				/* translators: 1: course name, 2: week number, 3: prompt subject */
				__( '%1$s — week %2$d: %3$s', 'dantian-course-cadence' ),
				$entry['course_name'],
				$entry['week'],
				'' !== $entry['subject'] ? $entry['subject'] : __( '(no subject)', 'dantian-course-cadence' )
			);
			printf(
				'<li class="dcc-send-now__item" data-dcc-prompt-id="%d"><p class="dcc-send-now__summary"><strong>%s</strong> <span class="dcc-send-now__owed">%s</span></p>',
				(int) $entry['prompt_id'],
				esc_html( $title ),
				esc_html( self::owed_text( $entry['students'], $entry['trainers'] ) )
			);
			if ( $read_only ) {
				echo '</li>';
				continue;
			}
			echo '<p class="dcc-send-now__actions" hidden>';
			if ( $owed > 0 ) {
				printf(
					'<button type="button" class="button button-primary" data-dcc-send-now="send">%s<span class="screen-reader-text"> %s</span></button> ',
					esc_html__( 'Send now', 'dantian-course-cadence' ),
					esc_html( $title )
				);
			}
			printf(
				'<button type="button" class="button button-secondary" data-dcc-send-now="dismiss">%s<span class="screen-reader-text"> %s</span></button> <span class="dcc-send-now__status"></span></p></li>',
				esc_html__( 'Dismiss', 'dantian-course-cadence' ),
				esc_html( $title )
			);
		}
		echo '</ul></section>';
	}
}
