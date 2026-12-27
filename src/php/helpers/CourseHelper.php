<?php
/**
 * Course Helper
 *
 * The single provider-routed way to resolve a course reference to its name or
 * existence. A course ref is opaque (a WP post ID under Tutor/Lifter, a
 * `{prefix}dthub_classes` row id under Native), so `get_post( $course_id )` is
 * WRONG outside a post-backed provider — under Native it returns an unrelated
 * post (e.g. "Hello world!"). Every consumer that needs a course name or an
 * existence check MUST go through this helper instead of `get_post()`.
 *
 * @see DantianCourseCadence\Contracts\LmsProviderInterface::get_course_name()
 * @see DantianCourseCadence\Contracts\LmsProviderInterface::course_exists()
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

use DantianCourseCadence\Contracts\LmsProviderInterface;
use DantianCourseCadence\Providers\LmsProviderRegistry;
use DantianCourseCadence\Providers\NativeProvider;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provider-routed course resolution.
 */
final class CourseHelper {

	/**
	 * Human-readable course name for the given reference, or empty string when
	 * it does not resolve. Provider-routed — never `get_post()`.
	 *
	 * @param int $course_ref Opaque per-provider course reference.
	 * @return string
	 */
	public static function name( int $course_ref ): string {
		$provider = LmsProviderRegistry::active();
		return $provider ? $provider->get_course_name( $course_ref ) : '';
	}

	/**
	 * The name to show for a course the provider's list leaves out: an archived class by its name,
	 * marked as archived, and a deleted one by the provider's "unknown" label (DS-05).
	 *
	 * @param int $course_ref Opaque per-provider course reference.
	 * @return string
	 */
	public static function unlisted_name( int $course_ref ): string {
		$name = self::name( $course_ref );
		if ( '' === $name ) {
			return self::labels()['unknown_item'];
		}
		if ( 'native' !== LmsProviderRegistry::active()?->get_id() ) {
			return $name;
		}
		/* translators: %s: class name */
		return sprintf( __( '%s (archived)', 'dantian-course-cadence' ), $name );
	}

	/**
	 * Whether the given course reference resolves to a real course for the
	 * active provider. Provider-routed — never `get_post()` truthiness.
	 *
	 * @param int $course_ref Opaque per-provider course reference.
	 * @return bool
	 */
	public static function exists( int $course_ref ): bool {
		$provider = LmsProviderRegistry::active();
		return $provider ? $provider->course_exists( $course_ref ) : false;
	}

	/**
	 * The active provider's entity labels — "Class" under Native, "Course"
	 * under an LMS. Shared admin screens read their entity noun from here
	 * instead of hard-coding it.
	 *
	 * @see LmsProviderInterface::get_labels() for the keys.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return self::label_provider()->get_labels();
	}

	/**
	 * A counted entity phrase from the active provider ("%d classes" /
	 * "%d courses"), with real plural forms.
	 *
	 * @see LmsProviderInterface::get_count_label() for the phrases.
	 *
	 * @param int    $count  The number being counted.
	 * @param string $phrase Which counted phrase to render.
	 * @return string
	 */
	public static function count_label( int $count, string $phrase = 'items' ): string {
		return self::label_provider()->get_count_label( $count, $phrase );
	}

	/**
	 * The courses the user instructs, per the active provider. This is the one per-course
	 * "is this user a trainer" rule (D0029: course membership, no role floor), shared by the
	 * trainer page and the student page's empty-enrolment notice. A Subscriber who authors a
	 * course is its instructor here even though the account-level
	 * `is_user_instructor_account()` test, which carries no course, says no.
	 *
	 * @param int $user_id WP user ID.
	 * @return array<int, array{id:int, title:string}>
	 */
	public static function instructor_courses_for( int $user_id ): array {
		$provider = LmsProviderRegistry::active();
		if ( ! $provider ) {
			return array();
		}
		return array_values(
			array_filter(
				$provider->get_courses(),
				static fn( array $c ) => in_array( $user_id, array_map( 'intval', $provider->get_course_instructors( $c['id'] ) ), true )
			)
		);
	}

	/**
	 * Whether the user counts as a trainer on this site: a trainer account, or on the trainer list of
	 * at least one course. The weekly trainer email goes to the course's list, so an administrator who
	 * teaches a course under an LMS gets it with no trainer role on the account (M2). The account
	 * test is the cheap one, so it is asked first.
	 *
	 * @param int $user_id WP user ID.
	 * @return bool
	 */
	public static function is_trainer( int $user_id ): bool {
		$provider = LmsProviderRegistry::active();
		return null !== $provider && $user_id > 0
			&& ( $provider->is_user_instructor_account( $user_id ) || [] !== self::instructor_courses_for( $user_id ) );
	}

	/**
	 * The provider whose labels apply — the active one, or the native set when
	 * no provider resolves (Native is the always-available fallback).
	 *
	 * @return LmsProviderInterface
	 */
	private static function label_provider(): LmsProviderInterface {
		return LmsProviderRegistry::active() ?? new NativeProvider();
	}
}
