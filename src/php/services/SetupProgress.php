<?php
/**
 * Go-live progress — the ONE source for the "Quick start" checklist.
 *
 * The Overview zero-state and Settings → Schedule both tell the same go-live
 * story. Each step's completion is derived from real data (a class exists, a
 * timeline exists, the student guidance page URL is saved and leads to the guidance, an
 * email-preferences page is reachable, the dispatch schedule was saved, a test email was sent), so
 * neither screen keeps its own copy of the wording or of the progress. The order is the go-live
 * order: content, then the pages the emails link to, then the schedule, then a test email whose
 * links resolve (R4).
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/CacheService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CourseHelper.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/DatabaseHelper.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/EmailPrefsLink.php';
require_once DHCC_PLUGIN_DIR . '/src/php/native/NativeClassRepository.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/StudentPageSetup.php';

/**
 * Setup progress.
 */
final class SetupProgress {

	/**
	 * Option holding the timestamp of the first successful test email.
	 */
	public const TEST_EMAIL_OPTION = 'dhcc_setup_test_email_sent';

	/**
	 * Cache key of the request's computed steps, in CacheService::NATIVE_GROUP (non-persistent,
	 * so it never outlives the request or leaks between tests that flush the object cache).
	 */
	private const STEPS_KEY = 'setup_progress_steps';

	/**
	 * Options the steps read directly or through EmailPrefsLink::url() / StudentPageSetup. A change
	 * to any of them (added, updated or deleted) forgets the memoised steps.
	 */
	private const INPUT_OPTIONS = [ 'dhcc_schedule_saved', 'dhcc_email_day', self::TEST_EMAIL_OPTION, StudentPageSetup::OPTION, 'dhcc_email_prefs_url' ];

	/**
	 * Record that mail delivery is proven: any successful test send (single or
	 * multi-course) or a real weekly delivery to a student. Idempotent.
	 *
	 * @return void
	 */
	public static function record_test_email_sent(): void {
		if ( false === get_option( self::TEST_EMAIL_OPTION, false ) ) {
			add_option( self::TEST_EMAIL_OPTION, time(), '', false );
		}
		self::flush();
	}

	/**
	 * Forget the request's computed steps, so the next steps() call reads fresh state.
	 *
	 * The single invalidation entry point: the input-option hooks below, NativeClassRepository
	 * (class created or deleted), record_test_email_sent() and tests all call it.
	 *
	 * @internal
	 *
	 * @return void
	 */
	public static function flush(): void {
		wp_cache_delete( self::STEPS_KEY, CacheService::NATIVE_GROUP );
	}

	/**
	 * The ordered go-live steps.
	 *
	 * Computed once per request: the Settings page and the Overview strip each read it twice
	 * (is_complete() then render_items()). The memo is cleared through flush() whenever a step
	 * input changes in the request: the input options, or a class created or deleted.
	 *
	 * A step may carry an `action`: what its unfinished row offers (StudentPageSetup::offer()),
	 * computed here so rendering the row runs no query.
	 *
	 * @return array<int, array{key:string, done:bool, label_html:string, url?:string, create_url?:string, action?:array{kind:string, page_id:int, title:string, edit_url:string}}>
	 */
	public static function steps(): array {
		$cached = wp_cache_get( self::STEPS_KEY, CacheService::NATIVE_GROUP, false, $found );
		if ( $found && is_array( $cached ) ) {
			return $cached;
		}

		// Registered with the first compute, the only moment a memo can exist. add_action() is
		// idempotent for the same callback, so repeating it is harmless.
		foreach ( self::INPUT_OPTIONS as $option ) {
			foreach ( [ 'add_option_', 'update_option_', 'delete_option_' ] as $prefix ) {
				add_action( $prefix . $option, [ self::class, 'flush' ], 10, 0 );
			}
		}

		$steps = [];

		if ( Native\NativeClassRepository::is_managed_here() ) {
			$steps[] = [
				'key'        => 'classes',
				'done'       => Native\NativeClassRepository::has_any(),
				/* translators: %s: URL to the Classes page */
				'label_html' => sprintf( __( '<strong><a href="%s">Add a class</a></strong> and enrol your students and trainers.', 'dantian-course-cadence' ), esc_url( admin_url( 'admin.php?page=dantian-course-cadence-classes&dhcc_action=add' ) ) ),
			];
		}

		// An LMS site starts with a course (L-11): a timeline attaches to one, and the first
		// unfinished step should say so rather than open at "pick a course".
		$lms = Providers\LmsProviderRegistry::active();
		if ( null !== $lms && 'native' !== $lms->get_id() ) {
			$course_url = $lms->get_courses_admin_url();
			$steps[]    = [
				'key'        => 'course',
				'done'       => ! empty( $lms->get_courses() ),
				'label_html' => sprintf( CourseHelper::labels()['create_course_step'], esc_url( $course_url ) ),
				'url'        => $course_url,
				'create_url' => $lms->get_create_course_url(),
			];
		}

		$steps[] = [
			'key'        => 'timeline',
			'done'       => self::timeline_exists(),
			'label_html' => sprintf( CourseHelper::labels()['empty_state_workspace'], esc_url( admin_url( 'admin.php?page=dantian-course-cadence-workspace' ) ) ),
		];

		// R-03: the "View online" link in every student email exists only once the guidance URL is
		// SAVED (GuidanceLink has no page-detection fallback), so a detected but unsaved page does
		// not count; a saved URL counts once it leads to a published page holding [dhcc_student].
		$student_page = [
			'key'        => 'student_page',
			'done'       => StudentPageSetup::is_ready(),
			/* translators: 1: the [dhcc_student] shortcode, 2: URL to the Student Guidance Page URL setting */
			'label_html' => sprintf( __( 'Publish a page containing the %1$s shortcode and save its address as the <strong><a href="%2$s">Student Guidance Page URL</a></strong>, so students’ emails can link to it (“View online”).', 'dantian-course-cadence' ), '<code>[dhcc_student]</code>', esc_url( admin_url( 'admin.php?page=dantian-course-cadence-settings&tab=email#dhcc_student_guidance_url' ) ) ),
		];
		if ( ! $student_page['done'] ) {
			// J4: the unfinished row offers to create the page (or use the one that exists).
			$student_page['action'] = StudentPageSetup::offer();
		}
		$steps[] = $student_page;

		// PRIV-M1: student emails carry a "Manage your email preferences" link only when a page
		// exists to link to — the configured URL, else a published page holding the shortcode.
		// Informational for the operator: it never gates sending.
		$steps[] = [
			'key'        => 'prefs_page',
			'done'       => '' !== EmailPrefsLink::url(),
			/* translators: 1: the [dhcc_email_prefs] shortcode, 2: URL to the Email Preferences Page URL setting */
			'label_html' => sprintf( __( 'Add a page containing the %1$s shortcode so students’ emails can link to their <strong><a href="%2$s">email preferences</a></strong>.', 'dantian-course-cadence' ), '<code>[dhcc_email_prefs]</code>', esc_url( admin_url( 'admin.php?page=dantian-course-cadence-settings&tab=email#dhcc_email_prefs_url' ) ) ),
		];

		// Not pre-written on activation. dhcc_schedule_saved is written by every Schedule
		// save; it is needed because saving the defaults writes no dhcc_email_day row
		// (update_option() skips a value equal to the registered default). The
		// dhcc_email_day row is still honoured for sites that saved a non-default
		// schedule before the marker existed.
		$steps[] = [
			'key'        => 'schedule',
			'done'       => false !== get_option( 'dhcc_schedule_saved', false ) || false !== get_option( 'dhcc_email_day', false ),
			/* translators: %s: URL to the Settings page */
			'label_html' => sprintf( __( 'Set your dispatch day and time in <strong><a href="%s">Settings</a></strong>.', 'dantian-course-cadence' ), esc_url( admin_url( 'admin.php?page=dantian-course-cadence-settings' ) ) ),
		];

		$steps[] = [
			'key'        => 'email',
			'done'       => false !== get_option( self::TEST_EMAIL_OPTION, false ),
			/* translators: %s: URL to the Test Emails tab of Email Delivery */
			'label_html' => sprintf( __( 'Send a test email from <strong><a href="%s">Email Delivery &rarr; Test Emails</a></strong> to confirm your site can send mail.', 'dantian-course-cadence' ), esc_url( admin_url( 'admin.php?page=dantian-course-cadence-emails&tab=test' ) ) ),
		];

		wp_cache_set( self::STEPS_KEY, $steps, CacheService::NATIVE_GROUP );

		return $steps;
	}

	/**
	 * Whether every step is done.
	 *
	 * @return bool
	 */
	public static function is_complete(): bool {
		foreach ( self::steps() as $step ) {
			if ( ! $step['done'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Render the steps as `<li data-dcc-setup-step>` items (no wrapping list).
	 *
	 * Done steps carry a check mark plus screen-reader text — never colour alone. An unfinished
	 * step with an action renders it inside its item (a plain form post: no JavaScript needed).
	 *
	 * @return void
	 */
	public static function render_items(): void {
		$allowed = [
			'a'      => [ 'href' => [] ],
			'code'   => [],
			'strong' => [],
		];
		foreach ( self::steps() as $step ) {
			printf(
				'<li data-dcc-setup-step="%s">%s%s',
				esc_attr( $step['key'] ),
				$step['done']
					? '<span aria-hidden="true">&#10003; </span><span class="screen-reader-text">' . esc_html__( 'Done:', 'dantian-course-cadence' ) . ' </span>'
					: '',
				wp_kses( $step['label_html'], $allowed )
			);
			if ( isset( $step['action'] ) ) {
				StudentPageSetup::render_action( $step['action'] );
			}
			echo '</li>';
		}
	}

	/**
	 * Whether at least one timeline of the active provider exists.
	 *
	 * Another provider's timelines (left from an LMS the site has moved off) are not setup
	 * progress under this one (PHP-22).
	 *
	 * @return bool
	 */
	private static function timeline_exists(): bool {
		global $wpdb;
		$table = DatabaseHelper::sanitize_table_name( DatabaseHelper::get_timelines_table() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table existence probe; not available via WP_Query.
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE provider = %s LIMIT 1', $table, TimelineRepository::scoped_provider_id() ) );
	}
}
