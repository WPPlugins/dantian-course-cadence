<?php
/**
 * Initializes core services and keeps plugin bootstrap logic grouped.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin.
 */
final class Plugin {
	/**
	 * Instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Get instance.
	 */
	public static function get_instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->register_hooks();
		}

		return self::$instance;
	}

	/**
	 * Initialize the class.
	 */
	private function __construct() {
		// Constructor intentionally private to enforce singleton.
	}

	/**
	 * Register hooks.
	 */
	private function register_hooks(): void {
		// First on plugins_loaded: the authorization caches must be non-persistent before
		// any provider or service reads them (PHP-10).
		add_action( 'plugins_loaded', [ CacheService::class, 'register_groups' ], 1 );
		add_action( 'plugins_loaded', [ $this, 'check_database_tables' ], 15 );
		add_action( 'plugins_loaded', [ $this, 'register_providers' ], 18 );
		add_action( 'plugins_loaded', [ $this, 'check_dependencies' ], 19 );
		add_action( 'plugins_loaded', [ $this, 'load_plugin' ], 20 );
	}

	/**
	 * Register LMS provider adapters with the registry.
	 * Runs at plugins_loaded priority 18 — before load_plugin (20) — so every
	 * service loaded by load_plugin can call
	 * LmsProviderRegistry::active() and get a resolved provider.
	 *
	 * NativeProvider is registered in Workstream N (Phase 1 step N1).
	 */
	public function register_providers(): void {
		$tutor = new Providers\TutorLmsProvider();
		$tutor->register_enrollment_hooks();
		Providers\LmsProviderRegistry::register( $tutor );

		$lifter = new Providers\LifterLmsProvider();
		$lifter->register_enrollment_hooks();
		Providers\LmsProviderRegistry::register( $lifter );

		Providers\LmsProviderRegistry::register( new Providers\NativeProvider() );
	}

	/**
	 * Check dependencies.
	 */
	public function check_dependencies(): void {
		$provider = Providers\LmsProviderRegistry::active();
		if ( null === $provider || ! $provider->is_available() ) {
			add_action( 'admin_notices', [ $this, 'missing_provider_notice' ] );
		}
	}

	/**
	 * Ensure the database schema is current, creating or upgrading it once.
	 *
	 * PERF-001: gated behind the autoloaded `dhcc_db_version` option, so the common
	 * case (schema current) short-circuits with no query on the hot path. Install
	 * and upgrade work runs only when the stored version is behind DHCC_DB_VERSION:
	 *   - option absent  → fresh/incomplete install (e.g. multisite network-activated
	 *     without per-site activation) → create every table.
	 *   - option older   → run the pending upgrade once.
	 *   - option equal or newer → current: nothing runs, so dbDelta never rewrites a
	 *     newer schema to this build's DDL.
	 * dbDelta and SharedClassSchema::maybe_install() are idempotent, so a redundant
	 * run is a no-op.
	 *
	 * PERF-17: the install/upgrade itself runs behind an atomic lock
	 * (Activation::install_or_upgrade()), so simultaneous first requests after an
	 * update cannot race the schema changes.
	 */
	public function check_database_tables(): void {
		$installed = get_option( 'dhcc_db_version' );
		if ( false !== $installed && (int) $installed >= DHCC_DB_VERSION ) {
			return;
		}

		require_once DHCC_PLUGIN_DIR . '/src/php/Activation.php';
		Activation::install_or_upgrade();
	}

	/**
	 * Missing provider notice.
	 */
	public function missing_provider_notice(): void {
		// Administrator-only information: a subscriber cannot act on a missing course source.
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p><strong>%s</strong> %s</p></div>',
			esc_html__( 'Dantian Course Cadence:', 'dantian-course-cadence' ),
			esc_html__( 'No course source is available. Course Cadence needs Tutor LMS, LifterLMS or its built-in Classes.', 'dantian-course-cadence' )
		);
	}

	/**
	 * Queue the schema-incompatible notice for administrators (admin_init).
	 *
	 * Gated on `manage_options` before is_schema_compatible() runs, so other users neither
	 * see the notice nor trigger the (24h-cached) schema check on their admin page loads.
	 */
	public function check_schema_compatibility(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! Native\SharedClassSchema::is_schema_compatible() ) {
			add_action( 'admin_notices', [ $this, 'schema_incompatible_notice' ] );
		}
	}

	/**
	 * Schema-incompatible notice.
	 */
	public function schema_incompatible_notice(): void {
		printf(
			'<div class="notice notice-error"><p><strong>%s</strong> %s</p></div>',
			esc_html__( 'Dantian Course Cadence:', 'dantian-course-cadence' ),
			esc_html__( 'The shared class schema (dthub_classes) appears incompatible. Class writes are paused to prevent data corruption. Please check that Dantian Training Hub and this plugin are both up to date.', 'dantian-course-cadence' )
		);
	}

	/**
	 * Load plugin.
	 */
	public function load_plugin(): void {
		// PERF-06: every request type (admin, REST, WP-CLI, imports) can create the HTML email
		// option rows, so the not-autoloaded default is registered before any early return.
		add_filter( 'wp_default_autoload_value', [ StoredNames::class, 'default_autoload' ], 10, 4 );

		$provider = Providers\LmsProviderRegistry::active();
		if ( null === $provider || ! $provider->is_available() ) {
			return;
		}

		// Determine request context for conditional loading.
		$is_admin = \is_admin();
		$is_ajax  = \wp_doing_ajax();
		$is_cron  = \wp_doing_cron();

		// Load helpers first (no dependencies, always needed).
		require_once DHCC_PLUGIN_DIR . '/src/php/helpers/DatabaseHelper.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CourseHelper.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CourseRef.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/helpers/PlaceholderHelper.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/helpers/DateHelper.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/helpers/Logger.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/native/SharedClassSchema.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/native/NativeClassRepository.php';

		// Shared class tables are created once at activation/upgrade
		// (Init::check_database_tables()), not on every request. Run drift
		// detection on admin screens (24h-cached). Not on admin-ajax (PERF-28a): an AJAX
		// response never prints the notice, and class writes check compatibility themselves.
		if ( $is_admin && ! $is_ajax ) {
			add_action( 'admin_init', [ $this, 'check_schema_compatibility' ] );
		}

		// First-activation cue + "Get started" plugin-row link. Registered unconditionally
		// (four inert hook registrations); every callback self-gates on capability/screen.
		require_once DHCC_PLUGIN_DIR . '/src/php/services/WelcomeNotice.php';
		( new WelcomeNotice() )->register();

		// Session-linked prompts (D-17): the admin-only link capability, for REST and admin alike.
		require_once DHCC_PLUGIN_DIR . '/src/php/services/SessionLinkService.php';
		SessionLinkService::register();
		// S2 (D-02′): re-check linked prompts when Training Hub signals a session change.
		require_once DHCC_PLUGIN_DIR . '/src/php/services/SessionDriftService.php';
		SessionDriftService::register();

		// PERFORMANCE: CacheService is core - always load first.
		require_once DHCC_PLUGIN_DIR . '/src/php/services/CacheService.php';

		// PERFORMANCE: Core services always needed.
		require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptService.php';
		// A new enrolment drops its memoised enrolment date first, so no listener reads a stale "not enrolled".
		add_action( 'dantian_course_cadence_enrollment_created', [ TimelineService::class, 'forget_enrollment_date' ], 1, 2 );

		// ALWAYS LOADED: enrolment-event listener. Enrolment events originate in
		// EVERY context, not just the frontend: the native Classes admin page adds
		// members from a plain admin POST (NativeClassesAdminPage — is_admin, not
		// AJAX), Tutor Pro's "Enroll a student" and bulk-approve run as wp_ajax_*,
		// the native React UI goes through REST, and self-enrolment is frontend.
		// This block previously sat inside the frontend-only conditional below, so
		// `dantian_course_cadence_enrollment_created` fired on the Classes admin
		// page with NO listener registered — the catch-up email was silently never
		// scheduled for admin-page member adds (2026-07-23 incident, with the
		// Tutor-side half fixed in TutorLmsProvider::register_enrollment_hooks()).
		// Constructor cost is three service objects with no queries — safe to load
		// unconditionally. The cron consumer stays registered here too (cron runs
		// with is_admin false, but a single registration point cannot drift).
		require_once DHCC_PLUGIN_DIR . '/src/php/services/EnrollmentService.php';
		$enrollment_service = new EnrollmentService();
		$enrollment_service->register_hooks();
		add_action( EnrollmentService::QUEUE_DRAIN_HOOK, [ $enrollment_service, 'drain_catchup_queue' ], 10, 0 );

		// PERF-16: the queued pending catch-up send. Cron consumers, so registered on every
		// request; the job service is built only when an event fires.
		require_once DHCC_PLUGIN_DIR . '/src/php/services/PendingCatchupJobService.php';
		add_action(
			PendingCatchupJobService::CHUNK_HOOK,
			static function ( $job_id ) use ( $enrollment_service ): void {
				( new PendingCatchupJobService( $enrollment_service ) )->handle_chunk( (string) $job_id );
			},
			10,
			1
		);
		add_action(
			PendingCatchupJobService::CLEANUP_HOOK,
			static function ( $job_id ): void {
				PendingCatchupJobService::cleanup( (string) $job_id );
			},
			10,
			1
		);

		// Keep the cached pending-catch-up totals (Overview panel + menu badge)
		// honest: drop the transient after anything that changes who is behind.
		// Static callback — no service instantiation on requests that never fire
		// these actions. Priority 99 on the dispatch cron so the invalidation
		// runs AFTER the dispatch handler has recorded its sends.
		require_once DHCC_PLUGIN_DIR . '/src/php/services/PendingCatchupService.php';
		$invalidate_pending_totals = [ PendingCatchupService::class, 'invalidate_totals_cache' ];
		add_action( 'dantian_course_cadence_pending_catchup_sent', $invalidate_pending_totals, 10, 0 );
		add_action( 'dantian_course_cadence_catchup_email_sent', $invalidate_pending_totals, 10, 0 );
		add_action( 'dantian_course_cadence_enrollment_created', $invalidate_pending_totals, 20, 0 );
		add_action( 'dantian_course_cadence_weekly_guidance_dispatch', $invalidate_pending_totals, 99, 0 );
		// R42: the admin menu's stored badge counts go with the pending-edit count transient,
		// whichever repository, privacy or cascade path deletes it.
		add_action( 'delete_transient_' . PromptEditRepository::PENDING_COUNT_TRANSIENT, [ PendingCatchupService::class, 'forget_badge_counts' ], 10, 0 );
		// The same invalidation also drops the cached per-course summaries (PERF-04, R10), so
		// the other inputs of who is behind invalidate too: a LifterLMS unenrolment (the
		// actions LifterLmsProvider already listens to), a deleted user, and an email opt-out
		// (EmailPrefsAjaxHandler::set_optout_course_ids() writes it through the user-option
		// API, per site, so the key is matched by its suffix).
		add_action( 'llms_user_removed_from_course', $invalidate_pending_totals, 10, 0 );
		add_action( 'llms_user_removed_from_membership', $invalidate_pending_totals, 10, 0 );
		add_action( 'llms_user_enrollment_deleted', $invalidate_pending_totals, 10, 0 );
		add_action( 'deleted_user', $invalidate_pending_totals, 10, 0 );
		$invalidate_on_optout = static function ( $meta_ids, $user_id, $meta_key ): void {
			if ( str_ends_with( (string) $meta_key, 'email_prefs_optout' ) ) {
				PendingCatchupService::invalidate_totals_cache();
			}
		};
		add_action( 'added_user_meta', $invalidate_on_optout, 10, 3 );
		add_action( 'updated_user_meta', $invalidate_on_optout, 10, 3 );
		add_action( 'deleted_user_meta', $invalidate_on_optout, 10, 3 );

		// CONDITIONAL LOADING: Frontend-only services.
		if ( ! $is_admin || $is_ajax ) {
			require_once DHCC_PLUGIN_DIR . '/src/php/services/ShortcodeService.php';
			$shortcode_service = new ShortcodeService();
			$shortcode_service->register_shortcodes();
			add_action( 'wp_enqueue_scripts', [ $shortcode_service, 'register_assets' ] );
		}

		// CONDITIONAL LOADING: Admin-only services.
		if ( $is_admin && ! $is_ajax ) {
			require_once DHCC_PLUGIN_DIR . '/src/php/services/AdminService.php';
			require_once DHCC_PLUGIN_DIR . '/src/php/services/SettingsService.php';
			require_once DHCC_PLUGIN_DIR . '/src/php/services/AuditService.php';
			require_once DHCC_PLUGIN_DIR . '/src/php/services/PendingSuggestionsPage.php';
			require_once DHCC_PLUGIN_DIR . '/src/php/services/AdminPrintView.php';
			require_once DHCC_PLUGIN_DIR . '/src/php/services/StudentPageSetup.php';
			require_once DHCC_PLUGIN_DIR . '/src/php/helpers/SiteHealthIntegration.php';
			require_once DHCC_PLUGIN_DIR . '/src/php/services/AuditLogPage.php';
			require_once DHCC_PLUGIN_DIR . '/src/php/services/EmailDashboardPage.php';
			require_once DHCC_PLUGIN_DIR . '/src/php/services/CrossCourseDashboard.php';
			require_once DHCC_PLUGIN_DIR . '/src/php/services/WeeklyOverviewPage.php';
			require_once DHCC_PLUGIN_DIR . '/src/php/native/NativeClassesAdminPage.php';

			// CrossCourseDashboard (Overview) is the top-level landing page (W4):
			// AdminService renders it at the top-level slug and gives the React
			// workspace its own "Timelines & Prompts" submenu.
			$cross_course = new CrossCourseDashboard();
			( new AdminService( $cross_course ) )->register();
			( new Native\NativeClassesAdminPage() )->register();

			$settings_service = new SettingsService();
			$settings_service->register_settings_page();

			$audit_service = new AuditService();

			( new PendingSuggestionsPage() )->register();
			// S1-14: standalone print view of the admin reports (admin-post, logged-in only).
			( new AdminPrintView() )->register();
			// R-03: the setup checklist's "Create student page" action (admin-post, logged-in only).
			// The publish listener is registered on every request, below.
			( new StudentPageSetup() )->register();
			// Audit Log folds into Settings → System (W4) — no longer its own
			// submenu; the AuditLogPage class is loaded above and rendered by the
			// settings template's System tab.
			( new EmailDashboardPage() )->register();
			$cross_course->register();
			// Weekly Overview folds into Overview as the "Next dispatch" tab (W4) —
			// no longer its own submenu; CrossCourseDashboard renders + enqueues it.
			( new SiteHealthIntegration() )->register();
		}

		// REST routes: always register via rest_api_init so they are available on.
		// actual REST requests. $is_rest cannot be used here because REST_REQUEST is.
		// not defined at plugins_loaded time — it is set later by WP_REST_Server.
		// The controller file and its service dependencies are only require_once'd when.
		// rest_api_init fires (i.e. on real REST requests), keeping frontend/admin/cron.
		// page loads clean.
		add_action(
			'rest_api_init',
			function () {
				require_once DHCC_PLUGIN_DIR . '/src/php/rest/RestController.php';
				( new RestController() )->register_routes();

				// Native Classes REST routes — only when Native is active provider and TH absent.
				require_once DHCC_PLUGIN_DIR . '/src/php/native/NativeClassesAdminPage.php';
				require_once DHCC_PLUGIN_DIR . '/src/php/native/NativeClassesRestController.php';
				( new Native\NativeClassesRestController() )->register_routes();

				// Pending catch-up review routes (FR-MODEL-002 / W2b).
				require_once DHCC_PLUGIN_DIR . '/src/php/rest/PendingCatchupRestController.php';
				( new PendingCatchupRestController() )->register_routes();
			},
			10
		);

		// Edit notification emails: registered on every request. The edit actions also fire from
		// REST, cron and WP-CLI, and $is_rest is false at plugins_loaded (REST_REQUEST is defined
		// later), so a request-type gate would leave those approvals unheard. register_hooks()
		// only adds three listeners; the service does its work when an action fires.
		require_once DHCC_PLUGIN_DIR . '/src/php/services/NotificationService.php';
		( new NotificationService() )->register_hooks();

		// R11: swap the draft's ?page_id= guidance URL for the pretty permalink on publish. Registered
		// on every request: the block editor publishes over REST, where is_admin() is false.
		require_once DHCC_PLUGIN_DIR . '/src/php/services/StudentPageSetup.php';
		( new StudentPageSetup() )->register_publish_listener();

		// CONDITIONAL LOADING: AJAX handlers.
		if ( $is_ajax ) {
			$this->register_ajax_handlers();
		}

		// Privacy API: exporters, erasers, policy content, and cleanup cron.
		// Registered on all request types so WP's privacy tools and the cleanup cron hook.
		// are available regardless of whether the current request is admin or front-end.
		require_once DHCC_PLUGIN_DIR . '/src/php/services/PrivacyService.php';
		( new PrivacyService() )->register_hooks();

		// B1: WeeklyDigestProvider — registers the student_weekly_sections filter.
		// so Training Hub (or any external consumer) can query TLG weekly content.
		// Registered on all request types so REST calls from TH during digest assembly work.
		require_once DHCC_PLUGIN_DIR . '/src/php/services/WeeklyDigestProvider.php';
		( new WeeklyDigestProvider() )->register_hooks();

		// RJ-18a: the schedule re-anchor follows the option write, so it is registered on every
		// request type (WP-CLI, REST, import, admin-ajax), not only on the settings screen.
		require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CronScheduler.php';
		CronScheduler::register_option_listeners();

		// CONDITIONAL LOADING: Cron services.
		// NOTE: CronService registers the weekly dispatch handler and the cron self-heal.
		if ( $is_cron || $is_admin || $is_ajax ) {
			require_once DHCC_PLUGIN_DIR . '/src/php/services/CronService.php';
			$cron = new CronService();
			$cron->register_hooks();

			// D7: Retry failed emails on cron.
			require_once DHCC_PLUGIN_DIR . '/src/php/services/EmailRetryService.php';
			$retry = new EmailRetryService();
			$retry->register_hooks();

			// Admin cadence alerts (pre-dispatch preview + late-dispatch watchdog) — same
			// gate and recipient as the digest; registers its two cron callbacks here. Every
			// recurring event, including these, is re-ensured on init by
			// Activation::ensure_cron_events() via CronService (TOOLKIT-PATTERNS 2026-07-27).
			require_once DHCC_PLUGIN_DIR . '/src/php/services/DispatchAlertService.php';
			( new DispatchAlertService() )->register_hooks();
		}

		// CONDITIONAL LOADING: Test email sender (admin only).
		if ( $is_admin ) {
			require_once DHCC_PLUGIN_DIR . '/src/php/helpers/TestEmailSender.php';
			$test_email_sender = new TestEmailSender();
			$test_email_sender->register_ajax_handler();
		}
	}

	/**
	 * Register AJAX handlers for specific AJAX requests
	 * PERFORMANCE: Only load when doing AJAX
	 */
	private function register_ajax_handlers(): void {
		require_once DHCC_PLUGIN_DIR . '/src/php/ajax/TrainerEditAjaxHandler.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/ajax/ViewModeAjaxHandler.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/ajax/CourseStudentsAjaxHandler.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/ajax/EmailPrefsAjaxHandler.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/ajax/SearchAjaxHandler.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/ajax/ManualCatchupAjaxHandler.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/ajax/DispatchAjaxHandler.php';

		$trainer_edit_handler = new TrainerEditAjaxHandler();
		$trainer_edit_handler->register_hooks();

		$view_mode_handler = new ViewModeAjaxHandler();
		$view_mode_handler->register_hooks();

		$course_students_handler = new CourseStudentsAjaxHandler();
		$course_students_handler->register_hooks();

		$email_prefs_handler = new EmailPrefsAjaxHandler();
		$email_prefs_handler->register_hooks();

		$search_handler = new SearchAjaxHandler();
		$search_handler->register_hooks();

		$manual_catchup_handler = new ManualCatchupAjaxHandler();
		$manual_catchup_handler->register_hooks();

		$dispatch_handler = new DispatchAjaxHandler();
		$dispatch_handler->register_hooks();

		// Test-email AJAX handlers (admin only).
		if ( \is_admin() ) {
			require_once DHCC_PLUGIN_DIR . '/src/php/ajax/TestEmailAjaxService.php';
			( new TestEmailAjaxService() )->register_hooks();
		}
	}
}
