<?php
/**
 * Repository for prompt persistence and retrieval.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prompt repository.
 */
final class PromptRepository {
	/**
	 * Prompt type (DB v2, D-21): the default. A student prompt's guidance, a trainer's session plan.
	 */
	public const TYPE_GUIDANCE = 'guidance';

	/**
	 * Prompt type (DB v2, D-21): a trainer notice for the whole class (D-23: trainer audience only).
	 */
	public const TYPE_NOTICE = 'notice';

	/**
	 * Session types a prompt may link to (D-08′): tutorials and clinics are the sessions.
	 */
	public const SESSION_TYPES = [ 'tutorial', 'clinic' ];

	/**
	 * A linked prompt's state (D-04′, D-24, D-27): linked; the session's week moved away from
	 * the prompt's; the session is gone (cancelled, deleted or replaced); its date now falls
	 * outside the timeline; or the admin kept the prompt's week for the session's current date (D-25).
	 */
	public const SESSION_STATES = [ 'linked', 'moved', 'gone', 'outside', 'kept' ];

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
		$this->table_name = DatabaseHelper::sanitize_table_name( DatabaseHelper::get_prompts_table() );
	}

	/**
	 * Insert a prompt row.
	 *
	 * @param array $data Prompt fields.
	 * @return int Inserted prompt ID, or 0 on failure.
	 */
	public function create_prompt( array $data ): int {
		// D-23: a Notice only on a trainer prompt. D-35: the column is named only for a Notice;
		// the default carries a Session plan, so a site whose v2 column is missing still saves it.
		$type = self::resolve_type( $data['prompt_type'] ?? '', self::normalize_audience( $data['audience'] ?? 'student' ) );
		unset( $data['prompt_type'] );
		if ( self::TYPE_NOTICE === $type ) {
			$data['prompt_type'] = self::TYPE_NOTICE;
		}
		$columns            = $this->normalize_data( $data );
		$data               = $columns['data'];
		$data['created_at'] = current_time( 'mysql' );
		$formats            = $columns['formats'];
		$formats[]          = '%s';

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom plugin table write; not available via WP_Query.
		$result = $wpdb->insert( $this->table_name, $data, $formats );

		if ( false === $result ) {
			if ( class_exists( Logger::class ) ) {
				Logger::log_error( sprintf( 'TLG prompt insert failure: %s', $wpdb->last_error ) );
			}
			return 0;
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Update a prompt row.
	 *
	 * @param int   $prompt_id Prompt ID.
	 * @param array $data      Prompt fields.
	 * @return bool True on success, including a no-op write; false on a DB error or empty payload.
	 */
	public function update_prompt( int $prompt_id, array $data ): bool {
		// R2-2: merge-update — write ONLY the columns the caller provided.
		// The previous full-row normalization defaulted absent keys
		// (timeline_id/week_number → 0, audience → 'student', JSON fields →
		// []), so a content-only update — the version-history rollback —
		// silently detached the prompt from its timeline and corrupted its
		// metadata. Partial payloads must never touch unspecified columns.
		$data    = $this->resolve_type_for_update( $prompt_id, $data );
		$columns = $this->normalize_columns( $data );
		if ( empty( $columns['data'] ) ) {
			return false;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write; not available via WP_Query.
		return false !== $wpdb->update( $this->table_name, $columns['data'], [ 'id' => $prompt_id ], $columns['formats'], [ '%d' ] );
	}

	/**
	 * Retrieve all prompts for a timeline.
	 *
	 * @param int $timeline_id Timeline ID.
	 * @return array Prompt rows.
	 */
	public function get_by_timeline( int $timeline_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; not available via WP_Query, caching at the service layer.
		$result = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE timeline_id = %d ORDER BY week_number ASC, day_offset ASC',
				$this->table_name,
				$timeline_id
			),
			ARRAY_A
		);

		return $result;
	}

	/**
	 * Retrieve prompts for a timeline week with optional audience filtering.
	 *
	 * @param int         $timeline_id Timeline ID.
	 * @param int         $week        Week number.
	 * @param string|null $audience    Optional audience filter.
	 * @return array Prompt rows.
	 */
	public function get_for_week( int $timeline_id, int $week, ?string $audience = null ): array {
		$query  = 'SELECT * FROM %i WHERE timeline_id = %d AND week_number = %d';
		$params = [ $this->table_name, $timeline_id, $week ];

		if ( $audience ) {
			// Include prompts targeted to specific audience OR 'both'.
			$query   .= ' AND (audience = %s OR audience = %s)';
			$params[] = $audience;
			$params[] = 'both';
		}

		$query .= ' ORDER BY day_offset ASC';

		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom plugin table read; dynamic query assembled from fixed fragments + %i, values via placeholders; caching at the service layer.
		$prepared_query = $wpdb->prepare( $query, ...$params );

		// LOW-5: log the query parameters, not the full prepared SQL string — the
		// SQL text is verbose noise in a hot read path and bloats debug.log.
		Logger::log_debug(
			sprintf(
				'DCC Prompt Query - Timeline: %d, Week: %d, Audience: %s',
				$timeline_id,
				$week,
				! empty( $audience ) ? $audience : 'all'
			)
		);

		$results = $wpdb->get_results( $prepared_query, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter

		Logger::log_debug( sprintf( 'TLG Prompt Query - Found %d prompts', count( $results ) ) );

		return $results;
	}

	/**
	 * Batch-load prompts for many timeline/week/audience combinations in one query.
	 *
	 * Relocated from StudentShortcodeRenderer (PHP-3) so the raw table read lives in the
	 * repository. Each pair is ['timeline_id'=>int,'week'=>int,'audience'=>string]; a
	 * prompt matches when its audience equals the requested audience OR 'both'.
	 *
	 * @since 1.0.0
	 * @param array<int, array{timeline_id:int, week:int, audience?:string}> $timeline_week_pairs Combinations to load.
	 * @return array<string, array> Map of "{timeline_id}_{week_number}_{audience}" => prompt rows.
	 */
	public function get_prompts_for_timeline_weeks( array $timeline_week_pairs ): array {
		if ( empty( $timeline_week_pairs ) ) {
			return [];
		}

		$conditions = [];
		$params     = [];
		foreach ( $timeline_week_pairs as $pair ) {
			$conditions[] = '(timeline_id = %d AND week_number = %d AND (audience = %s OR audience = \'both\'))';
			$params[]     = absint( $pair['timeline_id'] );
			$params[]     = absint( $pair['week'] );
			$params[]     = sanitize_text_field( $pair['audience'] ?? 'student' );
		}

		$where = implode( ' OR ', $conditions );

		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; table via %i, $where built from fixed fragments with %d/%s placeholders; $params count matches placeholders; caching at the service layer.
		$prompts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE ( $where ) ORDER BY timeline_id, week_number, day_offset",
				...array_merge( [ $this->table_name ], $params )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$prompts_map = [];
		foreach ( (array) $prompts as $prompt ) {
			$key = sprintf( '%d_%d_%s', $prompt['timeline_id'], $prompt['week_number'], $prompt['audience'] );
			if ( ! isset( $prompts_map[ $key ] ) ) {
				$prompts_map[ $key ] = [];
			}
			$prompts_map[ $key ][] = $prompt;
		}

		return $prompts_map;
	}

	/**
	 * Delete a prompt row.
	 *
	 * @param int $prompt_id Prompt ID.
	 * @return bool True on success, false otherwise.
	 */
	public function delete_prompt( int $prompt_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write; not available via WP_Query.
		return (bool) $wpdb->delete( $this->table_name, [ 'id' => $prompt_id ], [ '%d' ] );
	}

	/**
	 * Return the IDs of every prompt belonging to a timeline.
	 *
	 * @param int $timeline_id Timeline ID.
	 * @return int[] Prompt IDs.
	 */
	public function get_ids_by_timeline( int $timeline_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; not available via WP_Query, caching handled by the calling service.
		$ids = $wpdb->get_col(
			$wpdb->prepare( 'SELECT id FROM %i WHERE timeline_id = %d', $this->table_name, $timeline_id )
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Delete every prompt row belonging to a timeline.
	 *
	 * @param int $timeline_id Timeline ID.
	 * @return int|false Rows deleted, or false on a database error.
	 */
	public function delete_by_timeline( int $timeline_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write; not available via WP_Query.
		return $wpdb->delete( $this->table_name, [ 'timeline_id' => $timeline_id ], [ '%d' ] );
	}

	/**
	 * Get a single prompt by ID.
	 *
	 * @since 1.0.0
	 *
	 * @param int $prompt_id The prompt ID.
	 * @return array|null Prompt data or null if not found.
	 */
	public function get_prompt_by_id( int $prompt_id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; not available via WP_Query, caching at the service layer.
		$result = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d',
				$this->table_name,
				$prompt_id
			),
			ARRAY_A
		);

		return ! empty( $result ) ? $result : null;
	}

	/**
	 * Batch-load prompts by ID (DB v6 retry path: failed tracking rows carry the
	 * exact prompt_ids that failed, so content is re-resolved by identity — still
	 * correct even if the week was reorganised between failure and retry).
	 *
	 * @param int[] $prompt_ids Prompt IDs.
	 * @return array Prompt rows, week/day order.
	 */
	public function get_prompts_by_ids( array $prompt_ids ): array {
		$prompt_ids = array_values( array_unique( array_filter( array_map( 'absint', $prompt_ids ) ) ) );
		if ( empty( $prompt_ids ) ) {
			return [];
		}

		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $prompt_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; table via %i, IN list is a generated %d set splatted to match; caching at the service layer.
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE id IN ({$placeholders}) ORDER BY week_number ASC, day_offset ASC",
				$this->table_name,
				...$prompt_ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Prompts linked to a Training Hub session (1.1.0, S2 drift check), optionally only those
	 * linked to the given sessions. Uses idx_prompts_session.
	 *
	 * @param int[]|null $session_ids Session ids, or null for every linked prompt.
	 * @return array Prompt rows: id, timeline_id, week_number, subject, audience and the link columns.
	 */
	public function get_linked_prompts( ?array $session_ids = null ): array {
		global $wpdb;
		$columns = 'id, timeline_id, week_number, subject, audience, session_id, session_type, session_date, session_state';
		if ( null === $session_ids ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; table via %i, $columns is a fixed literal; a drift check must read the live rows.
			return (array) $wpdb->get_results( $wpdb->prepare( "SELECT {$columns} FROM %i WHERE session_id IS NOT NULL ORDER BY timeline_id, week_number, id", $this->table_name ), ARRAY_A );
		}
		$session_ids = array_values( array_unique( array_filter( array_map( 'absint', $session_ids ) ) ) );
		if ( empty( $session_ids ) ) {
			return [];
		}
		$placeholders = implode( ',', array_fill( 0, count( $session_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; table via %i, $columns is a fixed literal, the IN list is a generated %d set splatted to match; a drift check must read the live rows.
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT {$columns} FROM %i WHERE session_id IN ({$placeholders}) ORDER BY timeline_id, week_number, id",
				$this->table_name,
				...$session_ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Whether any prompt is linked to a session (keeps the daily pass scheduled, D-02′).
	 */
	public function has_linked_prompts(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; one indexed probe.
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE session_id IS NOT NULL LIMIT 1', $this->table_name ) );
	}

	/**
	 * Get the maximum week number for a timeline.
	 *
	 * @param int $timeline_id Timeline ID.
	 * @return int Maximum week number, or 0 when no prompts exist.
	 */
	public function get_max_week_number( int $timeline_id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; not available via WP_Query, caching at the service layer.
		$result = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT MAX(week_number) FROM %i WHERE timeline_id = %d',
				$this->table_name,
				$timeline_id
			)
		);
		return $result ? (int) $result : 0;
	}

	/**
	 * Shift all prompts at/after a position up by one week (insert-with-pushback,
	 * DB v6). A single unordered UPDATE is collision-safe because dhcc_prompts has
	 * NO unique (timeline_id, week_number) key — plain KEYs only. If such a key
	 * is ever added, this must become an ORDER BY week_number DESC update.
	 * MUST be called inside the same transaction as
	 * EmailTrackingRepository::shift_legacy_week_rows() — legacy delivery rows
	 * follow their content or the v6 dual-read predicate inverts.
	 *
	 * @param int $timeline_id Timeline ID.
	 * @param int $position    First week number to shift (inclusive).
	 * @return int|false Rows shifted, or false on error.
	 */
	public function shift_weeks_up( int $timeline_id, int $position ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write inside the insert_week transaction; not available via WP_Query.
		return $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET week_number = week_number + 1 WHERE timeline_id = %d AND week_number >= %d',
				$this->table_name,
				$timeline_id,
				$position
			)
		);
	}

	/**
	 * Count prompts sitting at one week of a timeline.
	 *
	 * Used by the single-prompt move preflight: a legacy (position-keyed)
	 * delivery row can only follow a moving prompt when its week holds exactly
	 * one prompt. With two or more, the row vouches for all of them and cannot
	 * be split — the move is refused.
	 *
	 * @since 1.0.0
	 * @param int $timeline_id Timeline ID.
	 * @param int $week_number Week number.
	 * @return int Prompt count at that week.
	 */
	public function count_prompts_in_week( int $timeline_id, int $week_number ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; not available via WP_Query, called only on the admin move path.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE timeline_id = %d AND week_number = %d',
				$this->table_name,
				$timeline_id,
				$week_number
			)
		);
	}

	/**
	 * List the audiences of every prompt at one week of a timeline.
	 *
	 * Drives the audience-split move verdict: a shared legacy week can only be
	 * cleanly split when its prompts partition recipients — exactly one
	 * 'student' and one 'trainer', with no 'both' (a 'both' prompt reaches
	 * everyone, so its legacy rows overlap the others' and cannot be separated).
	 *
	 * @since 1.0.0
	 * @param int $timeline_id Timeline ID.
	 * @param int $week_number Week number.
	 * @return string[] Audience of each prompt in the week (unordered).
	 */
	public function get_week_audiences( int $timeline_id, int $week_number ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; not available via WP_Query, called only on the admin move path.
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT audience FROM %i WHERE timeline_id = %d AND week_number = %d',
				$this->table_name,
				$timeline_id,
				$week_number
			)
		);
		return array_map( 'strval', (array) $rows );
	}

	/**
	 * Move ONE prompt to a different week (DB v6 single-prompt move).
	 *
	 * Deliberately narrow: it writes the week_number column and nothing else, so
	 * it cannot carry a stale edit-modal payload into the row (the
	 * mass-assignment hazard that keeps week_number a 422 on plain PUT). No
	 * shifting — a gap or a shared week are both legal positions post-v6.
	 * MUST be called inside the same transaction as
	 * EmailTrackingRepository::move_legacy_rows_for_week() when the source week
	 * carries legacy delivery rows.
	 *
	 * The write is conditional on the week the caller read (`week_number =
	 * $from_week`), so a concurrent mover that committed first matches no row:
	 * the row lock this UPDATE takes serialises racing movers and the loser
	 * gets false instead of silently overwriting the winner. $from_week MUST
	 * differ from $week_number (a same-week "update" matches a row yet changes
	 * none, so it would read as a lost race).
	 *
	 * @since 1.0.0
	 * @param int $prompt_id   Prompt ID.
	 * @param int $from_week   Week the caller read the prompt at (the expected current week).
	 * @param int $week_number Destination week.
	 * @return bool True when exactly one row moved; false on error or when the prompt is no longer at $from_week.
	 */
	public function set_week_number( int $prompt_id, int $from_week, int $week_number ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write inside the move_prompt transaction; not available via WP_Query.
		$updated = $wpdb->update(
			$this->table_name,
			[ 'week_number' => $week_number ],
			[
				'id'          => $prompt_id,
				'week_number' => $from_week,
			],
			[ '%d' ],
			[ '%d', '%d' ]
		);

		return 1 === $updated;
	}

	/**
	 * Batch variant of get_max_week_number — one MAX(week)…GROUP BY query for
	 * many timelines (PERF-H), avoiding a per-timeline aggregate in render loops.
	 *
	 * @param int[] $timeline_ids Timeline IDs.
	 * @return array<int,int> Map of timeline_id => max week number.
	 */
	public function get_max_week_numbers_for_timelines( array $timeline_ids ): array {
		$timeline_ids = array_values( array_unique( array_filter( array_map( 'absint', $timeline_ids ) ) ) );
		if ( empty( $timeline_ids ) ) {
			return [];
		}

		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $timeline_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read; table bound via %i, IN list is a generated %d set splatted to match; caching at the service layer.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT timeline_id, MAX(week_number) AS max_week FROM %i WHERE timeline_id IN ({$placeholders}) GROUP BY timeline_id",
				$this->table_name,
				...$timeline_ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$map = [];
		foreach ( (array) $rows as $row ) {
			$map[ (int) $row['timeline_id'] ] = (int) $row['max_week'];
		}
		return $map;
	}

	/**
	 * The weeks that carry a prompt a student receives, for many timelines in one query.
	 *
	 * A student gets the prompts whose audience is 'student' or 'both' (a trainer-only prompt
	 * never reaches them), so those are the weeks that count as covered. One
	 * SELECT … GROUP BY for any number of timelines, so a list of timelines stays O(1) (R2-02).
	 *
	 * @param int[] $timeline_ids Timeline IDs.
	 * @return array<int,int[]> Map of timeline_id => ascending week numbers; a timeline with no student prompt is absent.
	 */
	public function student_weeks_by_timeline( array $timeline_ids ): array {
		$timeline_ids = array_values( array_unique( array_filter( array_map( 'absint', $timeline_ids ) ) ) );
		if ( empty( $timeline_ids ) ) {
			return [];
		}

		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $timeline_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read; table bound via %i, IN list is a generated %d set splatted to match; the caller renders a live admin view.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT timeline_id, week_number FROM %i WHERE timeline_id IN ({$placeholders}) AND week_number > 0 AND audience IN ('student','both') GROUP BY timeline_id, week_number ORDER BY timeline_id, week_number",
				$this->table_name,
				...$timeline_ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$map = [];
		foreach ( (array) $rows as $row ) {
			$map[ (int) $row['timeline_id'] ][] = (int) $row['week_number'];
		}
		return $map;
	}

	/**
	 * Normalize a full row for INSERT, absent keys taking their creation defaults.
	 *
	 * @param array $data Data.
	 * @return array{data: array, formats: array} Normalized columns + their wpdb formats, aligned.
	 */
	private function normalize_data( array $data ): array {
		// Full-row normalization for INSERT — absent keys take creation
		// defaults. Updates go through normalize_columns() directly so a
		// partial payload never overwrites unspecified columns (R2-2).
		$defaults = [
			'timeline_id'    => 0,
			'week_number'    => 0,
			'day_offset'     => 0,
			'audience'       => 'student',
			'subject'        => '',
			'body'           => '',
			'attachments'    => [],
			'placeholders'   => [],
			'linked_lessons' => [],
		];

		return $this->normalize_columns( array_merge( $defaults, $data ) );
	}

	/**
	 * The stored type a prompt may carry (D-23): `notice` only on a trainer prompt, else `guidance`.
	 *
	 * @param mixed  $type     Requested type.
	 * @param string $audience The prompt's normalised audience.
	 */
	public static function resolve_type( $type, string $audience ): string {
		return is_string( $type ) && self::TYPE_NOTICE === sanitize_key( $type ) && 'trainer' === $audience
			? self::TYPE_NOTICE
			: self::TYPE_GUIDANCE;
	}

	/**
	 * A prompt row's type (D-21). A row read before the v2 column existed, or cached from then,
	 * has no key and is a Session plan; a non-trainer row is never a Notice (D-23).
	 *
	 * @param array $prompt Prompt row.
	 */
	public static function type_of( array $prompt ): string {
		return self::resolve_type( $prompt['prompt_type'] ?? self::TYPE_GUIDANCE, (string) ( $prompt['audience'] ?? '' ) );
	}

	/**
	 * The audience a write stores: 'student' | 'trainer' | 'both', anything else 'student'.
	 *
	 * @param mixed $audience Requested audience.
	 */
	private static function normalize_audience( $audience ): string {
		$audience = strtolower( sanitize_text_field( (string) $audience ) );
		return in_array( $audience, [ 'student', 'trainer', 'both' ], true ) ? $audience : 'student';
	}

	/**
	 * Settle `prompt_type` for a partial update against the row's audience (D-23, D-35).
	 *
	 * A requested type is resolved against the audience the row will have. It is written only
	 * when it changes something: a Notice, or a Notice turning back into a Session plan, so a
	 * site whose v2 column is missing keeps saving ordinary prompts. An audience moved off
	 * `trainer` turns a Notice back into a Session plan.
	 *
	 * @param int   $prompt_id Prompt ID.
	 * @param array $data      Partial payload.
	 * @return array The payload with `prompt_type` set, or removed when nothing changes.
	 */
	private function resolve_type_for_update( int $prompt_id, array $data ): array {
		$type_given = array_key_exists( 'prompt_type', $data );
		if ( ! $type_given && ! array_key_exists( 'audience', $data ) ) {
			return $data;
		}
		$current    = $this->get_prompt_by_id( $prompt_id ) ?? [];
		$audience   = array_key_exists( 'audience', $data ) ? self::normalize_audience( $data['audience'] ) : self::normalize_audience( $current['audience'] ?? 'student' );
		$was_notice = self::TYPE_NOTICE === ( $current['prompt_type'] ?? '' );
		$type       = $type_given ? self::resolve_type( $data['prompt_type'], $audience ) : ( $was_notice ? self::resolve_type( self::TYPE_NOTICE, $audience ) : self::TYPE_GUIDANCE );
		unset( $data['prompt_type'] );
		if ( self::TYPE_NOTICE === $type || $was_notice ) {
			$data['prompt_type'] = $type;
		}
		return $data;
	}

	/**
	 * Normalize only the columns present in $data, with matching wpdb formats.
	 *
	 * Single source of per-column sanitization for both insert (full row via
	 * normalize_data) and update (partial row). Column order is fixed so the
	 * returned formats array always aligns with the data array.
	 *
	 * @param array $data Prompt fields (any subset of the known columns).
	 * @return array{data: array, formats: array} Normalized columns + formats.
	 */
	private function normalize_columns( array $data ): array {
		$out = [
			'data'    => [],
			'formats' => [],
		];

		foreach ( [ 'timeline_id', 'week_number', 'day_offset' ] as $int_col ) {
			if ( array_key_exists( $int_col, $data ) ) {
				$out['data'][ $int_col ] = (int) $data[ $int_col ];
				$out['formats'][]        = '%d';
			}
		}

		if ( array_key_exists( 'audience', $data ) ) {
			$out['data']['audience'] = self::normalize_audience( $data['audience'] );
			$out['formats'][]        = '%s';
		}

		// D-21/D-23: an allow-list; a Notice only beside a trainer audience in the same write
		// (an update resolved the row's audience first, in resolve_type_for_update()).
		if ( array_key_exists( 'prompt_type', $data ) ) {
			$out['data']['prompt_type'] = self::resolve_type( $data['prompt_type'], (string) ( $out['data']['audience'] ?? 'trainer' ) );
			$out['formats'][]           = '%s';
		}

		if ( array_key_exists( 'subject', $data ) ) {
			$out['data']['subject'] = sanitize_text_field( (string) $data['subject'] );
			$out['formats'][]       = '%s';
		}

		if ( array_key_exists( 'body', $data ) ) {
			$out['data']['body'] = PromptContent::sanitize_body( (string) $data['body'] );
			$out['formats'][]    = '%s';
		}

		if ( array_key_exists( 'attachments', $data ) ) {
			$out['data']['attachments'] = wp_json_encode( $data['attachments'] ?? [] );
			$out['formats'][]           = '%s';
		}

		if ( array_key_exists( 'placeholders', $data ) ) {
			$out['data']['placeholders'] = wp_json_encode( $data['placeholders'] ?? [] );
			$out['formats'][]            = '%s';
		}

		if ( array_key_exists( 'linked_lessons', $data ) ) {
			$out['data']['linked_lessons'] = wp_json_encode( array_map( 'absint', (array) ( $data['linked_lessons'] ?? [] ) ) );
			$out['formats'][]              = '%s';
		}

		// Session link (D-04′): written only by SessionLinkService when a prompt is linked or
		// unlinked, so an ordinary write never names these columns (the D-35 rule). NULL clears.
		if ( array_key_exists( 'session_id', $data ) ) {
			$id                        = absint( $data['session_id'] );
			$out['data']['session_id'] = $id > 0 ? $id : null;
			$out['formats'][]          = '%d';
		}

		if ( array_key_exists( 'session_type', $data ) ) {
			$type                        = sanitize_key( (string) $data['session_type'] );
			$out['data']['session_type'] = in_array( $type, self::SESSION_TYPES, true ) ? $type : null;
			$out['formats'][]            = '%s';
		}

		if ( array_key_exists( 'session_date', $data ) ) {
			$date                        = (string) $data['session_date'];
			$out['data']['session_date'] = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : null;
			$out['formats'][]            = '%s';
		}

		if ( array_key_exists( 'session_state', $data ) ) {
			$state                        = sanitize_key( (string) $data['session_state'] );
			$out['data']['session_state'] = in_array( $state, self::SESSION_STATES, true ) ? $state : null;
			$out['formats'][]             = '%s';
		}

		return $out;
	}

	/**
	 * Search prompts by keyword across all weeks of a timeline.
	 *
	 * Uses a substring LIKE scan scoped to a single timeline. The timeline_id
	 * predicate uses the composite index (timeline_id, week_number, audience),
	 * narrowing the scan to the handful of prompts for that timeline before
	 * the LIKE filter runs — fast at any realistic dataset size.
	 *
	 * @param int         $timeline_id Timeline ID.
	 * @param string      $keyword     Search term.
	 * @param string|null $audience    Optional audience filter.
	 * @param int         $max_week    Maximum week number (0 = no limit).
	 * @param int         $limit       Maximum results to return.
	 * @return array Matching prompt rows.
	 */
	public function search_prompts( int $timeline_id, string $keyword, ?string $audience = null, int $max_week = 0, int $limit = 30 ): array {
		global $wpdb;
		$like   = '%' . $wpdb->esc_like( trim( $keyword ) ) . '%';
		$query  = 'SELECT * FROM %i WHERE timeline_id = %d AND ( subject LIKE %s OR body LIKE %s )';
		$params = [ $this->table_name, $timeline_id, $like, $like ];

		if ( $max_week > 0 ) {
			$query   .= ' AND week_number <= %d';
			$params[] = $max_week;
		}

		if ( $audience ) {
			$query   .= ' AND ( audience = %s OR audience = %s )';
			$params[] = $audience;
			$params[] = 'both';
		}

		$query   .= ' ORDER BY week_number ASC, day_offset ASC LIMIT %d';
		$params[] = $limit;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom plugin table read; dynamic query built from fixed fragments + %i, values via placeholders; caching at the service layer.
		return $wpdb->get_results(
			$wpdb->prepare( $query, ...$params ),
			ARRAY_A
		) ?? [];
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
	}
}
