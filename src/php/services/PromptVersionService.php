<?php
/**
 * Service for prompt version tracking and rollback.
 *
 * Automatically snapshots prompt content before each update
 * and provides rollback to any prior version.
 *
 * @since 1.0.0
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/repositories/PromptVersionRepository.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptService.php';

/**
 * Prompt version service.
 */
final class PromptVersionService {

	/**
	 * Version repo.
	 *
	 * @var PromptVersionRepository
	 */
	private PromptVersionRepository $version_repo;
	/**
	 * Prompt service.
	 *
	 * @var PromptService
	 */
	private PromptService $prompt_service;

	/**
	 * Initialize the class.
	 */
	public function __construct() {
		$this->version_repo   = new PromptVersionRepository();
		$this->prompt_service = new PromptService();
	}

	/**
	 * Snapshot the current prompt state before an update.
	 *
	 * Call this BEFORE applying any changes to the prompt.
	 *
	 * @param int    $prompt_id     Prompt ID.
	 * @param int    $changed_by    User triggering the change.
	 * @param string $change_source Change source identifier.
	 * @return int Version row ID, or 0 if prompt not found.
	 */
	public function snapshot_before_update( int $prompt_id, int $changed_by = 0, string $change_source = 'manual' ): int {
		$prompt = $this->prompt_service->get_prompt_by_id( $prompt_id );
		if ( ! $prompt ) {
			return 0;
		}

		if ( ! $changed_by ) {
			$changed_by = get_current_user_id();
		}

		return $this->version_repo->save_version( $prompt_id, $prompt, $changed_by, $change_source );
	}

	/**
	 * Snapshot a prompt and apply an update to it as one atomic unit.
	 *
	 * The single owner of "version row + write": START TRANSACTION, snapshot the current state,
	 * write through PromptService::update_prompt(), then COMMIT. A failed write ROLLBACKs, so a
	 * failed update never leaves a spurious version row; a snapshot that saved no version row
	 * ROLLBACKs too, so an update never commits without the version of the state it replaced. Prompt caches are invalidated again
	 * after COMMIT (as PromptService::move_prompt() does), so a reader that repopulated them
	 * mid-transaction cannot keep serving the pre-update row.
	 *
	 * @since 1.0.0
	 * @param int    $prompt_id     Prompt ID.
	 * @param array  $data          Columns to write (merge-update; absent keys stay as stored).
	 * @param string $change_source Change source recorded on the version row.
	 * @param int    $changed_by    User making the change (0 = current user).
	 * @param int    $restored_version Version number being restored when $change_source is 'rollback'
	 *                                 (recorded in the audit row); 0 when unknown.
	 * @return bool True when the prompt exists and both the version row and the write were saved.
	 */
	public function update_with_snapshot( int $prompt_id, array $data, string $change_source = 'manual', int $changed_by = 0, int $restored_version = 0 ): bool {
		$existing = $this->prompt_service->get_prompt_by_id( $prompt_id );
		if ( ! $existing ) {
			return false;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control for the atomic snapshot-plus-write.
		$wpdb->query( 'START TRANSACTION' );

		if ( ! $this->snapshot_before_update( $prompt_id, $changed_by, $change_source ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
			$wpdb->query( 'ROLLBACK' );
			return false;
		}

		// A restore is audited as one 'version_restored' row naming the version, not as a plain update.
		$is_restore = 'rollback' === $change_source;
		$updated    = $is_restore
			? $this->prompt_service->update_prompt( $prompt_id, $data, 'version_restored', $restored_version > 0 ? [ 'restored_version' => $restored_version ] : [] )
			: $this->prompt_service->update_prompt( $prompt_id, $data );
		if ( ! $updated ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
			$wpdb->query( 'ROLLBACK' );
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
		$wpdb->query( 'COMMIT' );

		$this->prompt_service->invalidate_prompt_caches( (int) $existing['timeline_id'] );

		return true;
	}

	/**
	 * Get the newest page of a prompt's version history.
	 *
	 * @param int $prompt_id Prompt ID.
	 * @return array Version rows (newest first, one page); see get_history_page().
	 */
	public function get_history( int $prompt_id ): array {
		return $this->get_history_page( $prompt_id )['versions'];
	}

	/**
	 * Get one page of a prompt's version history, newest first.
	 *
	 * A page is at most `dhcc_prompt_version_history_page_size` versions (default 20, capped
	 * at 100) numbered below $before. Rows leave the body out: get_version() reads it.
	 *
	 * @param int $prompt_id Prompt ID.
	 * @param int $before    Return only versions numbered below this (the previous page's
	 *                       `next_before`); 0 for the newest page.
	 * @return array{versions: array, has_more: bool, next_before: int|null} The page; each
	 *         version carries `changed_by_name`, never the raw `changed_by` id. `next_before`
	 *         is the cursor for the next (older) page, or null on the last page.
	 */
	public function get_history_page( int $prompt_id, int $before = 0 ): array {
		$per_page = self::history_page_size();
		// One row past the page says whether an older page exists, without a COUNT.
		$versions = $this->version_repo->get_versions( $prompt_id, max( 0, $before ), $per_page + 1 );
		$has_more = count( $versions ) > $per_page;
		$versions = array_slice( $versions, 0, $per_page );

		// PERF-L1: prime the user cache in one query so the per-version get_user_by()
		// below resolves from cache instead of one query per version row.
		$changed_by_ids = array_values(
			array_unique(
				array_filter(
					array_map( static fn( $v ) => (int) ( $v['changed_by'] ?? 0 ), $versions )
				)
			)
		);
		if ( ! empty( $changed_by_ids ) ) {
			cache_users( $changed_by_ids );
		}

		$versions = array_map( [ self::class, 'present_version' ], $versions );
		$last     = end( $versions );

		return [
			'versions'    => $versions,
			'has_more'    => $has_more,
			'next_before' => $has_more && $last ? (int) $last['version_number'] : null,
		];
	}

	/**
	 * Get one version of a prompt with its body, for the history panel.
	 *
	 * @param int $prompt_id  Prompt ID.
	 * @param int $version_id Version row ID.
	 * @return array|null The version (the history row's keys plus `body` and `body_text`, the
	 *                    body as plain text for the panel's preview), or null when it does not
	 *                    exist or belongs to another prompt.
	 */
	public function get_version( int $prompt_id, int $version_id ): ?array {
		$version = $this->version_repo->get_version_by_id( $version_id );
		if ( ! $version || (int) $version['prompt_id'] !== $prompt_id ) {
			return null;
		}

		$row = [
			'body'      => (string) $version['body'],
			'body_text' => self::body_as_text( (string) $version['body'] ),
		];
		foreach ( [ 'id', 'prompt_id', 'version_number', 'subject', 'audience', 'day_offset', 'changed_by', 'change_source', 'created_at' ] as $key ) {
			$row[ $key ] = $version[ $key ] ?? null;
		}

		return self::present_version( $row );
	}

	/**
	 * A body as plain text, for the panel's preview: paragraph and line breaks kept as newlines,
	 * every tag removed, entities decoded. The panel renders it as text, never as HTML.
	 *
	 * @param string $body Stored body (HTML).
	 * @return string Plain text, trimmed.
	 */
	private static function body_as_text( string $body ): string {
		$body = (string) preg_replace( '#<br\s*/?>#i', "\n", $body );
		$body = (string) preg_replace( '#</(?:p|div|li|ul|ol|h[1-6]|blockquote|pre|tr)>#i', "\n\n", $body );
		$text = html_entity_decode( wp_strip_all_tags( $body ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = (string) preg_replace( "/\n{3,}/", "\n\n", str_replace( "\r\n", "\n", $text ) );

		return trim( $text );
	}

	/**
	 * The history page size: `dhcc_prompt_version_history_page_size`, 1 to 100, default 20.
	 */
	private static function history_page_size(): int {
		/**
		 * Filters how many versions one page of a prompt's history holds.
		 *
		 * @since 1.0.0
		 * @param int $per_page Versions per page. Default 20; clamped to 1–100.
		 */
		$per_page = (int) apply_filters( 'dhcc_prompt_version_history_page_size', 20 );

		return min( 100, max( 1, $per_page ) );
	}

	/**
	 * Shape a version row for the panel: the editor's name and a site-local display time.
	 *
	 * @param array $version Version row.
	 * @return array The row, with `changed_by_name` and `created_at_display`, without `changed_by`.
	 */
	private static function present_version( array $version ): array {
		$user                       = get_user_by( 'ID', (int) ( $version['changed_by'] ?? 0 ) );
		$version['changed_by_name'] = $user ? $user->display_name : __( 'Unknown', 'dantian-course-cadence' );
		// Version times are site-local: formatted in the site's date + time format, never shifted.
		$version['created_at_display'] = DateHelper::format_local_datetime_for_display( (string) ( $version['created_at'] ?? '' ) );
		// Data minimisation (PRIV-L1): the panel shows the editor's name, never the raw user id.
		unset( $version['changed_by'] );

		return $version;
	}

	/**
	 * Rollback a prompt to a specific version.
	 *
	 * Snapshots the current state, then applies the old version, as one unit.
	 *
	 * @param int $prompt_id  Prompt ID.
	 * @param int $version_id Version row ID to restore.
	 * @return bool True on success.
	 */
	public function rollback( int $prompt_id, int $version_id ): bool {
		if ( ! $this->prompt_service->get_prompt_by_id( $prompt_id ) ) {
			return false;
		}

		$version = $this->version_repo->get_version_by_id( $version_id );
		if ( ! $version || (int) $version['prompt_id'] !== $prompt_id ) {
			return false;
		}

		// Apply the old version to the prompt. subject/body/attachments are always
		// present; the DB v7 full-fidelity fields are restored ONLY when the
		// version actually captured them (non-NULL). A pre-v7 snapshot has NULL in
		// those columns, so we omit the key entirely and update_prompt() leaves the
		// prompt's current value untouched — exactly the historical behaviour for
		// old versions, with no guessing about lessons we never recorded.
		$payload = [
			'subject'     => $version['subject'],
			'body'        => $version['body'],
			'attachments' => self::decode_json_field( $version['attachments'] ?? '[]' ),
		];

		if ( null !== ( $version['linked_lessons'] ?? null ) ) {
			$payload['linked_lessons'] = self::decode_json_field( $version['linked_lessons'] );
		}
		if ( null !== ( $version['placeholders'] ?? null ) ) {
			$payload['placeholders'] = self::decode_json_field( $version['placeholders'] );
		}
		if ( null !== ( $version['audience'] ?? null ) ) {
			$payload['audience'] = (string) $version['audience'];
		}
		if ( null !== ( $version['day_offset'] ?? null ) ) {
			$payload['day_offset'] = (int) $version['day_offset'];
		}
		// D-21: a snapshot's type is restored, NULL (a pre-v2 or Session-plan snapshot) as guidance.
		// The repository writes the column only when that changes a Notice (D-35).
		$payload['prompt_type'] = (string) ( $version['prompt_type'] ?? PromptRepository::TYPE_GUIDANCE );

		// Snapshot of the current state and the restore commit or fail together.
		return $this->update_with_snapshot( $prompt_id, $payload, 'rollback', 0, (int) ( $version['version_number'] ?? 0 ) );
	}

	/**
	 * Decode a stored JSON array field to an array (or [] when malformed/empty).
	 *
	 * @since 1.0.0
	 * @param mixed $value JSON string or array.
	 * @return array
	 */
	private static function decode_json_field( $value ): array {
		if ( is_array( $value ) ) {
			return $value;
		}
		$decoded = json_decode( (string) $value, true );
		return is_array( $decoded ) ? $decoded : [];
	}
}
