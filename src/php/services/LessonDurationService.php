<?php
/**
 * Lesson durations (1.1.0, D-29): how long a linked lesson takes, in minutes.
 *
 * Two sources, in this order:
 * - the LMS, when it stores one (Tutor LMS: the lesson video's runtime). The provider answers
 *   through an optional `get_lesson_minutes()` method, feature-detected (settled #9). Cadence
 *   shows that value read-only: it is edited in the LMS.
 * - otherwise a value an administrator enters in Cadence's lesson picker, kept on the lesson as
 *   the `_dhcc_lesson_minutes` post meta (StoredNames::POST_META; removed by the opt-in purge).
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

use DantianCourseCadence\Providers\LmsProviderRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lesson duration reads and writes.
 */
final class LessonDurationService {

	/** Post meta holding the Cadence-entered minutes of a lesson. */
	public const META_KEY = '_dhcc_lesson_minutes';

	/** The longest duration accepted, in minutes (one day). */
	public const MAX_MINUTES = 1440;

	/**
	 * The minutes the active LMS stores for a lesson, null when it stores none.
	 *
	 * @param int $lesson_id Lesson post ID.
	 */
	public static function lms_minutes( int $lesson_id ): ?int {
		$provider = LmsProviderRegistry::active();
		if ( $lesson_id < 1 || null === $provider || ! method_exists( $provider, 'get_lesson_minutes' ) ) {
			return null;
		}
		$minutes = $provider->get_lesson_minutes( $lesson_id );
		return is_int( $minutes ) && $minutes > 0 ? $minutes : null;
	}

	/**
	 * The minutes an administrator entered in Cadence, null when none.
	 *
	 * @param int $lesson_id Lesson post ID.
	 */
	public static function cadence_minutes( int $lesson_id ): ?int {
		$raw = get_post_meta( $lesson_id, self::META_KEY, true );
		if ( ! is_numeric( $raw ) ) {
			return null;
		}
		$minutes = (int) $raw;
		return $minutes > 0 && $minutes <= self::MAX_MINUTES ? $minutes : null;
	}

	/**
	 * A lesson's duration and where it comes from. The LMS value wins over Cadence's.
	 *
	 * @param int $lesson_id Lesson post ID.
	 * @return array{minutes: int|null, source: string} source: lms | cadence | none.
	 */
	public static function of( int $lesson_id ): array {
		$lms = self::lms_minutes( $lesson_id );
		if ( null !== $lms ) {
			return [
				'minutes' => $lms,
				'source'  => 'lms',
			];
		}
		$cadence = self::cadence_minutes( $lesson_id );
		return [
			'minutes' => $cadence,
			'source'  => null === $cadence ? 'none' : 'cadence',
		];
	}

	/**
	 * Add each lesson's duration to a provider's topic list (get_course_lessons() shape).
	 *
	 * Every lesson gains `minutes` (int|null) and `minutes_source` (lms | cadence | none). The
	 * lessons' own meta is read in one query first; a provider may read more (Tutor reads a
	 * self-hosted video's attachment metadata per such lesson).
	 *
	 * @param array<int, array{topic:string, lessons:array<int, array<string, mixed>>}> $topics Topic list.
	 * @return array<int, array{topic:string, lessons:array<int, array<string, mixed>>}>
	 */
	public static function decorate( array $topics ): array {
		$ids = [];
		foreach ( $topics as $topic ) {
			foreach ( $topic['lessons'] ?? [] as $lesson ) {
				$ids[] = (int) ( $lesson['id'] ?? 0 );
			}
		}
		$ids = array_values( array_filter( array_unique( $ids ) ) );
		if ( $ids ) {
			update_meta_cache( 'post', $ids );
		}

		foreach ( $topics as $t => $topic ) {
			foreach ( $topic['lessons'] ?? [] as $l => $lesson ) {
				$duration                      = self::of( (int) ( $lesson['id'] ?? 0 ) );
				$lesson['minutes']             = $duration['minutes'];
				$lesson['minutes_source']      = $duration['source'];
				$topics[ $t ]['lessons'][ $l ] = $lesson;
			}
		}
		return $topics;
	}

	/**
	 * Set or clear (null) the Cadence minutes of a lesson.
	 *
	 * Refused while the LMS stores a duration for it: that value is edited in the LMS, and a
	 * Cadence value under it would never show. The caller has already checked the lesson belongs
	 * to a course the user may manage.
	 *
	 * @param int      $lesson_id Lesson post ID.
	 * @param int|null $minutes   1..MAX_MINUTES, or null to clear.
	 * @return true|string True, or a refusal code: set_in_lms | invalid_minutes | save_failed.
	 */
	public static function set_cadence_minutes( int $lesson_id, ?int $minutes ): bool|string {
		if ( null !== self::lms_minutes( $lesson_id ) ) {
			return 'set_in_lms';
		}
		if ( null === $minutes ) {
			delete_post_meta( $lesson_id, self::META_KEY );
			return true;
		}
		if ( $minutes < 1 || $minutes > self::MAX_MINUTES ) {
			return 'invalid_minutes';
		}
		if ( self::cadence_minutes( $lesson_id ) === $minutes ) {
			return true;
		}
		return false !== update_post_meta( $lesson_id, self::META_KEY, $minutes ) ? true : 'save_failed';
	}

	/**
	 * A duration for people: "45 min", "1 h", "1 h 30 min".
	 *
	 * @param int $minutes Minutes (> 0).
	 */
	public static function format( int $minutes ): string {
		$hours = intdiv( $minutes, 60 );
		$rest  = $minutes % 60;
		if ( 0 === $hours ) {
			/* translators: %d: number of minutes */
			return sprintf( __( '%d min', 'dantian-course-cadence' ), $rest );
		}
		if ( 0 === $rest ) {
			/* translators: %d: number of hours */
			return sprintf( __( '%d h', 'dantian-course-cadence' ), $hours );
		}
		/* translators: 1: number of hours, 2: number of minutes */
		return sprintf( __( '%1$d h %2$d min', 'dantian-course-cadence' ), $hours, $rest );
	}
}
