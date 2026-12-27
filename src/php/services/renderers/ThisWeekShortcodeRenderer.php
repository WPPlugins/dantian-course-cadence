<?php
/**
 * Renders the "this week" block ([dhcc_this_week]): this week's guidance, one row per subject.
 *
 * A student's landing page says what is due and where to be; this block says what this week's
 * learning IS, and opens the guidance behind it. Student mode (the default) lists the viewer's
 * current subjects. Trainer mode (`mode="trainer"`) lists what the viewer's own classes are telling
 * students this week, each with an Edit link.
 *
 * It reads the same things the weekly page reads, through the same readers: the cached enrolment
 * list, the display-timeline rule, TimelineService's week arithmetic and the batched prompt read.
 * It never decides a week itself, so it cannot disagree with the weekly page or the email.
 *
 * @since 1.1.0
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/CacheService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/renderers/BaseShortcodeRenderer.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/renderers/WeekLabel.php';

/**
 * This-week block renderer.
 */
final class ThisWeekShortcodeRenderer extends BaseShortcodeRenderer {

	/** Rows shown before the rest fold behind "Show all". */
	public const DEFAULT_LIMIT = 6;

	/** The most rows the `limit` attribute can ask for. */
	public const MAX_LIMIT = 50;

	/**
	 * Heading ids already printed on this page, so two blocks never share one.
	 *
	 * @var int
	 */
	private static int $instances = 0;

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
	 * Render the block.
	 *
	 * @param array $atts Shortcode attributes: mode (student|trainer), limit, heading (h2-h6|none), history_url.
	 * @return string Rendered HTML.
	 */
	public function render( array $atts ): string {
		$atts = shortcode_atts(
			[
				'mode'        => 'student',
				'limit'       => self::DEFAULT_LIMIT,
				'heading'     => 'h2',
				'history_url' => '',
			],
			$atts,
			'dhcc_this_week'
		);

		$mode        = 'trainer' === strtolower( trim( (string) $atts['mode'] ) ) ? 'trainer' : 'student';
		$limit       = absint( $atts['limit'] );
		$limit       = $limit < 1 ? self::DEFAULT_LIMIT : min( $limit, self::MAX_LIMIT );
		$title_level = HeadingLevel::parse( $atts['heading'] );
		$history_url = esc_url_raw( (string) $atts['history_url'], [ 'http', 'https' ] );

		$this->ensure_frontend_style();

		if ( ! is_user_logged_in() ) {
			return $this->render_login_gate(
				'trainer' === $mode
					? __( 'Please log in to access the trainer interface.', 'dantian-course-cadence' )
					: __( 'Please log in to view your guidance.', 'dantian-course-cadence' )
			);
		}

		$user_id = get_current_user_id();

		if ( 'trainer' === $mode ) {
			$courses = CourseHelper::instructor_courses_for( $user_id );
			if ( [] === $courses ) {
				return $this->render_notice( CourseHelper::labels()['not_assigned_any'], 'info' );
			}
		} else {
			// The cached enrolment list the weekly page reads, invalidated on enrolment change.
			$courses = ( new CacheService() )->get_user_enrolled_courses(
				$user_id,
				fn() => $this->get_enrolled_courses_for_user( $user_id )
			);
			// R-02: a viewer enrolled in nothing is told so, as the weekly page tells them, not
			// that this week happens to be empty.
			if ( [] === $courses ) {
				return $this->markup( $mode, $title_level, [], [], $limit, '', $this->not_enrolled_html( $user_id ) );
			}
		}

		[ $rows, $quiet ] = $this->collect( $courses, $user_id, 'trainer' === $mode );

		if ( '' === $history_url ) {
			$history_url = $this->default_history_url( $mode );
		}

		return $this->markup( $mode, $title_level, $rows, $quiet, $limit, $history_url );
	}

	/**
	 * The student-mode line for a viewer with no enrolments, in the weekly page's words.
	 *
	 * A viewer who teaches a class is pointed to the trainer page (linked when one can be
	 * opened); anyone else gets the "not enrolled" line, which names the next step.
	 *
	 * @param int $user_id The viewer.
	 * @return string HTML (the only markup is the trainer-page link), for wp_kses_post().
	 */
	private function not_enrolled_html( int $user_id ): string {
		$labels = CourseHelper::labels();
		if ( [] === CourseHelper::instructor_courses_for( $user_id ) ) {
			return esc_html( $labels['not_enrolled_any'] );
		}

		$trainer_page = PageLink::url( 'trainer' );
		if ( '' !== $trainer_page && PageLink::is_publicly_viewable_url( $trainer_page ) && isset( $labels['trainer_on_student_page_linked'] ) ) {
			return sprintf( $labels['trainer_on_student_page_linked'], esc_url( $trainer_page ) );
		}

		return esc_html( $labels['trainer_on_student_page'] );
	}

	/**
	 * The rows for this week, and the names of the subjects with nothing in it.
	 *
	 * Only a subject whose timeline is running now is considered: a finished or not-yet-started
	 * timeline has no "this week". The dates decide, not the year in the class's label, or every
	 * running class would drop off on 1 January (M4). A rolling timeline never ends, so one labelled
	 * with another year is kept only while someone is still in its written weeks
	 * (without_finished_rolling()).
	 *
	 * @param array<int, array{id:int, title:string}> $courses The viewer's subjects (enrolled, or instructed).
	 * @param int                                     $user_id The viewer.
	 * @param bool                                    $trainer Whether this is the trainer view (a class-level week, no student enrolment).
	 * @return array{0: array<int, array<string, mixed>>, 1: string[]} Rows, and the escaped titles of the quiet subjects.
	 */
	private function collect( array $courses, int $user_id, bool $trainer ): array {
		$today        = current_time( 'Y-m-d' );
		$year         = (string) current_time( 'Y' );
		$native_years = CourseYearResolver::native_class_years();
		$resolved     = $this->timeline_service->resolve_display_timelines( array_column( $courses, 'id' ) );

		$running = [];
		$dated   = [];
		foreach ( $courses as $course ) {
			$course_id  = (int) $course['id'];
			$resolution = $resolved[ $course_id ] ?? null;
			if ( null === $resolution || 'active' !== $resolution['status'] ) {
				continue;
			}
			if ( TimelineService::is_rolling( $resolution['timeline'] ) && ! CourseYearResolver::matches_year( $course, $year, $native_years ) ) {
				$dated[] = $course_id;
			}
			$running[ $course_id ] = [
				'course'   => $course,
				'timeline' => $resolution['timeline'],
			];
		}

		$enrollment_dates = $trainer ? [] : $this->enrollment_dates( $running, $user_id );
		$running          = $this->without_finished_rolling( $running, $dated, $enrollment_dates, $trainer );

		$weeks  = [];
		$varies = [];
		foreach ( $running as $course_id => $item ) {
			$timeline = $item['timeline'];
			// R-06: a rolling class has no week of its own, only each student's. A trainer's row says
			// so and names no week or prompt; without this it always read "Week 1".
			if ( $trainer && TimelineService::is_rolling( $timeline ) ) {
				$varies[ $course_id ] = (int) $timeline['id'];
				continue;
			}
			$week = $this->timeline_service->calculate_week_number( $timeline, $today, $enrollment_dates[ $course_id ] ?? null );
			if ( $week < 1 || TimelineService::has_ended( $timeline, $today ) ) {
				continue;
			}
			$total = TimelineService::get_total_weeks( $timeline );
			$week  = $total > 0 ? min( $week, $total ) : $week;

			$weeks[ $course_id ] = $week;
		}

		$pairs = [];
		foreach ( $weeks as $course_id => $week ) {
			$pairs[] = [
				'timeline_id' => (int) $running[ $course_id ]['timeline']['id'],
				'week'        => $week,
				'audience'    => 'student',
			];
		}
		$prompts_map = [] === $pairs ? [] : $this->prompt_service->get_prompts_for_timeline_weeks( $pairs );
		$last_weeks  = [] === $varies ? [] : $this->prompt_service->get_max_week_numbers_for_timelines( array_values( $varies ) );
		$user        = wp_get_current_user();

		$rows  = [];
		$quiet = [];
		// The classes' own order, whichever kind each is.
		foreach ( $running as $course_id => $item ) {
			$course = $item['course'];
			if ( isset( $varies[ $course_id ] ) ) {
				if ( ( $last_weeks[ $varies[ $course_id ] ] ?? 0 ) < 1 ) {
					$quiet[] = esc_html( (string) $course['title'] );
					continue;
				}
				$rows[] = [
					'course_id' => $course_id,
					'title'     => (string) $course['title'],
					'week'      => 0,
					'position'  => WeekLabel::varies_by_student(),
					'headline'  => '',
					'more'      => 0,
				];
				continue;
			}
			if ( ! isset( $weeks[ $course_id ] ) ) {
				continue;
			}
			$week        = $weeks[ $course_id ];
			$timeline    = $item['timeline'];
			$timeline_id = (int) $timeline['id'];
			$prompts     = array_merge(
				$prompts_map[ sprintf( '%d_%d_student', $timeline_id, $week ) ] ?? [],
				$prompts_map[ sprintf( '%d_%d_both', $timeline_id, $week ) ] ?? []
			);

			if ( [] === $prompts ) {
				$quiet[] = esc_html( (string) $course['title'] );
				continue;
			}

			usort(
				$prompts,
				static fn( array $a, array $b ): int => [ (int) $a['day_offset'], (int) $a['id'] ] <=> [ (int) $b['day_offset'], (int) $b['id'] ]
			);

			// The same context the weekly page uses (a trainer reads it as a sample recipient,
			// never an empty name), so a {{token}} in a subject resolves here as it does there.
			$course_ref = CourseRef::from_provider_row( $course );
			$context    = $trainer
				? PlaceholderHelper::build_sample_context( $course_ref, $week )
				: PlaceholderHelper::build_context( $user, $course_ref, $week );

			$rows[] = [
				'course_id' => $course_id,
				'title'     => (string) $course['title'],
				'week'      => $week,
				'position'  => WeekLabel::position( $timeline, $week ),
				'headline'  => $this->headline( $prompts[0], $context ),
				'more'      => count( $prompts ) - 1,
			];
		}

		return [ $rows, $quiet ];
	}

	/**
	 * Drop the rolling subjects from another year that nobody is still working through: the
	 * student's own week, or for a trainer every student's, is past the last week written.
	 *
	 * @param array<int, array{course: array, timeline: array}> $running          Subjects running now, by course id.
	 * @param int[]                                             $dated            The rolling ones labelled with another year.
	 * @param array<int, string|null>                           $enrollment_dates The viewer's enrolment dates (student view).
	 * @param bool                                              $trainer          Whether this is the trainer view.
	 * @return array<int, array{course: array, timeline: array}> The subjects to list.
	 */
	private function without_finished_rolling( array $running, array $dated, array $enrollment_dates, bool $trainer ): array {
		if ( [] === $dated ) {
			return $running;
		}
		$today      = current_time( 'Y-m-d' );
		$provider   = Providers\LmsProviderRegistry::active();
		$last_weeks = $this->prompt_service->get_max_week_numbers_for_timelines( array_map( static fn( int $id ): int => (int) $running[ $id ]['timeline']['id'], $dated ) );
		foreach ( $dated as $course_id ) {
			$timeline = $running[ $course_id ]['timeline'];
			$dates    = [ $enrollment_dates[ $course_id ] ?? null ];
			if ( $trainer && null !== $provider ) {
				$students = array_map( 'intval', $provider->get_enrolled_students( $course_id ) );
				$dates    = method_exists( $provider, 'get_enrollment_dates' )
					? $provider->get_enrollment_dates( $course_id, $students )
					: array_map( static fn( int $id ): ?string => $provider->get_enrollment_date( $id, $course_id ), $students );
			}
			// The latest to have joined is in the earliest week, so that student alone decides.
			$joined = array_filter( array_map( 'strval', $dates ), static fn( string $date ): bool => '' !== $date && substr( $date, 0, 10 ) <= $today );
			$latest = [] === $joined ? '' : max( $joined );
			$week   = '' === $latest ? 0 : $this->timeline_service->calculate_week_number( $timeline, $today, $latest );
			if ( $week < 1 || $week > (int) ( $last_weeks[ (int) $timeline['id'] ] ?? 0 ) ) {
				unset( $running[ $course_id ] );
			}
		}
		return $running;
	}

	/**
	 * Each Rolling subject's enrolment date for the viewer (a Fixed subject needs none).
	 *
	 * One provider read for all of them where the provider can, as the weekly page does.
	 *
	 * @param array<int, array{course: array, timeline: array}> $running Subjects running now, by course id.
	 * @param int                                               $user_id The viewer.
	 * @return array<int, string|null> Course id => MySQL DATETIME, for the Rolling subjects.
	 */
	private function enrollment_dates( array $running, int $user_id ): array {
		$rolling = [];
		foreach ( $running as $course_id => $item ) {
			if ( TimelineService::is_rolling( $item['timeline'] ) ) {
				$rolling[] = (int) $course_id;
			}
		}
		if ( [] === $rolling ) {
			return [];
		}

		$provider = Providers\LmsProviderRegistry::active();
		if ( $provider && method_exists( $provider, 'get_enrollment_dates_for_user' ) ) {
			$dates = $provider->get_enrollment_dates_for_user( $user_id, $rolling );
			return array_map( static fn( $date ) => $date ?? null, array_replace( array_fill_keys( $rolling, null ), $dates ) );
		}

		$dates = [];
		foreach ( $rolling as $course_id ) {
			$dates[ $course_id ] = $this->timeline_service->enrollment_date( $user_id, $course_id );
		}
		return $dates;
	}

	/**
	 * The one line that says what a week's guidance is: the first prompt's subject, else the first
	 * line of its body.
	 *
	 * @param array $prompt  The week's first prompt.
	 * @param array $context Placeholder context.
	 * @return string Plain text, to be escaped at output.
	 */
	private function headline( array $prompt, array $context ): string {
		$subject = trim( $this->prompt_service->render_prompt_subject( $prompt, $context ) );
		if ( '' !== $subject ) {
			return $subject;
		}

		$body  = wp_strip_all_tags( (string) ( $prompt['body'] ?? '' ) );
		$lines = preg_split( '/\R/', trim( $body ) );
		$first = is_array( $lines ) ? trim( (string) ( $lines[0] ?? '' ) ) : '';

		return wp_trim_words( PlaceholderHelper::replace_placeholders_plain( $first, $context ), 18, '…' );
	}

	/**
	 * The page the block's closing link opens when no `history_url` is given: the guidance page
	 * for the mode, only when a viewer can open it (a link that dead-ends is worse than none).
	 *
	 * @param string $mode 'student' or 'trainer'.
	 * @return string URL, or '' for none.
	 */
	private function default_history_url( string $mode ): string {
		$url = PageLink::url( 'trainer' === $mode ? 'trainer' : 'student' );

		return '' !== $url && PageLink::is_publicly_viewable_url( $url ) ? $url : '';
	}

	/**
	 * The block's HTML.
	 *
	 * @param string                           $mode        'student' or 'trainer'.
	 * @param int|null                         $title_level The title's heading level, or null for none.
	 * @param array<int, array<string, mixed>> $rows        Rows for subjects with guidance this week.
	 * @param string[]                         $quiet       Escaped titles of the subjects with none.
	 * @param int                              $limit       Rows shown before "Show all".
	 * @param string                           $history_url The closing link, or '' for none.
	 * @param string                           $empty_html  The line printed when there are no rows (HTML, kses'd), or '' for "No guidance scheduled this week.".
	 * @return string Rendered HTML.
	 */
	private function markup( string $mode, ?int $title_level, array $rows, array $quiet, int $limit, string $history_url, string $empty_html = '' ): string {
		$trainer  = 'trainer' === $mode;
		$heading  = '';
		$labelled = '';
		if ( null !== $title_level ) {
			++self::$instances;
			$heading_id = 'dcc-this-week-title-' . self::$instances;
			$heading    = HeadingLevel::wrap(
				$title_level,
				esc_html( $trainer ? __( 'This week for your students', 'dantian-course-cadence' ) : __( 'This week\'s learning', 'dantian-course-cadence' ) ),
				'dcc-this-week__heading',
				$heading_id
			);
			$labelled   = ' aria-labelledby="' . esc_attr( $heading_id ) . '"';
		}

		$body = '';
		if ( [] === $rows ) {
			$body .= sprintf(
				'<p class="dcc-this-week__empty">%s</p>',
				'' !== $empty_html ? wp_kses_post( $empty_html ) : esc_html__( 'No guidance scheduled this week.', 'dantian-course-cadence' )
			);
		} else {
			$shown = array_slice( $rows, 0, $limit );
			$rest  = array_slice( $rows, $limit );

			$body .= $this->list_html( $shown, $trainer );
			if ( [] !== $rest ) {
				$body .= sprintf(
					'<details class="dcc-this-week__rest"><summary>%s</summary>%s</details>',
					esc_html(
						sprintf(
							/* translators: %d: number of further subjects with guidance this week */
							_n( 'Show all (%d more)', 'Show all (%d more)', count( $rest ), 'dantian-course-cadence' ),
							count( $rest )
						)
					),
					$this->list_html( $rest, $trainer )
				);
			}
			if ( [] !== $quiet ) {
				$body .= sprintf(
					'<p class="dcc-this-week__quiet">%s</p>',
					wp_sprintf(
						/* translators: %l: the names of the subjects with no guidance this week, as a list */
						__( 'No guidance this week for: %l.', 'dantian-course-cadence' ),
						$quiet
					)
				);
			}
		}

		// The brief's empty state is one line, so the closing link goes with the rows.
		if ( '' !== $history_url && [] !== $rows ) {
			$body .= sprintf(
				'<p class="dcc-this-week__history"><a href="%s">%s</a></p>',
				esc_url( $history_url ),
				esc_html( $trainer ? __( 'All session plans and guidance', 'dantian-course-cadence' ) : __( 'All learning guidance', 'dantian-course-cadence' ) )
			);
		}

		return sprintf( '<section class="dcc-this-week"%s>%s%s</section>', $labelled, $heading, $body );
	}

	/**
	 * A list of rows.
	 *
	 * @param array<int, array<string, mixed>> $rows    Rows.
	 * @param bool                             $trainer Whether the link edits (trainer) or opens (student).
	 * @return string `<ul>` HTML.
	 */
	private function list_html( array $rows, bool $trainer ): string {
		$items = '';
		foreach ( $rows as $row ) {
			// R-01: the trainer link names no week, so the trainer page opens on the first week
			// still editable (this week is usually delivered and locked). The student link names
			// its subject's card, so the weekly page opens on that subject, not at the top.
			$url = $trainer
				? GuidanceLink::for_trainer_course( (int) $row['course_id'] )
				: GuidanceLink::for_course_week( (int) $row['course_id'], (int) $row['week'] );
			if ( ! $trainer && '' !== $url ) {
				$url .= '#' . GuidanceLink::course_anchor( (int) $row['course_id'] );
			}
			$link  = '';
			$title = esc_html( (string) $row['headline'] );
			if ( (int) $row['more'] > 0 ) {
				$title .= sprintf(
					' <span class="dcc-this-week__more-count">%s</span>',
					esc_html(
						sprintf(
							/* translators: %d: number of further prompts in the same week */
							_n( 'and %d more', 'and %d more', (int) $row['more'], 'dantian-course-cadence' ),
							(int) $row['more']
						)
					)
				);
			}

			if ( '' !== $url ) {
				$link = sprintf(
					'<a class="dcc-this-week__link" href="%s" aria-label="%s">%s</a>',
					esc_url( $url ),
					esc_attr(
						sprintf(
							$trainer
								/* translators: %s: subject name */
								? __( 'Edit guidance for %s', 'dantian-course-cadence' )
								/* translators: %s: subject name */
								: __( 'Open guidance for %s', 'dantian-course-cadence' ),
							(string) $row['title']
						)
					),
					esc_html( $trainer ? __( 'Edit', 'dantian-course-cadence' ) : __( 'Open guidance', 'dantian-course-cadence' ) )
				);
			}

			$items .= sprintf(
				'<li class="dcc-this-week__row"><span class="dcc-this-week__subject">%s</span><span class="dcc-this-week__week">%s</span><span class="dcc-this-week__headline">%s</span>%s</li>',
				esc_html( (string) $row['title'] ),
				esc_html( (string) $row['position'] ),
				$title,
				$link
			);
		}

		return '<ul class="dcc-this-week__list">' . $items . '</ul>';
	}
}
