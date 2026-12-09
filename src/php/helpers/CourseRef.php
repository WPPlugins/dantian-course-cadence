<?php
/**
 * Course Reference value object.
 *
 * A provider-agnostic stand-in for a course in the email pipeline. The
 * dispatch path resolves courses from the LMS provider (a plain `{id,title}`
 * shape — NOT a WP_Post, because Native classes are not posts), so the email
 * builders cannot type-hint `WP_Post`. They take this instead.
 *
 * Field names mirror the two WP_Post properties the pipeline historically read
 * (`ID`, `post_title`) so call sites need no rename; the type is what changes.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lightweight, immutable course reference for the email pipeline.
 *
 * phpcs:disable WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase
 * -- `ID` intentionally mirrors WP_Post->ID so existing `$course->ID` reads work.
 */
final class CourseRef {

	/**
	 * Course reference id (post id under Tutor/Lifter, dthub_classes row id under Native).
	 *
	 * @var int
	 */
	public int $ID;

	/**
	 * Human-readable course name.
	 *
	 * @var string
	 */
	public string $post_title;

	/**
	 * @param int    $id    Course reference id.
	 * @param string $title Course name.
	 */
	public function __construct( int $id, string $title ) {
		$this->ID         = $id;
		$this->post_title = $title;
	}

	/**
	 * Build from a provider `get_courses()` row (`['id'=>..,'title'=>..]`).
	 *
	 * @param array<string,mixed> $row Provider course row.
	 * @return self
	 */
	public static function from_provider_row( array $row ): self {
		return new self( (int) ( $row['id'] ?? 0 ), (string) ( $row['title'] ?? '' ) );
	}

	/**
	 * Resolve a course id to a CourseRef via the active provider, or null when
	 * the reference does not resolve. Provider-routed — never `get_post()`.
	 *
	 * @param int $course_ref Opaque per-provider course reference.
	 * @return self|null
	 */
	public static function resolve( int $course_ref ): ?self {
		if ( ! CourseHelper::exists( $course_ref ) ) {
			return null;
		}
		return new self( $course_ref, CourseHelper::name( $course_ref ) );
	}
}
