<?php
/**
 * Uninstall handler for Dantian Course Cadence.
 *
 * Fires when an administrator deletes the plugin via the WordPress
 * Plugins screen. The handler preserves all plugin data by default —
 * tables, options, user meta — so accidental deactivation does not
 * destroy operational history. To opt in to a full purge, set the
 * `dhcc_remove_data_on_uninstall` option to `1` before deletion:
 *
 *     wp option update dhcc_remove_data_on_uninstall 1
 *
 * Cron events and the plugin's transients are always cleared because they
 * have no value to a site that no longer runs the plugin.
 *
 * Options, transients and user meta share tables with every other plugin, so the
 * teardown deletes only the names listed in StoredNames (and the id-suffixed
 * families under its longer prefixes) — never a prefix sweep, which would also
 * take another plugin's rows that share the prefix.
 *
 * Multisite (MED-2): the plugin is site-scoped (no `Network:` header), so its
 * tables, options, transients, and cron events fan out per subsite. On a
 * network delete the teardown therefore runs once per subsite via
 * switch_to_blog(), and the opt-in purge gate is read per-site so a subsite
 * that did not opt in keeps its data. (User preferences are per-site user
 * options, so each opted-in site deletes its own; the legacy bare keys live in
 * the network-global wp_usermeta table, and their deletion inside the per-site
 * purge is idempotent — the first opted-in site removes them, later iterations
 * are no-ops.)
 *
 * The cleanup runs inside an immediately-invoked closure so its working
 * variables are function-scoped rather than global — uninstall.php executes
 * at file scope, where bare variables would otherwise pollute the global
 * namespace. A closure (rather than a named function) avoids adding a global
 * function to the namespace as well.
 *
 * @package DantianCourseCadence
 * @since 1.0.0
 */

// Direct-access protection. WP_UNINSTALL_PLUGIN is the canonical guard for
// uninstall.php (WordPress defines it in uninstall_plugin() before including
// this file); ABSPATH additionally blocks a direct HTTP hit on the file, where
// no WordPress constant is defined at all.
if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// The registry of stored names holds constants only, so it loads without the plugin booted.
require_once __DIR__ . '/src/php/helpers/StoredNames.php';
// The shared-table owner and Training Hub detector, self-contained for the same reason.
require_once __DIR__ . '/src/php/native/SharedClassSchema.php';

( static function () {
	global $wpdb;

	// The shared cohort/class tables are co-owned with Dantian Training Hub.
	// Detect whether TH is installed (active OR inactive — its data must
	// survive either way) once, by its text domain so a renamed folder still
	// counts; plugin files are network-wide on multisite.
	$training_hub_installed = \DantianCourseCadence\Native\SharedClassSchema::training_hub_installed();

	/**
	 * Full teardown for the CURRENT site (blog). On multisite this is invoked
	 * once per subsite inside a switch_to_blog()/restore_current_blog() pair,
	 * so $wpdb->prefix and the option/transient/cron context all resolve to
	 * the active blog.
	 */
	$purge_current_site = static function () use ( $wpdb, $training_hub_installed ) {
		// Always: clear cron events and stale transients.
		// wp_unschedule_hook() (args-agnostic; WP 4.9+, floor 6.7) throughout,
		// rather than the args-specific clear-scheduled-hook API — the latter only
		// matches events scheduled with `[]` args, so it silently clears nothing
		// for the single events below that are scheduled WITH args (LEARNING-LOG
		// 2026-08-12; PHP-B4, mirrors the ADV-2 fix already applied to
		// Deactivation.php).
		wp_unschedule_hook( 'dantian_course_cadence_weekly_guidance_dispatch' );
		// The daily session-plan pass (CronScheduler::SESSION_PLAN_HOOK).
		wp_unschedule_hook( 'dantian_course_cadence_session_plan_daily' );
		wp_unschedule_hook( 'dantian_course_cadence_retry_failed_emails' );
		wp_unschedule_hook( 'dantian_course_cadence_privacy_cleanup' );
		wp_unschedule_hook( 'dantian_course_cadence_dispatch_preview' );
		wp_unschedule_hook( 'dantian_course_cadence_dispatch_watchdog' );
		// The per-course catch-up queue's drain (EnrollmentService::QUEUE_DRAIN_HOOK).
		wp_unschedule_hook( 'dantian_course_cadence_catchup_queue_drain' );
		// The next pass of a weekly run that hit its batch cap (EmailService::HOOK_CONTINUE),
		// a single event scheduled with args.
		wp_unschedule_hook( 'dantian_course_cadence_weekly_dispatch_continue' );
		// A queued pending catch-up send's chunk and cleanup events (PendingCatchupJobService),
		// single events scheduled with the job id.
		wp_unschedule_hook( 'dantian_course_cadence_pending_catchup_chunk' );
		wp_unschedule_hook( 'dantian_course_cadence_pending_catchup_cleanup' );
		// Transients: the registered names, then each registered family. A family's
		// names carry a runtime id, so they are enumerated from the options table by
		// their long prefix; delete_transient() then removes each (and its timeout row)
		// and clears external object caches too. Only registered names — another
		// plugin's transient is not ours to delete.
		foreach ( \DantianCourseCadence\StoredNames::TRANSIENTS as $transient ) {
			delete_transient( $transient );
		}
		foreach ( \DantianCourseCadence\StoredNames::TRANSIENT_FAMILIES as $family ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall-time enumeration of a registered transient family's names; no WP API lists transients by prefix.
			$transient_names = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT option_name FROM %i WHERE option_name LIKE %s',
					$wpdb->options,
					$wpdb->esc_like( '_transient_' . $family ) . '%'
				)
			);
			foreach ( (array) $transient_names as $transient_name ) {
				delete_transient( substr( $transient_name, strlen( '_transient_' ) ) );
			}
		}

		// Option families (the queued catch-up send's jobs, course pointers and locks, and the
		// per-course enrolment catch-up queues and their locks): every
		// row, opt-in or not, as for transients. The names carry a runtime id, so they are
		// enumerated by their registered prefix.
		foreach ( \DantianCourseCadence\StoredNames::OPTION_FAMILIES as $family ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall-time enumeration of a registered option family's names; no WP API lists options by prefix.
			$option_names = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT option_name FROM %i WHERE option_name LIKE %s',
					$wpdb->options,
					$wpdb->esc_like( $family ) . '%'
				)
			);
			foreach ( (array) $option_names as $option_name ) {
				delete_option( $option_name );
			}
		}

		// Cache and lock option rows (StoredNames::CACHE_OPTIONS): derived or transient, never a
		// setting or a record, so they go on every uninstall like the transients above.
		// delete_option() rather than a bulk DELETE so the alloptions cache and any external
		// object cache are cleared too.
		foreach ( \DantianCourseCadence\StoredNames::CACHE_OPTIONS as $option_name ) {
			delete_option( $option_name );
		}

		// Opt-in only: full data purge (read per-site so a subsite that did not opt in is preserved).
		if ( '1' !== (string) get_option( 'dhcc_remove_data_on_uninstall', '0' ) ) {
			return;
		}

		// Drop plugin-owned custom tables.
		$tables = array(
			$wpdb->prefix . 'dhcc_timelines',
			$wpdb->prefix . 'dhcc_prompts',
			$wpdb->prefix . 'dhcc_prompt_edits',
			$wpdb->prefix . 'dhcc_prompt_versions',
			$wpdb->prefix . 'dhcc_audit_log',
			$wpdb->prefix . 'dhcc_emails_sent',
		);

		foreach ( $tables as $table ) {
			// Plugin-owned tables only — never drop a table created by another plugin.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall-time teardown of the plugin's own tables.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}

		// Shared cohort/class tables (`dthub_classes` / `dthub_class_members`)
		// are co-owned with Dantian Training Hub. Leave this site's owners list,
		// then drop them (plus the shared version option and any un-migrated
		// legacy `tam_*` twins) only when no owner remains AND Training Hub is not
		// installed — a Training Hub release that does not write the list yet may
		// still be using the data, and its own uninstall owns that teardown.
		if ( \DantianCourseCadence\Native\SharedClassSchema::release_ownership( $training_hub_installed ) ) {
			$shared_tables = array(
				$wpdb->prefix . 'dthub_classes',
				$wpdb->prefix . 'dthub_class_members',
				$wpdb->prefix . 'tam_classes',
				$wpdb->prefix . 'tam_class_members',
			);
			foreach ( $shared_tables as $shared_table ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- opt-in purge of the shared class tables on a site without Training Hub.
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $shared_table ) );
			}
			delete_option( 'dthub_classes_db_version' );
			delete_option( 'tam_classes_db_version' );
		}

		// Options: exactly the registered names (StoredNames::OPTIONS). delete_option()
		// rather than a bulk DELETE so the alloptions cache and any external object
		// cache are cleared too. An option that is not in the registry belongs to
		// another plugin and stays.
		foreach ( \DantianCourseCadence\StoredNames::OPTIONS as $option_name ) {
			delete_option( $option_name );
		}

		// Delete user meta written by the plugin.
		// The plugin's user preferences are per-site user options, stored as
		// `{blog_prefix}{key}`: delete this site's form only, so a site that did not opt
		// in to the purge keeps its users' opt-outs. $delete_all = true removes the key
		// for every user in one bulk query — the core API for exactly this case.
		// The legacy bare key (written before the values were per site) lives in the
		// network-global wp_usermeta table; its deletion is idempotent across subsites —
		// the first opted-in site clears it, later sites no-op.
		foreach ( \DantianCourseCadence\StoredNames::USER_META as $meta_key ) {
			delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . $meta_key, '', true );
			delete_metadata( 'user', 0, $meta_key, '', true );
		}

		// Post meta the plugin keeps on LMS posts (a lesson's Cadence-entered length). The
		// lessons belong to the LMS and stay; only the plugin's key goes, for every post at once.
		foreach ( \DantianCourseCadence\StoredNames::POST_META as $meta_key ) {
			delete_post_meta_by_key( $meta_key );
		}
	};

	if ( is_multisite() ) {
		// Site-scoped plugin: mirror the per-subsite data fan-out on teardown.
		// number => 0 returns ALL sites (no LIMIT); switch_to_blog() re-points
		// $wpdb->prefix and the option/transient/cron context to each subsite.
		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $site_ids as $blog_id ) {
			switch_to_blog( (int) $blog_id );
			$purge_current_site();
			restore_current_blog();
		}
	} else {
		$purge_current_site();
	}
} )();
