<?php
/**
 * Shared Class Schema
 *
 * Creates and maintains the `{prefix}dthub_classes` and
 * `{prefix}dthub_class_members` tables that Course Cadence and Dantian
 * Training Hub share when both plugins are installed. Both plugins call
 * dbDelta with the identical CREATE TABLE SQL; the second caller is a no-op.
 *
 * Schema version semantics:
 * - Both plugins share the `dthub_classes_db_version` option.
 * - Schema bumps MUST be additive (new nullable columns or indexes only).
 *   No column renames, drops, or type narrowing. This append-only invariant
 *   allows CC-old + TH-new to coexist safely.
 * - If the installed version is HIGHER than SCHEMA_VERSION, CC is running
 *   behind a TH that has already bumped the schema. In that case CC skips
 *   dbDelta (its older CREATE TABLE would attempt destructive ALTERs) and
 *   logs a notice. CC still reads/writes its own columns safely.
 * - If the installed version is LOWER (or missing), CC creates/upgrades
 *   and writes the bumped version option.
 *
 * Legacy prefix: pre-release builds created these tables as `{prefix}tam_*`.
 * Training Hub's prefix migration renames them in place on TH sites;
 * maybe_migrate_legacy_tables() below covers standalone sites where only
 * this plugin exists. See DHCC_DB_VERSION v5.
 *
 * @see dev/docs/LMS-AGNOSTIC-PHASE-1-PLAN.md § 4.6
 * @see dantian-training-hub/includes/class-classes.php DTHUB_Classes::install()
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence\Native;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages the dthub_classes and dthub_class_members shared tables.
 */
final class SharedClassSchema {

	/**
	 * Current schema version bundled with this Course Cadence release.
	 * May be lower than DTHUB_Classes::SCHEMA_VERSION in Training Hub (1.1.0 there
	 * converts stored times to UTC and changes no column): maybe_install() leaves a
	 * higher installed version alone.
	 * NOTE: this is the shared-table schema version, NOT the plugin version —
	 * bump it only on an actual dthub_classes schema change, coordinated with
	 * Training Hub. Do not let the plugin version-bump script touch this
	 * (the M-D-001 1.0.1 bump wrongly carried this 1.0.0 → 1.0.1; restored here).
	 */
	const SCHEMA_VERSION = '1.0.0';

	/**
	 * WordPress option key shared with Training Hub.
	 * Must match DTHUB_Classes::VERSION_OPTION.
	 */
	const VERSION_OPTION = 'dthub_classes_db_version';

	/**
	 * Autoloaded option holding the cached drift verdict as
	 * [ 'v' => schema version, 'ok' => bool, 'exp' => expiry as a Unix timestamp ].
	 *
	 * An option, not a transient: a transient with an expiry is never autoloaded, so on a site
	 * without a persistent object cache every admin request paid a value read plus a timeout read
	 * for it (R-26). The expiry is stored in the value instead, so the verdict is still
	 * recomputed after a day (compatible) or five minutes (incompatible).
	 */
	const COMPAT_CACHE_KEY = 'dhcc_schema_compat_verdict';

	/**
	 * The transient earlier builds cached the verdict in. Nothing writes it now; it is read only to
	 * delete the row such a build left behind.
	 */
	const LEGACY_COMPAT_TRANSIENT = 'dhcc_schema_compat_check';

	/**
	 * Legacy (pre-release) version option written when the tables lived
	 * under the `tam_` prefix. Read once during the legacy rename; kept as
	 * a backup afterwards (mirrors Training Hub's prefix migration).
	 */
	const LEGACY_VERSION_OPTION = 'tam_classes_db_version';

	/**
	 * Option shared with Training Hub listing the plugins that own the shared tables.
	 *
	 * A list of plugin slugs. Each plugin adds its own slug when it installs or claims
	 * the tables and removes it on its opt-in purge; the last owner out drops the tables.
	 */
	const OWNERS_OPTION = 'dthub_classes_owners';

	/**
	 * This plugin's entry in the owners list.
	 */
	const OWNER_SLUG = 'dantian-course-cadence';

	/**
	 * The Training Hub class that owns the shared tables on its side.
	 *
	 * Training Hub loads it on `plugins_loaded` at the default priority, before any
	 * caller of training_hub_active() runs (the earliest is Init::load_plugin() at 20).
	 */
	const TRAINING_HUB_CLASS = 'DTHUB_Classes';

	/**
	 * Training Hub's `Text Domain` header, stable across folder renames.
	 */
	const TRAINING_HUB_TEXT_DOMAIN = 'dantian-training-hub';

	/**
	 * Fully-qualified classes table name.
	 *
	 * @return string
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'dthub_classes';
	}

	/**
	 * Fully-qualified class members table name.
	 *
	 * @return string
	 */
	public static function members_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'dthub_class_members';
	}

	/**
	 * Whether Training Hub is running on this request.
	 *
	 * A loaded class rather than an `active_plugins` lookup: it holds whatever folder
	 * Training Hub lives in and whether it is active on this site or network-wide.
	 *
	 * @return bool True when Training Hub's classes component is loaded.
	 */
	public static function training_hub_active(): bool {
		return class_exists( self::TRAINING_HUB_CLASS, false );
	}

	/**
	 * Whether Training Hub is installed, active or not.
	 *
	 * Matched on the plugin's Text Domain header, so a renamed folder still counts.
	 * Reads every plugin header: for uninstall-time decisions, never per request.
	 *
	 * @return bool True when an installed plugin declares Training Hub's text domain.
	 */
	public static function training_hub_installed(): bool {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( get_plugins() as $plugin_data ) {
			if ( self::TRAINING_HUB_TEXT_DOMAIN === ( $plugin_data['TextDomain'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether both shared tables exist on this site.
	 *
	 * @return bool True when dthub_classes and dthub_class_members are present.
	 */
	public static function tables_exist(): bool {
		return self::table_exists( self::table() ) && self::table_exists( self::members_table() );
	}

	/**
	 * Whether one table exists on this site.
	 *
	 * @param string $table_name Fully-qualified table name.
	 * @return bool
	 */
	private static function table_exists( string $table_name ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table-presence probe (migration, uninstall, one privacy request); schema state is invisible to the WP APIs and a cached answer would go stale when either plugin creates or drops the table.
		return $table_name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table_name ) ) );
	}

	/**
	 * Whether this plugin's privacy exporter and eraser cover the class-membership rows.
	 *
	 * True when the members table exists and Training Hub is not running: then nobody
	 * else covers the rows, whichever LMS provider is active now (they outlive a switch
	 * away from Native). When Training Hub runs, its own exporter and eraser cover them.
	 * A privacy rule only; uninstall asks training_hub_installed() instead.
	 *
	 * @return bool True when this plugin must export and erase the membership rows.
	 */
	public static function privacy_owned_here(): bool {
		return ! self::training_hub_active() && self::table_exists( self::members_table() );
	}

	/**
	 * The plugin slugs recorded as owning the shared tables.
	 *
	 * @return string[]
	 */
	public static function owners(): array {
		$owners = get_option( self::OWNERS_OPTION, [] );
		if ( ! is_array( $owners ) ) {
			return [];
		}
		$slugs = [];
		foreach ( $owners as $owner ) {
			if ( is_string( $owner ) && '' !== $owner && ! in_array( $owner, $slugs, true ) ) {
				$slugs[] = $owner;
			}
		}
		return $slugs;
	}

	/**
	 * Record this plugin as an owner of the shared tables. Idempotent.
	 *
	 * @return bool True when this plugin is in the list afterwards.
	 */
	public static function claim_ownership(): bool {
		$owners = self::owners();
		if ( in_array( self::OWNER_SLUG, $owners, true ) ) {
			return true;
		}
		$owners[] = self::OWNER_SLUG;
		update_option( self::OWNERS_OPTION, $owners, false );
		return in_array( self::OWNER_SLUG, self::owners(), true );
	}

	/**
	 * Remove this plugin from the owners list and say whether the shared tables may go.
	 *
	 * They may be dropped only when no owner remains AND Training Hub is not installed.
	 * The second condition keeps a Training Hub release that does not write the list yet
	 * from losing its data.
	 *
	 * @param bool $training_hub_installed Result of training_hub_installed(), read once by the caller.
	 * @return bool True when the caller may drop the shared tables and their options.
	 */
	public static function release_ownership( bool $training_hub_installed ): bool {
		$remaining = array_values( array_diff( self::owners(), [ self::OWNER_SLUG ] ) );
		if ( [] === $remaining ) {
			delete_option( self::OWNERS_OPTION );
		} else {
			update_option( self::OWNERS_OPTION, $remaining, false );
		}
		return [] === $remaining && ! $training_hub_installed;
	}

	/**
	 * Install schema if needed. Idempotent via dbDelta.
	 *
	 * Called from NativeProvider during activation, and from Plugin::check_database_tables()
	 * as the Native adapter's table-presence check.
	 */
	public static function maybe_install(): void {
		$installed = get_option( self::VERSION_OPTION, '' );

		if ( self::SCHEMA_VERSION === $installed ) {
			return;
		}

		// If a higher version is installed (TH shipped a schema bump we don't know),
		// skip dbDelta — log a notice and exit without writing. Our queries still work.
		// against the superset schema because all bumps are additive.
		if ( '' !== $installed && version_compare( $installed, self::SCHEMA_VERSION, '>' ) ) {
			\DantianCourseCadence\Logger::log_info(
				'SharedClassSchema: skipping dbDelta — installed schema version is ahead of the bundled version.',
				[
					'installed' => $installed,
					'bundled'   => self::SCHEMA_VERSION,
				]
			);
			return;
		}

		self::maybe_migrate_legacy_tables();

		self::install();
		// Autoloaded: is_schema_compatible() reads this row on every admin request.
		update_option( self::VERSION_OPTION, self::SCHEMA_VERSION, true );

		// The schema just changed: drop any cached drift verdict so it is judged afresh.
		delete_option( self::COMPAT_CACHE_KEY );
	}

	/**
	 * Rename legacy `{prefix}tam_*` tables to their `{prefix}dthub_*` names.
	 *
	 * Pre-release builds of this plugin (and Training Hub before its prefix
	 * migration) created the shared tables under the `tam_` prefix. On sites
	 * where Training Hub is installed, TH's own migration performs the rename;
	 * this covers standalone sites where only Course Cadence exists. Runs only
	 * from the version-gated install path (never on the hot path), and never
	 * touches `tam_*` when the `dthub_*` target already exists — in that case
	 * another plugin owns the migration and any remaining legacy tables are
	 * its backup concern.
	 */
	private static function maybe_migrate_legacy_tables(): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- one-shot legacy-prefix migration probe + rename; schema state is invisible to the WP APIs and caching would defeat the probe.
		$target_exists = (bool) $wpdb->get_var(
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::table() ) )
		);
		if ( $target_exists ) {
			return;
		}

		$legacy_classes = $wpdb->prefix . 'tam_classes';
		$legacy_exists  = (bool) $wpdb->get_var(
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $legacy_classes ) )
		);
		if ( ! $legacy_exists ) {
			return;
		}

		$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $legacy_classes, self::table() ) );

		$legacy_members = $wpdb->prefix . 'tam_class_members';
		$members_exist  = (bool) $wpdb->get_var(
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $legacy_members ) )
		);
		if ( $members_exist ) {
			$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $legacy_members, self::members_table() ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

		// Seed the new version option from the legacy one (legacy option kept
		// as a backup, mirroring Training Hub's migration behaviour).
		if ( '' === (string) get_option( self::VERSION_OPTION, '' ) ) {
			$legacy_version = (string) get_option( self::LEGACY_VERSION_OPTION, '' );
			if ( '' !== $legacy_version ) {
				update_option( self::VERSION_OPTION, $legacy_version, true );
			}
		}

		\DantianCourseCadence\Logger::log_info(
			'SharedClassSchema: renamed legacy tam_* shared tables to dthub_*.',
			[ 'members_renamed' => $members_exist ]
		);
	}

	/**
	 * Run dbDelta with the shared schema SQL.
	 *
	 * Identical to DTHUB_Classes::install() — any future change must be
	 * mirrored in TH and vice versa (append-only columns/indexes only).
	 */
	private static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$classes_table = self::table();
		$members_table = self::members_table();
		$charset       = $wpdb->get_charset_collate();

		// Byte-identical to DTHUB_Classes::install() in Training Hub.
		$classes_sql = "CREATE TABLE {$classes_table} (
			id              BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			label           VARCHAR(150) NOT NULL DEFAULT '',
			short_code      VARCHAR(30)  NOT NULL DEFAULT '',
			year_label      VARCHAR(30)  NOT NULL DEFAULT '',
			status          VARCHAR(20)  NOT NULL DEFAULT 'active',
			notes           TEXT         NULL DEFAULT NULL,
			lms_course_ref  BIGINT(20) UNSIGNED NULL DEFAULT NULL,
			created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY idx_status (status),
			KEY idx_year_label (year_label),
			KEY idx_lms_course_ref (lms_course_ref)
		) {$charset};";

		$members_sql = "CREATE TABLE {$members_table} (
			class_id   BIGINT(20) UNSIGNED NOT NULL,
			student_id BIGINT(20) UNSIGNED NOT NULL,
			role       VARCHAR(20)         NOT NULL DEFAULT 'student',
			added_at   DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (class_id, student_id, role),
			KEY idx_student (student_id, role),
			KEY idx_class_role (class_id, role)
		) {$charset};";

		dbDelta( $classes_sql );
		dbDelta( $members_sql );
	}

	/**
	 * Drift-detection circuit breaker. Called from admin_init and before every
	 * class write. Returns true when the schema matches expectations, false when
	 * a destructive (non-additive) column change is detected.
	 *
	 * Known-good columns are the ones Course Cadence queries. If any disappear or
	 * change type in a narrowing way, Course Cadence refuses writes to prevent
	 * data corruption.
	 *
	 * The verdict is cached together with the schema version it was reached under
	 * and is recomputed whenever that version changes (Training Hub migrates the
	 * shared tables on its own load, so no upgrader hook would see it). A
	 * compatible verdict is kept for a day; an incompatible one only briefly, so
	 * a repaired schema is noticed quickly.
	 */
	public static function is_schema_compatible(): bool {
		$version = (string) get_option( self::VERSION_OPTION, '' );
		$cached  = get_option( self::COMPAT_CACHE_KEY );
		if (
			is_array( $cached )
			&& isset( $cached['v'], $cached['ok'], $cached['exp'] )
			&& $version === $cached['v']
			&& (int) $cached['exp'] > time()
		) {
			return (bool) $cached['ok'];
		}

		$compatible = self::schema_matches_expectations();

		// Autoload on: a few bytes read on every admin request, served from alloptions.
		update_option(
			self::COMPAT_CACHE_KEY,
			[
				'v'   => $version,
				'ok'  => $compatible,
				'exp' => time() + ( $compatible ? DAY_IN_SECONDS : 5 * MINUTE_IN_SECONDS ),
			],
			true
		);
		// Drop the transient an earlier build cached the verdict in, if this site still has its row.
		delete_transient( self::LEGACY_COMPAT_TRANSIENT );

		return $compatible;
	}

	/**
	 * Inspect the live dthub_classes columns against the ones Course Cadence queries.
	 *
	 * @return bool True when every expected column is present with a compatible type.
	 */
	private static function schema_matches_expectations(): bool {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- DESCRIBE via %i-only prepare; %i-only trips a false ReplacementsWrongNumber in this WPCS build; table name server-controlled; the verdict is cached by is_schema_compatible().
		$classes_cols = $wpdb->get_results( $wpdb->prepare( 'DESCRIBE %i', self::table() ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( empty( $classes_cols ) ) {
			// Tables not yet created — compatible (will be created on next maybe_install call).
			return true;
		}

		$col_map = array_column( $classes_cols, 'Type', 'Field' );

		$expected = [
			'id'             => 'bigint',
			'label'          => 'varchar',
			'short_code'     => 'varchar',
			'year_label'     => 'varchar',
			'status'         => 'varchar',
			'notes'          => 'text',
			'lms_course_ref' => 'bigint',
			'created_at'     => 'datetime',
			'updated_at'     => 'datetime',
		];

		foreach ( $expected as $col => $type_prefix ) {
			if ( ! isset( $col_map[ $col ] ) ) {
				return false;
			}
			if ( ! str_starts_with( strtolower( $col_map[ $col ] ), $type_prefix ) ) {
				return false;
			}
		}

		return true;
	}
}
