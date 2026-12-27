<?php
/**
 * Guidance Link
 *
 * The single rule for the "view online" deep link from a weekly email to the
 * student guidance page: the saved Student Guidance Page URL, else the published page hosting
 * [dhcc_student] (PageLink), so a fresh install's emails carry the link before Settings is saved.
 * A saved page that is not publicly viewable (draft, private, trashed) yields no link.
 * Trainer emails link the same way to the Trainer Editor (for_trainer_week()).
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class GuidanceLink
 */
final class GuidanceLink {

	/**
	 * Build the deep-link URL for a course's week on the student guidance page.
	 *
	 * TL-1: the link MUST name its course. `dhcc_week` is a course-scoped ordinal — week N of
	 * THIS timeline — but the all-courses guidance page has no way to know which subject an
	 * unqualified N belongs to, so it used to apply N to every enrolled subject at once. With
	 * the course present the page converts N to a calendar date and every subject resolves its
	 * own week for that date.
	 *
	 * @param int $course_id Course reference.
	 * @param int $week      Week number within the timeline.
	 * @return string URL, or empty string when no guidance page is configured and no published page hosts [dhcc_student], or when the saved page is not publicly viewable.
	 */
	public static function for_course_week( int $course_id, int $week ): string {
		$base = PageLink::url( 'student' );
		// Owner ruling 3 (2026-11-11): a link students cannot open is worse than no link, so a saved
		// page that is a draft, private or trashed drops "View online" from every email.
		if ( ! $base || ! PageLink::is_publicly_viewable_url( $base ) ) {
			return '';
		}
		return add_query_arg(
			[
				'dhcc_course_id' => $course_id,
				'dhcc_week'      => $week,
			],
			$base
		);
	}

	/**
	 * Build the deep-link URL for a course's week on the Trainer Editor page.
	 *
	 * The trainer page's own parameters are `dhcc_course` (the course reference) and `dhcc_week` (the
	 * week within that course's timeline). The page is the Trainer Edit Page URL setting, else the
	 * published page hosting [dhcc_trainer_edit] (PageLink). The same viewability gate as the student
	 * link applies: a link the trainer cannot open is worse than none.
	 *
	 * @param int $course_id Course reference.
	 * @param int $week      Week number within the timeline.
	 * @return string URL, or empty string when no trainer page is configured or found, or when it is not publicly viewable.
	 */
	public static function for_trainer_week( int $course_id, int $week ): string {
		$base = self::for_trainer_course( $course_id );
		return '' === $base ? '' : add_query_arg( 'dhcc_week', $week, $base );
	}

	/**
	 * Build the link to a course on the Trainer Editor page, with no week named.
	 *
	 * Without `dhcc_week` the trainer page opens on the first week the trainer can still edit
	 * (R-05). A "this week" link wants that: the current week has usually been delivered already,
	 * so naming it opens a page whose Suggest Edit buttons are all locked (R-01, 2026-11-22).
	 *
	 * @param int $course_id Course reference.
	 * @return string URL, or empty string when no trainer page is configured or found, or when it is not publicly viewable.
	 */
	public static function for_trainer_course( int $course_id ): string {
		$base = PageLink::url( 'trainer' );
		if ( ! $base || ! PageLink::is_publicly_viewable_url( $base ) ) {
			return '';
		}
		return add_query_arg( 'dhcc_course', $course_id, $base );
	}

	/**
	 * The fragment id of a course's card on the student guidance page.
	 *
	 * The page lists every enrolled subject; a link that names one course lands on its card.
	 *
	 * @param int $course_id Course reference.
	 * @return string Element id, without the '#'.
	 */
	public static function course_anchor( int $course_id ): string {
		return 'dcc-course-' . $course_id;
	}
}
