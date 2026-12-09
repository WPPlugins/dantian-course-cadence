<?php
/**
 * Prompt content allow-list.
 *
 * The one owner of the restricted HTML a prompt body may carry (CRIT-001). Every
 * writer of a prompt body (the prompt repository, a trainer's edit suggestion) and
 * the render path sanitise through it, so a body is stored and shown exactly as it
 * would ship to a student, whichever path wrote it.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sanitises author-written prompt body HTML against the prompt allow-list.
 */
final class PromptContent {

	/**
	 * Longest subject a prompt may have: the `subject` column of `dhcc_prompts` and the
	 * `suggested_subject` column of `dhcc_prompt_edits` are both `varchar(255)`. The REST routes, the
	 * trainer AJAX handler and the subject inputs' `maxlength` all read this one number.
	 *
	 * @var int
	 */
	public const SUBJECT_MAX_LENGTH = 255;

	/**
	 * Longest body a prompt may have, in characters (markup included). The `body` column is a text
	 * type with no practical bound, so this is a deliberate limit on input that non-admins reach
	 * (a trainer's edit suggestion) and that every other write path takes: far above any weekly
	 * guidance an author writes, far below a request that exhausts memory or bloats the table. The
	 * REST routes, the trainer AJAX handler and the trainer editor's `maxlength` all read this one number.
	 *
	 * @var int
	 */
	public const BODY_MAX_LENGTH = 20000;

	/**
	 * Tags and attributes a prompt body may contain: text formatting, lists, links,
	 * sub-headings and quotes. No images, forms, scripts, frames or inline styles.
	 *
	 * @var array<string, array<string, bool>>
	 */
	public const ALLOWED_TAGS = [
		'p'          => [],
		'br'         => [],
		'strong'     => [],
		'em'         => [],
		'u'          => [],
		'ol'         => [],
		'ul'         => [],
		'li'         => [],
		'a'          => [
			'href'   => true,
			'title'  => true,
			'target' => true,
			'rel'    => true,
		],
		'h3'         => [],
		'h4'         => [],
		'h5'         => [],
		'blockquote' => [],
	];

	/**
	 * Sanitise a prompt body against the allow-list.
	 *
	 * @param string $html Author-written body HTML.
	 * @return string Body HTML holding only allow-listed tags and attributes.
	 */
	public static function sanitize_body( string $html ): string {
		return wp_kses( $html, self::ALLOWED_TAGS );
	}
}
