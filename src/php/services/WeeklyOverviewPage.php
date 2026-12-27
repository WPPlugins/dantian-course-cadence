<?php
/**
 * Admin submenu page showing all prompts dispatched in a given calendar week
 * across all courses, with year→course cascading filter.
 *
 * @since 1.0.0
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

use DateTime;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/SessionLinkService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/DateHelper.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/AdminPageHelpers.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CronScheduler.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/CourseYearResolver.php';
// R-10: entity noun from the active provider's labels.
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CourseHelper.php';

/**
 * Weekly overview page.
 */
final class WeeklyOverviewPage {

	/**
	 * Host admin page slug for this view's links (set when rendered as a tab).
	 *
	 * @var string
	 */
	private string $host_page_slug = 'dantian-course-cadence';

	/**
	 * Host tab for this view (preserved across the view's own nav/filter links).
	 *
	 * @var string
	 */
	private string $host_tab = '';

	/**
	 * Script Module id used by this view's JS, registered + enqueued by the host
	 * page (Overview). Exposed so the host can enqueue it on the right hook.
	 */
	public const SCRIPT_MODULE = 'dhcc-weekly-overview';

	/**
	 * Register + enqueue the weekly-overview Script Module on the host page.
	 *
	 * Called by the Overview page's enqueue hook so the "Next dispatch" tab's prompt
	 * modal works. (Weekly Overview is no longer its own submenu — it folds into
	 * Overview as a tab, W4.)
	 *
	 * @return void
	 */
	public static function enqueue_module(): void {
		$js_path = 'build/weekly-overview.js';
		wp_register_script_module(
			self::SCRIPT_MODULE,
			plugins_url( $js_path, DHCC_PLUGIN_FILE ),
			[],
			AssetHelper::version( $js_path )
		);
		wp_enqueue_script_module( self::SCRIPT_MODULE );
	}

	/**
	 * Query args that keep the view's own nav/filter links on the host page + tab.
	 *
	 * @return array<string,string>
	 */
	private function host_query_args(): array {
		$args = [ 'page' => $this->host_page_slug ];
		if ( '' !== $this->host_tab ) {
			$args['tab'] = $this->host_tab;
		}
		return $args;
	}

	/**
	 * Render the weekly overview as a tab within a host page (Overview, W4).
	 *
	 * Renders the view body only (no wrap / breadcrumb / H1 — the host supplies
	 * those). All of the view's nav and filter links are kept on the host page +
	 * tab via host_query_args().
	 *
	 * @param string $page_slug Host admin page slug.
	 * @param string $tab       Host tab slug to preserve.
	 * @param bool   $read_only True for the print view: the filter as text, no forms, buttons or dialog.
	 * @return void
	 */
	public function render_within_host( string $page_slug, string $tab = 'week', bool $read_only = false ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'dantian-course-cadence' ), '', [ 'response' => 403 ] );
		}

		$this->host_page_slug = $page_slug;
		$this->host_tab       = $tab;

		$timeline_service = new TimelineService();
		// PERF-006: Use PromptService instead of raw PromptRepository so per-week.
		// prompt results are served from CacheService after the first load.
		$prompt_service = new PromptService();
		$provider       = Providers\LmsProviderRegistry::active();
		$all_courses    = [];
		// PERF-2026-03: build lightweight course objects from provider data
		// ( id + title ) instead of re-hydrating a full WP_Post per course;
		// this page only consumes $course->ID and $course->post_title.
		foreach ( $provider?->get_courses() ?? [] as $c ) {
			$obj             = new \stdClass();
			$obj->ID         = (int) $c['id'];
			$obj->post_title = $c['title'] ?? '';
			$all_courses[]   = $obj;
		}
		// Validated weekday — guards against an empty/invalid dhcc_email_day option,
		// which would otherwise break DateTime::modify( 'last ' ) and the heading copy.
		$dispatch_day = CronScheduler::get_dispatch_day();

		// Determine selected week start date.
		$week_start = $this->resolve_week_start( $dispatch_day );

		// Determine week end (6 days after start).
		$week_end_dt = new DateTime( $week_start );
		$week_end_dt->modify( '+6 days' );
		$week_end = $week_end_dt->format( 'Y-m-d' );

		// --- Year → Course cascading filter (matches CrossCourseDashboard) ---
		// UXR-F2 (closed 2026-09-22): years come from the structured class field via
		// CourseYearResolver (title parse only as the non-native fallback), and the
		// per-course match below uses the SAME resolver — a list from one source matched
		// against the title was the dead-control shape this page still carried.
		$native_year_map = CourseYearResolver::native_class_years();
		$available_years = CourseYearResolver::extract_years_from_courses( $all_courses, $native_year_map );
		$filter_year     = isset( $_GET['dhcc_year'] ) ? sanitize_text_field( wp_unslash( $_GET['dhcc_year'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display filter, no state change.

		// One default-year rule for every year filter (R7): the site's year when a class has it, else all.
		if ( '' === $filter_year ) {
			$filter_year = CourseYearResolver::default_year( $available_years, count( $all_courses ) );
		}

		// Filter courses by their resolved year (structured field first, title fallback).
		$year_courses = $all_courses;
		if ( 'all' !== $filter_year ) {
			$year_courses = array_filter(
				$all_courses,
				static function ( $c ) use ( $filter_year, $native_year_map ) {
					return CourseYearResolver::matches_year( $c, $filter_year, $native_year_map );
				}
			);
		}

		$year_chosen = ( 'all' !== $filter_year );

		// Further filter: only courses that have at least one timeline.
		$year_course_ids    = array_map( static fn( $c ) => (int) $c->ID, $year_courses );
		$ids_with_timelines = $timeline_service->get_courses_with_timelines( $year_course_ids );
		$timeline_courses   = array_filter(
			$year_courses,
			static function ( $c ) use ( $ids_with_timelines ) {
				return in_array( (int) $c->ID, $ids_with_timelines, true );
			}
		);

		// R7: the timelined classes the chosen year hides, so the count can name them.
		$hidden_count = 0;
		if ( $year_chosen ) {
			$year_ids   = array_flip( $year_course_ids );
			$hidden_ids = [];
			foreach ( $all_courses as $c ) {
				if ( ! isset( $year_ids[ (int) $c->ID ] ) ) {
					$hidden_ids[] = (int) $c->ID;
				}
			}
			$hidden_count = count( $timeline_service->get_courses_with_timelines( $hidden_ids ) );
		}

		// Course multi-select filter.
		$filter_course_ids = [];
		// Read from $_GET like the other display filters on this page (not filter_input(), which
		// ignores a request already populated in $_GET and so cannot be exercised by a test).
		if ( isset( $_GET['courses'] ) && is_array( $_GET['courses'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display filter, no state change.
			$filter_course_ids = array_filter( array_map( 'absint', wp_unslash( $_GET['courses'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only display filter; every element is cast with absint().
		}

		// Build the set of courses to query for prompts.
		$query_courses = $timeline_courses;
		if ( ! empty( $filter_course_ids ) ) {
			$query_courses = array_filter(
				$timeline_courses,
				static function ( $c ) use ( $filter_course_ids ) {
					return in_array( (int) $c->ID, $filter_course_ids, true );
				}
			);
		}

		// Build overview data: for each course, find the active timeline for the.
		// selected week, compute the course-relative week number, and fetch prompts.
		$overview_rows  = [];
		$prompt_gaps    = [];
		$counting_date  = $this->counting_date( $week_start );
		$reference_date = $counting_date . ' 12:00:00';

		// PERF-2026-02: batch-load active timelines for all query courses in a single
		// query (matching CrossCourseDashboard) instead of one query per course.
		$query_course_ids = array_map( static fn( $c ) => (int) $c->ID, $query_courses );
		$timelines_map    = $timeline_service->get_active_timelines_for_courses( $query_course_ids, $reference_date );

		// PERF-14: first pass resolves each active course's week number and collects the prompt
		// reads; one batched read then serves every course (mirrors the trainer multi-week view).
		$course_weeks = [];
		$prompt_pairs = [];
		$rolling_rows = [];
		foreach ( $query_courses as $course ) {
			$timeline = $timelines_map[ (int) $course->ID ] ?? null;

			if ( ! $timeline ) {
				continue;
			}

			$course_week = $timeline_service->calculate_week_number( $timeline, $reference_date );
			if ( $course_week < 1 ) {
				continue;
			}

			// A1: the students of a rolling timeline share no week (each is in their own), so the class
			// is listed apart. Its trainers are mailed the timeline's own week, as the dispatch does.
			if ( TimelineService::is_rolling( $timeline ) ) {
				$meta           = is_string( $timeline['meta'] ) ? json_decode( $timeline['meta'], true ) : ( $timeline['meta'] ?? [] );
				$rolling_rows[] = [
					'course_name' => (string) $course->post_title,
					'course_id'   => (int) $course->ID,
					'timeline_id' => (int) $timeline['id'],
					'is_paused'   => ! empty( $meta['email_paused'] ),
					'last_week'   => 0,
					'week'        => $course_week,
					'subjects'    => [],
				];
				$prompt_pairs[] = [
					'timeline_id' => (int) $timeline['id'],
					'week'        => $course_week,
					'audience'    => 'trainer',
				];
				continue;
			}

			$course_weeks[ (int) $course->ID ] = $course_week;
			foreach ( [ 'student', 'trainer' ] as $audience ) {
				$prompt_pairs[] = [
					'timeline_id' => (int) $timeline['id'],
					'week'        => $course_week,
					'audience'    => $audience,
				];
			}
		}
		$prompts_map = $prompt_service->get_prompts_for_timeline_weeks( $prompt_pairs );

		if ( ! empty( $rolling_rows ) ) {
			$last_weeks = $prompt_service->get_max_week_numbers_for_timelines( array_column( $rolling_rows, 'timeline_id' ) );
			foreach ( $rolling_rows as $i => $row ) {
				$rolling_rows[ $i ]['last_week'] = (int) ( $last_weeks[ $row['timeline_id'] ] ?? 0 );

				$for_trainers = array_merge(
					$prompts_map[ sprintf( '%d_%d_trainer', $row['timeline_id'], $row['week'] ) ] ?? [],
					$prompts_map[ sprintf( '%d_%d_both', $row['timeline_id'], $row['week'] ) ] ?? []
				);
				usort( $for_trainers, static fn( $a, $b ) => [ (int) $a['day_offset'], (int) $a['id'] ] <=> [ (int) $b['day_offset'], (int) $b['id'] ] );
				foreach ( $for_trainers as $prompt ) {
					$rolling_rows[ $i ]['subjects'][] = PlaceholderHelper::render_for_listing( (string) $prompt['subject'], $row['course_id'], $row['week'] );
				}
			}
			usort( $rolling_rows, static fn( $a, $b ) => strnatcasecmp( $a['course_name'], $b['course_name'] ) ?: ( $a['course_id'] <=> $b['course_id'] ) ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- the tie-break of a comparison.
		}

		foreach ( $query_courses as $course ) {
			if ( ! isset( $course_weeks[ (int) $course->ID ] ) ) {
				continue;
			}

			$timeline    = $timelines_map[ (int) $course->ID ];
			$course_week = $course_weeks[ (int) $course->ID ];

			// All audiences for the week in day_offset order (what get_for_week( t, w, null ) returns):
			// the batch keys each row by its own audience, so 'both' appears once. The id breaks ties.
			$prompts = array_merge(
				$prompts_map[ sprintf( '%d_%d_student', $timeline['id'], $course_week ) ] ?? [],
				$prompts_map[ sprintf( '%d_%d_trainer', $timeline['id'], $course_week ) ] ?? [],
				$prompts_map[ sprintf( '%d_%d_both', $timeline['id'], $course_week ) ] ?? []
			);
			usort(
				$prompts,
				static fn( $a, $b ) => [ (int) $a['day_offset'], (int) $a['id'] ] <=> [ (int) $b['day_offset'], (int) $b['id'] ]
			);
			if ( empty( $prompts ) ) {
				// L8/2E: the timeline is active and covers this week, but no prompt
				// has been authored for this specific week number yet. Capture the
				// concrete gap so the empty state can name it instead of showing a
				// generic message.
				$prompt_gaps[] = [
					'course_name' => $course->post_title,
					'course_id'   => (int) $course->ID,
					'timeline_id' => (int) $timeline['id'],
					'week_number' => $course_week,
				];
				continue;
			}

			$meta      = is_string( $timeline['meta'] ) ? json_decode( $timeline['meta'], true ) : ( $timeline['meta'] ?? [] );
			$is_paused = ! empty( $meta['email_paused'] );
			// PHP-96: dispatch skips a course whose break covers the dispatch date, which
			// is this page's counting date — so the row must not read "Active".
			$break = TimelineService::break_at( $timeline, $counting_date );

			foreach ( $prompts as $prompt ) {
				$overview_rows[] = [
					'prompt_id'   => (int) $prompt['id'],
					'timeline_id' => (int) $timeline['id'],
					'course_name' => $course->post_title,
					'course_id'   => $course->ID,
					'week_number' => $course_week,
					'day_offset'  => (int) $prompt['day_offset'],
					'audience'    => $prompt['audience'],
					'prompt_type' => PromptRepository::type_of( $prompt ),
					'session'     => SessionLinkService::link_of( $prompt ),
					// UXR3-002: the table (and its details dialog) shows the subject as a student sees it.
					'subject'     => PlaceholderHelper::render_for_listing( (string) $prompt['subject'], (int) $course->ID, (int) $course_week ),
					'body'        => isset( $prompt['body'] ) ? (string) $prompt['body'] : '',
					'is_paused'   => $is_paused,
					'break'       => $break,
				];
			}
		}

		// Sort by class name (rows of one class stay together), then day_offset (the order
		// within the week; dispatch sends them all together), then audience, then id.
		usort(
			$overview_rows,
			static function ( $a, $b ) {
				$cmp = strnatcasecmp( $a['course_name'], $b['course_name'] );
				if ( 0 !== $cmp ) {
					return $cmp;
				}
				$cmp = (int) $a['course_id'] <=> (int) $b['course_id'];
				if ( 0 !== $cmp ) {
					return $cmp;
				}
				$cmp = $a['day_offset'] <=> $b['day_offset'];
				if ( 0 !== $cmp ) {
					return $cmp;
				}
				$cmp = strcmp( $a['audience'], $b['audience'] );
				if ( 0 !== $cmp ) {
					return $cmp;
				}
				return $a['prompt_id'] <=> $b['prompt_id'];
			}
		);

		$this->render_html(
			$week_start,
			$week_end,
			$dispatch_day,
			$available_years,
			$filter_year,
			$year_chosen,
			$timeline_courses,
			$filter_course_ids,
			$overview_rows,
			$prompt_gaps,
			$hidden_count,
			$read_only,
			$rolling_rows
		);
	}

	/**
	 * Resolve the week start date from the query string or default to the
	 * current week (anchored on the configured dispatch day).
	 *
	 * @param string $dispatch_day Configured dispatch day (e.g. 'monday').
	 * @return string Y-m-d date string for the start of the selected week.
	 */
	private function resolve_week_start( string $dispatch_day ): string {
		if ( isset( $_GET['week_start'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display filter, no state change.
			$week_start = sanitize_text_field( wp_unslash( $_GET['week_start'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display filter, no state change.
			// A real calendar date, not just the right shape: 2026-13-45 would throw in DateTime.
			if ( DateHelper::is_valid_date( $week_start, 'Y-m-d' ) ) {
				return $week_start;
			}
		}

		return $this->default_week_start( $dispatch_day );
	}

	/**
	 * The default view's week start: the upcoming dispatch date.
	 *
	 * @param string $dispatch_day Configured dispatch day (e.g. 'monday').
	 * @return string Y-m-d date string.
	 */
	private function default_week_start( string $dispatch_day ): string {
		// Default view = the NEXT dispatch (what is about to send), not the previous
		// one. Anchoring to 'last' showed a past date while the real next dispatch was
		// days away, which read as a stale view (R-10). On the dispatch day, today's dispatch is
		// the upcoming one until its time; after that it is next week's (A2), unless a due run is
		// still waiting for WP-Cron to start it, today's or one missed on an earlier day.
		return $this->overdue_run_date( $dispatch_day ) ?? (string) wp_date( 'Y-m-d', CronScheduler::get_next_timestamp( $dispatch_day ) );
	}

	/**
	 * The dispatch date of a run that is due and still waiting for WP-Cron, or null when there is none.
	 *
	 * @param string $dispatch_day Configured dispatch day (e.g. 'monday').
	 * @return string|null Y-m-d date string.
	 */
	private function overdue_run_date( string $dispatch_day ): ?string {
		$pending = wp_next_scheduled( CronScheduler::HOOK );
		if ( false === $pending || $pending > time() ) {
			return null;
		}
		return CronScheduler::previous_occurrence( current_datetime(), $dispatch_day, CronScheduler::get_dispatch_time() )->format( 'Y-m-d' );
	}

	/**
	 * The date a viewed week's class weeks and breaks are read at: its dispatch date, or today for an
	 * overdue run, because a late run sends the week of the day it starts (EmailService::dispatch_weekly_emails()).
	 *
	 * @param string $week_start Viewed week start (Y-m-d).
	 * @return string Y-m-d date string.
	 */
	private function counting_date( string $week_start ): string {
		return $this->overdue_run_date( CronScheduler::get_dispatch_day() ) === $week_start ? current_time( 'Y-m-d' ) : $week_start;
	}

	/**
	 * Where a viewed dispatch week sits relative to today, for its status badge.
	 *
	 * The default view is the upcoming dispatch (R-10), so the week that holds today
	 * starts at the PREVIOUS dispatch (earlier today, once today's has run: A2) and is the current teaching week, not a past one
	 * (R2 / M1). This page reads no delivery log, so the state is by date only.
	 *
	 * @param string $week_start   Viewed week start (Y-m-d).
	 * @param string $dispatch_day Configured dispatch day (e.g. 'monday').
	 * @return string 'scheduled' (not started yet, or the upcoming dispatch), 'current' (holds today) or 'past'.
	 */
	private function week_state( string $week_start, string $dispatch_day ): string {
		$today = current_time( 'Y-m-d' );

		if ( $week_start > $today || $week_start >= $this->default_week_start( $dispatch_day ) ) {
			return 'scheduled';
		}

		$week_end = ( new DateTime( $week_start ) )->modify( '+6 days' )->format( 'Y-m-d' );

		return $week_end >= $today ? 'current' : 'past';
	}

	/**
	 * Compute week navigation dates.
	 *
	 * @param string $week_start Current week start (Y-m-d).
	 * @return array{prev: string, next: string} Previous and next week start dates.
	 */
	private function get_nav_dates( string $week_start ): array {
		$dt   = new DateTime( $week_start );
		$prev = clone $dt;
		$prev->modify( '-7 days' );
		$next = clone $dt;
		$next->modify( '+7 days' );

		return [
			'prev' => $prev->format( 'Y-m-d' ),
			'next' => $next->format( 'Y-m-d' ),
		];
	}

	/**
	 * Build the persistent filter query args for navigation links.
	 *
	 * @param string $filter_year      Current year filter value.
	 * @param int[]  $filter_course_ids Currently filtered course IDs.
	 * @return array Query arg pairs.
	 */
	private function get_filter_args( string $filter_year, array $filter_course_ids ): array {
		$args = [];
		if ( 'all' !== $filter_year ) {
			$args['dhcc_year'] = $filter_year;
		}
		if ( ! empty( $filter_course_ids ) ) {
			$args['courses'] = $filter_course_ids;
		}
		return $args;
	}

	/**
	 * Render the full page HTML.
	 *
	 * @param string                                                                             $week_start        Selected week start (Y-m-d).
	 * @param string                                                                             $week_end          Selected week end (Y-m-d).
	 * @param string                                                                             $dispatch_day      Configured dispatch day.
	 * @param array                                                                              $available_years   Years extracted from course titles.
	 * @param string                                                                             $filter_year       Selected year filter.
	 * @param bool                                                                               $year_chosen       Whether a specific year is selected.
	 * @param array                                                                              $timeline_courses  Courses with timelines (year-filtered).
	 * @param int[]                                                                              $filter_course_ids Currently filtered course IDs.
	 * @param array                                                                              $rows              Prompt overview rows.
	 * @param array<int,array{course_name:string,course_id:int,timeline_id:int,week_number:int}> $prompt_gaps Courses whose active timeline covers this week but has no prompt authored for it yet (L8/2E).
	 * @param int                                                                                $hidden_count      Timelined courses the selected year hides (R7).
	 * @param bool                                                                               $read_only         True for the print view: no controls (R-05).
	 * @param array                                                                              $rolling           Active rolling classes, which have no shared week (A1).
	 */
	private function render_html(
		string $week_start,
		string $week_end,
		string $dispatch_day,
		array $available_years,
		string $filter_year,
		bool $year_chosen,
		array $timeline_courses,
		array $filter_course_ids,
		array $rows,
		array $prompt_gaps = [],
		int $hidden_count = 0,
		bool $read_only = false,
		array $rolling = []
	): void {
		$nav         = $this->get_nav_dates( $week_start );
		$page_url    = add_query_arg( $this->host_query_args(), admin_url( 'admin.php' ) );
		$date_fmt    = get_option( 'date_format', 'j M Y' );
		$filter_args = $this->get_filter_args( $filter_year, $filter_course_ids );
		$labels      = CourseHelper::labels();

		$week_label = sprintf(
			/* translators: 1: range start date, 2: range end date */
			_x( '%1$s – %2$s', 'date range', 'dantian-course-cadence' ),
			DateHelper::format_calendar_date( $week_start, $date_fmt ),
			DateHelper::format_calendar_date( $week_end, $date_fmt )
		);

		// No wrap / breadcrumb / H1 here — the host (Overview) page supplies them.
		printf(
			'<p class="description">%s</p>',
			sprintf(
				esc_html( $labels['weekly_description'] ),
				esc_html( ucfirst( $dispatch_day ) )
			)
		);

		// --- Week navigation row ---
		echo '<div class="dcc-weekly-nav">';

		$prev_url = add_query_arg(
			array_merge(
				$this->host_query_args(),
				[ 'week_start' => $nav['prev'] ],
				$filter_args
			),
			admin_url( 'admin.php' )
		);
		if ( ! $read_only ) {
			printf(
				'<a href="%s" class="button"><span aria-hidden="true">&larr;</span> %s</a>',
				esc_url( $prev_url ),
				esc_html__( 'Previous week', 'dantian-course-cadence' )
			);
		}

		// M1: the default view is the NEXT dispatch and is headed as such; any other week keeps the
		// neutral "Dispatch week" label. The week number is added when every listed class is in the
		// same week; otherwise each class's group header below carries its own.
		$is_default_view = $week_start === $this->default_week_start( $dispatch_day );
		$week_numbers    = array_values( array_unique( array_map( static fn( $r ) => (int) $r['week_number'], $rows ) ) );

		if ( $is_default_view && 1 === count( $week_numbers ) ) {
			$heading = sprintf(
				/* translators: 1: date range of the next dispatch week, e.g. "1 Oct 2026 – 7 Oct 2026", 2: week number */
				__( 'Next dispatch: %1$s · Week %2$d', 'dantian-course-cadence' ),
				$week_label,
				$week_numbers[0]
			);
		} elseif ( $is_default_view ) {
			/* translators: %s: date range of the next dispatch week, e.g. "1 Oct 2026 – 7 Oct 2026". */
			$heading = sprintf( __( 'Next dispatch: %s', 'dantian-course-cadence' ), $week_label );
		} else {
			/* translators: %s: date range of the dispatch week, e.g. "1 Oct 2026 – 7 Oct 2026". */
			$heading = sprintf( __( 'Dispatch week: %s', 'dantian-course-cadence' ), $week_label );
		}
		printf( '<strong class="dcc-weekly-label">%s</strong>', esc_html( $heading ) );

		$next_url = add_query_arg(
			array_merge(
				$this->host_query_args(),
				[ 'week_start' => $nav['next'] ],
				$filter_args
			),
			admin_url( 'admin.php' )
		);
		if ( ! $read_only ) {
			printf(
				'<a href="%s" class="button">%s <span aria-hidden="true">&rarr;</span></a>',
				esc_url( $next_url ),
				esc_html__( 'Next week', 'dantian-course-cadence' )
			);
		}

		// R-23e: a "return to the default" control, shown only when the viewed week is
		// not the default (the upcoming dispatch, R-10). On the default view it would be
		// a no-op that reads as navigation.
		if ( ! $read_only && $week_start !== $this->default_week_start( $dispatch_day ) ) {
			$today_url = add_query_arg(
				array_merge(
					$this->host_query_args(),
					$filter_args
				),
				admin_url( 'admin.php' )
			);
			printf(
				'<a href="%s" class="button">%s</a>',
				esc_url( $today_url ),
				esc_html__( 'Back to upcoming dispatch', 'dantian-course-cadence' )
			);
		}
		echo '</div>';

		printf(
			'<p class="description">%s</p>',
			sprintf(
				/* translators: %s: link to the Schedule settings, labelled "Settings → Schedule" */
				esc_html__( 'The dispatch week starts on your dispatch day (see %s); Email Delivery → Analytics groups by calendar week instead.', 'dantian-course-cadence' ),
				'<a href="' . esc_url( admin_url( 'admin.php?page=dantian-course-cadence-settings&tab=schedule' ) ) . '">' . esc_html__( 'Settings → Schedule', 'dantian-course-cadence' ) . '</a>'
			)
		);

		if ( $read_only ) {
			// The filter in force as text: the classes chosen, or all of them.
			$chosen = array_filter( $timeline_courses, static fn( $c ): bool => in_array( (int) $c->ID, $filter_course_ids, true ) );
			$shown  = empty( $filter_course_ids ) ? $timeline_courses : $chosen;
			CourseYearResolver::render_report_scope(
				$filter_year,
				$labels['filter_label'],
				empty( $filter_course_ids ) ? $labels['all_items'] : implode( ', ', array_column( $chosen, 'post_title' ) ),
				CourseHelper::count_label( count( $shown ), 'with_timelines' )
			);
		} else {
			$this->render_filter_form( $page_url, $week_start, $filter_year, $available_years, $timeline_courses, $filter_course_ids, $hidden_count );
		}

		// Summary cards.
		$total_prompts  = count( $rows ) + array_sum( array_map( static fn( $r ) => count( $r['subjects'] ), $rolling ) );
		$unique_courses = count( array_unique( array_column( $rows, 'course_id' ) ) ) + count( $rolling );
		// Classes, not prompts: a paused rolling class has no prompt rows of its own.
		$paused_count = count( array_unique( array_column( array_filter( array_merge( $rows, $rolling ), static fn( $r ) => $r['is_paused'] ), 'course_id' ) ) );

		echo '<div class="dcc-dashboard-cards dcc-card-grid">';
		$this->render_card( _n( 'Prompt', 'Prompts', $total_prompts, 'dantian-course-cadence' ), $total_prompts, 'neutral' );
		$this->render_card( 1 === $unique_courses ? $labels['singular'] : $labels['plural'], $unique_courses, 'info' );
		if ( $paused_count > 0 ) {
			$this->render_card( __( 'Paused', 'dantian-course-cadence' ), $paused_count, 'warning' );
		}
		echo '</div>';

		// Prompt table.
		if ( empty( $rows ) ) {
			if ( ! empty( $prompt_gaps ) ) {
				// L8/2E: at least one active timeline covers this week but has no
				// authored prompt for it — name the concrete gap instead of a
				// generic message.
				$this->render_prompt_gap_notice( $prompt_gaps, $week_label, $read_only );
			} elseif ( empty( $rolling ) ) {
				printf(
					'<div class="dcc-empty-state"><p>%s</p></div>',
					esc_html__( 'No prompts scheduled for this week. No active timelines cover this date range.', 'dantian-course-cadence' )
				);
			}
		} else {
			// L-20l: a week before the upcoming dispatch has already gone out (or been skipped);
			// this page reads no delivery log, so it says "Past week" and makes no claim either way.
			// The week holding today is the current teaching week (M1): its badge names the dispatch
			// date and likewise claims nothing about delivery.
			$this->render_prompt_table(
				$rows,
				$this->week_state( $week_start, $dispatch_day ),
				DateHelper::format_calendar_date( $week_start, $date_fmt ),
				$read_only
			);
		}

		if ( ! empty( $rolling ) ) {
			$this->render_rolling_group( $rolling, $read_only );
		}
	}

	/**
	 * Render the rolling classes: each student gets the prompts of their own week, so there is no
	 * student week to name for the class (A1). The trainers' week and prompts are named.
	 *
	 * @param array<int,array{course_name:string,course_id:int,timeline_id:int,is_paused:bool,last_week:int,week:int,subjects:string[]}> $rolling   Active rolling classes, by name.
	 * @param bool                                                                                                                       $read_only True for the print view: names without links.
	 */
	private function render_rolling_group( array $rolling, bool $read_only ): void {
		echo '<section class="dcc-weekly-rolling" aria-labelledby="dcc-weekly-rolling-title">';
		echo '<h2 id="dcc-weekly-rolling-title">' . esc_html__( 'Rolling timelines', 'dantian-course-cadence' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Each student receives the prompts for their own week, counted from their enrolment date, so there is no single student week to show. Trainers receive the week counted from the start of the timeline.', 'dantian-course-cadence' ) . '</p>';
		echo '<table class="widefat striped dcc-weekly-rolling__table"><thead><tr>';
		echo '<th scope="col">' . esc_html( CourseHelper::labels()['singular'] ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Prompts', 'dantian-course-cadence' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Status', 'dantian-course-cadence' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $rolling as $row ) {
			echo '<tr><th scope="row">';
			if ( $read_only ) {
				echo esc_html( $row['course_name'] );
			} else {
				printf(
					'<a href="%s">%s</a>',
					esc_url(
						add_query_arg(
							[
								'page'             => 'dantian-course-cadence-workspace',
								'dhcc_course_id'   => $row['course_id'],
								'dhcc_timeline_id' => $row['timeline_id'],
							],
							admin_url( 'admin.php' )
						)
					),
					esc_html( $row['course_name'] )
				);
			}
			echo '</th><td>';
			if ( $row['last_week'] > 0 ) {
				/* translators: %d: the last week number that has a prompt */
				echo esc_html( sprintf( __( 'Up to week %d', 'dantian-course-cadence' ), $row['last_week'] ) );
				echo '<br>';
				echo esc_html(
					sprintf(
						/* translators: 1: week number, 2: the subjects trainers are sent that week, separated by semicolons, or "none" */
						__( 'Trainers, Week %1$d: %2$s', 'dantian-course-cadence' ),
						$row['week'],
						[] !== $row['subjects'] ? implode( '; ', $row['subjects'] ) : __( 'none', 'dantian-course-cadence' )
					)
				);
			} else {
				esc_html_e( 'No prompts yet', 'dantian-course-cadence' );
			}
			echo '</td><td>';
			printf(
				'<span class="dcc-badge dcc-badge--compact dcc-badge--%s">%s</span>',
				$row['is_paused'] ? 'paused' : 'future',
				$row['is_paused'] ? esc_html__( 'Paused', 'dantian-course-cadence' ) : esc_html__( 'Rolling', 'dantian-course-cadence' )
			);
			echo '</td></tr>';
		}
		echo '</tbody></table></section>';
	}

	/**
	 * Render the year → course cascading filter form.
	 *
	 * @param string   $page_url          The host page URL the form submits to.
	 * @param string   $week_start        Selected week start (Y-m-d).
	 * @param string   $filter_year       Selected year filter.
	 * @param array    $available_years   Years extracted from course titles.
	 * @param object[] $timeline_courses  Courses with timelines (year-filtered).
	 * @param int[]    $filter_course_ids Currently filtered course IDs.
	 * @param int      $hidden_count      Timelined courses the selected year hides (R7).
	 */
	private function render_filter_form( string $page_url, string $week_start, string $filter_year, array $available_years, array $timeline_courses, array $filter_course_ids, int $hidden_count ): void {
		$labels = CourseHelper::labels();

		echo '<form method="get" action="' . esc_url( $page_url ) . '" class="dcc-weekly-filter" aria-label="' . esc_attr( $labels['filter_aria'] ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( $this->host_page_slug ) . '" />';
		if ( '' !== $this->host_tab ) {
			echo '<input type="hidden" name="tab" value="' . esc_attr( $this->host_tab ) . '" />';
		}
		echo '<input type="hidden" name="week_start" value="' . esc_attr( $week_start ) . '" />';

		// Year dropdown (shared with the Classes tab).
		CourseYearResolver::render_year_select( $filter_year, $available_years );

		// Course checkbox filter. No filter applied means every listed class is queried, so every
		// box is drawn checked (R37); applying a filter checks only the chosen classes.
		$no_course_filter = empty( $filter_course_ids );
		if ( ! empty( $timeline_courses ) ) {
			printf( '<fieldset style="margin-top:8px;"><legend><strong>%s</strong></legend>', esc_html( $labels['filter_by_label'] ) );
			echo '<div class="dcc-course-checkboxes" style="display:flex;flex-wrap:wrap;gap:6px 20px;margin:6px 0 10px;">';

			// Select all / clear toggle.
			echo '<label style="display:flex;align-items:center;gap:4px;">'
				. '<input type="checkbox" id="dcc-course-select-all" style="margin:0;"' . checked( $no_course_filter, true, false ) . '>'
				. '<span>' . esc_html__( 'All / none', 'dantian-course-cadence' ) . '</span>'
				. '</label>';

			foreach ( $timeline_courses as $course ) {
				$course_check_id = absint( $course->ID );
				printf(
					'<label style="display:flex;align-items:center;gap:4px;"><input type="checkbox" name="courses[]" value="%s" class="dcc-course-cb" style="margin:0;"%s><span>%s</span></label>',
					esc_attr( (string) $course_check_id ),
					checked( $no_course_filter || in_array( $course_check_id, $filter_course_ids, true ), true, false ),
					esc_html( $course->post_title )
				);
			}

			echo '</div></fieldset>';
		}

		printf(
			'<button type="submit" class="button">%s</button>',
			esc_html__( 'Filter', 'dantian-course-cadence' )
		);

		if ( ! empty( $filter_course_ids ) || 'all' !== $filter_year ) {
			$clear_url = add_query_arg(
				array_merge(
					$this->host_query_args(),
					[ 'week_start' => $week_start ]
				),
				admin_url( 'admin.php' )
			);
			printf(
				' <a href="%s" class="button">%s</a>',
				esc_url( $clear_url ),
				esc_html__( 'Clear filters', 'dantian-course-cadence' )
			);
		}

		// L-20f: the count is a results summary, so it follows the controls that set it.
		// R7: a chosen year hides the timelined classes of other years, so name the year, the
		// classes that sit elsewhere, and offer the all-years view.
		CourseYearResolver::render_scope(
			$filter_year,
			CourseHelper::count_label( count( $timeline_courses ), 'with_timelines' ),
			$hidden_count,
			add_query_arg(
				array_merge(
					$this->host_query_args(),
					[
						'week_start' => $week_start,
						'dhcc_year'  => 'all',
					]
				),
				admin_url( 'admin.php' )
			)
		);

		echo '</form>';
	}

	/**
	 * Render the prompt overview table grouped by class.
	 *
	 * Each class is one <tbody> opening with a rowgroup header naming the class and its week.
	 * Dispatch sends every prompt of the week together, so the day offset only orders rows
	 * within a class; it is never shown as a send day.
	 *
	 * @param array  $rows          Prompt rows, sorted by class name then day offset.
	 * @param string $week_state    'scheduled', 'current' (holds today) or 'past', from week_state().
	 * @param string $dispatch_date The viewed week's dispatch date, formatted, for the current-week badge.
	 * @param bool   $read_only     True for the print view: no Actions column and no details dialog.
	 */
	private function render_prompt_table( array $rows, string $week_state = 'scheduled', string $dispatch_date = '', bool $read_only = false ): void {
		$labels        = CourseHelper::labels();
		$current_group = null;
		$modal_prompts = [];

		echo '<div class="dcc-table-scroll" role="region" aria-label="' . esc_attr__( 'Weekly delivery table, scrollable', 'dantian-course-cadence' ) . '" tabindex="0">';
		echo '<table class="widefat striped dcc-weekly-table">';
		echo '<thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Audience', 'dantian-course-cadence' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Subject', 'dantian-course-cadence' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Status', 'dantian-course-cadence' ) . '</th>';
		if ( ! $read_only ) {
			echo '<th scope="col">' . esc_html__( 'Actions', 'dantian-course-cadence' ) . '</th>';
		}
		echo '</tr></thead>';

		$group_open = false;

		foreach ( $rows as $row ) {
			// New <tbody> group (opening with a rowgroup header cell) when the class (and week) changes.
			$group_key = (int) $row['course_id'] . ':' . (int) $row['week_number'];
			if ( $group_key !== $current_group ) {
				if ( $group_open ) {
					echo '</tbody>';
				}
				echo '<tbody>';
				$group_open    = true;
				$current_group = $group_key;

				printf(
					'<tr class="dcc-day-group-header"><th scope="rowgroup" colspan="%d">%s</th></tr>',
					$read_only ? 3 : 4,
					esc_html(
						sprintf(
							/* translators: 1: class name, 2: week number */
							__( '%1$s — Week %2$d', 'dantian-course-cadence' ),
							(string) $row['course_name'],
							(int) $row['week_number']
						)
					)
				);
			}

			$audience_label                              = $this->get_audience_label( $row['audience'], (string) ( $row['prompt_type'] ?? PromptRepository::TYPE_GUIDANCE ) );
			$edit_url                                    = add_query_arg(
				[
					'page'             => 'dantian-course-cadence-workspace',
					'dhcc_course_id'   => (int) $row['course_id'],
					'dhcc_timeline_id' => (int) $row['timeline_id'],
					'dhcc_prompt_id'   => (int) $row['prompt_id'],
				],
				admin_url( 'admin.php' )
			);
			$modal_prompts[ (string) $row['prompt_id'] ] = [
				'course'   => $row['course_name'],
				'week'     => (int) $row['week_number'],
				'audience' => $audience_label,
				'subject'  => $row['subject'],
				'body'     => PlaceholderHelper::render_for_listing( (string) $row['body'], (int) $row['course_id'], (int) $row['week_number'] ),
				'edit_url' => $edit_url,
			];

			echo '<tr';
			if ( $row['is_paused'] || null !== $row['break'] ) {
				echo ' class="dcc-row-paused"';
			}
			echo '>';
			// Below 782px the cells stack, and each shows its heading from data-colname (UX-23).
			echo '<td data-colname="' . esc_attr__( 'Audience', 'dantian-course-cadence' ) . '">' . esc_html( $audience_label ) . '</td>';
			echo '<td data-colname="' . esc_attr__( 'Subject', 'dantian-course-cadence' ) . '">' . esc_html( $row['subject'] );
			if ( ! empty( $row['session'] ) ) {
				// 1.1.0: the linked Training Hub session; a moved or cancelled one warns.
				$warning = SessionLinkService::link_warning( $row['session'] );
				printf(
					' <span class="dcc-badge dcc-badge--compact dcc-badge--session%1$s"><span class="screen-reader-text">%2$s </span>%3$s</span>',
					'' !== $warning ? ' dcc-badge--session-warning' : '',
					esc_html__( 'Linked session:', 'dantian-course-cadence' ),
					esc_html( '' !== $warning ? SessionLinkService::link_label( $row['session'] ) . ' — ' . $warning : SessionLinkService::link_label( $row['session'] ) )
				);
			}
			echo '</td>';
			echo '<td data-colname="' . esc_attr__( 'Status', 'dantian-course-cadence' ) . '">';
			if ( $row['is_paused'] ) {
				echo '<span class="dcc-badge dcc-badge--compact dcc-badge--paused">' . esc_html__( 'Paused', 'dantian-course-cadence' ) . '</span>';
			} elseif ( null !== $row['break'] ) {
				$break_name = isset( $row['break']['name'] ) ? trim( (string) $row['break']['name'] ) : '';
				echo '<span class="dcc-badge dcc-badge--compact dcc-badge--paused">';
				if ( '' !== $break_name ) {
					printf(
						/* translators: %s = the name of the break period, e.g. "Spring" */
						esc_html__( 'Break: %s', 'dantian-course-cadence' ),
						esc_html( $break_name )
					);
				} else {
					echo esc_html__( 'Break', 'dantian-course-cadence' );
				}
				echo '</span>';
			} elseif ( 'current' === $week_state ) {
				echo '<span class="dcc-badge dcc-badge--compact dcc-badge--current">' . esc_html(
					sprintf(
						/* translators: %s: the dispatch date of the week that holds today, e.g. "1 Oct 2026". */
						__( 'Current teaching week · dispatch %s', 'dantian-course-cadence' ),
						$dispatch_date
					)
				) . '</span>';
			} elseif ( 'past' === $week_state ) {
				echo '<span class="dcc-badge dcc-badge--compact dcc-badge--past">' . esc_html__( 'Past week', 'dantian-course-cadence' ) . '</span>';
			} else {
				echo '<span class="dcc-badge dcc-badge--compact dcc-badge--future">' . esc_html__( 'Scheduled', 'dantian-course-cadence' ) . '</span>';
			}
			echo '</td>';
			if ( ! $read_only ) {
				printf(
					'<td data-colname="%s"><button type="button" class="button button-small dcc-weekly-view-btn" data-prompt-id="%d">%s<span class="screen-reader-text"> %s</span></button></td>',
					esc_attr__( 'Actions', 'dantian-course-cadence' ),
					(int) $row['prompt_id'],
					esc_html__( 'View', 'dantian-course-cadence' ),
					esc_html(
						sprintf(
							/* translators: 1: prompt subject, 2: course name. Read by screen readers after the visible "View" button label, so each row's button has a distinct name. */
							__( 'prompt: %1$s (%2$s)', 'dantian-course-cadence' ),
							(string) $row['subject'],
							(string) $row['course_name']
						)
					)
				);
			}
			echo '</tr>';
		}

		if ( $group_open ) {
			echo '</tbody>';
		}
		echo '</table>';
		echo '</div>'; // .dcc-table-scroll

		if ( $read_only || empty( $modal_prompts ) ) {
			return;
		}

		// Pass prompt data to the dhcc-weekly-overview Script Module via its data
		// island. The filter is registered here (during render) because the prompt
		// list is only known at render time; it fires when WordPress prints the
		// module data in the footer.
		$module_payload = [
			'prompts' => $modal_prompts,
			'labels'  => [
				'title'    => __( 'Prompt details', 'dantian-course-cadence' ),
				'course'   => $labels['singular'],
				'week'     => __( 'Week', 'dantian-course-cadence' ),
				'audience' => __( 'Audience', 'dantian-course-cadence' ),
				'subject'  => __( 'Subject', 'dantian-course-cadence' ),
				'body'     => __( 'Body', 'dantian-course-cadence' ),
				'noBody'   => __( 'No prompt body provided.', 'dantian-course-cadence' ),
				'edit'     => __( 'Edit in Timelines & Prompts', 'dantian-course-cadence' ),
				'close'    => __( 'Close', 'dantian-course-cadence' ),
			],
		];
		add_filter(
			'script_module_data_dhcc-weekly-overview',
			static function ( array $data ) use ( $module_payload ): array {
				return array_merge( $data, $module_payload );
			}
		);

		echo '<dialog class="dcc-dialog dcc-weekly-prompt-modal" aria-labelledby="dcc-weekly-prompt-modal-title">';
		echo '<div class="dcc-modal-dialog">';
		echo '<div class="dcc-modal-header">';
		echo '<h2 id="dcc-weekly-prompt-modal-title">' . esc_html__( 'Prompt details', 'dantian-course-cadence' ) . '</h2>';
		echo '<button type="button" class="dcc-modal-close" id="dcc-weekly-prompt-modal-close" aria-label="' . esc_attr__( 'Close modal', 'dantian-course-cadence' ) . '"><span aria-hidden="true">&times;</span></button>';
		echo '</div>';
		echo '<div class="dcc-modal-body">';
		echo '<div class="dcc-weekly-prompt-modal-content"></div>';
		echo '</div>';
		echo '<div class="dcc-modal-footer">';
		echo '<button type="button" class="button" id="dcc-weekly-prompt-modal-dismiss">' . esc_html__( 'Close', 'dantian-course-cadence' ) . '</button>';
		echo '<a id="dcc-weekly-prompt-edit-link" class="button button-primary" href="#">' . esc_html__( 'Edit in Timelines & Prompts', 'dantian-course-cadence' ) . '</a>';
		echo '</div>';
		echo '</div>';
		echo '</dialog>';
	}

	/**
	 * Get human-readable audience label. A Trainer prompt also names its type (DB v2,
	 * D-21): "Trainer · Session plan" or "Trainer · Notice".
	 *
	 * @param string $audience    Raw audience value.
	 * @param string $prompt_type Resolved prompt type ('guidance' | 'notice').
	 * @return string Translated label.
	 */
	private function get_audience_label( string $audience, string $prompt_type = PromptRepository::TYPE_GUIDANCE ): string {
		switch ( $audience ) {
			case 'student':
				return __( 'Student', 'dantian-course-cadence' );
			case 'trainer':
				return PromptRepository::TYPE_NOTICE === $prompt_type
					? __( 'Trainer · Notice', 'dantian-course-cadence' )
					: __( 'Trainer · Session plan', 'dantian-course-cadence' );
			case 'both':
				return __( 'Student + Trainer', 'dantian-course-cadence' );
			default:
				return ucfirst( $audience );
		}
	}

	/**
	 * Render the this-week empty state when at least one active timeline covers
	 * the selected week but has no authored prompt for it (L8/2E) — names the
	 * concrete gap (course + week) instead of a generic message, and links to
	 * the workspace to add the missing prompt.
	 *
	 * @param array<int,array{course_name:string,course_id:int,timeline_id:int,week_number:int}> $gaps       Courses/weeks missing a prompt.
	 * @param string                                                                             $week_label Human-readable week range for the current view.
	 * @param bool                                                                               $read_only  True for the print view: the sentence without its button.
	 */
	private function render_prompt_gap_notice( array $gaps, string $week_label, bool $read_only = false ): void {
		$first   = $gaps[0];
		$extra   = count( $gaps ) - 1;
		$add_url = add_query_arg(
			[
				'page'             => 'dantian-course-cadence-workspace',
				'dhcc_course_id'   => $first['course_id'],
				'dhcc_timeline_id' => $first['timeline_id'],
			],
			admin_url( 'admin.php' )
		);

		$message = sprintf(
			/* translators: 1: week date range, 2: week number, 3: class or course name */
			__( 'No prompts scheduled for %1$s. Week %2$d of %3$s has no prompt yet.', 'dantian-course-cadence' ),
			$week_label,
			(int) $first['week_number'],
			$first['course_name']
		);
		if ( $extra > 0 ) {
			// R-10: the remainder is its own counted sentence from the provider
			// ("2 more classes have the same gap.") — real plural forms in the
			// provider's noun, appended at a sentence boundary.
			$message .= ' ' . CourseHelper::count_label( $extra, 'more_with_gap' );
		}

		if ( $read_only ) {
			printf( '<div class="dcc-empty-state"><p>%s</p></div>', esc_html( $message ) );
			return;
		}

		printf(
			'<div class="dcc-empty-state"><p>%s</p><p><a href="%s" class="button button-primary">%s</a></p></div>',
			esc_html( $message ),
			esc_url( $add_url ),
			esc_html__( 'Add prompt in Timelines & Prompts', 'dantian-course-cadence' )
		);
	}

	/**
	 * Render a summary card (matches existing dashboard pattern).
	 *
	 * @param string $label Card label.
	 * @param int    $value Card value.
	 * @param string $state Visual state: neutral|info|success|warning|error (unknown falls back to neutral).
	 */
	private function render_card( string $label, int $value, string $state = 'neutral' ): void {
		// Allowlisted state word: the CSS modifier maps it to paired stripe/text tokens.
		$state = in_array( $state, array( 'neutral', 'info', 'success', 'warning', 'error' ), true ) ? $state : 'neutral';

		printf(
			'<div class="dcc-kpi-card dcc-kpi-card--%s">
				<div class="dcc-kpi-card__value">%s</div>
				<div class="dcc-kpi-card__label">%s</div>
			</div>',
			esc_attr( $state ),
			esc_html( number_format_i18n( $value ) ),
			esc_html( $label )
		);
	}
}
