<?php
/**
 * Weekly Digest Provider
 *
 * Responds to the `dantian_course_cadence_student_weekly_sections` filter
 * so external plugins (notably Dantian Training Hub's weekly digest) can
 * read TLG weekly guidance content for a specific student and week without
 * triggering a dispatch email.
 *
 * This service registers itself as a filter callback. When TH builds its
 * digest it calls:
 *
 *   $sections = apply_filters(
 *       'dantian_course_cadence_student_weekly_sections',
 *       [],
 *       $student_id,
 *       $week_start,   // Y-m-d, Monday
 *       $week_end      // Y-m-d, Sunday
 *   );
 *
 * and TLG fills in the student's weekly sections.
 *
 * @see dev/docs/INTEGRATION-WITH-TRAINING-HUB.md
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

use DantianCourseCadence\Providers\LmsProviderRegistry;

require_once DHCC_PLUGIN_DIR . '/src/php/helpers/GuidanceLink.php';
require_once DHCC_PLUGIN_DIR . '/src/php/ajax/EmailPrefsAjaxHandler.php';

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Responds to the dantian_course_cadence_student_weekly_sections filter.
 */
final class WeeklyDigestProvider {

	/**
	 * Heading level of a course section's "Course — Week N" heading. The prompt blocks inside it
	 * print their subject as a bold line, so "Related Lessons" sits one level below this.
	 */
	private const SECTION_HEADING_LEVEL = 3;

	/**
	 * Timeline service instance.
	 *
	 * @var TimelineService
	 */
	private TimelineService $timeline_service;

	/**
	 * Prompt service instance.
	 *
	 * @var PromptService
	 */
	private PromptService $prompt_service;

	/**
	 * Constructor — instantiates required services.
	 */
	public function __construct() {
		$this->timeline_service = new TimelineService();
		$this->prompt_service   = new PromptService();
	}

	/**
	 * Register the filter callback.
	 */
	public function register_hooks(): void {
		add_filter(
			'dantian_course_cadence_student_weekly_sections',
			[ $this, 'provide_sections' ],
			10,
			4
		);
	}

	/**
	 * Filter callback — returns per-student weekly guidance sections.
	 *
	 * @param array  $sections   Default empty. Return filled sections.
	 * @param int    $student_id WP user ID.
	 * @param string $week_start Y-m-d (Monday of target week).
	 * @param string $week_end   Y-m-d (Sunday of target week).
	 *
	 * @return array<int, array{
	 *   course_id:int,
	 *   course_title:string,
	 *   week_number:int,
	 *   audience:string,
	 *   html:string,
	 *   plain:string,
	 *   view_online_url:string,
	 * }>
	 */
	public function provide_sections( array $sections, int $student_id, string $week_start, string $week_end ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $week_end is part of the filter contract
		if ( ! $student_id ) {
			return $sections;
		}

		// $week_start comes from another plugin's filter call: a value that is not a real
		// calendar date would throw inside the timeline lookup and fatal the caller's digest.
		if ( ! DateHelper::is_valid_date( $week_start, 'Y-m-d' ) ) {
			return $sections;
		}

		$provider = LmsProviderRegistry::active();
		if ( null === $provider ) {
			return $sections;
		}

		// PERF-2: iterate only the student's enrolled courses (one cached query via the
		// get_enrolled_courses seam) instead of the whole catalogue with a per-course
		// is_user_enrolled() call (an N+1 over every course). Same {id,title,status} shape.
		$enrolled_courses = $provider->get_enrolled_courses( $student_id );

		$reference_mysql = $week_start . ' 12:00:00';

		// PHP-26: the greeting name is the salutation concept the guidance email adds to the
		// canonical placeholder context; resolved once, it does not vary by course.
		$greeting_name = PlaceholderHelper::resolve_greeting_name( get_userdata( $student_id ) );

		// PERF-14: one batched read of every enrolled course's active timeline (same date-only,
		// end-inclusive, earliest-start rule as get_active_timeline()) instead of one uncached
		// query per course; an explicit reference date bypasses the single-course cache.
		$timelines = empty( $enrolled_courses )
			? []
			: $this->timeline_service->get_active_timelines_for_courses(
				array_map( 'intval', array_column( $enrolled_courses, 'id' ) ),
				$reference_mysql
			);

		foreach ( $enrolled_courses as $course ) {
			$course_ref = $course['id'];

			$timeline = $timelines[ (int) $course_ref ] ?? null;
			if ( ! $timeline ) {
				continue;
			}

			$meta = json_decode( $timeline['meta'] ?? '{}', true );
			if ( ! empty( $meta['email_paused'] ) ) {
				continue;
			}

			// PRIV-L8: the student's per-course email opt-out (read through the accessor the
			// send path uses, never the storage key) applies to the digest as well.
			if ( EmailPrefsAjaxHandler::is_opted_out( $student_id, (int) $course_ref ) ) {
				continue;
			}

			// Dispatch suppresses a course on a break: the same check (and the same
			// defensive parse of a malformed stored break) as the send path.
			if ( null !== TimelineService::break_at( $timeline, $week_start ) ) {
				continue;
			}

			$week_number = $this->timeline_service->calculate_student_week( $timeline, $student_id, $reference_mysql );
			if ( $week_number < 1 ) {
				continue;
			}

			$prompts = $this->prompt_service->get_prompts_for_timeline_week( (int) $timeline['id'], $week_number );
			if ( empty( $prompts ) ) {
				continue;
			}

			// Filter to student-audience prompts only.
			$student_prompts = array_filter(
				$prompts,
				static fn( $p ) => in_array( $p['audience'], [ 'student', 'both' ], true )
			);

			if ( empty( $student_prompts ) ) {
				continue;
			}

			// PHP-26: the same placeholder context the guidance email builds, so the digest
			// resolves every advertised {token} instead of printing it raw.
			$context = array_merge(
				PlaceholderHelper::build_context( $student_id, CourseRef::resolve( (int) $course_ref ), $week_number ),
				[ 'greeting_name' => $greeting_name ]
			);

			$course_title = $course['title'];
			$html         = $this->render_html_section( $course_title, $week_number, $student_prompts, $context );
			$plain        = $this->render_plain_section( $course_title, $week_number, $student_prompts, $context );
			$view_url     = GuidanceLink::for_course_week( (int) $course_ref, (int) $week_number );

			$sections[] = [
				'course_id'       => $course_ref,
				'course_title'    => $course_title,
				'week_number'     => $week_number,
				'audience'        => 'student',
				'html'            => $html,
				'plain'           => $plain,
				'view_online_url' => $view_url,
			];
		}

		return $sections;
	}

	/**
	 * Build the HTML section for one course's weekly prompts.
	 *
	 * Each prompt is rendered through PromptService and laid out with the guidance
	 * email's prompt block, so the digest and the email share one render path.
	 *
	 * @param string $course_title Course display name.
	 * @param int    $week         Week number within the timeline.
	 * @param array  $prompts      Prompt rows filtered to student audience.
	 * @param array  $context      Placeholder context for the student, course and week.
	 * @return string HTML fragment.
	 */
	private function render_html_section( string $course_title, int $week, array $prompts, array $context ): string {
		$out = '<h' . self::SECTION_HEADING_LEVEL . '>' . esc_html(
			sprintf(
				/* translators: 1: course title, 2: week number */
				__( '%1$s — Week %2$d', 'dantian-course-cadence' ),
				$course_title,
				$week
			)
		) . '</h' . self::SECTION_HEADING_LEVEL . '>';
		foreach ( $prompts as $prompt ) {
			$out .= EmailSectionRenderer::prompt_block(
				$this->prompt_service->render_prompt_subject( $prompt, $context ),
				$this->prompt_service->render_prompt_body( $prompt, $context, self::SECTION_HEADING_LEVEL + 1 )
			);
		}
		return $out;
	}

	/**
	 * Build the plain-text section for one course's weekly prompts.
	 *
	 * @param string $course_title Course display name.
	 * @param int    $week         Week number within the timeline.
	 * @param array  $prompts      Prompt rows filtered to student audience.
	 * @param array  $context      Placeholder context for the student, course and week.
	 * @return string Plain-text fragment.
	 */
	private function render_plain_section( string $course_title, int $week, array $prompts, array $context ): string {
		$lines   = [];
		$lines[] = sprintf(
			/* translators: 1: course title, 2: week number */
			__( '%1$s — Week %2$d', 'dantian-course-cadence' ),
			$course_title,
			$week
		);
		$lines[] = '';
		foreach ( $prompts as $prompt ) {
			$subject = $this->prompt_service->render_prompt_subject( $prompt, $context );
			$body    = $this->plain_body( $this->prompt_service->render_prompt_body( $prompt, $context ) );
			$lines[] = $subject;
			if ( $body ) {
				$lines[] = $body;
			}
			$lines[] = '';
		}
		return implode( "\n", $lines );
	}

	/**
	 * Reduce a rendered prompt body to plain text.
	 *
	 * A line break follows each block element and <br> before the tags are stripped, so
	 * paragraphs and the linked-lessons heading and items stay on their own lines.
	 *
	 * @param string $html Rendered prompt body HTML.
	 * @return string Plain-text body.
	 */
	private function plain_body( string $html ): string {
		$text = (string) preg_replace( '#(<br\s*/?>|</(?:p|div|li|h[1-6]|blockquote|ul|ol)>)#i', "$1\n", $html );
		$text = wp_strip_all_tags( $text );
		$text = (string) preg_replace( "/\n{3,}/", "\n\n", $text );
		return trim( $text );
	}
}
