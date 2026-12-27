<?php
/**
 * Repository for prompt version snapshots.
 *
 * @since 1.0.0
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prompt version repository.
 */
final class PromptVersionRepository {

	/**
	 * How many times save_version() allocates a version number before giving up.
	 */
	private const MAX_SAVE_ATTEMPTS = 3;

	/**
	 * Columns the version history list carries: every column except the body, attachments,
	 * linked_lessons and placeholders longtext. The panel reads a body one version at a time
	 * (get_version_by_id()), and rollback reads its version in full by id.
	 * A fixed identifier list, interpolated into SQL, never user input.
	 */
	private const HISTORY_COLUMNS = 'id, prompt_id, version_number, subject, audience, day_offset, changed_by, change_source, created_at';

	/**
	 * Table name.
	 *
	 * @var string
	 */
	private string $table_name;

	/**
	 * Initialize the class.
	 */
	public function __construct() {
		$this->table_name = DatabaseHelper::sanitize_table_name( DatabaseHelper::get_prompt_versions_table() );
	}

	/**
	 * Save a version snapshot of a prompt.
	 *
	 * The version number is MAX(version_number)+1, read with a locking read (see
	 * get_next_version_number()). Two concurrent saves for one prompt can still read the
	 * same MAX outside a transaction; the UNIQUE (prompt_id, version_number) key (DB v8)
	 * then rejects the later insert, and the number is read again and the insert retried,
	 * up to MAX_SAVE_ATTEMPTS times.
	 *
	 * @param int    $prompt_id     Prompt ID.
	 * @param array  $prompt_data   Current prompt data (subject, body, attachments).
	 * @param int    $changed_by    User who triggered the change.
	 * @param string $change_source Source of change (manual|edit_suggestion|rollback).
	 * @return int Version row ID, or 0 on failure.
	 */
	public function save_version( int $prompt_id, array $prompt_data, int $changed_by, string $change_source = 'manual' ): int {
		global $wpdb;

		$audience = (string) ( $prompt_data['audience'] ?? 'student' );
		if ( ! in_array( $audience, [ 'student', 'trainer', 'both' ], true ) ) {
			$audience = 'student';
		}

		for ( $attempt = 1; $attempt <= self::MAX_SAVE_ATTEMPTS; $attempt++ ) {
			$row     = [
				'prompt_id'      => $prompt_id,
				'version_number' => $this->get_next_version_number( $prompt_id ),
				'subject'        => sanitize_text_field( $prompt_data['subject'] ?? '' ),
				'body'           => wp_kses_post( $prompt_data['body'] ?? '' ),
				// get_prompt_by_id() returns these as RAW JSON strings (SELECT *);
				// self::to_array() decodes-if-string so we store a single clean
				// encoding (the old code re-encoded the raw string → a
				// double-encoded value that rollback then decoded back to [] —
				// silently dropping attachments as well as lessons). DB v7.
				'attachments'    => wp_json_encode( self::to_array( $prompt_data['attachments'] ?? [] ) ),
				'linked_lessons' => wp_json_encode( array_map( 'absint', self::to_array( $prompt_data['linked_lessons'] ?? [] ) ) ),
				'placeholders'   => wp_json_encode( self::to_array( $prompt_data['placeholders'] ?? [] ) ),
				'audience'       => $audience,
				'day_offset'     => (int) ( $prompt_data['day_offset'] ?? 0 ),
				'changed_by'     => $changed_by,
				'change_source'  => sanitize_key( $change_source ),
				'created_at'     => current_time( 'mysql' ),
			];
			$formats = [ '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s' ];
			// D-21: NULL is a Session plan, so only a Notice is named. D-35: an ordinary prompt's
			// snapshot never names a column the history table may lack after a partial upgrade.
			if ( PromptRepository::TYPE_NOTICE === PromptRepository::type_of( $prompt_data ) ) {
				$row['prompt_type'] = PromptRepository::type_of( $prompt_data );
				$formats[]          = '%s';
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom plugin table write; not available via WP_Query.
			$result = $wpdb->insert( $this->table_name, $row, $formats );

			if ( false !== $result ) {
				return (int) $wpdb->insert_id;
			}

			// Only a lost race on the version number is worth retrying.
			if ( false === strpos( (string) $wpdb->last_error, 'Duplicate entry' ) ) {
				return 0;
			}
		}

		Logger::log_error(
			'Prompt version not saved: its version number was taken on every attempt',
			[
				'prompt_id' => $prompt_id,
				'attempts'  => self::MAX_SAVE_ATTEMPTS,
			]
		);

		return 0;
	}

	/**
	 * Get one page of a prompt's versions, newest first.
	 *
	 * Keyset paging on the UNIQUE (prompt_id, version_number) key: the page is the $limit
	 * versions numbered below $before_version (0 for the newest), so a page is one index
	 * range read however long the history, and a version saved between two page reads
	 * neither shifts nor repeats a row. Rows carry HISTORY_COLUMNS only; get_version_by_id()
	 * returns the full row.
	 *
	 * @param int $prompt_id      Prompt ID.
	 * @param int $before_version Return only versions numbered below this; 0 for the newest.
	 * @param int $limit          Maximum rows to return (at least 1).
	 * @return array Version rows.
	 */
	public function get_versions( int $prompt_id, int $before_version, int $limit ): array {
		global $wpdb;
		$columns = self::HISTORY_COLUMNS;
		$limit   = max( 1, $limit );
		$before  = $before_version > 0 ? $before_version : PHP_INT_MAX;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- $columns is the fixed HISTORY_COLUMNS identifier list; table bound via %i; custom plugin table, read caching handled at the service layer.
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT {$columns} FROM %i WHERE prompt_id = %d AND version_number < %d ORDER BY version_number DESC LIMIT %d",
				$this->table_name,
				$prompt_id,
				$before,
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Get a single version by ID.
	 *
	 * @param int $version_id Version row ID.
	 * @return array|null Version data or null.
	 */
	public function get_version_by_id( int $version_id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; not available via WP_Query, read caching handled at the service layer.
		$result = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d LIMIT 1',
				$this->table_name,
				$version_id
			),
			ARRAY_A
		);

		return ! empty( $result ) ? $result : null;
	}

	/**
	 * Get the next version number for a prompt.
	 *
	 * A locking read (FOR UPDATE): inside PromptVersionService::update_with_snapshot()'s
	 * transaction a plain SELECT is a REPEATABLE READ consistent read of the transaction's
	 * snapshot, which cannot see a version row another request committed since, so every
	 * duplicate-key retry would re-read the same stale MAX. A locking read sees the latest
	 * committed rows and holds the prompt's version range until COMMIT, so racing snapshots
	 * of one prompt take their numbers in turn. Under autocommit it is an ordinary read.
	 *
	 * @param int $prompt_id Prompt ID.
	 */
	private function get_next_version_number( int $prompt_id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table locking read for version allocation; not available via WP_Query, and must never come from a cache.
		$max = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT MAX(version_number) FROM %i WHERE prompt_id = %d FOR UPDATE',
				$this->table_name,
				$prompt_id
			)
		);

		return $max + 1;
	}

	/**
	 * Coerce a stored JSON field to an array, whether it arrives as an array or
	 * as the raw JSON string that get_prompt_by_id() returns (SELECT *). Returns
	 * [] for anything that is not a JSON array — so re-encoding is always a single,
	 * clean encoding rather than a double-encode of a raw string.
	 *
	 * @since 1.0.0
	 * @param mixed $value Array or JSON string.
	 * @return array
	 */
	private static function to_array( $value ): array {
		if ( is_array( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) && '' !== $value ) {
			$decoded = json_decode( $value, true );
			return is_array( $decoded ) ? $decoded : [];
		}
		return [];
	}

	/**
	 * Delete every version snapshot belonging to the given prompts.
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

		return $result;
	}
}
