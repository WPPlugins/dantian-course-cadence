<?php
/**
 * Renders the trainer guidance shortcode ([dhcc_trainer_edit]) — the course
 * selector, the single-week and multi-week editing views, and the edit
 * suggestion modal.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/EmailTrackingService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptEditService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/renderers/BaseShortcodeRenderer.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/renderers/NavigationRenderer.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/renderers/PromptRenderer.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/CourseYearResolver.php';
require_once DHCC_PLUGIN_DIR . '/src/php/ajax/ViewModeAjaxHandler.php';

/**
 * Trainer shortcode renderer.
 */
final class TrainerShortcodeRenderer extends BaseShortcodeRenderer {

	/**
	 * Timeline service.
	 *
	 * @var TimelineService
	 */
	private TimelineService $timeline_service;

	/**
	 * Prompt service.
	 *
	 * @var PromptService
	 */
	private PromptService $prompt_service;

	/**
	 * Email tracking service.
	 *
	 * @var EmailTrackingService
	 */
	private EmailTrackingService $email_tracking_service;

	/**
	 * Prompt renderer.
	 *
	 * @var PromptRenderer
	 */
	private PromptRenderer $prompt_renderer;

	/**
	 * Navigation renderer.
	 *
	 * @var NavigationRenderer
	 */
	private NavigationRenderer $nav_renderer;

	/**
	 * Whether the current render opened the class view without the visitor choosing a class (R10).
	 *
	 * Reset at the start of every render(). The class view then shows "Back to Class List" even
	 * though the URL carries no dhcc_course, and that link asks for the list explicitly.
	 *
	 * @var bool
	 */
	private bool $opened_without_choice = false;

	/**
	 * The level of this render's own title heading, or null when heading="none".
	 *
	 * Reset at the start of every render(): the renderer is shared.
	 *
	 * @var int|null
	 */
	private ?int $title_level = HeadingLevel::DEFAULT_LEVEL;

	/**
	 * The level the title has, or would have had with none: the section and week headings below
	 * it descend from it, so the outline never skips a level.
	 *
	 * @var int
	 */
	private int $base_level = HeadingLevel::DEFAULT_LEVEL;

	/**
	 * Constructor.
	 *
	 * @param TimelineService      $timeline_service       Timeline service.
	 * @param PromptService        $prompt_service         Prompt service.
	 * @param EmailTrackingService $email_tracking_service Email tracking service.
	 * @param PromptRenderer       $prompt_renderer        Prompt renderer.
	 * @param NavigationRenderer   $nav_renderer           Navigation renderer.
	 */
	public function __construct(
		TimelineService $timeline_service,
		PromptService $prompt_service,
		EmailTrackingService $email_tracking_service,
		PromptRenderer $prompt_renderer,
		NavigationRenderer $nav_renderer
	) {
		$this->timeline_service       = $timeline_service;
		$this->prompt_service         = $prompt_service;
		$this->email_tracking_service = $email_tracking_service;
		$this->prompt_renderer        = $prompt_renderer;
		$this->nav_renderer           = $nav_renderer;
	}

	/**
	 * Render trainer guidance shortcode output.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string Rendered HTML.
	 */
	public function render( array $atts ): string {
		$pairs = [
			'course_id' => 0,
			'week'      => 0,
			'heading'   => 'true', // h2 (default) to h6 places the title in the page outline; "none" (or "false") suppresses it.
		];
		$atts  = shortcode_atts( $pairs, $atts, 'dhcc_trainer_edit' );

		// The title's level (null: no title of its own). Everything below descends from the level
		// the title has, or would have, so the outline never skips one. Reset per call: the renderer is shared.
		$this->title_level = HeadingLevel::parse( $atts['heading'] );
		$this->base_level  = $this->title_level ?? HeadingLevel::DEFAULT_LEVEL;

		// Check for course_id in URL parameter first, then shortcode attribute.
		$course_id = isset( $_GET['dhcc_course'] ) ? absint( wp_unslash( $_GET['dhcc_course'] ) ) : absint( $atts['course_id'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Frontend URL navigation parameter; nonces are not appropriate for public read-only course navigation.

		// R10: no class chosen. A trainer of exactly one class opens it directly (the list would be a
		// single card); everyone else gets the list. Reset per call: the renderer is shared.
		$this->opened_without_choice = false;
		$user_courses                = null;
		if ( ! $course_id ) {
			$user_courses = get_current_user_id() ? CourseHelper::instructor_courses_for( get_current_user_id() ) : [];
			$sole_course  = $this->sole_course_to_open( $user_courses );
			if ( ! $sole_course ) {
				return $this->render_trainer_course_selector( $user_courses );
			}
			$course_id                   = $sole_course;
			$this->opened_without_choice = true;
		}

		$this->ensure_frontend_assets();

		// R-2: distinguish a logged-out visitor (needs a login CTA — e.g. an email
		// deep-link) from a logged-in non-trainer (needs the "not assigned" notice;
		// a login link would be useless to them). current_user_can_edit_course()
		// returns false for both, so this split must happen first.
		if ( ! get_current_user_id() ) {
			return $this->render_login_gate( __( 'Please log in to access the trainer interface.', 'dantian-course-cadence' ) );
		}
		if ( ! $this->current_user_can_edit_course( $course_id ) ) {
			// UXR2-012: a student who opened the trainer page is pointed to the student page
			// when one is configured (the notice is unchanged otherwise).
			return $this->render_notice(
				__( 'Only assigned trainers can access this interface.', 'dantian-course-cadence' ) . $this->student_page_pointer(),
				'error'
			);
		}

		// XD-php-002: only an authorised trainer's page carries the edit nonce and strings.
		$this->expose_feature_payload( ShortcodeService::FEATURE_TRAINER );

		// Provider-routed name — correct for both post-backed and Native providers.
		$course_name = CourseHelper::name( $course_id );
		if ( ! $course_name ) {
			return $this->render_notice(
				sprintf(
					CourseHelper::labels()['id_not_found'],
					$course_id
				),
				'error'
			);
		}

		$timeline = $this->timeline_service->get_active_timeline( $course_id );
		if ( ! $timeline ) {
			// R2-6: distinguish "starts later" from "doesn't exist".
			$upcoming = $this->timeline_service->get_upcoming_timeline( $course_id );
			// R-03: the class name and the way back come first, as on a running class: the year
			// scope sends trainers straight to the classes that have not started yet.
			if ( $upcoming ) {
				return $this->course_notice_view(
					$course_name,
					sprintf(
						CourseHelper::labels()['timeline_begins'],
						date_i18n( get_option( 'date_format' ), strtotime( $upcoming['start_date'] ) )
					),
					'info'
				);
			}
			return $this->course_notice_view( $course_name, CourseHelper::labels()['no_timeline_setup'], 'warning' );
		}

		// R-06: a Rolling class has no week of its own (each student counts from their own enrolment), so it opens on Week 1.
		$current_week = TimelineService::is_rolling( $timeline ) ? 1 : $this->timeline_service->calculate_week_number( $timeline, current_time( 'Y-m-d' ) );
		if ( $current_week < 1 ) {
			$current_week = 1;
		}

		// Get view preference (week-by-week or multi-week).
		$view_mode = isset( $_GET['dhcc_view'] ) ? sanitize_text_field( wp_unslash( $_GET['dhcc_view'] ) ) : ViewModeAjaxHandler::get_view_mode( get_current_user_id() ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Frontend URL navigation parameter; nonces are not appropriate for public read-only view preference.
		if ( ! in_array( $view_mode, [ 'single', 'multi' ], true ) ) {
			$view_mode = 'single'; // Default to week-by-week.
		}

		if ( 'multi' === $view_mode ) {
			return $this->render_trainer_multi_week_view( $course_id, $course_name, $timeline, $current_week, $atts );
		} else {
			return $this->render_trainer_single_week_view( $course_id, $course_name, $timeline, $current_week, $atts );
		}
	}

	/**
	 * Render trainer single week view.
	 *
	 * @param int    $course_id Course ID.
	 * @param string $course_name Course name.
	 * @param array  $timeline Timeline.
	 * @param int    $current_week Current week.
	 * @param array  $atts Atts.
	 */
	private function render_trainer_single_week_view( int $course_id, string $course_name, array $timeline, int $current_week, array $atts ): string {
		// Check for week parameter in URL.
		$requested_week = isset( $_GET['dhcc_week'] ) ? absint( wp_unslash( $_GET['dhcc_week'] ) ) : ( (int) $atts['week'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Frontend URL navigation parameter; nonces are not appropriate for public read-only week navigation.

		// One read of the delivered weeks serves the default week, the lock and the next-editable
		// link. The lock rule lives in PromptEditService::lock_reason_for_timeline(), the same
		// predicate the suggest/approve paths enforce server-side (D-4), so the UI and the guard
		// agree: on a Fixed timeline past and already-dispatched weeks cannot be edited, and
		// Rolling timelines are never locked.
		$sent_weeks = $this->email_tracking_service->get_sent_weeks_for_timeline( (int) $timeline['id'] );
		$max_week   = $this->prompt_service->get_max_week_number( $timeline['id'] );

		// R-05: with no week requested, open on the first week at or after the current one that can
		// still be edited. The current week is usually already delivered, which would otherwise open
		// the page on a week where every Suggest Edit button is disabled. Every week locked: stay on
		// the current week. The nav keeps the current week one click away (RF-04: by an explicit dhcc_week).
		if ( $requested_week > 0 ) {
			$viewing_week = $requested_week;
		} else {
			$viewing_week = $this->next_editable_week( $timeline, $current_week - 1, $current_week, $sent_weeks, $max_week );
			if ( $viewing_week < 1 ) {
				$viewing_week = $current_week;
			}
		}

		if ( $viewing_week < 1 ) {
			$viewing_week = 1;
		}

		// R-3: when locked, surface WHY instead of silently hiding the control.
		$emails_sent = isset( $sent_weeks[ $viewing_week ] );
		$lock_reason = PromptEditService::lock_reason_for_timeline( $timeline, $viewing_week, $current_week, $emails_sent );
		$can_edit    = '' === $lock_reason;

		// Each audience query already includes 'both' prompts (get_for_week returns
		// `audience = X OR audience = both`), so a 'both' prompt naturally appears in
		// both sections. Do NOT also fetch+merge 'both' separately — that double-renders it.
		$student_prompts = $this->prompt_service->get_prompts_for_timeline_week( $timeline['id'], $viewing_week, 'student' );
		$trainer_prompts = $this->prompt_service->get_prompts_for_timeline_week( $timeline['id'], $viewing_week, 'trainer' );

		// The trainer-only section must be strictly trainer-only: 'both' prompts
		// are visible to students too (they already render in the student section above),
		// so including them here would both double-render them and falsify the privacy copy.
		// D-24: notices lead the trainer section, as they lead the trainer email.
		$trainer_only = EmailService::notices_first( PromptService::only_audience( $trainer_prompts, 'trainer' ) );

		$output = '<div class="dcc-trainer-guidance">';

		// Header with course info.
		$back_url     = $this->current_page_url();
		$heading_html = $this->title_html();
		$output      .= sprintf(
			'<header class="dcc-trainer-header">
                %s
                %s
                %s
                %s
                %s
            </header>',
			$heading_html,
			$this->course_name_html( $course_name ),
			$this->render_back_link( $back_url ),
			$this->nav_renderer->render_week_navigation( $course_id, $viewing_week, $current_week, false, null, 0 === $requested_week && $viewing_week !== $current_week ),
			$this->nav_renderer->render_view_mode_toggle( $course_id, 'single' )
		);

		// R-05: a locked week points to the next week the trainer can still suggest edits to.
		if ( ! $can_edit ) {
			$output .= $this->next_editable_week_notice( $this->next_editable_week( $timeline, $viewing_week, $current_week, $sent_weeks, $max_week ) );
		}

		// R3-03: every token resolves in the preview (sample recipient, real course/week).
		$context = PlaceholderHelper::build_sample_context( (int) $course_id, (int) $viewing_week );

		// Student Guidance Section ($student_prompts already includes 'both').
		if ( ! empty( $student_prompts ) ) {
			$output .= '<div class="dcc-audience-section dcc-student-section">';
			$output .= HeadingLevel::wrap( HeadingLevel::below( $this->base_level ), esc_html__( 'Student Guidance (What students see)', 'dantian-course-cadence' ) );
			$output .= '<p class="dcc-section-description">' . esc_html__( 'These prompts are sent to students via email and visible on their guidance page.', 'dantian-course-cadence' ) . '</p>';
			$output .= $this->prompt_renderer->render( $student_prompts, $context, $can_edit, $lock_reason, HeadingLevel::below( $this->base_level, 2 ) );
			$output .= '</div>';
		} else {
			$output .= '<div class="dcc-audience-section dcc-student-section">';
			$output .= HeadingLevel::wrap( HeadingLevel::below( $this->base_level ), esc_html__( 'Student Guidance (What students see)', 'dantian-course-cadence' ) );
			$output .= '<p class="dcc-notice dcc-notice--info">' . esc_html__( 'No student guidance for this week yet.', 'dantian-course-cadence' ) . '</p>';
			$output .= '</div>';
		}

		// Trainer Guidance Section - only if strictly trainer-only prompts exist.
		if ( ! empty( $trainer_only ) ) {
			$output .= '<div class="dcc-audience-section dcc-trainer-section">';
			$output .= HeadingLevel::wrap( HeadingLevel::below( $this->base_level ), $this->trainer_section_heading() );
			$output .= '<p class="dcc-section-description">' . $this->trainer_section_description() . '</p>';
			$output .= $this->prompt_renderer->render( $trainer_only, $context, $can_edit, $lock_reason, HeadingLevel::below( $this->base_level, 2 ) );
			$output .= '</div>';
		}

		// Add edit suggestion modal.
		$output .= $this->render_edit_modal();
		$output .= '</div>';

		return $output;
	}

	/**
	 * The first week after $after_week, at or after the current week, whose guidance can still be edited.
	 *
	 * Uses the same lock predicate as the buttons and the server-side guards. The search stops at
	 * the last week that has guidance, so a course with nothing left to write returns 0.
	 *
	 * @param array           $timeline     Timeline row.
	 * @param int             $after_week   Search weeks greater than this one.
	 * @param int             $current_week Current week of the timeline (floored at 1).
	 * @param array<int, int> $sent_weeks   Delivered weeks, keyed by week number.
	 * @param int             $max_week     Last week that has guidance.
	 * @return int Week number, or 0 when no week is editable.
	 */
	private function next_editable_week( array $timeline, int $after_week, int $current_week, array $sent_weeks, int $max_week ): int {
		for ( $week = max( $after_week + 1, $current_week, 1 ); $week <= $max_week; $week++ ) {
			if ( '' === PromptEditService::lock_reason_for_timeline( $timeline, $week, $current_week, isset( $sent_weeks[ $week ] ) ) ) {
				return $week;
			}
		}

		return 0;
	}

	/**
	 * Notice under the week navigation that links a locked week to the next editable one.
	 *
	 * @param int $week Next editable week, or 0 when there is none (no notice).
	 * @return string Escaped HTML, or '' when there is no editable week to point to.
	 */
	private function next_editable_week_notice( int $week ): string {
		if ( $week < 1 ) {
			return '';
		}

		return sprintf(
			'<p class="dcc-notice dcc-notice--info dcc-next-editable-week"><a href="%s">%s</a></p>',
			esc_url( add_query_arg( 'dhcc_week', $week, remove_query_arg( 'dhcc_week' ) ) ),
			sprintf(
				/* translators: %d: week number */
				esc_html__( 'Suggest edits for week %d →', 'dantian-course-cadence' ),
				$week
			)
		);
	}

	/**
	 * Heading of the trainer-only section, shared by the single- and multi-week views.
	 *
	 * The copy must not promise a trainers-and-administrators-only boundary: the student
	 * shortcode's `show_trainer_notes` attribute can deliberately show these notes to students.
	 *
	 * @return string Escaped heading text.
	 */
	private function trainer_section_heading(): string {
		return esc_html__( 'Trainer Guidance', 'dantian-course-cadence' );
	}

	/**
	 * Description of the trainer-only section, shared by the single- and multi-week views.
	 *
	 * @return string Escaped description text.
	 */
	private function trainer_section_description(): string {
		return esc_html__( 'Notes and reminders for trainers and administrators. They are not emailed to students, but a page can be set to show them to students (for example, to share a session plan).', 'dantian-course-cadence' );
	}

	/**
	 * Course name line of the trainer header.
	 *
	 * With the page title shown the name is a plain line under it. With no title (heading="none")
	 * the name is the only thing leading the view, so it takes the heading level the title would
	 * have had, and the week and section headings below it keep a level to descend from (WCAG 1.3.1).
	 * The .dcc-course-name class keeps the look the same either way.
	 *
	 * @param string $course_name Course name.
	 */
	private function course_name_html( string $course_name ): string {
		if ( null !== $this->title_level ) {
			return sprintf( '<p class="dcc-course-name">%s</p>', esc_html( $course_name ) );
		}

		return HeadingLevel::wrap( $this->base_level, esc_html( $course_name ), 'dcc-course-name' );
	}

	/**
	 * A class view that has no weeks to show yet: the header a running class gets (title, class
	 * name, back link), then the notice that says why (R-03).
	 *
	 * @param string $course_name Class name.
	 * @param string $message     Notice text (kses'd by render_notice()).
	 * @param string $type        Notice type.
	 * @return string HTML.
	 */
	private function course_notice_view( string $course_name, string $message, string $type ): string {
		return sprintf(
			'<div class="dcc-trainer-guidance"><header class="dcc-trainer-header">%s%s%s</header>%s</div>',
			$this->title_html(),
			$this->course_name_html( $course_name ),
			$this->render_back_link( $this->current_page_url() ),
			$this->render_notice( $message, $type )
		);
	}

	/**
	 * The trainer page's own title heading, or '' when heading="none".
	 */
	private function title_html(): string {
		return null === $this->title_level
			? ''
			: HeadingLevel::wrap( $this->title_level, esc_html__( 'Trainer Guidance View', 'dantian-course-cadence' ) );
	}

	/**
	 * Render trainer multi week view.
	 *
	 * @param int    $course_id Course ID.
	 * @param string $course_name Course name.
	 * @param array  $timeline Timeline.
	 * @param int    $current_week Current week.
	 * @param array  $atts Atts.
	 */
	private function render_trainer_multi_week_view( int $course_id, string $course_name, array $timeline, int $current_week, array $atts = [] ): string {
		$weeks_vary = TimelineService::is_rolling( $timeline ); // R-06: no week is current, past or upcoming for the whole class.
		$output     = '<div class="dcc-trainer-guidance">';

		// Header with course info.
		$back_url     = $this->current_page_url();
		$heading_html = $this->title_html();
		$output      .= sprintf(
			'<header class="dcc-trainer-header">
                %s
                %s
                %s
                <p class="dcc-current-week-indicator">%s</p>
                %s
            </header>',
			$heading_html,
			$this->course_name_html( $course_name ),
			$this->render_back_link( $back_url ),
			$weeks_vary
				? esc_html( WeekLabel::varies_by_student() )
				: sprintf(
					/* translators: %d: current week number */
					esc_html__( 'Current Week: %d', 'dantian-course-cadence' ),
					$current_week
				),
			$this->nav_renderer->render_view_mode_toggle( $course_id, 'multi' )
		);

		$user    = wp_get_current_user();
		$context = PlaceholderHelper::build_sample_context( (int) $course_id );

		// Get max scheduled week to show all future content.
		$max_scheduled_week = $this->prompt_service->get_max_week_number( $timeline['id'] );
		// Show from current week to maximum of (current+3 OR max_scheduled_week).
		$max_week = max( $current_week + 3, $max_scheduled_week );

		// Batch-load this timeline's sent weeks to avoid a per-iteration DB query (H-5).
		$sent_weeks = $this->email_tracking_service->get_sent_weeks_for_timeline( (int) $timeline['id'] );

		// PHP-103: every week's student and trainer prompts in ONE read, not two per week. The
		// batch keys each row by its OWN audience ("{timeline}_{week}_{student|trainer|both}"),
		// so the per-week split below is exact.
		$timeline_id = (int) $timeline['id'];
		$week_pairs  = [];
		for ( $week = $current_week; $week <= $max_week; $week++ ) {
			$week_pairs[] = [
				'timeline_id' => $timeline_id,
				'week'        => $week,
				'audience'    => 'student',
			];
			$week_pairs[] = [
				'timeline_id' => $timeline_id,
				'week'        => $week,
				'audience'    => 'trainer',
			];
		}
		$prompts_by_key = $this->prompt_service->get_prompts_for_timeline_weeks( $week_pairs );

		for ( $week = $current_week; $week <= $max_week; $week++ ) {
			$context['week_number'] = (string) $week;

			// Check if emails have been sent for this week OR if week is in the past —
			// the shared timeline-aware lock predicate (D-4; Rolling is never locked), fed from the
			// batched $sent_weeks.
			$emails_sent = isset( $sent_weeks[ $week ] );
			$lock_reason = PromptEditService::lock_reason_for_timeline( $timeline, $week, $current_week, $emails_sent );
			$can_edit    = '' === $lock_reason;

			// The student section is what students see: 'student' plus 'both' prompts, in the
			// day_offset order the per-week read gave it. The trainer-only section holds strictly
			// 'trainer' prompts — see the single-week view above for why 'both' is excluded there.
			$key_prefix      = sprintf( '%d_%d_', $timeline_id, $week );
			$student_prompts = array_merge(
				$prompts_by_key[ $key_prefix . 'student' ] ?? [],
				$prompts_by_key[ $key_prefix . 'both' ] ?? []
			);
			usort(
				$student_prompts,
				static fn( array $a, array $b ): int => [ (int) $a['day_offset'], (int) $a['id'] ] <=> [ (int) $b['day_offset'], (int) $b['id'] ]
			);
			$trainer_only = EmailService::notices_first( $prompts_by_key[ $key_prefix . 'trainer' ] ?? [] );

			$week_class = $week === $current_week ? 'dcc-current-week' : ( $week < $current_week ? 'dcc-past-week' : 'dcc-future-week' );
			if ( $weeks_vary ) {
				$week_class = 'dcc-future-week';
			}
			if ( ! $can_edit ) {
				$week_class .= ' dcc-week-locked';
			}

			$output .= sprintf(
				'<div class="dcc-week-container %s" data-week="%d">',
				esc_attr( $week_class ),
				$week
			);

			// Week header.
			$week_status = '';
			if ( $weeks_vary ) {
				$week_status = '';
			} elseif ( $week === $current_week ) {
				$week_status = '<span class="dcc-badge dcc-badge--current">' . esc_html__( 'Current', 'dantian-course-cadence' ) . '</span>';
			} elseif ( $week < $current_week ) {
				$week_status = '<span class="dcc-badge dcc-badge--past">' . esc_html__( 'Past', 'dantian-course-cadence' ) . '</span>';
			} elseif ( $emails_sent ) {
				$week_status = '<span class="dcc-badge dcc-badge--locked">' . esc_html__( 'Locked - Emails Sent', 'dantian-course-cadence' ) . '</span>';
			} else {
				$week_status = '<span class="dcc-badge dcc-badge--future">' . esc_html__( 'Upcoming', 'dantian-course-cadence' ) . '</span>';
			}

			$output .= sprintf(
				'%s',
				HeadingLevel::wrap(
					HeadingLevel::below( $this->base_level ),
					sprintf(
						/* translators: %d: week number */
						esc_html__( 'Week %d', 'dantian-course-cadence' ),
						$week
					) . ' ' . $week_status,
					'dcc-week-heading'
				)
			);

			// Student Guidance Section ($student_prompts already includes 'both').
			if ( ! empty( $student_prompts ) ) {
				$output .= '<div class="dcc-audience-section dcc-student-section">';
				$output .= HeadingLevel::wrap( HeadingLevel::below( $this->base_level, 2 ), esc_html__( 'Student Guidance (What students see)', 'dantian-course-cadence' ) );
				$output .= '<p class="dcc-section-description">' . esc_html__( 'These prompts are sent to students via email and visible on their guidance page.', 'dantian-course-cadence' ) . '</p>';
				$output .= $this->prompt_renderer->render( $student_prompts, $context, $can_edit, $lock_reason, HeadingLevel::below( $this->base_level, 3 ) );
				$output .= '</div>';
			} else {
				$output .= '<div class="dcc-audience-section dcc-student-section">';
				$output .= HeadingLevel::wrap( HeadingLevel::below( $this->base_level, 2 ), esc_html__( 'Student Guidance (What students see)', 'dantian-course-cadence' ) );
				$output .= '<p class="dcc-notice dcc-notice--info">' . esc_html__( 'No student guidance for this week yet.', 'dantian-course-cadence' ) . '</p>';
				$output .= '</div>';
			}

			// Trainer Guidance Section - only if strictly trainer-only prompts exist.
			if ( ! empty( $trainer_only ) ) {
				$output .= '<div class="dcc-audience-section dcc-trainer-section">';
				$output .= HeadingLevel::wrap( HeadingLevel::below( $this->base_level, 2 ), $this->trainer_section_heading() );
				$output .= '<p class="dcc-section-description">' . $this->trainer_section_description() . '</p>';
				$output .= $this->prompt_renderer->render( $trainer_only, $context, $can_edit, $lock_reason, HeadingLevel::below( $this->base_level, 3 ) );
				$output .= '</div>';
			}

			$output .= '</div>'; // .dcc-week-container
		}

		// Add edit suggestion modal.
		$output .= $this->render_edit_modal();

		$output .= '</div>';

		return $output;
	}

	/**
	 * Render edit modal.
	 */
	private function render_edit_modal(): string {
		ob_start();
		?>
		<dialog id="dcc-edit-modal" class="dcc-dialog" aria-labelledby="dcc-edit-modal-title">
			<div class="dcc-modal-dialog">
				<div class="dcc-modal-header">
					<h3 id="dcc-edit-modal-title"><?php esc_html_e( 'Suggest Edit to Guidance', 'dantian-course-cadence' ); ?></h3>
					<button type="button" class="dcc-modal-close" aria-label="<?php esc_attr_e( 'Close modal', 'dantian-course-cadence' ); ?>"><span aria-hidden="true">×</span></button>
				</div>
				<div class="dcc-modal-body">
					<input type="hidden" id="dcc-edit-prompt-id" />
					
					<div class="dcc-form-group">
						<label for="dcc-edit-subject">
							<?php esc_html_e( 'Subject:', 'dantian-course-cadence' ); ?>
							<span class="dcc-required" aria-hidden="true">*</span>
							<span class="screen-reader-text"><?php esc_html_e( '(required)', 'dantian-course-cadence' ); ?></span>
						</label>
						<input type="text" id="dcc-edit-subject" class="dcc-input-full" maxlength="<?php echo (int) PromptContent::SUBJECT_MAX_LENGTH; ?>" required aria-required="true" aria-describedby="dcc-edit-placeholders-help" />
						<div id="dcc-edit-subject-error" class="dcc-field-error" style="display:none;"></div>
					</div>
					
					<div class="dcc-form-group">
						<label for="dcc-edit-body">
							<?php esc_html_e( 'Body:', 'dantian-course-cadence' ); ?>
							<span class="dcc-required" aria-hidden="true">*</span>
							<span class="screen-reader-text"><?php esc_html_e( '(required)', 'dantian-course-cadence' ); ?></span>
						</label>
						<textarea id="dcc-edit-body" class="dcc-textarea-full" rows="10" maxlength="<?php echo (int) PromptContent::BODY_MAX_LENGTH; ?>" required aria-required="true" aria-describedby="dcc-edit-placeholders-help"></textarea>
						<div id="dcc-edit-body-error" class="dcc-field-error" style="display:none;"></div>
						<div class="dcc-placeholder-hint">
							<p id="dcc-edit-placeholders-help" class="dcc-form-help-text"><?php esc_html_e( "The subject and body can use placeholders, which are replaced with each student's details when the email is sent.", 'dantian-course-cadence' ); ?></p>
							<details class="dcc-placeholder-hint__list">
								<summary><?php esc_html_e( 'Available placeholders', 'dantian-course-cadence' ); ?></summary>
								<dl>
									<?php foreach ( PlaceholderHelper::get_advertised_placeholders() as $token => $description ) : ?>
										<dt><?php echo esc_html( $token ); ?></dt>
										<dd><?php echo esc_html( $description ); ?></dd>
									<?php endforeach; ?>
								</dl>
							</details>
						</div>
					</div>
					
					<div class="dcc-form-group">
						<label for="dcc-edit-reason">
							<?php esc_html_e( 'Reason for change:', 'dantian-course-cadence' ); ?>
							<span class="dcc-required" aria-hidden="true">*</span>
							<span class="screen-reader-text"><?php esc_html_e( '(required)', 'dantian-course-cadence' ); ?></span>
						</label>
						<textarea id="dcc-edit-reason" class="dcc-textarea-full" rows="3" required aria-required="true" placeholder="<?php esc_attr_e( 'Explain why this change is needed...', 'dantian-course-cadence' ); ?>"></textarea>
						<div id="dcc-edit-reason-error" class="dcc-field-error" style="display:none;"></div>
					</div>
					
					<div id="dcc-edit-message" class="dcc-notice" style="display:none;"></div>
				</div>
				<div class="dcc-modal-footer">
					<button type="button" class="dcc-button dcc-button--secondary" id="dcc-edit-cancel" data-modal-close><?php esc_html_e( 'Cancel', 'dantian-course-cadence' ); ?></button>
					<button type="button" class="dcc-button" id="dcc-edit-submit"><?php esc_html_e( 'Submit Suggestion', 'dantian-course-cadence' ); ?></button>
				</div>
			</div>
		</dialog>
		<dialog id="dcc-edit-discard-modal" class="dcc-dialog" role="alertdialog" aria-labelledby="dcc-edit-discard-title" aria-describedby="dcc-edit-discard-desc">
			<div class="dcc-modal-dialog">
				<div class="dcc-modal-header">
					<h3 id="dcc-edit-discard-title"><?php esc_html_e( 'Discard this suggestion?', 'dantian-course-cadence' ); ?></h3>
				</div>
				<div class="dcc-modal-body">
					<p id="dcc-edit-discard-desc"><?php esc_html_e( 'What you have entered will be lost if you close this window.', 'dantian-course-cadence' ); ?></p>
				</div>
				<div class="dcc-modal-footer">
					<button type="button" class="dcc-button dcc-button--secondary" id="dcc-edit-keep-editing"><?php esc_html_e( 'Keep editing', 'dantian-course-cadence' ); ?></button>
					<button type="button" class="dcc-button dcc-button--danger" id="dcc-edit-discard"><?php esc_html_e( 'Discard suggestion', 'dantian-course-cadence' ); ?></button>
				</div>
			</div>
		</dialog>
		<?php
		return ob_get_clean();
	}

	/**
	 * URL of the page this shortcode renders on, with its own query args (PHP-102).
	 *
	 * Under plain permalinks the page is `?page_id=N`, so a URL built by stripping the request's
	 * query string (or a GET form whose action carries one, which the browser discards on submit)
	 * lands on the home page. The permalink keeps page_id and drops the plugin's navigation args
	 * (dhcc_course, dhcc_week, dhcc_year) by construction.
	 *
	 * @return string Absolute URL of the current page, or the home URL when there is none.
	 */
	private function current_page_url(): string {
		$url = get_permalink( get_queried_object_id() );
		return $url ? $url : home_url( '/' );
	}

	/**
	 * Render the "Back to Course List" link.
	 *
	 * Only emitted when the course was reached from the course list (?dhcc_course=) or opened on its
	 * own as the trainer's only class (R10); a page that pins
	 * its course via the shortcode attribute has no list to return to, so the link would point at itself.
	 *
	 * @param string $back_url URL of the current page without its query string.
	 * @return string Link markup, or an empty string when there is no list to go back to.
	 */
	private function render_back_link( string $back_url ): string {
		if ( $this->opened_without_choice ) {
			// R10: the class opened on its own, so the list is reached on request (dhcc_list) and
			// does not open the class again.
			$back_url = add_query_arg( 'dhcc_list', '1', $back_url );
		} elseif ( ! isset( $_GET['dhcc_course'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Frontend URL navigation parameter; nonces are not appropriate for public read-only course navigation.
			return '';
		}
		// R-03: the list the trainer came from keeps its year scope (the class link carries it).
		$year = isset( $_GET['dhcc_year'] ) ? sanitize_text_field( wp_unslash( $_GET['dhcc_year'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Frontend URL navigation parameter; nonces are not appropriate for public read-only year filter.
		if ( '' !== $year ) {
			$back_url = add_query_arg( 'dhcc_year', rawurlencode( $year ), $back_url );
		}
		return sprintf(
			'<a href="%s" class="dcc-back-button">← %s</a>',
			esc_url( $back_url ),
			esc_html( CourseHelper::labels()['back_to_list'] )
		);
	}

	/**
	 * The " Looking for your own guidance? Open the student guidance page." pointer, or '' when no
	 * student guidance page is configured or published (PageLink: the setting, else the hosting page).
	 *
	 * Appended to both access notices a non-trainer can see here — the course-scoped one and the
	 * "not assigned to any" one the documented, unscoped placement renders (R3-10).
	 *
	 * @return string Leading-space-prefixed sentence with a link, or an empty string.
	 */
	private function student_page_pointer(): string {
		$student_page = PageLink::url( 'student' );
		if ( '' === $student_page ) {
			return '';
		}

		return ' ' . wp_kses(
			sprintf(
				/* translators: %s: URL of the student guidance page */
				__( 'Looking for your own guidance? Open the <a href="%s">student guidance page</a>.', 'dantian-course-cadence' ),
				esc_url( $student_page )
			),
			[ 'a' => [ 'href' => [] ] ]
		);
	}

	/**
	 * Current user can edit course.
	 *
	 * @param int $course_id Course ID.
	 */
	private function current_user_can_edit_course( int $course_id ): bool {
		// Admins always have access — check before provider/post lookups.
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}

		$provider = Providers\LmsProviderRegistry::active();
		if ( ! $provider ) {
			return false;
		}

		// For LMS providers backed by WP posts, validate the post type.
		if ( $provider->uses_post_objects() ) {
			$course           = get_post( $course_id );
			$course_post_type = $provider->get_course_post_type();
			if ( ! $course || $course->post_type !== $course_post_type ) {
				return false;
			}
		}

		$instructors = $provider->get_course_instructors( $course_id );

		// Strict type checking (Security fix: CRIT-005).
		return in_array( $user_id, array_map( 'intval', $instructors ), true );
	}

	/**
	 * The class an unpinned trainer page should open on its own, or 0 for the list (R10).
	 *
	 * Only a trainer with exactly one class, who did not ask for the list (?dhcc_list=1) or a year
	 * filter. An administrator keeps the list: the classes they instruct are not all they can open.
	 *
	 * @param array<int, array{id:int, title:string}> $user_courses The user's instructed classes.
	 * @return int Class id to open, or 0.
	 */
	private function sole_course_to_open( array $user_courses ): int {
		if ( 1 !== count( $user_courses ) || current_user_can( 'manage_options' ) ) {
			return 0;
		}
		if ( isset( $_GET['dhcc_list'] ) || isset( $_GET['dhcc_year'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Frontend URL navigation parameters; nonces are not appropriate for public read-only navigation.
			return 0;
		}
		return (int) $user_courses[0]['id'];
	}

	/**
	 * Render trainer course selector.
	 *
	 * @param array<int, array{id:int, title:string}>|null $user_courses The user's instructed classes, when the caller already read them.
	 */
	private function render_trainer_course_selector( ?array $user_courses = null ): string {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return $this->render_login_gate( __( 'Please log in to access the trainer interface.', 'dantian-course-cadence' ) );
		}

		$this->ensure_frontend_assets();

		// Get courses where user is an instructor (applies to admins too).
		// Admins who are also instructors only see their own courses here.
		$user_courses ??= CourseHelper::instructor_courses_for( $user_id );

		// R-07 (ruling N3): an administrator who teaches nothing can still open any class (see
		// current_user_can_edit_course()), so they get the classes to open from the shared preview
		// entry point, under a trainer-page intro. Administrators who teach keep their own list.
		$intro = '';
		if ( empty( $user_courses ) && AdminPreview::may_preview() ) {
			$state = AdminPreview::state( $this->timeline_service );
			if ( ! $state['courses'] ) {
				return $this->render_notice( AdminPreview::text( AdminPreview::PAGE_TRAINER, 'none' ), 'info' );
			}
			$user_courses = $state['courses'];
			$intro        = AdminPreview::chrome( AdminPreview::PAGE_TRAINER, $state );
		}

		if ( empty( $user_courses ) ) {
			// R3-10: the documented placement has no course_id, so this is the path a student who
			// opened the trainer page actually lands on — it gets the same pointer as the scoped one.
			return $this->render_notice( CourseHelper::labels()['not_assigned_any'] . $this->student_page_pointer(), 'info' );
		}

		// UXR-F2 (closed 2026-09-22): years come from the structured class field via
		// CourseYearResolver (title parse only as the non-native fallback); the match
		// below uses the same resolver so a course always matches its own year.
		$native_year_map = CourseYearResolver::native_class_years();
		$available_years = CourseYearResolver::extract_years_from_courses( $user_courses, $native_year_map );
		$selected_year   = isset( $_GET['dhcc_year'] ) ? sanitize_text_field( wp_unslash( $_GET['dhcc_year'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Frontend URL navigation parameter; nonces are not appropriate for public read-only year filter.

		// D-71: with no year asked for, open on this year's classes when the trainer has classes in
		// more than one year and one is this year. Last year's classes are one "Show all years" click
		// away and the scope line below says how many are hidden.
		if ( '' === $selected_year && count( $available_years ) > 1 && in_array( (string) current_time( 'Y' ), $available_years, true ) ) {
			$selected_year = (string) current_time( 'Y' );
		}

		// Filter courses by selected year if set.
		$filtered_courses = $user_courses;
		if ( $selected_year && 'all' !== $selected_year ) {
			$filtered_courses = array_filter(
				$user_courses,
				static function ( $course ) use ( $selected_year, $native_year_map ) {
					return CourseYearResolver::matches_year( $course, $selected_year, $native_year_map );
				}
			);
		}

		// The picker's heading is always shown (heading="none" only drops the class view's title), at the title's level.
		$labels  = CourseHelper::labels();
		$output  = '<div class="dcc-trainer-guidance dcc-course-selector-view">';
		$output .= HeadingLevel::wrap( $this->title_level ?? HeadingLevel::DEFAULT_LEVEL, esc_html( $labels['select_heading'] ) );
		$output .= '' !== $intro ? $intro : sprintf( '<p>%s</p>', esc_html( $labels['select_help'] ) );

		// Year filter controls, and what the filter hides (a surface that applies a year says so).
		if ( count( $available_years ) > 1 ) {
			$output .= $this->render_year_filter( $available_years, $selected_year );
			$output .= $this->render_year_scope( $selected_year, count( $filtered_courses ), count( $user_courses ) - count( $filtered_courses ) );
		}

		$output .= '<div class="dcc-course-list">';

		if ( empty( $filtered_courses ) ) {
			$output .= sprintf(
				'<p class="dcc-notice dcc-notice--info">%s</p>',
				esc_html( $labels['not_found_for_year'] )
			);
		}

		// Batch-load active timelines for all filtered courses to avoid per-course DB query (H-3).
		$filtered_ids               = array_column( $filtered_courses, 'id' );
		$active_timelines_by_course = ! empty( $filtered_ids )
			? $this->timeline_service->get_active_timelines_for_courses( $filtered_ids )
			: [];

		// R-19: a class with no active timeline may still have one that starts later. One more
		// batched read, only for the classes without an active timeline, so the picker does not
		// contradict the course view ("begins on ..."). Ended timelines stay "none".
		$ids_without_active           = array_values(
			array_filter(
				array_map( 'intval', $filtered_ids ),
				static fn( int $id ): bool => empty( $active_timelines_by_course[ $id ] )
			)
		);
		$upcoming_timelines_by_course = $this->timeline_service->get_upcoming_timelines_for_courses( $ids_without_active );

		foreach ( $filtered_courses as $course ) {
			$has_timeline = ! empty( $active_timelines_by_course[ $course['id'] ] );
			$upcoming     = ! $has_timeline && ! empty( $upcoming_timelines_by_course[ $course['id'] ] )
				? $upcoming_timelines_by_course[ $course['id'] ]
				: null;

			if ( $has_timeline ) {
				$state_class = 'has-timeline';
				$status_html = sprintf( '<p class="dcc-course-status dcc-course-status--active">%s</p>', esc_html( $this->running_status( $active_timelines_by_course[ $course['id'] ] ) ) );
			} elseif ( $upcoming ) {
				$state_class = 'has-upcoming';
				$status_html = sprintf(
					'<p class="dcc-course-status dcc-course-status--upcoming">%s</p>',
					esc_html(
						sprintf(
							/* translators: %s: the date the class's guidance starts, in the site's date format. */
							__( 'Starts %s', 'dantian-course-cadence' ),
							DateHelper::format_calendar_date( (string) $upcoming['start_date'], (string) get_option( 'date_format' ) )
						)
					)
				);
			} else {
				$state_class = 'no-timeline';
				$status_html = sprintf( '<p class="dcc-course-status dcc-course-status--inactive">%s</p>', esc_html__( 'No guidance schedule yet', 'dantian-course-cadence' ) );
			}

			// R-03: an explicitly chosen year travels with the class, so its back link returns to it.
			$course_url = add_query_arg(
				array_filter(
					[
						'dhcc_course' => $course['id'],
						'dhcc_year'   => '' !== $selected_year ? rawurlencode( $selected_year ) : '',
					]
				),
				get_permalink()
			);

			$output .= sprintf(
				'<div class="dcc-course-item %s">
                    %s
                    %s
                    <a href="%s" class="dcc-button" aria-label="%s">%s</a>
                </div>',
				$state_class,
				HeadingLevel::wrap( HeadingLevel::below( $this->base_level ), esc_html( $course['title'] ) ),
				$status_html,
				esc_url( $course_url ),
				esc_attr(
					sprintf(
						/* translators: %s: class or course name. Starts with the link's visible words, "View Guidance". */
						__( 'View Guidance for %s', 'dantian-course-cadence' ),
						(string) $course['title']
					)
				),
				esc_html__( 'View Guidance', 'dantian-course-cadence' )
			);
		}

		$output .= '</div></div>';

		return $output;
	}

	/**
	 * What the picker says about a class whose timeline is running: the week it is in.
	 *
	 * A rolling class has no week of its own (each student is in theirs), so it says that instead.
	 *
	 * @param array $timeline The class's active timeline row.
	 * @return string Plain text, to be escaped at output.
	 */
	private function running_status( array $timeline ): string {
		if ( TimelineService::is_rolling( $timeline ) ) {
			return WeekLabel::varies_by_student();
		}

		$week = max( 1, $this->timeline_service->calculate_week_number( $timeline, current_time( 'Y-m-d' ) ) );

		return WeekLabel::position( $timeline, min( $week, max( 1, TimelineService::get_total_weeks( $timeline ) ) ) );
	}

	/**
	 * The line beside the year filter: the year shown, how many classes it shows, and how many sit
	 * in other years, with the link that shows them all (D-71).
	 *
	 * @param string $selected_year Selected year, '' or 'all' for no filter.
	 * @param int    $shown_count   Classes shown.
	 * @param int    $hidden_count  Classes the year filter hides.
	 * @return string Escaped HTML; '' when no year filter is applied.
	 */
	private function render_year_scope( string $selected_year, int $shown_count, int $hidden_count ): string {
		if ( '' === $selected_year || 'all' === $selected_year ) {
			return '';
		}

		$text = CourseYearResolver::scope_text( $selected_year, CourseHelper::count_label( $shown_count ), $hidden_count );
		$link = $hidden_count > 0
			? sprintf(
				' <a href="%s">%s</a>',
				esc_url( add_query_arg( 'dhcc_year', 'all', $this->current_page_url() ) ),
				esc_html__( 'Show all years', 'dantian-course-cadence' )
			)
			: '';

		return sprintf( '<p class="dcc-course-count">%s%s</p>', esc_html( $text ), $link );
	}

	/**
	 * Render the year filter control for the trainer course selector.
	 *
	 * @param array  $years         Available year strings.
	 * @param string $selected_year Currently selected year (empty or 'all' for no filter).
	 * @return string HTML for the year filter.
	 */
	private function render_year_filter( array $years, string $selected_year ): string {
		// PHP-102: a GET submit replaces the action's query string with the form fields, so the
		// page's own query args (page_id under plain permalinks) travel as hidden inputs.
		$base_url  = $this->current_page_url();
		$page_args = [];
		$query     = wp_parse_url( $base_url, PHP_URL_QUERY );
		if ( is_string( $query ) && '' !== $query ) {
			wp_parse_str( $query, $page_args );
		}

		$output = '<form method="get" action="' . esc_url( $base_url ) . '" class="dcc-year-filter" aria-label="' . esc_attr( CourseHelper::labels()['filter_year_aria'] ) . '">';
		foreach ( $page_args as $name => $value ) {
			if ( 'dhcc_year' === $name || ! is_scalar( $value ) ) {
				continue;
			}
			$output .= sprintf( '<input type="hidden" name="%s" value="%s">', esc_attr( (string) $name ), esc_attr( (string) $value ) );
		}
		$output .= '<label for="dcc-year-select" class="dcc-filter-label">' . esc_html__( 'Filter by year:', 'dantian-course-cadence' ) . '</label>';
		$output .= '<select id="dcc-year-select" name="dhcc_year" class="dcc-year-select">';

		// "All years" option.
		$all_selected = ( ! $selected_year || 'all' === $selected_year ) ? ' selected' : '';
		$output      .= sprintf(
			'<option value="%s"%s>%s</option>',
			'all',
			$all_selected,
			esc_html__( 'All years', 'dantian-course-cadence' )
		);

		foreach ( $years as $year ) {
			$is_selected = ( $selected_year === $year ) ? ' selected' : '';
			$output     .= sprintf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $year ),
				$is_selected,
				esc_html( $year )
			);
		}

		$output .= '</select>';
		$output .= '<button type="submit" class="dcc-button dcc-button--secondary dcc-button--small">' . esc_html__( 'Apply', 'dantian-course-cadence' ) . '</button>';
		$output .= '</form>';

		return $output;
	}
}
