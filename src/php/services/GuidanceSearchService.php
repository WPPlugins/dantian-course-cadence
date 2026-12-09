<?php
/**
 * Guidance search: the one place that decides what a user may find.
 *
 * Shared by the AJAX handler (live search) and the NavigationRenderer
 * (server-rendered, no-JavaScript search) so the two can never disagree about
 * enrolment, the week cap, the audience or placeholder resolution.
 *
 * @since 1.0.0
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/helpers/AjaxSecurity.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CourseHelper.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CourseRef.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/PlaceholderHelper.php';
require_once DHCC_PLUGIN_DIR . '/src/php/repositories/PromptRepository.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';

/**
 * Class GuidanceSearchService
 */
final class GuidanceSearchService {

	/**
	 * The most timelines one search will read.
	 *
	 * Each id widens the one timeline read and costs an enrolment check and a search query, on an
	 * endpoint that fires per keystroke. The visible-course catalogue is small (D0014), so 100 is
	 * far above any real page and still a hard ceiling for a hand-built request.
	 */
	public const MAX_TIMELINES = 100;

	/**
	 * Search the given timelines for a keyword, scoped to what the current user may see.
	 *
	 * The single source of search scoping — admission (failing closed), the week cap, the
	 * student audience and placeholder resolution — shared by the AJAX handler and the
	 * server-rendered no-JavaScript results so the two can never disagree.
	 *
	 * Admission matches the single-course page that renders the search form (PHP-101 / D-8):
	 * an enrolled user, or an administrator or trainer of THAT course
	 * (AjaxSecurity::user_is_trainer_for_course()). Anyone else finds nothing (R-18).
	 * Display strings are returned RAW: the caller escapes for its own output context.
	 * Placeholders resolve for the searching user when they are enrolled; an admitted administrator
	 * or trainer who is not enrolled gets the sample recipient, as the admin preview page does.
	 *
	 * @param int[]  $timeline_ids Timeline ids to search. De-duplicated, and capped at MAX_TIMELINES.
	 * @param string $keyword      Search keyword (already sanitised, at least 2 characters).
	 * @param int    $user_id      The searching user; admission and the week cap are resolved for them.
	 * @return array<int, array{id:int, week_number:int, subject:string, snippet:string, course_name:string, course_id:int}> Results sorted by week, then subject.
	 */
	public function search( array $timeline_ids, string $keyword, int $user_id ): array {
		// Bound the work in the one owner both entry points share: a repeated id would repeat its
		// results, and an unbounded list would multiply the reads.
		$timeline_ids = array_slice( array_values( array_unique( array_filter( array_map( 'absint', $timeline_ids ) ) ) ), 0, self::MAX_TIMELINES );

		// One query for every requested timeline, keyed by id; a missing id is absent (PERF-29).
		$timeline_service = new TimelineService();
		$timelines        = $timeline_service->get_timelines_by_ids( $timeline_ids );
		$repo             = new PromptRepository();
		$provider         = Providers\LmsProviderRegistry::active();
		$all_results      = [];
		// One enrolment answer per course for THIS search: the user is fixed and the scope is this
		// call only, so two timelines of one course ask the provider once (PERF-05). Deliberately
		// not a provider- or object-cache memo — a cross-request authz answer would go stale.
		$enrolled = [];
		// The same per-call memo for the trainer/administrator fallback, asked only when the user
		// is not enrolled, so an enrolled student's search costs nothing extra.
		$trainer = [];

		foreach ( $timeline_ids as $timeline_id ) {
			$timeline = $timelines[ $timeline_id ] ?? null;
			if ( ! $timeline ) {
				continue;
			}

			// Fail CLOSED: with no active course source, or a timeline that names
			// no course, enrolment cannot be proven — never expose its prompts.
			if ( null === $provider || empty( $timeline['course_id'] ) ) {
				continue;
			}

			$course_id = (int) $timeline['course_id'];

			$enrolled[ $course_id ] ??= $provider->is_user_enrolled( $user_id, $course_id );
			if ( ! $enrolled[ $course_id ] ) {
				$trainer[ $course_id ] ??= AjaxSecurity::user_is_trainer_for_course( $user_id, $course_id );
				if ( ! $trainer[ $course_id ] ) {
					continue;
				}
			}

			// Provider-routed — get_the_title() is wrong under Native (a class
			// id is not a post id; it would resolve to an unrelated post).
			$course_name = CourseHelper::name( $course_id );
			// The name already resolved above travels with the ref, so build_context() does not
			// resolve it again for every row.
			$course_ref = new CourseRef( $course_id, $course_name );

			// The student's OWN week (Rolling timelines count from their enrolment); on a fixed
			// timeline, the course week. An admitted trainer or administrator with no enrolment has
			// no personal Rolling start (0 here): the page previews that class as week 1 (R-35
			// O12), so search caps there too and never reaches past what the page shows.
			$max_week = $timeline_service->calculate_student_week( $timeline, $user_id, current_time( 'mysql' ) );
			if ( ! $enrolled[ $course_id ] && $max_week < 1 && TimelineService::is_rolling( $timeline ) ) {
				$max_week = 1;
			}
			if ( $max_week < 1 ) {
				continue;
			}

			$results  = $repo->search_prompts( $timeline_id, $keyword, 'student', $max_week );
			$contexts = [];

			foreach ( $results as $row ) {
				// Same resolver and context the week view uses (user + course + the
				// result's OWN week), so search never shows a raw {placeholder}. Built once
				// per week of this timeline: rows of one week share the identical context.
				$week = (int) $row['week_number'];

				// RF-05's rule: a searcher admitted without being enrolled (an administrator previewing
				// the class, a course trainer) is not the learner, so the person is the labelled sample
				// recipient the preview page shows, never their own name. Decided here, from the
				// enrolment already resolved for admission, so the AJAX and the server-rendered paths
				// agree and no client flag is read.
				$contexts[ $week ] ??= $enrolled[ $course_id ]
					? PlaceholderHelper::build_context( $user_id, $course_ref, $week )
					: PlaceholderHelper::build_sample_context( $course_ref, $week );

				$context = $contexts[ $week ];
				$subject = PlaceholderHelper::replace_placeholders_plain( (string) $row['subject'], $context );
				$body    = PlaceholderHelper::replace_placeholders_plain( (string) $row['body'], $context );

				$all_results[] = [
					'id'          => (int) $row['id'],
					'week_number' => $week,
					'subject'     => $subject,
					'snippet'     => wp_trim_words( wp_strip_all_tags( $body ), 30 ),
					'course_name' => $course_name,
					// TL-1: a result's week number is meaningful only against ITS OWN
					// course. Multi-timeline search merges hits from several subjects, so
					// the link must name the course or the guidance page cannot tell which
					// timeline the ordinal belongs to.
					'course_id'   => $course_id,
				];
			}
		}

		// Sort merged results by week, then subject.
		usort(
			$all_results,
			static function ( array $a, array $b ): int {
				$cmp = $a['week_number'] <=> $b['week_number'];
				return 0 !== $cmp ? $cmp : strcmp( $a['subject'], $b['subject'] );
			}
		);

		return $all_results;
	}
}
