<?php
/**
 * Placeholder Helper
 *
 * Centralized placeholder management and replacement for email templates.
 *
 * @package DantianCourseCadence
 * @param mixed $user User.
 * @param mixed $course Course.
 * @param ?int $week Week.
 */

namespace DantianCourseCadence;

use DantianCourseCadence\Providers\LmsProviderRegistry;
use WP_Post;
use WP_User;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class PlaceholderHelper
 *
 * One rule for every admin-side view with no real recipient: it never renders an empty person.
 *
 *  - A rendered PAGE preview reads as prose, so it takes build_sample_context() ("Sample" /
 *    "Sample Student"): the trainer page, and the administrator's "Preview as" of the student page.
 *  - A LIST, card, dialog title or context line takes render_for_listing() ("[student]", "[week]"):
 *    the workspace cards, the Overview table and the Pending Suggestions context line.
 *  - The raw template stays in editors and in a diff's input.
 *
 * The two helpers are deliberately separate: "[student]" is a labelled token with JS parity
 * (tests/unit/listing-token-parity.test.php), a sample name would read as a real person in a list.
 */
final class PlaceholderHelper {

	/**
	 * A placeholder token: `{key}`, or the legacy `{{key}}` that defaults and help taught before
	 * R-2 (2026-07-04). Saved settings and prompts written then still hold `{{key}}`, so both
	 * forms resolve; an unknown key is left exactly as written. Group 1 is the double form's key,
	 * group 2 the single form's.
	 */
	private const TOKEN_PATTERN = '/\{\{([a-z_]+)\}\}|\{([a-z_]+)\}/';
	/**
	 * Resolve the friendly salutation name for an email greeting ("Hi {name},").
	 *
	 * PRIV-L2: prefer the first name (friendlier), fall back to the display name,
	 * then a generic term. WordPress defaults `display_name` to `user_login` for a
	 * user with no name, so a display name that is the login, the email address, or
	 * any email address at all is an account identifier, not a name: it is skipped
	 * and the greeting says "there" (RF-21). The login and email are read from the
	 * object when it carries them (WP_User and UserBatchLoader's object do), so no
	 * query is added. Email recipients arrive as lightweight objects without a
	 * `first_name` property, so the first name is read from user meta when the
	 * property is absent — cheap because the dispatch primes the user-meta cache
	 * (PERF-L2). This governs the salutation only; the `{student_name}` placeholder
	 * remains the display name.
	 *
	 * @param object|null $user A WP_User or a minimal user object with ID/display_name (and, when it has them, user_login/user_email).
	 * @return string Greeting name.
	 */
	public static function resolve_greeting_name( $user ): string {
		$generic = __( 'there', 'dantian-course-cadence' );
		if ( ! is_object( $user ) ) {
			return $generic;
		}

		$first = '';
		if ( ! empty( $user->first_name ) ) {
			$first = (string) $user->first_name;
		} elseif ( ! empty( $user->ID ) ) {
			$first = (string) get_user_meta( (int) $user->ID, 'first_name', true );
		}
		if ( '' !== trim( $first ) ) {
			return $first;
		}

		$display = isset( $user->display_name ) ? trim( (string) $user->display_name ) : '';
		if ( '' === $display ) {
			return $generic;
		}

		// RF-21: a login, an email address or the user's own email is an identifier, never a salutation.
		$lowered = strtolower( $display );
		foreach ( array( 'user_login', 'user_email' ) as $identifier ) {
			if ( isset( $user->$identifier ) && strtolower( trim( (string) $user->$identifier ) ) === $lowered ) {
				return $generic;
			}
		}
		if ( is_email( $display ) ) {
			return $generic;
		}

		return (string) $user->display_name;
	}

	/**
	 * Build context array for placeholder replacement
	 *
	 * @param WP_User|object|int|null    $user   Full WP_User, a lightweight batch user object ({ID, display_name} from UserBatchLoader), or a user ID.
	 * @param WP_Post|CourseRef|int|null $course Course post, a provider-agnostic CourseRef ({ID, post_title}), or a course ID.
	 * @param int|null                   $week   Week number.
	 * @return array Context array with all placeholders.
	 */
	public static function build_context( $user = null, $course = null, ?int $week = null ): array {
		// Normalize user.
		if ( is_numeric( $user ) ) {
			$user = get_user_by( 'ID', $user );
		}

		// Normalize course reference. A course ref is provider-opaque (a Native class id
		// is NOT a post id), so the display name is taken from a CourseRef's own title when
		// present, else resolved through the provider below — never `get_post( $ref )->post_title`.
		// The numeric ref is kept for the post-author instructor lookup, which only applies
		// to post-backed providers.
		$course_ref   = 0;
		$course_title = '';
		if ( is_numeric( $course ) ) {
			$course_ref = (int) $course;
		} elseif ( $course instanceof WP_Post ) {
			$course_ref = (int) $course->ID;
		} elseif ( is_object( $course ) && isset( $course->ID ) ) {
			// CourseRef (or any provider-agnostic { ID, post_title } value object) — the
			// send paths carry the course as a CourseRef, never a WP_Post.
			$course_ref   = (int) $course->ID;
			$course_title = isset( $course->post_title ) ? (string) $course->post_title : '';
		}

		$context = [];

		// User placeholders. Accepts a full WP_User OR a lightweight batch user object
		// ({ ID, display_name } from UserBatchLoader) — the email send paths pass the latter,
		// so first/last name are read from user meta when the properties are absent (cheap:
		// the dispatch primes the user-meta cache — see resolve_greeting_name()).
		if ( $user instanceof WP_User ) {
			$context['student_name'] = $user->display_name;
			$context['first_name']   = ! empty( $user->first_name ) ? $user->first_name : $user->display_name;
			$context['last_name']    = $user->last_name;
		} elseif ( is_object( $user ) && ! empty( $user->ID ) ) {
			$display                 = isset( $user->display_name ) ? (string) $user->display_name : '';
			$meta_first              = (string) get_user_meta( (int) $user->ID, 'first_name', true );
			$context['student_name'] = $display;
			$context['first_name']   = '' !== trim( $meta_first ) ? $meta_first : $display;
			$context['last_name']    = (string) get_user_meta( (int) $user->ID, 'last_name', true );
		} else {
			$context['student_name'] = '';
			$context['first_name']   = '';
			$context['last_name']    = '';
		}

		// Course placeholders — CourseRef title when supplied, else provider-routed name;
		// instructor only when the provider is post-backed.
		$context['course_name']     = '' !== $course_title
			? $course_title
			: ( $course_ref ? CourseHelper::name( $course_ref ) : '' );
		$context['instructor_name'] = '';
		$provider                   = LmsProviderRegistry::active();
		if ( $course_ref && $provider && $provider->uses_post_objects() ) {
			$course_post = $course instanceof WP_Post ? $course : get_post( $course_ref );
			if ( $course_post instanceof WP_Post ) {
				$instructor                 = get_user_by( 'ID', $course_post->post_author );
				$context['instructor_name'] = $instructor ? $instructor->display_name : '';
			}
		}

		// Week placeholder.
		$context['week_number'] = $week ? (string) $week : '';

		// Date placeholder.
		$context['current_date'] = wp_date( get_option( 'date_format' ) );

		/**
		 * Filter placeholder context
		 *
		 * @param array                                                  $context Context array.
		 * @param WP_User|object|false|null                              $user    User: a WP_User, a lightweight batch user object ({ID, display_name}), or null/false when none resolved.
		 * @param \DantianCourseCadence\CourseRef|WP_Post|int|null       $course  The course as the caller passed it: usually a CourseRef (not a WP_Post: `ID` is the provider-opaque course ref, `post_title` the name; resolve via provider APIs, never `get_post()`), but a WP_Post or an int course ref is also accepted.
		 * @param int|null                                               $week    Week number.
		 */
		return apply_filters( 'dantian_course_cadence_placeholder_context', $context, $user, $course, $week );
	}

	/**
	 * Build the placeholder context for a PREVIEW that has no real recipient — the trainer's
	 * guidance view. Every token the engine fills is resolved (so a trainer never sees a raw
	 * `{first_name}`); the recipient's name is a labelled sample, and the course / instructor /
	 * week / date are the real ones.
	 *
	 * @param WP_Post|CourseRef|int|null $course Course post, CourseRef or course ID.
	 * @param int|null                   $week   Week number.
	 * @return array Context array with all placeholders.
	 */
	public static function build_sample_context( $course = null, ?int $week = null ): array {
		$context = self::build_context( null, $course, $week );

		$context['student_name'] = __( 'Sample Student', 'dantian-course-cadence' );
		$context['first_name']   = __( 'Sample', 'dantian-course-cadence' );
		$context['last_name']    = __( 'Student', 'dantian-course-cadence' );

		return $context;
	}

	/**
	 * Render a prompt subject for an admin LIST (a table, a card, a dialog title or an accessible name).
	 *
	 * The stored subject is a template. A list that prints it raw shows `Week {week_number}: Welcome,
	 * {student_name}` beside the very value it should hold, and a screen reader reads the braces aloud
	 * (UXR3-002). Where the context is known the list shows the subject as a student will see it: the
	 * real week and course, and a neutral LABELLED sample for the person ("[student]", "[instructor]").
	 * The editor field keeps the raw template. Unknown tokens are left alone; the caller escapes at
	 * output. Mirrored in JS by `renderListSubject()` (src/js/utils/format.js) — tests/unit/
	 * listing-token-parity.test.php keeps the two in step.
	 *
	 * @param string                     $text   Stored subject (a template).
	 * @param WP_Post|CourseRef|int|null $course Course post, CourseRef or course ID, when known.
	 * @param int|null                   $week   Week number, when known.
	 * @return string Subject for display.
	 */
	public static function render_for_listing( string $text, $course = null, ?int $week = null ): string {
		$context = self::build_context( null, $course, $week );

		$student                 = __( '[student]', 'dantian-course-cadence' );
		$context['student_name'] = $student;
		$context['first_name']   = $student;
		$context['last_name']    = $student;
		if ( '' === (string) $context['instructor_name'] ) {
			$context['instructor_name'] = __( '[instructor]', 'dantian-course-cadence' );
		}
		if ( '' === (string) $context['week_number'] ) {
			$context['week_number'] = __( '[week]', 'dantian-course-cadence' );
		}

		return self::replace_placeholders_plain( $text, $context );
	}

	/**
	 * Replace placeholders in text
	 * Security fix: HIGH-005 - Escape placeholder values to prevent XSS
	 * Performance: OPT-010 - Use single regex instead of multiple str_replace
	 *
	 * @param string $text Text containing placeholders.
	 * @param array  $context Context array with placeholder values.
	 * @return string Text with placeholders replaced.
	 */
	public static function replace_placeholders( string $text, array $context ): string {
		if ( empty( $text ) || empty( $context ) ) {
			return $text;
		}

		// PERFORMANCE: Use single regex callback instead of building search/replace arrays.
		// This is 20-30% faster for texts with multiple placeholders.
		$replaced = preg_replace_callback(
			self::TOKEN_PATTERN,
			function ( $matches ) use ( $context ) {
				$key = '' !== $matches[1] ? $matches[1] : $matches[2];
				// Return escaped value if exists, otherwise keep original placeholder.
				return isset( $context[ $key ] ) ? esc_html( (string) $context[ $key ] ) : $matches[0];
			},
			$text
		);

		/**
		 * Filter replaced text
		 *
		 * @param string $replaced Replaced text.
		 * @param string $text Original text.
		 * @param array  $context Context array.
		 */
		return apply_filters( 'dantian_course_cadence_replaced_placeholders', $replaced, $text, $context );
	}

	/**
	 * Replace placeholders in a PLAIN-TEXT context (email subject / header line).
	 *
	 * replace_placeholders() HTML-escapes values because it feeds the HTML email body; a
	 * subject is a plain-text header, so escaping there leaks entities into the inbox
	 * ("Beginner&#039;s Tai Chi &amp; Qigong"). Values are inserted as text with tags
	 * stripped (wp_strip_all_tags) and NO entity encoding. The caller must still run the
	 * result through sanitize_text_field() — it strips CR/LF, which keeps the header safe.
	 * Never use this for HTML output.
	 *
	 * @param string $text    Text containing placeholders.
	 * @param array  $context Context array with placeholder values.
	 * @return string Text with placeholders replaced by plain-text values.
	 */
	public static function replace_placeholders_plain( string $text, array $context ): string {
		if ( empty( $text ) || empty( $context ) ) {
			return $text;
		}

		$replaced = preg_replace_callback(
			self::TOKEN_PATTERN,
			static function ( $matches ) use ( $context ) {
				$key = '' !== $matches[1] ? $matches[1] : $matches[2];
				// Plain text, tags stripped; unknown placeholders are kept verbatim.
				return isset( $context[ $key ] ) ? wp_strip_all_tags( (string) $context[ $key ] ) : $matches[0];
			},
			$text
		);

		/** This filter is documented in PlaceholderHelper::replace_placeholders(). */
		return apply_filters( 'dantian_course_cadence_replaced_placeholders', $replaced, $text, $context );
	}

	/**
	 * Compose an email body from an admin-authored template.
	 *
	 * The {prompts} anchor is expanded to the pre-rendered prompt sections FIRST (that
	 * HTML is trusted — it is built from wp_kses_post'd prompt content upstream and must
	 * not be escaped), then the remaining {key} placeholders are resolved from context
	 * (each value escaped by replace_placeholders()). The template itself is wp_kses_post'd
	 * on save (SettingsSanitizationTrait::sanitize_email_template), so the composed body
	 * carries no unsanitized markup.
	 *
	 * This is the consumption seam for the Settings → Emails "Email Template" field — it
	 * exists so that field can never regress to a dead control (see the 2026-07-04 R-1
	 * remediation and tests/unit/email-template.test.php).
	 *
	 * @param string $template     Admin-authored template containing {prompts} + {key} tokens.
	 * @param string $prompts_html The rendered prompt sections HTML for the week.
	 * @param array  $context      Placeholder context (first_name, course_name, week_number, ...).
	 * @return string Composed body HTML.
	 */
	public static function apply_template( string $template, string $prompts_html, array $context ): string {
		// One pass, longest anchor first: the legacy {{prompts}} leaves no outer braces, and the
		// inserted sections are never searched again (a prompt that mentions "{prompts}" must not
		// pull the plan in a second time).
		$with_prompts = strtr(
			$template,
			array(
				'{{prompts}}' => $prompts_html,
				'{prompts}'   => $prompts_html,
			)
		);
		return self::replace_placeholders( $with_prompts, $context );
	}

	/**
	 * Get placeholder descriptions
	 *
	 * @return array Array of placeholders with descriptions.
	 */
	public static function get_placeholder_descriptions(): array {
		return [
			'{student_name}'    => __( "Student's display name", 'dantian-course-cadence' ),
			'{first_name}'      => __( "Student's first name", 'dantian-course-cadence' ),
			'{last_name}'       => __( "Student's last name", 'dantian-course-cadence' ),
			'{course_name}'     => __( 'Name of what the student is enrolled in', 'dantian-course-cadence' ),
			'{week_number}'     => __( 'Current week number', 'dantian-course-cadence' ),
			'{instructor_name}' => __( "Instructor's name", 'dantian-course-cadence' ),
			'{current_date}'    => __( 'Current date', 'dantian-course-cadence' ),
		];
	}

	/**
	 * Placeholders advertised to admins for the ACTIVE provider — the single source both
	 * the Settings "Available Placeholders" card and the Email Template field helper read,
	 * so the two can never drift (R-4). The set is derived from the keys build_context()
	 * actually fills (a key the engine stops filling drops from the docs automatically),
	 * and {instructor_name} is advertised only when the active provider can fill it — it is
	 * empty under a non-post-backed (native/standalone) provider, so advertising it there
	 * would promise a value the send path can never supply.
	 *
	 * @return array<string,string> placeholder token => description, in canonical order.
	 */
	public static function get_advertised_placeholders(): array {
		$descriptions = self::get_placeholder_descriptions();

		// Single source: only advertise tokens build_context() actually produces.
		$advertised = [];
		foreach ( array_keys( self::build_context() ) as $key ) {
			$token = '{' . $key . '}';
			if ( isset( $descriptions[ $token ] ) ) {
				$advertised[ $token ] = $descriptions[ $token ];
			}
		}

		// {instructor_name} is only fillable by a post-backed provider (see build_context()).
		$provider = LmsProviderRegistry::active();
		if ( ! $provider || ! $provider->uses_post_objects() ) {
			unset( $advertised['{instructor_name}'] );
		}

		return $advertised;
	}
}
