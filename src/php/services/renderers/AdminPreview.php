<?php
/**
 * The read-only "Preview as" view the student and email-preferences shortcodes give an
 * administrator who has no enrolments of their own (FR-1, owner ruling Q3).
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';

/**
 * Admin preview: who may preview, what may be previewed, and the picker and banner markup.
 *
 * Security model: the preview is a read-only GET view, so it carries no nonce, the same as the
 * `dhcc_week` / `dhcc_from` navigation parameters. The authorisation is the capability, checked by
 * may_preview() on every render, and the requested id is honoured only when it names a course
 * that has a timeline (requested()). Nothing here, or in the views rendered under it, writes.
 */
final class AdminPreview {

	/**
	 * The GET parameter carrying the previewed course id (D0040 prefix).
	 */
	public const PARAM = 'dhcc_preview';

	/**
	 * The pages that offer the preview (owner ruling N3: one entry point, page-specific copy).
	 */
	public const PAGE_STUDENT = 'student';
	public const PAGE_PREFS   = 'prefs';
	public const PAGE_TRAINER = 'trainer';

	/**
	 * Provider label key, per page, of each piece of page copy: the picker intro, the "nothing to
	 * preview" sentence and the preview banner (`%s` = course name).
	 */
	private const LABEL_KEYS = [
		self::PAGE_STUDENT => [
			'intro'  => 'admin_preview_intro',
			'none'   => 'admin_preview_none',
			'banner' => 'admin_preview_banner',
		],
		self::PAGE_PREFS   => [
			'intro'  => 'admin_prefs_preview_intro',
			'none'   => 'admin_prefs_preview_none',
			'banner' => 'admin_prefs_preview_banner',
		],
		// The trainer page is the real editor (D0029): an intro over its class list, no banner.
		self::PAGE_TRAINER => [
			'intro' => 'admin_trainer_intro',
			'none'  => 'admin_trainer_none',
		],
	];

	/**
	 * Whether the current user may preview the student-facing pages.
	 *
	 * The caller offers the preview only to a user with no enrolments of their own: a user who
	 * has enrolments already sees the real page.
	 *
	 * @return bool True for a user who can manage the plugin.
	 */
	public static function may_preview(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * The courses that can be previewed: the active provider's courses that have a timeline.
	 *
	 * @param TimelineService $timelines Timeline service.
	 * @return array<int, array{id:int, title:string}> Courses, in provider order.
	 */
	public static function courses( TimelineService $timelines ): array {
		$provider = Providers\LmsProviderRegistry::active();
		if ( ! $provider ) {
			return [];
		}

		$courses = [];
		foreach ( $provider->get_courses() as $course ) {
			$courses[ (int) $course['id'] ] = [
				'id'    => (int) $course['id'],
				'title' => (string) ( $course['title'] ?? '' ),
			];
		}
		if ( ! $courses ) {
			return [];
		}

		$with_timelines = array_flip( array_map( 'intval', $timelines->get_courses_with_timelines( array_keys( $courses ) ) ) );

		return array_values( array_intersect_key( $courses, $with_timelines ) );
	}

	/**
	 * The one entry point of the preview (owner ruling N3): what can be previewed, and which of it
	 * the request asks for. The student and email-preferences pages both start here, then render
	 * their own page for the selected course.
	 *
	 * `invalid` is set when `?dhcc_preview` is present but names nothing previewable (an empty
	 * value, an unknown or timeline-less course, junk or a negative id), so the page can say so.
	 *
	 * The caller has checked may_preview().
	 *
	 * @param TimelineService $timelines Timeline service.
	 * @return array{courses: array<int, array{id:int, title:string}>, selected: array{id:int, title:string}|null, invalid: bool} The previewable courses, the requested one and whether the request named none.
	 */
	public static function state( TimelineService $timelines ): array {
		$courses  = self::courses( $timelines );
		$selected = self::requested( $courses );

		return [
			'courses'  => $courses,
			'selected' => $selected,
			'invalid'  => null === $selected && isset( $_GET[ self::PARAM ] ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence test of the read-only preview selector; nothing is read from it here.
		];
	}

	/**
	 * A piece of a page's preview copy, from the provider's vocabulary.
	 *
	 * @param string $page One of the PAGE_* constants.
	 * @param string $kind `intro`, `none` or `banner` (the trainer page has no banner).
	 * @return string The translated sentence (banner: with its `%s` slot).
	 */
	public static function text( string $page, string $kind ): string {
		return CourseHelper::labels()[ self::LABEL_KEYS[ $page ][ $kind ] ];
	}

	/**
	 * The preview's chrome for a page.
	 *
	 * The trainer page gets only its intro; the student and email-preferences pages get the below.
	 *
	 * No course selected: the page's intro, then the picker, with a "pick a class" message and an
	 * invalid select when the request named nothing previewable (R-08). A course selected: the
	 * banner, then the picker as a "switch" control without the intro, so the page opens with one
	 * statement of what is shown rather than three (R-09).
	 *
	 * @param string                                                                                                             $page  One of the PAGE_* constants.
	 * @param array{courses: array<int, array{id:int, title:string}>, selected: array{id:int, title:string}|null, invalid: bool} $state State from state().
	 * @return string HTML.
	 */
	public static function chrome( string $page, array $state ): string {
		if ( self::PAGE_TRAINER === $page ) {
			// The trainer page lists the classes itself and opens the real editor (D0029): only the intro.
			return sprintf( '<p class="dcc-admin-preview__intro">%s</p>', esc_html( self::text( $page, 'intro' ) ) );
		}

		$selected = $state['selected'];
		if ( ! $selected ) {
			$label     = __( 'Preview as a student of', 'dantian-course-cadence' );
			$notice    = '';
			$notice_id = '';
			if ( $state['invalid'] ) {
				// Static page content, server-rendered: no live region (D0033 covers injected messages).
				$notice_id = wp_unique_id( 'dcc-admin-preview-pick-' );
				$notice    = sprintf(
					'<div id="%1$s" class="dcc-shortcode-notice dcc-notice dcc-notice--warning"><p>%2$s</p></div>',
					esc_attr( $notice_id ),
					esc_html( CourseHelper::labels()['admin_preview_pick'] )
				);
			}

			return sprintf(
				'<p class="dcc-admin-preview__intro">%s</p>%s%s',
				esc_html( self::text( $page, 'intro' ) ),
				$notice,
				self::picker( $state['courses'], 0, $label, $notice_id )
			);
		}

		return self::banner( self::LABEL_KEYS[ $page ]['banner'], $selected['title'] )
			. self::picker( $state['courses'], $selected['id'], CourseHelper::labels()['admin_preview_switch'] );
	}

	/**
	 * The course named by `?dhcc_preview`, when it is one of $courses.
	 *
	 * @param array<int, array{id:int, title:string}> $courses Previewable courses (courses()).
	 * @return array{id:int, title:string}|null The course, or null when absent or not previewable.
	 */
	public static function requested( array $courses ): ?array {
		$requested = self::requested_id();
		if ( $requested < 1 ) {
			return null;
		}

		foreach ( $courses as $course ) {
			if ( $requested === $course['id'] ) {
				return $course;
			}
		}

		return null;
	}

	/**
	 * The course id in `?dhcc_preview`, or 0 when it is absent or not a positive whole number.
	 *
	 * Validated, not coerced: absint() turned `-3` into course 3 (R-30), so RequestInput::positive_id().
	 *
	 * @return int Positive course id, or 0.
	 */
	private static function requested_id(): int {
		return RequestInput::positive_id( $_GET, self::PARAM ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only preview selector; the capability (may_preview()) is the authorisation and the id is validated against the previewable courses.
	}

	/**
	 * The "Preview as" picker: a labelled GET form listing the previewable courses.
	 *
	 * A GET form replaces the action's query string, so the page's own query arguments (a plain
	 * permalink's `page_id`, for one) are carried as hidden fields. The preview, week and date
	 * arguments are dropped, so a newly picked course opens on its current week.
	 *
	 * @param array<int, array{id:int, title:string}> $courses     Previewable courses (courses()).
	 * @param int                                     $selected_id The course being previewed (0 for none).
	 * @param string                                  $label       The select's visible label.
	 * @param string                                  $notice_id   Id of the "pick a class" message when the request named nothing previewable, else ''.
	 * @return string Picker HTML.
	 */
	private static function picker( array $courses, int $selected_id, string $label, string $notice_id = '' ): string {
		$labels = CourseHelper::labels();
		$base   = self::stop_url();
		$path   = (string) strtok( $base, '?' );
		$query  = (string) wp_parse_url( $base, PHP_URL_QUERY );
		$args   = [];
		if ( '' !== $query ) {
			wp_parse_str( $query, $args );
		}

		$hidden = '';
		foreach ( $args as $name => $value ) {
			if ( is_scalar( $value ) ) {
				$hidden .= sprintf( '<input type="hidden" name="%s" value="%s" />', esc_attr( (string) $name ), esc_attr( (string) $value ) );
			}
		}

		$options = sprintf( '<option value="">%s</option>', esc_html( $labels['select_item'] ) );
		foreach ( $courses as $course ) {
			$options .= sprintf(
				'<option value="%d"%s>%s</option>',
				$course['id'],
				selected( $course['id'], $selected_id, false ),
				esc_html( $course['title'] )
			);
		}

		$select_id = wp_unique_id( 'dcc-admin-preview-' );
		// The browser's own `required` check comes first; this is the server's fallback (a no-validation
		// or non-JS submit), tied to the message above the form.
		$invalid = '' !== $notice_id ? sprintf( ' aria-invalid="true" aria-describedby="%s"', esc_attr( $notice_id ) ) : '';

		return sprintf(
			'<form class="dcc-admin-preview__picker" method="get" action="%1$s">
                %2$s
                <label for="%3$s">%4$s</label>
                <select id="%3$s" name="%5$s" required%6$s>%7$s</select>
                <button type="submit" class="dcc-button dcc-button--small">%8$s</button>
            </form>',
			esc_url( $path ),
			$hidden,
			esc_attr( $select_id ),
			esc_html( $label ),
			esc_attr( self::PARAM ),
			$invalid,
			$options,
			esc_html__( 'Preview', 'dantian-course-cadence' )
		);
	}

	/**
	 * The banner above a preview: what is shown, that it is read-only, and the way out.
	 *
	 * Static page content, not a live region: it is rendered with the page, never injected.
	 *
	 * @param string $label_key Provider label key of the banner sentence (`%s` = course name).
	 * @param string $title     Previewed course name.
	 * @return string Banner HTML.
	 */
	public static function banner( string $label_key, string $title ): string {
		return sprintf(
			'<div class="dcc-shortcode-notice dcc-notice dcc-notice--info dcc-admin-preview__banner"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html( sprintf( CourseHelper::labels()[ $label_key ], $title ) ),
			esc_url( self::stop_url() ),
			esc_html__( 'Stop preview', 'dantian-course-cadence' )
		);
	}

	/**
	 * The current page without the preview, week and date arguments.
	 *
	 * @return string URL (unescaped: escape at output).
	 */
	public static function stop_url(): string {
		return remove_query_arg( [ self::PARAM, 'dhcc_week', 'dhcc_from', 'dhcc_course_id' ] );
	}
}
