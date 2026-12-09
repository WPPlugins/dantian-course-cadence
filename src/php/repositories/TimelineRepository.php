<?php
/**
 * Repository responsible for interacting with the timelines table.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

use DantianCourseCadence\Providers\LmsProviderRegistry;
use DateTime;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Timeline repository.
 */
final class TimelineRepository {
	/**
	 * Autoloaded flag: '1' while timelines without a provider (pre-DB-v8 rows) wait to be stamped,
	 * '' when none do. Kept present when empty, so the check is served from alloptions.
	 *
	 * @var string
	 */
	public const PROVIDER_BACKFILL_OPTION = 'dhcc_timeline_provider_backfill';

	/**
	 * Width of the dhcc_timelines.provider column.
	 *
	 * @var int
	 */
	private const PROVIDER_MAX_LENGTH = 32;

	/**
	 * Whether this request already logged a failed backfill (the flag stays set; it retries).
	 *
	 * @var bool
	 */
	private static bool $backfill_failure_logged = false;

	/**
	 * Table name.
	 *
	 * @var string
	 */
	private string $table_name;

	/**
	 * Initialize repository table references.
	 */
	public function __construct() {
		$this->table_name = DatabaseHelper::sanitize_table_name( DatabaseHelper::get_timelines_table() );
	}

	/**
	 * The id timelines are stamped with and scoped to: the active LMS provider's.
	 *
	 * A course id is unique only within its provider (Native class N and Tutor course N share the
	 * number), so a timeline belongs to (course_id, provider). Empty when no provider is
	 * registered yet (before plugins_loaded 18).
	 *
	 * @return string Provider id, or '' when none is active.
	 */
	public static function active_provider_id(): string {
		$provider = LmsProviderRegistry::active();
		if ( null === $provider ) {
			return '';
		}

		return substr( sanitize_key( $provider->get_id() ), 0, self::PROVIDER_MAX_LENGTH );
	}

	/**
	 * Give every timeline without a provider (provider '') the given provider.
	 *
	 * The DB v8 backfill: rows written before the provider column existed belong to the provider
	 * that was active then, which is the one active now.
	 *
	 * @param string $provider Provider id to stamp.
	 * @return bool True on success (including nothing to stamp); false on a DB error.
	 */
	public function stamp_unowned_timelines( string $provider ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write; one-time DB v8 backfill.
		$result = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET provider = %s WHERE provider = %s', $this->table_name, $provider, '' ) );
		if ( false === $result ) {
			return false;
		}

		if ( $result > 0 ) {
			CacheService::bump_timeline_cache_version();
		}

		return true;
	}

	/**
	 * The provider this read or write is scoped to, after any pending DB v8 backfill.
	 *
	 * The upgrade usually runs before the provider registry is filled, so it leaves the backfill
	 * pending; the first timeline read or write that knows its provider stamps those rows first,
	 * so a pre-v8 timeline is never hidden from its own course. A failed stamp stays pending and
	 * is retried on every later read; it is logged once per request, not once per read.
	 *
	 * Every SQL read that scopes dhcc_timelines by course (here and in the readers that join it)
	 * takes its provider from here.
	 *
	 * @return string Provider id, or '' when none is active.
	 */
	public static function scoped_provider_id(): string {
		$provider = self::active_provider_id();

		if ( '' !== $provider && '1' === (string) get_option( self::PROVIDER_BACKFILL_OPTION, '' ) ) {
			if ( ( new self() )->stamp_unowned_timelines( $provider ) ) {
				update_option( self::PROVIDER_BACKFILL_OPTION, '', true );
			} elseif ( ! self::$backfill_failure_logged && class_exists( Logger::class ) ) {
				self::$backfill_failure_logged = true;
				Logger::log_error( 'Timeline provider backfill failed; it will be retried', [ 'provider' => $provider ] );
			}
		}

		return $provider;
	}

	/**
	 * Insert a timeline row, stamped with the active provider.
	 *
	 * @param array $data Timeline fields.
	 * @return int Inserted timeline ID.
	 */
	public function create_timeline( array $data ): int {
		$data             = $this->normalize_data( $data );
		$data['provider'] = self::scoped_provider_id();

		if ( '' === $data['provider'] ) {
			// Written before any provider is known: leave it for the backfill to stamp.
			update_option( self::PROVIDER_BACKFILL_OPTION, '1', true );
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom plugin table write; not available via WP_Query.
		$wpdb->insert( $this->table_name, $data, [ '%d', '%s', '%s', '%s', '%s', '%s' ] );
		// Read before the invalidation: it can write an option row, which moves insert_id.
		$timeline_id = (int) $wpdb->insert_id;

		// Every timeline write invalidates the timeline-derived caches (single + batch keys).
		CacheService::bump_timeline_cache_version();

		return $timeline_id;
	}

	/**
	 * Update a timeline row.
	 *
	 * @param int   $timeline_id Timeline ID.
	 * @param array $data        Timeline fields.
	 * @return bool True on success, including a no-op write (0 rows changed); false on a DB error.
	 */
	public function update_timeline( int $timeline_id, array $data ): bool {
		[ $data, $formats ] = $this->normalize_update( $data );

		// Nothing to write: succeed without a query or a cache bump.
		if ( empty( $data ) ) {
			return true;
		}

		global $wpdb;
		// wpdb::update() returns false on error, else the affected-row count (0 for an unchanged row).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write; not available via WP_Query.
		$result = false !== $wpdb->update( $this->table_name, $data, [ 'id' => $timeline_id ], $formats, [ '%d' ] );

		// Bump regardless of the result: a failed/no-op write costs only a cache refill.
		CacheService::bump_timeline_cache_version();

		return $result;
	}

	/**
	 * Count timelines per course in one grouped query.
	 *
	 * @param int[] $course_ids Course IDs to count for.
	 * @return array<int,int> Map of course_id => timeline count; courses with none are omitted.
	 */
	public function count_by_courses( array $course_ids ): array {
		$course_ids = array_values( array_unique( array_map( 'intval', $course_ids ) ) );
		if ( empty( $course_ids ) ) {
			return [];
		}

		$placeholders = implode( ',', array_fill( 0, count( $course_ids ), '%d' ) );
		$provider     = self::scoped_provider_id();

		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; table via %i, dynamic IN list via %d placeholders generated from integer IDs; a list-display count, so no caching.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT course_id, COUNT(*) AS cnt FROM %i WHERE course_id IN ( $placeholders ) AND provider = %s GROUP BY course_id",
				...array_merge( [ $this->table_name ], $course_ids, [ $provider ] )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$counts = [];
		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row['course_id'] ] = (int) $row['cnt'];
		}

		return $counts;
	}

	/**
	 * Retrieve all timelines for a course.
	 *
	 * Ordered earliest start first, lowest id first among equal starts — the one
	 * ordering the "which timeline is active" rule depends on (see
	 * get_active_timelines_for_courses(), which applies the identical tie-break).
	 *
	 * Scoped to the active provider: another provider's course with the same id is not this course.
	 *
	 * @param int $course_id Course ID.
	 * @return array Timeline rows.
	 */
	public function get_by_course( int $course_id ): array {
		$provider = self::scoped_provider_id();

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; not available via WP_Query, caching at the service layer.
		$result = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE course_id = %d AND provider = %s ORDER BY start_date ASC, id ASC',
				$this->table_name,
				$course_id,
				$provider
			),
			ARRAY_A
		);

		return $result;
	}

	/**
	 * Retrieve a timeline by ID.
	 *
	 * @param int $timeline_id Timeline ID.
	 * @return array|null Timeline row or null.
	 */
	public function get_by_id( int $timeline_id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; not available via WP_Query, caching at the service layer.
		$result = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d LIMIT 1',
				$this->table_name,
				$timeline_id
			),
			ARRAY_A
		);

		return ! empty( $result ) ? $result : null;
	}

	/**
	 * Batch-load timelines by ID in one query (admin list context resolution).
	 *
	 * @param int[] $timeline_ids Timeline IDs.
	 * @return array<int, array<string, mixed>> Timeline rows keyed by timeline ID; unknown IDs are absent.
	 */
	public function get_by_ids( array $timeline_ids ): array {
		$timeline_ids = array_values( array_unique( array_filter( array_map( 'absint', $timeline_ids ) ) ) );
		if ( empty( $timeline_ids ) ) {
			return [];
		}

		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $timeline_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; table via %i, IN list is a generated %d set splatted to match; caching at the service layer.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE id IN ({$placeholders})",
				$this->table_name,
				...$timeline_ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$by_id = [];
		foreach ( $rows as $row ) {
			$by_id[ (int) $row['id'] ] = $row;
		}
		return $by_id;
	}

	/**
	 * Delete a timeline row.
	 *
	 * @param int $timeline_id Timeline ID.
	 * @return bool True on success, false otherwise.
	 */
	public function delete_timeline( int $timeline_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write; not available via WP_Query.
		$result = (bool) $wpdb->delete( $this->table_name, [ 'id' => $timeline_id ], [ '%d' ] );

		CacheService::bump_timeline_cache_version();

		return $result;
	}

	/**
	 * Return course IDs (from the given set) that have at least one timeline row.
	 *
	 * @param int[] $course_ids Course IDs to check.
	 * @return int[] Course IDs with timelines.
	 */
	public function get_course_ids_with_timelines( array $course_ids ): array {
		if ( empty( $course_ids ) ) {
			return [];
		}

		$placeholders = implode( ',', array_fill( 0, count( $course_ids ), '%d' ) );
		$provider     = self::scoped_provider_id();

		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; table via %i, dynamic IN list via %d placeholders generated from integer IDs; caching at the service layer.
		$results = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT course_id FROM %i WHERE course_id IN ( $placeholders ) AND provider = %s",
				...array_merge( [ $this->table_name ], $course_ids, [ $provider ] )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( 'intval', $results );
	}

	/**
	 * Returns the active timeline for each of the supplied course IDs.
	 *
	 * The batched counterpart to TimelineService::get_active_timeline() and it applies
	 * the SAME rule, so every read site agrees: calendar DATES compared in the site-local
	 * clock (time of day ignored), a timeline is active from its start date through its
	 * end date INCLUSIVE, and when several overlap the earliest start wins (lowest id
	 * among equal starts). The reference datetime is reduced to its site-local day, then
	 * widened to that day's 00:00:00..23:59:59 so the stored datetime columns compare as dates.
	 *
	 * @since 1.0.0
	 * @param int[]       $course_ids     Array of course IDs to look up.
	 * @param string|null $reference_date Optional reference datetime (Y-m-d H:i:s). Defaults to now (site-local).
	 * @return array<int, array> Map of course_id => timeline row array. Courses with no active timeline are omitted.
	 */
	public function get_active_timelines_for_courses( array $course_ids, ?string $reference_date = null ): array {
		if ( empty( $course_ids ) ) {
			return [];
		}

		// Reduce the reference to its site-local calendar day (mirrors TimelineService::find_active_timeline()).
		$ref_day      = ( new DateTime( $reference_date ?? current_time( 'mysql' ) ) )->format( 'Y-m-d' );
		$day_start    = $ref_day . ' 00:00:00';
		$day_end      = $ref_day . ' 23:59:59';
		$placeholders = implode( ',', array_fill( 0, count( $course_ids ), '%d' ) );
		$provider     = self::scoped_provider_id();

		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; table via %i, dynamic IN list + dates via placeholders; caching at the service layer.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE course_id IN ( $placeholders ) AND provider = %s AND start_date <= %s AND end_date >= %s ORDER BY start_date ASC, id ASC",
				...array_merge( [ $this->table_name ], $course_ids, [ $provider, $day_end, $day_start ] )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! $rows ) {
			return [];
		}

		// ORDER BY start_date ASC, id ASC → the first row seen per course is its active timeline.
		$map = [];
		foreach ( $rows as $row ) {
			$cid = (int) $row['course_id'];
			if ( ! isset( $map[ $cid ] ) ) {
				$map[ $cid ] = $row;
			}
		}

		return $map;
	}

	/**
	 * Returns the earliest not-yet-started (upcoming) timeline for each supplied course.
	 *
	 * The batched counterpart to TimelineService::get_upcoming_timeline(): one query for
	 * the whole set, returning the timeline with the earliest start_date strictly after
	 * the reference time for each course. Courses with no upcoming timeline are omitted.
	 *
	 * @since 1.0.0
	 * @param int[]       $course_ids     Array of course IDs to look up.
	 * @param string|null $reference_date Optional reference datetime (Y-m-d H:i:s). Defaults to now.
	 * @return array<int, array> Map of course_id => timeline row array. Courses with no upcoming timeline are omitted.
	 */
	public function get_upcoming_timelines_for_courses( array $course_ids, ?string $reference_date = null ): array {
		if ( empty( $course_ids ) ) {
			return [];
		}

		$ref          = $reference_date ?? current_time( 'mysql' );
		$placeholders = implode( ',', array_fill( 0, count( $course_ids ), '%d' ) );
		$provider     = self::scoped_provider_id();

		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; table via %i, dynamic IN list + date via placeholders; caching at the service layer.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE course_id IN ( $placeholders ) AND provider = %s AND start_date > %s ORDER BY start_date ASC",
				...array_merge( [ $this->table_name ], $course_ids, [ $provider, $ref ] )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! $rows ) {
			return [];
		}

		// ORDER BY start_date ASC → the first row seen per course is its earliest upcoming.
		$map = [];
		foreach ( $rows as $row ) {
			$cid = (int) $row['course_id'];
			if ( ! isset( $map[ $cid ] ) ) {
				$map[ $cid ] = $row;
			}
		}

		return $map;
	}

	/**
	 * Returns the most recently starting timeline for each supplied course.
	 *
	 * Unlike get_active_timelines_for_courses() (which filters to the timeline active
	 * *now*), this returns the row with the latest start_date per course — the student-
	 * view batch load, where the renderer then computes each course's current/upcoming
	 * state itself. Relocated from StudentShortcodeRenderer (PHP-3) so the raw table
	 * read lives in the repository, not the view layer.
	 *
	 * @since 1.0.0
	 * @param int[] $course_ids Array of course IDs.
	 * @return array<int, array> Map of course_id => timeline row (most recent by start_date).
	 */
	public function get_latest_timelines_for_courses( array $course_ids ): array {
		if ( empty( $course_ids ) ) {
			return [];
		}

		$placeholders = implode( ',', array_fill( 0, count( $course_ids ), '%d' ) );
		$provider     = self::scoped_provider_id();

		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; table via %i, dynamic IN list via placeholders; caching at the service layer.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE course_id IN ( $placeholders ) AND provider = %s ORDER BY start_date DESC",
				...array_merge( [ $this->table_name ], $course_ids, [ $provider ] )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		// ORDER BY start_date DESC → the first row seen per course is its most recent.
		$map = [];
		foreach ( (array) $rows as $row ) {
			$cid = (int) $row['course_id'];
			if ( ! isset( $map[ $cid ] ) ) {
				$map[ $cid ] = $row;
			}
		}

		return $map;
	}

	/**
	 * Normalize data.
	 *
	 * @param array $data Data.
	 */
	private function normalize_data( array $data ): array {
		return [
			'course_id'     => (int) $data['course_id'],
			'timeline_type' => sanitize_text_field( $data['timeline_type'] ?? 'fixed' ),
			'start_date'    => sanitize_text_field( $data['start_date'] ),
			'end_date'      => sanitize_text_field( $data['end_date'] ?? $data['start_date'] ),
			// Accept either an array (normal create/update) or an already-encoded
			// JSON string (defensive — never double-encode the latter).
			'meta'          => is_string( $data['meta'] ?? null ) ? $data['meta'] : wp_json_encode( $data['meta'] ?? [] ),
		];
	}

	/**
	 * Sanitise only the columns present in an update payload.
	 *
	 * The merge-update counterpart to normalize_data(): a partial payload must never
	 * reset the columns it does not mention.
	 *
	 * @param array $data Update payload.
	 * @return array{0: array<string, mixed>, 1: string[]} Sanitised columns and the matching wpdb format list.
	 */
	private function normalize_update( array $data ): array {
		$columns = [];
		$formats = [];

		if ( array_key_exists( 'course_id', $data ) ) {
			$columns['course_id'] = (int) $data['course_id'];
			$formats[]            = '%d';
		}
		foreach ( [ 'timeline_type', 'start_date', 'end_date' ] as $key ) {
			if ( array_key_exists( $key, $data ) ) {
				$columns[ $key ] = sanitize_text_field( (string) $data[ $key ] );
				$formats[]       = '%s';
			}
		}
		if ( array_key_exists( 'meta', $data ) ) {
			// Accept an array or an already-encoded JSON string (never double-encode).
			$columns['meta'] = is_string( $data['meta'] ) ? $data['meta'] : wp_json_encode( $data['meta'] ?? [] );
			$formats[]       = '%s';
		}

		return [ $columns, $formats ];
	}
}
