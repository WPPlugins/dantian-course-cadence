<?php
/**
 * LMS Provider Interface
 *
 * Defines the contract for an LMS-agnostic source of courses, enrolments,
 * instructors, and lessons. Phase 1 of the LMS-agnosticisation plan
 * documented in `dev/docs/LMS-AGNOSTIC-PHASE-1-PLAN.md`.
 *
 * Implementations adapt a specific LMS (Tutor LMS at launch; LifterLMS in
 * Phase 2) or a native, no-LMS cohort store to a single shape the rest of
 * the plugin can read from. Adding a new LMS becomes "implement this
 * interface and register it" rather than touching every call site.
 *
 * The `$course_ref` argument throughout is an opaque per-provider course
 * reference. Under Tutor it is a WP post ID; under Native it is a row id
 * in the shared `{prefix}dthub_classes` table. Callers must not assume the
 * value is a post ID without checking `uses_post_objects()`.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface LmsProviderInterface {

	/**
	 * Stable provider identifier — used as the value of the
	 * `dantian_course_cadence_lms_provider` setting when an admin pins a specific provider.
	 *
	 * Examples: 'tutorlms', 'native'.
	 */
	public function get_id(): string;

	/**
	 * Human-readable label for the settings UI.
	 */
	public function get_label(): string;

	/**
	 * The words the admin UI uses for this provider's course entity — the
	 * `register_post_type()` labels pattern. The native provider calls its
	 * entity a "class" (matching Dantian Training Hub's shared classes); the
	 * LMS adapters call it a "course". Shared admin screens read these labels
	 * instead of hard-coding a noun.
	 *
	 * Every value except `noun` is a COMPLETE, translated phrase written out in
	 * full by the implementation — never a noun concatenated into a sentence
	 * (`sprintf( __( 'All %s' ), $noun )`), which cannot be translated into
	 * languages with grammatical gender or case. Counted phrases are not here:
	 * see get_count_label().
	 *
	 * Must not require the underlying LMS to be active (labels are read for
	 * the settings UI and as a fallback).
	 *
	 * Keys (all required):
	 * - `noun`                  Untranslated machine key naming the noun family
	 *                           ('class' | 'course'). Client code that needs a
	 *                           counted phrase selects between literal `_n()`
	 *                           pairs on it; any other value reads as 'course'.
	 * - `singular`              "Class" — field label / table column header.
	 * - `plural`                "Classes" — count card label.
	 * - `all_items`             "All classes" — tab and filter-scope option.
	 * - `select_item`           "Select a class" — selector placeholder.
	 * - `filter_label`          "Class:" — inline filter label.
	 * - `select_label`          "Select Class:" — test-send selector field label.
	 * - `filter_by_label`       "Filter by class:" — checkbox-group legend.
	 * - `filter_aria`           "Filter classes by year and class" — filter form name.
	 * - `active_only`           "Active classes only" — filter-scope option.
	 * - `not_found`             "No classes found."
	 * - `no_items_help`         Whole translated sentence telling the admin where to create one;
	 *                           contains an `<a>…</a>` slot (createInterpolateElement tags) for the link
	 *                           to the provider's own entity screen. Never spliced from other keys.
	 * - `no_items_help_delivery` Like `no_items_help`, for Email Delivery, where a timeline is not created:
	 *                           an `<a>…</a>` slot for the entity screen and an `<a2>…</a2>` slot for
	 *                           Timelines & Prompts.
	 * - `none_selected`         "No class selected."
	 * - `selected_item`         "Selected class" — stand-in when the name is unknown.
	 * - `unknown_item`          "Unknown class" — stand-in for a deleted entity.
	 * - `per_item_stats`        "Per-Class Statistics" — delivery table heading.
	 * - `item_weeks_sent`       "Class-Weeks Sent" — delivery metric label.
	 * - `item_weeks_sent_help`  Plain-language definition of `item_weeks_sent`.
	 * - `no_students`           "No enrolled students found for this class."
	 * - `enrol_help`            Where students are enrolled; follows `no_students` when this plugin has no members screen to link to.
	 * - `item_unavailable`     "The class you opened is not available here. …" — shown in the workspace when a link names a class it does not list, or the selected one leaves the list (archived, deleted, unpublished).
	 * - `loading_items`        "Loading classes…" — the workspace while its class list loads.
	 * - `load_failed`          "Could not load classes." — leads the workspace's message when that list fails to load.
	 * - `all_opted_out`        "Every student enrolled in this class has opted out of guidance emails, so student guidance has no recipients; trainer prompts still go out." — shown when students are enrolled but none receive the email.
	 * - `test_single`           "Test Single Class" — test-send section heading.
	 * - `test_single_help`      "Send a test email for a specific class and student."
	 * - `weekly_description`    Week-view intro; `%s` = the dispatch day name.
	 * - `empty_state_workspace` Onboarding step (HTML); `%s` = workspace URL.
	 * - `timelines_help`        Timeline workspace intro sentence.
	 * - `duplicate_timeline`    Notice when the entity already has a running timeline.
	 * - `no_timelines_to_copy`  Empty state of the copy-timeline picker.
	 *
	 * Student- and trainer-facing copy (shortcodes) and guidance emails:
	 * - `search_label`          "Search guidance up to this week across all classes" — search field label.
	 * - `not_enrolled`          "You are not enrolled in this class."
	 * - `not_enrolled_any`      "You are not enrolled in any classes. If you expected to see guidance here, contact your trainer."
	 * - `admin_preview_intro`   Administrator with no enrolments on the student page: intro of the read-only "Preview as" picker.
	 * - `admin_preview_none`    The same, when no entity has a timeline to preview.
	 * - `admin_preview_banner`  "Previewing %s as its students see it this week. …" — student-page preview banner; `%s` = entity name.
	 * - `admin_trainer_intro`  Administrator who teaches no entity on the trainer page: intro above the list of entities they can open; `admin_trainer_none` is its nothing-to-open sentence.
	 * - `admin_preview_pick`   "Pick a class to preview." — shown when the requested entity is empty or not previewable.
	 * - `admin_preview_switch` Label of the picker while an entity is being previewed ("Switch class").
	 * - `admin_prefs_preview_banner` Email-preferences preview banner; `%s` = entity name.
	 * - `admin_prefs_preview_intro`  The email-preferences page's picker intro (what students choose there); `admin_prefs_preview_none` is its nothing-to-preview sentence.
	 * - `not_assigned_any`      "You are not assigned as a trainer to any classes."
	 * - `trainer_on_student_page` Notice for a trainer (not a student) who opened the student page; points to the trainer editor page.
	 * - `id_not_found`          "Class ID %d not found."; `%d` = the entity id.
	 * - `ref_with_id`           "Class #%d" — a short reference to an entity by id when its name is unavailable; `%d` = the entity id.
	 * - `guidance_begins`       "Guidance for this class begins on %s."; `%s` = start date.
	 * - `timeline_begins`       "The timeline for this class begins on %s."; `%s` = start date.
	 * - `no_timeline`           "No active timeline is configured for this class."
	 * - `no_timeline_setup`     Trainer notice: no active timeline, set one up in admin.
	 * - `end_reached`           Student notice at the end of a fixed timeline.
	 * - `progress_aria`         "Class progress: Week %1$d of %2$d (%3$d%%)" — progress bar label.
	 * - `select_heading`        "Select a Class" — trainer selector heading.
	 * - `select_help`           "Choose a class to view and edit guidance prompts:"
	 * - `back_to_list`          "Back to Class List" — trainer back link.
	 * - `not_found_for_year`    "No classes found for the selected year."
	 * - `filter_year_aria`      "Filter classes by year" — year filter form name.
	 * - `email_prefs_intro`     Email-preferences intro sentence.
	 * - `email_prefs_legend`    "Send me guidance emails for each class that is checked" — legend of the email-preferences checkbox group; says what a checked box does.
	 * - `delivery_log_notice`   Privacy disclosure sentence naming what the delivery log records.
	 * - `digest_intro`          Default intro of the multi-entity weekly guidance email.
	 * - `multiple_items`        "Multiple classes" — stand-in name for a multi-entity email.
	 * - `test_forbidden`        "You do not have permission to test emails for this class" — test-send refusal.
	 * - `trainer_test_recipient` "A trainer test email can only be sent to a trainer of this class or to yourself."
	 * - `student_test_recipient` "A student test email can only be sent to a student who receives this class's guidance, or to yourself."
	 *
	 * Admin catch-up, audit-log and REST messages (whole phrases — never spliced):
	 * - `student_not_enrolled`  "%s is not enrolled in this class."; `%s` = student display name.
	 * - `student_opted_out`     "%s has opted out of emails for this class."; `%s` = student display name.
	 * - `no_student_prompts`    "No student prompts found up to week %d for this class."; `%d` = week.
	 * - `catchup_not_due_yet`   "No guidance is due for %s yet, so there is nothing to catch up." — manual catch-up refusal for a student whose due week is 0 (a Rolling student who joined before their first dispatch, or a timeline before its first dispatch); `%s` = student display name.
	 * - `guidance_runs_to`      "This class's guidance currently runs to week %d." — student-page notice when a Rolling week is past the last week with guidance; `%d` = that last week.
	 * - `activity_log_intro`    Intro sentence of the Activity log screen: names every kind of change the log records for this provider.
	 * - `invalid_item_student`  "Invalid class or student ID." — catch-up request refusal.
	 * - `id_required`           "Class ID required." — REST missing-parameter error.
	 * - `manage_forbidden`      "You do not have permission to manage this class." — REST refusal.
	 * - `timeline_move_refused` Refusal when a timeline is moved to a different entity after creation.
	 * - `context_column`        "Class / Week" — Audit Log context column heading.
	 *
	 * @return array<string, string>
	 */
	public function get_labels(): array;

	/**
	 * A counted phrase naming this provider's entity, with a real singular /
	 * plural pair for translators — the implementation MUST call `_n()` with
	 * literal strings (e.g. `_n( '%d class', '%d classes', $count, … )`), never
	 * a noun spliced into a generic counted template.
	 *
	 * Phrases:
	 * - `items`           "%d class" / "%d classes" (the default).
	 * - `with_timelines`  "%d class with a timeline" / "%d classes with timelines".
	 * - `more_with_gap`   "%d more class has the same gap." / "%d more classes have the same gap."
	 *                     (a whole sentence, appended after another sentence).
	 * - `weekly_guidance_heading` "Your Weekly Guidance (%d class)" / "(%d classes)".
	 * - `digest_heading`         "Weekly Trainer Guidance Digest (%d class)" / "(%d classes)".
	 * - `catchup_subject`         "Welcome — Your guidance catch-up (%d class)" / "(%d classes)".
	 * - `catchup_enrolled`        "You've been enrolled in %d class. Here's your guidance catch-up:"
	 *                             (a whole sentence, appended after the greeting sentence).
	 * - `item_dispatch_reached`  "Reached %d class." / "Reached %d classes." (a whole sentence, appended
	 *                             after the dispatch "emails sent" sentence).
	 *
	 * An unknown `$phrase` falls back to `items`.
	 *
	 * @param int    $count  The number being counted.
	 * @param string $phrase Which counted phrase to render.
	 * @return string The formatted, translated phrase (number already substituted).
	 */
	public function get_count_label( int $count, string $phrase = 'items' ): string;

	/**
	 * Is this provider's underlying source available on this site?
	 *
	 * The Tutor adapter checks `function_exists( 'tutor' )`. The Native
	 * adapter returns true unconditionally (always available — it is the
	 * fallback).
	 */
	public function is_available(): bool;

	/**
	 * Course post-type slug for this provider, or empty string when the
	 * provider does not back courses with WP post objects.
	 *
	 * Tutor: 'courses' (Tutor LMS's course CPT slug).
	 * Native: '' (Native classes live in `{prefix}dthub_classes`, not in
	 * `wp_posts`).
	 */
	public function get_course_post_type(): string;

	/**
	 * Admin URL of the screen where this provider's courses (or classes) are listed and created.
	 *
	 * The provider names it because the generic `edit.php?post_type=…` list is not always the
	 * right screen: Tutor has its own Courses screen (with "New"), and Native has no post type.
	 *
	 * Tutor: `admin.php?page=tutor`. LifterLMS: `edit.php?post_type=course`.
	 * Native: the Classes page.
	 *
	 * @return string Absolute admin URL (unescaped).
	 */
	public function get_courses_admin_url(): string;

	/**
	 * Admin URL of the screen where a new course (or class) is started.
	 *
	 * A provider with no screen reachable by a plain GET returns its list screen, the nearest
	 * place a new one is started from.
	 *
	 * Tutor: its Courses screen (Tutor creates a course only through an AJAX POST that makes a
	 * draft, so there is no GET create URL). LifterLMS: `post-new.php?post_type=course`.
	 * Native: the Classes page, add form.
	 *
	 * @return string Absolute admin URL (unescaped).
	 */
	public function get_create_course_url(): string;

	/**
	 * Whether `$course_ref` values returned by this provider are WP post
	 * IDs that can be passed to `get_post()`. Tutor: true. Native: false.
	 *
	 * Callers that want to call `get_post( $course_ref )` MUST gate that
	 * call on this flag. Native callers should use
	 * `NativeClassRepository::find( $course_ref )` (Phase 1 work
	 * Workstream N) instead.
	 */
	public function uses_post_objects(): bool;

	/**
	 * All published / active courses for this provider.
	 *
	 * Return shape (plain arrays — no WP_Post leakage):
	 *
	 * @return array<int, array{id:int, title:string, status:string}>
	 *
	 * Order: alphabetical by title (provider-enforced). Callers that need
	 * a different order should sort the result themselves.
	 */
	public function get_courses(): array;

	/**
	 * Whether the given course reference resolves to a real course for this
	 * provider. The provider-routed replacement for `get_post( $course_ref )`
	 * truthiness checks, which are wrong under Native (a class id is not a
	 * post id — `get_post()` returns an unrelated post).
	 *
	 * @param int $course_ref Opaque per-provider course reference.
	 */
	public function course_exists( int $course_ref ): bool;

	/**
	 * Human-readable name/title of the given course, or empty string when the
	 * reference does not resolve. The provider-routed replacement for
	 * `get_post( $course_ref )->post_title`, which under Native resolves to an
	 * unrelated post's title (a class id is a `dthub_classes` row id).
	 *
	 * @param int $course_ref Opaque per-provider course reference.
	 */
	public function get_course_name( int $course_ref ): string;

	/**
	 * Courses the given user is enrolled in as a student.
	 *
	 * Single-query equivalent of filtering get_courses() by is_user_enrolled()
	 * — and bound by the membership invariant below, which is what makes that
	 * equivalence a requirement rather than a description;
	 * implementations should avoid enumerating every course (the N+1).
	 *
	 * @param int $user_id WP user ID.
	 * @return array<int, array{id:int, title:string, status:string}>
	 */
	public function get_enrolled_courses( int $user_id ): array;

	/**
	 * All students CURRENTLY enrolled in the given course.
	 *
	 * Bound by the membership invariant below: this must contain exactly those
	 * users for whom is_user_enrolled( $user, $course_ref ) is true. It feeds
	 * weekly and catch-up dispatch, so a stale member here is an email to someone
	 * who left.
	 *
	 * @param int $course_ref Opaque per-provider course reference.
	 * @return array<int> WP user IDs, deduplicated.
	 */
	public function get_enrolled_students( int $course_ref ): array;

	/**
	 * Instructor (trainer) user IDs for a specific course.
	 *
	 * @param int $course_ref Opaque per-provider course reference.
	 * @return array<int> WP user IDs, deduplicated.
	 */
	public function get_course_instructors( int $course_ref ): array;

	/*
	 * ---------------------------------------------------------------------
	 * MEMBERSHIP INVARIANT — implementers must satisfy this.
	 *
	 * Three reads answer ONE question ("is this student currently on this
	 * course?"), from three directions:
	 *
	 *   is_user_enrolled( $user, $course )   single    -> every ACCESS gate
	 *   get_enrolled_students( $course )     by course -> email dispatch
	 *   get_enrolled_courses( $user )        by user   -> digest + shortcodes
	 *
	 * They MUST agree for every state the underlying LMS can express —
	 * cancelled, expired, suspended, removed, re-enrolled. Enforcing the
	 * status rule separately in each read is how this breaks: between
	 * 2026-07-22 and 2026-08-25 the same defect shipped three times in one
	 * adapter, each fix landing at one site while its siblings kept the bug
	 * (cancelled students kept page access, then kept their weekly digest).
	 *
	 * HOW you satisfy it is yours — filter in one query where you own the SQL,
	 * or derive the list reads from the single read where you do not (the
	 * LifterLMS adapter must, because LLMS_Student_Query's ordering is not
	 * deterministic). Prefer deriving: it makes the invariant structural.
	 *
	 * Enforced for every provider by the EnrolmentReadConsistency trait in
	 * tests/php/providers/ — a new adapter wires it up and it proves this.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Is the given user enrolled as a student in the given course?
	 *
	 * @param int $user_id    WP user ID.
	 * @param int $course_ref Opaque per-provider course reference.
	 */
	public function is_user_enrolled( int $user_id, int $course_ref ): bool;

	/**
	 * Should the given user account be treated as a trainer/instructor
	 * account site-wide? Used as a defensive filter so student-only
	 * dispatches never include trainer accounts even in edge data
	 * states (e.g. a trainer account that is also enrolled as a student).
	 *
	 * @param int $user_id WP user ID.
	 */
	public function is_user_instructor_account( int $user_id ): bool;

	/**
	 * Batch form of is_user_instructor_account(): the subset of the given users that
	 * are instructor accounts, without a per-user query. Behaviour-identical to calling
	 * is_user_instructor_account() on each.
	 *
	 * @param int[] $user_ids WP user IDs.
	 * @return int[] The user IDs that are instructor accounts.
	 */
	public function get_instructor_account_ids( array $user_ids ): array;

	/**
	 * Enrolment date for the given (user, course) pair in MySQL DATETIME
	 * format, on the SITE-LOCAL clock (the clock of `current_time( 'mysql' )`,
	 * which dispatch compares it with), or null when the user is not enrolled.
	 * A re-enrolled student has the date of the enrolment held now. Enforced for
	 * every provider by the ProviderSeamContract trait in tests/php/providers/.
	 *
	 * Used by the catch-up email flow (`EnrollmentService`) to compute
	 * which weeks a late-enrolled student has missed.
	 *
	 * @param int $user_id    WP user ID.
	 * @param int $course_ref Opaque per-provider course reference.
	 * @return string|null MySQL DATETIME string or null.
	 */
	public function get_enrollment_date( int $user_id, int $course_ref ): ?string;

	/**
	 * Topic-grouped lesson list for the given course. Used by the prompt
	 * editor to power the "linked lesson" dropdown.
	 *
	 * Topic and lesson titles are plain text, not HTML-encoded (raw post_title,
	 * no the_title/wptexturize filtering); consumers escape on output.
	 *
	 * Return shape — array of topics, each with a 'topic' string and an
	 * ordered 'lessons' list of `[ id, title, permalink ]` rows:
	 *
	 * @param int $course_ref Opaque per-provider course reference.
	 * @return array<int, array{topic:string, lessons:array<int, array{id:int, title:string, permalink:string}>}>
	 */
	public function get_course_lessons( int $course_ref ): array;
}
