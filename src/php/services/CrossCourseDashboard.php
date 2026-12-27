<?php
/**
 * Cross-course overview dashboard for administrators.
 *
 * Aggregates timelines, prompts, edit suggestions, and email
 * delivery stats into a single admin landing page.
 *
 * @since 1.0.0
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/AuditService.php';
// UXR-F5: shared audit action-label map — the Recent Activity feed below
// routes its action text through AuditLogPage::action_label() so it never
// renders a raw stored slug (e.g. "dhcc_prompt_moved").
require_once DHCC_PLUGIN_DIR . '/src/php/services/AuditLogPage.php';
require_once DHCC_PLUGIN_DIR . '/src/php/repositories/PromptEditRepository.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/EmailTrackingService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/UserBatchLoader.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/AdminPageHelpers.php';
// R-10: the entity noun ("Class" under Native, "Course" under an LMS) comes
// from the active provider's labels, never a per-screen literal.
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CourseHelper.php';
// Extracted 2026-09-04 (/retro 2026-09-03): the pending-catchup panel and the
// year-derivation logic were the two self-contained units in this class.
require_once DHCC_PLUGIN_DIR . '/src/php/services/PendingCatchupPanel.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PendingCatchupService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/CourseYearResolver.php';
// R-09: the go-live checklist has one source, shared with Settings → Schedule.
require_once DHCC_PLUGIN_DIR . '/src/php/services/SetupProgress.php';
// S1-14: the page header links to the standalone print view of the open tab.
require_once DHCC_PLUGIN_DIR . '/src/php/services/AdminPrintView.php';

/**
 * Cross course dashboard.
 */
final class CrossCourseDashboard {

	/**
	 * Register. Overview is the top-level landing page (W4) — AdminService owns
	 * the top-level menu and calls render_page(); this class only enqueues its
	 * assets on that page's hook.
	 */
	public function register(): void {
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_action( 'admin_init', [ $this, 'redirect_legacy_audit_log_urls' ] );
	}

	/**
	 * Send an old Settings → System audit-log URL to the Overview "Activity log" tab (M3).
	 *
	 * The Activity log used to render inside Settings → System (W4). It is now an Overview tab, so
	 * a bookmarked or emailed filter/sort/page URL there carries over with its read-only filter
	 * args. A bare `tab=system` (no log args) is the retention tab and is left alone. A template
	 * cannot redirect (output has started), so this answers on admin_init.
	 */
	public function redirect_legacy_audit_log_urls(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view redirect; no state change.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		if ( 'dantian-course-cadence-settings' !== $page || 'system' !== $tab ) {
			return;
		}

		$carried = [];
		foreach ( [ 'entity_type', 'filter_action', 'orderby', 'order' ] as $key ) {
			if ( isset( $_GET[ $key ] ) ) {
				$carried[ $key ] = sanitize_key( wp_unslash( $_GET[ $key ] ) );
			}
		}
		if ( isset( $_GET['paged'] ) ) {
			$carried['paged'] = absint( wp_unslash( $_GET['paged'] ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( [] === $carried || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		wp_safe_redirect( add_query_arg( $carried, admin_url( 'admin.php?page=' . $this->current_slug() . '&tab=log' ) ) );
		exit;
	}

	/**
	 * Enqueue assets on the top-level Overview landing page.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public function enqueue_assets( string $hook ): void {
		if ( 'toplevel_page_dantian-course-cadence' !== $hook ) {
			return;
		}

		$debug_path = 'build/admin.css';
		$style_path = ( defined( 'WP_DEBUG' ) && WP_DEBUG && file_exists( DHCC_PLUGIN_DIR . '/' . $debug_path ) )
			? $debug_path
			: 'build/admin.min.css';
		wp_enqueue_style(
			'dhcc-admin-style',
			plugins_url( $style_path, DHCC_PLUGIN_FILE ),
			[],
			AssetHelper::version( $style_path )
		);

		$js_path = 'build/cross-course-dashboard.js';
		wp_register_script_module(
			'dhcc-cross-course-dashboard',
			plugins_url( $js_path, DHCC_PLUGIN_FILE ),
			[],
			AssetHelper::version( $js_path )
		);
		wp_enqueue_script_module( 'dhcc-cross-course-dashboard' );

		// The "Next dispatch" tab (slug `week`, kept for old links) folds in the former Weekly Overview — enqueue its
		// prompt-modal module (W4), but only on that tab: the tabs are full-page links,
		// so the default "All courses" tab never uses it (PERF-28e).
		if ( 'week' === self::current_tab() ) {
			require_once DHCC_PLUGIN_DIR . '/src/php/services/WeeklyOverviewPage.php';
			WeeklyOverviewPage::enqueue_module();
		}
	}

	/**
	 * The Overview tab this request shows: `courses` (default), `week` or `log`.
	 *
	 * The one resolver behind both render_page() and enqueue_assets(), so the rendered tab
	 * and the enqueued module cannot diverge.
	 *
	 * @return string
	 */
	private static function current_tab(): string {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'courses'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab selector.
		return in_array( $tab, [ 'courses', 'week', 'log' ], true ) ? $tab : 'courses';
	}

	/**
	 * Page slug this Overview view is registered under.
	 *
	 * Centralised so the W4 landing swap (Overview → top-level slug) is a
	 * one-line change and every tab/link follows it.
	 *
	 * @return string
	 */
	private function current_slug(): string {
		return 'dantian-course-cadence';
	}

	/**
	 * Render the Overview page — three tabs: "All courses" (the cross-course
	 * dashboard), "Next dispatch" (the former Weekly Overview, folded in) and
	 * "Activity log" (the read-only activity log, M3).
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'dantian-course-cadence' ), '', [ 'response' => 403 ] );
		}

		self::prime_option_caches();

		$current_tab = self::current_tab();

		$base_url = add_query_arg( [ 'page' => $this->current_slug() ], admin_url( 'admin.php' ) );
		$labels   = CourseHelper::labels();

		echo '<div class="wrap dcc-settings-page">';
		echo '<a class="dcc-skip-link dcc-sr-only-focusable" href="#dcc-main-content">' . esc_html__( 'Skip to main content', 'dantian-course-cadence' ) . '</a>';
		// UX-12: the breadcrumb ends on the tab being read; the first tab is the Overview itself.
		$tab_names = [
			'week' => __( 'Next dispatch', 'dantian-course-cadence' ),
			'log'  => __( 'Activity log', 'dantian-course-cadence' ),
		];
		if ( isset( $tab_names[ $current_tab ] ) ) {
			AdminPageHelpers::render_breadcrumb( $tab_names[ $current_tab ], '', '', $base_url, __( 'Overview', 'dantian-course-cadence' ) );
		} else {
			AdminPageHelpers::render_breadcrumb( __( 'Overview', 'dantian-course-cadence' ) );
		}
		printf( '<h1 class="wp-heading-inline">%s</h1>', esc_html__( 'Overview', 'dantian-course-cadence' ) );

		/*
		 * State-aware primary action (UX-5, 2026-08-26). Overview previously offered a
		 * single control — the year/course Filter — so the screen a user lands on first
		 * reported state and proposed nothing: forward momentum stalled immediately.
		 *
		 * The action follows the site's actual state rather than being a fixed link:
		 * students waiting on catch-up are the most urgent thing the plugin knows about,
		 * so they win; otherwise the honest next step is the screen where the work
		 * happens.
		 *
		 * WP-native `page-title-action` (R32), NOT `dcc-button`: 2E-404 reserves the dcc-button
		 * language for frontend member-facing surfaces and requires WP-native button
		 * classes on admin pages. The first version of this used dcc-button and
		 * tests/unit/admin-buttons-wp-native.test.php caught it.
		 */
		$dhcc_next_url   = admin_url( 'admin.php?page=dantian-course-cadence-workspace' );
		$dhcc_next_label = __( 'Go to Timelines & Prompts', 'dantian-course-cadence' );
		$dhcc_show_next  = true;

		$dhcc_totals        = ( new PendingCatchupService() )->get_pending_totals();
		$dhcc_waiting       = isset( $dhcc_totals['total_students'] ) ? (int) $dhcc_totals['total_students'] : 0;
		$dhcc_first_pending = $dhcc_totals['courses'][0] ?? null;
		// UXR-F1b: the CTA asks a CROSS-COURSE question ("Review N students
		// needing catch-up") but UXR-F1 could only point it at the FIRST course
		// with pending items — honest, but still a partial answer. The cross-course
		// review surface now lives at render_pending_catchups_panel() below (with
		// per-student detail — UXR-F1b), so point the CTA at that panel's anchor
		// instead of a single course's workspace. Still gated on $dhcc_first_pending
		// so a totals/courses disagreement (waiting > 0 but no course row) falls
		// back to the generic workspace link rather than link to a panel that
		// won't render (render_pending_catchups_panel() returns early when
		// $totals['courses'] is empty).
		// When students are waiting, the pending panel (first on the courses
		// tab) IS the hero with the single filled primary action, so no
		// separate CTA is rendered: one that only scrolls to a panel already
		// on screen is a dead primary.
		if ( $dhcc_waiting > 0 && null !== $dhcc_first_pending ) {
			$dhcc_show_next = false;
		}
		// R2-07: until a class (or, under an LMS, a course) exists the workspace has nothing to show, so the
		// header offers nothing; the welcome panel's own button is the first open step's action.
		if ( self::setup_awaits_first_class() ) {
			$dhcc_show_next = false;
		}

		// R32: the state-aware action and Print view share the one page-actions row beside the title.
		// The Activity log tab prints the audit-log report; the other tabs print their own.
		AdminPageHelpers::render_page_actions(
			$dhcc_show_next ? [
				'url'   => $dhcc_next_url,
				'label' => $dhcc_next_label,
			] : [],
			'log' === $current_tab ? 'audit-log' : 'overview',
			'log' === $current_tab ? '' : $current_tab
		);

		// R-03: the outcome of the setup checklist's "Create student page" action.
		StudentPageSetup::render_notice();

		echo '<nav class="dcc-settings-tabs" aria-label="' . esc_attr__( 'Overview views', 'dantian-course-cadence' ) . '">';
		printf(
			'<a href="%s" class="dcc-settings-tab%s"%s>%s</a>',
			esc_url( add_query_arg( 'tab', 'courses', $base_url ) ),
			'courses' === $current_tab ? ' dcc-settings-tab--active' : '',
			'courses' === $current_tab ? ' aria-current="page"' : '',
			esc_html( $labels['all_items'] )
		);
		printf(
			'<a href="%s" class="dcc-settings-tab%s"%s>%s</a>',
			esc_url( add_query_arg( 'tab', 'week', $base_url ) ),
			'week' === $current_tab ? ' dcc-settings-tab--active' : '',
			'week' === $current_tab ? ' aria-current="page"' : '',
			esc_html( $tab_names['week'] )
		);
		printf(
			'<a href="%s" class="dcc-settings-tab%s"%s>%s</a>',
			esc_url( add_query_arg( 'tab', 'log', $base_url ) ),
			'log' === $current_tab ? ' dcc-settings-tab--active' : '',
			'log' === $current_tab ? ' aria-current="page"' : '',
			esc_html( $tab_names['log'] )
		);
		echo '</nav>';

		echo '<div id="dcc-main-content" class="dcc-settings-tab-body" tabindex="-1">';
		$this->render_report( $current_tab );
		echo '</div>';

		echo '</div>'; // .wrap
	}

	/**
	 * Render one Overview tab's report body — no wrap, heading or tab nav.
	 *
	 * Shared by render_page() and the standalone print view (AdminPrintView), so the
	 * printed report is the screen's own markup, not a copy of it. The print view loads none of the
	 * screen's scripts, so it asks for the read-only report: same figures, no controls (R-05).
	 *
	 * @param string $tab       `courses`, `week` or `log`; anything else renders `courses`.
	 * @param bool   $read_only True for the print view: the filter as text, no forms or buttons.
	 */
	public function render_report( string $tab, bool $read_only = false ): void {
		// Defense-in-depth: public now that the print view calls it too.
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( 'week' === $tab ) {
			echo '<div class="dcc-settings-panel">';
			require_once DHCC_PLUGIN_DIR . '/src/php/services/WeeklyOverviewPage.php';
			( new WeeklyOverviewPage() )->render_within_host( $this->current_slug(), 'week', $read_only );
			echo '</div>';
		} elseif ( 'log' === $tab ) {
			// M3: the audit trail is the Activity log tab. Its own GET filter form posts back to this tab.
			echo '<div class="dcc-settings-panel">';
			( new AuditLogPage() )->render_log_table( $this->current_slug(), 'log' );
			echo '</div>';
		} else {
			$this->render_courses_tab( $read_only );
		}
	}

	/**
	 * Load, in one query, the options and transients the Overview reads one by one otherwise (R41).
	 *
	 * The two cache generations are not autoloaded on purpose (every write rewrites them), and the
	 * SetupProgress inputs are often absent; either way a cold object cache costs one query per
	 * name. wp_prime_option_caches() (WP 6.4) fetches the lot in a single statement and records the
	 * absent names, so the reads that follow are cache hits. The delivery-stats and pending-totals
	 * transients are options too unless an external object cache holds them, so they are primed
	 * only then (value and timeout, which core reads as a pair).
	 */
	private static function prime_option_caches(): void {
		$names = [
			EmailTrackingRepository::STATS_GENERATION_OPTION,
			PendingCatchupService::SUMMARY_GENERATION_OPTION,
			'dhcc_schedule_saved',
			'dhcc_email_day',
			SetupProgress::TEST_EMAIL_OPTION,
			StudentPageSetup::OPTION,
			'dhcc_email_prefs_url',
		];
		if ( ! wp_using_ext_object_cache() ) {
			foreach ( [ EmailTrackingRepository::STATS_TRANSIENT, PendingCatchupService::TOTALS_TRANSIENT ] as $transient ) {
				$names[] = '_transient_' . $transient;
				$names[] = '_transient_timeout_' . $transient;
			}
		}
		wp_prime_option_caches( $names );
	}

	/**
	 * Parse the posted Overview course filter value.
	 *
	 * Negative-safe: absint() would map "-1" ("Active courses only") to course 1.
	 *
	 * @param mixed $raw Raw (already unslashed/sanitised) request value, or null when absent.
	 * @return int 0 = All courses (absent / non-numeric / zero), -1 = Active courses only, N = one course ID.
	 */
	public static function parse_course_filter( $raw ): int {
		if ( ! is_scalar( $raw ) || ! is_numeric( (string) $raw ) ) {
			return 0;
		}
		$value = (int) $raw;
		return $value < 0 ? -1 : $value;
	}

	/**
	 * Narrow a course list by the Overview course filter.
	 *
	 * @param object[] $courses           Course objects exposing an ID property.
	 * @param int      $filter            0 = all, -1 = active only, N = that course only.
	 * @param int[]    $active_course_ids IDs of courses with an active timeline (used for -1).
	 * @return object[] Filtered courses, re-indexed.
	 */
	public static function apply_course_filter( array $courses, int $filter, array $active_course_ids ): array {
		if ( 0 === $filter ) {
			return array_values( $courses );
		}
		if ( $filter < 0 ) {
			$active = array_map( 'intval', $active_course_ids );
			return array_values(
				array_filter(
					$courses,
					static function ( $c ) use ( $active ) {
						return in_array( (int) $c->ID, $active, true );
					}
				)
			);
		}
		return array_values(
			array_filter(
				$courses,
				static function ( $c ) use ( $filter ) {
					return (int) $c->ID === $filter;
				}
			)
		);
	}

	/**
	 * Render the "All courses" tab (the cross-course dashboard).
	 *
	 * @param bool $read_only True for the print view: the filter as text, no forms or buttons.
	 */
	private function render_courses_tab( bool $read_only = false ): void {
		$labels      = CourseHelper::labels();
		$provider    = Providers\LmsProviderRegistry::active();
		$all_courses = [];
		// PERF-2026-03: build lightweight course objects from the provider's
		// already-loaded data ( id + title ) rather than re-hydrating a full
		// WP_Post per course — this page only consumes ->ID and ->post_title.
		foreach ( $provider?->get_courses() ?? [] as $c ) {
			$obj             = new \stdClass();
			$obj->ID         = (int) $c['id'];
			$obj->post_title = $c['title'] ?? '';
			$all_courses[]   = $obj;
		}
		$timeline_service = new TimelineService();
		$edit_repo        = new PromptEditRepository();
		$email_tracking   = new EmailTrackingService();
		$audit_service    = new AuditService();

		// Year filter (UXR-F2) — native/class-backed courses store their year
		// structurally (year_label in dthub_classes); the title regex remains a
		// fallback for non-native providers, whose courses are posts and may
		// legitimately carry the year in the title. See course_years().
		$native_year_map = CourseYearResolver::native_class_years();
		$available_years = CourseYearResolver::extract_years_from_courses( $all_courses, $native_year_map );
		$filter_year     = isset( $_GET['dhcc_year'] ) ? sanitize_text_field( wp_unslash( $_GET['dhcc_year'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display filter, no state change.

		// One default-year rule for every year filter (R7): the site's year when a class has it, else all.
		if ( '' === $filter_year ) {
			$filter_year = CourseYearResolver::default_year( $available_years, count( $all_courses ) );
		}

		// Filter courses by year (structured field first, title regex fallback —
		// same source as $available_years, so a selectable year always matches).
		$year_courses = $all_courses;
		if ( 'all' !== $filter_year ) {
			$year_courses = array_filter(
				$all_courses,
				function ( $c ) use ( $filter_year, $native_year_map ) {
					return CourseYearResolver::matches_year( $c, $filter_year, $native_year_map );
				}
			);
		}

		$year_chosen = ( 'all' !== $filter_year );

		$id_of = static function ( $c ) {
			return (int) $c->ID;
		};

		// Course filter, whatever the year (R-01). 0 = All courses (the default), -1 = Active courses
		// only, N = one course. parse_course_filter() is negative-safe: absint() would turn "-1" into
		// course 1. A class outside the chosen year (a no-JS year/class mismatch) falls back to 0, so the
		// page shows every class of that year rather than an empty result.
		$filter_course = 0;
		if ( isset( $_GET['course_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display filter, no state change.
			$filter_course = self::parse_course_filter( sanitize_text_field( wp_unslash( $_GET['course_id'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display filter, no state change.
			if ( $filter_course > 0 && ! in_array( $filter_course, array_map( $id_of, $year_courses ), true ) ) {
				$filter_course = 0;
			}
		}

		$recent_audit  = $audit_service->get_logs( [ 'limit' => 10 ] );
		$total_courses = count( $all_courses ); // Unfiltered: drives the zero-state only; the count card shows the filtered set.

		// PERF-005: Batch-fetch active timelines in a single query. "Active only" (-1) can
		// only be resolved from that lookup, so it batches over the year's courses and then
		// filters; every other filter narrows the list first so the batch stays minimal.
		if ( -1 === $filter_course ) {
			$timelines_map = $timeline_service->get_active_timelines_for_courses( array_map( $id_of, $year_courses ) );
			$courses       = self::apply_course_filter( $year_courses, $filter_course, array_keys( $timelines_map ) );
			$course_ids    = array_map( $id_of, $courses );
		} else {
			$courses       = self::apply_course_filter( $year_courses, $filter_course, [] );
			$course_ids    = array_map( $id_of, $courses );
			$timelines_map = $timeline_service->get_active_timelines_for_courses( $course_ids );
		}

		// H-1: every figure under the filter form follows the classes the filter selects. The
		// unfiltered state (All years, All classes) keeps the site-wide queries, which also count
		// records of classes the provider no longer lists. Recent Activity is the one exception:
		// the audit log has no class scope, so it stays site-wide and says so.
		$is_filtered = $year_chosen || 0 !== $filter_course;
		$scope_ids   = $is_filtered ? $course_ids : null;
		$edit_stats  = $edit_repo->get_edit_stats( $scope_ids );
		$email_stats = $email_tracking->get_global_delivery_stats( null, null, $scope_ids );

		// PERF-1: batch the upcoming-timeline lookup for the courses WITHOUT an active
		// timeline, mirroring the active-timeline batch above. The per-course upcoming
		// lookup in the loop below was an uncached N+1 on this admin landing page.
		$no_active_ids = array_values(
			array_filter(
				$course_ids,
				static function ( $cid ) use ( $timelines_map ) {
					return ! isset( $timelines_map[ $cid ] );
				}
			)
		);
		$upcoming_map  = $timeline_service->get_upcoming_timelines_for_courses( $no_active_ids );

		$courses_with_timeline = 0;
		$timeline_data         = [];
		$upcoming_data         = [];
		foreach ( $courses as $course ) {
			$timeline = $timelines_map[ (int) $course->ID ] ?? null;
			if ( $timeline ) {
				++$courses_with_timeline;
				// M-3: a Rolling timeline has no single current week — each student counts from their own
				// enrolment, so the timeline's age (what this call returns without one) is nobody's week.
				$current_week    = TimelineService::is_rolling( $timeline ) ? 0 : $timeline_service->calculate_week_number( $timeline, current_time( 'mysql' ) );
				$timeline_data[] = [
					'course'    => $course->post_title,
					'course_id' => $course->ID,
					'type'      => $timeline['timeline_type'],
					'week'      => $current_week,
					'start'     => $timeline['start_date'],
					'end'       => $timeline['end_date'],
					'id'        => (int) $timeline['id'],
					'total'     => TimelineService::get_total_weeks( $timeline ),
				];
				continue;
			}
			// R2-13: a configured-but-not-yet-started timeline was invisible here —
			// an admin couldn't tell the course was set up without opening the
			// workspace. Resolved from the single batched lookup above (PERF-1).
			$upcoming = $upcoming_map[ (int) $course->ID ] ?? null;
			if ( $upcoming ) {
				$upcoming_data[] = [
					'course'    => $course->post_title,
					'course_id' => $course->ID,
					'type'      => $upcoming['timeline_type'],
					'start'     => $upcoming['start_date'],
				];
			}
		}

		// R2-02: which weeks of the running fixed timelines have a student prompt, in ONE query
		// however many classes are listed. Only a fixed timeline has a current week to check.
		$student_weeks = ( new PromptRepository() )->student_weeks_by_timeline(
			array_column(
				array_filter(
					$timeline_data,
					static fn( array $t ): bool => $t['total'] > 0 && $t['week'] > 0
				),
				'id'
			)
		);

		// Zero-state (W6): nothing is set up yet — guide the operator to the
		// three first-run steps instead of showing empty cards and tables.
		if ( 0 === $total_courses ) {
			if ( $read_only ) {
				echo '<p>' . esc_html( $labels['not_found'] ) . '</p>';
				return;
			}
			$this->render_empty_state();
			return;
		}

		// Classes exist but go-live is unfinished: keep the same checklist Settings shows,
		// as a compact strip, until SetupProgress::is_complete() (one gate for both screens).
		// It is a to-do list with its own buttons, not report content, so it is not printed.
		if ( ! $read_only ) {
			$this->render_setup_strip();
		}

		// Pending catch-ups callout (2026-07-23): students behind on guidance
		// must be visible from the landing page — previously the only surface
		// was the banner inside the per-course timeline workspace, which is
		// invisible unless the operator happens to open that course.
		$pending_service = new PendingCatchupService();
		$pending_totals  = $pending_service->get_pending_totals();
		PendingCatchupPanel::render( $pending_totals, $scope_ids, $read_only );

		// D-35s: prompts moved into a week already sent, each with Send now / Dismiss.
		require_once DHCC_PLUGIN_DIR . '/src/php/services/SendNowPanel.php';
		SendNowPanel::render( $scope_ids, $read_only );

		// S2 (D-18, D-25): linked prompts whose session moved or is gone, each with Move / Keep / Unlink.
		require_once DHCC_PLUGIN_DIR . '/src/php/services/SessionFlagPanel.php';
		SessionFlagPanel::render( $scope_ids, $read_only );

		// Filter + KPI panel.
		echo '<div class="dcc-settings-panel">';

		// Year + course filter: a form on the screen, the filter in force as text on the print view.
		if ( $read_only ) {
			$scope_text = -1 === $filter_course ? $labels['active_only'] : $labels['all_items'];
			if ( $filter_course > 0 ) {
				$scope_text = implode( ', ', array_column( $courses, 'post_title' ) );
			}
			CourseYearResolver::render_report_scope( $filter_year, $labels['filter_label'], $scope_text, CourseHelper::count_label( count( $courses ) ) );
		} else {
			$this->render_courses_filter( $all_courses, $year_courses, $filter_year, $filter_course, $available_years, $native_year_map );
		}

		// Summary cards row. All four KPI cards link to a drill-down destination so
		// affordance is consistent (2E-303) — none render as an inert-looking card.
		require_once DHCC_PLUGIN_DIR . '/src/php/native/NativeClassesAdminPage.php';
		$native        = Native\NativeClassesAdminPage::should_register();
		$workspace_url = admin_url( 'admin.php?page=dantian-course-cadence-workspace' );
		// The Classes admin page only exists for the native course/class provider
		// (see AdminService::polish_submenu — "Classes (Native only)"); when a
		// third-party LMS provider is active, the Timelines & Prompts workspace is
		// where courses are selected and managed, so route the card there instead.
		$courses_url = $native ? admin_url( 'admin.php?page=dantian-course-cadence-classes' ) : $workspace_url;

		echo '<div class="dcc-dashboard-cards dcc-card-grid dcc-card-grid--six">'; // RF-17: always six cards; cards.css splits them evenly.
		// L-16: the provider's own singular/plural noun (D0030) by count, so "1 Class", not "1 Classes".
		$this->render_card( 1 === count( $courses ) ? $labels['singular'] : $labels['plural'], count( $courses ), 'neutral', $courses_url );
		// Counts courses with an ACTIVE timeline (not every timeline that exists) —
		// the label must say so to match the "Active Timelines" table below (R-11).
		$this->render_card( __( 'With Active Timeline', 'dantian-course-cadence' ), $courses_with_timeline, 'info', $workspace_url );
		// L-16: each card label agrees with its value ("1 Student to Catch Up", not "1 Students ...").
		$pending_edits = (int) ( $edit_stats['pending'] ?? 0 );
		$this->render_card(
			_n( 'Pending Suggestion', 'Pending Suggestions', $pending_edits, 'dantian-course-cadence' ),
			$pending_edits,
			'warning',
			admin_url( 'admin.php?page=dantian-course-cadence-pending' )
		);
		// Students behind on guidance (2026-07-23). When > 0 the card jumps to
		// the catch-ups callout above; when clear it routes to the workspace
		// (where per-course pending banners would appear as students fall behind).
		// The panel above stays site-wide; the card counts the people behind in the filtered classes.
		$catchup_students = null === $scope_ids ? (int) $pending_totals['total_students'] : $pending_service->count_students_in( $pending_totals, $scope_ids );
		$this->render_card(
			_n( 'Student to Catch Up', 'Students to Catch Up', $catchup_students, 'dantian-course-cadence' ), // Same msgids as PendingCatchupPanel::kpi_label(), which refreshes this card in place (R2-06).
			$catchup_students,
			$catchup_students > 0 ? 'warning' : 'success',
			$catchup_students > 0 ? '#dcc-pending-catchups' : $workspace_url,
			'catchup' // R2-06: the marker the panel's script finds this card by to refresh it in place.
		);
		$items_delivered = (int) ( $email_stats['sent'] ?? 0 );
		$this->render_card(
			_n( 'Guidance item delivered', 'Guidance items delivered', $items_delivered, 'dantian-course-cadence' ),
			$items_delivered,
			'success',
			admin_url( 'admin.php?page=dantian-course-cadence-emails' )
		);
		$items_failed = (int) ( $email_stats['failed'] ?? 0 );
		$this->render_card(
			_n( 'Guidance item failed', 'Guidance items failed', $items_failed, 'dantian-course-cadence' ),
			$items_failed,
			$items_failed > 0 ? 'error' : 'success',
			admin_url( 'admin.php?page=dantian-course-cadence-emails' )
		);
		echo '</div>';
		echo '</div>'; // .dcc-settings-panel (filter + KPI)

		// Two-column layout — active timelines + recent activity.
		echo '<div class="dcc-settings-panel">';
		echo '<div class="dcc-two-col">';

		// Active timelines.
		echo '<div class="dcc-two-col__main">';
		echo '<h2>' . esc_html__( 'Active Timelines', 'dantian-course-cadence' ) . '</h2>';
		if ( ! empty( $timeline_data ) ) {
			echo '<table class="widefat striped"><thead><tr>';
			echo '<th scope="col">' . esc_html( $labels['singular'] ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'Type', 'dantian-course-cadence' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'Current Week', 'dantian-course-cadence' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'End Date', 'dantian-course-cadence' ) . '</th>';
			echo '</tr></thead><tbody>';

			$has_rolling = false;
			$week_label  = static function ( array $t ) use ( &$has_rolling ): string {
				if ( TimelineService::is_rolling( [ 'timeline_type' => $t['type'] ] ) ) {
					$has_rolling = true;
					return __( 'Per student', 'dantian-course-cadence' );
				}
				return $t['week'] > 0 ? (string) $t['week'] : '—';
			};

			foreach ( $timeline_data as $t ) {
				// FR-2: rolling timelines are open-ended (stored with a far-future
				// sentinel end date). Showing "December 31, 2099" is meaningless to an
				// operator — render "Ongoing" instead. Fixed timelines show the real date.
				$end_label = TimelineService::is_rolling( [ 'timeline_type' => $t['type'] ] )
					? __( 'Ongoing', 'dantian-course-cadence' )
					// R2-9: render as a date, not a raw midnight datetime.
					: date_i18n( get_option( 'date_format' ), strtotime( $t['end'] ) );
				$workspace_url = admin_url( 'admin.php?page=dantian-course-cadence-workspace&dhcc_course_id=' . (int) $t['course_id'] );
				// R2-02: warn when the week students are in, or the next one, has no student prompt.
				$gap_week = 0;
				if ( $t['total'] > 0 && $t['week'] > 0 ) {
					foreach ( [ $t['week'], $t['week'] + 1 ] as $check_week ) {
						if ( $check_week <= $t['total'] && ! in_array( $check_week, $student_weeks[ $t['id'] ] ?? [], true ) ) {
							$gap_week = $check_week;
							break;
						}
					}
				}
				printf(
					'<tr><th scope="row"><a href="%s">%s</a></th><td>%s</td><td>%s',
					esc_url( $workspace_url ),
					esc_html( $t['course'] ),
					// The stored type can be a legacy value ('semester', 'enrolment'):
					// label the canonical type, as the Timelines editor does.
					'rolling' === TimelineService::canonical_type( (string) $t['type'] )
						? esc_html__( 'Rolling', 'dantian-course-cadence' )
						: esc_html__( 'Fixed period', 'dantian-course-cadence' ),
					esc_html( $week_label( $t ) )
				);
				if ( $gap_week > 0 ) {
					printf(
						'<br><a class="dcc-stat--warning" href="%s">%s</a>',
						esc_url( $workspace_url ),
						esc_html(
							sprintf(
								/* translators: %d: week number that has no prompt for students */
								__( 'No student prompt for week %d', 'dantian-course-cadence' ),
								$gap_week
							)
						)
					);
				}
				printf( '</td><td>%s</td></tr>', esc_html( $end_label ) );
			}

			echo '</tbody></table>';
			if ( $has_rolling ) {
				echo '<p class="description">' . esc_html__( 'Rolling timelines count weeks from each student\'s own enrolment, so they have no single current week.', 'dantian-course-cadence' ) . '</p>';
			}
		} else {
			echo '<p>' . esc_html__( 'No active timelines.', 'dantian-course-cadence' ) . '</p>';
		}

		// R2-13: upcoming (configured, not yet started) timelines.
		if ( ! empty( $upcoming_data ) ) {
			echo '<h2>' . esc_html__( 'Upcoming Timelines', 'dantian-course-cadence' ) . '</h2>';
			echo '<table class="widefat striped"><thead><tr>';
			echo '<th scope="col">' . esc_html( $labels['singular'] ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'Type', 'dantian-course-cadence' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'Starts', 'dantian-course-cadence' ) . '</th>';
			echo '</tr></thead><tbody>';
			foreach ( $upcoming_data as $u ) {
				printf(
					'<tr><th scope="row"><a href="%s">%s</a></th><td>%s</td><td>%s</td></tr>',
					esc_url( admin_url( 'admin.php?page=dantian-course-cadence-workspace&dhcc_course_id=' . (int) $u['course_id'] ) ),
					esc_html( $u['course'] ),
					esc_html( ucfirst( $u['type'] ) ),
					esc_html( date_i18n( get_option( 'date_format' ), strtotime( $u['start'] ) ) )
				);
			}
			echo '</tbody></table>';
		}
		echo '</div>';

		// Recent activity.
		echo '<div class="dcc-two-col__aside">';
		if ( $is_filtered ) {
			// The audit log has no class scope, so say that this list ignores the filter.
			printf(
				'<h2>%s</h2>',
				esc_html(
					sprintf(
						/* translators: 1: "Recent Activity" heading, 2: the all-classes label (e.g. "All classes") */
						__( '%1$s (%2$s)', 'dantian-course-cadence' ),
						__( 'Recent Activity', 'dantian-course-cadence' ),
						$labels['all_items']
					)
				)
			);
		} else {
			echo '<h2>' . esc_html__( 'Recent Activity', 'dantian-course-cadence' ) . '</h2>';
		}
		if ( ! empty( $recent_audit ) ) {
			// PERF-013: batch-load all audit log user IDs in a single query before.
			// the render loop instead of calling get_user_by() once per log entry.
			$audit_user_ids = array_filter( array_unique( array_column( $recent_audit, 'user_id' ) ) );
			$audit_users    = ! empty( $audit_user_ids ) ? UserBatchLoader::load_users( $audit_user_ids ) : [];

			// PERF-14: resolve every row's "Course — Week N" context from one lookup, not per row.
			$contexts = AuditLogPage::context_labels( $recent_audit );

			echo '<ul class="dcc-activity-list">';
			foreach ( $recent_audit as $i => $log ) {
				$uid  = (int) ( $log['user_id'] ?? 0 );
				$user = $uid > 0 && isset( $audit_users[ $uid ] ) ? $audit_users[ $uid ] : null;
				$name = $user ? $user->display_name : __( 'System', 'dantian-course-cadence' );
				// R-12: same "Course — Week N" context the full Activity log shows (one formatter, two readers).
				$context = $contexts[ $i ] ?? '';
				printf(
					'<li class="dcc-activity-item">%s%s — <small>%s</small></li>',
					// RJ-22: one whole translated sentence per (action, entity) pair, not spliced fragments.
					esc_html( AuditLogPage::activity_sentence( $name, (string) ( $log['action'] ?? '' ), (string) ( $log['entity_type'] ?? '' ) ) ),
					'' !== $context ? ' (' . esc_html( $context ) . ')' : '',
					// D-20: dhcc_audit_log.created_at is UTC — show it in the site timezone.
					esc_html( DateHelper::format_utc_for_display( $log['created_at'] ?? '' ) )
				);
			}
			echo '</ul>';
		} else {
			echo '<p>' . esc_html__( 'No recent activity.', 'dantian-course-cadence' ) . '</p>';
		}
		// 2E-402: route from the 10-row "Recent Activity" summary to the full, filterable
		// audit log (the Overview "Activity log" tab, M3) — otherwise there is no path to it.
		printf(
			'<p class="dcc-activity-viewall"><a href="%s">%s</a></p>',
			esc_url( admin_url( 'admin.php?page=' . $this->current_slug() . '&tab=log' ) ),
			esc_html__( 'View the full activity log →', 'dantian-course-cadence' )
		);
		echo '</div>';

		echo '</div>'; // .dcc-two-col
		echo '</div>'; // .dcc-settings-panel

		// Edit suggestions summary.
		echo '<div class="dcc-settings-panel">';
		echo '<h2>' . esc_html__( 'Edit Suggestions Summary', 'dantian-course-cadence' ) . '</h2>';
		echo '<table class="widefat striped dcc-edit-stats">';
		echo '<caption class="screen-reader-text">' . esc_html__( 'Edit Suggestions Summary', 'dantian-course-cadence' ) . '</caption><tbody>';
		// 2E-007: a non-zero count links to where those suggestions are. Pending is the queue; the rest are
		// reviewed (or all) suggestions, recorded in the Activity log. The log has no class scope and
		// retention may have pruned old rows, so the link text promises nothing about how many it holds.
		$rows = array(
			array(
				'label' => __( 'Total Suggestions', 'dantian-course-cadence' ),
				'class' => '',
				'count' => (int) ( $edit_stats['total'] ?? 0 ),
				'url'   => AuditLogPage::edit_suggestions_url(),
				'hint'  => __( 'see edit suggestions in the Activity log', 'dantian-course-cadence' ),
			),
			array(
				'label' => __( 'Pending', 'dantian-course-cadence' ),
				'class' => 'dcc-stat--warning',
				'count' => (int) ( $edit_stats['pending'] ?? 0 ),
				'url'   => admin_url( 'admin.php?page=dantian-course-cadence-pending' ),
				'hint'  => __( 'review in Pending Suggestions', 'dantian-course-cadence' ),
			),
			array(
				'label' => __( 'Approved', 'dantian-course-cadence' ),
				'class' => 'dcc-stat--success',
				'count' => (int) ( $edit_stats['approved'] ?? 0 ),
				'url'   => AuditLogPage::edit_suggestions_url( 'approved' ),
				'hint'  => __( 'see approvals in the Activity log', 'dantian-course-cadence' ),
			),
			array(
				'label' => __( 'Rejected', 'dantian-course-cadence' ),
				'class' => 'dcc-stat--error',
				'count' => (int) ( $edit_stats['rejected'] ?? 0 ),
				'url'   => AuditLogPage::edit_suggestions_url( 'rejected' ),
				'hint'  => __( 'see rejections in the Activity log', 'dantian-course-cadence' ),
			),
		);
		foreach ( $rows as $row ) {
			printf( '<tr><th scope="row">%s</th><td>', esc_html( $row['label'] ) );
			if ( $row['count'] > 0 ) {
				printf( '<a href="%s">', esc_url( $row['url'] ) );
			}
			echo '<strong';
			if ( '' !== $row['class'] ) {
				printf( ' class="%s"', esc_attr( $row['class'] ) );
			}
			echo '>' . (int) $row['count'] . '</strong>';
			if ( $row['count'] > 0 ) {
				printf( '<span class="screen-reader-text"> %s</span></a>', esc_html( $row['hint'] ) );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		echo '</div>'; // .dcc-settings-panel
	}

	/**
	 * Render the "All courses" tab's year + course filter form.
	 *
	 * @param object[]           $all_courses     Every course.
	 * @param object[]           $year_courses    The chosen year's courses.
	 * @param string             $filter_year     Selected year, or 'all'.
	 * @param int                $filter_course   0 = all, -1 = active only, N = that course only.
	 * @param array<int, string> $available_years Years on offer.
	 * @param array<int, string> $native_year_map Map of native class ID => year_label.
	 */
	private function render_courses_filter( array $all_courses, array $year_courses, string $filter_year, int $filter_course, array $available_years, array $native_year_map ): void {
		$labels      = CourseHelper::labels();
		$year_chosen = ( 'all' !== $filter_year );
		$page_url    = add_query_arg( [ 'page' => $this->current_slug() ], admin_url( 'admin.php' ) );
		echo '<form method="get" action="' . esc_url( $page_url ) . '" class="dcc-year-filter" aria-label="' . esc_attr( $labels['filter_aria'] ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( $this->current_slug() ) . '" />';
		echo '<input type="hidden" name="tab" value="courses" />';

		// Year dropdown (shared with the Next dispatch tab).
		CourseYearResolver::render_year_select( $filter_year, $available_years );

		// Course dropdown. Always enabled (R-01): every class is an option and carries the years it
		// belongs to, and the ones outside the chosen year are hidden and disabled, so the no-JS view
		// lists only that year's classes while the script re-shows them when the year changes.
		printf( ' <label for="dcc-course-filter"><strong>%s</strong> </label>', esc_html( $labels['filter_label'] ) );
		echo '<select id="dcc-course-filter" name="course_id">';
		// R-5: both defaults are filter SCOPES, not a "pick a course" prompt, so phrase them
		// as a parallel pair of selector choices ("All courses" / "Active courses only")
		// rather than the declarative "Courses with active timelines" that read as a mode label.
		// "All courses" (0) is the default.
		printf(
			'<option value="0"%s>%s</option>',
			selected( $filter_course, 0, false ),
			esc_html( $labels['all_items'] )
		);
		printf(
			'<option value="-1"%s>%s</option>',
			selected( $filter_course, -1, false ),
			esc_html( $labels['active_only'] )
		);
		$year_course_ids = array_map( static fn( $c ): int => (int) $c->ID, $year_courses );
		foreach ( $all_courses as $c ) {
			$course_option_id = absint( $c->ID );
			$in_year          = in_array( $course_option_id, $year_course_ids, true );
			printf(
				'<option value="%s" data-years="%s"%s%s>%s</option>',
				esc_attr( (string) $course_option_id ),
				esc_attr( implode( ' ', CourseYearResolver::course_years( $c, $native_year_map ) ) ),
				selected( $filter_course, $course_option_id, false ),
				$in_year ? '' : ' hidden disabled',
				esc_html( $c->post_title )
			);
		}
		echo '</select>';
		printf( ' <button type="submit" class="button">%s</button>', esc_html__( 'Filter', 'dantian-course-cadence' ) );

		// L-20f: the count is a results summary, so it follows the controls that set it.
		if ( ! empty( $available_years ) ) {
			// R7: a chosen year hides the classes of other years, so say which year this is, how many
			// classes sit elsewhere, and offer the all-years view.
			$hidden_count = $year_chosen ? count( $all_courses ) - count( $year_courses ) : 0;
			CourseYearResolver::render_scope(
				$filter_year,
				CourseHelper::count_label( count( $year_courses ) ),
				$hidden_count,
				add_query_arg(
					[
						'tab'       => 'courses',
						'dhcc_year' => 'all',
					],
					$page_url
				)
			);
		}
		echo '</form>';
	}

	/**
	 * Render the compact "finish setting up" strip while go-live steps remain.
	 *
	 * Same SetupProgress markup as the zero-state and Settings; renders nothing once complete.
	 *
	 * @return void
	 */
	private function render_setup_strip(): void {
		$remaining = 0;
		foreach ( SetupProgress::steps() as $step ) {
			if ( ! $step['done'] ) {
				++$remaining;
			}
		}
		if ( 0 === $remaining ) {
			return;
		}

		echo '<div class="dcc-settings-panel">';
		echo '<h2>' . esc_html(
			sprintf(
				/* translators: %d: number of setup steps still to do */
				_n( 'Finish setting up — %d step left', 'Finish setting up — %d steps left', $remaining, 'dantian-course-cadence' ),
				$remaining
			)
		) . '</h2>';
		echo '<ol class="dcc-setup-list">';
		SetupProgress::render_items();
		echo '</ol>';
		echo '</div>';
	}

	/**
	 * The first setup step still open, or null once every step is done.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function first_open_setup_step(): ?array {
		foreach ( SetupProgress::steps() as $step ) {
			if ( ! $step['done'] ) {
				return $step;
			}
		}
		return null;
	}

	/**
	 * Whether the first open setup step is creating the first class (native) or course (LMS).
	 *
	 * Until then no timeline can exist, so the Timelines & Prompts workspace has nothing to offer.
	 *
	 * @return bool
	 */
	private static function setup_awaits_first_class(): bool {
		$first_open = self::first_open_setup_step();
		return null !== $first_open && in_array( $first_open['key'], [ 'classes', 'course' ], true );
	}

	/**
	 * Render the first-run zero-state for the Overview (W6).
	 *
	 * Shown when no courses/classes exist yet. Surfaces the three first-run steps
	 * with direct links, instead of empty stat cards.
	 *
	 * @return void
	 */
	private function render_empty_state(): void {
		require_once DHCC_PLUGIN_DIR . '/src/php/native/NativeClassesAdminPage.php';
		$native = Native\NativeClassesAdminPage::should_register();

		$workspace_url = admin_url( 'admin.php?page=dantian-course-cadence-workspace' );
		$classes_url   = admin_url( 'admin.php?page=dantian-course-cadence-classes&dhcc_action=add' );

		echo '<div class="dcc-empty-state" style="max-width:640px;">';
		echo '<h2>' . esc_html__( 'Welcome to Course Cadence', 'dantian-course-cadence' ) . '</h2>';
		echo '<p>' . esc_html__( 'Send your learners a steady cadence of weekly guidance emails. Here\'s how to go live:', 'dantian-course-cadence' ) . '</p>';

		// One checklist, shared with Settings → Schedule (SetupProgress).
		echo '<ol class="dcc-setup-list">';
		SetupProgress::render_items();
		echo '</ol>';

		if ( $native ) {
			printf(
				'<a href="%s" class="button button-primary">%s</a> ',
				esc_url( $classes_url ),
				esc_html__( 'Add a class', 'dantian-course-cadence' )
			);
		}
		// L-11: under an LMS with no course yet, the checklist's first step is to create one, so the
		// button goes there. R2-07: while the first step is creating the class or course, that action is
		// the only button; the Timelines & Prompts link would only be a step out of order.
		$first_open = self::first_open_setup_step();
		if ( ! $native && null !== $first_open && 'course' === $first_open['key'] && ! empty( $first_open['create_url'] ) ) {
			printf(
				'<a href="%s" class="button button-primary">%s</a>',
				esc_url( $first_open['create_url'] ),
				esc_html( CourseHelper::labels()['create_course_button'] )
			);
		} elseif ( ! self::setup_awaits_first_class() ) {
			printf(
				'<a href="%s" class="button%s">%s</a>',
				esc_url( $workspace_url ),
				$native ? '' : ' button-primary',
				esc_html__( 'Go to Timelines & Prompts', 'dantian-course-cadence' )
			);
		}

		echo '</div>';
	}

	/**
	 * Render card.
	 *
	 * @param string      $label Label.
	 * @param int         $value Value.
	 * @param string      $state Visual state: neutral|info|success|warning|error (unknown falls back to neutral).
	 * @param string|null $url   Optional drill-down URL; renders the card as a link.
	 * @param string|null $key   Optional `data-dcc-kpi` marker on the card, for a script that updates it in place.
	 */
	private function render_card( string $label, int $value, string $state = 'neutral', ?string $url = null, ?string $key = null ): void {
		// Allowlisted state word: the CSS modifier maps it to paired stripe/text tokens.
		$state = in_array( $state, array( 'neutral', 'info', 'success', 'warning', 'error' ), true ) ? $state : 'neutral';

		if ( null !== $url ) {
			printf(
				'<a href="%s" class="dcc-kpi-card-link" aria-label="%s">',
				esc_url( $url ),
				esc_attr(
					sprintf(
						/* translators: 1: metric value, 2: metric label */
						__( '%1$s %2$s — view details', 'dantian-course-cadence' ),
						number_format_i18n( $value ),
						$label
					)
				)
			);
		}

		printf(
			'<div class="dcc-kpi-card dcc-kpi-card--%s"%s>
				<div class="dcc-kpi-card__value">%s</div>
				<div class="dcc-kpi-card__label">%s</div>
			</div>',
			esc_attr( $state ),
			null === $key ? '' : ' data-dcc-kpi="' . esc_attr( $key ) . '"',
			esc_html( number_format_i18n( $value ) ),
			esc_html( $label )
		);

		if ( null !== $url ) {
			echo '</a>';
		}
	}
}
