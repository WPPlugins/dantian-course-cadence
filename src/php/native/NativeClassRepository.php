<?php
/**
 * Native Class Repository
 *
 * CRUD operations for the shared `dthub_classes` / `dthub_class_members` tables.
 * Method signatures mirror TAM_Classes in Training Hub to make future
 * consolidation straightforward. Role values use TH's vocabulary
 * ('student' / 'instructor') — the NativeProvider translates 'instructor'
 * ↔ 'trainer' at the provider boundary so TLG internals stay on 'trainer'.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence\Native;

use DantianCourseCadence\CacheService;
use DantianCourseCadence\DateHelper;
use DantianCourseCadence\Logger;
use DantianCourseCadence\Providers\LmsProviderRegistry;
use DantianCourseCadence\SetupProgress;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CRUD operations for the shared dthub_classes and dthub_class_members tables.
 */
final class NativeClassRepository {

	/**
	 * Active class status — the only status that feeds the provider, pickers and dispatch.
	 */
	public const STATUS_ACTIVE = 'active';

	/**
	 * The one non-active status written. Matches Training Hub's vocabulary on the shared table.
	 */
	public const STATUS_ARCHIVED = 'archived';

	/**
	 * Longest class label, in characters: the width of the `label` column (SharedClassSchema).
	 */
	public const LABEL_MAX_LENGTH = 150;

	/**
	 * Legacy spelling Course Cadence used to write; still read as archived, never written.
	 */
	private const LEGACY_STATUS_INACTIVE = 'inactive';

	/**
	 * Member roles whose lists are memoised; forget_class() evicts exactly these.
	 */
	private const MEMO_ROLES = [ 'student', 'instructor' ];

	/**
	 * Memo value standing for "no such class", so a missing row is not re-queried.
	 */
	private const FIND_MISS = [];

	/**
	 * Columns the Classes list reads (NativeClassesListTable and NativeClassesAdminPage::render_list()).
	 * A fixed identifier list: the notes TEXT is not part of the list. Interpolated into SQL, never user input.
	 */
	private const LIST_COLUMNS = 'id, label, short_code, year_label, status, created_at';

	/**
	 * Whether classes are managed by this plugin's native Classes feature.
	 *
	 * True when the active provider is 'native' and Training Hub is not running
	 * on this request, from any folder and whether active here or network-wide
	 * (Training Hub owns the shared tables and UI when present). A pure data
	 * rule with no admin dependencies, safe on the REST and cron paths.
	 */
	public static function is_managed_here(): bool {
		$provider = LmsProviderRegistry::active();
		if ( null === $provider || 'native' !== $provider->get_id() ) {
			return false;
		}
		return ! SharedClassSchema::training_hub_active();
	}

	/**
	 * Normalise a class status to the shared vocabulary.
	 *
	 * 'archived' and the legacy 'inactive' map to 'archived'; every other value is 'active'.
	 *
	 * @param string $status Raw status slug.
	 * @return string 'active' or 'archived'.
	 */
	public static function normalise_status( string $status ): string {
		$status = sanitize_key( $status );
		return ( self::STATUS_ARCHIVED === $status || self::LEGACY_STATUS_INACTIVE === $status )
			? self::STATUS_ARCHIVED
			: self::STATUS_ACTIVE;
	}

	/**
	 * Fully-qualified classes table name.
	 *
	 * @return string
	 */
	public static function table(): string {
		return SharedClassSchema::table();
	}

	/**
	 * Fully-qualified class members table name.
	 *
	 * @return string
	 */
	public static function members_table(): string {
		return SharedClassSchema::members_table();
	}

	/**
	 * Create a new class.
	 *
	 * @param array{label:string,short_code?:string,year_label?:string,status?:string,notes?:string} $data Class data.
	 * @return int|WP_Error Class ID on success, WP_Error on failure.
	 */
	public static function create( array $data ) {
		global $wpdb;

		$label = isset( $data['label'] ) ? sanitize_text_field( (string) $data['label'] ) : '';
		if ( '' === $label ) {
			return self::label_required();
		}
		if ( mb_strlen( $label ) > self::LABEL_MAX_LENGTH ) {
			return self::label_too_long();
		}

		if ( ! SharedClassSchema::is_schema_compatible() ) {
			return self::schema_incompatible();
		}

		$now_utc = DateHelper::get_current_mysql();

		$row = [
			'label'          => $label,
			'short_code'     => isset( $data['short_code'] ) ? self::short_text( $data['short_code'] ) : '',
			'year_label'     => isset( $data['year_label'] ) ? self::short_text( $data['year_label'] ) : '',
			'status'         => isset( $data['status'] ) ? self::normalise_status( (string) $data['status'] ) : self::STATUS_ACTIVE,
			'notes'          => isset( $data['notes'] ) ? wp_kses_post( (string) $data['notes'] ) : null,
			'lms_course_ref' => isset( $data['lms_course_ref'] ) && (int) $data['lms_course_ref'] > 0 ? (int) $data['lms_course_ref'] : null,
			// UTC: the tables are shared with Training Hub, which stores UTC (D0059). Both stamps from one read.
			'created_at'     => $now_utc,
			'updated_at'     => $now_utc,
		];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table; no WP post-type equivalent.
		$ok = $wpdb->insert( self::table(), $row, [ '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' ] );
		if ( false === $ok ) {
			return self::write_failed( 'dhcc_class_insert_failed', __( 'Could not create class.', 'dantian-course-cadence' ) );
		}
		$class_id = (int) $wpdb->insert_id;
		self::forget_class( $class_id );
		self::forget_setup_progress();
		return $class_id;
	}

	/**
	 * Update an existing class.
	 *
	 * A write that changes nothing (0 rows) is a success.
	 *
	 * @param int                  $class_id Class row ID.
	 * @param array<string, mixed> $data Partial update — only supplied fields are written.
	 * @return true|WP_Error True on success; WP_Error for a bad id, an empty label, an
	 *                       incompatible schema or a failed write.
	 */
	public static function update( int $class_id, array $data ) {
		global $wpdb;
		if ( $class_id <= 0 ) {
			return new WP_Error( 'dhcc_class_not_found', __( 'Class not found.', 'dantian-course-cadence' ), [ 'status' => 404 ] );
		}

		if ( ! SharedClassSchema::is_schema_compatible() ) {
			return self::schema_incompatible();
		}

		$update = [];
		$format = [];

		if ( array_key_exists( 'label', $data ) ) {
			$update['label'] = sanitize_text_field( (string) $data['label'] );
			if ( '' === $update['label'] ) {
				return self::label_required();
			}
			if ( mb_strlen( $update['label'] ) > self::LABEL_MAX_LENGTH ) {
				return self::label_too_long();
			}
			$format[] = '%s';
		}
		if ( array_key_exists( 'short_code', $data ) ) {
			$update['short_code'] = self::short_text( $data['short_code'] );
			$format[]             = '%s';
		}
		if ( array_key_exists( 'year_label', $data ) ) {
			$update['year_label'] = self::short_text( $data['year_label'] );
			$format[]             = '%s';
		}
		if ( array_key_exists( 'status', $data ) ) {
			$update['status'] = self::normalise_status( (string) $data['status'] );
			$format[]         = '%s';
		}
		if ( array_key_exists( 'notes', $data ) ) {
			$update['notes'] = wp_kses_post( (string) $data['notes'] );
			$format[]        = '%s';
		}

		if ( empty( $update ) ) {
			return true;
		}

		$update['updated_at'] = DateHelper::get_current_mysql(); // UTC, as the shared table stores it (D0059).
		$format[]             = '%s';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; no post-type equivalent.
		$result = $wpdb->update( self::table(), $update, [ 'id' => $class_id ], $format, [ '%d' ] );
		if ( false === $result ) {
			return self::write_failed( 'dhcc_class_update_failed', __( 'Could not save class.', 'dantian-course-cadence' ) );
		}
		self::forget_class( $class_id );
		return true;
	}

	/**
	 * Delete every membership row of a class.
	 *
	 * The class-delete cascade (NativeClassService::delete_class_and_content()) calls this
	 * before delete_class_row(), so a class row is never removed while it still has members.
	 *
	 * @param int $class_id Class row ID.
	 * @return int|false Membership rows removed, false on failure.
	 */
	public static function delete_members_of_class( int $class_id ): int|false {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write; the class's memoised reads are evicted below.
		$result = $wpdb->delete( self::members_table(), [ 'class_id' => $class_id ], [ '%d' ] );
		if ( false === $result ) {
			return false;
		}
		self::forget_class( $class_id );
		return (int) $result;
	}

	/**
	 * Delete a class row.
	 *
	 * @param int $class_id Class row ID.
	 * @return bool True when the delete ran (whether or not a row matched), false on failure.
	 */
	public static function delete_class_row( int $class_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write; the class's memoised reads are evicted below.
		if ( false === $wpdb->delete( self::table(), [ 'id' => $class_id ], [ '%d' ] ) ) {
			return false;
		}
		self::forget_class( $class_id );
		self::forget_setup_progress();
		return true;
	}

	/**
	 * Forget the memoised setup checklist: whether any class exists is one of its steps.
	 *
	 * Only a loaded SetupProgress can hold a memo, so an unloaded one needs nothing.
	 *
	 * @return void
	 */
	private static function forget_setup_progress(): void {
		if ( class_exists( SetupProgress::class, false ) ) {
			SetupProgress::flush();
		}
	}

	/**
	 * Drop every memoised read of one class: its row and its member lists, all and active only.
	 *
	 * Called after each successful repository write, so a read later in the same request
	 * sees the write.
	 *
	 * @param int $class_id Class row ID.
	 * @return void
	 */
	private static function forget_class( int $class_id ): void {
		wp_cache_delete( 'find_' . $class_id, CacheService::NATIVE_GROUP );
		foreach ( self::MEMO_ROLES as $role ) {
			wp_cache_delete( 'members_' . $class_id . '_' . $role, CacheService::NATIVE_GROUP );
			wp_cache_delete( 'active_' . $class_id . '_' . $role, CacheService::NATIVE_GROUP );
		}
	}

	/**
	 * Sanitise a short class field (short code, year label) and cut it to its VARCHAR(30) column.
	 *
	 * Cuts by character, as the column and the form's maxlength count, so a multi-byte
	 * character is never split into an invalid string the database would refuse.
	 *
	 * @param mixed $value Raw field value.
	 * @return string At most 30 characters.
	 */
	private static function short_text( $value ): string {
		return mb_substr( sanitize_text_field( (string) $value ), 0, 30 );
	}

	/**
	 * The error for a missing or empty class label.
	 *
	 * @return WP_Error
	 */
	private static function label_required(): WP_Error {
		return new WP_Error( 'dhcc_class_label_required', __( 'Class label is required.', 'dantian-course-cadence' ), [ 'status' => 400 ] );
	}

	/**
	 * The error for a class label longer than the column holds.
	 *
	 * @return WP_Error
	 */
	private static function label_too_long(): WP_Error {
		return new WP_Error(
			'dhcc_class_label_too_long',
			sprintf(
				/* translators: %d: the longest class label, in characters. */
				__( 'The class label can be at most %d characters.', 'dantian-course-cadence' ),
				self::LABEL_MAX_LENGTH
			),
			[ 'status' => 400 ]
		);
	}

	/**
	 * The error for a class write refused because the shared schema is not compatible.
	 *
	 * @return WP_Error
	 */
	private static function schema_incompatible(): WP_Error {
		return new WP_Error( 'dhcc_schema_incompatible', __( 'The shared class schema appears incompatible. Class writes are paused to prevent data corruption.', 'dantian-course-cadence' ), [ 'status' => 500 ] );
	}

	/**
	 * The error for a class write the database refused.
	 *
	 * The database's reason goes to the debug log (when WP_DEBUG and WP_DEBUG_LOG are on), never to
	 * the caller: a REST client or the admin notice gets only the translated summary.
	 *
	 * @param string $code    Error code.
	 * @param string $message Translated summary of what failed.
	 * @return WP_Error
	 */
	private static function write_failed( string $code, string $message ): WP_Error {
		global $wpdb;
		$detail = (string) $wpdb->last_error;
		if ( '' !== $detail ) {
			Logger::log_error(
				'Class write failed',
				[
					'code'  => $code,
					'error' => $detail,
				]
			);
		}
		return new WP_Error( $code, $message, [ 'status' => 500 ] );
	}

	/**
	 * Find a class by ID.
	 *
	 * Memoised for the request in CacheService::NATIVE_GROUP, a miss included; every
	 * repository write evicts the class's entry.
	 *
	 * @param int $class_id Class row ID.
	 * @return array<string,mixed>|null Row data or null if not found.
	 */
	public static function find( int $class_id ): ?array {
		global $wpdb;
		if ( $class_id <= 0 ) {
			return null;
		}
		$key    = 'find_' . $class_id;
		$cached = wp_cache_get( $key, CacheService::NATIVE_GROUP, false, $found );
		if ( $found && is_array( $cached ) ) {
			return self::FIND_MISS === $cached ? null : $cached;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d LIMIT 1', self::table(), $class_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table; no WP post-type equivalent. Memoised in CacheService::NATIVE_GROUP.
		$row = is_array( $row ) ? $row : null;
		wp_cache_set( $key, $row ?? self::FIND_MISS, CacheService::NATIVE_GROUP );
		return $row;
	}

	/**
	 * Find an active class by its exact label (case-insensitive).
	 *
	 * Used to detect a same-label active class before create, so the caller can
	 * warn rather than silently produce an indistinguishable duplicate (FR-2).
	 *
	 * @param string $label      Class label to match.
	 * @param int    $exclude_id Optional. A class to leave out: the one being renamed or restored.
	 * @return array<string,mixed>|null First matching active row, or null if none found.
	 */
	public static function find_by_label( string $label, int $exclude_id = 0 ): ?array {
		global $wpdb;
		$label = sanitize_text_field( $label );
		if ( '' === $label ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE LOWER(label) = LOWER(%s) AND status = %s AND id <> %d LIMIT 1', self::table(), $label, 'active', $exclude_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; no WP post-type equivalent.
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Whether a change could give two active classes one label: a new label, or an archived class made active.
	 *
	 * Resaving an active class under the label it already has is not asked about again.
	 *
	 * @param array<string,mixed> $existing Stored class row.
	 * @param array<string,mixed> $change   Changed fields; an absent one keeps its stored value.
	 * @return bool
	 */
	public static function would_share_label( array $existing, array $change ): bool {
		$was_active = self::STATUS_ACTIVE === self::normalise_status( (string) $existing['status'] );
		$is_active  = isset( $change['status'] ) ? self::STATUS_ACTIVE === self::normalise_status( (string) $change['status'] ) : $was_active;
		$label      = (string) ( $change['label'] ?? $existing['label'] );
		return $is_active && ( ! $was_active || $label !== (string) $existing['label'] );
	}

	/**
	 * Find all active classes ordered alphabetically.
	 *
	 * @return array<int, array<string,mixed>>
	 */
	public static function find_all_active(): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status = %s ORDER BY label ASC', self::table(), 'active' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; no WP post-type equivalent.
		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Find the active classes a user belongs to in one role, ordered alphabetically.
	 *
	 * One reverse query over the members table (idx_student) joined to the active classes, in
	 * find_all_active()'s order. Each row primes find()'s memo; the list itself is not memoised,
	 * because it is the enrolment authority and must reflect every write.
	 *
	 * @param int    $user_id WP user ID.
	 * @param string $role    'student' (default) or 'instructor'.
	 * @return array<int, array<string,mixed>>
	 */
	public static function find_active_classes_for_member( int $user_id, string $role = 'student' ): array {
		global $wpdb;
		if ( $user_id <= 0 ) {
			return [];
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT c.* FROM %i m JOIN %i c ON c.id = m.class_id WHERE m.student_id = %d AND m.role = %s AND c.status = %s ORDER BY c.label ASC', self::members_table(), self::table(), $user_id, $role, self::STATUS_ACTIVE ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; the enrolment authority is read fresh, each row primes find()'s memo.
		$rows = is_array( $rows ) ? $rows : [];
		foreach ( $rows as $row ) {
			wp_cache_set( 'find_' . (int) $row['id'], $row, CacheService::NATIVE_GROUP );
		}
		return $rows;
	}

	/**
	 * Find classes by status view, ordered alphabetically.
	 *
	 * Rows carry only the list columns (LIST_COLUMNS); use find() for the full row.
	 *
	 * @param string $status 'active' (default), 'archived' (archived plus legacy inactive) or 'all'.
	 * @return array<int, array<string,mixed>>
	 */
	public static function find_all( string $status = self::STATUS_ACTIVE ): array {
		global $wpdb;
		$columns = self::LIST_COLUMNS;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- $columns is the fixed LIST_COLUMNS identifier list; table bound via %i; custom table, no WP post-type equivalent.
		if ( 'all' === $status ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$columns} FROM %i ORDER BY label ASC", self::table() ), ARRAY_A );
		} elseif ( self::STATUS_ARCHIVED === $status ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$columns} FROM %i WHERE status IN (%s, %s) ORDER BY label ASC", self::table(), self::STATUS_ARCHIVED, self::LEGACY_STATUS_INACTIVE ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$columns} FROM %i WHERE status = %s ORDER BY label ASC", self::table(), self::STATUS_ACTIVE ), ARRAY_A );
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Count classes per status view (for the Active / Archived / All list filters).
	 *
	 * @return array{active:int,archived:int,all:int}
	 */
	public static function count_by_status(): array {
		global $wpdb;
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS cnt FROM %i GROUP BY status', self::table() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; no WP post-type equivalent.
		$counts = [
			'active'   => 0,
			'archived' => 0,
			'all'      => 0,
		];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$n = (int) $row['cnt'];
			if ( self::STATUS_ACTIVE === $row['status'] ) {
				$counts['active'] += $n;
			} elseif ( self::STATUS_ARCHIVED === $row['status'] || self::LEGACY_STATUS_INACTIVE === $row['status'] ) {
				$counts['archived'] += $n;
			}
			$counts['all'] += $n;
		}
		return $counts;
	}

	/**
	 * Whether at least one class exists, in any status.
	 *
	 * Same answer as count_by_status()['all'] > 0 without the GROUP BY.
	 *
	 * @return bool
	 */
	public static function has_any(): bool {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table existence probe; read fresh, as count_by_status() was.
	}

	/**
	 * Add a member to a class. Idempotent — duplicate (class_id, student_id, role) is a no-op.
	 *
	 * @param int    $class_id   Class row ID.
	 * @param int    $student_id WP user ID.
	 * @param string $role       'student' or 'instructor' (TH vocabulary; see plan § 8.5).
	 * @return int|false Rows inserted (1 for a new membership, 0 when already a member), false on failure.
	 */
	public static function add_member( int $class_id, int $student_id, string $role = 'student' ): int|false {
		global $wpdb;
		if ( ! $class_id || ! $student_id ) {
			return false;
		}

		if ( ! SharedClassSchema::is_schema_compatible() ) {
			return false;
		}

		$role = in_array( $role, [ 'student', 'instructor' ], true ) ? $role : 'student';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; write-path; caching not applicable.
		$result = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (class_id, student_id, role, added_at) VALUES (%d, %d, %s, %s)',
				self::members_table(),
				$class_id,
				$student_id,
				$role,
				DateHelper::get_current_mysql() // UTC, as the shared table stores it (D0059).
			)
		);
		if ( false === $result ) {
			return false;
		}
		self::forget_class( $class_id );
		return (int) $result;
	}

	/**
	 * Remove a member from a class.
	 *
	 * @param int         $class_id   Class row ID.
	 * @param int         $student_id WP user ID.
	 * @param string|null $role       Optional. 'student' or 'instructor'. When provided, removes only that role.
	 * @return int|false Membership rows removed (0 when the user was not a member), false on failure.
	 */
	public static function remove_member( int $class_id, int $student_id, ?string $role = null ): int|false {
		global $wpdb;
		if ( ! $class_id || ! $student_id ) {
			return false;
		}

		if ( ! SharedClassSchema::is_schema_compatible() ) {
			return false;
		}

		$where        = [
			'class_id'   => $class_id,
			'student_id' => $student_id,
		];
		$where_format = [ '%d', '%d' ];

		if ( null !== $role && in_array( $role, [ 'student', 'instructor' ], true ) ) {
			$where['role']  = $role;
			$where_format[] = '%s';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$result = $wpdb->delete( self::members_table(), $where, $where_format );
		if ( false === $result ) {
			return false;
		}
		self::forget_class( $class_id );
		return (int) $result;
	}

	/**
	 * Delete every membership row of one user, across all classes (the privacy eraser).
	 *
	 * Reads the user's class ids first, so each affected class's memoised reads are evicted
	 * and a later read in the same request does not still list the erased user.
	 *
	 * @param int $student_id WP user ID.
	 * @return int|false Membership rows removed, false on failure.
	 */
	public static function delete_memberships_of_user( int $student_id ): int|false {
		global $wpdb;
		if ( $student_id <= 0 ) {
			return 0;
		}
		$class_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT class_id FROM %i WHERE student_id = %d', self::members_table(), $student_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; erasure path, reads the classes whose memo the delete below must evict.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write; the affected classes' memoised reads are evicted below.
		$result = $wpdb->delete( self::members_table(), [ 'student_id' => $student_id ], [ '%d' ] );
		if ( false === $result ) {
			return false;
		}
		foreach ( is_array( $class_ids ) ? $class_ids : [] as $class_id ) {
			self::forget_class( (int) $class_id );
		}
		return (int) $result;
	}

	/**
	 * Get member IDs for a class filtered by role.
	 *
	 * @param int    $class_id Class row ID.
	 * @param string $role     'student' or 'instructor'.
	 * @return array<int> WP user IDs.
	 */
	public static function get_member_ids( int $class_id, string $role ): array {
		global $wpdb;
		if ( ! $class_id ) {
			return [];
		}
		$key  = 'members_' . $class_id . '_' . $role;
		$memo = in_array( $role, self::MEMO_ROLES, true );
		if ( $memo ) {
			$cached = wp_cache_get( $key, CacheService::NATIVE_GROUP, false, $found );
			if ( $found && is_array( $cached ) ) {
				return $cached;
			}
		}
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT student_id FROM %i WHERE class_id = %d AND role = %s', self::members_table(), $class_id, $role ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table; no WP post-type equivalent. Memoised in CacheService::NATIVE_GROUP.
		$ids = array_map( 'absint', is_array( $ids ) ? $ids : [] );
		if ( $memo ) {
			wp_cache_set( $key, $ids, CacheService::NATIVE_GROUP );
		}
		return $ids;
	}

	/**
	 * Get member IDs for a class filtered by role, only while the class is active.
	 *
	 * The provider reads membership through this: an archived class enrolls no
	 * students and makes no one its trainer. get_member_ids() still lists an
	 * archived class's members for the admin and REST member views.
	 *
	 * @param int    $class_id Class row ID.
	 * @param string $role     'student' or 'instructor'.
	 * @return array<int> WP user IDs; empty when the class is archived or missing.
	 */
	public static function get_active_member_ids( int $class_id, string $role ): array {
		global $wpdb;
		if ( ! $class_id ) {
			return [];
		}
		$key  = 'active_' . $class_id . '_' . $role;
		$memo = in_array( $role, self::MEMO_ROLES, true );
		if ( $memo ) {
			$cached = wp_cache_get( $key, CacheService::NATIVE_GROUP, false, $found );
			if ( $found && is_array( $cached ) ) {
				return $cached;
			}
		}
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT m.student_id FROM %i m JOIN %i c ON c.id = m.class_id WHERE m.class_id = %d AND m.role = %s AND c.status = %s', self::members_table(), self::table(), $class_id, $role, self::STATUS_ACTIVE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table; no WP post-type equivalent. Memoised in CacheService::NATIVE_GROUP.
		$ids = array_map( 'absint', is_array( $ids ) ? $ids : [] );
		if ( $memo ) {
			wp_cache_set( $key, $ids, CacheService::NATIVE_GROUP );
		}
		return $ids;
	}

	/**
	 * Memoise the active member lists of many classes in one query.
	 *
	 * Fills exactly the memo keys get_active_member_ids() reads, for every memoised role, so a
	 * loop over classes costs one member query instead of two per class. Empty lists are memoised
	 * too: an archived or missing class lists no one, as get_active_member_ids() would answer.
	 * Classes already memoised are left as they are.
	 *
	 * @param array<int> $class_ids Class row IDs.
	 * @return void
	 */
	public static function prime_active_members( array $class_ids ): void {
		global $wpdb;
		$wanted = [];
		foreach ( array_unique( array_filter( array_map( 'absint', $class_ids ) ) ) as $class_id ) {
			foreach ( self::MEMO_ROLES as $role ) {
				wp_cache_get( 'active_' . $class_id . '_' . $role, CacheService::NATIVE_GROUP, false, $found );
				if ( ! $found ) {
					$wanted[ $class_id ] = true;
					break;
				}
			}
		}
		if ( empty( $wanted ) ) {
			return;
		}
		$wanted_ids   = array_keys( $wanted );
		$lists        = [];
		$id_holders   = implode( ',', array_fill( 0, count( $wanted_ids ), '%d' ) );
		$role_holders = implode( ',', array_fill( 0, count( self::MEMO_ROLES ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read; tables via %i, dynamic IN lists via placeholders. Memoised in CacheService::NATIVE_GROUP.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.class_id, m.role, m.student_id FROM %i m JOIN %i c ON c.id = m.class_id WHERE c.status = %s AND m.role IN ( $role_holders ) AND m.class_id IN ( $id_holders )",
				...array_merge( [ self::members_table(), self::table(), self::STATUS_ACTIVE ], self::MEMO_ROLES, $wanted_ids )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$lists[ (int) $row['class_id'] ][ (string) $row['role'] ][] = absint( $row['student_id'] );
		}
		foreach ( $wanted_ids as $class_id ) {
			foreach ( self::MEMO_ROLES as $role ) {
				wp_cache_set( 'active_' . $class_id . '_' . $role, $lists[ $class_id ][ $role ] ?? [], CacheService::NATIVE_GROUP );
			}
		}
	}

	/**
	 * Get enrollment date (added_at) for a student in a class.
	 *
	 * `added_at` is stored in UTC (the table is shared with Training Hub, D0059) but the provider seam
	 * promises the SITE-LOCAL clock (LmsProviderInterface::get_enrollment_date()), so the value is
	 * converted here, once, and every rolling-week consumer stays on one clock.
	 *
	 * @param int $class_id   Class row ID.
	 * @param int $student_id WP user ID.
	 * @return string|null Site-local MySQL DATETIME string or null.
	 */
	public static function get_enrollment_date( int $class_id, int $student_id ): ?string {
		$utc = self::get_enrollment_date_gmt( $class_id, $student_id );
		return null === $utc ? null : DateHelper::utc_to_site_local( $utc );
	}

	/**
	 * Get the enrollment instant (added_at) for a student in a class, exactly as stored: UTC.
	 *
	 * For a caller that needs the instant itself rather than a wall clock. A site-local string is
	 * ambiguous for one hour a year, when DST ends and the local hour repeats, so converting it back
	 * to UTC can name the wrong pass (EnrollmentService::reset_ledger_on_rolling_reenrolment()).
	 *
	 * @param int $class_id   Class row ID.
	 * @param int $student_id WP user ID.
	 * @return string|null UTC MySQL DATETIME string or null.
	 */
	public static function get_enrollment_date_gmt( int $class_id, int $student_id ): ?string {
		global $wpdb;
		if ( ! $class_id || ! $student_id ) {
			return null;
		}
		$date = $wpdb->get_var( $wpdb->prepare( 'SELECT added_at FROM %i WHERE class_id = %d AND student_id = %d LIMIT 1', self::members_table(), $class_id, $student_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; no WP post-type equivalent.
		return is_string( $date ) ? $date : null;
	}

	/**
	 * Batch variant of get_enrollment_date(): map of student_id => enrollment date
	 * (added_at) for the supplied students in a class, in a single query. Site-local, like the
	 * single read: the stored UTC value is converted per student.
	 *
	 * @param int   $class_id    Class row ID.
	 * @param int[] $student_ids WP user IDs.
	 * @return array<int, string> Map of student_id => site-local MySQL DATETIME. Students with no row are omitted.
	 */
	public static function get_enrollment_dates( int $class_id, array $student_ids ): array {
		global $wpdb;
		$student_ids = array_values( array_unique( array_filter( array_map( 'absint', $student_ids ) ) ) );
		if ( ! $class_id || empty( $student_ids ) ) {
			return [];
		}
		$placeholders = implode( ',', array_fill( 0, count( $student_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read; table via %i, class + dynamic IN list via placeholders.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT student_id, added_at FROM %i WHERE class_id = %d AND student_id IN ( $placeholders )",
				...array_merge( [ self::members_table(), $class_id ], $student_ids )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$map = [];
		foreach ( (array) $rows as $row ) {
			$map[ (int) $row['student_id'] ] = DateHelper::utc_to_site_local( (string) $row['added_at'] );
		}
		return $map;
	}

	/**
	 * Check if a student is enrolled in a class (any role).
	 *
	 * @param int $class_id   Class row ID.
	 * @param int $student_id WP user ID.
	 * @return bool True if a member row exists.
	 */
	public static function has_member( int $class_id, int $student_id ): bool {
		global $wpdb;
		if ( ! $class_id || ! $student_id ) {
			return false;
		}
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE class_id = %d AND student_id = %d LIMIT 1', self::members_table(), $class_id, $student_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; no WP post-type equivalent.
	}

	/**
	 * Batch form of is_instructor_in_any_class(): which of the given users are instructors
	 * in at least one active class, in a single query.
	 *
	 * @param int[] $user_ids WP user IDs.
	 * @return int[] The subset that are instructors in an active class.
	 */
	public static function instructor_ids_among( array $user_ids ): array {
		global $wpdb;
		$user_ids = array_values( array_unique( array_filter( array_map( 'absint', $user_ids ) ) ) );
		if ( empty( $user_ids ) ) {
			return [];
		}
		$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read; tables via %i, dynamic IN list via placeholders.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT m.student_id FROM %i m JOIN %i c ON c.id = m.class_id WHERE m.role = %s AND c.status = %s AND m.student_id IN ( $placeholders )",
				...array_merge( [ self::members_table(), self::table(), 'instructor', 'active' ], $user_ids )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Check if the user holds the instructor role in any active class.
	 *
	 * @param int $student_id WP user ID.
	 * @return bool True if the user is an instructor in at least one active class.
	 */
	public static function is_instructor_in_any_class( int $student_id ): bool {
		global $wpdb;
		if ( ! $student_id ) {
			return false;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Custom table; no WP post-type equivalent; $sql is the result of $wpdb->prepare() above.
		$sql = $wpdb->prepare(
			'SELECT 1 FROM %i m JOIN %i c ON c.id = m.class_id WHERE m.student_id = %d AND m.role = %s AND c.status = %s LIMIT 1',
			self::members_table(),
			self::table(),
			$student_id,
			'instructor',
			'active'
		);
		return (bool) $wpdb->get_var( $sql );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
	}
}
