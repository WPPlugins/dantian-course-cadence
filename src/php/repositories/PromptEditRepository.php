<?php
/**
 * Repository for prompt edit suggestion persistence and retrieval.
 * Handles all database operations for trainer edit suggestions.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prompt edit repository.
 */
final class PromptEditRepository {

	/**
	 * Transient caching the pending-suggestion count for the menu badge and dashboard card.
	 *
	 * Registered in StoredNames::TRANSIENTS. Cleared by invalidate_pending_count().
	 */
	public const PENDING_COUNT_TRANSIENT = 'dhcc_pending_edit_count';

	/**
	 * Edit suggestions table name
	 *
	 * @var string
	 */
	private string $table_name;

	/**
	 * Prompts table name
	 *
	 * @var string
	 */
	private string $prompts_table;

	/**
	 * Timelines table name
	 *
	 * @var string
	 */
	private string $timelines_table;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->table_name      = DatabaseHelper::sanitize_table_name( DatabaseHelper::get_prompt_edits_table() );
		$this->prompts_table   = DatabaseHelper::sanitize_table_name( DatabaseHelper::get_prompts_table() );
		$this->timelines_table = DatabaseHelper::sanitize_table_name( DatabaseHelper::get_timelines_table() );
	}

	/**
	 * The one SQL definition of a "pending" edit suggestion: FROM and WHERE only.
	 *
	 * A pending edit counts only while its prompt and that prompt's timeline still exist,
	 * because only then can it be listed and acted on. Every pending read (the list, its
	 * page, the count and the per-prompt counts) builds on this fragment, so the menu badge,
	 * the dashboard card and the Pending Suggestions list can never disagree.
	 *
	 * Binds three %i placeholders, in order: edits table, prompts table, timelines table.
	 * A constant rather than a method, so the SQL string handed to prepare() is a literal that a
	 * static taint check can follow.
	 */
	private const PENDING_FROM_WHERE = "FROM %i e
				  INNER JOIN %i p ON e.prompt_id = p.id
				  INNER JOIN %i t ON p.timeline_id = t.id
				  WHERE e.status = 'pending'";

	/**
	 * Create a new edit suggestion
	 *
	 * @param array $data Edit suggestion data.
	 * @return int Edit ID.
	 */
	public function create_edit( array $data ): int {
		$normalized = [
			'prompt_id'         => absint( $data['prompt_id'] ),
			'suggested_by'      => absint( $data['suggested_by'] ),
			'suggested_subject' => $data['suggested_subject'] ?? null,
			'suggested_body'    => isset( $data['suggested_body'] ) ? PromptContent::sanitize_body( (string) $data['suggested_body'] ) : null,
			'reason'            => sanitize_textarea_field( $data['reason'] ?? '' ),
			'status'            => sanitize_text_field( $data['status'] ?? 'pending' ),
			'created_at'        => $data['created_at'] ?? DateHelper::get_current_mysql(), // UTC column (shown through format_utc_for_display()).
			'reviewed_by'       => isset( $data['reviewed_by'] ) ? absint( $data['reviewed_by'] ) : null,
			'reviewed_at'       => $data['reviewed_at'] ?? null,
			'review_note'       => isset( $data['review_note'] ) ? sanitize_textarea_field( $data['review_note'] ) : null,
		];

		$formats = [ '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' ];

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom plugin table write; not available via WP_Query.
		$inserted = $wpdb->insert( $this->table_name, $normalized, $formats );

		// A failed insert can leave insert_id stale from an earlier insert in the request.
		if ( false === $inserted ) {
			return 0;
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Update an edit suggestion
	 *
	 * @param int   $edit_id Edit ID.
	 * @param array $data Data to update.
	 * @return bool Success status.
	 */
	public function update_edit( int $edit_id, array $data ): bool {
		$normalized = [];

		if ( isset( $data['status'] ) ) {
			$normalized['status'] = sanitize_text_field( $data['status'] );
		}

		// A key present with a null value clears the column to NULL (e.g. returning an edit to
		// the pending state); an absent key leaves the column untouched. $wpdb->update() writes
		// NULL for a null value regardless of the format array.
		if ( array_key_exists( 'reviewed_by', $data ) ) {
			$normalized['reviewed_by'] = null === $data['reviewed_by'] ? null : absint( $data['reviewed_by'] );
		}

		if ( array_key_exists( 'reviewed_at', $data ) ) {
			$normalized['reviewed_at'] = $data['reviewed_at'];
		}

		if ( array_key_exists( 'review_note', $data ) ) {
			$normalized['review_note'] = null === $data['review_note'] ? null : sanitize_textarea_field( $data['review_note'] );
		}

		if ( empty( $normalized ) ) {
			return false;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write; not available via WP_Query.
		$result = $wpdb->update(
			$this->table_name,
			$normalized,
			[ 'id' => $edit_id ],
			null,
			[ '%d' ]
		);

		return false !== $result;
	}

	/**
	 * Atomically move a PENDING edit suggestion to a reviewed state.
	 *
	 * A single `UPDATE ... SET status = %s, ... WHERE id = %d AND status = 'pending'`: the
	 * pending check and the write are one statement, so of two concurrent reviewers exactly one
	 * claims the row and the other changes nothing. Column handling matches update_edit(): a key
	 * present with a null value writes NULL; an absent key leaves the column untouched.
	 *
	 * @param int   $edit_id Edit ID.
	 * @param array $data    Columns to set (status, reviewed_by, reviewed_at, review_note).
	 * @return bool True only when exactly one pending row was claimed; false when the edit is
	 *              missing, was no longer pending, or the write failed.
	 */
	public function claim_pending( int $edit_id, array $data ): bool {
		// Per column: 0 leaves it untouched, 1 writes the value bound after it, 2 writes NULL. The
		// statement below is one fixed literal, so no SQL is assembled from the caller's keys.
		$status_mode = isset( $data['status'] ) ? 1 : 0;
		$by_mode     = $this->claim_mode( $data, 'reviewed_by' );
		$at_mode     = $this->claim_mode( $data, 'reviewed_at' );
		$note_mode   = $this->claim_mode( $data, 'review_note' );

		if ( 0 === $status_mode + $by_mode + $at_mode + $note_mode ) {
			return false;
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write; table bound via %i, every value and column mode via a placeholder in one literal statement; not available via WP_Query.
		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET
					status = CASE %d WHEN 1 THEN %s ELSE status END,
					reviewed_by = CASE %d WHEN 1 THEN %d WHEN 2 THEN NULL ELSE reviewed_by END,
					reviewed_at = CASE %d WHEN 1 THEN %s WHEN 2 THEN NULL ELSE reviewed_at END,
					review_note = CASE %d WHEN 1 THEN %s WHEN 2 THEN NULL ELSE review_note END
				WHERE id = %d AND status = 'pending'",
				$this->table_name,
				$status_mode,
				1 === $status_mode ? sanitize_text_field( $data['status'] ) : '',
				$by_mode,
				1 === $by_mode ? absint( $data['reviewed_by'] ) : 0,
				$at_mode,
				1 === $at_mode ? (string) $data['reviewed_at'] : '',
				$note_mode,
				1 === $note_mode ? sanitize_textarea_field( $data['review_note'] ) : '',
				$edit_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return 1 === $result;
	}

	/**
	 * How claim_pending() treats one column: 0 absent (untouched), 1 a value, 2 an explicit null.
	 *
	 * @param array  $data   Columns to set.
	 * @param string $column Column key.
	 * @return int 0, 1 or 2.
	 */
	private function claim_mode( array $data, string $column ): int {
		if ( ! array_key_exists( $column, $data ) ) {
			return 0;
		}

		return null === $data[ $column ] ? 2 : 1;
	}

	/**
	 * Get edit suggestion by ID
	 *
	 * @param int $edit_id Edit ID.
	 * @return array|null Edit data or null if not found.
	 */
	public function get_edit_by_id( int $edit_id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; not available via WP_Query, caching at the service layer.
		$result = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d LIMIT 1',
				$this->table_name,
				$edit_id
			),
			ARRAY_A
		);

		return ! empty( $result ) ? $result : null;
	}

	/**
	 * Get pending edit suggestions with prompt and course context
	 *
	 * @param int|null $course_id Optional course ID to filter by.
	 * @param string   $order     Sort direction on created_at: 'ASC' or 'DESC' (default).
	 * @return array Array of pending edits.
	 */
	public function get_pending_edits( ?int $course_id = null, string $order = 'DESC' ): array {
		$direction = 'ASC' === strtoupper( $order ) ? 'ASC' : 'DESC';

		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; tables bound via %i; an %i-only prepare trips a false ReplacementsWrongNumber in this WPCS build; caching at the service layer.
		if ( $course_id ) {
			$result = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT e.*, p.subject as current_subject, p.body as current_body,
					  p.week_number, p.audience, t.course_id, t.start_date ' . self::PENDING_FROM_WHERE
					// A course id is unique only within its provider (PHP-22): scope the course to the active one.
					. ' AND t.course_id = %d AND t.provider = %s ORDER BY e.created_at ' . $direction . ', e.id ' . $direction,
					$this->table_name,
					$this->prompts_table,
					$this->timelines_table,
					absint( $course_id ),
					TimelineRepository::scoped_provider_id()
				),
				ARRAY_A
			);
		} else {
			$result = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT e.*, p.subject as current_subject, p.body as current_body,
					  p.week_number, p.audience, t.course_id, t.start_date ' . self::PENDING_FROM_WHERE
					. ' ORDER BY e.created_at ' . $direction . ', e.id ' . $direction,
					$this->table_name,
					$this->prompts_table,
					$this->timelines_table
				),
				ARRAY_A
			);
		}
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return $result;
	}

	/**
	 * One page of pending edit suggestions for the Pending Suggestions screen.
	 *
	 * Pages in SQL over the shared pending definition, and selects only the columns the
	 * review list renders (no review columns, no audience or start date).
	 *
	 * @param string $order  Sort direction on created_at: 'ASC' or 'DESC' (default).
	 * @param int    $limit  Rows per page.
	 * @param int    $offset Rows to skip.
	 * @return array<int, array<string, mixed>> Pending edits on the page.
	 */
	public function get_pending_edits_page( string $order, int $limit, int $offset ): array {
		$limit     = max( 1, $limit );
		$offset    = max( 0, $offset );
		$direction = 'ASC' === strtoupper( $order ) ? 'ASC' : 'DESC';

		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; tables bound via %i, LIMIT/OFFSET via %d; the direction is allow-listed to ASC/DESC above; a paged admin list is not cached.
		$result = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT e.id, e.prompt_id, e.suggested_by, e.suggested_subject, e.suggested_body, e.reason, e.created_at,
				  p.subject AS current_subject, p.body AS current_body, p.week_number, t.course_id '
				. self::PENDING_FROM_WHERE
				. ' ORDER BY e.created_at ' . $direction . ', e.id ' . $direction . ' LIMIT %d OFFSET %d',
				$this->table_name,
				$this->prompts_table,
				$this->timelines_table,
				$limit,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $result ) ? $result : [];
	}

	/**
	 * Count the pending suggestions per prompt across the whole queue, for the given prompts.
	 *
	 * Uses the shared pending definition, so a page's "other pending suggestions" (competing)
	 * figure counts siblings on every page, not only the rows it holds. The count includes the
	 * row itself: a row's competing suggestions are its prompt's count minus one.
	 *
	 * @param int[] $prompt_ids Prompt IDs.
	 * @return array<int, int> Pending suggestion count keyed by prompt ID.
	 */
	public function competing_pending_counts( array $prompt_ids ): array {
		$prompt_ids = array_values( array_unique( array_filter( array_map( 'absint', $prompt_ids ) ) ) );
		if ( empty( $prompt_ids ) ) {
			return [];
		}

		$placeholders = implode( ',', array_fill( 0, count( $prompt_ids ), '%d' ) );

		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; tables bound via %i, IN list of %d placeholders generated from integer IDs; a per-page admin read is not cached.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT e.prompt_id, COUNT(*) AS pending ' . self::PENDING_FROM_WHERE
				. " AND e.prompt_id IN ({$placeholders}) GROUP BY e.prompt_id",
				...array_merge( [ $this->table_name, $this->prompts_table, $this->timelines_table ], $prompt_ids )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$counts = [];
		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row['prompt_id'] ] = (int) $row['pending'];
		}

		return $counts;
	}

	/**
	 * The id of a pending suggestion identical to the one given, when the user already made it.
	 *
	 * "Identical" is the same prompt, the same suggester, and the same subject and body. The
	 * rows are read by prompt_id + suggested_by + status (the pending rows of one prompt are few,
	 * served by idx_edits_prompt_status) and the text is compared in PHP, because a longtext
	 * column cannot be indexed. A null subject or body compares as the empty string.
	 *
	 * @param int         $prompt_id Prompt ID.
	 * @param int         $user_id   The suggester.
	 * @param string|null $subject   Suggested subject.
	 * @param string|null $body      Suggested body.
	 * @return int|null The oldest matching pending edit's id, or null when there is none.
	 */
	public function find_identical_pending( int $prompt_id, int $user_id, ?string $subject, ?string $body ): ?int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; the answer must be live so a replay is never missed.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, suggested_subject, suggested_body FROM %i WHERE prompt_id = %d AND suggested_by = %d AND status = 'pending' ORDER BY id ASC",
				$this->table_name,
				$prompt_id,
				$user_id
			),
			ARRAY_A
		);

		foreach ( (array) $rows as $row ) {
			if ( (string) $subject === (string) $row['suggested_subject'] && (string) $body === (string) $row['suggested_body'] ) {
				return (int) $row['id'];
			}
		}

		return null;
	}

	/**
	 * Get edit history for a specific prompt
	 *
	 * @param int $prompt_id Prompt ID.
	 * @return array Array of edit suggestions.
	 */
	public function get_edits_for_prompt( int $prompt_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; not available via WP_Query, caching at the service layer.
		$result = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE prompt_id = %d ORDER BY created_at DESC',
				$this->table_name,
				$prompt_id
			),
			ARRAY_A
		);

		return $result;
	}

	/**
	 * The newest APPROVED edit suggestion of each of the given prompts, in one query.
	 *
	 * Served by idx_edits_prompt_status (prompt_id, status, created_at). The newest is the
	 * latest created_at; the id breaks a tie on equal created_at so the choice is deterministic.
	 *
	 * @param int[] $prompt_ids Prompt IDs.
	 * @return array<int, array<string, mixed>> Edit row keyed by prompt ID; prompts with no
	 *                                          approved edit are absent.
	 */
	public function get_latest_approved_edits_for_prompts( array $prompt_ids ): array {
		$prompt_ids = array_values( array_unique( array_filter( array_map( 'absint', $prompt_ids ) ) ) );
		if ( empty( $prompt_ids ) ) {
			return [];
		}

		$placeholders = implode( ',', array_fill( 0, count( $prompt_ids ), '%d' ) );

		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; table bound via %i, IN list of %d placeholders generated from integer IDs; read once per copy or preview, not cached.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE prompt_id IN ({$placeholders}) AND status = 'approved'
				 ORDER BY prompt_id, created_at DESC, id DESC",
				...array_merge( [ $this->table_name ], $prompt_ids )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$latest = [];
		foreach ( (array) $rows as $row ) {
			$prompt_id = (int) $row['prompt_id'];
			if ( ! isset( $latest[ $prompt_id ] ) ) {
				$latest[ $prompt_id ] = $row;
			}
		}

		return $latest;
	}

	/**
	 * Get edit statistics
	 *
	 * @param int|int[]|null $course_id Optional course scope: one course ID, or a list of them (the
	 *                                  Overview's Year/Class filter; an empty list counts nothing).
	 *                                  Null or 0 counts every suggestion.
	 * @return array Statistics array.
	 */
	public function get_edit_stats( int|array|null $course_id = null ): array {
		$empty = [
			'total'    => 0,
			'pending'  => 0,
			'approved' => 0,
			'rejected' => 0,
		];

		$scope = null;
		if ( is_array( $course_id ) ) {
			$scope = array_values( array_unique( array_filter( array_map( 'absint', $course_id ) ) ) );
			if ( empty( $scope ) ) {
				return $empty;
			}
		} elseif ( $course_id ) {
			$scope = [ absint( $course_id ) ];
		}

		$stats_select = "SELECT
				COUNT(*) as total,
				SUM(CASE WHEN e.status = 'pending' THEN 1 ELSE 0 END) as pending,
				SUM(CASE WHEN e.status = 'approved' THEN 1 ELSE 0 END) as approved,
				SUM(CASE WHEN e.status = 'rejected' THEN 1 ELSE 0 END) as rejected
			FROM %i e";

		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; tables bound via %i, course list via placeholders; an %i-only prepare trips a false ReplacementsWrongNumber in this WPCS build; caching at the service layer.
		if ( null !== $scope ) {
			// Joins are needed ONLY to scope by course.
			$prepared_stats_sql = $wpdb->prepare(
				$stats_select . '
				INNER JOIN %i p ON e.prompt_id = p.id
				INNER JOIN %i t ON p.timeline_id = t.id
				WHERE t.course_id IN ( ' . implode( ',', array_fill( 0, count( $scope ), '%d' ) ) . ' ) AND t.provider = %s',
				...array_merge(
					[ $this->table_name, $this->prompts_table, $this->timelines_table ],
					$scope,
					[ TimelineRepository::scoped_provider_id() ]
				)
			);
		} else {
			// R2-7: unfiltered stats count EVERY suggestion. The previous
			// unconditional INNER JOINs silently dropped edits whose prompt
			// was deleted or orphaned, so the dashboard summary under-reported
			// — observed as "Approved 0" while the activity feed directly
			// above it showed the approval.
			$prepared_stats_sql = $wpdb->prepare( $stats_select, $this->table_name );
		}

		$stats = $wpdb->get_row( $prepared_stats_sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return ! empty( $stats ) ? $stats : $empty;
	}

	/**
	 * Get prompt data for applying edit
	 *
	 * @param int $prompt_id Prompt ID.
	 * @return array|null Prompt data or null if not found.
	 */
	public function get_prompt_for_edit( int $prompt_id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; not available via WP_Query, caching at the service layer.
		$result = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d LIMIT 1',
				$this->prompts_table,
				$prompt_id
			),
			ARRAY_A
		);

		return ! empty( $result ) ? $result : null;
	}

	/**
	 * Get the suggestion badge state per prompt for a given user.
	 *
	 * Returns prompt_id => [ status, reviewed_at, later_not_approved, reject_note ] for the suggestion that best
	 * describes the live text, chosen in this order:
	 *  1. the newest pending suggestion;
	 *  2. else the newest approved suggestion whose text is the prompt's live text (each field the
	 *     suggestion carries equals the live one), with later_not_approved true when a suggestion
	 *     was reviewed after it and not approved;
	 *  3. else the newest reviewed suggestion (an approved one that a restore or admin edit has
	 *     since replaced no longer reads as live).
	 * Status is pending/approved/rejected; reviewed_at is the UTC review time (D0009), or null
	 * while the suggestion is pending. reject_note is the reviewer's reason for the rejection the badge
	 * speaks of, or '' (an approval's note is never returned). One query for the whole list, whatever its size.
	 *
	 * @param array<int,array<string,mixed>> $prompts Prompt rows as read for the page: each carries id, subject and body (the live text).
	 * @param int                            $user_id The trainer user ID.
	 * @return array<int,array{status:string,reviewed_at:?string,later_not_approved:bool,reject_note:string}> Map of prompt_id => badge state.
	 */
	public function get_badge_states_for_prompts( array $prompts, int $user_id ): array {
		$live_text = [];
		foreach ( $prompts as $prompt ) {
			$live_text[ absint( $prompt['id'] ?? 0 ) ] = [
				'subject' => (string) ( $prompt['subject'] ?? '' ),
				'body'    => (string) ( $prompt['body'] ?? '' ),
			];
		}
		unset( $live_text[0] );
		if ( empty( $live_text ) ) {
			return [];
		}

		$prompt_ids   = array_keys( $live_text );
		$placeholders = implode( ',', array_fill( 0, count( $prompt_ids ), '%d' ) );
		// %i is the edits table; then suggested_by, then the IN list.
		$prepare_args = array_merge( [ $this->table_name, $user_id ], $prompt_ids );

		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; tables bound via %i, suggested_by + dynamic IN list via placeholders generated from integer IDs; caching at the service layer.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, prompt_id, status, reviewed_at, review_note, suggested_subject, suggested_body
				 FROM %i
				 WHERE suggested_by = %d AND prompt_id IN ({$placeholders})
				 ORDER BY id DESC",
				...$prepare_args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		// Rows arrive newest first. Per prompt, the first row of each kind is the newest of it.
		$pending  = [];
		$live     = [];
		$reviewed = [];
		$later    = [];
		foreach ( (array) $rows as $row ) {
			$prompt_id = (int) $row['prompt_id'];
			$status    = (string) $row['status'];
			if ( 'pending' === $status ) {
				$pending[ $prompt_id ] ??= $row;
				continue;
			}
			$reviewed[ $prompt_id ] ??= $row;
			if ( 'approved' !== $status ) {
				// The newest reviewed, unapproved suggestion, when it is newer than the approved one found below.
				$later[ $prompt_id ] ??= $row;
				continue;
			}
			if ( ! isset( $live[ $prompt_id ] ) && $this->matches_live_text( $row, $live_text[ $prompt_id ] ?? null ) ) {
				$live[ $prompt_id ] = $row + [ 'later_not_approved' => $later[ $prompt_id ] ?? null ];
			}
		}

		$map = [];
		foreach ( $prompt_ids as $prompt_id ) {
			$pick = $pending[ $prompt_id ] ?? $live[ $prompt_id ] ?? $reviewed[ $prompt_id ] ?? null;
			if ( null === $pick ) {
				continue;
			}
			$later_rejected    = $pick['later_not_approved'] ?? null;
			$rejected          = 'rejected' === $pick['status'] ? $pick : $later_rejected;
			$map[ $prompt_id ] = [
				'status'             => (string) $pick['status'],
				'reviewed_at'        => isset( $pick['reviewed_at'] ) ? (string) $pick['reviewed_at'] : null,
				'later_not_approved' => null !== $later_rejected,
				'reject_note'        => trim( (string) ( $rejected['review_note'] ?? '' ) ),
			];
		}

		return $map;
	}

	/**
	 * Whether a suggestion's text is the prompt's live text.
	 *
	 * A suggestion carries the fields it changes: a null subject or body means "leave as is", so
	 * only the fields it carries are compared. A suggestion carrying neither never counts as live.
	 *
	 * @param array                                  $row  Edit row.
	 * @param array{subject:string,body:string}|null $live The prompt's live subject and body, or null when unknown.
	 * @return bool True when every field the suggestion carries equals the live one.
	 */
	private function matches_live_text( array $row, ?array $live ): bool {
		if ( null === $live ) {
			return false;
		}
		$carries_subject = null !== $row['suggested_subject'];
		$carries_body    = null !== $row['suggested_body'];
		if ( ! $carries_subject && ! $carries_body ) {
			return false;
		}

		return ( ! $carries_subject || (string) $row['suggested_subject'] === $live['subject'] )
			&& ( ! $carries_body || (string) $row['suggested_body'] === $live['body'] );
	}

	/**
	 * Get count of pending edit suggestions.
	 *
	 * @return int Pending count.
	 */
	public function get_pending_count(): int {
		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; the shared fixed FROM/WHERE fragment binds all three tables via %i; an %i-only prepare trips a false ReplacementsWrongNumber in this WPCS build; caching at the service layer.
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) ' . self::PENDING_FROM_WHERE,
				$this->table_name,
				$this->prompts_table,
				$this->timelines_table
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return $count;
	}

	/**
	 * Delete every edit suggestion belonging to the given prompts.
	 *
	 * @param int[] $prompt_ids Prompt IDs.
	 * @return int|false Rows deleted, or false on a database error.
	 */
	public function delete_by_prompt_ids( array $prompt_ids ) {
		$prompt_ids = array_values( array_filter( array_map( 'absint', $prompt_ids ) ) );
		if ( empty( $prompt_ids ) ) {
			return 0;
		}

		$placeholders = implode( ',', array_fill( 0, count( $prompt_ids ), '%d' ) );

		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write; table via %i, IN list of %d placeholders generated from integer IDs.
		$result = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i WHERE prompt_id IN ({$placeholders})",
				...array_merge( [ $this->table_name ], $prompt_ids )
			)
		);
		// phpcs:enable

		if ( $result ) {
			self::invalidate_pending_count();
		}

		return $result;
	}

	/**
	 * Clear the cached pending-suggestion count.
	 *
	 * Call after any write that changes which edits are pending (a status change, a delete, a
	 * cascade or an erasure), and again after the COMMIT of a transaction that deleted edits:
	 * a read between an in-transaction clear and the COMMIT could re-cache the old count.
	 */
	public static function invalidate_pending_count(): void {
		delete_transient( self::PENDING_COUNT_TRANSIENT );
	}
}
