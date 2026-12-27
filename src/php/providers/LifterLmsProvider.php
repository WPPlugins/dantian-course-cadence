<?php
/**
 * LifterLMS Provider
 *
 * Adapts LifterLMS to TLG's LmsProviderInterface. Implementation is ported
 * from Dantian Training Hub's TAM_LifterLMS_Enrollment_Provider, scoped to
 * TLG's narrower 12-method surface (no write operations, no quiz/assignment
 * surfaces, no bulk-completion).
 *
 * Key API mapping:
 *   - course_ref              → LifterLMS 'course' post ID
 *   - get_enrolled_students   → LLMS_Student_Query( post_id, statuses='enrolled' )
 *   - is_user_enrolled        → llms_is_user_enrolled()
 *   - get_enrollment_date     → llms_get_enrollment_date() or lifterlms_user_postmeta table
 *   - get_course_instructors  → LLMS_Course->get_instructors()
 *   - is_user_instructor_acct → 'instructor' / 'instructors_assistant' / 'lms_manager' WP role check
 *   - get_course_lessons      → LLMS_Course sections → their lessons, one query for all sections
 *
 * @see dantian-training-hub/includes/class-lifterlms-enrollment-provider.php — reference implementation
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence\Providers;

use DantianCourseCadence\Contracts\LmsProviderInterface;
use WP_Post;
use WP_User;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * LifterLMS implementation of LmsProviderInterface.
 */
final class LifterLmsProvider implements LmsProviderInterface {

	use LmsCourseVocabulary {
		get_labels as protected vocabulary_labels;
	}

	/**
	 * The plugin's own request-scoped cache group for the batch enrolment reads (S1-07).
	 *
	 * Registered non-persistent, so an entry never outlives the request. LifterLMS's own
	 * `llms_user_%d` entries are read, never written: they are LifterLMS's contract.
	 */
	private const MEMO_GROUP = 'dhcc_lifter_enrolment';

	/**
	 * The LifterLMS actions after which it rewrites or deletes a user's cached enrolment status
	 * and start date for a product (`LLMS_Student::enroll()`, `unenroll()`, `delete_enrollment()`).
	 * The memo forgets the same (user, product) on each, so a repeat read sees the change.
	 */
	private const ENROLMENT_CHANGE_ACTIONS = [
		'llms_user_enrolled_in_course',
		'llms_user_added_to_membership_level',
		'llms_user_removed_from_course',
		'llms_user_removed_from_membership',
		'llms_user_enrollment_deleted',
	];

	/**
	 * {@inheritdoc}
	 */
	public function get_id(): string {
		return 'lifterlms';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_label(): string {
		return __( 'LifterLMS', 'dantian-course-cadence' );
	}

	/**
	 * LifterLMS is available when the main plugin class exists and the
	 * student-query helper is present. Mirrors TH's two-stage check.
	 */
	public function is_available(): bool {
		return class_exists( 'LifterLMS' ) && function_exists( 'llms_enroll_student' );
	}

	/**
	 * {@inheritdoc} The shared course vocabulary, with LifterLMS's own terms: it groups lessons by
	 * section (Tutor's term is topic), its courses are created in LifterLMS, and its course list is the top-level Courses menu
	 * (Tutor's sits under Tutor LMS).
	 *
	 * @return array<string, string>
	 */
	public function get_labels(): array {
		return array_merge(
			$this->vocabulary_labels(),
			[
				'enrol_help'             => __( 'Enrol students in LifterLMS: open the course and use its Student Management box, or give them access through a membership or an access plan.', 'dantian-course-cadence' ),
				'lesson_picker_help'     => __( 'Click a section to expand and select lessons.', 'dantian-course-cadence' ),
				/* translators: <a> and </a> wrap a link to the LifterLMS Courses admin screen; keep the tags. */
				'no_items_help'          => __( 'Publish a course under <a>Courses</a> first, then return here to create a timeline.', 'dantian-course-cadence' ),
				/* translators: <a> and </a> wrap a link to the LifterLMS Courses admin screen; <a2> and </a2> wrap a link to Timelines & Prompts. Keep the tags. */
				'no_items_help_delivery' => __( 'Publish a course under <a>Courses</a>, then create its timeline in <a2>Timelines & Prompts</a2>.', 'dantian-course-cadence' ),
				/* translators: %s: URL of the LifterLMS course list */
				'create_course_step'     => __( '<strong><a href="%s">Create and publish a LifterLMS course</a></strong> first; timelines attach to a course.', 'dantian-course-cadence' ),
				'create_course_button'   => __( 'Create a LifterLMS course', 'dantian-course-cadence' ),
			]
		);
	}

	/**
	 * LifterLMS uses the 'course' CPT (singular, unlike Tutor's 'courses').
	 */
	public function get_course_post_type(): string {
		return 'course';
	}

	/**
	 * {@inheritdoc} LifterLMS lists courses on the stock post-type screen.
	 */
	public function get_courses_admin_url(): string {
		return admin_url( 'edit.php?post_type=' . rawurlencode( $this->get_course_post_type() ) );
	}

	/**
	 * {@inheritdoc} LifterLMS starts a course on the stock post-type "Add New" screen.
	 */
	public function get_create_course_url(): string {
		return admin_url( 'post-new.php?post_type=' . rawurlencode( $this->get_course_post_type() ) );
	}

	/**
	 * {@inheritdoc}
	 */
	public function uses_post_objects(): bool {
		return true;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @return array<int, array{id:int, title:string, status:string}>
	 */
	public function get_courses(): array {
		if ( ! $this->is_available() ) {
			return [];
		}

		$posts = get_posts(
			[
				'post_type'              => 'course',
				'post_status'            => 'publish',
				// Course catalogues are low-cardinality (tens); 500 is a safety
				// ceiling replacing the prohibited `-1` full fetch — not real
				// pagination, so the advisory PostsPerPage sniff is suppressed.
				'posts_per_page'         => 500, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Low-cardinality course catalogue; 500 is a bounded safety ceiling, not unbounded pagination.
				'fields'                 => 'all',
				'no_found_rows'          => true,
				'orderby'                => 'title',
				'order'                  => 'ASC',
				// Nothing reads course terms. Post meta stays primed: the trainer
				// view reads each course's `_llms_instructors`.
				'update_post_term_cache' => false,
			]
		);

		return $this->course_rows( $posts );
	}

	/**
	 * The provider's course row shape, in the order given.
	 *
	 * @param array<int, mixed> $posts get_posts() results.
	 * @return array<int, array{id:int, title:string, status:string}>
	 */
	private function course_rows( array $posts ): array {
		$out = [];
		foreach ( $posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			$out[] = [
				'id'     => (int) $post->ID,
				'title'  => (string) $post->post_title,
				'status' => (string) $post->post_status,
			];
		}
		return $out;
	}

	/**
	 * {@inheritdoc} Course refs are post IDs of the LifterLMS 'course' CPT.
	 *
	 * @param int $course_ref WP post ID of a LifterLMS course.
	 */
	public function course_exists( int $course_ref ): bool {
		$post = get_post( $course_ref );
		return $post instanceof WP_Post && 'course' === $post->post_type;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int $course_ref WP post ID of a LifterLMS course.
	 */
	public function get_course_name( int $course_ref ): string {
		$post = get_post( $course_ref );
		if ( ! $post instanceof WP_Post || 'course' !== $post->post_type ) {
			return '';
		}
		return (string) $post->post_title;
	}

	/**
	 * {@inheritdoc}
	 *
	 * Candidates come from the student's own enrolments
	 * (`LLMS_Student::get_courses()`, available since LLMS 3.0), not one probe per
	 * published course. That API pages at 20 by default, so the plugin's visible
	 * 500 is passed explicitly. Only the candidate course posts are loaded, with
	 * {@see self::get_courses()}' filter and order (published `course` posts, by
	 * title) and its shape, instead of the whole catalogue with its post meta,
	 * which ran once per student in the weekly digest (PERF-03). WP_Query's own
	 * query cache serves a repeat of the same candidate set and is invalidated by
	 * post writes. Each candidate is confirmed with {@see self::is_user_enrolled()}
	 * so this read agrees with every other membership read.
	 *
	 * @param int $user_id WP user ID.
	 * @return array<int, array{id:int, title:string, status:string}>
	 */
	public function get_enrolled_courses( int $user_id ): array {
		if ( ! $this->is_available() || ! $user_id || ! class_exists( 'LLMS_Student' ) ) {
			return [];
		}
		$student = new \LLMS_Student( $user_id );
		$found   = $student->get_courses(
			[
				'status' => 'enrolled',
				'limit'  => 500,
			]
		);
		$ids     = is_array( $found ) && isset( $found['results'] ) && is_array( $found['results'] ) ? array_map( 'intval', $found['results'] ) : [];
		if ( [] === $ids ) {
			return [];
		}
		$ids   = array_values( array_unique( $ids ) );
		$posts = get_posts(
			[
				'post_type'              => 'course',
				'post_status'            => 'publish',
				'post__in'               => $ids,
				'posts_per_page'         => count( $ids ),
				'no_found_rows'          => true,
				'orderby'                => 'title',
				'order'                  => 'ASC',
				// Only the id, title and status are read here.
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			]
		);
		return array_values(
			array_filter(
				$this->course_rows( $posts ),
				fn( array $course ) => $this->is_user_enrolled( $user_id, (int) $course['id'] )
			)
		);
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int $course_ref Opaque per-provider course reference (WP post ID).
	 * @return array<int>
	 */
	public function get_enrolled_students( int $course_ref ): array {
		if ( ! $this->is_available() || ! class_exists( 'LLMS_Student_Query' ) ) {
			return [];
		}

		// LLMS_Student_Query: use post_id (not enrolled_in — that arg is
		// silently ignored in most LLMS versions and falls back to the
		// global $post context). Documented in TH's adapter from
		// DEC-LMS-2026-05-10-03.
		//
		// Offer EVERY enrolment status, not only 'enrolled': the Query reads the
		// "current" status with no tiebreaker (see below), so scoping it to
		// 'enrolled' could drop a student whose live status is enrolled but whom the
		// Query reads as expired/cancelled. batch_enrolled_ids() alone decides who
		// is a member. Fall back to LifterLMS's three core statuses if the
		// status list is unavailable or empty.
		$statuses = function_exists( 'llms_get_enrollment_statuses' ) ? array_keys( (array) llms_get_enrollment_statuses() ) : [];
		if ( empty( $statuses ) ) {
			$statuses = [ 'enrolled', 'expired', 'cancelled' ];
		}
		$query    = new \LLMS_Student_Query(
			[
				'post_id'  => (int) $course_ref,
				'per_page' => 9999,
				'statuses' => $statuses,
			]
		);
		$students = method_exists( $query, 'get_students' ) ? $query->get_students() : [];
		if ( empty( $students ) ) {
			return [];
		}

		$candidates = [];
		foreach ( $students as $s ) {
			$id = is_object( $s ) && method_exists( $s, 'get_id' ) ? (int) $s->get_id() : (int) $s;
			if ( $id > 0 ) {
				$candidates[] = $id;
			}
		}

		// Treat LLMS_Student_Query as a CANDIDATE list (every student with any
		// enrolment row for the course) and let the read the access gates use decide.
		//
		// LifterLMS resolves "current status" in two places that disagree:
		// LLMS_Student::get_enrollment_status() orders by
		// `updated_date DESC, meta_id DESC`, while LLMS_Student_Query orders by
		// `updated_date DESC` alone. `updated_date` is second-granular, so two
		// status rows written in the same second (bulk enrol/expire, membership
		// expiry runs, a re-enrol immediately followed by an expiry) leave the
		// Query with no tiebreaker, and MySQL may hand back the OLDER row — so a
		// cancelled or expired student was returned as current and would be sent
		// weekly and catch-up guidance email — and, the other way round, a
		// re-enrolled student could be read as expired and never offered at all.
		// Confirmed on the gate site (2026-08-25) and pinned by LifterLmsProviderTest.
		// Confirming alone cannot add back a student who was never offered, which is
		// why the Query above is asked for every status.
		//
		// The list read and the access read must agree — the invariant whose
		// violation caused this defect and the Tutor cancelled-enrolment defect
		// the same day. batch_enrolled_ids() keeps it by mirroring
		// llms_is_user_enrolled() exactly (its cache, its tiebroken query, both
		// of its filters) for all candidates in one read; the parity tests in
		// LifterLmsProviderTest pin that it answers what is_user_enrolled() does.
		$enrolled = array_flip( $this->batch_enrolled_ids( $course_ref, $candidates ) );

		return array_values( array_unique( array_filter( $candidates, static fn( int $id ): bool => isset( $enrolled[ $id ] ) ) ) );
	}

	/**
	 * The subset of $user_ids for which `llms_is_user_enrolled( $id, $course_ref )`
	 * answers true, read in one query per 500 users instead of one per user.
	 *
	 * Mirrors LifterLMS 10.x step for step: `llms_is_user_enrolled()` (the user
	 * must exist), `LLMS_Student::get_enrollment_status()` (enrollable post-type
	 * check, section/lesson → parent course, the `enrollment_status_%d` entry in
	 * the `llms_user_%d` cache group, the latest `_status` row tiebroken by
	 * `meta_id`, its `llms_get_enrollment_status` filter) and
	 * `LLMS_Student::is_enrolled()` (its `llms_is_user_enrolled` filter).
	 * LifterLMS's cache entry is read, never written (S1-07): a miss is read from
	 * the table and kept in the plugin's own request memo, which forgets it on
	 * LifterLMS's enrolment-change actions.
	 *
	 * @param int   $course_ref WP post ID of a LifterLMS course (or section/lesson).
	 * @param int[] $user_ids   Candidate WP user IDs.
	 * @return int[] The enrolled user IDs, in candidate order.
	 */
	private function batch_enrolled_ids( int $course_ref, array $user_ids ): array {
		$user_ids = array_values( array_unique( array_filter( array_map( 'absint', $user_ids ) ) ) );
		if ( [] === $user_ids || ! $this->is_available() || ! function_exists( 'llms_is_user_enrolled' ) ) {
			return [];
		}
		if ( ! class_exists( 'LLMS_Student' ) || ! function_exists( 'llms_get_enrollable_status_check_post_types' ) || ! function_exists( 'llms_get_post' ) ) {
			// A LifterLMS older than the read mirrored below: ask it per user.
			return array_values( array_filter( $user_ids, fn( int $id ): bool => $this->is_user_enrolled( $id, $course_ref ) ) );
		}

		// llms_is_user_enrolled() answers false, unfiltered, for a user that does not exist.
		cache_users( $user_ids );
		$user_ids = array_values( array_filter( $user_ids, static fn( int $id ): bool => false !== get_userdata( $id ) ) );

		$product_id   = $course_ref;
		$product_type = get_post_type( $course_ref );
		$checkable    = in_array( $product_type, (array) llms_get_enrollable_status_check_post_types(), true );
		if ( $checkable && in_array( $product_type, [ 'section', 'lesson' ], true ) ) {
			$llms_post = llms_get_post( $course_ref );
			if ( $llms_post ) {
				$product_id = $llms_post->get( 'parent_course' );
			}
		}

		$statuses = [];
		if ( $checkable ) {
			$key    = sprintf( 'enrollment_status_%d', $product_id );
			$misses = [];
			foreach ( $user_ids as $id ) {
				$cached = wp_cache_get( $key, sprintf( 'llms_user_%d', $id ) );
				// LifterLMS re-reads on a miss and on '' (a cached null deserialised by a persistent cache).
				if ( false === $cached || '' === $cached ) {
					$memo = self::memo_get( 'status', (int) $product_id, $id, $found );
					if ( $found ) {
						$statuses[ $id ] = $memo;
					} else {
						$misses[] = $id;
					}
				} else {
					$statuses[ $id ] = $cached;
				}
			}
			foreach ( array_chunk( $misses, 500 ) as $chunk ) {
				$latest = $this->latest_enrollment_statuses( (int) $product_id, $chunk );
				foreach ( $chunk as $id ) {
					$statuses[ $id ] = $latest[ $id ] ?? null;
					self::memo_set( 'status', (int) $product_id, $id, $statuses[ $id ] );
				}
			}
		}

		$enrolled = [];
		foreach ( $user_ids as $id ) {
			$status = $statuses[ $id ] ?? false;
			$status = $status ? $status : false;
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LifterLMS's own filter, applied with its own arguments to mirror LLMS_Student::get_enrollment_status().
			$status = apply_filters( 'llms_get_enrollment_status', $status, $id, $product_id, true );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LifterLMS's own filter, applied with its own arguments to mirror LLMS_Student::is_enrolled().
			$is_enrolled = apply_filters( 'llms_is_user_enrolled', 'enrolled' === strtolower( (string) $status ), new \LLMS_Student( $id ), [ $course_ref ], 'all', true );
			if ( $is_enrolled ) {
				$enrolled[] = $id;
			}
		}
		return $enrolled;
	}

	/**
	 * A batch read's memoised raw value for one (product, user), from the plugin's own
	 * request-scoped group.
	 *
	 * @param string    $what       'status' or 'start'.
	 * @param int       $product_id WP post ID of the course or membership.
	 * @param int       $user_id    WP user ID.
	 * @param bool|null $found      Set to whether an entry exists (a stored null is a hit).
	 * @return mixed The memoised raw value; null when absent.
	 */
	private static function memo_get( string $what, int $product_id, int $user_id, ?bool &$found = null ) {
		$found = false;
		$value = wp_cache_get( self::memo_key( $what, $product_id, $user_id ), self::MEMO_GROUP, false, $found );
		return $found ? $value : null;
	}

	/**
	 * Memoise a batch read's raw value for one (product, user) for the rest of the request.
	 *
	 * The group is made non-persistent and the enrolment-change listeners are attached before
	 * the first entry is stored, so no entry can outlive the request or a LifterLMS write.
	 *
	 * @param string $what       'status', 'start' or 'restart'.
	 * @param int    $product_id WP post ID of the course or membership.
	 * @param int    $user_id    WP user ID.
	 * @param mixed  $value      The raw value read from the table (null when no row).
	 */
	private static function memo_set( string $what, int $product_id, int $user_id, $value ): void {
		wp_cache_add_non_persistent_groups( [ self::MEMO_GROUP ] );
		foreach ( self::ENROLMENT_CHANGE_ACTIONS as $action ) {
			if ( false === has_action( $action, [ self::class, 'forget_enrolment' ] ) ) {
				add_action( $action, [ self::class, 'forget_enrolment' ], 10, 2 );
			}
		}
		wp_cache_set( self::memo_key( $what, $product_id, $user_id ), $value, self::MEMO_GROUP );
	}

	/**
	 * Forget the memoised status and start date of one (user, product). Hooked to
	 * LifterLMS's enrolment-change actions by memo_set(); not for direct use.
	 *
	 * @param mixed $user_id    WP user ID, as LifterLMS passes it.
	 * @param mixed $product_id WP post ID of the course or membership, as LifterLMS passes it.
	 */
	public static function forget_enrolment( $user_id, $product_id ): void {
		$user_id    = absint( $user_id );
		$product_id = absint( $product_id );
		foreach ( [ 'status', 'start', 'restart' ] as $what ) {
			wp_cache_delete( self::memo_key( $what, $product_id, $user_id ), self::MEMO_GROUP );
		}
	}

	/**
	 * The memo key of one (product, user) value.
	 *
	 * @param string $what       'status', 'start' or 'restart'.
	 * @param int    $product_id WP post ID of the course or membership.
	 * @param int    $user_id    WP user ID.
	 */
	private static function memo_key( string $what, int $product_id, int $user_id ): string {
		return sprintf( '%s_%d_%d', $what, $product_id, $user_id );
	}

	/**
	 * The latest `_status` value per user for one product, as
	 * LLMS_Student::get_enrollment_status() reads it: newest `updated_date`,
	 * ties broken by the newest `meta_id`.
	 *
	 * @param int   $product_id WP post ID of a LifterLMS course or membership.
	 * @param int[] $user_ids   WP user IDs (non-empty).
	 * @return array<int, string|null> Map of user_id => status; users with no row are absent.
	 */
	private function latest_enrollment_statuses( int $product_id, array $user_ids ): array {
		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- LifterLMS custom table; table via %i, dynamic IN list via placeholders; memoised per user in the plugin's own request-scoped group by the caller.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, meta_value FROM %i
				WHERE meta_key = %s AND post_id = %d AND user_id IN ( $placeholders )
				ORDER BY user_id ASC, updated_date DESC, meta_id DESC",
				...array_merge( [ $wpdb->prefix . 'lifterlms_user_postmeta', '_status', $product_id ], $user_ids )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$latest = [];
		foreach ( (array) $rows as $row ) {
			$uid = (int) $row->user_id;
			if ( ! array_key_exists( $uid, $latest ) ) {
				$latest[ $uid ] = null === $row->meta_value ? null : (string) $row->meta_value;
			}
		}
		return $latest;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int $course_ref Opaque per-provider course reference (WP post ID).
	 * @return array<int>
	 */
	public function get_course_instructors( int $course_ref ): array {
		if ( ! $this->is_available() || ! class_exists( 'LLMS_Course' ) ) {
			return [];
		}

		// A deleted course leaves LLMS_Course with a null post (PHP warning on post_author).
		if ( ! $this->course_exists( $course_ref ) ) {
			return [];
		}

		$course = new \LLMS_Course( $course_ref );

		// LLMS_Course::get_instructors() returns an array of instructor data.
		// arrays, each with an 'id' key. Fall back to post_author if the.
		// method is unavailable (older LLMS versions).
		if ( method_exists( $course, 'get_instructors' ) ) {
			$instructors = $course->get_instructors();
			$ids         = [];
			foreach ( $instructors as $instr ) {
				$id = isset( $instr['id'] ) ? (int) $instr['id'] : 0;
				if ( $id > 0 ) {
					$ids[] = $id;
				}
			}
			if ( ! empty( $ids ) ) {
				return array_values( array_unique( $ids ) );
			}
		}

		// Fallback: post author is always the primary instructor.
		$post = get_post( $course_ref );
		return $post instanceof WP_Post ? [ (int) $post->post_author ] : [];
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int $user_id    WP user ID.
	 * @param int $course_ref Opaque per-provider course reference (WP post ID).
	 */
	public function is_user_enrolled( int $user_id, int $course_ref ): bool {
		if ( ! $this->is_available() || ! function_exists( 'llms_is_user_enrolled' ) ) {
			return false;
		}
		return (bool) llms_is_user_enrolled( $user_id, $course_ref );
	}

	/**
	 * A user is an instructor account when they hold one of LifterLMS's
	 * instructor-class WP roles: 'instructor' or 'instructors_assistant'
	 * (the roles LifterLMS actually registers), or 'lms_manager'. Note there
	 * is no 'lms_instructor' role in LifterLMS — checking it never matched a
	 * real instructor.
	 *
	 * @param int $user_id WP user ID.
	 */
	public function is_user_instructor_account( int $user_id ): bool {
		static $cache = [];
		if ( ! $user_id ) {
			return false;
		}
		if ( isset( $cache[ $user_id ] ) ) {
			return $cache[ $user_id ];
		}

		$user = get_user_by( 'ID', $user_id );
		if ( ! $user instanceof WP_User ) {
			$cache[ $user_id ] = false;
			return false;
		}

		$roles             = is_array( $user->roles ) ? $user->roles : [];
		$cache[ $user_id ] = in_array( 'instructor', $roles, true )
			|| in_array( 'instructors_assistant', $roles, true )
			|| in_array( 'lms_manager', $roles, true );
		return $cache[ $user_id ];
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int[] $user_ids WP user IDs.
	 * @return int[] The user IDs that are instructor accounts.
	 */
	public function get_instructor_account_ids( array $user_ids ): array {
		$user_ids = array_values( array_unique( array_filter( array_map( 'absint', $user_ids ) ) ) );
		if ( empty( $user_ids ) ) {
			return [];
		}
		// Prime the user cache once so the per-user role checks read cache, not the database.
		cache_users( $user_ids );

		return array_values(
			array_filter(
				$user_ids,
				fn( int $id ): bool => $this->is_user_instructor_account( $id )
			)
		);
	}

	/**
	 * LifterLMS stores enrollment dates in wp_lifterlms_user_postmeta
	 * with meta_key='_start_date' (LLMS 5+) or through the enrollment object.
	 * Uses LLMS_Student::get_enrollment_date() when available; falls back to
	 * a direct table query.
	 *
	 * @param int $user_id    WP user ID.
	 * @param int $course_ref Opaque per-provider course reference (WP post ID).
	 * @return string|null MySQL DATETIME string or null.
	 */
	public function get_enrollment_date( int $user_id, int $course_ref ): ?string {
		if ( ! $this->is_available() || ! $user_id || ! $course_ref ) {
			return null;
		}

		// A date only for a CURRENT member, the same answer as is_user_enrolled():
		// both reads below return the last change TO 'enrolled' whatever the status
		// is now, so a cancelled or expired student would keep a date and the rolling
		// schedule would keep running for them.
		if ( ! $this->is_user_enrolled( $user_id, $course_ref ) ) {
			return null;
		}

		// LLMS_Student::get_enrollment_date() available in LLMS 3.25+. Pass an
		// explicit MySQL format — its default is a localized DISPLAY string
		// (e.g. "June 6, 2026"), which breaks this method's documented
		// "MySQL DATETIME" contract and is unparseable by DateTime on
		// non-English locales (→ fatal / wrong week downstream). When the method
		// exists its answer is final: a falsy result means "not enrolled" (null),
		// never a cue to guess from the status history.
		if ( class_exists( 'LLMS_Student' ) ) {
			$student = new \LLMS_Student( $user_id );
			if ( method_exists( $student, 'get_enrollment_date' ) ) {
				$date = $student->get_enrollment_date( $course_ref, 'enrolled', 'Y-m-d H:i:s' );
				if ( ! $date ) {
					return null;
				}
				// ADV-1 / R1: LifterLMS keeps the FIRST enrolment's `_start_date` when a
				// cancelled or expired student re-enrols, so its answer is the wrong week.
				$restart = $this->reenrolment_starts( $course_ref, array( $user_id ) )[ $user_id ] ?? null;
				return ( null !== $restart && strtotime( $restart ) > strtotime( (string) $date ) ) ? $restart : (string) $date;
			}
		}

		// Fallback for a LifterLMS without that method: the latest change TO the
		// 'enrolled' status in the user-postmeta table (a cancelled or expired
		// row is not an enrolment).
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- LifterLMS custom table; no LifterLMS API covers this fallback path.
		$date = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT updated_date FROM %i
				WHERE user_id = %d AND post_id = %d AND meta_key = %s AND meta_value = %s
				ORDER BY updated_date DESC, meta_id DESC LIMIT 1',
				$wpdb->prefix . 'lifterlms_user_postmeta',
				$user_id,
				$course_ref,
				'_status',
				'enrolled'
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return is_string( $date ) ? $date : null;
	}

	/**
	 * Batch variant of get_enrollment_date() — one membership read and one date
	 * read for many users (PERF-08).
	 *
	 * Answers what the single read answers: a date only for a CURRENT member
	 * (batch_enrolled_ids() is is_user_enrolled() for many), and that date as
	 * LLMS_Student::get_enrollment_date( $course, 'enrolled', 'Y-m-d H:i:s' )
	 * reads it — the `date_enrolled_%s` entry in the `llms_user_%d` cache group,
	 * else the latest `_start_date` row, formatted through date_i18n(). As in
	 * batch_enrolled_ids(), LifterLMS's entry is read, never written; a miss is
	 * kept in the plugin's own request memo.
	 *
	 * @param int   $course_ref Opaque per-provider course reference (WP post ID).
	 * @param int[] $user_ids   WP user IDs.
	 * @return array<int, string> Map of user_id => MySQL DATETIME. Users with no enrollment are omitted.
	 */
	public function get_enrollment_dates( int $course_ref, array $user_ids ): array {
		if ( ! $this->is_available() || ! $course_ref || [] === $user_ids ) {
			return [];
		}

		$members = $this->batch_enrolled_ids( $course_ref, $user_ids );
		if ( [] === $members ) {
			return [];
		}

		// The single read's own capability check, on one member's LLMS_Student.
		if ( ! class_exists( 'LLMS_Student' ) || ! method_exists( new \LLMS_Student( $members[0] ), 'get_enrollment_date' ) ) {
			// The single read's fallback branch, per member.
			$dates = [];
			foreach ( $members as $id ) {
				$date = $this->get_enrollment_date( $id, $course_ref );
				if ( null !== $date ) {
					$dates[ $id ] = $date;
				}
			}
			return $dates;
		}

		$key    = sprintf( 'date_%1$s_%2$s', 'enrolled', $course_ref );
		$raw    = [];
		$misses = [];
		foreach ( $members as $id ) {
			$cached = wp_cache_get( $key, sprintf( 'llms_user_%d', $id ) );
			// LifterLMS re-reads on a miss and on '' (a cached null deserialised by a persistent cache).
			if ( false === $cached || '' === $cached ) {
				$memo = self::memo_get( 'start', $course_ref, $id, $found );
				if ( $found ) {
					$raw[ $id ] = $memo;
				} else {
					$misses[] = $id;
				}
			} else {
				$raw[ $id ] = $cached;
			}
		}
		foreach ( array_chunk( $misses, 500 ) as $chunk ) {
			$latest = $this->latest_start_dates( $course_ref, $chunk );
			foreach ( $chunk as $id ) {
				$raw[ $id ] = $latest[ $id ] ?? null;
				self::memo_set( 'start', $course_ref, $id, $raw[ $id ] );
			}
		}

		// ADV-1 / R1, as in the single read: a re-enrolment after a cancellation or expiry
		// counts from the re-enrolment, which LifterLMS's `_start_date` does not record.
		$restarts = [];
		$unread   = [];
		foreach ( $members as $id ) {
			$memo = self::memo_get( 'restart', $course_ref, $id, $found );
			if ( $found ) {
				$restarts[ $id ] = $memo;
			} else {
				$unread[] = $id;
			}
		}
		foreach ( array_chunk( $unread, 500 ) as $chunk ) {
			$read = $this->reenrolment_starts( $course_ref, $chunk );
			foreach ( $chunk as $id ) {
				$restarts[ $id ] = $read[ $id ] ?? null;
				self::memo_set( 'restart', $course_ref, $id, $restarts[ $id ] );
			}
		}
		foreach ( $restarts as $id => $restart ) {
			if ( null !== $restart && ( empty( $raw[ $id ] ) || strtotime( $restart ) > strtotime( (string) $raw[ $id ] ) ) ) {
				$raw[ $id ] = $restart;
			}
		}

		$dates = [];
		foreach ( $members as $id ) {
			$res = $raw[ $id ] ?? null;
			if ( $res ) {
				$dates[ $id ] = (string) date_i18n( 'Y-m-d H:i:s', strtotime( (string) $res ) );
			}
		}
		return $dates;
	}

	/**
	 * When each user's CURRENT run of 'enrolled' status began, for users whose run
	 * follows a cancellation, expiry or other non-enrolled status (ADV-1 / R1, 2026-11-10).
	 *
	 * LifterLMS writes `_start_date` only on a first enrolment
	 * (LLMS_Student::enroll() → insert_enrollment_postmeta()); re-enrolling a cancelled
	 * or expired student adds a `_status` row only, so `_start_date` (and
	 * LLMS_Student::get_enrollment_date()) still names the first enrolment and the
	 * rolling week counts from it. The status history is ordered as
	 * latest_enrollment_statuses() orders it (updated_date, then meta_id). A user whose
	 * history has never left 'enrolled' is absent: their `_start_date` is right.
	 *
	 * @param int   $product_id WP post ID of a LifterLMS course or membership.
	 * @param int[] $user_ids   WP user IDs (non-empty).
	 * @return array<int, string> Map of user_id => site-local MySQL DATETIME of the re-enrolment.
	 */
	private function reenrolment_starts( int $product_id, array $user_ids ): array {
		global $wpdb;
		$user_ids = array_values( array_filter( array_map( 'intval', $user_ids ) ) );
		if ( [] === $user_ids ) {
			return [];
		}
		$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- LifterLMS custom table; table via %i, dynamic IN list via placeholders.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, meta_value, updated_date FROM %i
				WHERE meta_key = %s AND post_id = %d AND user_id IN ( $placeholders )
				ORDER BY user_id ASC, updated_date ASC, meta_id ASC",
				...array_merge( [ $wpdb->prefix . 'lifterlms_user_postmeta', '_status', $product_id ], $user_ids )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$runs = [];
		foreach ( (array) $rows as $row ) {
			$id   = (int) $row->user_id;
			$prev = $runs[ $id ]['prev'] ?? null;
			if ( ! isset( $runs[ $id ] ) ) {
				$runs[ $id ] = [
					'prev'  => null,
					'start' => null,
				];
			}
			if ( 'enrolled' === $row->meta_value ) {
				if ( null !== $prev && 'enrolled' !== $prev ) {
					$runs[ $id ]['start'] = (string) $row->updated_date;
				}
			} else {
				$runs[ $id ]['start'] = null;
			}
			$runs[ $id ]['prev'] = (string) $row->meta_value;
		}

		$starts = [];
		foreach ( $runs as $id => $run ) {
			if ( 'enrolled' === $run['prev'] && null !== $run['start'] ) {
				$starts[ $id ] = $run['start'];
			}
		}
		return $starts;
	}

	/**
	 * The latest `_start_date` row's `updated_date` per user for one product, as
	 * LLMS_Student::get_enrollment_date( $product, 'enrolled' ) reads it.
	 *
	 * @param int   $product_id WP post ID of a LifterLMS course or membership.
	 * @param int[] $user_ids   WP user IDs (non-empty).
	 * @return array<int, string> Map of user_id => raw `updated_date`; users with no row are absent.
	 */
	private function latest_start_dates( int $product_id, array $user_ids ): array {
		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- LifterLMS custom table; table via %i, dynamic IN list via placeholders; memoised per user in the plugin's own request-scoped group by the caller.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, MAX(updated_date) AS d FROM %i
				WHERE meta_key = %s AND post_id = %d AND user_id IN ( $placeholders )
				GROUP BY user_id",
				...array_merge( [ $wpdb->prefix . 'lifterlms_user_postmeta', '_start_date', $product_id ], $user_ids )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$latest = [];
		foreach ( (array) $rows as $row ) {
			if ( null !== $row->d ) {
				$latest[ (int) $row->user_id ] = (string) $row->d;
			}
		}
		return $latest;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int $course_ref Opaque per-provider course reference (WP post ID).
	 * @return array<int, array{topic:string, lessons:array<int, array{id:int, title:string, permalink:string}>}>
	 */
	public function get_course_lessons( int $course_ref ): array {
		if ( ! $this->is_available() || ! class_exists( 'LLMS_Course' ) ) {
			return [];
		}

		// A deleted course leaves LLMS_Course with a null post (PHP warning on post_author).
		if ( ! $this->course_exists( $course_ref ) ) {
			return [];
		}

		$course   = new \LLMS_Course( $course_ref );
		$sections = method_exists( $course, 'get_sections' ) ? $course->get_sections( 'sections' ) : [];

		$section_ids = [];
		foreach ( $sections as $section ) {
			if ( is_object( $section ) && method_exists( $section, 'get' ) ) {
				$section_ids[] = (int) $section->get( 'id' );
			}
		}
		$lessons_by_section = function_exists( 'llms_get_post' ) ? $this->lessons_by_section( $section_ids ) : [];

		$result = [];

		foreach ( $sections as $section ) {
			if ( ! is_object( $section ) || ! method_exists( $section, 'get' ) ) {
				continue;
			}

			$section_id    = (int) $section->get( 'id' );
			$section_title = (string) $section->get( 'title', true );

			$lesson_list = [];
			foreach ( $lessons_by_section[ $section_id ] ?? [] as $post ) {
				$lesson = function_exists( 'llms_get_post' ) ? llms_get_post( $post ) : null;
				if ( ! is_object( $lesson ) || ! method_exists( $lesson, 'get' ) ) {
					continue;
				}
				$lid           = (int) $lesson->get( 'id' );
				$lesson_list[] = [
					'id'        => $lid,
					'title'     => (string) $lesson->get( 'title', true ),
					'permalink' => (string) get_permalink( $lid ),
				];
			}

			if ( ! empty( $lesson_list ) ) {
				$result[] = [
					'topic'   => $section_title,
					'lessons' => $lesson_list,
				];
			}
		}

		return $result;
	}

	/**
	 * The lessons of many LifterLMS sections in one query, grouped by section.
	 *
	 * Mirrors LLMS_Section::get_lessons() (LifterLMS 10.x), which runs one
	 * WP_Query per section: `lesson` posts whose `_llms_parent_section` is the
	 * section, ordered by `_llms_order` numerically, default post status, at
	 * most 500. Here one query covers every section (ties broken by ID, paged
	 * at 500), and each section keeps its own lessons in that order, capped at
	 * 500 as the per-section read was.
	 *
	 * @param int[] $section_ids WP post IDs of LifterLMS sections.
	 * @return array<int, WP_Post[]> Map of section ID => its lesson posts, in order.
	 */
	private function lessons_by_section( array $section_ids ): array {
		$section_ids = array_values( array_unique( array_filter( array_map( 'absint', $section_ids ) ) ) );
		if ( [] === $section_ids ) {
			return [];
		}

		$wanted  = array_flip( $section_ids );
		$grouped = [];
		$paged   = 1;
		do {
			$query = new \WP_Query(
				[
					'post_type'              => 'lesson',
					'meta_key'               => '_llms_order', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- LifterLMS keeps lesson order only in post meta; the same key LLMS_Section::get_lessons() orders by.
					'meta_query'             => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- LifterLMS keeps the section tree only in post meta; one query replaces LLMS's one per section.
						[
							'key'     => '_llms_parent_section',
							'value'   => $section_ids,
							'compare' => 'IN',
						],
					],
					'orderby'                => [
						'meta_value_num' => 'ASC',
						'ID'             => 'ASC',
					],
					'posts_per_page'         => 500, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- LLMS_Section::get_lessons()'s own page size; paged below, not an unbounded fetch.
					'paged'                  => $paged,
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
				]
			);
			$posts = $query->posts;
			foreach ( $posts as $post ) {
				if ( ! $post instanceof WP_Post ) {
					continue;
				}
				$parents = array_unique( array_map( 'absint', (array) get_post_meta( $post->ID, '_llms_parent_section', false ) ) );
				foreach ( $parents as $parent ) {
					if ( isset( $wanted[ $parent ] ) && count( $grouped[ $parent ] ?? [] ) < 500 ) {
						$grouped[ $parent ][] = $post;
					}
				}
			}
			++$paged;
			$full_page = 500 === count( $posts );
		} while ( $full_page );

		return $grouped;
	}

	// -----------------------------------------------------------------------
	// Enrollment event translation.
	// -----------------------------------------------------------------------

	/**
	 * Translate LifterLMS enrollment events into the provider-neutral
	 * dantian_course_cadence_enrollment_created action so EnrollmentService
	 * fires catch-up emails without knowing about LifterLMS.
	 *
	 * Called from Plugin::register_providers().
	 */
	public function register_enrollment_hooks(): void {
		add_action(
			'llms_user_enrolled_in_course',
			static function ( $user_id, $course_id ): void {
				$user_id   = absint( $user_id );
				$course_id = absint( $course_id );
				if ( $user_id && $course_id ) {
					do_action( 'dantian_course_cadence_enrollment_created', $course_id, $user_id );
				}
			},
			10,
			2
		);
	}
}
