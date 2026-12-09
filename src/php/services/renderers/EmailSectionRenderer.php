<?php
/**
 * Shared renderer for guidance-email section markup.
 *
 * Extracted (PHP-4) from the three weekly-email send paths that duplicated the same
 * prompt-block + course-section markup byte-for-byte (EmailService consolidated + admin
 * digest, TestEmailAjaxService), plus the two enrolment catch-up paths whose grey-callout
 * markup differed only by heading level. One source of truth for the email HTML so the
 * paths cannot drift. All dynamic content is escaped here, at the point of output.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders reusable guidance-email HTML fragments.
 */
final class EmailSectionRenderer {

	/**
	 * Heading level of a prompt's "Related Lessons" inside a course_section(): one below the
	 * section's h2 (the prompt subject there is a bold line, not a heading), so the outline
	 * never skips a level.
	 */
	public const COURSE_SECTION_LESSONS_LEVEL = 3;

	/**
	 * A single prompt block for the weekly / consolidated / test emails: a bold subject
	 * line above the rendered body.
	 *
	 * @param string $subject Rendered prompt subject (escaped here).
	 * @param string $body    Rendered prompt body HTML (kses'd + wpautop'd here).
	 * @return string Block HTML.
	 */
	public static function prompt_block( string $subject, string $body ): string {
		// The subject is a real block (<p>), not a bare inline <strong>: the branded shell runs
		// wpautop() over the whole assembled body, which wraps a lone inline line in a paragraph and
		// then strips the opening <p> after a <div> — leaving a stray </p> in every email (R3-15).
		return sprintf(
			'<div style="margin:0 0 18px;"><p style="margin:0 0 8px;font-size:16px;color:#212327;"><strong>%s</strong></p><div class="email-user-content" style="font-size:16px;line-height:26px;color:#5B616F;">%s</div></div>',
			esc_html( $subject ),
			wp_kses_post( wpautop( $body ) )
		);
	}

	/**
	 * A per-course section wrapping its prompt blocks under a "Course — Week N" heading.
	 *
	 * The heading is an h2: the email shell's own heading is the h1, so the outline continues
	 * from it, and the prompt blocks inside print their lessons at
	 * {@see self::COURSE_SECTION_LESSONS_LEVEL}.
	 *
	 * @param string   $course_title Course title (escaped here).
	 * @param int      $week         Week number.
	 * @param string[] $blocks       Prompt-block HTML fragments (from prompt_block()).
	 * @param string   $view_url     Optional "view online" deep link for this course's week; '' for none.
	 * @param string   $link_label   Optional link text (plain, escaped here); '' for the student "View this guidance online".
	 * @return string Section HTML.
	 */
	public static function course_section( string $course_title, int $week, array $blocks, string $view_url = '', string $link_label = '' ): string {
		// Compact markup (no inter-tag whitespace): the branded shell's wpautop() turns
		// whitespace-only text between closing blocks into a stray </p> (R3-15).
		return sprintf(
			'<div style="margin:0 0 24px;"><h2 style="margin:0 0 12px;font-size:18px;color:#212327;">%s</h2>%s%s</div>',
			esc_html(
				sprintf(
					/* translators: 1: course title, 2: week number */
					__( '%1$s — Week %2$d', 'dantian-course-cadence' ),
					$course_title,
					$week
				)
			),
			implode( '<hr style="border:0;border-top:1px solid #E0E2EA;margin:24px 0;" />', $blocks ),
			'' !== $view_url ? self::view_online_link( $view_url, $link_label ) : ''
		);
	}

	/**
	 * The link text of a trainer email's Trainer Editor link.
	 *
	 * @return string Translated, unescaped.
	 */
	public static function trainer_link_label(): string {
		return __( 'View or suggest edits online', 'dantian-course-cadence' );
	}

	/**
	 * The "View this guidance online" link paragraph shared by the single-course and
	 * consolidated weekly emails.
	 *
	 * @param string $url   Deep-link URL (escaped here).
	 * @param string $label Optional link text (escaped here); '' for "View this guidance online".
	 * @return string Link HTML.
	 */
	public static function view_online_link( string $url, string $label = '' ): string {
		return sprintf(
			'<p style="margin-top:24px;"><a href="%s" style="color:royalblue;font-weight:500;">%s &rarr;</a></p>',
			esc_url( $url ),
			'' !== $label ? esc_html( $label ) : esc_html__( 'View this guidance online', 'dantian-course-cadence' )
		);
	}

	/**
	 * The "TEST EMAIL" banner every test email opens its body with, so a forwarded or
	 * screenshotted preview cannot be taken for a real send (the subject carries "[TEST]" too).
	 * One source for the single-course and combined test emails.
	 *
	 * @param string $line_html One sentence saying what is being previewed. The caller escapes
	 *                          dynamic values; markup is limited to <strong> here.
	 * @return string Banner HTML.
	 */
	public static function test_banner( string $line_html ): string {
		return sprintf(
			'<div style="background: #fff3cd; border-left: 4px solid #ffc107; padding: 12px; margin-bottom: 20px;">'
			. '<strong>%s</strong><br>%s'
			. '</div>',
			esc_html__( 'TEST EMAIL', 'dantian-course-cadence' ),
			wp_kses( $line_html, [ 'strong' => [] ] )
		);
	}

	/**
	 * A callout block for the enrolment catch-up emails: a subject heading above the
	 * rendered body inside a bordered panel. The heading level is caller-controlled so the
	 * consolidated catch-up (nested under a course <h2>) and the admin digest (whose callouts sit
	 * directly under the shell's h1) keep a correct document outline.
	 *
	 * @param string $subject     Rendered prompt subject (escaped here).
	 * @param string $body        Rendered prompt body HTML (kses'd + wpautop'd here).
	 * @param string $heading_tag Heading element, 'h2' (directly under the shell's h1), 'h3' (single course) or 'h4' (consolidated).
	 * @return string Callout HTML.
	 */
	public static function callout_block( string $subject, string $body, string $heading_tag = 'h3' ): string {
		$tag = in_array( $heading_tag, [ 'h2', 'h3', 'h4' ], true ) ? $heading_tag : 'h3';
		return sprintf(
			'<div style="margin-bottom: 20px; padding: 15px; background: #f9f9f9; border-left: 4px solid #0073aa;"><%1$s>%2$s</%1$s>%3$s</div>',
			$tag,
			esc_html( $subject ),
			wp_kses_post( wpautop( $body ) )
		);
	}
}
