<?php
/**
 * Course year derivation for admin year filters.
 *
 * Extracted from CrossCourseDashboard (2026-09-04) per /retro 2026-09-03.
 * Pure logic, no instance state — the trio moved as static methods with no
 * behaviour change. 2E-008 added the two small renderers every PHP year filter shares
 * (render_year_select(), render_scope()), so the filters print one control.
 *
 * WHY THIS IS ITS OWN CLASS, and the thing to know before reusing it:
 * UXR-F2 found the Overview's year filter deriving years by regexing course
 * TITLES while the plugin stores year structurally (`year_label` /
 * `dthub_classes.year`), so the filter was empty — a dead control — on any
 * site that does not put years in titles. The fix (commit e781fbc0) reads the
 * structured field and falls back to the title parse only for non-native
 * providers. That corrected logic lives here.
 *
 * All three year filters delegate here — the Overview (2026-09-04 extraction),
 * and the Weekly Overview page + trainer course selector (2026-09-22, closing
 * records/audits/2026-09-04-uxrf2-partial-fix.md: both had kept byte-equivalent
 * private copies of the original title regex). Consumers must delegate BOTH
 * halves — the year list AND the per-course match — a list from the structured
 * field matched against the title is the same dead control in a different place.
 * course_years() accepts the two course shapes the consumers hold.
 *
 * @since 1.0.0
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves the set of years available for course year filters.
 */
final class CourseYearResolver {

	/**
	 * Extract years from courses (UXR-F2): the structured class year field for
	 * native/class-backed courses, falling back to 4-digit years (19xx/20xx)
	 * parsed from the title for everything else. See course_years().
	 *
	 * @param array              $courses         Course rows — stdClass (->ID, ->post_title) or ['id' => int, 'title' => string].
	 * @param array<int, string> $native_year_map Map of native class ID => year_label, from native_class_years().
	 * @return array Sorted array of unique year strings, most recent first.
	 */
	public static function extract_years_from_courses( array $courses, array $native_year_map = [] ): array {
		$years = [];
		foreach ( $courses as $course ) {
			foreach ( self::course_years( $course, $native_year_map ) as $year ) {
				$years[ $year ] = true;
			}
		}
		// PHP coerces numeric-string array keys to int, so array_keys() would hand back
		// ints while every consumer compares years as STRINGS with strict in_array() —
		// the Weekly Overview's "default to the current year" never matched (found while
		// closing UXR-F2, 2026-09-22). Cast back so the contract in the docblock holds.
		$year_list = array_map( 'strval', array_keys( $years ) );
		rsort( $year_list );
		return $year_list;
	}

	/**
	 * Sites with this many classes or fewer open every year filter on "All years" (2E-008).
	 *
	 * A small site has few enough classes to show at once, and a year default there only hid a
	 * just-created class of another year. This is the one-line switch the owner can change.
	 */
	public const SMALL_SITE_CLASS_LIMIT = 10;

	/**
	 * The year every year filter opens on (R7, 2E-008): 'all' while the site is small, else the
	 * site's current year when a class has it, otherwise 'all'.
	 *
	 * ONE rule for the Overview's Classes tab, its Next dispatch tab and the workspace
	 * class picker (which receives it from GET /courses). "Current" is read in the SITE's
	 * timezone with current_time(), never the visitor's browser clock, so every surface
	 * agrees on which year is the default. A surface that applies it must also say what
	 * it hides (see scope_text()).
	 *
	 * @param array<int, string> $available_years Years on offer, as extract_years_from_courses() returns them.
	 * @param int                $class_count     Classes the site lists, before any year filter.
	 * @return string A 4-digit year from $available_years, or 'all'.
	 */
	public static function default_year( array $available_years, int $class_count ): string {
		if ( $class_count <= self::SMALL_SITE_CLASS_LIMIT ) {
			return 'all';
		}
		$current_year = (string) current_time( 'Y' );
		return in_array( $current_year, $available_years, true ) ? $current_year : 'all';
	}

	/**
	 * Print the year select every PHP year filter shares (2E-008): label plus select, "All years"
	 * first, then each year. The caller owns the form and its class control.
	 *
	 * @param string             $filter_year     Selected year, or 'all'.
	 * @param array<int, string> $available_years Years on offer.
	 * @return void
	 */
	public static function render_year_select( string $filter_year, array $available_years ): void {
		printf( '<label for="dcc-year-select" class="dcc-filter-label"><strong>%s</strong> </label>', esc_html__( 'Year:', 'dantian-course-cadence' ) );
		echo '<select id="dcc-year-select" name="dhcc_year" class="dcc-year-select">';
		printf(
			'<option value="all"%s>%s</option>',
			selected( $filter_year, 'all', false ),
			esc_html__( 'All years', 'dantian-course-cadence' )
		);
		foreach ( $available_years as $year ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $year ),
				selected( $filter_year, $year, false ),
				esc_html( $year )
			);
		}
		echo '</select>';
	}

	/**
	 * Print the filter in force as text, for a read-only (printed) report (R-05).
	 *
	 * @param string $filter_year  Selected year, or 'all'.
	 * @param string $item_label   The provider's "Course:" / "Class:" label.
	 * @param string $item_text    The selected course(s), or the all/active-only phrase.
	 * @param string $shown_phrase The shown count as a whole phrase ("1 class").
	 * @return void
	 */
	public static function render_report_scope( string $filter_year, string $item_label, string $item_text, string $shown_phrase ): void {
		printf(
			'<p class="dcc-report-scope"><strong>%1$s</strong> %2$s · <strong>%3$s</strong> %4$s · %5$s</p>',
			esc_html__( 'Year:', 'dantian-course-cadence' ),
			esc_html( 'all' === $filter_year ? __( 'All years', 'dantian-course-cadence' ) : $filter_year ),
			esc_html( $item_label ),
			esc_html( $item_text ),
			esc_html( $shown_phrase )
		);
	}

	/**
	 * Print the scope line and the all-years link every PHP year filter shares (2E-008).
	 *
	 * The link carries the same `button-link` class as the workspace picker's button, so the
	 * three surfaces look alike.
	 *
	 * @param string $filter_year  Selected year, or 'all'.
	 * @param string $shown_phrase The shown count as a whole phrase ("1 class").
	 * @param int    $hidden_count Classes the year filter hides.
	 * @param string $show_all_url URL of the same view on all years.
	 * @return void
	 */
	public static function render_scope( string $filter_year, string $shown_phrase, int $hidden_count, string $show_all_url ): void {
		printf(
			' <span class="dcc-course-count">%s</span>',
			esc_html( self::scope_text( $filter_year, $shown_phrase, $hidden_count ) )
		);
		if ( $hidden_count > 0 ) {
			printf(
				' <a href="%s" class="button-link">%s</a>',
				esc_url( $show_all_url ),
				esc_html__( 'Show all years', 'dantian-course-cadence' )
			);
		}
	}

	/**
	 * The scope line beside a filtered class count (R7): names the year shown and, when the
	 * year filter hides classes, how many sit in other years.
	 *
	 * Every noun comes from the active provider as a whole phrase (D0030); the join is one
	 * translatable sentence frame, so no noun is spliced into a fragment.
	 *
	 * @param string $year         The selected 4-digit year (not 'all').
	 * @param string $shown_phrase The shown count as a whole phrase ("1 class").
	 * @param int    $hidden_count Classes the year filter hides.
	 * @return string Plain text, to be escaped by the caller; $shown_phrase alone when nothing is hidden.
	 */
	public static function scope_text( string $year, string $shown_phrase, int $hidden_count ): string {
		if ( $hidden_count < 1 ) {
			return $shown_phrase;
		}
		return sprintf(
			/* translators: 1: year, 2: classes shown, e.g. "1 class", 3: classes in other years, e.g. "1 more class in other years" */
			__( '%1$s: %2$s · %3$s', 'dantian-course-cadence' ),
			$year,
			$shown_phrase,
			CourseHelper::count_label( $hidden_count, 'in_other_years' )
		);
	}

	/**
	 * Resolve the year(s) for a single course (UXR-F2).
	 *
	 * The plugin's own Classes feature stores the year structurally
	 * (year_label on the add-class form; the year column in dthub_classes) —
	 * a native course's ID IS its class row ID (see
	 * NativeClassesAdminPage::handle_save(), which redirects with
	 * dhcc_course_id set to the newly created class ID), so a match in
	 * $native_year_map identifies a native/class-backed course. Non-native
	 * providers (Tutor/LifterLMS) back courses with ordinary posts that carry
	 * no such row, so they fall back to parsing the title — the only signal
	 * those providers can legitimately offer.
	 *
	 * @param object|array       $course          Course row — stdClass (->ID, ->post_title) or ['id' => int, 'title' => string].
	 * @param array<int, string> $native_year_map Map of native class ID => year_label.
	 * @return array<int, string> Zero or more 4-digit year strings.
	 */
	public static function course_years( object|array $course, array $native_year_map ): array {
		[ $id, $title ] = self::identity( $course );

		$structured = $native_year_map[ $id ] ?? '';
		if ( '' !== $structured && preg_match( '/^(?:19|20)\d{2}$/', $structured ) ) {
			return [ $structured ];
		}

		if ( preg_match_all( '/\b((?:19|20)\d{2})\b/', $title, $matches ) ) {
			return $matches[1];
		}

		return [];
	}

	/**
	 * Whether a course belongs under a selected year (R-04, RULINGS J5).
	 *
	 * One rule for every year filter: a course matches the years it resolves to
	 * (course_years()), and a course that resolves to none — no structured year
	 * and no year in its title — matches EVERY year, so a filter never hides a
	 * class just because nobody recorded a year for it.
	 *
	 * @param object|array       $course          Course row — stdClass (->ID, ->post_title) or ['id' => int, 'title' => string].
	 * @param string             $year            The selected 4-digit year.
	 * @param array<int, string> $native_year_map Map of native class ID => year_label.
	 * @return bool True when the course is listed under $year.
	 */
	public static function matches_year( object|array $course, string $year, array $native_year_map ): bool {
		$years = self::course_years( $course, $native_year_map );
		return [] === $years || in_array( $year, $years, true );
	}

	/**
	 * The (id, title) pair of a course row in either shape its consumers hold:
	 * the WP_Post-like stdClass the admin pages carry, or the ['id', 'title']
	 * array the trainer course selector builds from the provider.
	 *
	 * @param object|array $course Course row.
	 * @return array{0: int, 1: string} Course ID and title.
	 */
	private static function identity( object|array $course ): array {
		if ( is_object( $course ) ) {
			return [ (int) ( $course->ID ?? 0 ), (string) ( $course->post_title ?? '' ) ];
		}
		return [ (int) ( $course['id'] ?? $course['ID'] ?? 0 ), (string) ( $course['title'] ?? $course['post_title'] ?? '' ) ];
	}

	/**
	 * Map of native class ID => year_label (UXR-F2), for courses backed by the
	 * native class provider. Empty when the shared class schema/table is
	 * unavailable or no active classes carry a year.
	 *
	 * Read only under the native provider (R-04): a course ID means a class row ID
	 * only there. Under Tutor or LifterLMS a post ID can equal a native class ID,
	 * and must not take that class's year.
	 *
	 * @return array<int, string> Class ID => year_label (non-empty strings only).
	 */
	public static function native_class_years(): array {
		if ( 'native' !== Providers\LmsProviderRegistry::active()?->get_id() ) {
			return [];
		}

		require_once DHCC_PLUGIN_DIR . '/src/php/native/NativeClassRepository.php';

		$map = [];
		foreach ( Native\NativeClassRepository::find_all_active() as $class ) {
			$year_label = (string) ( $class['year_label'] ?? '' );
			if ( '' !== $year_label ) {
				$map[ (int) $class['id'] ] = $year_label;
			}
		}
		return $map;
	}
}
