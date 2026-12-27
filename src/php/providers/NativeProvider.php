<?php
/**
 * Native Provider
 *
 * Adapts TLG's own cohort/class layer (dthub_classes / dthub_class_members shared
 * tables) to LmsProviderInterface. This is the always-available fallback
 * when no LMS plugin is installed. When Dantian Training Hub is also active,
 * both plugins read/write the same physical tables.
 *
 * Role translation: the shared tables store 'instructor' (TH vocabulary) but
 * TLG's internal audience model uses 'trainer'. This class translates at the
 * boundary — all public interface methods speak 'trainer', all DB calls speak
 * 'instructor'.
 *
 * @see DantianCourseCadence\Native\SharedClassSchema  — table schema
 * @see DantianCourseCadence\Native\NativeClassRepository — CRUD
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence\Providers;

use DantianCourseCadence\Contracts\LmsProviderInterface;
use DantianCourseCadence\Native\NativeClassRepository;
use DantianCourseCadence\Native\SharedClassSchema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * LMS provider for the native cohort/class layer (no external LMS required).
 */
final class NativeProvider implements LmsProviderInterface {

	/**
	 * {@inheritdoc}
	 */
	public function get_id(): string {
		return 'native';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_label(): string {
		return __( 'Native (Classes)', 'dantian-course-cadence' );
	}

	/**
	 * {@inheritdoc} Native calls its entity a "class" — matching Dantian
	 * Training Hub's shared classes, which live in the same table.
	 *
	 * @return array<string, string>
	 */
	public function get_labels(): array {
		return [
			'noun'                           => 'class',
			'singular'                       => __( 'Class', 'dantian-course-cadence' ),
			'plural'                         => __( 'Classes', 'dantian-course-cadence' ),
			'all_items'                      => __( 'All classes', 'dantian-course-cadence' ),
			'select_item'                    => __( 'Select a class', 'dantian-course-cadence' ),
			'filter_label'                   => __( 'Class:', 'dantian-course-cadence' ),
			'select_label'                   => __( 'Select Class:', 'dantian-course-cadence' ),
			'filter_by_label'                => __( 'Filter by class:', 'dantian-course-cadence' ),
			'filter_aria'                    => __( 'Filter classes by year and class', 'dantian-course-cadence' ),
			'active_only'                    => __( 'Active classes only', 'dantian-course-cadence' ),
			'not_found'                      => __( 'No classes found.', 'dantian-course-cadence' ),
			/* translators: <a> and </a> wrap a link to the Classes admin page; keep the tags. */
			'no_items_help'                  => __( 'Go to <a>Classes</a> and add a class, or restore an archived one, then return here to create a timeline.', 'dantian-course-cadence' ),
			/* translators: <a> and </a> wrap a link to the Classes admin page; <a2> and </a2> wrap a link to Timelines & Prompts. Keep the tags. */
			'no_items_help_delivery'         => __( 'Add a class under <a>Classes</a>, then create its timeline in <a2>Timelines & Prompts</a2>.', 'dantian-course-cadence' ),
			'loading_items'                  => __( 'Loading classes…', 'dantian-course-cadence' ),
			'load_failed'                    => __( 'Could not load classes.', 'dantian-course-cadence' ),
			'none_selected'                  => __( 'No class selected.', 'dantian-course-cadence' ),
			'selected_item'                  => __( 'Selected class', 'dantian-course-cadence' ),
			'unknown_item'                   => __( 'Unknown class', 'dantian-course-cadence' ),
			'per_item_stats'                 => __( 'Per-Class Statistics', 'dantian-course-cadence' ),
			'item_weeks_sent'                => __( 'Class-Weeks Sent', 'dantian-course-cadence' ),
			'item_weeks_sent_help'           => __( 'Distinct class + week combinations delivered (each combination counts once however many recipients it had).', 'dantian-course-cadence' ),
			'no_students'                    => __( 'No enrolled students found for this class.', 'dantian-course-cadence' ),
			'enrol_help'                     => __( 'Add students to the class where your classes are managed.', 'dantian-course-cadence' ),
			'item_unavailable'               => __( 'The class you opened is not available here. It may be archived or deleted. To work on an archived class, restore it on the Classes screen. Or select another class below.', 'dantian-course-cadence' ),
			'all_opted_out'                  => __( 'Every student enrolled in this class has opted out of guidance emails, so student guidance has no recipients; trainer prompts still go out.', 'dantian-course-cadence' ),
			'test_single'                    => __( 'Test Single Class', 'dantian-course-cadence' ),
			'test_single_help'               => __( 'Send a test email for a specific class and student.', 'dantian-course-cadence' ),
			/* translators: %s: configured dispatch day name */
			'weekly_description'             => __( 'All prompts scheduled for dispatch each %s, grouped by class. Shows which guidance every class sends during the selected week.', 'dantian-course-cadence' ),
			/* translators: %s: URL to the Timelines & Prompts workspace */
			'empty_state_workspace'          => __( 'Open <strong><a href="%s">Timelines &amp; Prompts</a></strong> — pick a class, create a timeline, and add weekly prompts.', 'dantian-course-cadence' ),
			'timelines_help'                 => __( 'Manage class timelines. A class usually runs one timeline at a time; add another only to run a separate intake.', 'dantian-course-cadence' ),
			'duplicate_timeline'             => __( 'This class already has a running timeline. Creating another is only needed if you intend to run multiple timelines for this class.', 'dantian-course-cadence' ),
			'no_timelines_to_copy'           => __( 'No timelines available to copy. Create timelines in other classes first.', 'dantian-course-cadence' ),
			'search_label'                   => __( 'Search guidance up to this week across all classes', 'dantian-course-cadence' ),
			'not_enrolled'                   => __( 'You are not enrolled in this class.', 'dantian-course-cadence' ),
			'not_enrolled_any'               => __( 'You are not enrolled in any classes. If you expected to see guidance here, contact your trainer.', 'dantian-course-cadence' ),
			'admin_preview_intro'            => __( 'You are viewing this page as an administrator. Students see their own week of each class here. Pick a class to preview what its students see.', 'dantian-course-cadence' ),
			'admin_preview_none'             => __( 'You are viewing this page as an administrator. Students see their own week of each class here. No class has a timeline yet, so there is nothing to preview.', 'dantian-course-cadence' ),
			/* translators: %s: class name */
			'admin_preview_banner'           => __( 'Previewing %s as its students see it this week. This is a read-only preview.', 'dantian-course-cadence' ),
			/* translators: %s: class name */
			'admin_prefs_preview_banner'     => __( 'Previewing the email choice a student of %s sees. The checkbox is disabled, so nothing is saved.', 'dantian-course-cadence' ),
			'admin_trainer_intro'            => __( 'You are viewing this page as an administrator. Trainers see the classes they teach here. Pick a class to open its trainer view.', 'dantian-course-cadence' ),
			'admin_trainer_none'             => __( 'You are viewing this page as an administrator. Trainers see the classes they teach here. No class has a timeline yet, so there is nothing to open.', 'dantian-course-cadence' ),
			'admin_preview_pick'             => __( 'Pick a class to preview.', 'dantian-course-cadence' ),
			'admin_preview_switch'           => __( 'Switch class', 'dantian-course-cadence' ),
			'admin_prefs_preview_intro'      => __( 'You are viewing this page as an administrator. Students choose here which classes send them weekly email. Pick a class to preview that choice.', 'dantian-course-cadence' ),
			'admin_prefs_preview_none'       => __( 'You are viewing this page as an administrator. Students choose here which classes send them weekly email. No class has a timeline yet, so there is nothing to preview.', 'dantian-course-cadence' ),
			'not_assigned_any'               => __( 'You are not assigned as a trainer to any classes.', 'dantian-course-cadence' ),
			'trainer_on_student_page'        => __( 'This page shows guidance for students. You are a trainer for this site\'s classes — use the trainer editor page to manage guidance.', 'dantian-course-cadence' ),
			/* translators: %s: URL of the trainer editor page */
			'trainer_on_student_page_linked' => __( 'This page shows guidance for students. You are a trainer for this site\'s classes — use the <a href="%s">trainer editor page</a> to manage guidance.', 'dantian-course-cadence' ),
			/* translators: %d: class ID */
			'id_not_found'                   => __( 'Class ID %d not found.', 'dantian-course-cadence' ),
			/* translators: %d: class ID */
			'ref_with_id'                    => __( 'Class #%d', 'dantian-course-cadence' ),
			/* translators: %s: localized start date */
			'guidance_begins'                => __( 'Guidance for this class begins on %s.', 'dantian-course-cadence' ),
			/* translators: %s: localized start date */
			'timeline_begins'                => __( 'The timeline for this class begins on %s.', 'dantian-course-cadence' ),
			'no_timeline'                    => __( 'No active timeline is configured for this class.', 'dantian-course-cadence' ),
			'no_timeline_setup'              => __( 'No active timeline configured for this class. Please set up a timeline in the admin area first.', 'dantian-course-cadence' ),
			'end_reached'                    => __( 'You have reached the end of this class. Use the week navigation above to revisit any past week\'s guidance.', 'dantian-course-cadence' ),
			/* translators: 1: current week, 2: total weeks, 3: class progress percentage */
			'progress_aria'                  => __( 'Class progress: Week %1$d of %2$d (%3$d%%)', 'dantian-course-cadence' ),
			'select_heading'                 => __( 'Select a Class', 'dantian-course-cadence' ),
			'select_help'                    => __( 'Choose a class to view and edit guidance prompts:', 'dantian-course-cadence' ),
			'back_to_list'                   => __( 'Back to Class List', 'dantian-course-cadence' ),
			'not_found_for_year'             => __( 'No classes found for the selected year.', 'dantian-course-cadence' ),
			'filter_year_aria'               => __( 'Filter classes by year', 'dantian-course-cadence' ),
			'email_prefs_intro'              => __( 'Choose which classes you would like to receive guidance emails for.', 'dantian-course-cadence' ),
			'email_prefs_legend'             => __( 'Send me guidance emails for each class that is checked', 'dantian-course-cadence' ),
			'delivery_log_notice'            => __( 'We record when each guidance email is sent to you (the class and week) to prevent duplicate sends.', 'dantian-course-cadence' ),
			'digest_intro'                   => __( 'Here is your guidance for this week across your classes.', 'dantian-course-cadence' ),
			'multiple_items'                 => __( 'Multiple classes', 'dantian-course-cadence' ),
			'test_forbidden'                 => __( 'You do not have permission to test emails for this class', 'dantian-course-cadence' ),
			'trainer_test_recipient'         => __( 'A trainer test email can only be sent to a trainer of this class or to yourself.', 'dantian-course-cadence' ),
			'student_test_recipient'         => __( 'A student test email can only be sent to a student who receives this class\'s guidance, or to yourself.', 'dantian-course-cadence' ),
			/* translators: %s: student display name */
			'student_not_enrolled'           => __( '%s is not enrolled in this class.', 'dantian-course-cadence' ),
			/* translators: %s: student display name */
			'student_opted_out'              => __( '%s has opted out of emails for this class.', 'dantian-course-cadence' ),
			/* translators: %d: current week number */
			'no_student_prompts'             => __( 'No student prompts found up to week %d for this class.', 'dantian-course-cadence' ),
			/* translators: %s: student display name */
			'catchup_not_due_yet'            => __( 'No guidance is due for %s yet, so there is nothing to catch up.', 'dantian-course-cadence' ),
			/* translators: %d: last week that has guidance */
			'guidance_runs_to'               => __( 'This class\'s guidance currently runs to week %d.', 'dantian-course-cadence' ),
			'activity_log_intro'             => __( 'Changes to timelines, prompts, edit suggestions, classes, and catch-ups are logged here.', 'dantian-course-cadence' ),
			'invalid_item_student'           => __( 'Invalid class or student ID.', 'dantian-course-cadence' ),
			'id_required'                    => __( 'Class ID required.', 'dantian-course-cadence' ),
			'manage_forbidden'               => __( 'You do not have permission to manage this class.', 'dantian-course-cadence' ),
			'timeline_move_refused'          => __( 'A timeline cannot be moved to a different class after it has been created. Delete and recreate it under the target class.', 'dantian-course-cadence' ),
			'context_column'                 => __( 'Class / Week', 'dantian-course-cadence' ),
		];
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int    $count  The number being counted.
	 * @param string $phrase Which counted phrase to render.
	 */
	public function get_count_label( int $count, string $phrase = 'items' ): string {
		switch ( $phrase ) {
			case 'with_timelines':
				/* translators: %d: number of classes that have a timeline */
				$format = _n( '%d class with a timeline', '%d classes with timelines', $count, 'dantian-course-cadence' );
				break;
			case 'more_with_gap':
				/* translators: %d: number of additional classes missing a prompt for the same week */
				$format = _n( '%d more class has the same gap.', '%d more classes have the same gap.', $count, 'dantian-course-cadence' );
				break;
			case 'weekly_guidance_heading':
				/* translators: %d: number of classes in this week's guidance email */
				$format = _n( 'Your Weekly Guidance (%d class)', 'Your Weekly Guidance (%d classes)', $count, 'dantian-course-cadence' );
				break;
			case 'digest_heading':
				/* translators: %d: number of classes in the admin trainer digest */
				$format = _n( 'Weekly Trainer Guidance Digest (%d class)', 'Weekly Trainer Guidance Digest (%d classes)', $count, 'dantian-course-cadence' );
				break;
			case 'catchup_subject':
				/* translators: %d: number of classes in the catch-up email */
				$format = _n( 'Welcome — Your guidance catch-up (%d class)', 'Welcome — Your guidance catch-up (%d classes)', $count, 'dantian-course-cadence' );
				break;
			case 'catchup_enrolled':
				/* translators: %d: number of classes the student was enrolled in */
				$format = _n( 'You\'ve been enrolled in %d class. Here\'s your guidance catch-up:', 'You\'ve been enrolled in %d classes. Here\'s your guidance catch-up:', $count, 'dantian-course-cadence' );
				break;
			case 'item_dispatch_reached':
				/* translators: %d: number of classes a dispatch run delivered to */
				$format = _n( 'Reached %d class.', 'Reached %d classes.', $count, 'dantian-course-cadence' );
				break;
			case 'in_other_years':
				/* translators: %d: number of classes the selected year filter hides */
				$format = _n( '%d more class in other years', '%d more classes in other years', $count, 'dantian-course-cadence' );
				break;
			default:
				/* translators: %d: number of classes */
				$format = _n( '%d class', '%d classes', $count, 'dantian-course-cadence' );
		}
		return sprintf( $format, $count );
	}

	/**
	 * Always available — Native is the always-on fallback.
	 */
	public function is_available(): bool {
		return true;
	}

	/**
	 * {@inheritdoc} Native classes are not WP posts.
	 */
	public function get_course_post_type(): string {
		return '';
	}

	/**
	 * {@inheritdoc} Native classes are managed on the plugin's Classes page.
	 */
	public function get_courses_admin_url(): string {
		return admin_url( 'admin.php?page=dantian-course-cadence-classes' );
	}

	/**
	 * {@inheritdoc} The Classes page, add form.
	 */
	public function get_create_course_url(): string {
		return admin_url( 'admin.php?page=dantian-course-cadence-classes&dhcc_action=add' );
	}

	/**
	 * {@inheritdoc} Course ref values are dthub_classes row IDs, not WP post IDs.
	 */
	public function uses_post_objects(): bool {
		return false;
	}

	/**
	 * Returns all active classes as plain arrays.
	 *
	 * @return array<int, array{id:int, title:string, status:string}>
	 */
	public function get_courses(): array {
		$rows = NativeClassRepository::find_all_active();
		return array_map(
			static fn( array $row ) => [
				'id'     => (int) $row['id'],
				'title'  => (string) $row['label'],
				'status' => (string) $row['status'],
			],
			$rows
		);
	}

	/**
	 * {@inheritdoc} Resolves against the shared classes table — NOT get_post().
	 *
	 * @param int $course_ref Opaque per-provider course reference (dthub_classes.id).
	 */
	public function course_exists( int $course_ref ): bool {
		return null !== NativeClassRepository::find( $course_ref );
	}

	/**
	 * {@inheritdoc} Returns the class label from the shared classes table.
	 *
	 * @param int $course_ref Opaque per-provider course reference (dthub_classes.id).
	 */
	public function get_course_name( int $course_ref ): string {
		$row = NativeClassRepository::find( $course_ref );
		return $row ? (string) ( $row['label'] ?? '' ) : '';
	}

	/**
	 * {@inheritdoc}
	 *
	 * One reverse query for the active classes the user is a student of, in
	 * get_courses()' order and shape. Read fresh on every call: it is the
	 * enrolment authority for the student page, the weekly digest and erasure.
	 *
	 * @param int $user_id WP user ID.
	 * @return array<int, array{id:int, title:string, status:string}>
	 */
	public function get_enrolled_courses( int $user_id ): array {
		if ( ! $user_id ) {
			return [];
		}
		return array_map(
			static fn( array $row ) => [
				'id'     => (int) $row['id'],
				'title'  => (string) $row['label'],
				'status' => (string) $row['status'],
			],
			NativeClassRepository::find_active_classes_for_member( $user_id, 'student' )
		);
	}

	/**
	 * Read the student and instructor lists of many classes in one query.
	 *
	 * Optional batching hook, not on LmsProviderInterface: callers that loop over courses ask for
	 * it with method_exists() so a provider without it is read one course at a time.
	 *
	 * @param array<int> $course_refs Opaque per-provider course references (dthub_classes.id).
	 * @return void
	 */
	public function prime_course_members( array $course_refs ): void {
		NativeClassRepository::prime_active_members( $course_refs );
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int $course_ref Opaque per-provider course reference (dthub_classes.id).
	 * @return array<int> WP user IDs.
	 */
	public function get_enrolled_students( int $course_ref ): array {
		return NativeClassRepository::get_active_member_ids( $course_ref, 'student' );
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int $course_ref Opaque per-provider course reference (dthub_classes.id).
	 * @return array<int> WP user IDs.
	 */
	public function get_course_instructors( int $course_ref ): array {
		return NativeClassRepository::get_active_member_ids( $course_ref, 'instructor' );
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int $user_id    WP user ID.
	 * @param int $course_ref Opaque per-provider course reference.
	 */
	public function is_user_enrolled( int $user_id, int $course_ref ): bool {
		return in_array(
			$user_id,
			NativeClassRepository::get_active_member_ids( $course_ref, 'student' ),
			true
		);
	}

	/**
	 * {@inheritdoc} A user is an instructor account if they hold the 'instructor' role in any active class.
	 *
	 * @param int $user_id WP user ID.
	 */
	public function is_user_instructor_account( int $user_id ): bool {
		static $cache = [];
		if ( ! $user_id ) {
			return false;
		}
		if ( ! isset( $cache[ $user_id ] ) ) {
			$cache[ $user_id ] = NativeClassRepository::is_instructor_in_any_class( $user_id );
		}
		return $cache[ $user_id ];
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int[] $user_ids WP user IDs.
	 * @return int[] The user IDs that are instructors in at least one active class.
	 */
	public function get_instructor_account_ids( array $user_ids ): array {
		return NativeClassRepository::instructor_ids_among( $user_ids );
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int $user_id    WP user ID.
	 * @param int $course_ref Opaque per-provider course reference.
	 * @return string|null MySQL DATETIME string or null.
	 */
	public function get_enrollment_date( int $user_id, int $course_ref ): ?string {
		return NativeClassRepository::get_enrollment_date( $course_ref, $user_id );
	}

	/**
	 * The enrolment instant in UTC, as stored, for a caller that must compare it with a UTC column
	 * without the ambiguity of a site-local wall clock (DST end repeats an hour).
	 *
	 * Not on LmsProviderInterface (settled #9): callers feature-detect with method_exists() and fall
	 * back to converting get_enrollment_date().
	 *
	 * @param int $user_id    WP user ID.
	 * @param int $course_ref Opaque per-provider course reference.
	 * @return string|null UTC MySQL DATETIME string or null.
	 */
	public function get_enrollment_date_gmt( int $user_id, int $course_ref ): ?string {
		return NativeClassRepository::get_enrollment_date_gmt( $course_ref, $user_id );
	}

	/**
	 * Batch variant of get_enrollment_date() — one query for many users (PERF-3).
	 *
	 * @param int   $course_ref Opaque per-provider course reference (dthub_classes.id).
	 * @param int[] $user_ids   WP user IDs.
	 * @return array<int, string> Map of user_id => MySQL DATETIME. Users with no enrollment row are omitted.
	 */
	public function get_enrollment_dates( int $course_ref, array $user_ids ): array {
		return NativeClassRepository::get_enrollment_dates( $course_ref, $user_ids );
	}

	/**
	 * {@inheritdoc} Native classes have no lesson/content structure — returns empty array.
	 *
	 * @param int $course_ref Opaque per-provider course reference.
	 * @return array<int, array{topic:string, lessons:array}>
	 */
	public function get_course_lessons( int $course_ref ): array {
		return [];
	}
}
