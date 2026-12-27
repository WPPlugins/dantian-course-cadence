<?php
/**
 * The one definition of "this week" that the student pages print.
 *
 * The weekly page, the single-course page and the course card each used to word a week
 * themselves: a 7-day window counted from the viewed date, "Week N (Current)", "Week N of M".
 * Two pages could then disagree about the same student on the same day. This class answers two
 * questions, once:
 *
 *  - range():    the real date range of a timeline's week (Fixed counts from the timeline start,
 *                Rolling from the student's own enrolment), or null when the week is unknown;
 *  - position(): where the student is in the class ("Week N of M", or "Currently at Week N" for
 *                an open-ended Rolling class).
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';

/**
 * Week label.
 */
final class WeekLabel {

	/**
	 * Timeline service.
	 *
	 * @var TimelineService
	 */
	private TimelineService $timeline_service;

	/**
	 * Constructor.
	 *
	 * @param TimelineService $timeline_service Timeline service.
	 */
	public function __construct( TimelineService $timeline_service ) {
		$this->timeline_service = $timeline_service;
	}

	/**
	 * The localised date range of a timeline's week.
	 *
	 * Break-aware: it is built on TimelineService::week_start_date(), the reader the weekly email's
	 * `?dhcc_week=N` link and the weekly page's navigation already use. The result is unescaped:
	 * escape it at output.
	 *
	 * @param array       $timeline        Timeline row.
	 * @param int         $week            Week number (1-based).
	 * @param string|null $enrollment_date Student enrolment date (MySQL DATETIME); required for a Rolling timeline.
	 * @return string|null Range such as "3 – 9 August 2026"; null for a week before 1, or a Rolling week with no enrolment.
	 */
	public function range( array $timeline, int $week, ?string $enrollment_date = null ): ?string {
		if ( $week < 1 ) {
			return null;
		}

		if ( TimelineService::is_rolling( $timeline ) && ( null === $enrollment_date || '' === $enrollment_date ) ) {
			return null;
		}

		$start = $this->timeline_service->week_start_date( $timeline, $week, $enrollment_date );

		return $start ? NavigationRenderer::format_date_range( $start ) : null;
	}

	/**
	 * What a class-level view says instead of a week for a Rolling timeline, whose students are each
	 * in a week of their own. Unescaped: escape it at output.
	 *
	 * @return string Label.
	 */
	public static function varies_by_student(): string {
		return __( 'Weeks vary by student', 'dantian-course-cadence' );
	}

	/**
	 * Where the student is in the class, as a sentence fragment.
	 *
	 * A Fixed timeline has a length, so it reads "Week 2 of 17". A Rolling timeline is open-ended
	 * (its stored end date is a far-future sentinel, so "of N" would be meaningless): it reads
	 * "Currently at Week 2". Unescaped: escape it at output.
	 *
	 * @param array $timeline Timeline row.
	 * @param int   $week     Week number (1-based, already clamped to the timeline's length).
	 * @return string Position label.
	 */
	public static function position( array $timeline, int $week ): string {
		if ( TimelineService::is_rolling( $timeline ) ) {
			return sprintf(
				/* translators: %d: current week number */
				__( 'Currently at Week %d', 'dantian-course-cadence' ),
				$week
			);
		}

		return sprintf(
			/* translators: 1: week number, 2: total weeks */
			__( 'Week %1$d of %2$d', 'dantian-course-cadence' ),
			$week,
			max( 1, TimelineService::get_total_weeks( $timeline ) )
		);
	}
}
