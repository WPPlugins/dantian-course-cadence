<?php
/**
 * Settings and test page for plugin configuration.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/EmailService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/AdminPageHelpers.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CronScheduler.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/DispatchAlertService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/SessionAllocation.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/traits/SettingsFieldRenderTrait.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/traits/SettingsSanitizationTrait.php';

/**
 * Settings service.
 */
final class SettingsService {

	use SettingsFieldRenderTrait;
	use SettingsSanitizationTrait;

	/**
	 * The default email subject — the single source for the registered option default, the
	 * Settings field and EmailService::build_subject() (absent/blank saved subject).
	 *
	 * @return string Subject containing the {course_name} placeholder.
	 */
	public static function default_email_subject(): string {
		/* translators: {course_name} is a template placeholder replaced with the actual course name when sending emails. */
		return __( 'Your Weekly Guidance for {course_name}', 'dantian-course-cadence' );
	}

	/**
	 * Register settings page.
	 */
	public function register_settings_page(): void {
		add_action( 'admin_menu', [ $this, 'add_settings_submenu' ], 30 );
		add_action( 'admin_init', [ $this, 'register_settings' ] );
		add_action( 'admin_init', [ $this, 'redirect_legacy_testing_tab' ] );
	}

	/**
	 * Send the legacy Settings → Testing link to Email Delivery → Test Emails.
	 *
	 * The test tools moved to the Email Delivery screen (W5). A template cannot redirect (output has
	 * already started), so the legacy `tab=testing` request is answered here, on admin_init.
	 */
	public function redirect_legacy_testing_tab(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view redirect; no state change.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 'dantian-course-cadence-settings' !== $page || 'testing' !== $tab ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=dantian-course-cadence-emails&tab=test' ) );
		exit;
	}

	/**
	 * Add settings submenu.
	 */
	public function add_settings_submenu(): void {
		add_submenu_page(
			'dantian-course-cadence',
			__( 'Settings', 'dantian-course-cadence' ),
			__( 'Settings', 'dantian-course-cadence' ),
			'manage_options',
			'dantian-course-cadence-settings',
			[ $this, 'render_settings_page' ]
		);
	}

	/**
	 * Register settings.
	 */
	public function register_settings(): void {
		// R2-1: every option registers into the option GROUP matching its tab's
		// settings page (dhcc_settings_schedule|email|workflow|system), and each
		// tab's form posts settings_fields() for ITS group only. A single shared
		// group made options.php null every option absent from the submitted
		// form, so saving any tab silently reset all other tabs to defaults.
		// Not autoloaded: the HTML email template can be several KB and is only needed during
		// dispatch and settings render. register_setting() has no autoload argument; see
		// StoredNames::NON_AUTOLOADED_OPTIONS and its `wp_default_autoload_value` filter.
		register_setting(
			'dhcc_settings_email',
			'dhcc_email_template',
			[
				'type'              => 'string',
				'sanitize_callback' => [ $this, 'sanitize_email_template' ],
				// '' on purpose: an empty template means the built-in layout and the form
				// renders the editor empty. A non-empty registered default made core's
				// update_option() (which reads get_option() with that default) see an
				// untouched '' post as a change and write an empty row.
				'default'           => '',
			]
		);

		register_setting(
			'dhcc_settings_email',
			'dhcc_email_subject',
			[
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => self::default_email_subject(),
			]
		);

		// Not autoloaded (HTML intro, dispatch and settings render only): see
		// StoredNames::NON_AUTOLOADED_OPTIONS and its `wp_default_autoload_value` filter.
		register_setting(
			'dhcc_settings_email',
			'dhcc_email_intro',
			[
				'type'              => 'string',
				'sanitize_callback' => 'wp_kses_post',
				'default'           => __( 'Here is your guidance for this week.', 'dantian-course-cadence' ),
			]
		);

		// Not autoloaded (multi-course intro HTML): StoredNames::NON_AUTOLOADED_OPTIONS.
		register_setting(
			'dhcc_settings_email',
			'dhcc_email_intro_multi',
			[
				'type'              => 'string',
				'sanitize_callback' => 'wp_kses_post',
				'default'           => CourseHelper::labels()['digest_intro'],
			]
		);

		// Not autoloaded (footer HTML, dispatch only): StoredNames::NON_AUTOLOADED_OPTIONS.
		register_setting(
			'dhcc_settings_email',
			'dhcc_email_footer',
			[
				'type'              => 'string',
				'sanitize_callback' => 'wp_kses_post',
				'default'           => '',
			]
		);

		// UXR-05: consolidation shapes how many emails a multi-course student
		// receives — a delivery-format choice, not a timing one — so it lives on
		// the Emails tab (group Delivery) alongside the other email-shaping
		// options, not on Schedule. Option name unchanged; only the tab moved.
		register_setting(
			'dhcc_settings_email',
			'dhcc_email_consolidate',
			[
				'type'              => 'string',
				'sanitize_callback' => [ $this, 'sanitize_email_consolidate' ],
				'default'           => 'consolidated',
			]
		);

		// Session-linked trainer guidance (D-03, D-17): registered only while Training Hub publishes
		// the session allocation. Registering it without its field would let every Emails-tab save
		// post no value for it and reset a chosen mode to the default (the R2-1 rule above).
		if ( SessionAllocation::is_available() ) {
			register_setting(
				'dhcc_settings_email',
				SessionAllocation::OPTION_MODE,
				[
					'type'              => 'string',
					'sanitize_callback' => [ SessionAllocation::class, 'sanitize_mode' ],
					'default'           => SessionAllocation::DEFAULT_MODE,
				]
			);
		}

		register_setting(
			'dhcc_settings_schedule',
			'dhcc_email_day',
			[
				'type'              => 'string',
				// Validate against the weekday whitelist so an empty/invalid value
				// can never persist (it would break the cron + Weekly Overview).
				'sanitize_callback' => [ CronScheduler::class, 'sanitize_day' ],
				'default'           => 'monday',
			]
		);

		register_setting(
			'dhcc_settings_schedule',
			'dhcc_email_time',
			[
				'type'              => 'string',
				'sanitize_callback' => [ $this, 'sanitize_email_time' ],
				'default'           => '09:00',
			]
		);

		// Explicit "the Schedule tab was saved" marker. Saving the documented defaults
		// (Monday 09:00) writes no dhcc_email_day/dhcc_email_time row — update_option()
		// skips a value equal to the registered default — so a save cannot be inferred
		// from those rows. No registered default: an absent row must read false.
		register_setting(
			'dhcc_settings_schedule',
			'dhcc_schedule_saved',
			[
				'type'              => 'string',
				'sanitize_callback' => static fn() => '1',
			]
		);

		register_setting(
			'dhcc_settings_workflow',
			'dhcc_edit_approval',
			[
				'type'              => 'string',
				'sanitize_callback' => [ $this, 'sanitize_edit_approval' ],
				'default'           => 'require_approval',
			]
		);

		register_setting(
			'dhcc_settings_workflow',
			'dhcc_notification_enabled',
			[
				'type'              => 'string',
				'sanitize_callback' => [ $this, 'sanitize_yes_no' ],
				'default'           => 'yes',
			]
		);

		// Front-end dark mode (T0019, D0038): opt-in, default OFF on new installs AND
		// upgrades — an option that was never saved reads the 'no' default, so no
		// existing site changes until an administrator enables it.
		register_setting(
			'dhcc_settings_appearance',
			'dhcc_dark_mode',
			[
				'type'              => 'string',
				'sanitize_callback' => [ $this, 'sanitize_yes_no' ],
				'default'           => 'no',
			]
		);

		register_setting(
			'dhcc_settings_workflow',
			'dhcc_notification_recipients',
			[
				'type'              => 'string',
				'sanitize_callback' => [ $this, 'sanitize_notification_recipients' ],
				'default'           => 'both',
			]
		);

		// R-12: Workflow group, with the field. options.php writes every option of the posted group
		// and saves one missing from the post as null, so the option must save with the form that
		// renders its field, or the other tab's save empties the stored domains.
		register_setting(
			'dhcc_settings_workflow',
			'dhcc_allowed_attachment_domains',
			[
				'type'              => 'array',
				'sanitize_callback' => [ $this, 'sanitize_allowed_attachment_domains' ],
				'default'           => [],
			]
		);

		register_setting(
			'dhcc_settings_email',
			'dhcc_student_guidance_url',
			[
				'type'              => 'string',
				'sanitize_callback' => 'esc_url_raw',
				'default'           => '',
			]
		);

		register_setting(
			'dhcc_settings_email',
			'dhcc_trainer_edit_url',
			[
				'type'              => 'string',
				'sanitize_callback' => 'esc_url_raw',
				'default'           => '',
			]
		);

		register_setting(
			'dhcc_settings_email',
			'dhcc_unsubscribe_enabled',
			[
				'type'              => 'string',
				'sanitize_callback' => [ $this, 'sanitize_unsubscribe_enabled' ],
				'default'           => 'yes',
			]
		);

		register_setting(
			'dhcc_settings_email',
			'dhcc_email_prefs_url',
			[
				'type'              => 'string',
				'sanitize_callback' => 'esc_url_raw',
				'default'           => '',
			]
		);

		// Not autoloaded (shown only on the student email preferences page):
		// StoredNames::NON_AUTOLOADED_OPTIONS.
		register_setting(
			'dhcc_settings_email',
			'dhcc_email_prefs_warning',
			[
				'type'              => 'string',
				'sanitize_callback' => 'wp_kses_post',
				'default'           => EmailPrefsShortcodeRenderer::default_notice(),
			]
		);

		// E1: Admin trainer digest email settings.
		register_setting(
			'dhcc_settings_email',
			'dhcc_admin_digest_enabled',
			[
				'type'              => 'string',
				'sanitize_callback' => [ $this, 'sanitize_yes_no' ],
				'default'           => 'no',
			]
		);

		register_setting(
			'dhcc_settings_email',
			'dhcc_admin_digest_email',
			[
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_email',
				'default'           => '',
			]
		);

		// Cadence alerts: how many days before each dispatch the preview email goes out (0 = off).
		register_setting(
			'dhcc_settings_email',
			'dhcc_alert_preview_lead_days',
			[
				'type'              => 'integer',
				'sanitize_callback' => [ DispatchAlertService::class, 'sanitize_lead_days' ],
				'default'           => DispatchAlertService::DEFAULT_PREVIEW_LEAD_DAYS,
			]
		);

		register_setting(
			'dhcc_settings_system',
			'dhcc_log_retain_days',
			[
				'type'              => 'integer',
				'sanitize_callback' => [ $this, 'sanitize_retain_days' ],
				'default'           => 365,
			]
		);

		register_setting(
			'dhcc_settings_system',
			'dhcc_remove_data_on_uninstall',
			[
				'type'              => 'string',
				'sanitize_callback' => static fn( $v ) => '1' === (string) $v ? '1' : '0',
				'default'           => '0',
			]
		);

		// ── Tab: Schedule ─────────────────────────────────────────────────────
		add_settings_section(
			'dhcc_schedule_settings',
			__( 'Email Schedule Settings', 'dantian-course-cadence' ),
			[ $this, 'render_schedule_settings_section' ],
			'dhcc_settings_schedule'
		);

		add_settings_field(
			'dhcc_email_day',
			__( 'Day of Week', 'dantian-course-cadence' ),
			[ $this, 'render_day_field' ],
			'dhcc_settings_schedule',
			'dhcc_schedule_settings',
			[ 'label_for' => 'dhcc_email_day' ]
		);

		add_settings_field(
			'dhcc_email_time',
			__( 'Time of Day', 'dantian-course-cadence' ),
			[ $this, 'render_time_field' ],
			'dhcc_settings_schedule',
			'dhcc_schedule_settings',
			[ 'label_for' => 'dhcc_email_time' ]
		);

		// ── Tab: Emails — collapsible sections, all on one page group so a
		// single Save round-trips every email option (W5 / FR-UX-005). The
		// template renders each section as a <details> via do_settings_fields().

		// Group 0 — Delivery (open by default). Leads the tab with the
		// highest-level "how are emails delivered" choice (UXR-05).
		add_settings_section(
			'dhcc_email_delivery_section',
			__( 'Delivery', 'dantian-course-cadence' ),
			[ $this, 'render_email_delivery_section' ],
			'dhcc_settings_email'
		);
		add_settings_field(
			'dhcc_email_consolidate',
			__( 'Email Consolidation', 'dantian-course-cadence' ),
			[ $this, 'render_consolidation_field' ],
			'dhcc_settings_email',
			'dhcc_email_delivery_section'
		);
		if ( SessionAllocation::is_available() ) {
			add_settings_field(
				SessionAllocation::OPTION_MODE,
				__( 'Trainer Guidance and Sessions', 'dantian-course-cadence' ),
				[ $this, 'render_trainer_session_mode_field' ],
				'dhcc_settings_email',
				'dhcc_email_delivery_section'
			);
		}

		// Group 1 — Content & template.
		add_settings_section(
			'dhcc_email_content_section',
			__( 'Content & template', 'dantian-course-cadence' ),
			[ $this, 'render_email_settings_section' ],
			'dhcc_settings_email'
		);
		add_settings_field( 'dhcc_email_subject', __( 'Email Subject', 'dantian-course-cadence' ), [ $this, 'render_subject_field' ], 'dhcc_settings_email', 'dhcc_email_content_section', [ 'label_for' => 'dhcc_email_subject' ] );
		add_settings_field( 'dhcc_email_intro', __( 'Single-Enrolment Intro Line', 'dantian-course-cadence' ), [ $this, 'render_intro_field' ], 'dhcc_settings_email', 'dhcc_email_content_section', [ 'label_for' => 'dhcc_email_intro' ] );
		add_settings_field( 'dhcc_email_intro_multi', __( 'Multi-Enrolment Intro Line', 'dantian-course-cadence' ), [ $this, 'render_intro_multi_field' ], 'dhcc_settings_email', 'dhcc_email_content_section', [ 'label_for' => 'dhcc_email_intro_multi' ] );
		add_settings_field( 'dhcc_email_template', __( 'Email Template', 'dantian-course-cadence' ), [ $this, 'render_template_field' ], 'dhcc_settings_email', 'dhcc_email_content_section', [ 'label_for' => 'dhcc_email_template' ] );
		add_settings_field( 'dhcc_email_footer', __( 'Email Footer', 'dantian-course-cadence' ), [ $this, 'render_footer_field' ], 'dhcc_settings_email', 'dhcc_email_content_section', [ 'label_for' => 'dhcc_email_footer' ] );

		// Group 2 — Pages & links: the three page URLs (student guidance, trainer editor, email
		// preferences) plus the preferences link toggle and warning text. K1 (2026-11-10): the old
		// title named student preferences, but two of the three URLs are not that.
		add_settings_section(
			'dhcc_email_prefs_section',
			__( 'Pages & links', 'dantian-course-cadence' ),
			[ $this, 'render_email_prefs_section' ],
			'dhcc_settings_email'
		);
		add_settings_field( 'dhcc_student_guidance_url', __( 'Student Guidance Page URL', 'dantian-course-cadence' ), [ $this, 'render_guidance_url_field' ], 'dhcc_settings_email', 'dhcc_email_prefs_section', [ 'label_for' => 'dhcc_student_guidance_url' ] );
		add_settings_field( 'dhcc_trainer_edit_url', __( 'Trainer Editor Page URL', 'dantian-course-cadence' ), [ $this, 'render_trainer_edit_url_field' ], 'dhcc_settings_email', 'dhcc_email_prefs_section', [ 'label_for' => 'dhcc_trainer_edit_url' ] );
		add_settings_field( 'dhcc_unsubscribe_enabled', __( 'Email Preferences Link', 'dantian-course-cadence' ), [ $this, 'render_unsubscribe_enabled_field' ], 'dhcc_settings_email', 'dhcc_email_prefs_section', [ 'label_for' => 'dhcc_unsubscribe_enabled' ] );
		add_settings_field( 'dhcc_email_prefs_url', __( 'Email Preferences Page URL', 'dantian-course-cadence' ), [ $this, 'render_email_prefs_url_field' ], 'dhcc_settings_email', 'dhcc_email_prefs_section', [ 'label_for' => 'dhcc_email_prefs_url' ] );
		add_settings_field( 'dhcc_email_prefs_warning', __( 'Preferences Warning Text', 'dantian-course-cadence' ), [ $this, 'render_email_prefs_warning_field' ], 'dhcc_settings_email', 'dhcc_email_prefs_section', [ 'label_for' => 'dhcc_email_prefs_warning' ] );

		// Group 3 — Admin digest (folded in from the old standalone Digest tab).
		add_settings_section(
			'dhcc_email_digest_section',
			__( 'Admin digest & alerts', 'dantian-course-cadence' ),
			[ $this, 'render_admin_digest_section' ],
			'dhcc_settings_email'
		);
		add_settings_field( 'dhcc_admin_digest_enabled', __( 'Send weekly admin digest', 'dantian-course-cadence' ), [ $this, 'render_admin_digest_enabled_field' ], 'dhcc_settings_email', 'dhcc_email_digest_section', [ 'label_for' => 'dhcc_admin_digest_enabled' ] );
		add_settings_field( 'dhcc_admin_digest_email', __( 'Digest Recipient Email', 'dantian-course-cadence' ), [ $this, 'render_admin_digest_email_field' ], 'dhcc_settings_email', 'dhcc_email_digest_section', [ 'label_for' => 'dhcc_admin_digest_email' ] );
		add_settings_field( 'dhcc_alert_preview_lead_days', __( 'Preview Days Before Dispatch', 'dantian-course-cadence' ), [ $this, 'render_alert_preview_lead_days_field' ], 'dhcc_settings_email', 'dhcc_email_digest_section', [ 'label_for' => 'dhcc_alert_preview_lead_days' ] );

		// ── Tab: Workflow ──────────────────────────────────────────────────────
		add_settings_section(
			'dhcc_workflow_settings',
			__( 'Edit Approval Workflow', 'dantian-course-cadence' ),
			[ $this, 'render_workflow_settings_section' ],
			'dhcc_settings_workflow'
		);

		add_settings_field(
			'dhcc_edit_approval',
			__( 'Trainer Edit Suggestions', 'dantian-course-cadence' ),
			[ $this, 'render_approval_field' ],
			'dhcc_settings_workflow',
			'dhcc_workflow_settings'
		);

		add_settings_field(
			'dhcc_notification_enabled',
			__( 'Edit Notifications', 'dantian-course-cadence' ),
			[ $this, 'render_notification_enabled_field' ],
			'dhcc_settings_workflow',
			'dhcc_workflow_settings',
			[ 'label_for' => 'dhcc_notification_enabled' ]
		);

		add_settings_field(
			'dhcc_notification_recipients',
			__( 'Notification Recipients', 'dantian-course-cadence' ),
			[ $this, 'render_notification_recipients_field' ],
			'dhcc_settings_workflow',
			'dhcc_workflow_settings',
			[ 'label_for' => 'dhcc_notification_recipients' ]
		);

		// Guidance-page attachment links (M-7, R-12): an authoring rule — what prompt links may point
		// to, enforced when a prompt is saved. Emails never carry prompt attachments.
		add_settings_section(
			'dhcc_workflow_attachments_section',
			__( 'Guidance-page attachment links', 'dantian-course-cadence' ),
			[ $this, 'render_attachment_links_section' ],
			'dhcc_settings_workflow'
		);
		add_settings_field( 'dhcc_allowed_attachment_domains', __( 'Allowed Attachment Domains', 'dantian-course-cadence' ), [ $this, 'render_allowed_domains_field' ], 'dhcc_settings_workflow', 'dhcc_workflow_attachments_section', [ 'label_for' => 'dhcc_allowed_attachment_domains' ] );

		// ── Tab: Appearance ────────────────────────────────────────────────────
		add_settings_section(
			'dhcc_appearance_settings',
			__( 'Member Pages', 'dantian-course-cadence' ),
			[ $this, 'render_appearance_settings_section' ],
			'dhcc_settings_appearance'
		);

		add_settings_field(
			'dhcc_dark_mode',
			__( 'Dark Mode', 'dantian-course-cadence' ),
			[ $this, 'render_dark_mode_field' ],
			'dhcc_settings_appearance',
			'dhcc_appearance_settings',
			[ 'label_for' => 'dhcc_dark_mode' ]
		);

		// ── Tab: System ────────────────────────────────────────────────────────
		add_settings_section(
			'dhcc_data_retention_settings',
			__( 'Data Retention', 'dantian-course-cadence' ),
			[ $this, 'render_data_retention_section' ],
			'dhcc_settings_system'
		);

		add_settings_field(
			'dhcc_log_retain_days',
			__( 'Log Retention Period', 'dantian-course-cadence' ),
			[ $this, 'render_log_retain_days_field' ],
			'dhcc_settings_system',
			'dhcc_data_retention_settings',
			[ 'label_for' => 'dhcc_log_retain_days' ]
		);

		add_settings_field(
			'dhcc_remove_data_on_uninstall',
			__( 'Remove All Data on Uninstall', 'dantian-course-cadence' ),
			[ $this, 'render_remove_data_on_uninstall_field' ],
			'dhcc_settings_system',
			'dhcc_data_retention_settings',
			[ 'label_for' => 'dhcc_remove_data_on_uninstall' ]
		);
	}

	/**
	 * Sanitize the "Manage email preferences" link toggle.
	 *
	 * Canonical yes/no only — an unchecked checkbox submits no POST value at all,
	 * which the Settings API otherwise persists as '' (UXR-07). Force any non-'yes'
	 * input (including the hidden-field fallback 'no' and an absent value) to the
	 * explicit string 'no' so the option never holds a third, ambiguous state.
	 *
	 * @param mixed $value Raw value from the settings form.
	 */
	public function sanitize_unsubscribe_enabled( $value ): string {
		return 'yes' === $value ? 'yes' : 'no';
	}

	/**
	 * Render settings page.
	 */
	public function render_settings_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		wp_enqueue_style( 'dhcc-admin-style' );

		// Load template.
		require DHCC_PLUGIN_DIR . '/src/php/templates/admin-settings-page.php';
	}

	/**
	 * Render schedule settings section.
	 */
	public function render_schedule_settings_section(): void {
		require_once DHCC_PLUGIN_DIR . '/src/php/services/SetupProgress.php';
		// R-12: "Start here." only while the site is being set up, like the quick-start checklist beside it.
		echo '<p>';
		if ( ! SetupProgress::is_complete() ) {
			echo '<strong>' . esc_html__( 'Start here.', 'dantian-course-cadence' ) . '</strong> ';
		}
		echo esc_html__( 'Set when guidance emails are sent each week. The new day and time apply as soon as you save.', 'dantian-course-cadence' ) . '</p>';
		// Posts with the Schedule form (this section renders inside it) so the save is
		// recorded explicitly — see the dhcc_schedule_saved registration.
		echo '<input type="hidden" name="dhcc_schedule_saved" value="1" />';
	}

	/**
	 * Render workflow settings section.
	 */
	public function render_workflow_settings_section(): void {
		echo '<p>' . esc_html__( 'Configure how trainer edit suggestions are handled.', 'dantian-course-cadence' ) . '</p>';
		// R-23l: the weekly digest recipient lives on the Emails tab; say so where the alert recipients are chosen.
		echo '<p class="description">' . sprintf(
			/* translators: %s: link to the Emails settings tab, "Admin digest & alerts" section */
			esc_html__( 'The weekly admin digest goes to a separate recipient, set under %s.', 'dantian-course-cadence' ),
			'<a href="' . esc_url( admin_url( 'admin.php?page=dantian-course-cadence-settings&tab=email#dhcc_admin_digest_email' ) ) . '">' . esc_html__( 'Emails → Admin digest & alerts', 'dantian-course-cadence' ) . '</a>'
		) . '</p>';
	}

	/**
	 * Render the appearance section description (front-end member pages).
	 */
	public function render_appearance_settings_section(): void {
		echo '<p>' . esc_html__( 'How the student guidance, trainer editor and email preferences pages look on your site.', 'dantian-course-cadence' ) . '</p>';
	}

	/**
	 * Render the trainer guidance mode (D-03): a radio group, each choice described. Registered
	 * only when Training Hub publishes the session allocation (D-17), so its wording appears
	 * nowhere else.
	 */
	public function render_trainer_session_mode_field(): void {
		$value        = SessionAllocation::mode();
		$descriptions = [
			SessionAllocation::MODE_ALL_WEEKS      => __( 'Every trainer receives every week’s trainer guidance. Training Hub sessions are not read.', 'dantian-course-cadence' ),
			SessionAllocation::MODE_ALLOCATED      => __( 'A trainer receives a week’s session plan only when Training Hub allocates them to one of that week’s tutorials or clinics. A week with no allocated trainer goes to every trainer. Notices go to every trainer.', 'dantian-course-cadence' ),
			SessionAllocation::MODE_TRAINER_CHOICE => sprintf(
				/* translators: %s: the entity noun, e.g. "class" or "course" */
				__( 'Each trainer chooses, for each %s they teach, between every week and only the weeks they run a tutorial or clinic. A trainer who has not chosen receives every week. Notices go to every trainer either way.', 'dantian-course-cadence' ),
				CourseHelper::labels()['noun'] ?? ''
			),
		];
		?>
		<fieldset>
			<legend class="screen-reader-text"><?php esc_html_e( 'Trainer guidance and sessions', 'dantian-course-cadence' ); ?></legend>
			<?php foreach ( SessionAllocation::modes() as $mode => $label ) : ?>
				<label>
					<input type="radio" name="<?php echo esc_attr( SessionAllocation::OPTION_MODE ); ?>" value="<?php echo esc_attr( $mode ); ?>" aria-describedby="<?php echo esc_attr( $this->description_id( SessionAllocation::OPTION_MODE, $mode ) ); ?>" <?php checked( $value, $mode ); ?> />
					<?php echo esc_html( $label ); ?>
				</label>
				<?php $this->render_description( SessionAllocation::OPTION_MODE, esc_html( $descriptions[ $mode ] ), $mode ); ?>
			<?php endforeach; ?>
		</fieldset>
		<?php
	}

	/**
	 * Render the email delivery section description (UXR-05).
	 */
	public function render_email_delivery_section(): void {
		echo '<p>' . esc_html__( 'Control how weekly guidance emails are delivered to students who have more than one enrolment.', 'dantian-course-cadence' ) . '</p>';
		// D-14: with session-linked trainer guidance, the dispatch day decides whether a plan arrives before its session.
		if ( SessionAllocation::is_available() ) {
			echo '<p>' . esc_html__( 'Trainer guidance is sent on the dispatch day. When it follows Training Hub sessions, set the dispatch day (Schedule tab) to the first day of the teaching week, so a session plan arrives before its session. The preview and the digest warn when one does not.', 'dantian-course-cadence' ) . '</p>';
		}
	}

	/**
	 * Render email settings section.
	 */
	public function render_email_settings_section(): void {
		echo '<p>' . esc_html__( 'Customise the email template sent to students. The defaults work out of the box — return here if you need to adjust subject lines, intro copy, footer, or the HTML template layout.', 'dantian-course-cadence' ) . '</p>';
	}

	/**
	 * Render the admin digest & alerts section description.
	 */
	public function render_admin_digest_section(): void {
		echo '<p>' . esc_html__( 'Email an administrator about each week of trainer guidance. The digest goes out on every enabled week: it lists the guidance being sent, the running totals for students who are behind, and — when nothing is due — what was held back, grouped by reason.', 'dantian-course-cadence' ) . '</p>';
		echo '<p>' . esc_html__( 'The same recipient also receives the pre-dispatch preview, sent the number of days ahead of the weekly send set below (0 turns the preview off), and the daily watchdog alert, which fires when a weekly dispatch runs late or never completes.', 'dantian-course-cadence' ) . '</p>';
		// R-23l: the edit-approval alert recipients live on the Workflow tab; say so where the digest recipient is set.
		echo '<p class="description">' . sprintf(
			/* translators: %s: link to the Workflow settings tab, "Notification Recipients" field */
			esc_html__( 'Edit-approval alerts go to the roles chosen under %s.', 'dantian-course-cadence' ),
			'<a href="' . esc_url( admin_url( 'admin.php?page=dantian-course-cadence-settings&tab=workflow#dhcc_notification_recipients' ) ) . '">' . esc_html__( 'Workflow → Notification Recipients', 'dantian-course-cadence' ) . '</a>'
		) . '</p>';
	}

	/**
	 * Render the Trainer Editor Page URL field (R-23b).
	 *
	 * Like the other page URLs it pre-fills the page hosting [dhcc_trainer_edit] while the setting is
	 * blank (M-1). Trainer emails link to that page ("View or suggest edits online"), and so does
	 * the notice a trainer sees on the student page; with neither a setting nor a hosting page the
	 * emails carry no such link and that notice stays plain text.
	 */
	public function render_trainer_edit_url_field(): void {
		$this->render_page_url_field(
			'dhcc_trainer_edit_url',
			'trainer',
			'https://example.com/trainer-editor/',
			/* translators: %s: detected page title */
			esc_html__( 'Auto-detected from the page “%s”, which contains the [dhcc_trainer_edit] shortcode. Click Save Settings to confirm.', 'dantian-course-cadence' ),
			esc_html__( 'URL of the page containing the [dhcc_trainer_edit] shortcode. Trainer emails link to it ("View or suggest edits online"), and so does the notice a trainer sees on the student guidance page.', 'dantian-course-cadence' )
		);
	}

	/**
	 * Render the student-preferences section description.
	 */
	public function render_email_prefs_section(): void {
		echo '<p>' . esc_html__( 'The pages the plugin links to — the student guidance page, the trainer editor page and the email preferences page — plus the unsubscribe/preferences link in emails and the warning text on the preferences page.', 'dantian-course-cadence' ) . '</p>';
		// UXR-004: surface the page-title convention + the heading="false" attribute at the
		// point the admin is configuring these page URLs. Each shortcode renders inside a
		// normal page, so the page's title is the <h1>; heading="false" suppresses the
		// shortcode's own heading when the page already provides one.
		echo '<p class="description">' . esc_html__( 'Page setup: place each shortcode on its own page and give that page a clear title — it becomes the page heading students see first. Add heading="false" to the shortcode when the page already shows its own title, so only one heading appears.', 'dantian-course-cadence' ) . '</p>';
	}

	/**
	 * Render the attachments section description.
	 */
	public function render_attachment_links_section(): void {
		echo '<p>' . esc_html__( 'Prompt attachments are links shown on the guidance pages. They are not attached to emails. Restrict which domains those links may point to.', 'dantian-course-cadence' ) . '</p>';
	}

	/**
	 * Render data retention section.
	 */
	public function render_data_retention_section(): void {
		echo '<p>' . esc_html__( 'Control how long email delivery and activity log records are kept. Activity log records older than the configured period, and delivery records of finished timelines, are automatically removed once per day.', 'dantian-course-cadence' ) . '</p>';
	}
}
