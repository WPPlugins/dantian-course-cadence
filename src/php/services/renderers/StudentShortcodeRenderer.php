<?php
/**
 * Renders the student guidance shortcode ([dhcc_student]) — the single-course
 * view, the all-enrolled-courses view, and their supporting sections.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

use Exception;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/CacheService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/AjaxSecurity.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/renderers/BaseShortcodeRenderer.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/renderers/NavigationRenderer.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/renderers/WeekLabel.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/renderers/PromptRenderer.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/renderers/AdminPreview.php';

/**
 * Student shortcode renderer.
 */
final class StudentShortcodeRenderer extends BaseShortcodeRenderer {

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
	 * The one definition of a week's date range and position (R-04).
	 *
	 * @var WeekLabel
	 */
	private WeekLabel $week_label;

	/**
	 * The heading level of this render's title, which its course cards share; sections and prompt
	 * subjects descend from it. Reset by render() on every call: the renderer is shared.
	 *
	 * @var int
	 */
	private int $base_level = HeadingLevel::DEFAULT_LEVEL;

	/**
	 * The week a student's deep link named that their course has not reached, recorded by
	 * resolve_view_date() when it clamps the anchor date to today (R2-10).
	 *
	 * @var array{course_id:int, week:int, opens:string}|null
	 */
	private ?array $deferred_week = null;

	/**
	 * Constructor.
	 *
	 * @param TimelineService    $timeline_service Timeline service.
	 * @param PromptService      $prompt_service   Prompt service.
	 * @param PromptRenderer     $prompt_renderer  Prompt renderer.
	 * @param NavigationRenderer $nav_renderer     Navigation renderer.
	 */
	public function __construct(
		TimelineService $timeline_service,
		PromptService $prompt_service,
		PromptRenderer $prompt_renderer,
		NavigationRenderer $nav_renderer
	) {
		$this->timeline_service = $timeline_service;
		$this->prompt_service   = $prompt_service;
		$this->prompt_renderer  = $prompt_renderer;
		$this->nav_renderer     = $nav_renderer;
		$this->week_label       = new WeekLabel( $timeline_service );
	}

	/**
	 * Render student guidance shortcode output.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string Rendered HTML.
	 */
	public function render( array $atts ): string {
		// PERFORMANCE: Enqueue assets only when shortcode is rendered.
		$this->ensure_frontend_assets();
		$pairs = [
			'course_id'          => 0,
			'show_history'       => false,
			'show_trainer_notes' => false,
			'week'               => 0, // Allow viewing specific week via URL parameter.
			'heading'            => 'true', // h2 (default) to h6 places the title in the page outline; "none" (or "false") suppresses it when the page already has one.
		];
		$atts  = shortcode_atts( $pairs, $atts, 'dhcc_student' );

		// The title's level; the cards, sections and prompt subjects below it descend from it.
		// With no title of its own the cards keep the level the title would have had.
		$this->base_level = HeadingLevel::parse( $atts['heading'] ) ?? HeadingLevel::DEFAULT_LEVEL;

		// Check for week parameter in URL.
		$requested_week = isset( $_GET['dhcc_week'] ) ? absint( wp_unslash( $_GET['dhcc_week'] ) ) : ( (int) $atts['week'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Frontend URL navigation parameter; nonces are not appropriate for public read-only week navigation.

		$course_id = $this->resolve_course_id( $atts );

		// If no course_id specified, show guidance for all enrolled courses.
		if ( ! $course_id ) {
			return $this->render_all_enrolled_courses( $atts, $requested_week );
		}

		// UXR-001: distinguish a logged-out visitor (needs a login CTA — e.g. an email
		// deep-link) from a logged-in non-enrolled student (needs the "not enrolled"
		// notice; a login link would be useless to them). is_student_enrolled() returns
		// false for both, so this split must happen first — mirroring the no-course_id
		// branch (render_all_enrolled_courses) and the trainer / email-prefs renderers.
		// Without it, a logged-out visitor on /[dhcc_student course_id=X]/ dead-ended on
		// "You are not enrolled" with no login path (and the course's existence leaked).
		if ( ! is_user_logged_in() ) {
			return $this->render_logged_out_notice();
		}

		// D-8: administrators and the course's trainers may read ahead (see $display_week below).
		// user_is_trainer_for_course() covers administrators and course-membership trainers (D0029).
		$can_see_ahead = AjaxSecurity::user_is_trainer_for_course( get_current_user_id(), (int) $course_id );

		// Security fix CRIT-004: verify the viewer is enrolled in this course. PHP-101: the course's
		// trainers and administrators are admitted too — they already read every audience of it
		// through [dhcc_trainer_edit], and the read-ahead / Rolling fallback below exist for them.
		if ( ! $can_see_ahead && ! $this->is_student_enrolled( get_current_user_id(), $course_id ) ) {
			return $this->render_notice(
				esc_html( CourseHelper::labels()['not_enrolled'] ) . $this->own_guidance_pointer(),
				'error'
			);
		}

		// Resolve course title — native mode: course_id is a class ID, not a WP post ID.
		$provider   = Providers\LmsProviderRegistry::active();
		$uses_posts = $provider && $provider->uses_post_objects();

		if ( $uses_posts ) {
			$course = get_post( $course_id );
			if ( ! $course ) {
				return $this->render_notice(
					sprintf(
						CourseHelper::labels()['id_not_found'],
						$course_id
					),
					'error'
				);
			}
			$course_title = $course->post_title;
			$course_ctx   = $course;
		} else {
			$course_title = null;
			foreach ( $provider?->get_courses() ?? [] as $c ) {
				if ( (int) $c['id'] === $course_id ) {
					$course_title = (string) ( $c['title'] ?? '' );
					break;
				}
			}
			if ( null === $course_title ) {
				return $this->render_notice(
					sprintf(
						CourseHelper::labels()['id_not_found'],
						$course_id
					),
					'error'
				);
			}
			$course_ctx = new CourseRef( $course_id, $course_title );
		}

		$this->ensure_frontend_assets();

		$timeline = $this->timeline_service->get_active_timeline( $course_id );
		if ( ! $timeline ) {
			// R2-6: distinguish "starts later" from "doesn't exist".
			$upcoming = $this->timeline_service->get_upcoming_timeline( $course_id );
			if ( $upcoming ) {
				return $this->render_notice(
					sprintf(
						CourseHelper::labels()['guidance_begins'],
						date_i18n( get_option( 'date_format' ), strtotime( $upcoming['start_date'] ) )
					),
					'info'
				);
			}
			return $this->render_notice(
				CourseHelper::labels()['no_timeline'],
				'warning'
			);
		}

		// PHP-13: the week comes from the ONE student-week reader (Rolling → the viewer's own
		// enrolment date; Fixed → the course timeline) so this page cannot drift from dispatch,
		// the all-courses view and the AJAX/REST paths.
		$current_week = $this->timeline_service->calculate_student_week( $timeline, get_current_user_id(), current_time( 'mysql' ) );
		if ( $can_see_ahead && $current_week < 1 && TimelineService::is_rolling( $timeline ) ) {
			// A viewer who may see ahead but has no enrolment of their own (administrator / course
			// trainer) has no personal Rolling start: calculate_student_week() returns 0 for them.
			// A Rolling class has no course-level week (each student counts from their own
			// enrolment, and the timeline's start date is only when the class was created), so the
			// preview reads as a just-enrolled student's: week 1 (R-35 O12). The viewer reads ahead
			// with ?dhcc_week as before.
			$current_week = 1;
		}

		// R-3: clamp the displayed week to the last scheduled week so the heading, week-nav,
		// and progress bar agree. calculate_week_number() has no upper bound, so after the last
		// day of a fixed N-week timeline it returns N+1 while the bar clamps to "N of N". A
		// rolling timeline is open-ended (get_total_weeks() = 0) → no cap.
		$total_weeks = TimelineService::get_total_weeks( $timeline );
		if ( $total_weeks > 0 ) {
			$current_week = min( $current_week, $total_weeks );
		}
		// D-8: students cannot read ahead. A requested week (?dhcc_week or the `week` attribute) is
		// capped at the viewer's current week, mirroring the all-courses view (resolve_view_date())
		// and NavigationRenderer's restrict_future. Course trainers and administrators are exempt.
		$display_week = $requested_week > 0 ? ( $can_see_ahead ? $requested_week : min( $requested_week, $current_week ) ) : $current_week;
		if ( $total_weeks > 0 ) {
			$display_week = min( $display_week, $total_weeks );
		}
		$display_week = max( 1, $display_week );

		$user = wp_get_current_user();

		// R3-03: the ONE context builder every surface that renders prompt text uses (emails,
		// search, this page), so the page honours every token the editor advertises. It gets the
		// course already resolved above (the post, or a CourseRef carrying the class title), so
		// it does not look the name up again.
		$context = PlaceholderHelper::build_context( $user, $course_ctx, $display_week );
		if ( '' === (string) $context['student_name'] ) {
			$context['student_name'] = __( 'Learner', 'dantian-course-cadence' );
		}

		$sections = [];

		// A11Y-2: lead the single-course view with a course-name <h2> mirroring the
		// multi-course card header, so the document outline runs page <h1> -> course
		// <h2> -> section <h3> with no skipped heading level (WCAG 1.3.1). Reuses the
		// existing .dcc-course-card__header styling, so there is no CSS change.
		// R-10: a Fixed class also states where the student is ("Week 2 of 17") as visible text, the
		// same indicator and WeekLabel string the weekly page's course card prints; before, the total
		// lived only in the progress bar's aria-label. A Rolling class has no total, and its tracker
		// below already says "Currently at Week N", so the week is stated once.
		$week_indicator = TimelineService::is_rolling( $timeline )
			? ''
			: sprintf(
				'<span class="dcc-course-card__week-indicator">%s</span>',
				esc_html( WeekLabel::position( $timeline, $current_week ) )
			);
		$course_heading = sprintf(
			'<div class="dcc-course-card__header">%s%s</div>',
			HeadingLevel::wrap( $this->base_level, esc_html( $course_title ), 'dcc-course-card__title' ),
			'' !== $week_indicator ? sprintf( '<span class="dcc-course-card__week">%s</span>', $week_indicator ) : ''
		);
		$sections[]     = $course_heading;

		// R-04: the nav names the week in the weekly page's words ("This week (range)"), the range
		// coming from the one WeekLabel reader. A Rolling week is counted from the viewer's own
		// enrolment; with none (a previewing administrator / trainer) the range is unknown and the
		// nav states no dates rather than inventing them.
		$enrollment_date = TimelineService::is_rolling( $timeline )
			? $this->timeline_service->enrollment_date( get_current_user_id(), $course_id )
			: null;
		$week_range      = $this->week_label->range( $timeline, $display_week, $enrollment_date );

		// R2-10: a student's link to a week their course has not reached shows the current week (above);
		// say so, and say when the requested week opens, rather than ignoring the link silently.
		$deferred_notice = '';
		if ( ! $can_see_ahead && $requested_week > $current_week && ( $total_weeks < 1 || $requested_week <= $total_weeks ) ) {
			$opens_on = $this->timeline_service->week_start_date( $timeline, $requested_week, $enrollment_date );
			if ( $opens_on && ( ! TimelineService::is_rolling( $timeline ) || null !== $enrollment_date ) ) {
				$deferred_notice = $this->deferred_week_notice( $course_title, $requested_week, $opens_on->format( 'Y-m-d' ), current_time( 'Y-m-d' ) );
			}
		}
		$sections[] = $deferred_notice;

		// The week nav is built once and reused by the empty-week return below.
		$week_nav        = $this->nav_renderer->render_week_navigation( $course_id, $display_week, $current_week, true, $week_range );
		$current_prompts = $this->prompt_service->get_prompts_for_timeline_week( $timeline['id'], $display_week, 'student' );

		if ( empty( $current_prompts ) ) {
			// R-3: at/after the last scheduled week of a fixed timeline this is course
			// completion, not a gap — say so and point back to the week nav (rendered below)
			// to revisit past guidance, instead of dead-ending on "not available yet".
			$is_complete = $total_weeks > 0 && $current_week >= $total_weeks;
			$notice      = $is_complete
				? $this->render_notice(
					CourseHelper::labels()['end_reached'],
					'success'
				)
				: $this->render_notice( $this->empty_week_message( $timeline, $display_week ), 'info' );
			return sprintf(
				'<div class="dcc-student-guidance">%s%s%s%s%s</div>',
				$course_heading,
				$deferred_notice,
				$week_nav,
				$notice,
				$this->prefs_link()
			);
		}

		// Only the non-empty path shows the progress bar and the search form.
		$sections[] = $week_nav;
		$sections[] = $this->render_progress_bar( $timeline, $current_week );
		$sections[] = $this->nav_renderer->render_search_form( $timeline['id'] );

		$sections[] = $this->render_section(
			sprintf(
				/* translators: %d: week number */
				__( 'Week %d Guidance', 'dantian-course-cadence' ),
				$display_week
			),
			$current_prompts,
			$context
		);

		if ( filter_var( $atts['show_history'], FILTER_VALIDATE_BOOLEAN ) ) {
			$history = $this->render_history( $timeline['id'], $display_week, $context );
			if ( $history ) {
				$sections[] = $history;
			}
		}

		if ( filter_var( $atts['show_trainer_notes'], FILTER_VALIDATE_BOOLEAN ) ) {
			// PHP-100: the 'trainer' read also returns 'both' prompts, which the week section above
			// already rendered — keep strictly trainer-audience prompts so none renders twice.
			$trainer_prompts = PromptService::only_audience(
				$this->prompt_service->get_prompts_for_timeline_week( $timeline['id'], $display_week, 'trainer' ),
				'trainer'
			);
			if ( $trainer_prompts ) {
				$sections[] = $this->render_section( __( 'Trainer Notes', 'dantian-course-cadence' ), $trainer_prompts, $context );
			}
		}

		return sprintf( '<div class="dcc-student-guidance">%s%s</div>', implode( '', $sections ), $this->prefs_link() );
	}

	/**
	 * The student's route to their email preferences, printed at the foot of their guidance page.
	 *
	 * R2-14: the preferences page was reachable only from an email footer. The link follows the
	 * footer's own rule (EmailPrefsLink::url(): the stored page, else the published page hosting
	 * the shortcode) and its wording, and shows whether or not the footer link is switched on:
	 * that setting governs the footer, and the preferences page works either way. No page known,
	 * no link.
	 *
	 * @return string Paragraph markup, or an empty string.
	 */
	private function prefs_link(): string {
		$url = EmailPrefsLink::url();
		if ( '' === $url ) {
			return '';
		}

		return sprintf(
			'<p class="dcc-student-prefs-link"><a href="%s">%s</a></p>',
			esc_url( $url ),
			esc_html__( 'Manage your email preferences', 'dantian-course-cadence' )
		);
	}

	/**
	 * The notice for a displayed week that has no guidance.
	 *
	 * A Rolling class is open-ended, so nothing clamps a requested week to its length: a week past
	 * the last one with prompts says where the guidance runs to (provider vocabulary) instead of
	 * "not available yet", which reads as content that is still to come (R-35 O12). A week inside
	 * the range, or any week of a Fixed class, keeps "not available yet".
	 *
	 * @param array $timeline     Timeline row.
	 * @param int   $display_week Week being shown.
	 * @return string Plain-text notice.
	 */
	private function empty_week_message( array $timeline, int $display_week ): string {
		if ( TimelineService::is_rolling( $timeline ) ) {
			$last_week = $this->prompt_service->get_max_week_number( (int) $timeline['id'] );
			if ( $last_week > 0 && $display_week > $last_week ) {
				return sprintf( CourseHelper::labels()['guidance_runs_to'], $last_week );
			}
		}

		return __( 'Guidance for this week is not available yet.', 'dantian-course-cadence' );
	}

	/**
	 * Render section.
	 *
	 * @param string $heading Heading.
	 * @param array  $prompts Prompts.
	 * @param array  $context Context.
	 */
	private function render_section( string $heading, array $prompts, array $context ): string {
		// The section heading sits one level below the course title, and each prompt subject one
		// below the section heading, so the outline never skips a level.
		$section_level = HeadingLevel::below( $this->base_level );
		$items         = $this->prompt_renderer->render( $prompts, $context, false, '', HeadingLevel::below( $section_level ) );

		return sprintf(
			'<section class="dcc-guidance-section">
                %s
                %s
            </section>',
			HeadingLevel::wrap( $section_level, esc_html( $heading ) ),
			$items
		);
	}

	/**
	 * Render a visual progress bar showing course timeline progression.
	 *
	 * @param array $timeline Timeline.
	 * @param int   $current_week Current week.
	 */
	private function render_progress_bar( array $timeline, int $current_week ): string {
		$start = \DateTime::createFromFormat( 'Y-m-d H:i:s', $timeline['start_date'] );
		$end   = \DateTime::createFromFormat( 'Y-m-d H:i:s', $timeline['end_date'] );

		if ( ! $start || ! $end ) {
			return '';
		}

		// FR-2: rolling timelines are open-ended (stored with a far-future sentinel
		// end date), so "total weeks" and a completion percentage are meaningless —
		// the bar previously read e.g. "Week 1 of 3838 (0%)". Show the current week
		// alone, with no denominator and no misleading 0% bar.
		if ( TimelineService::is_rolling( $timeline ) ) {
			return sprintf(
				'<div class="dcc-progress-bar dcc-progress-bar--rolling">
                <span class="dcc-progress-bar__label">%1$s</span>
            </div>',
				esc_html( WeekLabel::position( $timeline, $current_week ) )
			);
		}

		// R-3: same total-weeks boundary the render() clamp uses (one formula, no drift).
		$total_weeks = TimelineService::get_total_weeks( $timeline );
		$clamped     = min( $current_week, $total_weeks );
		$percentage  = (int) round( ( $clamped / $total_weeks ) * 100 );

		return sprintf(
			'<div class="dcc-progress-bar" role="progressbar" aria-valuenow="%1$d" aria-valuemin="0" aria-valuemax="100" aria-label="%2$s">
                <div class="dcc-progress-bar__track">
                    <div class="dcc-progress-bar__fill" style="--dcc-progress:%1$d"></div>
                </div>
            </div>',
			$percentage,
			esc_attr(
				sprintf(
					CourseHelper::labels()['progress_aria'],
					$clamped,
					$total_weeks,
					$percentage
				)
			)
		);
	}

	/**
	 * Render history.
	 *
	 * @param int   $timeline_id Timeline ID.
	 * @param int   $current_week Current week.
	 * @param array $context Context.
	 */
	private function render_history( int $timeline_id, int $current_week, array $context ): string {
		// PERF-5: fetch every prior week's prompts in ONE batched query instead of a
		// query per week. Build the (timeline, week, 'student') pairs for weeks 1..N-1…
		$pairs = [];
		for ( $week = $current_week - 1; $week >= 1; $week-- ) {
			$pairs[] = [
				'timeline_id' => $timeline_id,
				'week'        => $week,
				'audience'    => 'student',
			];
		}

		$prompts_map = $pairs ? $this->batch_load_prompts( $pairs ) : [];

		$sections = '';
		for ( $week = $current_week - 1; $week >= 1; $week-- ) {
			// Merge the 'student' + 'both' audience groups for the week — the same set
			// the single-query get_prompts_for_timeline_week( …, 'student' ) returned —
			// then re-order by day_offset so the rendered order is unchanged.
			$prompts = array_merge(
				$prompts_map[ $timeline_id . '_' . $week . '_student' ] ?? [],
				$prompts_map[ $timeline_id . '_' . $week . '_both' ] ?? []
			);
			if ( empty( $prompts ) ) {
				continue;
			}
			usort(
				$prompts,
				static fn( $a, $b ) => (int) ( $a['day_offset'] ?? 0 ) <=> (int) ( $b['day_offset'] ?? 0 )
			);

			$sections .= $this->render_section(
				sprintf(
					/* translators: %d: week number */
					__( 'Week %d Summary', 'dantian-course-cadence' ),
					$week
				),
				$prompts,
				array_merge( $context, [ 'week_number' => (string) $week ] )
			);
		}

		if ( empty( $sections ) ) {
			return '';
		}

		// Collapsible prior-weeks history as a native <details>/<summary> disclosure:
		// collapsed by default, keyboard-operable, and fully functional with no JS
		// (progressive-enhancement / WCAG correct — the browser owns the toggle and
		// aria-expanded). Each render emits its OWN <details>, so multiple
		// [dhcc_student] blocks on one page toggle independently. Both summary labels
		// are server-rendered and translated; CSS swaps them on the [open] state —
		// no script, no i18n island entry. (Replaced the dcc-history-toggle module.)
		return sprintf(
			'<details class="dcc-history"><summary class="dcc-history-summary"><span class="dcc-history-label dcc-history-label--show">%1$s</span><span class="dcc-history-label dcc-history-label--hide">%2$s</span></summary><div class="dcc-history-group">%3$s</div></details>',
			esc_html__( 'Show history', 'dantian-course-cadence' ),
			esc_html__( 'Hide history', 'dantian-course-cadence' ),
			$sections
		);
	}

	/**
	 * Batch load each course's display timeline: at most three batched reads, whatever the
	 * number of courses (PERFORMANCE: no per-course query).
	 *
	 * @since 1.0.0
	 *
	 * @param array $course_ids Array of course IDs.
	 * @return array Map of course_id => timeline array.
	 */
	private function batch_load_timelines( array $course_ids ): array {
		// LMS-01: the one display-timeline rule (active, else nearest upcoming, else the latest,
		// ended) as of now, so this view shows the timeline the single-course page and the
		// dispatch use, never a later-scheduled one. Courses with no timeline are omitted.
		return array_map(
			static fn( array $resolution ): array => $resolution['timeline'],
			$this->timeline_service->resolve_display_timelines( $course_ids )
		);
	}

	/**
	 * Batch load prompts for multiple timeline/week combinations.
	 * PERFORMANCE OPTIMIZATION: Eliminates N queries for N timelines.
	 *
	 * @since 1.0.0
	 *
	 * @param array $timeline_week_pairs Array of ['timeline_id' => int, 'week' => int, 'audience' => string] arrays.
	 * @return array Map with keys like "timeline_id_week_audience" => prompts array.
	 */
	private function batch_load_prompts( array $timeline_week_pairs ): array {
		// PHP-3: raw table read relocated to the repository layer. Semantics unchanged —
		// map keyed "{timeline_id}_{week_number}_{audience}"; audience matches self OR 'both'.
		return $this->prompt_service->get_prompts_for_timeline_weeks( $timeline_week_pairs );
	}

	/**
	 * Render the logged-out gate notice with a login link (R-5).
	 *
	 * Delegates to the shared BaseShortcodeRenderer::render_login_gate() (R-2) —
	 * see that method's docblock for the login-URL / escaping rationale.
	 *
	 * @return string Notice HTML including a login link.
	 */
	private function render_logged_out_notice(): string {
		return $this->render_login_gate( __( 'Please log in to view your guidance.', 'dantian-course-cadence' ) );
	}

	/**
	 * The " View your guidance" link a non-member of this class is offered, or '' when the
	 * student guidance page is unknown (PageLink: the setting, else the hosting page) or is the
	 * page already being viewed, where the link would lead nowhere new (R-18d).
	 *
	 * @return string Leading-space-prefixed link markup, or an empty string.
	 */
	private function own_guidance_pointer(): string {
		$student_page = PageLink::url( 'student' );
		if ( '' === $student_page ) {
			return '';
		}

		// Compare paths only: host, scheme and query string differ between a stored URL and the request.
		$path = static fn( string $url ): string => untrailingslashit( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		if ( $path( $student_page ) === $path( add_query_arg( [], false ) ) ) {
			return '';
		}

		return sprintf(
			' <a href="%s">%s</a>',
			esc_url( $student_page ),
			esc_html__( 'View your guidance', 'dantian-course-cadence' )
		);
	}

	/**
	 * Render all enrolled courses.
	 *
	 * @param array $atts Atts.
	 * @param int   $requested_week Requested week.
	 */
	private function render_all_enrolled_courses( array $atts, int $requested_week ): string {
		$user_id  = get_current_user_id();
		$provider = Providers\LmsProviderRegistry::active();
		if ( ! $user_id ) {
			return $this->render_logged_out_notice();
		}

		// Cache enrolled courses (provider-agnostic) via CacheService so the list
		// is invalidated on enrolment change, not just by TTL (PERF-C).
		$enrolled_courses = ( new CacheService() )->get_user_enrolled_courses(
			$user_id,
			fn() => $this->get_enrolled_courses_for_user( $user_id )
		);

		if ( empty( $enrolled_courses ) ) {
			// FR-1 (ruling Q3): an administrator with no enrolments gets the read-only "Preview as"
			// view. The capability is checked here, on every render, before the param is read.
			if ( AdminPreview::may_preview() ) {
				return $this->render_admin_preview( $atts, $requested_week );
			}

			// UXR2-012: a trainer who opened the student page gets a role-aware pointer, not a
			// dead-end "not enrolled" (a student gets that notice, with a next step: F-02).
			$labels = CourseHelper::labels();
			// A Subscriber who authors a course (no instructor role) is still told they are a trainer.
			$key    = CourseHelper::is_trainer( $user_id ) ? 'trainer_on_student_page' : 'not_enrolled_any';
			$notice = $labels[ $key ] ?? $labels['not_enrolled_any'];
			// R-23b: when the trainer editor page is configured, or a published page hosts it (M-1),
			// the pointer links to it (the mirror of the trainer page's student-page pointer).
			// Neither: the plain sentence.
			$trainer_page = PageLink::url( 'trainer' );
			if ( 'trainer_on_student_page' === $key && '' !== $trainer_page && isset( $labels['trainer_on_student_page_linked'] ) ) {
				$notice = sprintf( $labels['trainer_on_student_page_linked'], esc_url( $trainer_page ) );
			}
			return $this->render_notice( $notice, 'info' );
		}

		return $this->render_courses_page( $enrolled_courses, $atts, $requested_week, $user_id );
	}

	/**
	 * The weekly page: the shared date navigation and search, then one card per course at its own
	 * week for the viewed date (TL-1).
	 *
	 * The ONE renderer of that page. A student reaches it with their enrolled courses and their own
	 * id; the administrator "Preview as" view (ruling N3, R-02) reaches it with the one previewed
	 * course and principal 0, so the preview is the page the student reads and not a different one.
	 * Principal 0 means "no student": no enrolment dates are read (a Rolling timeline counts from
	 * its own start date) and the placeholders resolve for an anonymous learner.
	 *
	 * @param array<int, array{id:int, title:string}> $enrolled_courses The courses to show.
	 * @param array                                   $atts             Shortcode attributes (already merged with their defaults).
	 * @param int                                     $requested_week   Requested ordinal week (0 when absent).
	 * @param int                                     $principal_id     The student the page is rendered for, or 0 for a preview.
	 * @return string Rendered HTML.
	 */
	private function render_courses_page( array $enrolled_courses, array $atts, int $requested_week, int $principal_id ): string {
		$provider = Providers\LmsProviderRegistry::active();
		$today    = current_time( 'Y-m-d' );

		$this->ensure_frontend_assets();

		$course_ids = array_column( $enrolled_courses, 'id' );

		// OPTIMIZATION: Batch load all timelines for these courses.
		$timeline_map = $this->batch_load_timelines( $course_ids );

		// TL-1: resolve the enrolment anchors ONCE — the rolling-timeline branch needs
		// them both to pick the viewed date and to resolve each card's week, and
		// get_enrollment_date() is a provider round-trip per course.
		$rolling_ids = [];
		foreach ( $enrolled_courses as $course ) {
			$timeline = $timeline_map[ $course['id'] ] ?? null;
			if ( $principal_id > 0 && $timeline && TimelineService::is_rolling( $timeline ) ) {
				$rolling_ids[] = (int) $course['id'];
			}
		}

		$enrollment_dates = [];
		if ( $provider && ! empty( $rolling_ids ) && method_exists( $provider, 'get_enrollment_dates_for_user' ) ) {
			// PERF-08d: a provider that can read one user across many courses does it in one
			// query (feature-detected, not on the interface). Courses with no active enrolment
			// stay null, exactly as the single read returned.
			$user_dates = $provider->get_enrollment_dates_for_user( $principal_id, $rolling_ids );
			foreach ( $rolling_ids as $rolling_id ) {
				$enrollment_dates[ $rolling_id ] = $user_dates[ $rolling_id ] ?? null;
			}
		} else {
			foreach ( $rolling_ids as $rolling_id ) {
				$enrollment_dates[ $rolling_id ] = $provider?->get_enrollment_date( $principal_id, $rolling_id );
			}
		}

		// TL-1: the page is anchored to a CALENDAR DATE, never to a shared ordinal week.
		$view_date = $this->resolve_view_date( $today, $requested_week, $timeline_map, $enrollment_dates );
		$deferred  = $this->deferred_week;

		// M-3: with exactly ONE timeline on the page there is no cross-subject weekday to reconcile, so
		// the course's own week windows are the shared coordinate (the weekly email's `?dhcc_week=N` link
		// already lands on them). Several timelines keep the TL-1 calendar-date stepping.
		// TUT-F03: several timelines → the page-wide window is no course's week, so the header
		// states no range and each active card states its own week's range instead.
		$several_timelines = count( $timeline_map ) > 1;
		$week_steps        = null;
		if ( 1 === count( $timeline_map ) ) {
			$only_id    = (int) array_key_first( $timeline_map );
			$week_steps = $this->single_timeline_window( $timeline_map[ $only_id ], $view_date, $today, $enrollment_dates[ $only_id ] ?? null );
			if ( $week_steps ) {
				$view_date = $week_steps['start'];
			}
		}

		// First pass: each subject resolves ITS OWN week for the viewed date.
		$course_data      = [];
		$upcoming_courses = [];
		$finished_courses = [];
		$earliest_start   = null;

		foreach ( $enrolled_courses as $course ) {
			if ( ! isset( $timeline_map[ $course['id'] ] ) ) {
				continue;
			}

			$timeline        = $timeline_map[ $course['id'] ];
			$enrollment_date = $enrollment_dates[ (int) $course['id'] ] ?? null;

			// Track the earliest anchor so "Previous Week" stops where guidance starts.
			$anchor = ( $enrollment_date && TimelineService::is_rolling( $timeline ) )
				? $enrollment_date
				: ( $timeline['start_date'] ?? '' );
			if ( $anchor ) {
				$anchor_date = substr( (string) $anchor, 0, 10 );
				if ( null === $earliest_start || $anchor_date < $earliest_start ) {
					$earliest_start = $anchor_date;
				}
			}

			$week = $this->timeline_service->calculate_week_number( $timeline, $view_date, $enrollment_date );

			if ( $week < 1 ) {
				// R2-6: timeline exists but hasn't started as at the viewed date —
				// tell the student when it begins rather than silently hiding the
				// course (or, worse, rendering week-1 content early as before).
				$upcoming_courses[] = [
					'course'   => $course,
					'timeline' => $timeline,
				];
				continue;
			}

			$total_weeks = TimelineService::get_total_weeks( $timeline );

			if ( TimelineService::has_ended( $timeline, $view_date ) ) {
				// TL-1: a closed-out series must say WHEN it finished. Previously it kept
				// counting past its own end date (ASC: nine S1 subjects all reading
				// "week 25 of 19") and rendered "No guidance is scheduled for Week 25 of
				// this subject yet" — which reads as missing content, not as completion.
				$finished_courses[] = [
					'course'      => $course,
					'timeline'    => $timeline,
					'total_weeks' => $total_weeks,
				];
				continue;
			}

			// TL-1: the clamp the single-course branch has always applied (R-3) but this
			// branch never did — without it a subject reports a week past its own length.
			if ( $total_weeks > 0 ) {
				$week = min( $week, $total_weeks );
			}

			// TUT-F03: the course's own week window holding the viewed date (null inside a
			// break, or when the week models disagree: the card then states no range).
			$own_window = $several_timelines
				? $this->single_timeline_window( $timeline, $view_date, $today, $enrollment_date )
				: null;

			$course_data[] = [
				'course'      => $course,
				'timeline'    => $timeline,
				'week'        => $week,
				'total_weeks' => $total_weeks,
				'break'       => TimelineService::break_at( $timeline, $view_date ),
				'week_start'  => $own_window ? $own_window['start'] : null,
			];
		}

		if ( empty( $course_data ) && empty( $upcoming_courses ) && empty( $finished_courses ) ) {
			return $this->render_notice( __( 'No guidance available at this time.', 'dantian-course-cadence' ), 'info' );
		}

		// OPTIMIZATION: Batch load all prompts for each course's resolved week upfront.
		$timeline_week_pairs = [];
		foreach ( $course_data as $data ) {
			$timeline_week_pairs[] = [
				'timeline_id' => $data['timeline']['id'],
				'week'        => $data['week'],
				'audience'    => 'student',
			];
		}

		$prompts_map = $timeline_week_pairs ? $this->batch_load_prompts( $timeline_week_pairs ) : [];

		// Build the shared DATE navigation for the header. R-04: a range is printed only when it is a
		// real timeline week (WeekLabel's definition): with one timeline that is a running week
		// (`$week_steps`), never today's 7-day window above a class that has not started, has ended,
		// or is on a break. A page holding only upcoming cards has no week to name, so it gets no
		// "This week" nav: each upcoming card already says when its guidance begins.
		$shared_nav = ( ! empty( $course_data ) || ! empty( $finished_courses ) )
			? $this->nav_renderer->render_shared_date_navigation(
				$view_date,
				$today,
				$earliest_start ?? $view_date,
				$week_steps ? [
					'prev' => $week_steps['prev'],
					'next' => $week_steps['next'],
				] : null,
				! $several_timelines && null !== $week_steps
			)
			: '';

		// Build the shared search form covering EVERY enrolled timeline — including
		// finished ones, so a student can still search back into a completed subject.
		$all_timeline_ids = array_map( static fn( $t ) => (int) $t['id'], array_values( $timeline_map ) );
		$shared_search    = $this->nav_renderer->render_multi_search_form( $all_timeline_ids );

		// Render output — shared header with single navigation + search, then course cards.
		// Suppress the shortcode's own title when heading="false" (the host page title already names the
		// view). M-5: the theme supplies the page's <h1>, so the title is an <h2> like every sibling
		// shortcode (course cards stay h2 beside it, sections h3, prompts h4).
		$title_level  = HeadingLevel::parse( $atts['heading'] ?? 'true' );
		$heading_html = null !== $title_level
			? HeadingLevel::wrap( $title_level, esc_html__( 'Your Learning Guidance', 'dantian-course-cadence' ), 'dcc-guidance-title' )
			: '';
		$output       = '<div class="dcc-all-courses-guidance">';
		$output      .= sprintf(
			'<header class="dcc-guidance-header">
                %s
                %s
                %s
            </header>',
			$heading_html,
			$shared_nav,
			$shared_search
		);

		$has_content = false;
		$user        = $principal_id > 0 ? wp_get_current_user() : null;

		// R2-10: a link to a week this course has not reached shows the current week; say when the
		// named week opens. Only a course that is rendering its current week can honestly say
		// "here is this week's guidance" (an upcoming or finished course has its own card message).
		if ( $deferred && in_array( $deferred['course_id'], array_map( static fn( $data ) => (int) $data['course']['id'], $course_data ), true ) ) {
			$deferred_title = '';
			foreach ( $enrolled_courses as $course ) {
				if ( (int) $course['id'] === $deferred['course_id'] ) {
					$deferred_title = (string) $course['title'];
				}
			}
			$output .= $this->deferred_week_notice( $deferred_title, $deferred['week'], $deferred['opens'], $today );
		}

		// Subjects with nothing scheduled for the viewed week, named in one line after the cards.
		$quiet_titles = [];

		// Render each course as a distinct card, at ITS OWN week for the viewed date.
		foreach ( $course_data as $data ) {
			try {
				$course      = $data['course'];
				$timeline    = $data['timeline'];
				$week        = $data['week'];
				$total_weeks = $data['total_weeks'];

				// OPTIMIZATION: Use pre-loaded prompts instead of querying per course.
				$prompt_key = sprintf( '%d_%d_student', $timeline['id'], $week );
				$prompts    = $prompts_map[ $prompt_key ] ?? [];

				// Also check for 'both' audience prompts.
				$both_prompt_key = sprintf( '%d_%d_both', $timeline['id'], $week );
				if ( isset( $prompts_map[ $both_prompt_key ] ) ) {
					$prompts = array_merge( $prompts, $prompts_map[ $both_prompt_key ] );
				}

				// R3-03: same context builder as the single-course view, emails and search. The
				// provider row already carries the title, so the card passes it as a CourseRef.
				$course_ref = CourseRef::from_provider_row( $course );
				$context    = $principal_id < 1
					// RF-05: a preview has no student, and the administrator's own name is not the learner's.
					// A rendered page reads as prose, so it takes the labelled sample recipient the trainer
					// page uses, never an empty first or last name ("Week 3 for : ...").
					? PlaceholderHelper::build_sample_context( $course_ref, (int) $week )
					: PlaceholderHelper::build_context( $user, $course_ref, (int) $week );

				// TL-1: date-anchored navigation legitimately reports the SAME week number on
				// consecutive steps through a break — that is what "the week numbering pauses"
				// means. Unexplained, a repeated week reads as a bug or as missing content, so
				// a break is always surfaced by name: as the card's whole message when nothing
				// is scheduled, and as a banner above the guidance when the week does have
				// content (teaching is paused; the week's material is still there to read).
				// The name is trainer-authored text and render_notice() keeps HTML through
				// wp_kses_post(), so it is esc_html()'d into each message (PHP-5): that also
				// neutralises names stored before the REST sanitiser rebuilt meta.
				$on_break   = null !== $data['break'];
				$break_name = $on_break ? trim( (string) ( $data['break']['name'] ?? '' ) ) : '';

				if ( ! empty( $prompts ) ) {
					$week_content = $this->render_section(
						sprintf(
							/* translators: %d: week number */
							__( 'Week %d Guidance', 'dantian-course-cadence' ),
							$week
						),
						$prompts,
						$context
					);

					if ( $on_break ) {
						$week_content = $this->render_notice(
							$break_name
								? sprintf(
									/* translators: %s: break name e.g. "Mid Year Break" */
									__( '%s — teaching is paused this week.', 'dantian-course-cadence' ),
									esc_html( $break_name )
								)
								: __( 'Scheduled break — teaching is paused this week.', 'dantian-course-cadence' ),
							'info'
						) . $week_content;
					}
				} elseif ( $on_break ) {
					$week_content = $this->render_notice(
						$break_name
							? sprintf(
								/* translators: 1: break name e.g. "Mid Year Break", 2: week number */
								__( '%1$s — no guidance is scheduled this week. Week %2$d resumes after the break.', 'dantian-course-cadence' ),
								esc_html( $break_name ),
								$week
							)
							: sprintf(
								/* translators: %d: week number */
								__( 'Scheduled break — no guidance this week. Week %d resumes after the break.', 'dantian-course-cadence' ),
								$week
							),
						'info'
					);
				} else {
					// Nothing scheduled and no break to explain: the subject gets no card of its
					// own. Five cards that each say "no guidance" bury the one that has some, so
					// the subjects are named together once, after the cards (D-72).
					$quiet_titles[] = esc_html( (string) $course['title'] );
					continue;
				}

				// Per-card week. A fixed-period timeline states "Week N of M" in the header (TL-1:
				// total weeks from get_total_weeks(), the formula the clamp and bar use) and gets
				// the visual completion track. Q4 (supersedes UX-2): a rolling timeline is
				// open-ended, so it has no denominator (B-1 / UX-1) and no bar; it shows the
				// single-course view's "Currently at Week N" tracker instead, and no header
				// indicator, so the week is stated once.
				$is_rolling = TimelineService::is_rolling( $timeline );

				$week_indicator = $is_rolling
					? ''
					: sprintf(
						'<span class="dcc-course-card__week-indicator">%s</span>',
						esc_html( WeekLabel::position( $timeline, $week ) )
					);

				$progress_bar = $this->render_progress_bar( $timeline, $week );

				// TUT-F03: the card's own week range (several timelines only), in the format the
				// navigation uses; date_i18n() output is escaped here, at output.
				$week_range = null !== $data['week_start']
					? sprintf(
						'<span class="dcc-course-card__week-range">%s</span>',
						esc_html( NavigationRenderer::format_date_range( new \DateTime( $data['week_start'] ) ) )
					)
					: '';

				$week_meta = '' !== $week_indicator || '' !== $week_range
					? sprintf( '<span class="dcc-course-card__week">%s%s</span>', $week_indicator, $week_range )
					: '';

				$output     .= sprintf(
					'<div class="dcc-course-card" id="dcc-course-%d" data-course-id="%d">
                        <div class="dcc-course-card__header">
                            %s
                            %s
                        </div>
                        %s
                        %s
                    </div>',
					$course['id'],
					$course['id'],
					HeadingLevel::wrap( $this->base_level, esc_html( $course['title'] ), 'dcc-course-card__title' ),
					$week_meta,
					$progress_bar,
					$week_content
				);
				$has_content = true;
			} catch ( Exception $e ) {
				continue;
			}
		}

		if ( [] !== $quiet_titles ) {
			$output .= $this->render_notice(
				wp_sprintf(
					/* translators: %l: the names of the subjects with nothing scheduled, as a list */
					__( 'No guidance is scheduled for: %l.', 'dantian-course-cadence' ),
					$quiet_titles
				),
				'info'
			);
			$has_content = true;
		}

		// R2-6: list courses whose timeline hasn't started yet, with the date.
		foreach ( $upcoming_courses as $upcoming ) {
			$output     .= $this->render_upcoming_course_card( $upcoming['course'], $upcoming['timeline'] );
			$has_content = true;
		}

		// TL-1: closed-out series state WHEN they finished rather than reporting an ever-growing
		// week number. D-73: they share one group after the cards, one line each, so a student
		// at the end of a study period does not scroll past a stack of "Finished" cards.
		if ( [] !== $finished_courses ) {
			$output     .= $this->render_finished_group( $finished_courses );
			$has_content = true;
		}

		// R2-14: a student's own page links to their email preferences; a previewing administrator
		// (principal 0) has no preferences to manage.
		if ( $has_content && $principal_id > 0 ) {
			$output .= $this->prefs_link();
		}

		$output .= '</div>';

		// If no courses had any content, show a message.
		if ( ! $has_content ) {
			return $this->render_notice( __( 'No guidance available at this time.', 'dantian-course-cadence' ), 'info' );
		}

		return $output;
	}

	/**
	 * The read-only "Preview as" view for an administrator with no enrolments (FR-1, ruling Q3).
	 *
	 * No course picked (or one that is not a course with a timeline): the picker. A course picked:
	 * the preview banner and picker, then the weekly page a student of that course reads
	 * (render_courses_page(), principal 0: R-02, ruling N3), which writes nothing. The caller has
	 * checked AdminPreview::may_preview().
	 *
	 * @param array $atts           Shortcode attributes (already merged with their defaults).
	 * @param int   $requested_week Requested ordinal week (0 when absent).
	 * @return string Rendered HTML.
	 */
	private function render_admin_preview( array $atts, int $requested_week ): string {
		$state = AdminPreview::state( $this->timeline_service );
		if ( ! $state['courses'] ) {
			return $this->render_notice( AdminPreview::text( AdminPreview::PAGE_STUDENT, 'none' ), 'info' );
		}

		$chrome = sprintf( '<div class="dcc-admin-preview">%s</div>', AdminPreview::chrome( AdminPreview::PAGE_STUDENT, $state ) );
		if ( ! $state['selected'] ) {
			return $chrome;
		}

		return $chrome . $this->render_courses_page( [ $state['selected'] ], $atts, $requested_week, 0 );
	}

	/**
	 * Resolve the calendar date the all-courses page is anchored to (TL-1).
	 *
	 * Precedence:
	 *  1. `?dhcc_from=Y-m-d` — the canonical, unambiguous anchor the shared nav emits.
	 *  2. `?dhcc_week=N` — a COURSE-SCOPED ordinal (an email deep-link or a search hit).
	 *     It is converted to a date against the course it refers to. `?dhcc_course_id=N`
	 *     names that course; when it is absent but the student has exactly one enrolled
	 *     timeline the course is unambiguous, so it is used.
	 *  3. Today.
	 *
	 * A bare `?dhcc_week=N` from a student with several enrolled subjects is genuinely
	 * ambiguous — week N is a different fortnight in each of them, which is precisely
	 * the defect this change removes. Rather than guess (the old behaviour forced EVERY
	 * subject to week N), it falls through to today. Links the plugin emits now carry
	 * `dhcc_course_id`; only already-delivered emails lack it, and they self-heal.
	 *
	 * Never resolves past today — no-peeking (position-keyed model, DECISIONS 2026-06-11).
	 *
	 * @param string $today            Today's site-local date (Y-m-d).
	 * @param int    $requested_week   Requested ordinal week (0 when absent).
	 * @param array  $timeline_map     course_id => timeline row.
	 * @param array  $enrollment_dates course_id => enrolment date (rolling timelines).
	 * @return string Anchor date (Y-m-d), never later than $today.
	 */
	private function resolve_view_date( string $today, int $requested_week, array $timeline_map, array $enrollment_dates ): string {
		$this->deferred_week = null;

		$clamp = static function ( string $date ) use ( $today ): string {
			return $date > $today ? $today : $date;
		};

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Frontend URL navigation parameter; nonces are not appropriate for public read-only date navigation.
		$raw_from = isset( $_GET['dhcc_from'] ) ? sanitize_text_field( wp_unslash( $_GET['dhcc_from'] ) ) : '';
		if ( '' !== $raw_from ) {
			$parsed = \DateTime::createFromFormat( 'Y-m-d', $raw_from );
			if ( $parsed && $parsed->format( 'Y-m-d' ) === $raw_from ) {
				return $clamp( $raw_from );
			}
		}

		if ( $requested_week < 1 ) {
			return $today;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Frontend URL navigation parameter; nonces are not appropriate for public read-only date navigation.
		$scoped_course = isset( $_GET['dhcc_course_id'] ) ? absint( wp_unslash( $_GET['dhcc_course_id'] ) ) : 0;

		$timeline = null;
		if ( $scoped_course && isset( $timeline_map[ $scoped_course ] ) ) {
			$timeline = $timeline_map[ $scoped_course ];
		} elseif ( ! $scoped_course && 1 === count( $timeline_map ) ) {
			$scoped_course = (int) array_key_first( $timeline_map );
			$timeline      = $timeline_map[ $scoped_course ];
		}

		if ( ! $timeline ) {
			return $today;
		}

		$week_start = $this->timeline_service->week_start_date(
			$timeline,
			$requested_week,
			$enrollment_dates[ $scoped_course ] ?? null
		);

		if ( ! $week_start ) {
			return $today;
		}

		// R3-02: a link to the week whose 7-day window CONTAINS today (the common case — the weekly
		// email's "view online" link) is the current view, so it lands on today's anchor and reads
		// "This week" exactly as opening the guidance directly does, not as an earlier week that
		// merely starts a day before today.
		$start = $week_start->format( 'Y-m-d' );
		$end   = ( clone $week_start )->modify( '+6 days' )->format( 'Y-m-d' );
		if ( $start <= $today && $today <= $end ) {
			return $today;
		}

		// R2-10: the week has not opened yet, so the page falls back to today. Record which week, in
		// which course and when it opens, so the page can say so instead of ignoring the link.
		if ( $start > $today ) {
			$this->deferred_week = [
				'course_id' => $scoped_course,
				'week'      => $requested_week,
				'opens'     => $start,
			];
		}

		return $clamp( $start );
	}

	/**
	 * The notice a student sees when their link named a week that has not opened yet.
	 *
	 * R2-10: the week start is a site-local calendar date (D0009), formatted without a timezone
	 * conversion. A date that is not in the future (the week has opened) yields no notice.
	 *
	 * @param string $course_title Course name.
	 * @param int    $week         Week the link named.
	 * @param string $opens        Site-local date (Y-m-d) the week opens.
	 * @param string $today        Site-local date today (Y-m-d).
	 * @return string Notice HTML, or an empty string.
	 */
	private function deferred_week_notice( string $course_title, int $week, string $opens, string $today ): string {
		$opens_label = $opens > $today ? DateHelper::format_calendar_date( $opens ) : '';
		if ( '' === $opens_label ) {
			return '';
		}

		return $this->render_notice(
			sprintf(
				/* translators: 1: week number, 2: course name, 3: date the week opens. */
				esc_html__( 'Week %1$d of %2$s opens on %3$s. Here is this week\'s guidance.', 'dantian-course-cadence' ),
				$week,
				esc_html( $course_title ),
				esc_html( $opens_label )
			),
			'info'
		);
	}

	/**
	 * The course's own week window around $view_date, for a page that shows a single timeline (M-3).
	 *
	 * Built on the break-aware pair the rest of the plugin uses — calculate_week_number() for the
	 * week and week_start_date() for its first day — so the navigation, the weekly email's
	 * `?dhcc_week=N` link and the guidance below all name the same window.
	 *
	 * Returns null when the date is not inside a plain running week (before the start, after the end,
	 * inside a break, or a Rolling timeline whose enrolment is unknown): the caller then keeps the
	 * calendar-date stepping, which already handles those states.
	 *
	 * @param array       $timeline        Timeline row.
	 * @param string      $view_date       Viewed date (Y-m-d).
	 * @param string      $today           Today's site-local date (Y-m-d).
	 * @param string|null $enrollment_date Student enrolment date (Rolling timelines).
	 * @return array{start: string, prev: string|null, next: string|null}|null First day of the week, and the Previous/Next week starts (null when none).
	 */
	private function single_timeline_window( array $timeline, string $view_date, string $today, ?string $enrollment_date ): ?array {
		if ( TimelineService::is_rolling( $timeline ) && null === $enrollment_date ) {
			return null;
		}

		$week = $this->timeline_service->calculate_week_number( $timeline, $view_date, $enrollment_date );
		if ( $week < 1 || TimelineService::has_ended( $timeline, $view_date ) || null !== TimelineService::break_at( $timeline, $view_date ) ) {
			return null;
		}

		$start = $this->timeline_service->week_start_date( $timeline, $week, $enrollment_date );
		if ( ! $start ) {
			return null;
		}

		// The window must actually hold the viewed date; otherwise the two week models disagree
		// (an unusual break layout) and the calendar-date stepping is the safe reading.
		$start_ymd = $start->format( 'Y-m-d' );
		$end_ymd   = ( clone $start )->modify( '+6 days' )->format( 'Y-m-d' );
		if ( $view_date < $start_ymd || $view_date > $end_ymd ) {
			return null;
		}

		$prev = null;
		if ( $week > 1 ) {
			$before = $this->timeline_service->week_start_date( $timeline, $week - 1, $enrollment_date );
			$prev   = $before ? $before->format( 'Y-m-d' ) : null;
		}

		// No peeking ahead of today, and none past the timeline's last week.
		$next        = null;
		$total_weeks = TimelineService::get_total_weeks( $timeline );
		if ( $total_weeks < 1 || $week < $total_weeks ) {
			$after = $this->timeline_service->week_start_date( $timeline, $week + 1, $enrollment_date );
			if ( $after && $after->format( 'Y-m-d' ) <= $today ) {
				$next = $after->format( 'Y-m-d' );
			}
		}

		return [
			'start' => $start_ymd,
			'prev'  => $prev,
			'next'  => $next,
		];
	}

	/**
	 * Render the one group that lists every finished subject (TL-1, D-73).
	 *
	 * Each line says WHEN the series closed out and how long it ran (a finished subject once kept
	 * counting past its end date and read as missing content). The subject's name links to its
	 * final week through the `dhcc_course_id` + `dhcc_week` deep link the search results and
	 * emails use (D0028), so reviewing a closed subject is one click, not a walk back through
	 * every subject's weeks with Previous Week. Each line keeps the `dcc-course-N` anchor every
	 * weekly-page subject carries.
	 *
	 * @param array<int, array{course: array, timeline: array, total_weeks: int}> $finished Finished subjects.
	 * @return string Group HTML.
	 */
	private function render_finished_group( array $finished ): string {
		$base_url = remove_query_arg( [ 'dhcc_q', 'dhcc_from', 'dhcc_week', 'dhcc_course_id' ] );
		$items    = '';

		foreach ( $finished as $row ) {
			$course_id   = (int) $row['course']['id'];
			$end_ymd     = substr( (string) $row['timeline']['end_date'], 0, 10 );
			$finished_on = date_i18n( get_option( 'date_format' ), strtotime( $end_ymd ) );
			$total_weeks = (int) $row['total_weeks'];

			// The final week by number when the length is known; otherwise the end date itself,
			// which is the last day the subject was running.
			$args = $total_weeks > 0
				? [
					'dhcc_course_id' => $course_id,
					'dhcc_week'      => $total_weeks,
				]
				: [ 'dhcc_from' => $end_ymd ];
			$url  = add_query_arg( $args, $base_url ) . '#dcc-course-' . $course_id;

			$detail = $total_weeks > 0
				? sprintf(
					/* translators: 1: localized end date, 2: total number of weeks the course ran */
					__( 'finished on %1$s after %2$d weeks', 'dantian-course-cadence' ),
					$finished_on,
					$total_weeks
				)
				: sprintf(
					/* translators: %s: localized end date */
					__( 'finished on %s', 'dantian-course-cadence' ),
					$finished_on
				);

			$items .= sprintf(
				'<li class="dcc-finished-subjects__item" id="dcc-course-%1$d" data-course-id="%1$d"><a href="%2$s" class="dcc-finished-subjects__link">%3$s</a> <span class="dcc-finished-subjects__detail">%4$s</span></li>',
				$course_id,
				esc_url( $url ),
				esc_html( (string) $row['course']['title'] ),
				esc_html( $detail )
			);
		}

		return sprintf(
			'<div class="dcc-finished-subjects">%s<p class="dcc-finished-subjects__hint">%s</p><ul class="dcc-finished-subjects__list">%s</ul></div>',
			HeadingLevel::wrap( $this->base_level, esc_html__( 'Finished subjects', 'dantian-course-cadence' ), 'dcc-finished-subjects__title' ),
			esc_html__( 'Open a subject to review its final week. Previous Week steps back from there.', 'dantian-course-cadence' ),
			$items
		);
	}

	/**
	 * Render a card for a course whose timeline has not started yet (R2-6).
	 *
	 * @param array $course   Course row ('id', 'title').
	 * @param array $timeline Timeline row.
	 * @return string Card HTML.
	 */
	private function render_upcoming_course_card( array $course, array $timeline ): string {
		return sprintf(
			'<div class="dcc-course-card dcc-course-card--upcoming" id="dcc-course-%d" data-course-id="%d">
                <div class="dcc-course-card__header">
                    %s
                </div>
                %s
            </div>',
			(int) $course['id'],
			(int) $course['id'],
			HeadingLevel::wrap( $this->base_level, esc_html( (string) $course['title'] ), 'dcc-course-card__title' ),
			$this->render_notice(
				sprintf(
					CourseHelper::labels()['guidance_begins'],
					date_i18n( get_option( 'date_format' ), strtotime( $timeline['start_date'] ) )
				),
				'info'
			)
		);
	}

	/**
	 * Check if student is enrolled in course
	 * Security fix: CRIT-004 - Validates enrollment before showing content
	 *
	 * @param int $user_id User ID.
	 * @param int $course_id Course ID.
	 * @return bool True if enrolled, false otherwise
	 */
	private function is_student_enrolled( int $user_id, int $course_id ): bool {
		if ( ! $user_id || ! $course_id ) {
			return false;
		}

		// Admins always have access.
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		return Providers\LmsProviderRegistry::active()?->is_user_enrolled( $user_id, $course_id ) ?? false;
	}
}
