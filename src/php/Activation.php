<?php
/**
 * Handles activation events (table creation, initial schedules).
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Activation.
 */
final class Activation {
	/**
	 * The plugin's own table suffixes; get_table_name() accepts only these.
	 */
	private const TABLE_SUFFIXES = [
		'dhcc_timelines',
		'dhcc_prompts',
		'dhcc_prompt_edits',
		'dhcc_prompt_versions',
		'dhcc_audit_log',
		'dhcc_emails_sent',
	];

	/**
	 * The option row that serialises install and upgrade (PERF-17), taken through OptionLock.
	 */
	public const UPGRADE_LOCK = 'dhcc_upgrade_lock';

	/**
	 * Age after which a held upgrade lock is treated as abandoned. Generous: the ALTERs on a large
	 * dhcc_emails_sent can take minutes, and reclaiming a live run's lock would let two runs race.
	 */
	public const UPGRADE_LOCK_STALE_AFTER = 10 * MINUTE_IN_SECONDS;

	/**
	 * Activation hook: run() behind the upgrade lock.
	 *
	 * When the lock is held, a concurrent check_database_tables() is doing this same install, so
	 * the schema work is left to it. The non-schema side effects are still applied: both are
	 * idempotent, and activation must leave the cron events scheduled and the welcome cue armed.
	 */
	public static function activate(): void {
		require_once DHCC_PLUGIN_DIR . '/src/php/helpers/OptionLock.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CronScheduler.php';

		// Before any scheduling below: a deactivation marker must not stop this activation's own cron.
		CronScheduler::clear_deactivating();

		$token = OptionLock::acquire( self::UPGRADE_LOCK, self::UPGRADE_LOCK_STALE_AFTER );
		if ( null === $token ) {
			$is_first_install = false === self::installed_db_version();
			self::schedule_cron();
			require_once DHCC_PLUGIN_DIR . '/src/php/services/WelcomeNotice.php';
			WelcomeNotice::arm( $is_first_install );
			return;
		}

		try {
			self::run();
		} finally {
			OptionLock::release( self::UPGRADE_LOCK, $token );
		}
	}

	/**
	 * Install or upgrade the schema, once, behind the upgrade lock (PERF-17).
	 *
	 * Called by Plugin::check_database_tables() only after its no-query version check found the
	 * schema behind. Simultaneous first requests after an update (admin, wp-cron, AJAX) all get
	 * here; the one that takes the lock installs or upgrades, and every other one returns at once
	 * and is served exactly as it was before. The winner re-reads the version from the table,
	 * because a run that finished first leaves this request's options cache stale.
	 *
	 * A stored version at or above DHCC_DB_VERSION is current: nothing runs and nothing is
	 * re-stamped, so dbDelta never rewrites a newer schema to this build's older DDL.
	 */
	public static function install_or_upgrade(): void {
		global $wpdb;

		require_once DHCC_PLUGIN_DIR . '/src/php/helpers/OptionLock.php';

		$token = OptionLock::acquire( self::UPGRADE_LOCK, self::UPGRADE_LOCK_STALE_AFTER );
		if ( null === $token ) {
			return;
		}

		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the cached version is what may be stale; only the table says whether another run already finished.
			$stored = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, 'dhcc_db_version' ) );
			if ( null !== $stored && (int) $stored >= DHCC_DB_VERSION ) {
				return;
			}

			if ( null === $stored ) {
				self::run();
			} else {
				self::upgrade();
			}
		} finally {
			OptionLock::release( self::UPGRADE_LOCK, $token );
		}
	}

	/**
	 * Install the schema and the plugin's first-run state.
	 *
	 * Lock-free: callers outside tests go through activate() or install_or_upgrade(). Every step
	 * is idempotent, so a reactivation leaves the existing tables and data as they are.
	 */
	public static function run(): void {
		// Read before store_db_version(): no recorded schema version means a first install.
		$is_first_install = false === self::installed_db_version();

		self::create_tables();
		self::create_shared_tables();
		self::claim_shared_tables_owner();
		self::store_db_version();
		self::schedule_cron();
		// The flag stays present and autoloaded (empty = none pending) so AdminService's
		// per-admin-page read is served from alloptions instead of a SELECT for an absent row.
		update_option( 'dhcc_migration_incomplete', '', true );

		// Point a brand-new admin at Overview (one-time cue; never re-armed on re-activation).
		require_once DHCC_PLUGIN_DIR . '/src/php/services/WelcomeNotice.php';
		WelcomeNotice::arm( $is_first_install );
		self::seed_hot_options();
	}

	/**
	 * Bring an existing install's schema up to DHCC_DB_VERSION, then record it.
	 *
	 * Called from install_or_upgrade(), under the upgrade lock, when the stored dhcc_db_version
	 * is older than DHCC_DB_VERSION: once, not per request. create_tables() (dbDelta) and
	 * create_shared_tables() bring the schema to the current DDL; a future version that needs
	 * a data step adds it here, reporting success through stmt_ok(). Cron is left untouched: an
	 * existing install already scheduled it at its original activation.
	 */
	public static function upgrade(): void {
		self::create_tables();
		self::create_shared_tables();
		$ok = self::claim_shared_tables_owner();
		// D-35: dbDelta reports nothing, so the v2 column is checked, not assumed. A missing
		// column marks the migration incomplete and the admin notice says so; the prompt writes
		// name the column only for a Notice, so ordinary prompts still save meanwhile.
		$ok = self::prompt_type_columns_exist() && $ok;
		$ok = self::session_link_columns_exist() && $ok;
		self::seed_hot_options();

		// The version is stamped even on failure, deliberately. Withholding it would make
		// upgrade() re-run on EVERY request until it succeeded: for a permanently failing step
		// that is a per-request migration storm. A failure is logged instead, and left as a
		// marker the admin surfaces, so an operator can see and act on it.
		self::store_db_version();

		if ( $ok ) {
			update_option( 'dhcc_migration_incomplete', '', true );
			return;
		}

		update_option( 'dhcc_migration_incomplete', DHCC_DB_VERSION, true );
		if ( class_exists( Logger::class ) ) {
			Logger::log_error(
				'Database upgrade completed with errors — some migration steps did not apply',
				[ 'db_version' => DHCC_DB_VERSION ]
			);
		}
	}

	/**
	 * Whether both prompt tables carry the DB v2 `prompt_type` column (D-21, D-35).
	 *
	 * Each missing column is logged through stmt_ok(), so the failure has a named step.
	 *
	 * @return bool True when the column is on dhcc_prompts and dhcc_prompt_versions.
	 */
	private static function prompt_type_columns_exist(): bool {
		global $wpdb;
		$ok = true;
		foreach ( [ 'dhcc_prompts', 'dhcc_prompt_versions' ] as $suffix ) {
			$table = self::get_table_name( $suffix );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- schema check during the upgrade; a cached answer would defeat it.
			$found = '' === $table ? null : $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'prompt_type' ) );
			$ok    = self::stmt_ok( null === $found ? false : $found, "{$suffix}:prompt_type" ) && $ok;
		}
		return $ok;
	}

	/**
	 * Whether dhcc_prompts carries the DB v2 session-link columns (1.1.0 session-linked prompts).
	 *
	 * Each missing column is logged through stmt_ok(), so the failure has a named step. The prompt
	 * writes name these columns only when a prompt is linked or unlinked, so ordinary prompts still
	 * save on a site whose upgrade left them out.
	 *
	 * @return bool True when all four columns exist.
	 */
	private static function session_link_columns_exist(): bool {
		global $wpdb;
		$table = self::get_table_name( 'dhcc_prompts' );
		$ok    = true;
		foreach ( [ 'session_id', 'session_type', 'session_date', 'session_state' ] as $column ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- schema check during the upgrade; a cached answer would defeat it.
			$found = '' === $table ? null : $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $column ) );
			$ok    = self::stmt_ok( null === $found ? false : $found, "dhcc_prompts:{$column}" ) && $ok;
		}
		return $ok;
	}

	/**
	 * The stored DB schema version, or false when none is recorded.
	 *
	 * @return string|false
	 */
	public static function installed_db_version() {
		return get_option( 'dhcc_db_version' );
	}

	/**
	 * Create the shared dthub_classes / dthub_class_members tables if not present.
	 * Idempotent — dbDelta skips existing-and-matching schemas.
	 */
	private static function create_shared_tables(): void {
		require_once DHCC_PLUGIN_DIR . '/src/php/native/SharedClassSchema.php';
		Native\SharedClassSchema::maybe_install();
	}

	/**
	 * Record this plugin in the shared tables' owners list (PHP-13).
	 *
	 * The opt-in purge drops the shared dthub_* tables only once no owner is left, so an
	 * install that created or uses them must be listed. Runs after create_shared_tables(),
	 * from both run() and upgrade().
	 *
	 * Idempotent: with this plugin already listed it only reads.
	 *
	 * @return bool True when the tables are absent or this plugin is listed as an owner.
	 */
	private static function claim_shared_tables_owner(): bool {
		require_once DHCC_PLUGIN_DIR . '/src/php/native/SharedClassSchema.php';
		if ( ! Native\SharedClassSchema::tables_exist() ) {
			return true;
		}
		return self::stmt_ok( Native\SharedClassSchema::claim_ownership(), 'shared_tables_owner:claim' );
	}

	/**
	 * Get sanitized prefix.
	 */
	private static function get_sanitized_prefix(): string {
		global $wpdb;

		return preg_replace( '/[^A-Za-z0-9_]/', '', (string) $wpdb->prefix );
	}

	/**
	 * Get table name.
	 *
	 * @param string $suffix Suffix.
	 */
	private static function get_table_name( string $suffix ): string {
		if ( ! in_array( $suffix, self::TABLE_SUFFIXES, true ) ) {
			return '';
		}

		return self::get_sanitized_prefix() . $suffix;
	}

	/**
	 * Create tables.
	 */
	private static function create_tables(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$timelines_table = self::get_table_name( 'dhcc_timelines' );
		$prompts_table   = self::get_table_name( 'dhcc_prompts' );
		$edits_table     = self::get_table_name( 'dhcc_prompt_edits' );
		$versions_table  = self::get_table_name( 'dhcc_prompt_versions' );
		$audit_table     = self::get_table_name( 'dhcc_audit_log' );
		$emails_table    = self::get_table_name( 'dhcc_emails_sent' );

		if ( '' === $timelines_table || '' === $prompts_table
			|| '' === $edits_table || '' === $versions_table
			|| '' === $audit_table || '' === $emails_table ) {
			return;
		}

		$sql = "CREATE TABLE {$timelines_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            course_id bigint(20) unsigned NOT NULL,
            provider varchar(32) NOT NULL DEFAULT '',
            timeline_type varchar(32) NOT NULL DEFAULT 'semester',
            start_date datetime NOT NULL,
            end_date datetime NOT NULL,
            meta longtext NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_timeline_course_dates (course_id, start_date, end_date),
            KEY idx_timeline_course_provider (course_id, provider)
        ) {$charset_collate};

        CREATE TABLE {$prompts_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            timeline_id bigint(20) unsigned NOT NULL,
            week_number smallint(5) NOT NULL,
            day_offset tinyint(4) NOT NULL DEFAULT 0,
            audience varchar(16) NOT NULL DEFAULT 'student',
            prompt_type varchar(16) NOT NULL DEFAULT 'guidance',
            subject varchar(255) NOT NULL,
            body longtext NOT NULL,
            attachments longtext NOT NULL,
            placeholders longtext NOT NULL,
            linked_lessons longtext NOT NULL,
            session_id bigint(20) unsigned DEFAULT NULL,
            session_type varchar(20) DEFAULT NULL,
            session_date date DEFAULT NULL,
            session_state varchar(16) DEFAULT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY (id),
            KEY idx_prompts_timeline_week_audience (timeline_id, week_number, audience),
            KEY idx_prompts_session (session_id),
            KEY idx_prompts_timeline_week_day (timeline_id, week_number, day_offset)
        ) {$charset_collate};

        CREATE TABLE {$edits_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            prompt_id bigint(20) unsigned NOT NULL,
            suggested_by bigint(20) unsigned NOT NULL,
            suggested_subject varchar(255) DEFAULT NULL,
            suggested_body longtext DEFAULT NULL,
            reason text DEFAULT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            reviewed_by bigint(20) unsigned DEFAULT NULL,
            review_note text DEFAULT NULL,
            created_at datetime NOT NULL,
            reviewed_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            KEY suggested_by (suggested_by),
            KEY status (status),
            KEY idx_edits_prompt_status (prompt_id, status, created_at),
            KEY idx_edits_reviewed_by_id (reviewed_by, id)
        ) {$charset_collate};

        CREATE TABLE {$audit_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            entity_type varchar(32) NOT NULL,
            entity_id bigint(20) unsigned NOT NULL,
            action varchar(64) NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            old_value longtext DEFAULT NULL,
            new_value longtext DEFAULT NULL,
            metadata longtext DEFAULT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY (id),
            KEY user_id (user_id),
            KEY created_at (created_at),
            KEY idx_audit_entity_action (entity_type, entity_id, action, created_at),
            KEY idx_audit_action_created (action, created_at)
        ) {$charset_collate};

        CREATE TABLE {$versions_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            prompt_id bigint(20) unsigned NOT NULL,
            version_number smallint(5) unsigned NOT NULL DEFAULT 1,
            subject varchar(255) NOT NULL,
            body longtext NOT NULL,
            attachments longtext NOT NULL,
            linked_lessons longtext DEFAULT NULL,
            placeholders longtext DEFAULT NULL,
            audience varchar(16) DEFAULT NULL,
            prompt_type varchar(16) DEFAULT NULL,
            day_offset tinyint(4) DEFAULT NULL,
            changed_by bigint(20) unsigned NOT NULL,
            change_source varchar(32) NOT NULL DEFAULT 'manual',
            created_at datetime NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY idx_versions_prompt_version (prompt_id, version_number),
            KEY idx_versions_changed_by_id (changed_by, id)
        ) {$charset_collate};

        CREATE TABLE {$emails_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            course_id bigint(20) unsigned NOT NULL,
            timeline_id bigint(20) unsigned NOT NULL,
            week_number smallint(5) NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            prompt_id bigint(20) unsigned DEFAULT NULL,
            sent_at datetime NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'sent',
            kind varchar(16) NOT NULL DEFAULT 'weekly',
            retry_count tinyint(3) unsigned NOT NULL DEFAULT 0,
            last_error text DEFAULT NULL,
            PRIMARY KEY (id),
            KEY timeline_week (timeline_id, week_number),
            KEY idx_emails_status (status, retry_count),
            KEY idx_emails_course_week_user (course_id, week_number, user_id),
            UNIQUE KEY idx_emails_user_prompt (user_id, prompt_id),
            KEY idx_emails_sent_at (sent_at)
        ) {$charset_collate};";

		dbDelta( $sql );
	}

	/**
	 * Keep the options a neutral page or admin request reads every time in alloptions (R-26, D0051).
	 *
	 * An option that is absent costs a query per request (core records it in the non-persistent
	 * `notoptions`), and one stored with autoload off costs one too. `dhcc_dark_mode` is read by
	 * the front-end body_class filter on every page, `dhcc_welcome_state` by the welcome cue for
	 * administrators, and the timeline-provider backfill flag by TimelineRepository on every
	 * timeline read. register_setting() has no autoload argument, so the rows are seeded here,
	 * with their no-op values, and a row that already exists is switched to autoload.
	 *
	 * `add_option()` leaves an existing value untouched, so a saved dark-mode choice, an armed or
	 * retired welcome cue and a pending provider backfill are never reset. A site that never had
	 * the cue gets `seen`, which the cue treats exactly like an absent row.
	 */
	private static function seed_hot_options(): void {
		require_once DHCC_PLUGIN_DIR . '/src/php/services/WelcomeNotice.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/native/SharedClassSchema.php';

		add_option( 'dhcc_dark_mode', 'no', '', true );
		add_option( WelcomeNotice::OPTION, 'seen', '', true );
		add_option( TimelineRepository::PROVIDER_BACKFILL_OPTION, '', '', true );
		// The shared class schema version is read on every admin request by is_schema_compatible().
		// Training Hub shares the row: a later update there without an autoload argument keeps this flag.
		wp_set_options_autoload( [ 'dhcc_dark_mode', WelcomeNotice::OPTION, TimelineRepository::PROVIDER_BACKFILL_OPTION, Native\SharedClassSchema::VERSION_OPTION ], true );
	}

	/**
	 * Record whether a migration statement succeeded.
	 *
	 * $wpdb->query() returns false on a DB error. Upgrade steps use this so a failed
	 * statement becomes a value the caller can act on instead of vanishing, and upgrade()
	 * can flag dhcc_migration_incomplete rather than stamp the version silently.
	 *
	 * @param mixed  $result Return value of a $wpdb write.
	 * @param string $what   Short label for the log entry.
	 * @return bool True when the statement succeeded.
	 */
	private static function stmt_ok( $result, string $what ): bool {
		if ( false !== $result ) {
			return true;
		}
		global $wpdb;
		if ( class_exists( Logger::class ) ) {
			Logger::log_error(
				'Migration statement failed',
				[
					'step'  => $what,
					'error' => $wpdb->last_error,
				]
			);
		}
		return false;
	}

	/**
	 * Schedule cron (activation only).
	 */
	private static function schedule_cron(): void {
		self::ensure_cron_events();
		if ( ! wp_doing_cron() ) {
			// A reactivation finds the queue rows the deactivation left behind.
			self::ensure_drain_armed();
		}
	}

	/**
	 * The ONE enumeration of every recurring event this plugin registers — used by
	 * activation AND by the `init` health check in CronService::register_hooks(). On a cron
	 * tick it also re-arms a lost catch-up drain event while a queue is waiting.
	 *
	 * Every recurring event the plugin schedules must be listed here. A self-healing cron
	 * check that enumerates only some of them heals only some of them (TOOLKIT-PATTERNS
	 * 2026-07-27): the weekly dispatch was previously ensured at activation alone, so a
	 * zip-replace update — which never fires the activation hook — could leave the site
	 * silently not delivering. Each scheduler below is `wp_next_scheduled()`-guarded, so the
	 * init call is a few reads of the already-autoloaded cron option and no writes.
	 */
	public static function ensure_cron_events(): void {
		require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CronScheduler.php';

		// A request that started before a deactivation finished still sees the plugin active and
		// would re-arm every event the deactivation just cleared. The marker is checked lazily, by
		// core's `pre_schedule_event` filter, which runs only when an event is about to be written:
		// a healthy site, every event scheduled, pays no read of the marker row.
		$stand_down = static function ( $pre ) {
			return ( null === $pre && CronScheduler::deactivating() ) ? false : $pre;
		};
		add_filter( 'pre_schedule_event', $stand_down );
		try {
			CronScheduler::schedule();
			CronScheduler::sync_session_plan_pass();

			require_once DHCC_PLUGIN_DIR . '/src/php/services/EmailRetryService.php';
			EmailRetryService::schedule();

			require_once DHCC_PLUGIN_DIR . '/src/php/services/PrivacyService.php';
			PrivacyService::schedule_cleanup();

			require_once DHCC_PLUGIN_DIR . '/src/php/services/DispatchAlertService.php';
			DispatchAlertService::schedule();

			// The catch-up drain is a single event, not a recurring one, but a lost drain strands the
			// queued students. Its check reads the queue rows, so it runs on a cron tick (which heals
			// within one cycle) and at activation, never on every admin or AJAX init.
			if ( wp_doing_cron() ) {
				self::ensure_drain_armed();
			}
		} finally {
			remove_filter( 'pre_schedule_event', $stand_down );
		}
	}

	/**
	 * Re-arm the catch-up drain event when a queue is still waiting (R-06).
	 */
	private static function ensure_drain_armed(): void {
		require_once DHCC_PLUGIN_DIR . '/src/php/services/EnrollmentService.php';
		EnrollmentService::ensure_drain_armed();
	}

	/**
	 * Record the current DB schema version in the autoloaded dhcc_db_version
	 * option so check_database_tables() short-circuits with no query on every
	 * normal request. Written on both fresh install and upgrade.
	 */
	private static function store_db_version(): void {
		update_option( 'dhcc_db_version', DHCC_DB_VERSION, true );
	}
}
