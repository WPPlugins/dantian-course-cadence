<?php
/**
 * Tutor LMS Provider
 *
 * Adapts Tutor LMS to TLG's LmsProviderInterface. This is the canonical
 * source of all Tutor-specific LMS logic in TLG from Phase 1 onward.
 * Tutor-specific function calls must not appear outside this file.
 *
 * @see DantianCourseCadence\Contracts\LmsProviderInterface
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence\Providers;

use DantianCourseCadence\CacheService;
use DantianCourseCadence\Contracts\LmsProviderInterface;
use DantianCourseCadence\PendingCatchupService;
use DantianCourseCadence\TimelineService;
use WP_Post;
use WP_User;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tutor LMS implementation of LmsProviderInterface.
 */
final class TutorLmsProvider implements LmsProviderInterface {

	use LmsCourseVocabulary;

	/**
	 * Tutor's post_status for an ACTIVE enrolment on a `tutor_enrolled` post.
	 *
	 * Every membership read allowlists this ONE value. Tutor stores enrolment
	 * state as the post_status: 'completed' is active (what
	 * tutor_utils()->is_enrolled() checks), and a cancellation writes whatever
	 * status Tutor's cancel path passes — by default 'canceled', NOT 'cancel'.
	 * A denylist would therefore have to track Tutor's spellings and any future
	 * expired/pending state; the allowlist fails closed instead.
	 *
	 * This is a CONSTANT rather than a literal repeated per query because the
	 * two reads already drifted once: the 2026-07-22 fix added the filter to
	 * get_enrolled_students() and missed is_user_enrolled(), leaving cancelled
	 * students out of email but still inside every access gate (2026-08-25).
	 */
	private const ACTIVE_ENROLMENT_STATUS = 'completed';

	/**
	 * Lazy-initialised cache service.
	 *
	 * @var CacheService|null
	 */
	private ?CacheService $cache = null;

	/**
	 * Lazy-initialise the CacheService. Doing this in the constructor
	 * would require CacheService to be loaded before the provider is
	 * instantiated (which happens at plugins_loaded priority 18, before
	 * load_plugin at priority 20). Lazy init means we only need it
	 * on first use, when load_plugin has already loaded CacheService.
	 */
	private function cache(): CacheService {
		if ( null === $this->cache ) {
			$this->cache = new CacheService();
		}
		return $this->cache;
	}

	// -----------------------------------------------------------------------
	// Enrollment event translation.
	// -----------------------------------------------------------------------

	/**
	 * Translate Tutor's enrollment completion hook into the provider-neutral
	 * `dantian_course_cadence_enrollment_created` action so EnrollmentService
	 * does not need to know about Tutor-specific post types.
	 *
	 * Called from Plugin::register_providers() at plugins_loaded priority 18.
	 * NativeProvider (step N1) will register an equivalent translation hook
	 * for the dthub_class_members REST/AJAX path.
	 */
	public function register_enrollment_hooks(): void {
		// Path 1 — status TRANSITION to completed. Tutor fires this ONLY from
		// EnrollmentModel::update_enrollments() (approving a pending enrolment,
		// bulk status actions, subscription renewals) — never on direct creation.
		add_action(
			'tutor_enrollment/after/completed',
			function ( int $enrollment_id ): void {
				$post = get_post( $enrollment_id );
				if ( ! $post || 'tutor_enrolled' !== $post->post_type ) {
					return;
				}
				$course_id = (int) $post->post_parent;
				$user_id   = (int) $post->post_author;
				if ( ! $course_id || ! $user_id ) {
					return;
				}
				do_action( 'dantian_course_cadence_enrollment_created', $course_id, $user_id );
			},
			10,
			1
		);

		// Path 2 — enrolment CREATED already-active. EnrollmentModel::do_enroll()
		// (free-course self-enrol, Tutor Pro admin "Enroll a student" — which
		// force-filters even paid enrolments to 'completed' — and the Woo/EDD
		// completed-order flows) inserts the tutor_enrolled post directly with
		// post_status 'completed' and fires ONLY tutor_after_enrolled, never the
		// transition hook above. Listening solely to the transition hook (the
		// pre-release de-duplication change) silently dropped catch-up emails for
		// every direct enrolment. Both listeners are safe together: scheduling is
		// deduped by EnrollmentService (consolidation transient +
		// wp_next_scheduled / WP's 10-minute duplicate-event guard) and sends are
		// content-idempotent since DB v6 (filter_unreceived_prompts — a repeat
		// firing resolves to zero missing prompts and sends nothing).
		add_action(
			'tutor_after_enrolled',
			function ( $course_id, $user_id, $enrollment_id = 0 ): void {
				$course_id = (int) $course_id;
				$user_id   = (int) $user_id;
				if ( ! $course_id || ! $user_id ) {
					return;
				}
				// Defensive: only an ACTIVE enrolment may trigger catch-up. Tutor
				// fires this hook for completed enrolments only, but the status is
				// re-verified here so a changed upstream contract can never leak a
				// catch-up to a pending/cancelled enrolment (mirrors the
				// 2026-07-22 active-only allowlist in get_enrolled_students()).
				if ( $enrollment_id ) {
					$post = get_post( (int) $enrollment_id );
					if ( ! $post || 'tutor_enrolled' !== $post->post_type || 'completed' !== $post->post_status ) {
						return;
					}
				}
				do_action( 'dantian_course_cadence_enrollment_created', $course_id, $user_id );
			},
			10,
			3
		);

		// Removal path: an enrolment cancelled, deleted, refunded or put back to pending
		// changes who is behind, so the cached pending totals and per-course summaries go
		// (TUT-F1). Hook names as in Tutor 4.2.1: Utils fires (course, user) on a cancel or a
		// delete; EnrollmentModel::update_enrollments() fires 'tutor_enrollment/after/{status}'
		// with the enrolment ID (the order and refund flow passes 'cancel', a reverted order
		// 'pending'). The callbacks are resolved when the event fires, after load_plugin.
		add_action(
			'tutor_after_enrollment_cancelled',
			static function ( $course_id = 0, $user_id = 0 ): void {
				self::forget_removed_enrolment( (int) $course_id, (int) $user_id );
			},
			10,
			2
		);
		add_action(
			'tutor_after_enrollment_deleted',
			static function ( $course_id = 0, $user_id = 0 ): void {
				self::forget_removed_enrolment( (int) $course_id, (int) $user_id );
			},
			10,
			2
		);
		add_action( 'tutor_enrollment/after/cancel', [ PendingCatchupService::class, 'invalidate_totals_cache' ], 10, 0 );
		add_action( 'tutor_enrollment/after/pending', [ PendingCatchupService::class, 'invalidate_totals_cache' ], 10, 0 );
	}

	/**
	 * Drop what the plugin caches about an enrolment Tutor just cancelled or deleted.
	 *
	 * @param int $course_id Tutor course (post) ID.
	 * @param int $user_id   User ID.
	 */
	private static function forget_removed_enrolment( int $course_id, int $user_id ): void {
		if ( $course_id && $user_id ) {
			TimelineService::forget_enrollment_date( $course_id, $user_id );
		}
		PendingCatchupService::invalidate_totals_cache();
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_id(): string {
		return 'tutorlms';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_label(): string {
		return __( 'Tutor LMS', 'dantian-course-cadence' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function is_available(): bool {
		return function_exists( 'tutor' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_course_post_type(): string {
		return function_exists( 'tutor' ) ? ( tutor()->course_post_type ?? 'courses' ) : 'courses';
	}

	/**
	 * {@inheritdoc} Tutor's own Courses screen (it carries "New"); the stock
	 * `edit.php?post_type=courses` list is not the screen Tutor itself links to.
	 */
	public function get_courses_admin_url(): string {
		return admin_url( 'admin.php?page=tutor' );
	}

	/**
	 * {@inheritdoc} Tutor has no GET create URL: a course is made by an AJAX POST that creates a
	 * draft (`tutor_create_new_draft_course`, Tutor 4.2.1 classes/Course.php), and `page=create-course`
	 * without a `course_id` does not load the builder. Its Courses screen carries "New".
	 */
	public function get_create_course_url(): string {
		return $this->get_courses_admin_url();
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
		$posts = get_posts(
			[
				'post_type'              => $this->get_course_post_type(),
				'post_status'            => 'publish',
				// Course catalogues are low-cardinality (tens); 500 is a safety
				// ceiling replacing the prohibited `-1` full fetch — not real
				// pagination, so the advisory PostsPerPage sniff is suppressed.
				'posts_per_page'         => 500, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Low-cardinality course catalogue; 500 is a bounded safety ceiling, not unbounded pagination.
				'fields'                 => 'all',
				'no_found_rows'          => true,
				// Nothing reads course terms, so skip the term-cache priming query. The
				// post meta cache stays primed: get_course_instructors() reads it per course.
				'update_post_term_cache' => false,
				'orderby'                => 'title',
				'order'                  => 'ASC',
			]
		);

		if ( ! is_array( $posts ) ) {
			return [];
		}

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
	 * {@inheritdoc} Course refs are post IDs of the course CPT.
	 *
	 * @param int $course_ref WP post ID of a Tutor course.
	 */
	public function course_exists( int $course_ref ): bool {
		$post = get_post( $course_ref );
		return $post instanceof WP_Post && $post->post_type === $this->get_course_post_type();
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int $course_ref WP post ID of a Tutor course.
	 */
	public function get_course_name( int $course_ref ): string {
		$post = get_post( $course_ref );
		if ( ! $post instanceof WP_Post || $post->post_type !== $this->get_course_post_type() ) {
			return '';
		}
		return (string) $post->post_title;
	}

	/**
	 * {@inheritdoc}
	 *
	 * Single query: read the user's `tutor_enrolled` rows (the reverse of
	 * is_user_enrolled) to get course IDs, then one bounded `post__in` fetch —
	 * replaces the per-course N+1 the consumers previously incurred.
	 *
	 * @param int $user_id WP user ID.
	 * @return array<int, array{id:int, title:string, status:string}>
	 */
	public function get_enrolled_courses( int $user_id ): array {
		global $wpdb;

		if ( ! $user_id ) {
			return [];
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WP core table; reverse of is_user_enrolled in one query instead of N. Result cached at the service layer (CacheService::get_user_enrolled_courses).
		// Same ACTIVE_ENROLMENT_STATUS allowlist as the other two membership reads.
		// Without it this returned courses a student had CANCELLED, which reach the
		// weekly digest (WeeklyDigestProvider) and the student's own course list
		// (BaseShortcodeRenderer) — the third site of the 2026-07-22 defect, missed
		// when the other two were fixed and caught by EnrolmentReadConsistency.
		$course_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT post_parent FROM {$wpdb->posts}
				WHERE post_type = 'tutor_enrolled'
				AND post_status = %s
				AND post_author = %d
				AND post_parent > 0",
				self::ACTIVE_ENROLMENT_STATUS,
				$user_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return $this->courses_from_ids( $course_ids );
	}

	/**
	 * Resolve a set of course post IDs to the interface course shape,
	 * restricted to published courses and ordered by title.
	 *
	 * @param array<int|string> $course_ids Raw course post IDs.
	 * @return array<int, array{id:int, title:string, status:string}>
	 */
	private function courses_from_ids( array $course_ids ): array {
		$course_ids = array_values( array_unique( array_filter( array_map( 'absint', $course_ids ) ) ) );
		if ( empty( $course_ids ) ) {
			return [];
		}

		$posts = get_posts(
			[
				'post_type'      => $this->get_course_post_type(),
				'post_status'    => 'publish',
				'post__in'       => $course_ids,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'posts_per_page' => count( $course_ids ),
				'no_found_rows'  => true,
			]
		);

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
	 * {@inheritdoc}
	 *
	 * @param int $course_ref Opaque per-provider course reference (WP post ID).
	 * @return array<int>
	 */
	public function get_enrolled_students( int $course_ref ): array {
		global $wpdb;

		if ( ! $course_ref ) {
			return [];
		}

		// Tutor LMS stores enrolments as 'tutor_enrolled' posts where
		// post_parent = course_id and post_author = student_id. The enrolment
		// STATE is the post_status: 'completed' = active (Tutor's canonical
		// active status — what tutor_utils()->is_enrolled() checks), 'cancel' =
		// cancelled. WITHOUT the post_status filter this returned cancelled (and
		// any future expired/pending) enrolees, so weekly + catch-up emails went
		// to students who had cancelled — the contract is CURRENT students only
		// (mirrors the Lifter adapter's statuses=['enrolled'] scope). Allowlist
		// 'completed' rather than excluding 'cancel', so a new non-active status
		// never silently re-introduces the leak. DISTINCT keeps a re-enrolled
		// student (a 'cancel' row plus a later 'completed' row) correctly IN.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WP core table; no higher-level API for this query.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT post_author FROM {$wpdb->posts}
				WHERE post_type = 'tutor_enrolled'
				AND post_status = %s
				AND post_parent = %d",
				self::ACTIVE_ENROLMENT_STATUS,
				$course_ref
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( empty( $rows ) ) {
			return [];
		}

		return array_values(
			array_map( static fn( $r ) => absint( $r->post_author ), $rows )
		);
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int $course_ref Opaque per-provider course reference (WP post ID).
	 * @return array<int>
	 */
	public function get_course_instructors( int $course_ref ): array {
		if ( ! $course_ref ) {
			return [];
		}

		return $this->cache()->get_course_instructors(
			$course_ref,
			function () use ( $course_ref ) {
				return $this->fetch_course_instructors( $course_ref );
			}
		);
	}

	/**
	 * Fetch course instructors from Tutor LMS data sources.
	 *
	 * @param int $course_ref WP post ID of the course.
	 * @return array<int>
	 */
	private function fetch_course_instructors( int $course_ref ): array {
		// Instructor rights attach to a Tutor course only: without this gate the
		// author of ANY post id passed in (a page, a blog post) became its trainer.
		if ( ! $this->course_exists( $course_ref ) ) {
			return [];
		}

		$instructors = [];

		// Primary instructor is the course post author.
		$course = get_post( $course_ref );
		if ( $course instanceof WP_Post ) {
			$instructors[] = (int) $course->post_author;
		}

		// Multi-instructor add-on stores additional IDs in post meta.
		$additional = get_post_meta( $course_ref, '_tutor_course_instructors', true );
		if ( is_array( $additional ) ) {
			foreach ( $additional as $id ) {
				$instructors[] = absint( $id );
			}
		}

		// Standard Tutor LMS user-meta for instructor–course relationships. Tutor
		// writes it with add_user_meta(), so it is NETWORK-global: the same post id
		// on another site of a multisite network carries it too. WP_User_Query's
		// blog_id scopes the read to members of this site. meta_value is a string
		// column: compare it as a string, so '12abc' does not coerce to 12.
		$meta_ids = get_users(
			[
				'blog_id'     => get_current_blog_id(),
				'meta_key'    => '_tutor_instructor_course_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- the one Tutor store of this relation; meta_key is indexed.
				'meta_value'  => (string) $course_ref, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- exact match on the course id, paired with the indexed meta_key.
				'fields'      => 'ID',
				'count_total' => false,
			]
		);
		foreach ( $meta_ids as $id ) {
			$instructors[] = absint( $id );
		}

		$instructors = array_values( array_unique( array_filter( $instructors ) ) );
		if ( empty( $instructors ) ) {
			return [];
		}

		// The post author and the add-on's ids are per-site post data, but the
		// user may since have been removed from this site (or deleted): a user who
		// is not a member here holds no trainer rights here (D0029: membership,
		// not capability). Tutor's Block keeps `_tutor_instructor_course_id`, so a
		// blocked (or still pending) instructor is dropped by status as well. Prime
		// the user cache (usermeta included) so neither check reads a row per id.
		cache_users( $instructors );
		$blog_id = get_current_blog_id();

		return array_values(
			array_filter(
				$instructors,
				fn( int $id ): bool => is_user_member_of_blog( $id, $blog_id )
					&& ! $this->instructor_status_withheld( $id )
			)
		);
	}

	/**
	 * Whether Tutor LMS withholds instructor standing from a user.
	 *
	 * Tutor records an instructor's standing in the `_tutor_instructor_status`
	 * user meta: `pending` on Apply, `approved` on approval, `blocked` on Block
	 * (Instructors_List::STATUS_*). Its own approved test is
	 * `Utils::is_instructor( $user_id, true )`, which requires `approved`. A
	 * status that is set and is not `approved` therefore grants no instructor
	 * standing. A user with NO status meta (a course author who never applied,
	 * a role granted by hand) is not withheld: D0029 membership decides.
	 *
	 * Reads the meta directly rather than through `tutor_utils()`, whose
	 * `get_user_id()` maps uid 0 to the current user.
	 *
	 * @param int $user_id WP user ID.
	 * @return bool True when the status is set and is not `approved`.
	 */
	private function instructor_status_withheld( int $user_id ): bool {
		$status = (string) get_user_meta( $user_id, '_tutor_instructor_status', true );

		return '' !== $status && 'approved' !== $status;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int $user_id    WP user ID.
	 * @param int $course_ref Opaque per-provider course reference (WP post ID).
	 */
	public function is_user_enrolled( int $user_id, int $course_ref ): bool {
		global $wpdb;

		if ( ! $user_id || ! $course_ref ) {
			return false;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WP core table; no higher-level API for this query.
		// Status allowlist, identical to get_enrolled_students(): a cancelled
		// enrolment must fail the ACCESS gates this feeds (guidance page, search,
		// email preferences), not just the dispatch list.
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				WHERE post_type = 'tutor_enrolled'
				AND post_status = %s
				AND post_parent = %d
				AND post_author = %d
				LIMIT 1",
				self::ACTIVE_ENROLMENT_STATUS,
				$course_ref,
				$user_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * {@inheritdoc}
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

		// A pending, blocked or rejected applicant is a student: Tutor's Apply
		// writes `_is_tutor_instructor` with status `pending`, so the flag alone
		// must not drop them out of the student recipients.
		if ( $this->instructor_status_withheld( $user_id ) ) {
			$cache[ $user_id ] = false;
			return false;
		}

		$roles = is_array( $user->roles ) ? $user->roles : [];
		if ( in_array( 'tutor_instructor', $roles, true )
			|| in_array( 'instructor', $roles, true ) ) {
			$cache[ $user_id ] = true;
			return true;
		}

		// Tutor stores a timestamp in the flag (tutor_time()) and tests it for
		// truthiness (Utils::is_instructor()): any non-empty value but '0' counts.
		$flag = (string) get_user_meta( $user_id, '_is_tutor_instructor', true );

		$cache[ $user_id ] = '' !== $flag && '0' !== $flag;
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
		// Prime the user + usermeta caches once so the per-user role/meta checks read cache, not the database.
		cache_users( $user_ids );
		update_meta_cache( 'user', $user_ids );

		return array_values(
			array_filter(
				$user_ids,
				fn( int $id ): bool => $this->is_user_instructor_account( $id )
			)
		);
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int $user_id    WP user ID.
	 * @param int $course_ref Opaque per-provider course reference (WP post ID).
	 * @return string|null MySQL DATETIME string or null.
	 */
	public function get_enrollment_date( int $user_id, int $course_ref ): ?string {
		return $this->latest_enrolment_stamp( 'post_date', $user_id, $course_ref );
	}

	/**
	 * The enrolment instant in UTC (`post_date_gmt` of the same row get_enrollment_date() reads), for a
	 * caller that must compare it with a UTC column without the ambiguity of a site-local wall clock
	 * (DST end repeats an hour).
	 *
	 * Not on LmsProviderInterface (settled #9): callers feature-detect with method_exists() and fall
	 * back to converting get_enrollment_date(). A row with no valid GMT stamp answers null, so that
	 * fall-back runs.
	 *
	 * @param int $user_id    WP user ID.
	 * @param int $course_ref Opaque per-provider course reference (WP post ID).
	 * @return string|null UTC MySQL DATETIME string or null.
	 */
	public function get_enrollment_date_gmt( int $user_id, int $course_ref ): ?string {
		$gmt = $this->latest_enrolment_stamp( 'post_date_gmt', $user_id, $course_ref );
		return ( null !== $gmt && \DantianCourseCadence\DateHelper::is_valid_date( $gmt ) ) ? $gmt : null;
	}

	/**
	 * One date column of the student's LATEST ACTIVE enrolment row.
	 *
	 * The LATEST ACTIVE enrolment, matching get_enrollment_dates(): a student who cancelled and
	 * re-enrolled leaves both rows, and the rolling schedule starts from the enrolment they hold now.
	 * Same status allowlist as the membership reads, so a cancelled-only student has no date.
	 *
	 * @param string $column    'post_date' (site-local) or 'post_date_gmt' (UTC): a fixed identifier, never user input.
	 * @param int    $user_id   WP user ID.
	 * @param int    $course_ref Opaque per-provider course reference (WP post ID).
	 * @return string|null MySQL DATETIME string or null.
	 */
	private function latest_enrolment_stamp( string $column, int $user_id, int $course_ref ): ?string {
		global $wpdb;

		if ( ! $user_id || ! $course_ref ) {
			return null;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WP core table; no higher-level API for this query.
		$date = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT %i FROM {$wpdb->posts}
				WHERE post_type = 'tutor_enrolled'
				AND post_status = %s
				AND post_parent = %d
				AND post_author = %d
				ORDER BY post_date DESC, ID DESC
				LIMIT 1",
				'post_date_gmt' === $column ? 'post_date_gmt' : 'post_date',
				self::ACTIVE_ENROLMENT_STATUS,
				$course_ref,
				$user_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_string( $date ) ? $date : null;
	}

	/**
	 * Batch variant of get_enrollment_date() — one query for many users (PERF-3).
	 *
	 * Returns the same row as the single read: the latest active enrolment.
	 *
	 * @param int   $course_ref Opaque per-provider course reference (WP post ID).
	 * @param int[] $user_ids   WP user IDs.
	 * @return array<int, string> Map of user_id => MySQL DATETIME. Users with no enrollment are omitted.
	 */
	public function get_enrollment_dates( int $course_ref, array $user_ids ): array {
		global $wpdb;

		$user_ids = array_values( array_unique( array_filter( array_map( 'absint', $user_ids ) ) ) );
		if ( ! $course_ref || empty( $user_ids ) ) {
			return [];
		}

		$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders -- WP core table; post_type/parent + dynamic IN list via placeholders; no higher-level API for this batch query.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_author, MAX(post_date) AS enrolled_at FROM {$wpdb->posts}
				WHERE post_type = 'tutor_enrolled' AND post_status = %s AND post_parent = %d AND post_author IN ( $placeholders )
				GROUP BY post_author",
				...array_merge( [ self::ACTIVE_ENROLMENT_STATUS, $course_ref ], $user_ids )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders

		$map = [];
		foreach ( (array) $rows as $row ) {
			$map[ (int) $row['post_author'] ] = (string) $row['enrolled_at'];
		}
		return $map;
	}

	/**
	 * User-major batch variant of get_enrollment_date() — one query for many courses (PERF-08d).
	 *
	 * The all-courses student page needs one user across many courses (get_enrollment_dates() is
	 * course-major). Returns the same row as the single read: the latest active enrolment.
	 * Not on LmsProviderInterface (settled #9): callers feature-detect with method_exists().
	 *
	 * @param int   $user_id     WP user ID.
	 * @param int[] $course_refs Opaque per-provider course references (WP post IDs).
	 * @return array<int, string> Map of course_ref => MySQL DATETIME. Courses with no active enrolment are omitted.
	 */
	public function get_enrollment_dates_for_user( int $user_id, array $course_refs ): array {
		global $wpdb;

		$course_refs = array_values( array_unique( array_filter( array_map( 'absint', $course_refs ) ) ) );
		if ( ! $user_id || empty( $course_refs ) ) {
			return [];
		}

		$placeholders = implode( ',', array_fill( 0, count( $course_refs ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders -- WP core table; post_type/author + dynamic IN list via placeholders; no higher-level API for this batch query.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_parent, MAX(post_date) AS enrolled_at FROM {$wpdb->posts}
				WHERE post_type = 'tutor_enrolled' AND post_status = %s AND post_author = %d AND post_parent IN ( $placeholders )
				GROUP BY post_parent",
				...array_merge( [ self::ACTIVE_ENROLMENT_STATUS, $user_id ], $course_refs )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders

		$map = [];
		foreach ( (array) $rows as $row ) {
			$map[ (int) $row['post_parent'] ] = (string) $row['enrolled_at'];
		}
		return $map;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int $course_ref Opaque per-provider course reference (WP post ID).
	 * @return array<int, array{topic:string, lessons:array<int, array{id:int, title:string, permalink:string}>}>
	 */
	public function get_course_lessons( int $course_ref ): array {
		if ( ! $course_ref || ! function_exists( 'tutor_utils' ) ) {
			return [];
		}

		$utils  = tutor_utils();
		$topics = $utils->get_topics( $course_ref );

		if ( ! $topics ) {
			return [];
		}

		$lesson_type = function_exists( 'tutor' ) ? ( tutor()->lesson_post_type ?? 'lesson' ) : 'lesson';

		// PERF-29: Tutor Pro's content bank hooks `tutor_course_topic_contents_args` per topic to merge
		// its items, so a batch must not bypass it: with that filter attached keep the per-topic read.
		if ( has_filter( 'tutor_course_topic_contents_args' ) ) {
			return $this->get_course_lessons_per_topic( $topics, $utils, $lesson_type );
		}

		$topic_titles = [];
		while ( $topics->have_posts() ) {
			$topics->the_post();
			$topic_id                  = (int) get_the_ID();
			$topic_titles[ $topic_id ] = (string) get_post_field( 'post_title', $topic_id );
		}
		wp_reset_postdata();

		// The content types Tutor lists under a topic. If a site filter dropped lessons, no topic has any.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Tutor's own filter, applied with its own arguments to mirror Utils::get_course_contents_by_topic().
		$content_types = apply_filters( 'tutor_course_contents_post_types', [ $lesson_type, 'tutor_quiz' ] );
		if ( empty( $topic_titles ) || ! is_array( $content_types ) || ! in_array( $lesson_type, $content_types, true ) ) {
			return [];
		}

		// One paged query for every topic's lessons instead of one WP_Query per topic.
		$by_topic = [];
		$paged    = 1;
		do {
			$query = new \WP_Query(
				[
					'post_type'              => $lesson_type,
					'post_parent__in'        => array_keys( $topic_titles ),
					'orderby'                => [
						'menu_order' => 'ASC',
						'ID'         => 'ASC',
					],
					'posts_per_page'         => 500, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Paged in 500-row batches until exhausted (no -1, no truncation).
					'paged'                  => $paged,
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
				]
			);
			foreach ( $query->posts as $lesson ) {
				if ( $lesson instanceof WP_Post ) {
					$by_topic[ (int) $lesson->post_parent ][] = (int) $lesson->ID;
				}
			}
			$fetched = count( $query->posts );
			++$paged;
		} while ( $fetched >= 500 );

		$result = [];
		foreach ( $topic_titles as $topic_id => $topic_title ) {
			if ( empty( $by_topic[ $topic_id ] ) ) {
				continue;
			}
			$lessons = [];
			foreach ( $by_topic[ $topic_id ] as $lesson_id ) {
				$lessons[] = [
					'id'        => $lesson_id,
					'title'     => (string) get_post_field( 'post_title', $lesson_id ),
					'permalink' => (string) get_permalink( $lesson_id ),
				];
			}
			$result[] = [
				'topic'   => $topic_title,
				'lessons' => $lessons,
			];
		}

		return $result;
	}

	/**
	 * A lesson's length in minutes as Tutor stores it, null when it stores none (1.1.0, D-29).
	 *
	 * Tutor keeps a lesson's length only with its video, in the `_video` post meta, the way
	 * `Utils::get_video_info()` reads it: a self-hosted (html5) video's length is the attachment's
	 * own metadata; any other source carries the runtime typed in the lesson editor. A partial
	 * minute rounds up, so a 30-second clip reads as 1 minute, not none.
	 *
	 * Not on LmsProviderInterface (settled #9): LessonDurationService feature-detects it.
	 *
	 * @param int $lesson_id Lesson post ID.
	 */
	public function get_lesson_minutes( int $lesson_id ): ?int {
		if ( $lesson_id < 1 ) {
			return null;
		}
		$video  = maybe_unserialize( get_post_meta( $lesson_id, '_video', true ) );
		$source = is_array( $video ) ? (string) ( $video['source'] ?? '' ) : '';
		if ( '' === $source || '-1' === $source ) {
			return null;
		}

		$seconds = 0;
		if ( 'html5' === $source ) {
			$meta = wp_get_attachment_metadata( absint( $video['source_video_id'] ?? 0 ) );
			// Tutor's own gate: only a video type it plays counts.
			// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Tutor's own filter, applied with its own default to mirror Utils::get_video_info().
			$types = apply_filters(
				'tutor_video_types',
				[
					'mp4'  => 'video/mp4',
					'webm' => 'video/webm',
					'ogg'  => 'video/ogg',
				]
			);
			// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			if ( is_array( $meta ) && is_array( $types ) && in_array( $meta['mime_type'] ?? '', $types, true ) ) {
				$seconds = isset( $meta['length'] ) && is_numeric( $meta['length'] ) ? (int) $meta['length'] : 0;
				if ( 0 === $seconds && isset( $meta['length_formatted'] ) ) {
					// The formatted length, as minutes and seconds or hours, minutes and seconds.
					foreach ( explode( ':', (string) $meta['length_formatted'] ) as $part ) {
						$seconds = $seconds * 60 + absint( $part );
					}
				}
			}
		} else {
			$runtime = is_array( $video['runtime'] ?? null ) ? $video['runtime'] : [];
			$seconds = absint( $runtime['hours'] ?? 0 ) * 3600 + absint( $runtime['minutes'] ?? 0 ) * 60 + absint( $runtime['seconds'] ?? 0 );
		}

		return $seconds > 0 ? (int) ceil( $seconds / 60 ) : null;
	}

	/**
	 * The per-topic lesson read: one Tutor content query per topic, so every filter on
	 * `tutor_course_topic_contents_args` (Tutor Pro's content bank) still applies.
	 *
	 * @param \WP_Query $topics      The course's topics query.
	 * @param object    $utils       Tutor's utils object.
	 * @param string    $lesson_type Tutor's lesson post type.
	 * @return array<int, array{topic:string, lessons:array<int, array{id:int, title:string, permalink:string}>}>
	 */
	private function get_course_lessons_per_topic( \WP_Query $topics, $utils, string $lesson_type ): array {
		$result = [];

		while ( $topics->have_posts() ) {
			$topics->the_post();
			$topic_id    = get_the_ID();
			$topic_title = (string) get_post_field( 'post_title', $topic_id );

			$contents = $utils->get_course_contents_by_topic( $topic_id, -1 );
			$lessons  = [];

			if ( $contents ) {
				while ( $contents->have_posts() ) {
					$contents->the_post();
					if ( get_post_type() !== $lesson_type ) {
						continue;
					}
					$lessons[] = [
						'id'        => (int) get_the_ID(),
						'title'     => (string) get_post_field( 'post_title', get_the_ID() ),
						'permalink' => (string) get_permalink(),
					];
				}
				wp_reset_postdata();
			}

			if ( ! empty( $lessons ) ) {
				$result[] = [
					'topic'   => (string) $topic_title,
					'lessons' => $lessons,
				];
			}
		}

		wp_reset_postdata();
		return $result;
	}
}
