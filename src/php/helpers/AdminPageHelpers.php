<?php
/**
 * Admin page helper utilities.
 *
 * Provides a consistent breadcrumb/context strip for PHP-rendered admin pages
 * so they feel visually connected to the main Dantian Course Cadence SPA.
 *
 * @package DantianCourseCadence
 * @param string $page_label Page label.
 * @param string $action_url Action url.
 * @param string $action_text Action text.
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared helpers for PHP-rendered admin pages.
 */
final class AdminPageHelpers {

	/**
	 * Render a breadcrumb line above the page <h1>.
	 *
	 * Outputs: "Course Cadence › Page Title"
	 * The parent link returns to the main SPA. An optional $action_url renders
	 * a small "Open in Scheduler" link on the right (useful for pages that have
	 * a corresponding deep-link in the SPA).
	 *
	 * @param string $page_label  The current page label (the <h1>, or the open tab under it).
	 * @param string $action_url  Optional deep-link URL into the SPA.
	 * @param string $action_text Optional label for the action link.
	 * @param string $section_url  Optional URL of the screen this page belongs to, e.g. the Classes list.
	 * @param string $section_text Optional name of that screen.
	 */
	public static function render_breadcrumb(
		string $page_label,
		string $action_url = '',
		string $action_text = '',
		string $section_url = '',
		string $section_text = ''
	): void {
		$parent_url = admin_url( 'admin.php?page=dantian-course-cadence' );
		// Matches the admin menu label and every page <h1> (one consistent name).
		$parent_name = __( 'Course Cadence', 'dantian-course-cadence' );

		echo '<nav class="dcc-admin-breadcrumb" aria-label="' . esc_attr__( 'Page breadcrumb', 'dantian-course-cadence' ) . '">';
		echo '<span>';
		printf( '<a href="%s">%s</a> <span aria-hidden="true">›</span> ', esc_url( $parent_url ), esc_html( $parent_name ) );
		if ( '' !== $section_url && '' !== $section_text ) {
			printf( '<a href="%s">%s</a> <span aria-hidden="true">›</span> ', esc_url( $section_url ), esc_html( $section_text ) );
		}
		printf( '<span aria-current="page">%s</span>', esc_html( $page_label ) );
		echo '</span>';

		if ( $action_url && $action_text ) {
			printf(
				'<a href="%s" class="button button-small">%s</a>',
				esc_url( $action_url ),
				esc_html( $action_text )
			);
		}

		echo '</nav>';
	}

	/**
	 * Render the page-actions row that follows a screen's `<h1 class="wp-heading-inline">`.
	 *
	 * The one place a report screen puts its header actions, in WordPress's own convention: core
	 * `page-title-action` links beside the title, closed by `hr.wp-header-end` (which is also where
	 * core moves admin notices to). The primary action, where the screen has one, comes first and
	 * "Print view" follows as the secondary action. Both are hidden in print.
	 *
	 * With neither, no empty row is emitted; the header-end marker always is.
	 *
	 * @param array{url?: string, label?: string} $primary      The screen's primary action; empty for none.
	 * @param string                              $print_report Print-view report key (see AdminPrintView); '' for no print view.
	 * @param string                              $print_tab     Print-view tab ('' for a report without tabs).
	 */
	public static function render_page_actions( array $primary = [], string $print_report = '', string $print_tab = '' ): void {
		$has_primary = ! empty( $primary['url'] ) && ! empty( $primary['label'] );

		if ( $has_primary || '' !== $print_report ) {
			echo '<span class="dcc-page-actions">';

			if ( $has_primary ) {
				printf(
					'<a href="%s" class="page-title-action">%s</a>',
					esc_url( $primary['url'] ),
					esc_html( $primary['label'] )
				);
			}

			if ( '' !== $print_report ) {
				// `dcc-print-link` keeps the link out of the printed page and is the hook the tests read.
				printf(
					'<a href="%s" class="page-title-action dcc-print-link">%s</a>',
					esc_url( AdminPrintView::url( $print_report, $print_tab ) ),
					esc_html__( 'Print view', 'dantian-course-cadence' )
				);
			}

			echo '</span>';
		}

		echo '<hr class="wp-header-end">';
	}

	/**
	 * Build a count badge in the markup core uses for its own menu counts.
	 *
	 * The visible text is hidden from assistive tech and the spoken text is read in its place, so
	 * a bare number never reaches a screen-reader without its unit. An aria-label on the span would
	 * not do that: a generic span has no role to carry a name, and the label is ignored.
	 *
	 * The result is escaped; print it as is. Callers add any leading space themselves.
	 *
	 * @param int    $count       Count the badge stands for; shapes the `count-N` class.
	 * @param string $visible     What sighted users see, e.g. "3" or "3 behind". Plain text.
	 * @param string $spoken      What assistive tech reads, with the unit, e.g. "3 failed emails". Plain text.
	 * @param string $title       Optional hover text for sighted pointer users, e.g. "3 students need catching up".
	 *                            Set on the aria-hidden span, so assistive tech does not hear it a second time. Plain text.
	 * @param string $extra_class Optional extra class on the badge, a plugin hook for scripts that update the count in
	 *                            place (so they never select into core's `#adminmenu`). One class name.
	 * @return string Badge HTML.
	 */
	public static function count_badge( int $count, string $visible, string $spoken, string $title = '', string $extra_class = '' ): string {
		return sprintf(
			'<span class="awaiting-mod count-%1$d%5$s"><span aria-hidden="true"%4$s>%2$s</span><span class="screen-reader-text">%3$s</span></span>',
			$count,
			esc_html( $visible ),
			esc_html( $spoken ),
			'' === $title ? '' : ' title="' . esc_attr( $title ) . '"',
			'' === $extra_class ? '' : ' ' . sanitize_html_class( $extra_class )
		);
	}
}
