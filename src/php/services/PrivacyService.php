<?php
/**
 * WordPress Privacy API integration.
 *
 * Registers personal-data exporters, erasers, and privacy-policy guidance
 * via the WP Privacy API. Also schedules a cron job to purge log rows older
 * than the configured retention window. Delivery records are purged only
 * once their course timeline has finished: the table is also the dedup ledger
 * that records which student has already received which week.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/ajax/EmailPrefsAjaxHandler.php';
require_once DHCC_PLUGIN_DIR . '/src/php/ajax/ViewModeAjaxHandler.php';
require_once DHCC_PLUGIN_DIR . '/src/php/repositories/PromptEditRepository.php';

/**
 * Privacy service.
 */
final class PrivacyService {

	private const CLEANUP_HOOK = 'dantian_course_cadence_privacy_cleanup';

	private const EXPORTER_KEY   = 'dantian-course-cadence';
	private const ERASER_KEY     = 'dantian-course-cadence';
	private const DEFAULT_RETAIN = 365; // days.

	/**
	 * Rows the retention cleanup deletes per statement (PERF-30).
	 */
	private const CLEANUP_BATCH = 1000;

	/**
	 * Items per personal-data export page (PERF-30).
	 */
	private const EXPORT_PAGE_SIZE = 500;

	/**
	 * Transient family holding an export's page snapshot, `{prefix}{user id}` (see
	 * StoredNames::TRANSIENT_FAMILIES).
	 */
	private const EXPORT_SNAPSHOT_PREFIX = 'dhcc_export_ceiling_';

	/**
	 * The exporter's sources, in export order.
	 *
	 * @var string[]
	 */
	private const EXPORT_SOURCES = [ 'edits', 'reviews', 'emails', 'preferences', 'audit_actor', 'audit_subject', 'versions', 'memberships' ];

	/**
	 * Every audit row kind whose metadata names a user other than the actor in the `user_id`
	 * column, and the metadata key that holds that user's id (PHP-16, OOS-2, OOS-3). Each entry
	 * is [ entity_type, action, key ]:
	 * - the catch-up dismiss/restore rows (PendingCatchupService) and the native-class
	 *   membership rows (NativeClassService::add_member() / remove_member()) name the student
	 *   in `student_id`;
	 * - the prompt update an approved suggestion writes (PromptEditService::apply_edit()) names
	 *   the suggesting trainer in `changed_by_trainer`; the approver is the actor.
	 *
	 * The exporter count, the export page and the eraser all read this list through
	 * subject_audit_rows(). A new audit writer that records another person's id in its metadata
	 * adds its entry here; the query takes four placeholders per entry.
	 *
	 * @var array<int, array{0:string, 1:string, 2:string}>
	 */
	private const SUBJECT_AUDIT_RULES = [
		[ 'course', 'dhcc_catchup_dismissed', 'student_id' ],
		[ 'course', 'dhcc_catchup_restored', 'student_id' ],
		[ 'class', 'member_added', 'student_id' ],
		[ 'class', 'member_removed', 'student_id' ],
		[ 'prompt', 'updated', 'changed_by_trainer' ],
	];

	/**
	 * Free-text metadata keys older prompt-edit audit rows copied from the edit row; the eraser
	 * strips them from the actor's rows (PRIV-H1).
	 *
	 * @var string[]
	 */
	private const AUTHORED_AUDIT_KEYS = [ 'reason', 'note' ];

	/**
	 * Course names looked up during one export call, by course reference. A page can hold hundreds of
	 * rows for a few courses, so each name is resolved once (reset at the start of each export call).
	 *
	 * @var array<int, string>
	 */
	private array $course_names = [];

	/**
	 * Register hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'wp_privacy_personal_data_exporters', [ $this, 'register_exporter' ] );
		add_filter( 'wp_privacy_personal_data_erasers', [ $this, 'register_eraser' ] );
		add_action( 'admin_init', [ $this, 'add_privacy_policy_content' ] );
		add_action( self::CLEANUP_HOOK, [ $this, 'run_cleanup' ] );
		add_action( 'deleted_user', [ $this, 'on_deleted_user' ] );
		add_action( 'remove_user_from_blog', [ $this, 'on_removed_from_site' ] );
	}

	// -------------------------------------------------------------------------
	// Exporter.
	// -------------------------------------------------------------------------

	/**
	 * Exporters.
	 *
	 * @param array $exporters Registered exporters array.
	 * @return array
	 */
	public function register_exporter( array $exporters ): array {
		$exporters[ self::EXPORTER_KEY ] = [
			'exporter_friendly_name' => __( 'Dantian Course Cadence', 'dantian-course-cadence' ),
			'callback'               => [ $this, 'export_personal_data' ],
		];
		return $exporters;
	}

	/**
	 * Export one page of the personal data this plugin holds about the user with $email_address.
	 *
	 * The data is the concatenation of EXPORT_SOURCES, in that order, each item formatted as before.
	 * Page $page holds items [($page - 1) * EXPORT_PAGE_SIZE, $page * EXPORT_PAGE_SIZE) of it, and
	 * `done` is true on the page that reaches its end (PERF-30). Core merges the pages by group and
	 * item id and appends each item's fields, so an item must never appear on two pages:
	 * - every SQL source pages by `id DESC`, which a retry or an edit does not move;
	 * - page 1 takes a snapshot (each table's highest id, each source's item count) that later pages
	 *   read, so a row written or a preference changed mid-export cannot shift a later page.
	 * A later page that finds no snapshot (expired) takes a new one.
	 *
	 * @param string $email_address Email address to export data for.
	 * @param int    $page          1-based page number.
	 * @return array{data: array, done: bool}
	 */
	public function export_personal_data( string $email_address, int $page = 1 ): array {
		$user = get_user_by( 'email', $email_address );
		if ( ! $user ) {
			return [
				'data' => [],
				'done' => true,
			];
		}

		$this->course_names = [];

		$user_id      = (int) $user->ID;
		$page         = max( 1, $page );
		$snapshot_key = self::EXPORT_SNAPSHOT_PREFIX . $user_id;
		$snapshot     = 1 === $page ? null : get_transient( $snapshot_key );
		$fresh        = ! self::is_export_snapshot( $snapshot );
		if ( $fresh ) {
			$snapshot = $this->take_export_snapshot( $user_id );
		}

		$window_start = ( $page - 1 ) * self::EXPORT_PAGE_SIZE;
		$window_end   = $window_start + self::EXPORT_PAGE_SIZE;
		$source_start = 0;
		$data_items   = [];
		foreach ( self::EXPORT_SOURCES as $source ) {
			$source_end = $source_start + $snapshot['counts'][ $source ];
			$from       = max( $window_start, $source_start );
			$to         = min( $window_end, $source_end );
			if ( $from < $to ) {
				$data_items = array_merge( $data_items, $this->export_source_items( $source, $user_id, $snapshot['ceilings'], $from - $source_start, $to - $from ) );
			}
			$source_start = $source_end;
		}

		$done = $window_end >= $source_start;
		if ( $done && ! $fresh ) {
			delete_transient( $snapshot_key );
		} elseif ( ! $done && $fresh ) {
			set_transient( $snapshot_key, $snapshot, HOUR_IN_SECONDS );
		}

		return [
			'data' => $data_items,
			'done' => $done,
		];
	}

	/**
	 * Whether $snapshot is a complete export snapshot as take_export_snapshot() builds it.
	 *
	 * @param mixed $snapshot Stored value.
	 * @return bool
	 */
	private static function is_export_snapshot( $snapshot ): bool {
		if ( ! is_array( $snapshot ) || ! isset( $snapshot['counts'], $snapshot['ceilings'] ) ) {
			return false;
		}
		foreach ( self::EXPORT_SOURCES as $source ) {
			if ( ! is_int( $snapshot['counts'][ $source ] ?? null ) ) {
				return false;
			}
		}
		foreach ( [ 'edits', 'emails', 'audit', 'versions' ] as $table ) {
			if ( ! is_int( $snapshot['ceilings'][ $table ] ?? null ) ) {
				return false;
			}
		}
		return is_string( $snapshot['ceilings']['memberships'] ?? null );
	}

	/**
	 * The bounds an export pages within: each table's highest id now (rows written later are left
	 * out), the latest membership time of the user, and each source's item count under them.
	 *
	 * @param int $user_id User ID.
	 * @return array{ceilings: array<string, int|string>, counts: array<string, int>}
	 */
	private function take_export_snapshot( int $user_id ): array {
		global $wpdb;

		$edit_table     = DatabaseHelper::sanitize_table_name( $wpdb->prefix . 'dhcc_prompt_edits' );
		$email_table    = DatabaseHelper::sanitize_table_name( $wpdb->prefix . 'dhcc_emails_sent' );
		$audit_table    = DatabaseHelper::sanitize_table_name( $wpdb->prefix . 'dhcc_audit_log' );
		$versions_table = DatabaseHelper::sanitize_table_name( $wpdb->prefix . 'dhcc_prompt_versions' );
		$owned          = Native\SharedClassSchema::privacy_owned_here();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- %i-bound identifiers; once per personal-data export, its bounds must be read live.
		$ceilings = [
			'edits'       => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', $edit_table ) ),
			'emails'      => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', $email_table ) ),
			'audit'       => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', $audit_table ) ),
			'versions'    => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', $versions_table ) ),
			'memberships' => $owned
				? (string) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(added_at) FROM %i WHERE student_id = %d', DatabaseHelper::sanitize_table_name( Native\SharedClassSchema::members_table() ), $user_id ) )
				: '',
		];

		$counts = [
			'edits'         => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE suggested_by = %d AND id <= %d', $edit_table, $user_id, $ceilings['edits'] ) ),
			'reviews'       => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE reviewed_by = %d AND id <= %d', $edit_table, $user_id, $ceilings['edits'] ) ),
			'emails'        => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND id <= %d', $email_table, $user_id, $ceilings['emails'] ) ),
			'preferences'   => count( $this->preference_items( $user_id ) ),
			'audit_actor'   => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND id <= %d', $audit_table, $user_id, $ceilings['audit'] ) ),
			'audit_subject' => count( $this->subject_audit_rows( $user_id, $ceilings['audit'] ) ),
			'versions'      => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE changed_by = %d AND id <= %d', $versions_table, $user_id, $ceilings['versions'] ) ),
			'memberships'   => $owned && '' !== $ceilings['memberships']
				? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE student_id = %d AND added_at <= %s', DatabaseHelper::sanitize_table_name( Native\SharedClassSchema::members_table() ), $user_id, $ceilings['memberships'] ) )
				: 0,
		];
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return [
			'ceilings' => $ceilings,
			'counts'   => $counts,
		];
	}

	/**
	 * Items $offset .. $offset + $limit - 1 of one export source.
	 *
	 * @param string                    $source   One of EXPORT_SOURCES.
	 * @param int                       $user_id  User ID.
	 * @param array<string, int|string> $ceilings The snapshot's bounds.
	 * @param int                       $offset   First item of the source to return.
	 * @param int                       $limit    Items to return.
	 * @return array<int, array<string, mixed>>
	 */
	private function export_source_items( string $source, int $user_id, array $ceilings, int $offset, int $limit ): array {
		switch ( $source ) {
			case 'edits':
				return $this->export_edit_items( $user_id, (int) $ceilings['edits'], $offset, $limit );
			case 'reviews':
				return $this->export_review_items( $user_id, (int) $ceilings['edits'], $offset, $limit );
			case 'emails':
				return $this->export_email_items( $user_id, (int) $ceilings['emails'], $offset, $limit );
			case 'preferences':
				return array_slice( $this->preference_items( $user_id ), $offset, $limit );
			case 'audit_actor':
				return $this->export_audit_actor_items( $user_id, (int) $ceilings['audit'], $offset, $limit );
			case 'audit_subject':
				return array_slice( $this->subject_audit_items( $user_id, (int) $ceilings['audit'] ), $offset, $limit );
			case 'versions':
				return $this->export_version_items( $user_id, (int) $ceilings['versions'], $offset, $limit );
			case 'memberships':
				return $this->export_membership_items( $user_id, (string) $ceilings['memberships'], $offset, $limit );
		}
		return [];
	}

	/**
	 * Trainer edit suggestions by this user.
	 *
	 * @param int $user_id User ID.
	 * @param int $ceiling Highest edit id of the snapshot.
	 * @param int $offset  Rows to skip.
	 * @param int $limit   Rows to return.
	 * @return array<int, array<string, mixed>>
	 */
	private function export_edit_items( int $user_id, int $ceiling, int $offset, int $limit ): array {
		global $wpdb;

		$edit_table = DatabaseHelper::sanitize_table_name( $wpdb->prefix . 'dhcc_prompt_edits' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- table name sanitized; personal-data exporter runs once per export request.
		$edits = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, prompt_id, suggested_subject, suggested_body, reason, status, review_note, created_at FROM %i WHERE suggested_by = %d AND id <= %d ORDER BY id DESC LIMIT %d OFFSET %d',
				$edit_table,
				$user_id,
				$ceiling,
				$limit,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$data_items = [];
		foreach ( (array) $edits as $edit ) {
			$data_items[] = [
				'group_id'    => 'dcc-prompt-edits',
				'group_label' => __( 'Guidance Prompt Edits', 'dantian-course-cadence' ),
				'item_id'     => 'dcc-edit-' . (int) $edit['id'],
				'data'        => [
					[
						'name'  => __( 'Edit ID', 'dantian-course-cadence' ),
						'value' => (int) $edit['id'],
					],
					[
						'name'  => __( 'Prompt ID', 'dantian-course-cadence' ),
						'value' => (int) $edit['prompt_id'],
					],
					[
						'name'  => __( 'Suggested subject', 'dantian-course-cadence' ),
						'value' => (string) $edit['suggested_subject'],
					],
					[
						'name'  => __( 'Suggested body', 'dantian-course-cadence' ),
						'value' => (string) $edit['suggested_body'],
					],
					[
						'name'  => __( 'Reason', 'dantian-course-cadence' ),
						'value' => (string) $edit['reason'],
					],
					[
						'name'  => __( 'Status', 'dantian-course-cadence' ),
						'value' => (string) $edit['status'],
					],
					[
						'name'  => __( 'Reason for rejection', 'dantian-course-cadence' ),
						// Only what the trainer is shown: an approval's note is the reviewer's own.
						'value' => 'rejected' === $edit['status'] ? (string) $edit['review_note'] : '',
					],
					[
						'name'  => __( 'Submitted at', 'dantian-course-cadence' ),
						'value' => $this->utc_time( (string) $edit['created_at'] ),
					],
				],
			];
		}
		return $data_items;
	}

	/**
	 * Trainer edit suggestions REVIEWED by this user (PRIV-3).
	 *
	 * The suggested_by source covers edits the user submitted; a user who only *reviewed* others'
	 * suggestions still has their reviewer identity and review note recorded here, which must
	 * appear in their export.
	 *
	 * @param int $user_id User ID.
	 * @param int $ceiling Highest edit id of the snapshot.
	 * @param int $offset  Rows to skip.
	 * @param int $limit   Rows to return.
	 * @return array<int, array<string, mixed>>
	 */
	private function export_review_items( int $user_id, int $ceiling, int $offset, int $limit ): array {
		global $wpdb;

		$edit_table = DatabaseHelper::sanitize_table_name( $wpdb->prefix . 'dhcc_prompt_edits' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- %i-bound identifier; personal-data exporter runs once per export request.
		$reviews = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, prompt_id, suggested_by, status, review_note, reviewed_at FROM %i WHERE reviewed_by = %d AND id <= %d ORDER BY id DESC LIMIT %d OFFSET %d',
				$edit_table,
				$user_id,
				$ceiling,
				$limit,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$data_items = [];
		foreach ( (array) $reviews as $review ) {
			$data_items[] = [
				'group_id'    => 'dcc-prompt-reviews',
				'group_label' => __( 'Guidance Prompt Edit Reviews', 'dantian-course-cadence' ),
				'item_id'     => 'dcc-review-' . (int) $review['id'],
				'data'        => [
					[
						'name'  => __( 'Prompt ID', 'dantian-course-cadence' ),
						'value' => (int) $review['prompt_id'],
					],
					[
						'name'  => __( 'Review decision', 'dantian-course-cadence' ),
						'value' => (string) $review['status'],
					],
					[
						'name'  => __( 'Review note', 'dantian-course-cadence' ),
						'value' => self::review_note_for_export( $review, $user_id ),
					],
					[
						'name'  => __( 'Reviewed at', 'dantian-course-cadence' ),
						'value' => $this->utc_time( (string) $review['reviewed_at'] ),
					],
				],
			];
		}
		return $data_items;
	}

	/**
	 * The two export rows that identify a course: its name (the provider's noun as the label, with
	 * the "<noun> #<id>" phrase when the provider cannot name it) and its ID.
	 *
	 * @param int $course_ref Opaque per-provider course reference.
	 * @return array<int, array{name:string, value:mixed}>
	 */
	private function course_rows( int $course_ref ): array {
		$labels = CourseHelper::labels();

		if ( ! isset( $this->course_names[ $course_ref ] ) ) {
			$name                              = trim( CourseHelper::name( $course_ref ) );
			$this->course_names[ $course_ref ] = '' !== $name ? $name : sprintf( $labels['ref_with_id'], $course_ref );
		}

		return [
			[
				'name'  => $labels['singular'],
				'value' => $this->course_names[ $course_ref ],
			],
			[
				/* translators: %s: the singular course noun for the active provider ("Course" or "Class"). */
				'name'  => sprintf( __( '%s ID', 'dantian-course-cadence' ), $labels['singular'] ),
				'value' => $course_ref,
			],
		];
	}

	/**
	 * A UTC-stored timestamp (audit log, delivery log, prompt edits, class memberships) as the site-zone wall clock with
	 * the zone shown ("2026-01-01 11:00:00 AEDT"). A value that is not a datetime is exported as stored.
	 *
	 * @param string $utc UTC MySQL datetime.
	 * @return string
	 */
	private function utc_time( string $utc ): string {
		$shown = DateHelper::format_utc_for_display( $utc, 'Y-m-d H:i:s T' );
		return '' !== $shown ? $shown : $utc;
	}

	/**
	 * A site-local timestamp (prompt versions: D0055) as written, with the site zone
	 * shown. Never shifted: the wall clock is kept and only the zone abbreviation for that moment is
	 * appended. A value that is not a datetime is exported as stored.
	 *
	 * @param string $local Site-local MySQL datetime.
	 * @return string
	 */
	private function local_time( string $local ): string {
		$shown = DateHelper::format_local_datetime_for_display( $local, 'Y-m-d H:i:s' );
		if ( '' === $shown ) {
			return $local;
		}

		try {
			$zone = ( new \DateTimeImmutable( $local, wp_timezone() ) )->format( 'T' );
		} catch ( \Exception $e ) {
			return $shown;
		}

		return $shown . ' ' . $zone;
	}

	/**
	 * Email delivery log for this user.
	 *
	 * @param int $user_id User ID.
	 * @param int $ceiling Highest delivery-row id of the snapshot.
	 * @param int $offset  Rows to skip.
	 * @param int $limit   Rows to return.
	 * @return array<int, array<string, mixed>>
	 */
	private function export_email_items( int $user_id, int $ceiling, int $offset, int $limit ): array {
		global $wpdb;

		$email_table = DatabaseHelper::sanitize_table_name( $wpdb->prefix . 'dhcc_emails_sent' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- table name sanitized; personal-data exporter runs once per export request.
		$emails = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, course_id, week_number, status, sent_at FROM %i WHERE user_id = %d AND id <= %d ORDER BY id DESC LIMIT %d OFFSET %d',
				$email_table,
				$user_id,
				$ceiling,
				$limit,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$data_items = [];
		foreach ( (array) $emails as $email ) {
			$data_items[] = [
				'group_id'    => 'dcc-email-delivery',
				'group_label' => __( 'Guidance Email Delivery Log', 'dantian-course-cadence' ),
				'item_id'     => 'dcc-email-' . (int) $email['id'],
				'data'        => [
					...$this->course_rows( (int) $email['course_id'] ),
					[
						'name'  => __( 'Week number', 'dantian-course-cadence' ),
						'value' => (int) $email['week_number'],
					],
					[
						'name'  => __( 'Delivery status', 'dantian-course-cadence' ),
						'value' => self::delivery_status_label( (string) $email['status'] ),
					],
					[
						'name'  => __( 'Sent at', 'dantian-course-cadence' ),
						'value' => $this->utc_time( (string) $email['sent_at'] ),
					],
				],
			];
		}
		return $data_items;
	}

	/**
	 * The user's stored preferences, as export items: a short list (at most five), built whole and
	 * sliced by the pager.
	 *
	 * @param int $user_id User ID.
	 * @return array<int, array<string, mixed>>
	 */
	private function preference_items( int $user_id ): array {
		$data_items = [];

		// --- Trainer view-mode preference ---
		// A per-site user option; a value saved before it was per site is the legacy
		// network-wide key. Each stored form is exported.
		foreach ( self::stored_user_option_forms( $user_id, ViewModeAjaxHandler::META_KEY ) as $form => $view_mode ) {
			if ( ! is_string( $view_mode ) || '' === $view_mode ) {
				continue;
			}
			$data_items[] = [
				'group_id'    => 'dcc-preferences',
				'group_label' => __( 'Guidance Preferences', 'dantian-course-cadence' ),
				'item_id'     => 'site' === $form ? 'dcc-view-mode-' . $user_id : 'dcc-view-mode-legacy-' . $user_id,
				'data'        => [
					[
						'name'  => 'site' === $form
							? __( 'Trainer view mode', 'dantian-course-cadence' )
							: __( 'Trainer view mode (saved for all sites, before preferences were kept per site)', 'dantian-course-cadence' ),
						'value' => $view_mode,
					],
				],
			];
		}

		// --- Email opt-out preference (PRIV-2) ---
		// Stored as a JSON array of course IDs the user has opted out of (see
		// EmailPrefsAjaxHandler::META_KEY), per site, with the legacy network-wide key as the
		// fallback. Export the actual list of each stored form, not a bare "opted out"
		// boolean — the raw value is truthy even when it is an empty "[]" (which actually
		// means "subscribed to all"), so the old boolean was both inaccurate and misleading.
		foreach ( self::stored_user_option_forms( $user_id, EmailPrefsAjaxHandler::META_KEY ) as $form => $email_optout ) {
			$optout_ids = array_values( array_filter( EmailPrefsAjaxHandler::decode_course_ids( $email_optout ) ) );
			$optout_val = $optout_ids
				? sprintf(
					/* translators: %s: comma-separated list of course IDs the user opted out of. */
					_n(
						'Opted out of guidance emails for course ID: %s',
						'Opted out of guidance emails for course IDs: %s',
						count( $optout_ids ),
						'dantian-course-cadence'
					),
					implode( ', ', $optout_ids )
				)
				: __( 'Subscribed to guidance emails for all courses', 'dantian-course-cadence' );
			$data_items[] = [
				'group_id'    => 'dcc-preferences',
				'group_label' => __( 'Guidance Preferences', 'dantian-course-cadence' ),
				'item_id'     => 'site' === $form ? 'dcc-email-optout-' . $user_id : 'dcc-email-optout-legacy-' . $user_id,
				'data'        => [
					[
						'name'  => 'site' === $form
							? __( 'Guidance email opt-out', 'dantian-course-cadence' )
							: __( 'Guidance email opt-out (saved for all sites, before preferences were kept per site)', 'dantian-course-cadence' ),
						'value' => $optout_val,
					],
				],
			];
		}

		// --- Trainer email opt-out (PRIV-L4) ---
		// A JSON list of the trainer email kinds the trainer opted out of, per site.
		$trainer_kinds = [
			EmailPrefsAjaxHandler::TRAINER_WEEKLY_GUIDANCE => __( 'Weekly trainer guidance', 'dantian-course-cadence' ),
			EmailPrefsAjaxHandler::TRAINER_EDIT_REVIEW     => __( 'Edit-review emails', 'dantian-course-cadence' ),
		];
		if ( self::stored_user_option_forms( $user_id, EmailPrefsAjaxHandler::TRAINER_META_KEY ) ) {
			$opted_out_kinds = array_values( array_intersect_key( $trainer_kinds, array_flip( EmailPrefsAjaxHandler::get_trainer_optout_categories( $user_id ) ) ) );
			$data_items[]    = [
				'group_id'    => 'dcc-preferences',
				'group_label' => __( 'Guidance Preferences', 'dantian-course-cadence' ),
				'item_id'     => 'dcc-trainer-email-optout-' . $user_id,
				'data'        => [
					[
						'name'  => __( 'Trainer email opt-out', 'dantian-course-cadence' ),
						'value' => $opted_out_kinds
							? sprintf(
								/* translators: %s: comma-separated list of trainer email kinds the trainer opted out of. */
								__( 'Opted out of: %s', 'dantian-course-cadence' ),
								implode( ', ', $opted_out_kinds )
							)
							: __( 'Subscribed to all trainer emails', 'dantian-course-cadence' ),
					],
				],
			];
		}

		// --- Trainer per-course session choice (D-09) ---
		// A JSON map, per site, of the courses on which the trainer receives the weekly trainer
		// guidance only in the weeks they run a tutorial or clinic.
		if ( self::stored_user_option_forms( $user_id, EmailPrefsAjaxHandler::TRAINER_COURSE_MODE_KEY ) ) {
			$own_session_ids = EmailPrefsAjaxHandler::get_trainer_own_session_courses( $user_id );
			$data_items[]    = [
				'group_id'    => 'dcc-preferences',
				'group_label' => __( 'Guidance Preferences', 'dantian-course-cadence' ),
				'item_id'     => 'dcc-trainer-course-mode-' . $user_id,
				'data'        => [
					[
						'name'  => __( 'Trainer guidance weeks', 'dantian-course-cadence' ),
						'value' => $own_session_ids
							? sprintf(
								/* translators: %s: comma-separated list of course IDs. */
								_n(
									'Only the weeks I run a tutorial or clinic, for course ID: %s',
									'Only the weeks I run a tutorial or clinic, for course IDs: %s',
									count( $own_session_ids ),
									'dantian-course-cadence'
								),
								implode( ', ', $own_session_ids )
							)
							: __( 'Every week, for all courses', 'dantian-course-cadence' ),
					],
				],
			];
		}
		return $data_items;
	}

	/**
	 * Audit-log entries attributed to this user.
	 *
	 * @param int $user_id User ID.
	 * @param int $ceiling Highest audit-row id of the snapshot.
	 * @param int $offset  Rows to skip.
	 * @param int $limit   Rows to return.
	 * @return array<int, array<string, mixed>>
	 */
	private function export_audit_actor_items( int $user_id, int $ceiling, int $offset, int $limit ): array {
		global $wpdb;

		$audit_table = DatabaseHelper::sanitize_table_name( $wpdb->prefix . 'dhcc_audit_log' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- table name sanitized; personal-data exporter runs once per export request.
		$audit_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, entity_type, entity_id, action, created_at FROM %i WHERE user_id = %d AND id <= %d ORDER BY id DESC LIMIT %d OFFSET %d',
				$audit_table,
				$user_id,
				$ceiling,
				$limit,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$data_items = [];
		foreach ( (array) $audit_rows as $row ) {
			$data_items[] = [
				'group_id'    => 'dcc-audit-log',
				'group_label' => __( 'Guidance Activity Log', 'dantian-course-cadence' ),
				'item_id'     => 'dcc-audit-' . (int) $row['id'],
				'data'        => [
					[
						'name'  => __( 'Action', 'dantian-course-cadence' ),
						'value' => (string) $row['action'],
					],
					[
						'name'  => __( 'Entity type', 'dantian-course-cadence' ),
						'value' => (string) $row['entity_type'],
					],
					[
						'name'  => __( 'Entity ID', 'dantian-course-cadence' ),
						'value' => (int) $row['entity_id'],
					],
					[
						'name'  => __( 'Recorded at', 'dantian-course-cadence' ),
						'value' => $this->utc_time( (string) $row['created_at'] ),
					],
				],
			];
		}
		return $data_items;
	}

	/**
	 * Audit-log entries that name this user as the subject (PHP-16), as export items.
	 *
	 * A catch-up dismiss/restore, or a native-class membership add/remove, is performed by an
	 * administrator (user_id) about a student; an approved suggestion's prompt update is performed
	 * by the approver about the trainer who suggested it. That person is recorded in the row's
	 * metadata (SUBJECT_AUDIT_RULES). Matched in PHP (subject_audit_rows()), so the list is built
	 * whole and sliced by the pager. A membership row names its class by id and role, as the
	 * membership group does; an approved-edit row names the prompt and the suggestion, as the
	 * edits group does; a catch-up row names its course and the weeks.
	 *
	 * @param int $user_id User ID.
	 * @param int $ceiling Highest audit-row id of the snapshot.
	 * @return array<int, array<string, mixed>>
	 */
	private function subject_audit_items( int $user_id, int $ceiling ): array {
		$data_items = [];
		foreach ( $this->subject_audit_rows( $user_id, $ceiling ) as $row ) {
			if ( 'class' === $row['entity_type'] ) {
				$context = [
					[
						'name'  => __( 'Class ID', 'dantian-course-cadence' ),
						'value' => (int) $row['entity_id'],
					],
					[
						'name'  => __( 'Role in class', 'dantian-course-cadence' ),
						'value' => (string) ( $row['metadata']['role'] ?? '' ),
					],
				];
			} elseif ( 'prompt' === $row['entity_type'] ) {
				$context = [
					[
						'name'  => __( 'Prompt ID', 'dantian-course-cadence' ),
						'value' => (int) $row['entity_id'],
					],
					[
						'name'  => __( 'Edit ID', 'dantian-course-cadence' ),
						'value' => absint( $row['metadata']['edit_id'] ?? 0 ),
					],
				];
			} else {
				$weeks   = array_values( array_filter( array_map( 'absint', (array) ( $row['metadata']['weeks'] ?? [] ) ) ) );
				$context = [
					...$this->course_rows( (int) $row['entity_id'] ),
					[
						'name'  => __( 'Weeks', 'dantian-course-cadence' ),
						'value' => implode( ', ', $weeks ),
					],
				];
			}
			$data_items[] = [
				'group_id'    => 'dcc-audit-log-subject',
				'group_label' => __( 'Guidance Activity Log (actions concerning you)', 'dantian-course-cadence' ),
				'item_id'     => 'dcc-audit-subject-' . (int) $row['id'],
				'data'        => [
					[
						'name'  => __( 'Action', 'dantian-course-cadence' ),
						'value' => (string) $row['action'],
					],
					...$context,
					[
						'name'  => __( 'Recorded at', 'dantian-course-cadence' ),
						'value' => $this->utc_time( (string) $row['created_at'] ),
					],
				],
			];
		}
		return $data_items;
	}

	/**
	 * Prompt version snapshots changed by this user (P-1).
	 *
	 * @param int $user_id User ID.
	 * @param int $ceiling Highest version-row id of the snapshot.
	 * @param int $offset  Rows to skip.
	 * @param int $limit   Rows to return.
	 * @return array<int, array<string, mixed>>
	 */
	private function export_version_items( int $user_id, int $ceiling, int $offset, int $limit ): array {
		global $wpdb;

		$versions_table = DatabaseHelper::sanitize_table_name( $wpdb->prefix . 'dhcc_prompt_versions' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- %i-bound identifier; personal-data exporter runs once per export request.
		$versions = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, prompt_id, version_number, subject, body, created_at FROM %i WHERE changed_by = %d AND id <= %d ORDER BY id DESC LIMIT %d OFFSET %d',
				$versions_table,
				$user_id,
				$ceiling,
				$limit,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$data_items = [];
		foreach ( (array) $versions as $version ) {
			$data_items[] = [
				'group_id'    => 'dcc-prompt-versions',
				'group_label' => __( 'Guidance Prompt Version History', 'dantian-course-cadence' ),
				'item_id'     => 'dcc-version-' . (int) $version['id'],
				'data'        => [
					[
						'name'  => __( 'Prompt ID', 'dantian-course-cadence' ),
						'value' => (int) $version['prompt_id'],
					],
					[
						'name'  => __( 'Version number', 'dantian-course-cadence' ),
						'value' => (int) $version['version_number'],
					],
					[
						'name'  => __( 'Subject', 'dantian-course-cadence' ),
						'value' => (string) $version['subject'],
					],
					[
						'name'  => __( 'Body', 'dantian-course-cadence' ),
						'value' => (string) $version['body'],
					],
					[
						'name'  => __( 'Recorded at', 'dantian-course-cadence' ),
						'value' => $this->local_time( (string) $version['created_at'] ),
					],
				],
			];
		}
		return $data_items;
	}

	/**
	 * Class / cohort membership (PRIV-1).
	 *
	 * The shared dthub_class_members table is co-owned with Dantian Training Hub. It is exported
	 * whenever the table exists and Training Hub is not running, whatever the active provider: the
	 * rows outlive a switch away from Native (PRIV-H3). When Training Hub runs it owns the table and
	 * its own privacy exporter covers it, so exporting it here too would double-handle the data.
	 * The table has no id column: it pages by its newest-first order, made total by its primary key,
	 * under the snapshot's latest membership time.
	 *
	 * @param int    $user_id User ID.
	 * @param string $ceiling Latest added_at of the user's memberships in the snapshot.
	 * @param int    $offset  Rows to skip.
	 * @param int    $limit   Rows to return.
	 * @return array<int, array<string, mixed>>
	 */
	private function export_membership_items( int $user_id, string $ceiling, int $offset, int $limit ): array {
		global $wpdb;

		if ( ! Native\SharedClassSchema::privacy_owned_here() ) {
			return [];
		}

		$members_table = DatabaseHelper::sanitize_table_name( Native\SharedClassSchema::members_table() );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- %i-bound identifier; personal-data exporter runs once per export request.
		$memberships = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT class_id, role, added_at FROM %i WHERE student_id = %d AND added_at <= %s ORDER BY added_at DESC, class_id DESC, role DESC LIMIT %d OFFSET %d',
				$members_table,
				$user_id,
				$ceiling,
				$limit,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$data_items = [];
		foreach ( (array) $memberships as $membership ) {
			$data_items[] = [
				'group_id'    => 'dcc-class-membership',
				'group_label' => __( 'Class / Cohort Membership', 'dantian-course-cadence' ),
				'item_id'     => 'dcc-membership-' . (int) $membership['class_id'] . '-' . sanitize_key( (string) $membership['role'] ),
				'data'        => [
					[
						'name'  => __( 'Class ID', 'dantian-course-cadence' ),
						'value' => (int) $membership['class_id'],
					],
					[
						'name'  => __( 'Role in class', 'dantian-course-cadence' ),
						'value' => (string) $membership['role'],
					],
					[
						'name'  => __( 'Added at', 'dantian-course-cadence' ),
						'value' => $this->utc_time( (string) $membership['added_at'] ),
					],
				],
			];
		}
		return $data_items;
	}

	/**
	 * The review note as the export shows it. An auto-approved suggestion stores no note (the
	 * reviewer is its submitter and the status is approved), so that case is worded here through
	 * the translation functions; the English literals earlier versions stored in the column are
	 * mapped to the same wording. Any other note is the reviewer's own text, returned as stored.
	 *
	 * @param array<string, mixed> $review  Row with suggested_by, status and review_note.
	 * @param int                  $user_id The reviewer being exported.
	 * @return string
	 */
	private static function review_note_for_export( array $review, int $user_id ): string {
		$note = $review['review_note'];

		if ( 'Auto-approved (trainer-verified)' === $note ) {
			return __( 'Auto-approved (trainer-verified)', 'dantian-course-cadence' );
		}

		if ( 'Auto-approved (administrator)' === $note
			|| ( null === $note && 'approved' === $review['status'] && (int) $review['suggested_by'] === $user_id )
		) {
			return __( 'Auto-approved (administrator)', 'dantian-course-cadence' );
		}

		return (string) $note;
	}

	/**
	 * The retention window in days: the `dhcc_log_retain_days` option when it is at least 1, the
	 * default otherwise. A stored 0 or a negative number is a corrupt value, not a request to
	 * keep everything forever, and not a request to purge everything either, so it reads as the
	 * default. The one definition the cleanup and the student-facing notice both use.
	 *
	 * @return int
	 */
	public static function retain_days(): int {
		$days = (int) get_option( 'dhcc_log_retain_days', self::DEFAULT_RETAIN );
		return $days >= 1 ? $days : self::DEFAULT_RETAIN;
	}

	/**
	 * Translated label for a delivery row's status, so a waived, failed or retried row does not
	 * read as delivered. An unknown status is returned as stored.
	 *
	 * @param string $status Stored `dhcc_emails_sent.status`.
	 * @return string
	 */
	private static function delivery_status_label( string $status ): string {
		switch ( $status ) {
			case 'sent':
				return __( 'Sent', 'dantian-course-cadence' );
			case 'failed':
				return __( 'Failed', 'dantian-course-cadence' );
			case 'waived':
				return __( 'Waived', 'dantian-course-cadence' );
			case 'retrying':
				return __( 'Retrying', 'dantian-course-cadence' );
			case EmailTrackingRepository::STATUS_SUPERSEDED:
				return __( 'Superseded', 'dantian-course-cadence' );
			default:
				return $status;
		}
	}

	// -------------------------------------------------------------------------
	// Eraser.
	// -------------------------------------------------------------------------

	/**
	 * Erasers.
	 *
	 * @param array $erasers Registered erasers array.
	 * @return array
	 */
	public function register_eraser( array $erasers ): array {
		$erasers[ self::ERASER_KEY ] = [
			'eraser_friendly_name' => __( 'Dantian Course Cadence', 'dantian-course-cadence' ),
			'callback'             => [ $this, 'erase_personal_data' ],
		];
		return $erasers;
	}

	/**
	 * Email_address.
	 *
	 * @param string $email_address Email address to erase data for.
	 * @param int    $page 1-based page number.
	 * @return array{items_removed: int, items_retained: int, messages: string[], done: bool}
	 */
	public function erase_personal_data( string $email_address, int $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $page required by WP Privacy API; this eraser handles all data in one pass.
		$user = get_user_by( 'email', $email_address );
		if ( ! $user ) {
			return [
				'items_removed'  => 0,
				'items_retained' => 0,
				'messages'       => [],
				'done'           => true,
			];
		}

		return $this->purge_user_records( (int) $user->ID, false ) + [ 'done' => true ];
	}

	/**
	 * Purge a deleted account's records (PRIV-M4).
	 *
	 * Fires after WordPress has deleted the user. On multisite every site the user belonged to
	 * has already been purged through remove_user_from_blog, so there is nothing left here.
	 *
	 * @param int $user_id ID of the deleted user.
	 */
	public function on_deleted_user( int $user_id ): void {
		if ( is_multisite() ) {
			return;
		}
		$this->purge_user_records( $user_id, true );
	}

	/**
	 * Purge a user's records on a site they were removed from (PRIV-M4, multisite).
	 *
	 * WordPress fires this inside the switched site, so the site-scoped tables resolve to it.
	 * A site where this plugin never created its tables holds nothing to purge.
	 *
	 * @param int $user_id ID of the user removed from the site.
	 */
	public function on_removed_from_site( int $user_id ): void {
		if ( ! $this->site_has_tables() ) {
			return;
		}
		$this->purge_user_records( $user_id, true );
	}

	/**
	 * Remove or anonymise every record this plugin holds about a user on the current site.
	 *
	 * Shared by the personal-data eraser ($account_gone false) and account deletion/removal
	 * ($account_gone true). With the account gone nothing is left to suppress, so the delivery
	 * ledger is deleted whatever the enrolment, and the preferences kept for this site (per-site
	 * user options) are deleted; the legacy network-wide user meta is left to WordPress, which
	 * deletes it with the account (on multisite it is network-wide, not this site's).
	 *
	 * @param int  $user_id      User ID.
	 * @param bool $account_gone Whether the account was deleted or removed from this site.
	 * @return array{items_removed: int, items_retained: int, messages: string[]}
	 */
	public function purge_user_records( int $user_id, bool $account_gone ): array {
		global $wpdb;

		$items_removed  = 0;
		$items_retained = 0;
		$messages       = [];

		// Remove trainer edit suggestions.
		$edit_table = DatabaseHelper::sanitize_table_name( $wpdb->prefix . 'dhcc_prompt_edits' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- erasure operation; the pending-count transient is cleared below.
		$deleted = $wpdb->delete( $edit_table, [ 'suggested_by' => $user_id ], [ '%d' ] );
		if ( false !== $deleted ) {
			$items_removed += (int) $deleted;
		}
		if ( $deleted ) {
			// Some of the removed suggestions may have been pending: the badge count is stale.
			PromptEditRepository::invalidate_pending_count();
		}

		// Remove the trainer's per-course session choice (D-11). Unlike the opt-outs, deleting it
		// restores the default of every week's operational guidance, not mail the user refused.
		$items_removed += self::delete_user_option_forms( $user_id, EmailPrefsAjaxHandler::TRAINER_COURSE_MODE_KEY, false );

		// Remove trainer view-mode preference, both stored forms (count only what existed).
		if ( ! $account_gone ) {
			$items_removed += self::delete_user_option_forms( $user_id, ViewModeAjaxHandler::META_KEY, true );
		}

		// The user left this site: the preferences kept for this site go with them (PRIV-M6).
		// The legacy network-wide values stay, because the user's other sites still read them;
		// WordPress deletes them with the account.
		if ( $account_gone ) {
			foreach ( [ EmailPrefsAjaxHandler::META_KEY, EmailPrefsAjaxHandler::TRAINER_META_KEY, ViewModeAjaxHandler::META_KEY ] as $option_key ) {
				$items_removed += self::delete_user_option_forms( $user_id, $option_key, false );
			}
		}

		// Strip free-text the user authored (a suggestion's reason, a review note) from the
		// metadata of the audit rows they performed (PRIV-H1). The text itself lives on the
		// edit row, handled above; older rows also carried a copy.
		$audit_table = DatabaseHelper::sanitize_table_name( $wpdb->prefix . 'dhcc_audit_log' );
		$rewritten   = $this->strip_authored_audit_metadata( $user_id );

		// Remove the user's id from rows that name them as the subject (PHP-16, OOS-3): the row
		// is kept for the audit trail, the key that named them (`student_id`,
		// `changed_by_trainer`) becomes 0.
		$subject_anon = 0;
		foreach ( $this->subject_audit_rows( $user_id ) as $row ) {
			$metadata                        = $row['metadata'];
			$metadata[ $row['subject_key'] ] = 0;
			if ( $this->update_audit_metadata( (int) $row['id'], $metadata ) ) {
				++$subject_anon;
			}
		}
		if ( $subject_anon ) {
			$items_retained += $subject_anon;
			$rewritten      += $subject_anon;
		}
		if ( $rewritten ) {
			$messages[] = sprintf(
				/* translators: %d: number of activity-log entries rewritten. */
				_n(
					'%d guidance activity-log entry had this user\'s personal details removed from its metadata; the entry is retained.',
					'%d guidance activity-log entries had this user\'s personal details removed from their metadata; the entries are retained.',
					$rewritten,
					'dantian-course-cadence'
				),
				$rewritten
			);
		}

		// Anonymise audit-log entries: the security/integrity audit trail is
		// retained, but the personal identifier is removed (user_id -> 0).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- table name sanitized; erasure operation, no cache to invalidate.
		$anonymised = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET user_id = 0 WHERE user_id = %d', $audit_table, $user_id ) );
		if ( $anonymised ) {
			$items_retained += (int) $anonymised;
			$messages[]      = __( 'Guidance activity-log entries were anonymised (the user identifier was removed) to preserve the integrity of the security audit trail.', 'dantian-course-cadence' );
		}

		// Anonymise prompt version snapshots (P-1): the version history is content
		// (prompt state over time) and is retained, but the personal author
		// identifier is removed (changed_by -> 0), mirroring the audit-log policy.
		$versions_table = DatabaseHelper::sanitize_table_name( $wpdb->prefix . 'dhcc_prompt_versions' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- %i-bound identifier; erasure operation, no cache to invalidate.
		$versions_anon = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET changed_by = 0 WHERE changed_by = %d', $versions_table, $user_id ) );
		if ( $versions_anon ) {
			$items_retained += (int) $versions_anon;
			$messages[]      = __( 'Guidance prompt version-history entries were anonymised (the author identifier was removed); the version content is retained.', 'dantian-course-cadence' );
		}

		// Anonymise trainer-edit REVIEWS performed by this user (PRIV-3): the review
		// decision on another user's suggestion is part of that suggestion's record and
		// is retained, but the reviewer's identity and their authored note are removed
		// (reviewed_by -> 0, review_note -> NULL). Rows the user SUBMITTED were already
		// deleted above (delete WHERE suggested_by), so this only touches reviews of
		// other users' suggestions.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- %i-bound identifier; erasure operation, no cache to invalidate.
		$reviews_anon = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET reviewed_by = 0, review_note = NULL WHERE reviewed_by = %d', $edit_table, $user_id ) );
		if ( $reviews_anon ) {
			$items_retained += (int) $reviews_anon;
			$messages[]      = __( 'Guidance prompt-edit reviews were anonymised (the reviewer identifier and review note were removed); the underlying suggestion is retained.', 'dantian-course-cadence' );
		}

		// Remove class/cohort membership rows (PRIV-1). Whenever the table exists and
		// Training Hub is not running, whatever the active provider (PRIV-H3) — when
		// it runs, Training Hub owns and erases them. Membership is the person's own
		// enrolment record (no integrity reason to retain it), so it is deleted, not
		// anonymised.
		if ( Native\SharedClassSchema::privacy_owned_here() ) {
			// Through the repository, so the request's memoised class rosters drop the user too.
			$deleted = Native\NativeClassRepository::delete_memberships_of_user( $user_id );
			if ( false !== $deleted ) {
				$items_removed += (int) $deleted;
			}
		}

		// The email opt-out is a suppression record and is always kept (PHP-15): a missing
		// opt-out means "subscribed", so deleting it would re-subscribe a user whose
		// enrolment outlives this erasure (Tutor LMS, LifterLMS, a Training Hub-owned table).
		if ( ! $account_gone && EmailPrefsAjaxHandler::get_optout_course_ids( $user_id ) ) {
			++$items_retained;
			$messages[] = __( 'The guidance email opt-out was retained so that no further guidance emails are sent to this user for the courses they opted out of.', 'dantian-course-cadence' );
		}

		// The trainer email opt-out is a suppression record too (PRIV-L4), kept for the same reason.
		if ( ! $account_gone && EmailPrefsAjaxHandler::get_trainer_optout_categories( $user_id ) ) {
			++$items_retained;
			$messages[] = __( 'The trainer email opt-out was retained so that the trainer emails this user opted out of are not sent to them again.', 'dantian-course-cadence' );
		}

		// The delivery log doubles as the ledger of which weeks the user has received. While
		// the user is still enrolled in any course (checked after the membership removal
		// above), deleting it would re-send every past week, so it is kept; with no enrolment
		// left it is deleted.
		$email_table = DatabaseHelper::sanitize_table_name( $wpdb->prefix . 'dhcc_emails_sent' );
		$provider    = $account_gone ? null : Providers\LmsProviderRegistry::active();
		if ( $provider && $provider->get_enrolled_courses( $user_id ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- %i-bound identifier; erasure operation, no cache entry.
			$kept = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $email_table, $user_id ) );
			if ( $kept ) {
				$items_retained += $kept;
				$messages[]      = __( 'Guidance email delivery records were retained because the user is still enrolled in a course: they record which weeks were already sent, so that past weeks are not sent again. They are deleted when the user is erased with no enrolment left.', 'dantian-course-cadence' );
			}
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- erasure operation; the delivery-stats cache is invalidated by mark_changed() below.
			$deleted = $wpdb->delete( $email_table, [ 'user_id' => $user_id ], [ '%d' ] );
			if ( false !== $deleted ) {
				$items_removed += (int) $deleted;
			}
			EmailTrackingRepository::mark_changed();
		}

		return [
			'items_removed'  => $items_removed,
			'items_retained' => $items_retained,
			'messages'       => $messages,
		];
	}

	/**
	 * The stored forms of a per-site user option: this site's value and the legacy
	 * network-wide value written before it was per site, each only when it exists.
	 *
	 * @param int    $user_id User ID.
	 * @param string $key     Option key (unprefixed).
	 * @return array<string, mixed> Keyed 'site' and/or 'legacy'.
	 */
	private static function stored_user_option_forms( int $user_id, string $key ): array {
		$forms = [];
		foreach ( self::user_option_meta_keys( $key ) as $form => $meta_key ) {
			if ( metadata_exists( 'user', $user_id, $meta_key ) ) {
				$forms[ $form ] = get_user_meta( $user_id, $meta_key, true );
			}
		}
		return $forms;
	}

	/**
	 * Delete a per-site user option for this site, and optionally its legacy network-wide form.
	 *
	 * @param int    $user_id     User ID.
	 * @param string $key         Option key (unprefixed).
	 * @param bool   $with_legacy Whether to delete the legacy network-wide value too.
	 * @return int Number of stored values deleted.
	 */
	private static function delete_user_option_forms( int $user_id, string $key, bool $with_legacy ): int {
		$deleted = 0;
		foreach ( self::user_option_meta_keys( $key ) as $form => $meta_key ) {
			if ( 'site' !== $form && ! $with_legacy ) {
				continue;
			}
			if ( metadata_exists( 'user', $user_id, $meta_key ) && delete_user_meta( $user_id, $meta_key ) ) {
				++$deleted;
			}
		}
		return $deleted;
	}

	/**
	 * The user meta keys of a per-site user option: this site's key, as update_user_option()
	 * writes it, and the bare network-wide key written before the value was per site.
	 *
	 * @param string $key Option key (unprefixed).
	 * @return array{site: string, legacy: string}
	 */
	private static function user_option_meta_keys( string $key ): array {
		global $wpdb;
		return [
			'site'   => $wpdb->get_blog_prefix() . $key,
			'legacy' => $key,
		];
	}

	/**
	 * Whether the current site holds this plugin's tables.
	 *
	 * @return bool
	 */
	private function site_has_tables(): bool {
		global $wpdb;

		$table = DatabaseHelper::get_audit_log_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- schema probe on user removal; no cache entry.
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Audit rows whose metadata names $user_id as the subject (SUBJECT_AUDIT_RULES), metadata decoded.
	 *
	 * Each rule matches its own entity type and action on its own metadata key, so an `updated`
	 * row of a timeline or a class is never read for `changed_by_trainer`. Matched in PHP rather
	 * than with JSON_EXTRACT: WordPress still supports MySQL versions without JSON functions. The
	 * LIKE is only a prefilter (it also matches 12 for 1), and it accepts the id stored as a JSON
	 * number or as a numeric string, because a writer that copies an id from a fetched row stores
	 * the string; the decoded value is compared exactly.
	 *
	 * @param int $user_id User ID.
	 * @param int $ceiling Highest audit-row id to read (an export's snapshot); 0 reads every row.
	 * @return array<int, array{id:int, action:string, entity_type:string, entity_id:int, metadata:array, created_at:string, subject_key:string}>
	 */
	private function subject_audit_rows( int $user_id, int $ceiling = 0 ): array {
		global $wpdb;

		$keys = [];
		$args = [];
		foreach ( self::SUBJECT_AUDIT_RULES as [ $entity_type, $action, $key ] ) {
			$keys[ $entity_type . '|' . $action ] = $key;
			array_push(
				$args,
				$entity_type,
				$action,
				'%' . $wpdb->esc_like( '"' . $key . '":' . $user_id ) . '%',
				'%' . $wpdb->esc_like( '"' . $key . '":"' . $user_id . '"' ) . '%'
			);
		}

		$audit_table = DatabaseHelper::sanitize_table_name( $wpdb->prefix . 'dhcc_audit_log' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- %i-bound identifier; personal-data export/erasure runs once per request, no cache entry. The rule clause is array_fill()ed once per SUBJECT_AUDIT_RULES entry and $args carries its four values per entry, which the sniff cannot count.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, action, entity_type, entity_id, metadata, created_at FROM %i WHERE ( ' . implode( ' OR ', array_fill( 0, count( self::SUBJECT_AUDIT_RULES ), '( entity_type = %s AND action = %s AND ( metadata LIKE %s OR metadata LIKE %s ) )' ) ) . ' ) AND id <= %d ORDER BY id DESC',
				$audit_table,
				...$args,
				...[ $ceiling > 0 ? $ceiling : PHP_INT_MAX ]
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$matched = [];
		foreach ( (array) $rows as $row ) {
			$key      = $keys[ (string) $row['entity_type'] . '|' . (string) $row['action'] ] ?? '';
			$metadata = json_decode( (string) $row['metadata'], true );
			if ( '' === $key || ! is_array( $metadata ) ) {
				continue;
			}
			$named = $metadata[ $key ] ?? null;
			if ( ! ( is_int( $named ) || ( is_string( $named ) && ctype_digit( $named ) ) ) || (int) $named !== $user_id ) {
				continue;
			}
			$matched[] = [
				'id'          => (int) $row['id'],
				'action'      => (string) $row['action'],
				'entity_type' => (string) $row['entity_type'],
				'entity_id'   => (int) $row['entity_id'],
				'metadata'    => $metadata,
				'created_at'  => (string) $row['created_at'],
				'subject_key' => $key,
			];
		}
		return $matched;
	}

	/**
	 * Remove the user-authored free-text keys from the metadata of the audit rows $user_id performed.
	 *
	 * @param int $user_id User ID (the actor, `user_id` column).
	 * @return int Rows rewritten.
	 */
	private function strip_authored_audit_metadata( int $user_id ): int {
		global $wpdb;

		$audit_table = DatabaseHelper::sanitize_table_name( $wpdb->prefix . 'dhcc_audit_log' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- %i-bound identifier; erasure operation, no cache entry.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, metadata FROM %i WHERE user_id = %d', $audit_table, $user_id ), ARRAY_A );

		$rewritten = 0;
		foreach ( (array) $rows as $row ) {
			$metadata = json_decode( (string) $row['metadata'], true );
			if ( ! is_array( $metadata ) ) {
				continue;
			}
			$stripped = array_diff_key( $metadata, array_flip( self::AUTHORED_AUDIT_KEYS ) );
			if ( count( $stripped ) === count( $metadata ) ) {
				continue;
			}
			if ( $this->update_audit_metadata( (int) $row['id'], $stripped ) ) {
				++$rewritten;
			}
		}
		return $rewritten;
	}

	/**
	 * Write an audit row's metadata back, JSON-encoded as AuditRepository::create_log() stores it.
	 *
	 * @param int   $log_id   Audit row ID.
	 * @param array $metadata Metadata to store.
	 * @return bool Whether the row was written.
	 */
	private function update_audit_metadata( int $log_id, array $metadata ): bool {
		global $wpdb;

		$audit_table = DatabaseHelper::sanitize_table_name( $wpdb->prefix . 'dhcc_audit_log' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- erasure operation; no cache to invalidate.
		$updated = $wpdb->update( $audit_table, [ 'metadata' => (string) wp_json_encode( $metadata ) ], [ 'id' => $log_id ], [ '%s' ], [ '%d' ] );
		return false !== $updated;
	}

	// -------------------------------------------------------------------------
	// Privacy policy content.
	// -------------------------------------------------------------------------

	/**
	 * Register plugin privacy policy content.
	 */
	public function add_privacy_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$content  = '<h2>' . esc_html__( 'Dantian Course Cadence', 'dantian-course-cadence' ) . '</h2>';
		$content .= '<p>' . esc_html__( 'This plugin stores data to deliver scheduled guidance emails to students and trainers enrolled in LMS courses.', 'dantian-course-cadence' ) . '</p>';
		// One list of what is stored, shared with the student notice (PRIV-M2).
		$content .= PrivacyDisclosure::policy_stores_html();
		$content .= '<h3>' . esc_html__( 'How data is used', 'dantian-course-cadence' ) . '</h3>';
		/**
		 * Filters the data-transfer sentence in the suggested privacy-policy text.
		 *
		 * The default states that nothing leaves the site. A distribution that transmits
		 * data off the site replaces this sentence so the suggested policy text stays accurate.
		 *
		 * @param string $statement Translated, plain-text sentence (escaped on output).
		 */
		$transfer_statement = apply_filters(
			'dantian_course_cadence_privacy_transfer_statement',
			__( 'No data is shared with third parties or transmitted off this site.', 'dantian-course-cadence' )
		);

		$content .= '<p>' . esc_html( PrivacyDisclosure::use_statement() ) . ' ' . esc_html( (string) $transfer_statement ) . '</p>';
		$content .= '<h3>' . esc_html__( 'Data retention', 'dantian-course-cadence' ) . '</h3>';
		$content .= '<p>' . esc_html( PrivacyDisclosure::retention_statement() ) . '</p>';
		$content .= '<p>' . esc_html( PrivacyDisclosure::uninstall_statement() ) . '</p>';

		wp_add_privacy_policy_content(
			__( 'Dantian Course Cadence', 'dantian-course-cadence' ),
			wp_kses_post( $content )
		);
	}

	// -------------------------------------------------------------------------
	// Cleanup cron (H-2)
	// -------------------------------------------------------------------------

	/**
	 * Schedule the cleanup cron if not already scheduled.
	 */
	public static function schedule_cleanup(): void {
		// Runs on every init: scheduling only, guarded by wp_next_scheduled().
		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time(), 'daily', self::CLEANUP_HOOK );
		}
	}

	/**
	 * Unschedule every instance of the cleanup cron on deactivation.
	 */
	public static function unschedule_cleanup(): void {
		wp_unschedule_hook( self::CLEANUP_HOOK );
	}

	/**
	 * Delete log rows older than the retention window.
	 *
	 * Audit-log rows are purged by age alone. Delivery records
	 * (dhcc_emails_sent, any status) are purged only when older than the cutoff
	 * AND their timeline no longer exists or has finished (same rule as
	 * TimelineService::has_ended(): end date before today's site-local date).
	 * Rolling timelines carry the far-future sentinel end date, so they are
	 * never purged. This is because the table doubles as the "has this student
	 * received this prompt?" ledger; purging a running course would make
	 * delivered weeks resurface as behind and be re-sent.
	 *
	 * Trainer suggestions that were approved or rejected are purged once reviewed longer ago
	 * than the cutoff (a pending one is never purged, and nothing else removes a suggestion
	 * by age). Prompt-version snapshots are content history: they are kept while their prompt
	 * exists and removed only when the prompt is gone, never by age. Class membership needs no
	 * step here: deleting a class already deletes its members
	 * (NativeClassService::delete_class_and_content()).
	 */
	public function run_cleanup(): void {
		global $wpdb;

		$retain_days = self::retain_days();

		$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( "-{$retain_days} days" ) );

		$audit_table = DatabaseHelper::sanitize_table_name( $wpdb->prefix . 'dhcc_audit_log' );
		$email_table = DatabaseHelper::get_emails_sent_table();
		$tl_table    = DatabaseHelper::get_timelines_table();
		$edit_table  = DatabaseHelper::get_prompt_edits_table();
		$ver_table   = DatabaseHelper::get_prompt_versions_table();
		$prompts_tbl = DatabaseHelper::get_prompts_table();
		$today_start = current_time( 'Y-m-d' ) . ' 00:00:00';

		// Each table is purged in batches of at most CLEANUP_BATCH rows, selected by primary key with
		// the rule's own predicate and then deleted by id (PERF-30): one statement never scans and
		// locks a whole table, and MySQL refuses a LIMIT on the multi-table DELETE the delivery and
		// version rules need. The bounds above are fixed for the whole run, so every batch applies
		// the same rule and the run ends with the same rows gone as one statement per table did.
		$this->delete_ids_in_batches(
			$audit_table,
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- %i-bound identifier; retention cleanup cron, no cache entry.
			static fn(): array => $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE created_at < %s ORDER BY id LIMIT %d', $audit_table, $cutoff, self::CLEANUP_BATCH ) )
		);
		$this->delete_ids_in_batches(
			$email_table,
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- %i-bound identifiers; retention cleanup cron, no cache entry.
			static fn(): array => $wpdb->get_col( $wpdb->prepare( 'SELECT e.id FROM %i e LEFT JOIN %i t ON t.id = e.timeline_id WHERE e.sent_at < %s AND ( t.id IS NULL OR t.end_date < %s ) ORDER BY e.id LIMIT %d', $email_table, $tl_table, $cutoff, $today_start, self::CLEANUP_BATCH ) )
		);
		EmailTrackingRepository::mark_changed();
		$this->delete_ids_in_batches(
			$edit_table,
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- %i-bound identifier; retention cleanup cron, no cache entry.
			static fn(): array => $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status IN ( 'approved', 'rejected' ) AND reviewed_at < %s ORDER BY id LIMIT %d", $edit_table, $cutoff, self::CLEANUP_BATCH ) )
		);
		$this->delete_ids_in_batches(
			$ver_table,
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- %i-bound identifiers; retention cleanup cron, no cache entry.
			static fn(): array => $wpdb->get_col( $wpdb->prepare( 'SELECT v.id FROM %i v LEFT JOIN %i p ON p.id = v.prompt_id WHERE p.id IS NULL ORDER BY v.id LIMIT %d', $ver_table, $prompts_tbl, self::CLEANUP_BATCH ) )
		);
	}

	/**
	 * Delete the rows $next_ids selects from $table, CLEANUP_BATCH at a time, until it selects none.
	 *
	 * $next_ids returns the ids of the next batch still matching the rule, at most CLEANUP_BATCH of
	 * them. The loop stops on a short batch (nothing more matches), and also when a DELETE fails or
	 * removes nothing, so a row the DELETE cannot remove can never make it spin.
	 *
	 * @param string   $table    Table to delete from; its primary key is `id`.
	 * @param callable $next_ids Selects the next batch of ids: `callable(): array`.
	 * @return int Rows deleted.
	 */
	private function delete_ids_in_batches( string $table, callable $next_ids ): int {
		global $wpdb;

		$deleted = 0;
		do {
			$ids   = array_values( array_filter( array_map( 'absint', (array) $next_ids() ) ) );
			$batch = count( $ids );
			if ( ! $batch ) {
				break;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- %i-bound identifier, one %d per id; retention cleanup cron, no cache entry.
			$removed = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN ( ' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' )', array_merge( [ $table ], $ids ) ) );
			if ( false === $removed || 0 === (int) $removed ) {
				break;
			}
			$deleted += (int) $removed;
		} while ( $batch >= self::CLEANUP_BATCH );

		return $deleted;
	}
}
