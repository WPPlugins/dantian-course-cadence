<?php
/**
 * The Overview's session flags panel and digest block (1.1.0, S2: D-18, D-25, D-27).
 *
 * Lists each linked prompt whose session moved, fell outside the timeline, or is gone, with the
 * admin's choices: Move to the session's week, Keep the prompt's week, or Unlink. Nothing changes
 * until the admin chooses (D-23). The buttons post to SessionLinkRestController's
 * administrator-only routes (cross-course-dashboard.js); without the script they are not shown.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/SessionDriftService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/SessionLinkService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/renderers/EmailSectionRenderer.php';

/**
 * Renders the session flags.
 */
final class SessionFlagPanel {

	/**
	 * What happened to a flagged prompt's session, as one plain-text sentence.
	 *
	 * @param array $flag A SessionDriftService::flags() entry.
	 */
	public static function reason_text( array $flag ): string {
		$session = SessionLinkService::link_label(
			[
				'session_type' => $flag['session_type'],
				'session_date' => $flag['session_date'],
			]
		);
		if ( ! empty( $flag['unconfirmed'] ) ) {
			return sprintf(
				/* translators: 1: the session as linked, 2: the prompt's week */
				__( 'At the last check Training Hub did not report its session (%1$s) as on. Cadence checks again on its next pass: if it is still off, the prompt is flagged as cancelled or removed. The prompt still goes out in week %2$d.', 'dantian-course-cadence' ),
				$session,
				$flag['week']
			);
		}
		switch ( $flag['state'] ) {
			case 'moved':
				return sprintf(
					/* translators: 1: the session as linked, e.g. "Tutorial · 1 Dec 2026", 2: its new date, 3: the week it now falls in, 4: the prompt's week */
					__( 'Its session (%1$s) is now on %2$s, in week %3$d. The prompt still goes out in week %4$d.', 'dantian-course-cadence' ),
					$session,
					self::date( $flag['seen_date'] ),
					$flag['seen_week'],
					$flag['week']
				);
			case 'outside':
				return sprintf(
					/* translators: 1: the session as linked, 2: its new date, 3: the prompt's week */
					__( 'Its session (%1$s) is now on %2$s, outside the timeline’s weeks. The prompt still goes out in week %3$d.', 'dantian-course-cadence' ),
					$session,
					self::date( $flag['seen_date'] ),
					$flag['week']
				);
			default:
				$text = sprintf(
					/* translators: 1: the session as linked, 2: the prompt's week */
					__( 'Its session (%1$s) was cancelled or removed in Training Hub. The prompt still goes out in week %2$d.', 'dantian-course-cadence' ),
					$session,
					$flag['week']
				);
				if ( is_array( $flag['replacement'] ) && ! empty( $flag['replacement']['date'] ) ) {
					$text .= ' ' . ( $flag['replacement']['week'] > 0
						? sprintf(
							/* translators: 1: the replacement session's date, 2: its week */
							__( 'Training Hub replaced it with a session on %1$s (week %2$d); link the prompt to that session if it should follow it.', 'dantian-course-cadence' ),
							self::date( (string) $flag['replacement']['date'] ),
							$flag['replacement']['week']
						)
						: sprintf(
							/* translators: %s: the replacement session's date */
							__( 'Training Hub replaced it with a session on %s, outside the timeline’s weeks.', 'dantian-course-cadence' ),
							self::date( (string) $flag['replacement']['date'] )
						) );
				}
				return $text;
		}
	}

	/**
	 * The admin digest's block: each flagged prompt and a link to the Overview. Empty when none.
	 *
	 * @param string $heading_tag Heading element for the block.
	 * @return string Escaped HTML.
	 */
	public static function digest_html( string $heading_tag = 'h2' ): string {
		$flags = ( new SessionDriftService() )->flags();
		if ( [] === $flags ) {
			return '';
		}
		$items = '';
		foreach ( $flags as $flag ) {
			$items .= '<li>' . esc_html( self::title( $flag ) . '. ' . self::reason_text( $flag ) ) . '</li>';
		}
		$link = '<p><a href="' . esc_url( admin_url( 'admin.php?page=dantian-course-cadence#dcc-session-flags' ) ) . '">' . esc_html__( 'Decide on them on the Overview', 'dantian-course-cadence' ) . '</a></p>';
		return EmailSectionRenderer::callout_block(
			self::heading( count( $flags ) ),
			'<p>' . esc_html__( 'Linked prompts are never moved automatically.', 'dantian-course-cadence' ) . '</p><ul>' . $items . '</ul>' . $link,
			$heading_tag
		);
	}

	/**
	 * Render the panel, if any prompt is flagged. Administrators only.
	 *
	 * @param int[]|null $scope_ids The Overview's class filter (null when unfiltered).
	 * @param bool       $read_only The print view: the list only, no buttons and no script data.
	 */
	public static function render( ?array $scope_ids = null, bool $read_only = false ): void {
		if ( ! current_user_can( SessionLinkService::CAP ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$flags = ( new SessionDriftService() )->flags();
		if ( null !== $scope_ids ) {
			$scope = array_map( 'intval', $scope_ids );
			$flags = array_values( array_filter( $flags, static fn( array $f ): bool => in_array( $f['course_id'], $scope, true ) ) );
		}
		if ( [] === $flags ) {
			return;
		}

		if ( ! $read_only ) {
			$payload = [
				'restNonce'      => wp_create_nonce( 'wp_rest' ),
				'restRoot'       => rest_url( 'dhcc/v1/' ),
				'sessionExpired' => __( 'Your session has expired. Reload the page and try again.', 'dantian-course-cadence' ),
				'sessionFlags'   => [
					'working'      => __( 'Working…', 'dantian-course-cadence' ),
					'unlinked'     => __( 'Unlinked. It stays in its week and no longer follows the session.', 'dantian-course-cadence' ),
					'networkError' => __( 'A network error occurred. Please try again.', 'dantian-course-cadence' ),
					'error'        => __( 'The prompt could not be changed.', 'dantian-course-cadence' ),
				],
			];
			add_filter(
				'script_module_data_dhcc-cross-course-dashboard',
				static fn( array $data ): array => array_merge( $data, $payload )
			);
		}

		echo '<section class="dcc-settings-panel dcc-session-flags" id="dcc-session-flags" tabindex="-1" aria-labelledby="dcc-session-flags-title">';
		printf( '<h2 class="dcc-session-flags__title" id="dcc-session-flags-title">%s</h2>', esc_html( self::heading( count( $flags ) ) ) );
		$description = $read_only
			? __( 'Training Hub changed the sessions these prompts are linked to. Linked prompts are never moved automatically.', 'dantian-course-cadence' )
			: __( 'Training Hub changed the sessions these prompts are linked to. Linked prompts are never moved automatically: each keeps going out in its week until you choose. Move puts it in its session’s week; Keep leaves it where it is; Unlink stops following the session.', 'dantian-course-cadence' );
		echo '<p class="description">' . esc_html( $description ) . '</p>';
		echo '<ul class="dcc-session-flags__list">';
		foreach ( $flags as $flag ) {
			$title = self::title( $flag );
			printf(
				'<li class="dcc-session-flags__item" data-dcc-prompt-id="%d"><p class="dcc-session-flags__summary"><strong>%s</strong> <span class="dcc-session-flags__reason">%s</span></p>',
				(int) $flag['prompt_id'],
				esc_html( $title ),
				esc_html( self::reason_text( $flag ) )
			);
			if ( $read_only ) {
				echo '</li>';
				continue;
			}
			echo '<div class="dcc-session-flags__actions" hidden>';
			$settled = empty( $flag['unconfirmed'] );
			if ( $settled && 'moved' === $flag['state'] && $flag['seen_week'] > 0 ) {
				self::render_resend_choice( $flag );
				printf(
					'<button type="button" class="button button-primary" data-dcc-session-flag="follow">%s<span class="screen-reader-text"> %s</span></button> ',
					/* translators: %d: the week the session now falls in */
					esc_html( sprintf( __( 'Move to week %d', 'dantian-course-cadence' ), $flag['seen_week'] ) ),
					esc_html( $title )
				);
			}
			if ( $settled && in_array( $flag['state'], [ 'moved', 'outside' ], true ) ) {
				printf(
					'<button type="button" class="button button-secondary" data-dcc-session-flag="keep">%s<span class="screen-reader-text"> %s</span></button> ',
					/* translators: %d: the prompt's current week */
					esc_html( sprintf( __( 'Keep week %d', 'dantian-course-cadence' ), $flag['week'] ) ),
					esc_html( $title )
				);
			}
			printf(
				'<button type="button" class="button button-secondary" data-dcc-session-flag="unlink">%s<span class="screen-reader-text"> %s</span></button> <span class="dcc-session-flags__status"></span></div></li>',
				esc_html__( 'Unlink', 'dantian-course-cadence' ),
				esc_html( $title )
			);
		}
		echo '</ul></section>';
	}

	/**
	 * D-26/D-31: the "Send it again in week N" choice for a Move to a later week, offered only where
	 * PromptService::resend_refusal() would allow it and someone already had the prompt (the same
	 * rule as the editor's ResendChoice.js). The route refuses it for anyone but an administrator.
	 *
	 * @param array $flag A flags() entry for a `moved` prompt.
	 */
	private static function render_resend_choice( array $flag ): void {
		$to   = (int) $flag['seen_week'];
		$from = (int) $flag['week'];
		if ( $to <= $from ) {
			return;
		}
		$prompts   = new PromptService();
		$preflight = $prompts->get_move_preflight( (int) $flag['prompt_id'] );
		if ( null === $preflight || null !== $prompts->resend_refusal( $preflight, $from, $to ) ) {
			return;
		}
		$count = (int) $preflight['resendable_count'];
		if ( $count < 1 ) {
			return;
		}
		$id = 'dcc-session-flag-resend-' . (int) $flag['prompt_id'];
		printf(
			'<span class="dcc-resend-choice"><label for="%1$s"><input type="checkbox" id="%1$s" data-dcc-session-resend aria-describedby="%1$s-help" /> %2$s</label> <span id="%1$s-help" class="description">%3$s</span></span>',
			esc_attr( $id ),
			/* translators: %d: week number */
			esc_html( sprintf( __( 'Send it again in week %d', 'dantian-course-cadence' ), $to ) ),
			esc_html(
				sprintf(
					/* translators: %d: number of people the prompt was already sent to (or failed to send to) */
					_n(
						'%d person was already sent this prompt, or had a send that failed. Tick this to send it to them again with that week’s emails; leave it unticked to send it only to people who have not had it.',
						'%d people were already sent this prompt, or had a send that failed. Tick this to send it to them again with that week’s emails; leave it unticked to send it only to people who have not had it.',
						$count,
						'dantian-course-cadence'
					),
					$count
				)
			)
		);
	}

	/**
	 * "Course — week N: subject".
	 *
	 * @param array $flag A flags() entry.
	 */
	private static function title( array $flag ): string {
		return sprintf(
			/* translators: 1: course name, 2: week number, 3: prompt subject */
			__( '%1$s — week %2$d: %3$s', 'dantian-course-cadence' ),
			$flag['course_name'],
			$flag['week'],
			'' !== $flag['subject'] ? $flag['subject'] : __( '(no subject)', 'dantian-course-cadence' )
		);
	}

	/**
	 * The panel and digest heading.
	 *
	 * @param int $count Flagged prompts.
	 */
	private static function heading( int $count ): string {
		/* translators: %d: number of prompts */
		return sprintf( _n( '%d linked prompt needs a decision', '%d linked prompts need a decision', $count, 'dantian-course-cadence' ), $count );
	}

	/**
	 * A Y-m-d date in the site's date format ('' stays '').
	 *
	 * @param string $date Y-m-d.
	 */
	private static function date( string $date ): string {
		$day = '' !== $date ? \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, wp_timezone() ) : false;
		return false === $day ? $date : wp_date( (string) get_option( 'date_format' ), $day->getTimestamp() );
	}
}
