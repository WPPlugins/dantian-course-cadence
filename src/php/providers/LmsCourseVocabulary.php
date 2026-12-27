<?php
/**
 * LMS course vocabulary.
 *
 * The whole-phrase labels and counted phrases shared by the LMS-backed providers
 * (Tutor LMS, LifterLMS), which both call their entity a "course". The native
 * provider keeps its own "Class" vocabulary. Every phrase stays a literal
 * `__()` / `_n()` call so translators and the POT extractor see whole sentences
 * (D0030: never a noun spliced into a template).
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Course vocabulary for LmsProviderInterface::get_labels() and ::get_count_label().
 */
trait LmsCourseVocabulary {

	/**
	 * {@inheritdoc} An LMS calls its entity a "course".
	 *
	 * @return array<string, string>
	 */
	public function get_labels(): array {
		return [
			'noun'                           => 'course',
			'singular'                       => __( 'Course', 'dantian-course-cadence' ),
			'plural'                         => __( 'Courses', 'dantian-course-cadence' ),
			'all_items'                      => __( 'All courses', 'dantian-course-cadence' ),
			'select_item'                    => __( 'Select a course', 'dantian-course-cadence' ),
			'filter_label'                   => __( 'Course:', 'dantian-course-cadence' ),
			'select_label'                   => __( 'Select Course:', 'dantian-course-cadence' ),
			'filter_by_label'                => __( 'Filter by course:', 'dantian-course-cadence' ),
			'filter_aria'                    => __( 'Filter courses by year and course', 'dantian-course-cadence' ),
			'active_only'                    => __( 'Active courses only', 'dantian-course-cadence' ),
			'loading_items'                  => __( 'Loading courses…', 'dantian-course-cadence' ),
			'load_failed'                    => __( 'Could not load courses.', 'dantian-course-cadence' ),
			'not_found'                      => __( 'No courses found.', 'dantian-course-cadence' ),
			/* translators: <a> and </a> wrap a link to the Tutor LMS Courses admin screen; keep the tags. */
			'no_items_help'                  => __( 'Publish a course under <a>Tutor LMS → Courses</a> first, then return here to create a timeline.', 'dantian-course-cadence' ),
			/* translators: <a> and </a> wrap a link to the Tutor LMS Courses admin screen; <a2> and </a2> wrap a link to Timelines & Prompts. Keep the tags. */
			'no_items_help_delivery'         => __( 'Publish a course under <a>Tutor LMS → Courses</a>, then create its timeline in <a2>Timelines & Prompts</a2>.', 'dantian-course-cadence' ),
			'none_selected'                  => __( 'No course selected.', 'dantian-course-cadence' ),
			'selected_item'                  => __( 'Selected course', 'dantian-course-cadence' ),
			'unknown_item'                   => __( 'Unknown course', 'dantian-course-cadence' ),
			'per_item_stats'                 => __( 'Per-Course Statistics', 'dantian-course-cadence' ),
			'item_weeks_sent'                => __( 'Course-Weeks Sent', 'dantian-course-cadence' ),
			'item_weeks_sent_help'           => __( 'Distinct course + week combinations delivered (each combination counts once however many recipients it had).', 'dantian-course-cadence' ),
			'no_students'                    => __( 'No enrolled students found for this course.', 'dantian-course-cadence' ),
			'enrol_help'                     => __( 'Students enrol in Tutor LMS, from the course page.', 'dantian-course-cadence' ),
			'item_unavailable'               => __( 'The course you opened is not available here. It may be unpublished or deleted. Select another course below.', 'dantian-course-cadence' ),
			'all_opted_out'                  => __( 'Every student enrolled in this course has opted out of guidance emails, so student guidance has no recipients; trainer prompts still go out.', 'dantian-course-cadence' ),
			'test_single'                    => __( 'Test Single Course', 'dantian-course-cadence' ),
			'test_single_help'               => __( 'Send a test email for a specific course and student.', 'dantian-course-cadence' ),
			/* translators: %s: configured dispatch day name */
			'weekly_description'             => __( 'All prompts scheduled for dispatch each %s, grouped by course. Shows which guidance every course sends during the selected week.', 'dantian-course-cadence' ),
			/* translators: %s: URL to the Timelines & Prompts workspace */
			'empty_state_workspace'          => __( 'Open <strong><a href="%s">Timelines &amp; Prompts</a></strong> — pick a course, create a timeline, and add weekly prompts.', 'dantian-course-cadence' ),
			'timelines_help'                 => __( 'Manage course timelines. A course usually runs one timeline at a time; add another only to run a separate intake.', 'dantian-course-cadence' ),
			'duplicate_timeline'             => __( 'This course already has a running timeline. Creating another is only needed if you intend to run multiple timelines for this course.', 'dantian-course-cadence' ),
			'no_timelines_to_copy'           => __( 'No timelines available to copy. Create timelines in other courses first.', 'dantian-course-cadence' ),
			'search_label'                   => __( 'Search guidance up to this week across all courses', 'dantian-course-cadence' ),
			'not_enrolled'                   => __( 'You are not enrolled in this course.', 'dantian-course-cadence' ),
			'not_enrolled_any'               => __( 'You are not enrolled in any courses. If you expected to see guidance here, contact your trainer.', 'dantian-course-cadence' ),
			'admin_preview_intro'            => __( 'You are viewing this page as an administrator. Students see their own week of each course here. Pick a course to preview what its students see.', 'dantian-course-cadence' ),
			'admin_preview_none'             => __( 'You are viewing this page as an administrator. Students see their own week of each course here. No course has a timeline yet, so there is nothing to preview.', 'dantian-course-cadence' ),
			/* translators: %s: course name */
			'admin_preview_banner'           => __( 'Previewing %s as its students see it this week. This is a read-only preview.', 'dantian-course-cadence' ),
			/* translators: %s: course name */
			'admin_prefs_preview_banner'     => __( 'Previewing the email choice a student of %s sees. The checkbox is disabled, so nothing is saved.', 'dantian-course-cadence' ),
			'admin_trainer_intro'            => __( 'You are viewing this page as an administrator. Trainers see the courses they teach here. Pick a course to open its trainer view.', 'dantian-course-cadence' ),
			'admin_trainer_none'             => __( 'You are viewing this page as an administrator. Trainers see the courses they teach here. No course has a timeline yet, so there is nothing to open.', 'dantian-course-cadence' ),
			'admin_preview_pick'             => __( 'Pick a course to preview.', 'dantian-course-cadence' ),
			'admin_preview_switch'           => __( 'Switch course', 'dantian-course-cadence' ),
			'admin_prefs_preview_intro'      => __( 'You are viewing this page as an administrator. Students choose here which courses send them weekly email. Pick a course to preview that choice.', 'dantian-course-cadence' ),
			'admin_prefs_preview_none'       => __( 'You are viewing this page as an administrator. Students choose here which courses send them weekly email. No course has a timeline yet, so there is nothing to preview.', 'dantian-course-cadence' ),
			'not_assigned_any'               => __( 'You are not assigned as a trainer to any courses.', 'dantian-course-cadence' ),
			'trainer_on_student_page'        => __( 'This page shows guidance for students. You are a trainer for this site\'s courses — use the trainer editor page to manage guidance.', 'dantian-course-cadence' ),
			/* translators: %s: URL of the trainer editor page */
			'trainer_on_student_page_linked' => __( 'This page shows guidance for students. You are a trainer for this site\'s courses — use the <a href="%s">trainer editor page</a> to manage guidance.', 'dantian-course-cadence' ),
			/* translators: %d: course ID */
			'id_not_found'                   => __( 'Course ID %d not found.', 'dantian-course-cadence' ),
			/* translators: %d: course ID */
			'ref_with_id'                    => __( 'Course #%d', 'dantian-course-cadence' ),
			/* translators: %s: localized start date */
			'guidance_begins'                => __( 'Guidance for this course begins on %s.', 'dantian-course-cadence' ),
			/* translators: %s: localized start date */
			'timeline_begins'                => __( 'The timeline for this course begins on %s.', 'dantian-course-cadence' ),
			'no_timeline'                    => __( 'No active timeline is configured for this course.', 'dantian-course-cadence' ),
			'no_timeline_setup'              => __( 'No active timeline configured for this course. Please set up a timeline in the admin area first.', 'dantian-course-cadence' ),
			'end_reached'                    => __( 'You have reached the end of this course. Use the week navigation above to revisit any past week\'s guidance.', 'dantian-course-cadence' ),
			/* translators: 1: current week, 2: total weeks, 3: course progress percentage */
			'progress_aria'                  => __( 'Course progress: Week %1$d of %2$d (%3$d%%)', 'dantian-course-cadence' ),
			'select_heading'                 => __( 'Select a Course', 'dantian-course-cadence' ),
			'select_help'                    => __( 'Choose a course to view and edit guidance prompts:', 'dantian-course-cadence' ),
			'back_to_list'                   => __( 'Back to Course List', 'dantian-course-cadence' ),
			'not_found_for_year'             => __( 'No courses found for the selected year.', 'dantian-course-cadence' ),
			'filter_year_aria'               => __( 'Filter courses by year', 'dantian-course-cadence' ),
			'email_prefs_intro'              => __( 'Choose which courses you would like to receive guidance emails for.', 'dantian-course-cadence' ),
			'email_prefs_legend'             => __( 'Send me guidance emails for each course that is checked', 'dantian-course-cadence' ),
			'delivery_log_notice'            => __( 'We record when each guidance email is sent to you (the course and week) to prevent duplicate sends.', 'dantian-course-cadence' ),
			'digest_intro'                   => __( 'Here is your guidance for this week across your courses.', 'dantian-course-cadence' ),
			'multiple_items'                 => __( 'Multiple courses', 'dantian-course-cadence' ),
			'test_forbidden'                 => __( 'You do not have permission to test emails for this course', 'dantian-course-cadence' ),
			'trainer_test_recipient'         => __( 'A trainer test email can only be sent to a trainer of this course or to yourself.', 'dantian-course-cadence' ),
			'student_test_recipient'         => __( 'A student test email can only be sent to a student who receives this course\'s guidance, or to yourself.', 'dantian-course-cadence' ),
			/* translators: %s: student display name */
			'student_not_enrolled'           => __( '%s is not enrolled in this course.', 'dantian-course-cadence' ),
			/* translators: %s: student display name */
			'student_opted_out'              => __( '%s has opted out of emails for this course.', 'dantian-course-cadence' ),
			/* translators: %d: current week number */
			'no_student_prompts'             => __( 'No student prompts found up to week %d for this course.', 'dantian-course-cadence' ),
			/* translators: %s: student display name */
			'catchup_not_due_yet'            => __( 'No guidance is due for %s yet, so there is nothing to catch up.', 'dantian-course-cadence' ),
			/* translators: %d: last week that has guidance */
			'guidance_runs_to'               => __( 'This course\'s guidance currently runs to week %d.', 'dantian-course-cadence' ),
			'activity_log_intro'             => __( 'Changes to timelines, prompts, edit suggestions, and catch-ups are logged here.', 'dantian-course-cadence' ),
			'invalid_item_student'           => __( 'Invalid course or student ID.', 'dantian-course-cadence' ),
			'id_required'                    => __( 'Course ID required.', 'dantian-course-cadence' ),
			'manage_forbidden'               => __( 'You do not have permission to manage this course.', 'dantian-course-cadence' ),
			'timeline_move_refused'          => __( 'A timeline cannot be moved to a different course after it has been created. Delete and recreate it under the target course.', 'dantian-course-cadence' ),
			'context_column'                 => __( 'Course / Week', 'dantian-course-cadence' ),
			// Tutor groups lessons under topics; LifterLMS overrides these three (sections).
			'lesson_picker_help'             => __( 'Click a topic to expand and select lessons.', 'dantian-course-cadence' ),
			/* translators: %s: URL of the Tutor LMS course list */
			'create_course_step'             => __( '<strong><a href="%s">Create and publish a Tutor LMS course</a></strong> first; timelines attach to a course.', 'dantian-course-cadence' ),
			'create_course_button'           => __( 'Create a Tutor LMS course', 'dantian-course-cadence' ),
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
				/* translators: %d: number of courses that have a timeline */
				$format = _n( '%d course with a timeline', '%d courses with timelines', $count, 'dantian-course-cadence' );
				break;
			case 'more_with_gap':
				/* translators: %d: number of additional courses missing a prompt for the same week */
				$format = _n( '%d more course has the same gap.', '%d more courses have the same gap.', $count, 'dantian-course-cadence' );
				break;
			case 'weekly_guidance_heading':
				/* translators: %d: number of courses in this week's guidance email */
				$format = _n( 'Your Weekly Guidance (%d course)', 'Your Weekly Guidance (%d courses)', $count, 'dantian-course-cadence' );
				break;
			case 'digest_heading':
				/* translators: %d: number of courses in the admin trainer digest */
				$format = _n( 'Weekly Trainer Guidance Digest (%d course)', 'Weekly Trainer Guidance Digest (%d courses)', $count, 'dantian-course-cadence' );
				break;
			case 'catchup_subject':
				/* translators: %d: number of courses in the catch-up email */
				$format = _n( 'Welcome — Your guidance catch-up (%d course)', 'Welcome — Your guidance catch-up (%d courses)', $count, 'dantian-course-cadence' );
				break;
			case 'catchup_enrolled':
				/* translators: %d: number of courses the student was enrolled in */
				$format = _n( 'You\'ve been enrolled in %d course. Here\'s your guidance catch-up:', 'You\'ve been enrolled in %d courses. Here\'s your guidance catch-up:', $count, 'dantian-course-cadence' );
				break;
			case 'item_dispatch_reached':
				/* translators: %d: number of courses a dispatch run delivered to */
				$format = _n( 'Reached %d course.', 'Reached %d courses.', $count, 'dantian-course-cadence' );
				break;
			case 'in_other_years':
				/* translators: %d: number of courses the selected year filter hides */
				$format = _n( '%d more course in other years', '%d more courses in other years', $count, 'dantian-course-cadence' );
				break;
			default:
				/* translators: %d: number of courses */
				$format = _n( '%d course', '%d courses', $count, 'dantian-course-cadence' );
		}
		return sprintf( $format, $count );
	}
}
