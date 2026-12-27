<?php
/**
 * Registry of every name the plugin stores in WordPress's shared tables.
 *
 * Options, transients and user meta live in tables every plugin shares, so a teardown must
 * name what it deletes: a prefix sweep also deletes another plugin's rows that share it. This
 * class is the single list uninstall.php reads. A writer that adds a stored name adds it here; UninstallDeletesOnlyRegisteredNamesTest
 * scans the source and fails on a name that is written but not listed.
 *
 * It holds constants only and loads nothing, so uninstall.php can require it without booting
 * the plugin.
 *
 * @package    DantianCourseCadence
 * @subpackage Helpers
 * @since      1.0.0
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stored-name registry.
 *
 * @since 1.0.0
 */
final class StoredNames {

	/**
	 * The storage prefix every name below carries (X-01, 2026-11-08).
	 */
	public const PREFIX = 'dhcc_';

	/**
	 * Options, by exact name: the Settings API options, then the state options. Both are kept on
	 * a default uninstall and removed only on the opt-in purge. The caches and run-time locks are
	 * in CACHE_OPTIONS, which every uninstall removes.
	 *
	 * @var string[]
	 */
	public const OPTIONS = array(
		// Registered with register_setting() by SettingsService.
		'dhcc_admin_digest_email',
		'dhcc_admin_digest_enabled',
		'dhcc_alert_preview_lead_days',
		'dhcc_allowed_attachment_domains',
		'dhcc_dark_mode',
		'dhcc_edit_approval',
		'dhcc_email_consolidate',
		'dhcc_email_day',
		'dhcc_email_footer',
		'dhcc_email_intro',
		'dhcc_email_intro_multi',
		'dhcc_email_prefs_url',
		'dhcc_email_prefs_warning',
		'dhcc_email_subject',
		'dhcc_email_template',
		'dhcc_email_time',
		'dhcc_log_retain_days',
		'dhcc_notification_enabled',
		'dhcc_notification_recipients',
		'dhcc_remove_data_on_uninstall',
		'dhcc_schedule_saved',
		'dhcc_student_guidance_url',
		'dhcc_trainer_edit_url',
		'dhcc_trainer_session_mode',
		'dhcc_unsubscribe_enabled',
		// State written directly.
		'dhcc_alert_preview_sent_for',
		'dhcc_alert_watchdog_alerted_for',
		'dhcc_db_version',
		'dhcc_dispatch_schedule_anchored_at',
		'dhcc_last_dispatch_completed',
		'dhcc_migration_incomplete',
		'dhcc_schema_compat_verdict',
		'dhcc_send_now_prompts',
		'dhcc_session_link_checks',
		'dhcc_setup_test_email_sent',
		'dhcc_timeline_provider_backfill',
		'dhcc_welcome_state',
	);

	/**
	 * Option rows that are caches or run-time locks: derived or transient, never a setting or a
	 * record (R-37, D0057). Every uninstall removes them, opt-in or not, like the transients.
	 *
	 * `dhcc_menu_badge_counts` is the admin-menu badge cache (PendingCatchupService).
	 * `dhcc_delivery_stats_generation` is the delivery-stats cache generation
	 * (EmailTrackingRepository::STATS_GENERATION_OPTION), and `dhcc_pending_catchup_generation`
	 * the pending-summary cache generation (PendingCatchupService::SUMMARY_GENERATION_OPTION).
	 * `dhcc_dispatch_lock` (EmailService) and `dhcc_upgrade_lock` (Activation, through OptionLock)
	 * are option rows used as atomic locks; each is deleted on release, and listed so an
	 * interrupted run's row does not outlive an uninstall. `dhcc_deactivating` (CronScheduler)
	 * is the deactivation marker the cron self-heal stands down for; activation deletes it.
	 *
	 * @var string[]
	 */
	public const CACHE_OPTIONS = array(
		'dhcc_deactivating',
		'dhcc_delivery_stats_generation',
		'dhcc_dispatch_lock',
		'dhcc_menu_badge_counts',
		'dhcc_pending_catchup_generation',
		'dhcc_upgrade_lock',
	);

	/**
	 * Options that must not be autoloaded: the HTML email copy, several KB that only email
	 * dispatch and the settings screen read (PERF-06).
	 *
	 * register_setting() has no autoload argument and wp-admin/options.php saves with no explicit
	 * autoload, so default_autoload() (on `wp_default_autoload_value`) keeps each row these names
	 * create out of alloptions.
	 *
	 * @var string[]
	 */
	public const NON_AUTOLOADED_OPTIONS = array(
		'dhcc_email_template',
		'dhcc_email_intro',
		'dhcc_email_intro_multi',
		'dhcc_email_footer',
		'dhcc_email_prefs_warning',
	);

	/**
	 * Transients, by exact name.
	 *
	 * `dhcc_schema_compat_check` is the transient an earlier build cached the shared-class-table
	 * compatibility verdict in. The verdict is now the autoloaded option `dhcc_schema_compat_verdict`
	 * (listed in OPTIONS), so this entry only clears a row an earlier build left behind.
	 * `dhcc_delivery_stats` is the cached delivery-stats reports (EmailTrackingRepository::STATS_TRANSIENT).
	 *
	 * @var string[]
	 */
	public const TRANSIENTS = array(
		'dhcc_delivery_stats',
		'dhcc_last_email_dispatch',
		'dhcc_pending_catchup_totals',
		'dhcc_pending_edit_count',
		'dhcc_schema_compat_check',
	);

	/**
	 * Transient name families, as the prefix that precedes the id: `dhcc_notify_{action}_{edit id}`
	 * (a per-edit notification throttle), `dhcc_export_ceiling_{user id}` (a personal-data export's page snapshot,
	 * PrivacyService::export_personal_data()), `dhcc_pending_summary_all_{md5}` (the cached pending
	 * catch-up summaries of every course, one map per input set, PendingCatchupService::get_cached_pending_summary()) and
	 * `dhcc_fc_{md5}_version_info` (the version lookup cached by the retired FluentCart build's
	 * updater; nothing writes it now, but it stays listed so uninstall clears it on sites that
	 * ran that build).
	 * Each ends in an underscore, so a prefix cannot match a sibling name.
	 *
	 * @var string[]
	 */
	public const TRANSIENT_FAMILIES = array(
		'dhcc_export_ceiling_',
		'dhcc_fc_',
		'dhcc_notify_',
		'dhcc_pending_summary_',
	);

	/**
	 * Option name families, as the prefix that precedes the id. The queued pending catch-up send
	 * (PendingCatchupJobService) keeps `dhcc_catchup_job_{uuid}` (a job's state), its course
	 * pointer `dhcc_catchup_job_course_{course id}` and its lock rows `dhcc_catchup_job_lock_{id}`.
	 * The first prefix also matches the other two; they are listed so each writer is named.
	 * The enrolment catch-up queue (EnrollmentService) keeps `dhcc_catchup_queue_{course id}`
	 * (the students waiting for their welcome catch-up) and its lock rows
	 * `dhcc_catchup_queue_lock_{course id}`.
	 * Uninstall deletes every row of each family, opt-in or not: a job or a queue is operational
	 * state that names students, never settings.
	 *
	 * @var string[]
	 */
	public const OPTION_FAMILIES = array(
		'dhcc_catchup_job_',
		'dhcc_catchup_job_course_',
		'dhcc_catchup_job_lock_',
		'dhcc_catchup_queue_',
		'dhcc_catchup_queue_lock_',
	);

	/**
	 * User meta keys, by exact name.
	 *
	 * A per-site variant is stored as `{$wpdb->get_blog_prefix()}{key}` when written with the
	 * user-option API; the key listed here is the base name either form is built from.
	 *
	 * @var string[]
	 */
	public const USER_META = array(
		'dhcc_email_prefs_optout',
		'dhcc_trainer_email_optout',
		'dhcc_trainer_view_mode',
		'dhcc_trainer_course_mode',
	);

	/**
	 * Post meta keys, by exact name. The leading underscore keeps them out of the editor's
	 * Custom Fields box. `_dhcc_lesson_minutes` (LessonDurationService, 1.1.0) is a lesson's
	 * length entered in Cadence when its LMS stores none. Removed by the opt-in purge.
	 *
	 * @var string[]
	 */
	public const POST_META = array(
		'_dhcc_lesson_minutes',
	);

	/**
	 * Object-cache key prefixes. Nothing here is written to the database unless a site runs a
	 * persistent object cache; listed so a prefix migration renames them with the rest.
	 *
	 * @var string[]
	 */
	public const CACHE_FAMILIES = array(
		'dhcc_all_prompts_',
		'dhcc_batch_timelines_',
		'dhcc_batch_upcoming_',
		'dhcc_instructors_',
		'dhcc_prompts_',
		'dhcc_prompts_ver_',
		'dhcc_timeline_',
		'dhcc_user_enrolled_',
	);

	/**
	 * Object-cache keys and groups, by exact name (same note as CACHE_FAMILIES).
	 *
	 * @var string[]
	 */
	public const CACHE_NAMES = array(
		'dhcc_authz',
		'dhcc_cache',
		'dhcc_timeline_version',
	);

	/**
	 * `wp_default_autoload_value` filter: an option in NON_AUTOLOADED_OPTIONS is created not
	 * autoloaded. Core applies the filter only when a row is created without an explicit autoload.
	 *
	 * @param bool|null $autoload         The default autoload value so far.
	 * @param string    $option           The option name.
	 * @param mixed     $value            The option value (unused).
	 * @param mixed     $serialized_value The serialized option value (unused).
	 * @return bool|null False for a listed option, else $autoload unchanged.
	 */
	public static function default_autoload( $autoload, $option, $value = null, $serialized_value = null ) {
		unset( $value, $serialized_value );
		if ( in_array( $option, self::NON_AUTOLOADED_OPTIONS, true ) ) {
			return false;
		}
		return $autoload;
	}

	/**
	 * Whether a database-stored name (an option, transient or user meta key, or the leading part
	 * of a transient or option family's name) belongs to the plugin.
	 *
	 * @param string $name Stored name, or its fixed prefix when the id is appended at runtime.
	 * @return bool
	 */
	public static function is_registered( string $name ): bool {
		if ( in_array( $name, self::OPTIONS, true ) || in_array( $name, self::CACHE_OPTIONS, true ) || in_array( $name, self::TRANSIENTS, true ) || in_array( $name, self::USER_META, true ) ) {
			return true;
		}
		foreach ( array_merge( self::TRANSIENT_FAMILIES, self::OPTION_FAMILIES ) as $family ) {
			if ( str_starts_with( $name, $family ) ) {
				return true;
			}
		}
		return false;
	}
}
