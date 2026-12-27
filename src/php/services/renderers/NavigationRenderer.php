<?php
/**
 * Renders week navigation, view-mode toggles, and search forms for the
 * frontend guidance shortcodes.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/GuidanceSearchService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/renderers/WeekLabel.php';

/**
 * Navigation renderer.
 */
final class NavigationRenderer {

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
	 * Constructor.
	 *
	 * @param TimelineService $timeline_service Timeline service.
	 * @param PromptService   $prompt_service   Prompt service.
	 */
	public function __construct( TimelineService $timeline_service, PromptService $prompt_service ) {
		$this->timeline_service = $timeline_service;
		$this->prompt_service   = $prompt_service;
	}

	/**
	 * Render a search form for finding prompts across weeks.
	 *
	 * A real GET form first (works without JavaScript, results rendered server-side);
	 * the frontend module intercepts submit and upgrades it to live AJAX search.
	 *
	 * @param int $timeline_id Timeline ID.
	 */
	public function render_search_form( int $timeline_id ): string {
		return $this->render_search_markup(
			sprintf( 'data-timeline-id="%d"', $timeline_id ),
			'dcc-search-' . $timeline_id,
			__( 'Search guidance from this week and earlier', 'dantian-course-cadence' ),
			[ $timeline_id ]
		);
	}

	/**
	 * Render a search form that searches across multiple timelines.
	 *
	 * @param int[] $timeline_ids Array of timeline IDs to search.
	 * @return string Rendered HTML.
	 */
	public function render_multi_search_form( array $timeline_ids ): string {
		$timeline_ids = array_map( 'intval', $timeline_ids );
		$labels       = CourseHelper::labels();

		return $this->render_search_markup(
			sprintf( 'data-timeline-ids="%s"', esc_attr( implode( ',', $timeline_ids ) ) ),
			'dcc-search-all',
			(string) $labels['search_label'],
			$timeline_ids
		);
	}

	/**
	 * Shared search form + results markup.
	 *
	 * Read-only GET search: no nonce is needed (nothing is written, and the results are
	 * scoped to what the signed-in user can already see — the same scoping the AJAX
	 * handler applies, because the results come from the same method).
	 *
	 * @param string $data_attrs   Pre-escaped data-* attribute(s) naming the timeline(s).
	 * @param string $input_id     Search input id.
	 * @param string $label        Visible label text (plain).
	 * @param int[]  $timeline_ids Timelines this form searches.
	 * @return string Rendered HTML.
	 */
	private function render_search_markup( string $data_attrs, string $input_id, string $label, array $timeline_ids ): string {
		$nonce = wp_create_nonce( 'dhcc_guidance_search' );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only GET search; no state change.
		$keyword = isset( $_GET['dhcc_q'] ) && is_string( $_GET['dhcc_q'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['dhcc_q'] ) ) ) : '';
		$results = '' !== $keyword ? $this->render_search_results( $keyword, $timeline_ids ) : '';

		// A GET form replaces the query string, so carry the page's own arguments
		// (e.g. a plain-permalink page_id, the viewed week) through the submit.
		$hidden = '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only GET search; echoing the page's own query args back.
		foreach ( wp_unslash( $_GET ) as $name => $value ) {
			if ( 'dhcc_q' === $name || ! is_string( $name ) || ! is_string( $value ) ) {
				continue;
			}
			$hidden .= sprintf(
				'<input type="hidden" name="%s" value="%s" />',
				esc_attr( sanitize_text_field( $name ) ),
				esc_attr( sanitize_text_field( $value ) )
			);
		}

		return sprintf(
			'<div class="dcc-search-wrapper">
                <form class="dcc-search-form" method="get" %1$s data-nonce="%2$s" role="search" aria-label="%3$s">
                    %4$s
                    <label for="%5$s" class="dcc-search-label">%6$s</label>
                    <input id="%5$s" type="search" name="dhcc_q" value="%7$s" class="dcc-search-input" autocomplete="off" />
                    <button type="submit" class="dcc-search-submit dcc-button dcc-button--secondary dcc-button--small">%8$s</button>
                    <button type="button" class="dcc-search-clear" hidden aria-label="%9$s"><span aria-hidden="true">&times;</span></button>
                </form>
                <div class="dcc-search-results"%10$s>%11$s</div>
            </div>',
			$data_attrs,
			esc_attr( $nonce ),
			esc_attr__( 'Search guidance', 'dantian-course-cadence' ),
			$hidden,
			esc_attr( $input_id ),
			esc_html( $label ),
			esc_attr( $keyword ),
			esc_html__( 'Search', 'dantian-course-cadence' ),
			esc_attr__( 'Clear search', 'dantian-course-cadence' ),
			'' === $results ? ' hidden' : '',
			$results // Built and escaped in render_search_results().
		);
	}

	/**
	 * Server-render the search results for a no-JavaScript GET search.
	 *
	 * Reuses GuidanceSearchService::search() so enrolment, week-cap and audience
	 * scoping are identical to the AJAX path. Signed-out visitors get nothing.
	 *
	 * @param string $keyword      Sanitised keyword.
	 * @param int[]  $timeline_ids Timelines to search.
	 * @return string Escaped HTML (empty when nothing should be shown).
	 */
	private function render_search_results( string $keyword, array $timeline_ids ): string {
		if ( ! is_user_logged_in() ) {
			return '';
		}

		if ( mb_strlen( $keyword ) < 2 ) {
			return sprintf(
				'<p class="dcc-search-error">%s</p>',
				esc_html__( 'Please enter at least 2 characters.', 'dantian-course-cadence' )
			);
		}

		$results = ( new GuidanceSearchService() )->search( $timeline_ids, $keyword, get_current_user_id() );

		if ( empty( $results ) ) {
			return sprintf( '<p class="dcc-search-empty">%s</p>', esc_html__( 'No results in this week or earlier weeks.', 'dantian-course-cadence' ) );
		}

		$base_url = remove_query_arg( [ 'dhcc_q', 'dhcc_from', 'dhcc_week', 'dhcc_course_id' ] );
		$items    = '';

		foreach ( $results as $row ) {
			$url = add_query_arg(
				array_filter(
					[
						'dhcc_course_id' => $row['course_id'],
						'dhcc_week'      => $row['week_number'],
					]
				),
				$base_url
			);

			$course = '' !== $row['course_name']
				? sprintf( '<span class="dcc-search-result-course">%s</span>', esc_html( $row['course_name'] ) )
				: '';

			$items .= sprintf(
				'<li class="dcc-search-result-item"><a href="%s" class="dcc-search-result-link"><span class="dcc-search-result-week">%s</span>%s<span class="dcc-search-result-subject">%s</span></a><p class="dcc-search-result-snippet">%s</p></li>',
				esc_url( $url ),
				sprintf(
					/* translators: %d: week number */
					esc_html__( 'Week %d', 'dantian-course-cadence' ),
					$row['week_number']
				),
				$course,
				esc_html( $row['subject'] ),
				esc_html( $row['snippet'] )
			);
		}

		return sprintf(
			'<p class="dcc-search-summary">%s</p><ul class="dcc-search-results-list" role="list">%s</ul>',
			esc_html(
				sprintf(
					/* translators: %d: number of search results */
					_n( '%d result found.', '%d results found.', count( $results ), 'dantian-course-cadence' ),
					count( $results )
				)
			),
			$items
		);
	}

	/**
	 * Render week navigation.
	 *
	 * A restricted (student) nav reads in the weekly page's words: "This week (range)" for the
	 * current week and "Viewing Week N (range) | Return to Current Week" for an earlier one
	 * (WeekLabel::range() supplies the range; R-04). The unrestricted (trainer) nav keeps
	 * "Week N (Current)", the label the trainer guide documents; for a Rolling timeline, whose students
	 * are each in a week of their own, it names the week shown and claims no current one (R-06).
	 *
	 * @param int         $course_id          Course ID.
	 * @param int         $current_week       Week being viewed.
	 * @param int         $actual_current_week Actual current week.
	 * @param bool        $restrict_future    Restrict future.
	 * @param string|null $week_range         Unescaped date range of the viewed week (student nav); null when unknown.
	 * @param bool        $is_default_landing Whether the viewed week is where the page opens with no week requested, not
	 *                                        one the user navigated to (trainer editor, RF-04). Only read by the unrestricted nav.
	 */
	public function render_week_navigation( int $course_id, int $current_week, int $actual_current_week, bool $restrict_future = false, ?string $week_range = null, bool $is_default_landing = false ): string {
		$base_url  = remove_query_arg( 'dhcc_week' );
		$prev_week = max( 1, $current_week - 1 );
		$next_week = $current_week + 1;

		// Get max scheduled week from timeline to allow navigation to all future weeks. A restricted
		// (student) nav is capped at the actual current week instead, so it never reads the max.
		$max_scheduled_week = $current_week;
		$weeks_vary         = false;
		if ( ! $restrict_future ) {
			$timeline           = $this->timeline_service->get_active_timeline( $course_id );
			$max_scheduled_week = $timeline ? $this->prompt_service->get_max_week_number( $timeline['id'] ) : $current_week;
			$weeks_vary         = $timeline && TimelineService::is_rolling( $timeline );
		}

		$nav_items = [];

		// Previous week button.
		if ( $current_week > 1 ) {
			$prev_url    = add_query_arg( 'dhcc_week', $prev_week, $base_url );
			$nav_items[] = sprintf(
				'<a href="%s" class="dcc-nav-button dcc-nav-prev" aria-label="%s">← %s</a>',
				esc_url( $prev_url ),
				esc_attr__( 'Previous week', 'dantian-course-cadence' ),
				esc_html__( 'Previous Week', 'dantian-course-cadence' )
			);
		}

		// Current week indicator.
		if ( $weeks_vary ) {
			$nav_items[] = sprintf(
				'<span class="dcc-nav-current">%s · %s</span>',
				/* translators: %d: week number */
				esc_html( sprintf( __( 'Week %d', 'dantian-course-cadence' ), $current_week ) ),
				esc_html( WeekLabel::varies_by_student() )
			);
		} elseif ( $current_week === $actual_current_week ) {
			if ( $restrict_future ) {
				$current_label = null !== $week_range
					? sprintf(
						/* translators: %s: date range of the current week, e.g. "10 – 16 August 2026" */
						esc_html__( 'This week (%s)', 'dantian-course-cadence' ),
						esc_html( $week_range )
					)
					: esc_html__( 'This week', 'dantian-course-cadence' );
			} else {
				$current_label = sprintf(
					/* translators: %d: current week number */
					esc_html__( 'Week %d (Current)', 'dantian-course-cadence' ),
					$current_week
				);
			}
			$nav_items[] = sprintf( '<span class="dcc-nav-current">%s</span>', $current_label );
		} else {
			// RF-04: the restricted (student) nav lands on the current week, or the pinned one, when no
			// dhcc_week is present, so the bare URL is its way back. The unrestricted (trainer) nav
			// lands on the next editable week instead, so its way back names the current week.
			if ( $restrict_future ) {
				$current_url  = $base_url;
				$return_label = esc_html__( 'Return to Current Week', 'dantian-course-cadence' );
			} else {
				$current_url  = add_query_arg( 'dhcc_week', $actual_current_week, $base_url );
				$return_label = sprintf(
					/* translators: %d: current week number */
					esc_html__( 'Return to Week %d (Current)', 'dantian-course-cadence' ),
					$actual_current_week
				);
			}
			if ( $restrict_future && null !== $week_range ) {
				$viewing_label = sprintf(
					/* translators: 1: viewed week number, 2: date range of that week, e.g. "3 – 9 August 2026" */
					esc_html__( 'Viewing Week %1$d (%2$s)', 'dantian-course-cadence' ),
					$current_week,
					esc_html( $week_range )
				);
			} elseif ( ! $restrict_future && $is_default_landing ) {
				$viewing_label = sprintf(
					/* translators: %d: week number the trainer editor opened on by default */
					esc_html__( 'Week %d: the first week you can still edit', 'dantian-course-cadence' ),
					$current_week
				);
			} else {
				$viewing_label = sprintf(
					/* translators: %d: currently viewed week number */
					esc_html__( 'Viewing Week %d', 'dantian-course-cadence' ),
					$current_week
				);
			}
			$nav_items[] = sprintf(
				'<span class="dcc-nav-viewing">%s | <a href="%s">%s</a></span>',
				$viewing_label,
				esc_url( $current_url ),
				$return_label
			);
		}

		// Next week button — capped at current week when restrict_future is set.
		$max_forward = $restrict_future ? $actual_current_week : $max_scheduled_week;
		if ( $current_week < $max_forward ) {
			$next_url    = add_query_arg( 'dhcc_week', $next_week, $base_url );
			$nav_items[] = sprintf(
				'<a href="%s" class="dcc-nav-button dcc-nav-next" aria-label="%s">%s →</a>',
				esc_url( $next_url ),
				esc_attr__( 'Next week', 'dantian-course-cadence' ),
				esc_html__( 'Next Week', 'dantian-course-cadence' )
			);
		}

		return sprintf(
			'<nav class="dcc-week-navigation" aria-label="%s">%s</nav>',
			esc_attr__( 'Week navigation', 'dantian-course-cadence' ),
			implode( '', $nav_items )
		);
	}

	/**
	 * Render the shared navigation bar for the multi-course (all-courses) view.
	 *
	 * TL-1: this navigates by CALENDAR DATE (?dhcc_from=Y-m-d), not by an ordinal week
	 * number. An ordinal is not a shared coordinate across enrolled subjects — each
	 * timeline has its own start date AND its own break schedule, so "week 24" is a
	 * different fortnight in every subject. The previous shared-ordinal bar stepped a
	 * single N from the highest current week across all courses, which asked a subject
	 * that started in July for a week that only exists in a subject that started in
	 * February. The calendar date is the one coordinate every subject genuinely shares.
	 *
	 * Steps are 7 days from the ANCHOR DATE (default: today), never from a normalised
	 * Monday — subjects start on different weekdays (ASC: Anatomy Mondays, Clinical
	 * Skill Integration Wednesdays), so normalising to a site week-start would show a
	 * subject its PREVIOUS week on the default "current" view.
	 *
	 * M-3: the 7-day step above exists because a page-wide date must serve subjects that start
	 * on different weekdays. With exactly ONE timeline on the page that reason is gone and the
	 * course's own weeks are the shared coordinate (the weekly email's `?dhcc_week=N` link already
	 * lands on them), so the caller passes the course's neighbouring week starts in $steps and the
	 * Previous and Next links use those instead of stepping from the viewed date.
	 *
	 * TUT-F03: with several timelines the stepped 7-day window is a page coordinate, not any
	 * course's week, so a range here read as every course's week. The caller then passes
	 * $show_range = false and each course card states its own week's range instead; the
	 * indicator still says whether the current or an earlier week is shown.
	 *
	 * @param string                          $view_date     Anchor date being viewed (Y-m-d).
	 * @param string                          $today         Today's site-local date (Y-m-d) — the forward cap.
	 * @param string                          $earliest_date Earliest enrolled timeline start (Y-m-d) — the back cap.
	 * @param array<string, string|null>|null $steps       Explicit 'prev' / 'next' week-start dates (Y-m-d, null for none), or null to step 7 days.
	 * @param bool                            $show_range  Whether the indicator states the viewed window's date range.
	 * @return string Rendered HTML.
	 */
	public function render_shared_date_navigation( string $view_date, string $today, string $earliest_date, ?array $steps = null, bool $show_range = true ): string {
		$base_url = remove_query_arg( [ 'dhcc_from', 'dhcc_week', 'dhcc_course_id' ] );

		$view     = new \DateTime( $view_date );
		$now      = new \DateTime( $today );
		$earliest = new \DateTime( $earliest_date );

		if ( null !== $steps ) {
			$prev = ! empty( $steps['prev'] ) ? new \DateTime( $steps['prev'] ) : null;
			$next = ! empty( $steps['next'] ) ? new \DateTime( $steps['next'] ) : null;
		} else {
			$prev = ( clone $view )->modify( '-7 days' );
			$next = ( clone $view )->modify( '+7 days' );
			$prev = $prev >= $earliest ? $prev : null; // Previous week — available while any enrolled subject had already begun.
			$next = $next <= $now ? $next : null; // Next week — capped at today (no peeking; position-keyed model, DECISIONS 2026-06-11).
		}

		$nav_items = [];

		if ( null !== $prev ) {
			$nav_items[] = sprintf(
				'<a href="%s" class="dcc-nav-button dcc-nav-prev" aria-label="%s">&larr; %s</a>',
				esc_url( add_query_arg( 'dhcc_from', $prev->format( 'Y-m-d' ), $base_url ) ),
				esc_attr__( 'Previous week', 'dantian-course-cadence' ),
				esc_html__( 'Previous Week', 'dantian-course-cadence' )
			);
		}

		// Viewing indicator — carries the date range (unless the caller states it per course,
		// TUT-F03), so the student can see WHICH period they are in rather than an ordinal that
		// means something different in each subject below.
		// The range is esc_html()'d at the point of output: format_date_range() builds it
		// from date_i18n(), whose month/day names come from the active locale's translation
		// files — trusted-ish, but "escape at output, no exceptions" admits no source-based
		// carve-out, and a wrapping esc_html__() on the FORMAT string does not escape the
		// interpolated argument.
		$range = $show_range ? esc_html( self::format_date_range( $view ) ) : '';

		// R3-02: "current" means the viewed 7-day window contains today — not that its anchor is
		// today or later (the anchor of a window that opened yesterday is yesterday).
		$is_current = ( clone $view )->modify( '+6 days' ) >= $now;

		if ( $is_current ) {
			$nav_items[] = sprintf(
				'<span class="dcc-nav-current">%s</span>',
				$show_range
					? sprintf(
						/* translators: %s: date range of the current week, e.g. "10 – 16 August 2026" */
						esc_html__( 'This week (%s)', 'dantian-course-cadence' ),
						$range
					)
					: esc_html__( 'This week', 'dantian-course-cadence' )
			);
		} else {
			$nav_items[] = sprintf(
				'<span class="dcc-nav-viewing">%s | <a href="%s">%s</a></span>',
				$show_range
					? sprintf(
						/* translators: %s: date range of the week being viewed, e.g. "3 – 9 August 2026" */
						esc_html__( 'Viewing %s', 'dantian-course-cadence' ),
						$range
					)
					: esc_html__( 'Viewing an earlier week', 'dantian-course-cadence' ),
				esc_url( $base_url ),
				esc_html__( 'Return to Current Week', 'dantian-course-cadence' )
			);
		}

		if ( null !== $next ) {
			$nav_items[] = sprintf(
				'<a href="%s" class="dcc-nav-button dcc-nav-next" aria-label="%s">%s &rarr;</a>',
				esc_url( add_query_arg( 'dhcc_from', $next->format( 'Y-m-d' ), $base_url ) ),
				esc_attr__( 'Next week', 'dantian-course-cadence' ),
				esc_html__( 'Next Week', 'dantian-course-cadence' )
			);
		} elseif ( ! $is_current ) {
			// Stepping forward would overshoot today but we are still in the past —
			// offer the jump back to now rather than dead-ending the forward control.
			$nav_items[] = sprintf(
				'<a href="%s" class="dcc-nav-button dcc-nav-next" aria-label="%s">%s &rarr;</a>',
				esc_url( $base_url ),
				esc_attr__( 'Current week', 'dantian-course-cadence' ),
				esc_html__( 'Current Week', 'dantian-course-cadence' )
			);
		}

		return sprintf(
			'<nav class="dcc-week-navigation" aria-label="%s">%s</nav>',
			esc_attr__( 'Week navigation', 'dantian-course-cadence' ),
			implode( '', $nav_items )
		);
	}

	/**
	 * Format the 7-day window opening on $start as a localised range.
	 *
	 * Collapses the month when both ends share it ("3 – 9 August 2026" rather than
	 * "3 August 2026 – 9 August 2026").
	 *
	 * Public so a course card can state its own week in the same format as the
	 * navigation (TUT-F03). The result is unescaped: escape it at output.
	 *
	 * @param \DateTime $start First day of the window.
	 * @return string Localised, human-readable range.
	 */
	public static function format_date_range( \DateTime $start ): string {
		$end = ( clone $start )->modify( '+6 days' );

		$same_month = $start->format( 'Y-m' ) === $end->format( 'Y-m' );

		return sprintf(
			/* translators: 1: range start date, 2: range end date */
			_x( '%1$s – %2$s', 'date range', 'dantian-course-cadence' ),
			date_i18n( $same_month ? 'j' : 'j F', $start->getTimestamp() ),
			date_i18n( 'j F Y', $end->getTimestamp() )
		);
	}

	/**
	 * Render view mode toggle.
	 *
	 * @param int    $course_id Course ID.
	 * @param string $current_mode Current mode.
	 */
	public function render_view_mode_toggle( int $course_id, string $current_mode ): string {
		$base_url   = remove_query_arg( [ 'dhcc_week', 'dhcc_view' ] );
		$single_url = add_query_arg( 'dhcc_view', 'single', $base_url );
		$multi_url  = add_query_arg( 'dhcc_view', 'multi', $base_url );

		$single_class = 'single' === $current_mode ? 'dcc-view-toggle-btn dcc-view-active' : 'dcc-view-toggle-btn';
		$multi_class  = 'multi' === $current_mode ? 'dcc-view-toggle-btn dcc-view-active' : 'dcc-view-toggle-btn';

		// The active link is exposed to assistive tech by aria-current alone (WCAG 4.1.2 / 1.3.1); a
		// "(current)" text as well made screen readers say it twice (S12-07). The links are a group
		// named by the "View:" label; the id is suffixed with the course id, unique per toggle on a page.
		$current_attr = ' aria-current="true"';
		$is_single    = 'single' === $current_mode;
		$is_multi     = 'multi' === $current_mode;
		$label_id     = 'dcc-view-toggle-label-' . absint( $course_id );

		return sprintf(
			'<div class="dcc-view-mode-toggle" role="group" aria-labelledby="%1$s">
                <span class="dcc-toggle-label" id="%1$s">%2$s</span>
                <a href="%3$s" class="%4$s" data-mode="single" data-course-id="%5$d"%6$s>%7$s</a>
                <a href="%8$s" class="%9$s" data-mode="multi" data-course-id="%5$d"%10$s>%11$s</a>
            </div>',
			esc_attr( $label_id ),
			esc_html__( 'View:', 'dantian-course-cadence' ),
			esc_url( $single_url ),
			esc_attr( $single_class ),
			absint( $course_id ),
			$is_single ? $current_attr : '',
			esc_html__( 'Week by Week', 'dantian-course-cadence' ),
			esc_url( $multi_url ),
			esc_attr( $multi_class ),
			$is_multi ? $current_attr : '',
			esc_html__( 'All Upcoming', 'dantian-course-cadence' )
		);
	}
}
