<?php
/**
 * Cross-course pending catch-up panel.
 *
 * Extracted from CrossCourseDashboard (2026-09-04) — see /retro 2026-09-03,
 * which flagged that class at 954 LOC with four responsibilities and the
 * highest source churn of the window. This panel accounted for three of those
 * changes on its own (UXR-F1's honest CTA, the cross-course review surface,
 * and keeping that CTA outside the disclosure).
 *
 * Pure move: the method used no instance state, so it becomes a static
 * renderer with no behaviour change. It renders WHO is behind and for which
 * weeks, with per-student Send and Dismiss wired to the EXISTING
 * PendingCatchupRestController routes — no endpoint is registered here, so
 * this class adds no authorization surface.
 *
 * @since 1.0.0
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/PendingCatchupService.php';

/**
 * Renders the Overview's cross-course pending catch-up panel.
 */
final class PendingCatchupPanel {

	/**
	 * The panel heading for a count of students behind: the sentence the Overview renders, or the
	 * all-clear line at zero. The one source for the page render and for live_counts().
	 *
	 * @param int $students Students behind and sendable now.
	 * @param int $queued   Students behind whose automatic catch-up is queued: with any, nobody says "caught up".
	 * @return string Plain text.
	 */
	public static function heading_text( int $students, int $queued = 0 ): string {
		if ( $students < 1 && $queued > 0 ) {
			return self::queued_text( $queued );
		}
		if ( $students < 1 ) {
			return __( 'Everyone is caught up on guidance emails.', 'dantian-course-cadence' );
		}
		return sprintf(
			/* translators: %d: number of students behind on guidance emails */
			_n(
				'%d student is behind on guidance emails and needs catching up.',
				'%d students are behind on guidance emails and need catching up.',
				$students,
				'dantian-course-cadence'
			),
			$students
		);
	}

	/**
	 * The line for students whose automatic catch-up is queued.
	 *
	 * @param int $queued Students with a queued catch-up; at least 1.
	 * @return string Plain text.
	 */
	private static function queued_text( int $queued ): string {
		return sprintf(
			/* translators: %d: number of students whose automatic catch-up email is queued */
			_n(
				'%d automatic catch-up queued. It goes out on its own; there is nothing to send.',
				'%d automatic catch-ups queued. They go out on their own; there is nothing to send.',
				$queued,
				'dantian-course-cadence'
			),
			$queued
		);
	}

	/**
	 * The label of the Overview's "Students to Catch Up" KPI card, agreeing with its value (L-16). Same msgids as
	 * the card CrossCourseDashboard renders (a source guard pins that call there), so one translation serves both.
	 *
	 * @param int $students Students behind.
	 * @return string Plain text.
	 */
	public static function kpi_label( int $students ): string {
		return _n( 'Student to Catch Up', 'Students to Catch Up', $students, 'dantian-course-cadence' );
	}

	/**
	 * The two texts of the admin-menu catch-up badge (UXR-F9, RF-15): a short visible word, so the
	 * menu label does not wrap, and the full wording for assistive tech and hover. Shared by the
	 * menu build and live_counts().
	 *
	 * @param int $students Students behind; at least 1.
	 * @return array{visible:string,spoken:string} Plain text.
	 */
	public static function badge_labels( int $students ): array {
		return [
			'visible' => sprintf(
				/* translators: %d: number of students behind on guidance emails, shown in a narrow admin menu badge */
				_n( '%d behind', '%d behind', $students, 'dantian-course-cadence' ),
				$students
			),
			'spoken'  => sprintf(
				/* translators: %d: number of students behind on guidance emails */
				_n( '%d student needs catching up', '%d students need catching up', $students, 'dantian-course-cadence' ),
				$students
			),
		];
	}

	/**
	 * The texts of one course's block: its line, its disclosure, and the line once nobody is behind (S-19).
	 *
	 * Shared by the page render and the REST responses, so the block can follow a send or a dismissal.
	 *
	 * @param array $row One course of get_pending_totals().
	 * @return array{line:string,listed:string,clear:string} Plain text.
	 */
	private static function course_labels( array $row ): array {
		$students = (int) $row['total_students'];
		$queued   = (int) ( $row['total_queued'] ?? 0 );
		/* translators: %d: number of students behind in this course */
		$students_label = sprintf( _n( '%d student', '%d students', $students, 'dantian-course-cadence' ), $students );
		/* translators: %d: number of students listed for this course */
		$listed_label = sprintf( _n( '%d student', '%d students', $students + $queued, 'dantian-course-cadence' ), $students + $queued );
		if ( $queued > 0 ) {
			$students_label = sprintf(
				/* translators: 1: students-to-send label (e.g. "3 students"), 2: number of students whose automatic catch-up is queued */
				_n( '%1$s · %2$d queued automatically', '%1$s · %2$d queued automatically', $queued, 'dantian-course-cadence' ),
				$students_label,
				$queued
			);
		}
		return [
			'line'   => sprintf(
				/* translators: 1: course title, 2: weeks-behind label (e.g. "Week 3" or "Weeks 3, 4"), 3: students-affected label (e.g. "5 students"). The middle dot separates two lists that would otherwise run together — "Weeks 1, 2, 3, 4, 4 students" reads ambiguously. */
				__( '%1$s — %2$s · %3$s', 'dantian-course-cadence' ),
				$row['course_name'],
				sprintf(
					/* translators: %s: comma-separated list of week numbers */
					_n( 'Week %s', 'Weeks %s', count( $row['weeks'] ), 'dantian-course-cadence' ),
					implode( ', ', array_map( 'strval', $row['weeks'] ) )
				),
				$students_label
			),
			/* The table lists the queued students too (R12), so its disclosure counts every row. */
			'listed' => sprintf(
				/* translators: %s: number-of-students label, e.g. "5 students" */
				__( 'Show which students (%s)', 'dantian-course-cadence' ),
				$listed_label
			),
			'clear'  => $queued > 0
				? sprintf(
					/* translators: 1: course title, 2: number of students whose automatic catch-up is queued */
					_n( '%1$s — nothing for you to send · %2$d queued automatically', '%1$s — nothing for you to send · %2$d queued automatically', $queued, 'dantian-course-cadence' ),
					$row['course_name'],
					$queued
				)
				/* translators: %s: course title */
				: sprintf( __( '%s — everyone is caught up', 'dantian-course-cadence' ), $row['course_name'] ),
		];
	}

	/**
	 * The live behind-count and every already-translated string that shows it, for the REST
	 * responses the Overview panel acts through (R2-06). The client swaps the text in; it never
	 * pluralises, because a script module has no `_n()` and some locales have more than two forms.
	 *
	 * The heading and the badge count students site-wide, as the panel and the menu do; the KPI
	 * card counts the classes the Overview filter selects (`$scope_ids`), as the page render does.
	 * The badge strings are empty at zero: the client removes the badge.
	 *
	 * @param PendingCatchupService $service   Calculator (its totals are cached).
	 * @param int[]|null            $scope_ids The Overview filter's class IDs; null when unfiltered.
	 * @return array{students:int,heading:string,scoped_students:int,kpi_value:string,kpi_label:string,kpi_state:string,kpi_url:string,kpi_aria:string,badge_visible:string,badge_spoken:string,courses:array<int,array{line:string,listed:string,clear:string}>}
	 */
	public static function live_counts( PendingCatchupService $service, ?array $scope_ids = null ): array {
		$totals   = $service->get_pending_totals();
		$students = (int) ( $totals['total_students'] ?? 0 );
		$scoped   = null === $scope_ids ? $students : $service->count_students_in( $totals, $scope_ids );
		$label    = self::kpi_label( $scoped );
		$badge    = $students > 0 ? self::badge_labels( $students ) : [
			'visible' => '',
			'spoken'  => '',
		];

		return [
			'students'        => $students,
			'heading'         => self::heading_text( $students, (int) ( $totals['total_queued'] ?? 0 ) ),
			'scoped_students' => $scoped,
			'kpi_value'       => number_format_i18n( $scoped ),
			'kpi_label'       => $label,
			'kpi_state'       => $scoped > 0 ? 'warning' : 'success',
			// Behind: jump to this callout; clear: the workspace, as CrossCourseDashboard's card does.
			'kpi_url'         => $scoped > 0 ? '#dcc-pending-catchups' : admin_url( 'admin.php?page=dantian-course-cadence-workspace' ),
			'kpi_aria'        => sprintf(
				/* translators: 1: metric value, 2: metric label */
				__( '%1$s %2$s — view details', 'dantian-course-cadence' ),
				number_format_i18n( $scoped ),
				$label
			),
			'badge_visible'   => $badge['visible'],
			'badge_spoken'    => $badge['spoken'],
			'courses'         => array_map( [ self::class, 'course_labels' ], array_column( $totals['courses'] ?? [], null, 'course_id' ) ),
		];
	}

	/**
	 * Render the "students need catching up" callout panel (2026-07-23; per-student
	 * detail UXR-F1b).
	 *
	 * Shown at the top of the "All courses" tab whenever any course has students
	 * behind on guidance emails. Each course is a collapsed <details> row (keeps
	 * the default view compact) whose summary carries the same weeks-behind /
	 * student-count totals the panel always showed, plus the existing per-course
	 * "Review & send" link into the timeline workspace (kept as-is — UXR-F1b
	 * approach). Expanding a course resolves get_pending_summary() for WHO is
	 * behind and for which weeks, in place of the bare tally this panel used to
	 * show. Renders nothing when everyone is up to date.
	 *
	 * PERF: the summary is resolved only here, only for courses the cached totals
	 * already say have pending students (a small, bounded set) — never on every
	 * admin page load. It is read through get_cached_pending_summary() (ruling R10)
	 * after the courses' member lists are primed in one query. See
	 * PendingCatchupService::get_pending_summary() docblock for the perf contract
	 * this respects.
	 *
	 * ACTIONS (UXR-F1c): the per-student rows below carry a "Send catch-up" /
	 * "Dismiss" pair, wired by src/js/modules/cross-course-dashboard.js via the
	 * dhcc-cross-course-dashboard Script Module data island registered just below
	 * (mirrors EmailDashboardPage::render_manual_catchup_section()'s island
	 * contract, and admin-new.js's REST fetch contract). Both actions reuse
	 * EXISTING PendingCatchupRestController routes (/send and /dismiss) — no new
	 * endpoint is registered here. "Review & send" (below) remains available
	 * for anything broader than a single student.
	 *
	 * @param array      $totals    Cross-course totals from PendingCatchupService::get_pending_totals().
	 * @param int[]|null $scope_ids The Overview filter's class IDs (null when unfiltered). Rides the module data
	 *                              so the REST calls can return the filtered KPI count (R2-06).
	 * @param bool       $read_only True for the print view, which loads no script (R-05): who is behind and for
	 *                              which weeks, every list open, with no send or dismiss control.
	 */
	public static function render( array $totals, ?array $scope_ids = null, bool $read_only = false ): void {
		// R12: `total_students` is behind AND sendable now; students whose automatic catch-up is
		// queued are `total_queued`, shown as their own line with no Send control.
		$total_students = (int) ( $totals['total_students'] ?? 0 );
		$total_queued   = (int) ( $totals['total_queued'] ?? 0 );
		if ( $total_queued < 1 && ( $total_students < 1 || empty( $totals['courses'] ) ) ) {
			return;
		}
		if ( $total_students < 1 || empty( $totals['courses'] ) ) {
			// Only queued students: say so, and offer no Send or Review & send.
			echo '<section class="dcc-settings-panel dcc-pending-catchups" id="dcc-pending-catchups" tabindex="-1" aria-labelledby="dcc-pending-catchups-title">';
			printf(
				'<div class="dcc-pending-banner"><span class="dcc-pending-banner__text" id="dcc-pending-catchups-title" data-dcc-count="heading">%s</span></div>',
				esc_html( self::heading_text( 0, $total_queued ) )
			);
			echo '</section>';
			return;
		}

		require_once DHCC_PLUGIN_DIR . '/src/php/services/PendingCatchupService.php';
		$pending_catchup_service = new PendingCatchupService();

		// UXR-F1c: Script Module Data island for the per-student Send/Dismiss
		// actions wired in cross-course-dashboard.js. Script Modules cannot
		// receive wp_localize_script() (it silently no-ops), so — same as
		// EmailDashboardPage::render_manual_catchup_section() — the REST
		// contract (the wp_rest nonce and REST root for the send/dismiss routes)
		// rides the module data filter.
		$catchup_module_payload = [
			'restNonce'      => wp_create_nonce( 'wp_rest' ),
			'restRoot'       => rest_url( 'dhcc/v1/' ),
			'sessionExpired' => __( 'Your session has expired. Reload the page and try again.', 'dantian-course-cadence' ),
			// The Overview class filter (null when unfiltered): the REST calls pass it back as `scope`.
			'scopeIds'       => null === $scope_ids ? null : array_values( array_map( 'intval', $scope_ids ) ),
			'i18n'           => [
				'working'            => __( 'Working…', 'dantian-course-cadence' ),
				'sent'               => __( 'Catch-up sent.', 'dantian-course-cadence' ),
				'nothingSent'        => __( 'Nothing was sent. This student has already received these weeks or is no longer eligible.', 'dantian-course-cadence' ),
				'sendFailed'         => __( 'The email could not be sent. The failed delivery was recorded and will be retried automatically.', 'dantian-course-cadence' ),
				'listedPlain'        => __( 'Show which students', 'dantian-course-cadence' ),
				'dismissed'          => __( 'Dismissed — nothing was sent.', 'dantian-course-cadence' ),
				// R-33: a dismissal is reversible, so the row offers an Undo in place.
				'undo'               => __( 'Undo', 'dantian-course-cadence' ),
				/* translators: %s: student name. Read after the visible "Undo" button text. */
				'undoFor'            => __( 'dismissal for %s', 'dantian-course-cadence' ),
				'restored'           => __( 'Restored — these weeks are pending again.', 'dantian-course-cadence' ),
				'networkError'       => __( 'A network error occurred. Please try again.', 'dantian-course-cadence' ),
				// A queued send that failed, or whose status was lost: never "try
				// again", because part of it may already have gone out (PERF-16).
				/* translators: 1: number of students sent, 2: number of students in the send. */
				'sendStopped'        => __( 'Sending stopped: %1$d of %2$d sent. Check which catch-ups went out before sending again.', 'dantian-course-cadence' ),
				'sendStoppedUnknown' => __( 'Sending stopped. Check which catch-ups went out before sending again.', 'dantian-course-cadence' ),
				'sendExpired'        => __( 'Your session has expired. The send may still be running. Reload the page and check which catch-ups went out before sending again.', 'dantian-course-cadence' ),
				'sendLost'           => __( 'The send status could not be read. Check which catch-ups went out before sending again.', 'dantian-course-cadence' ),
				'stillRunning'       => __( 'The send is still running in the background. Check back later to see which catch-ups went out.', 'dantian-course-cadence' ),
				'alreadyStarting'    => __( 'Another send is already being set up. Try again in a moment.', 'dantian-course-cadence' ),
			],
		];
		add_filter(
			'script_module_data_dhcc-cross-course-dashboard',
			static function ( array $data ) use ( $catchup_module_payload ): array {
				return array_merge( $data, $catchup_module_payload );
			}
		);

		// tabindex="-1" makes the section a fragment-navigation focus target so the
		// Overview header link moves keyboard/screen-reader focus here, not <body>.
		echo '<section class="dcc-settings-panel dcc-pending-catchups" id="dcc-pending-catchups" tabindex="-1" aria-labelledby="dcc-pending-catchups-title">';
		echo '<div class="dcc-pending-banner">';
		printf(
			'<span class="dcc-pending-banner__text" id="dcc-pending-catchups-title" data-dcc-count="heading">%s</span>',
			esc_html( self::heading_text( $total_students ) )
		);
		echo '</div>';
		if ( $total_queued > 0 ) {
			printf( '<p class="dcc-pending-queued-total">%s</p>', esc_html( self::queued_text( $total_queued ) ) );
		}
		if ( ! $read_only ) {
			echo '<p class="description">';
			echo wp_kses(
				sprintf(
					/* translators: %s: link to Email Delivery, with the link text "Email Delivery → Manual Catch-up" */
					__( 'To email a student or week this list does not show, use %s.', 'dantian-course-cadence' ),
					sprintf(
						'<a href="%s">%s</a>',
						esc_url( admin_url( 'admin.php?page=dantian-course-cadence-emails&tab=activity' ) ),
						esc_html__( 'Email Delivery → Manual Catch-up', 'dantian-course-cadence' )
					)
				),
				[ 'a' => [ 'href' => [] ] ]
			);
			echo '</p>';
		}

		// One query for every pending course's member lists, not two per course: a warm totals
		// transient skips the priming get_pending_totals() does on a miss (a provider opts in).
		$provider = Providers\LmsProviderRegistry::active();
		if ( null !== $provider && method_exists( $provider, 'prime_course_members' ) ) {
			$provider->prime_course_members( array_map( 'intval', array_column( $totals['courses'], 'course_id' ) ) );
		}

		$is_first_course = true;
		foreach ( $totals['courses'] as $row ) {
			// Only the first course's real destination is the filled primary action.
			$review_class    = $is_first_course ? 'button button-primary' : 'button button-secondary';
			$is_first_course = false;
			$course_id       = (int) $row['course_id'];
			$labels          = self::course_labels( $row );
			$review_url      = add_query_arg(
				[
					'page'           => 'dantian-course-cadence-workspace',
					'dhcc_course_id' => $course_id,
					// One-shot flag: the workspace auto-opens the review panel
					// on arrival (stripped from the URL after it fires).
					'dhcc_pending'   => 1,
				],
				admin_url( 'admin.php' )
			);

			// The course heading and its Review & send CTA stay OUTSIDE the
			// disclosure below. Before UXR-F1b this panel was a flat table whose
			// every row showed the course and its CTA without a click; wrapping
			// the whole block in <details> would have hidden an affordance that
			// already existed — regressing the very CTA this finding was about.
			// Progressive disclosure applies only to the NEW per-student detail.
			printf( '<div class="dcc-pending-course" data-dcc-course-id="%d" data-dcc-clear="%s">', (int) $course_id, esc_attr( $labels['clear'] ) );
			if ( $read_only ) {
				printf(
					'<p class="dcc-pending-course__summary"><span class="dcc-pending-course__title">%s</span></p>',
					esc_html( $labels['line'] )
				);
			} else {
				printf(
					'<p class="dcc-pending-course__summary"><span class="dcc-pending-course__title">%s</span> <a class="%s" href="%s">%s<span class="screen-reader-text"> %s</span></a></p>',
					esc_html( $labels['line'] ),
					esc_attr( $review_class ),
					esc_url( $review_url ),
					// No aria-label: it would replace the visible name (WCAG 2.5.3). The
					// visible words lead the accessible name; the object follows as
					// screen-reader-only text.
					esc_html__( 'Review & send', 'dantian-course-cadence' ),
					esc_html(
						sprintf(
							/* translators: %s: course title. Read after the visible "Review & send" link text. */
							__( 'catch-up emails for %s', 'dantian-course-cadence' ),
							$row['course_name']
						)
					)
				);
			}

			// UXR-F1b: WHO is behind and for which weeks, not just the tally above.
			$course_summary = $pending_catchup_service->get_cached_pending_summary( $course_id );
			if ( empty( $course_summary['students'] ) ) {
				// Totals/summary disagreement (e.g. a student's status changed between
				// the cached totals read and this call) — degrade to the tally already
				// shown in the summary line rather than show a misleading empty table.
				echo '<p>' . (
					$read_only
						? esc_html__( 'Detail is not available right now.', 'dantian-course-cadence' )
						: esc_html__( 'Detail is not available right now — use Review & send above.', 'dantian-course-cadence' )
				) . '</p>';
			} else {
				// Expanded by default when this is the only course with pending
				// catch-ups (no ambiguity, no scale problem); collapsed when
				// several courses compete for the same callout, which is what
				// motivated the disclosure in the first place.
				printf(
					'<details class="dcc-pending-course__detail"%s>',
					$read_only || count( $totals['courses'] ) === 1 ? ' open' : ''
				);
				printf(
					'<summary>%s</summary>',
					esc_html( $labels['listed'] )
				);
				echo '<table class="widefat striped dcc-pending-table">';
				echo '<thead><tr>';
				echo '<th scope="col">' . esc_html__( 'Student', 'dantian-course-cadence' ) . '</th>';
				echo '<th scope="col">' . esc_html__( 'Weeks behind', 'dantian-course-cadence' ) . '</th>';
				if ( ! $read_only ) {
					echo '<th scope="col">' . esc_html__( 'Actions', 'dantian-course-cadence' ) . '</th>';
				}
				echo '</tr></thead><tbody>';
				foreach ( $course_summary['students'] as $student ) {
					$student_weeks_label = sprintf(
						/* translators: %s: comma-separated list of week numbers */
						_n( 'Week %s', 'Weeks %s', count( $student['missing_weeks'] ), 'dantian-course-cadence' ),
						implode( ', ', array_map( 'strval', $student['missing_weeks'] ) )
					);
					if ( $read_only ) {
						// No Actions column on paper: a queued catch-up is said beside the weeks.
						printf(
							'<tr><td><span class="dcc-pending-name">%s</span></td><td>%s%s</td></tr>',
							esc_html( $student['name'] ),
							esc_html( $student_weeks_label ),
							! empty( $student['queued'] ) ? '<br><span class="dcc-pending-queued">' . esc_html__( 'Automatic catch-up queued', 'dantian-course-cadence' ) . '</span>' : ''
						);
						continue;
					}
					if ( ! empty( $student['queued'] ) ) {
						// L-13: the automatic catch-up is queued and will go out on its own. Keep the
						// row, but offer no Send or Dismiss for it.
						printf(
							'<tr data-dcc-course="%1$d" data-dcc-user="%2$d" data-dcc-weeks="%3$s">'
								. '<td><span class="dcc-pending-name">%4$s</span></td>'
								. '<td>%5$s</td>'
								. '<td class="dcc-pending-actions"><span class="dcc-pending-queued">%6$s</span></td>'
								. '</tr>',
							(int) $course_id,
							(int) $student['user_id'],
							esc_attr( implode( ',', array_map( 'absint', $student['missing_weeks'] ) ) ),
							esc_html( $student['name'] ),
							esc_html( $student_weeks_label ),
							esc_html__( 'Automatic catch-up queued', 'dantian-course-cadence' )
						);
						continue;
					}
					// UXR-F1: act from here instead of navigating to the per-course
					// workspace. Both buttons post to the EXISTING PendingCatchupRestController
					// routes (/send, /dismiss) — no new endpoint, so no new authorization
					// surface. The route's own manage_options permission_callback remains the
					// enforcement point; these attributes only carry the selection.
					printf(
						'<tr data-dcc-course="%1$d" data-dcc-user="%2$d" data-dcc-weeks="%3$s">'
							. '<td><span class="dcc-pending-name">%4$s</span></td>'
							. '<td>%5$s</td>'
							. '<td class="dcc-pending-actions">'
							. '<button type="button" class="button button-secondary dcc-pending-send">%6$s<span class="screen-reader-text"> %7$s</span></button> '
							. '<button type="button" class="button button-link-delete dcc-pending-dismiss">%8$s<span class="screen-reader-text"> %9$s</span></button>'
							. '<span class="dcc-pending-status"></span>'
							. '</td></tr>',
						(int) $course_id,
						(int) $student['user_id'],
						esc_attr( implode( ',', array_map( 'absint', $student['missing_weeks'] ) ) ),
						esc_html( $student['name'] ),
						esc_html( $student_weeks_label ),
						esc_html__( 'Send catch-up', 'dantian-course-cadence' ),
						esc_html(
							sprintf(
								/* translators: %s: student name. Read after the visible "Send catch-up" button text. */
								__( 'to %s', 'dantian-course-cadence' ),
								$student['name']
							)
						),
						esc_html__( 'Dismiss', 'dantian-course-cadence' ),
						esc_html(
							sprintf(
								/* translators: %s: student name. Read after the visible "Dismiss" button text. */
								__( 'catch-up for %s', 'dantian-course-cadence' ),
								$student['name']
							)
						)
					);
				}
				echo '</tbody></table>';
				echo '</details>';
			}

			echo '</div>';
		}

		echo '</section>';
	}
}
