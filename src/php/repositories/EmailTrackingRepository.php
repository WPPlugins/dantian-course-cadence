<?php
/**
 * Repository for email tracking data persistence and retrieval.
 * Tracks which emails have been sent to prevent duplicate sends and enable edit locking.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Email tracking repository.
 */
final class EmailTrackingRepository {

	/**
	 * Retry attempts a failed delivery gets before it is terminal.
	 *
	 * The single definition of "exhausted": a status='failed' row is retryable while
	 * retry_count < MAX_RETRIES (get_retryable_emails) and exhausted once
	 * retry_count >= MAX_RETRIES — the retry cron then never picks it up again, so
	 * the catch-up "received" predicate (EmailTrackingService::filter_unreceived_prompts)
	 * must stop treating it as delivered. Owned here, at the bottom of the
	 * repository -> service -> retry-service stack, so every layer can read it
	 * without a require cycle; EmailRetryService re-exposes it as its policy value.
	 */
	public const MAX_RETRIES = 3;

	/**
	 * Terminal status of a failed row whose prompt is no longer this email's content
	 * (it left the week, the timeline or the audience before a retry could send it).
	 *
	 * Distinct from 'waived' on purpose: a waiver is the operator's "Dismiss — no email"
	 * and claims the delivery, while a superseded row delivered nothing and claims
	 * nothing — neither "received" predicate counts it, so the prompt still goes out
	 * in its new week (record_sent() then converges the row to 'sent'). Delivery stats
	 * treat it like a waiver: neither sent nor failed.
	 */
	public const STATUS_SUPERSEDED = 'superseded';

	/**
	 * Delivery kind (DB v10, R-08): the row came from the weekly email. The column default.
	 */
	public const KIND_WEEKLY = 'weekly';

	/**
	 * Delivery kind (DB v10, R-08): the row came from a catch-up email (welcome, consolidated or
	 * pending catch-up). The retry re-sends a user's failed catch-up rows for a course as one
	 * catch-up email.
	 */
	public const KIND_CATCHUP = 'catchup';

	/**
	 * Transient holding the cached delivery-stats reports (EmailTrackingService).
	 *
	 * Deleted at the end of every request that wrote to the ledger, so the reports
	 * never outlive a write; uninstall clears it through StoredNames::TRANSIENTS.
	 */
	public const STATS_TRANSIENT = 'dhcc_delivery_stats';

	/**
	 * Option holding the delivery-stats cache generation (PR S1-04, 2026-11-09).
	 *
	 * A new unique token is written when a request first writes to the ledger and again at its
	 * shutdown flush. Each cached report records the generation it was computed under and is
	 * served only while that generation is current, so a reader that computed before a write
	 * and saved after the flush stores an entry nobody is served. A token, not a counter: a
	 * write needs no read, and two writers can never land on the same value. Not autoloaded.
	 */
	public const STATS_GENERATION_OPTION = 'dhcc_delivery_stats_generation';

	/**
	 * Rows written per multi-row delivery upsert.
	 */
	private const SENT_UPSERT_CHUNK = 100;

	/**
	 * Whether this request has written to the ledger since the stats cache was last valid.
	 *
	 * While true the cached reports are bypassed (read live, never stored), and the cache
	 * is deleted at shutdown. A flag rather than a delete per write, so the send loop
	 * does no extra I/O per recipient.
	 *
	 * @var bool
	 */
	private static bool $stats_dirty = false;

	/**
	 * Email tracking table name
	 *
	 * @var string
	 */
	private string $table_name;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->table_name = DatabaseHelper::sanitize_table_name( DatabaseHelper::get_emails_sent_table() );
	}

	/**
	 * Note that this request wrote to the delivery ledger.
	 *
	 * Every writer of dhcc_emails_sent calls this, including direct-SQL writers outside
	 * this class. The first call of a request moves the stats generation (one option write)
	 * and schedules the cache deletion for shutdown; later calls cost one boolean check.
	 *
	 * @return void
	 */
	public static function mark_changed(): void {
		if ( self::$stats_dirty ) {
			return;
		}
		self::$stats_dirty = true;
		self::bump_stats_generation();
		add_action( 'shutdown', [ self::class, 'flush_stats_cache' ] );
	}

	/**
	 * Delete the cached delivery-stats reports (runs at shutdown after a ledger write) and move
	 * the generation again, so a report another request computed during this one's writes is
	 * not served after them.
	 *
	 * @return void
	 */
	public static function flush_stats_cache(): void {
		self::bump_stats_generation();
		delete_transient( self::STATS_TRANSIENT );
	}

	/**
	 * The current delivery-stats cache generation ('' before the first ledger write).
	 *
	 * @return string
	 */
	public static function stats_generation(): string {
		return (string) get_option( self::STATS_GENERATION_OPTION, '' );
	}

	/**
	 * Move the delivery-stats cache generation to a new unique token.
	 *
	 * @return void
	 */
	private static function bump_stats_generation(): void {
		update_option( self::STATS_GENERATION_OPTION, wp_generate_uuid4(), false );
	}

	/**
	 * A writer's delivery kind: 'catchup' when it says so, otherwise the 'weekly' default.
	 *
	 * @param mixed $kind The caller's kind, if any.
	 * @return string self::KIND_WEEKLY or self::KIND_CATCHUP.
	 */
	private static function normalize_kind( $kind ): string {
		return self::KIND_CATCHUP === $kind ? self::KIND_CATCHUP : self::KIND_WEEKLY;
	}

	/**
	 * Whether this request wrote to the ledger, so the stats cache must not be read or stored.
	 *
	 * @return bool
	 */
	public static function has_unflushed_changes(): bool {
		return self::$stats_dirty;
	}

	/**
	 * Record that a prompt was delivered to a user (DB v6: a row is a PROMPT
	 * delivery unit — identity (user_id, prompt_id); course/timeline/week are
	 * denormalized position-at-send-time for stats and display).
	 *
	 * @param array $data Email tracking data — prompt_id is REQUIRED and > 0.
	 * @return int Insert ID, or 0 when prompt_id is missing/invalid (nothing written).
	 */
	public function record_sent( array $data ): int {
		$normalized = [
			'course_id'   => absint( $data['course_id'] ),
			'timeline_id' => absint( $data['timeline_id'] ),
			'week_number' => absint( $data['week_number'] ),
			'user_id'     => absint( $data['user_id'] ),
			'prompt_id'   => absint( $data['prompt_id'] ?? 0 ),
			'sent_at'     => $data['sent_at'] ?? DateHelper::get_current_mysql(),
			'kind'        => self::normalize_kind( $data['kind'] ?? null ),
		];

		// v6 guard: a caller bug that let 0 through would NOT read as a legacy row
		// (0 is not NULL) and would collide EVERY such row for a user under the
		// (user_id, prompt_id) unique — the upsert would silently merge distinct
		// prompt deliveries into one. Refuse loudly instead.
		if ( $normalized['prompt_id'] < 1 ) {
			if ( class_exists( Logger::class ) ) {
				Logger::log_error( 'record_sent refused: prompt_id missing/invalid', [ 'data' => $data ] );
			}
			return 0;
		}

		global $wpdb;

		// R-17 semantics on the v6 identity: idempotent upsert under UNIQUE
		// (user_id, prompt_id) — an overlapping-cron / retry / manual-redispatch race
		// is a no-op instead of a duplicate row. A successful send is authoritative —
		// it converges any prior 'failed' row to 'sent'. LAST_INSERT_ID(id) keeps the
		// returned id pointing at the surviving row. %i binds the table identifier;
		// the security NotPrepared sniff stays live.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write; not available via WP_Query.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i ( course_id, timeline_id, week_number, user_id, prompt_id, sent_at, status, kind )
				VALUES ( %d, %d, %d, %d, %d, %s, 'sent', %s )
				ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID( id ), status = 'sent', sent_at = VALUES( sent_at ), last_error = NULL, kind = VALUES( kind ), week_number = VALUES( week_number )",
				$this->table_name,
				$normalized['course_id'],
				$normalized['timeline_id'],
				$normalized['week_number'],
				$normalized['user_id'],
				$normalized['prompt_id'],
				$normalized['sent_at'],
				$normalized['kind']
			)
		);
		// Read the id before mark_changed(): its first call of a request may add the stats
		// generation option, and that INSERT would move insert_id to the wp_options row.
		$row_id = (int) $wpdb->insert_id;
		self::mark_changed();

		return $row_id;
	}

	/**
	 * Record several prompt deliveries in one multi-row upsert (chunked).
	 *
	 * Each row is normalised and validated exactly as record_sent() does, and the upsert
	 * has the same UNIQUE (user_id, prompt_id) semantics: a re-send refreshes the row and a
	 * prior 'failed' row converges to 'sent' with last_error NULL. Only the
	 * LAST_INSERT_ID( id ) trick is dropped, since no id is returned.
	 *
	 * @param array<int,array> $rows Rows in record_sent()'s shape; prompt_id is REQUIRED and > 0.
	 * @return int Rows submitted (refused rows excluded).
	 */
	public function record_sent_many( array $rows ): int {
		$values = [];
		foreach ( $rows as $data ) {
			$normalized = [
				'course_id'   => absint( $data['course_id'] ),
				'timeline_id' => absint( $data['timeline_id'] ),
				'week_number' => absint( $data['week_number'] ),
				'user_id'     => absint( $data['user_id'] ),
				'prompt_id'   => absint( $data['prompt_id'] ?? 0 ),
				'sent_at'     => $data['sent_at'] ?? DateHelper::get_current_mysql(),
				'kind'        => self::normalize_kind( $data['kind'] ?? null ),
			];

			// Same v6 guard as record_sent(): a prompt_id of 0 would merge distinct deliveries.
			if ( $normalized['prompt_id'] < 1 ) {
				if ( class_exists( Logger::class ) ) {
					Logger::log_error( 'record_sent refused: prompt_id missing/invalid', [ 'data' => $data ] );
				}
				continue;
			}

			$values[] = $normalized;
		}

		if ( empty( $values ) ) {
			return 0;
		}

		global $wpdb;
		foreach ( array_chunk( $values, self::SENT_UPSERT_CHUNK ) as $chunk ) {
			$tuples = implode( ', ', array_fill( 0, count( $chunk ), "( %d, %d, %d, %d, %d, %s, 'sent', %s )" ) );
			$params = [ $this->table_name ];
			foreach ( $chunk as $row ) {
				array_push( $params, $row['course_id'], $row['timeline_id'], $row['week_number'], $row['user_id'], $row['prompt_id'], $row['sent_at'], $row['kind'] );
			}

			// The record_sent() upsert, one tuple per row; VALUES() kept for MariaDB.
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write; table via %i, one generated placeholder tuple per row.
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO %i ( course_id, timeline_id, week_number, user_id, prompt_id, sent_at, status, kind )
					VALUES $tuples
					ON DUPLICATE KEY UPDATE status = 'sent', sent_at = VALUES( sent_at ), last_error = NULL, kind = VALUES( kind ), week_number = VALUES( week_number )",
					...$params
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		}
		self::mark_changed();

		return count( $values );
	}

	/**
	 * Has anything of a timeline's week actually been delivered (status 'sent')?
	 *
	 * Per timeline, not per course: a course's other timelines (another year's run of it) sent
	 * their own weeks, which say nothing about this one's. Failed and waived rows delivered
	 * nothing and do not count.
	 *
	 * @param int $timeline_id Timeline ID.
	 * @param int $week_number Week number.
	 * @return bool True if anything of the week was delivered.
	 */
	public function has_sent_for_timeline_week( int $timeline_id, int $week_number ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; not available via WP_Query, caching at the service layer.
		$count = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE timeline_id = %d AND week_number = %d AND status = %s',
				$this->table_name,
				$timeline_id,
				$week_number,
				'sent'
			)
		);

		// If query failed (e.g., table doesn't exist), return false (no emails sent).
		if ( $wpdb->last_error ) {
			return false;
		}

		return $count > 0;
	}

	/**
	 * The week numbers of a timeline that have had anything delivered (status 'sent').
	 *
	 * Per timeline, as has_sent_for_timeline_week(). Returns a set (array_flip'd for O(1)
	 * isset checks).
	 *
	 * @param int $timeline_id Timeline ID.
	 * @return array<int, int> Keys are week numbers that have been sent; values are original array indices.
	 */
	public function get_sent_weeks_for_timeline( int $timeline_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; not available via WP_Query, caching at the service layer.
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT week_number FROM %i WHERE timeline_id = %d AND status = %s',
				$this->table_name,
				$timeline_id,
				'sent'
			)
		);

		if ( $wpdb->last_error || ! is_array( $rows ) ) {
			return [];
		}

		return array_flip( array_map( 'intval', $rows ) );
	}

	/**
	 * D-44 (1.1.0): who has been sent each week of a timeline, for the Weekly Prompts list.
	 * One query for the whole timeline. Only `sent` rows count: failed, waived and superseded
	 * rows delivered nothing to the reader of that list.
	 *
	 * @param int $timeline_id Timeline ID.
	 * @return array<int, array<int, true>> week_number => set of user IDs with a sent row.
	 */
	public function get_sent_users_by_week( int $timeline_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; not available via WP_Query, one read per list request.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT DISTINCT week_number, user_id FROM %i WHERE timeline_id = %d AND status = %s',
				$this->table_name,
				$timeline_id,
				'sent'
			),
			ARRAY_A
		);

		if ( $wpdb->last_error || ! is_array( $rows ) ) {
			return [];
		}

		$by_week = [];
		foreach ( $rows as $row ) {
			$by_week[ (int) $row['week_number'] ][ (int) $row['user_id'] ] = true;
		}

		return $by_week;
	}

	/**
	 * Batch dual-read dedupe map (DB v6): which of this week's prompts has each
	 * user already received?
	 *
	 * Two branches, matching the content-identity model:
	 *   1. CONTENT — a row whose prompt_id matches (prompt ids are globally
	 *      unique, so no course/week scoping is needed).
	 *   2. LEGACY  — a pre-v6 row (prompt_id IS NULL) for this (course, week)
	 *      vouches only for prompts of ITS OWN timeline's week (a prompt row with
	 *      no timeline_id is vouched by none) that already existed when it was sent:
	 *      sent_at (UTC) >= created_at converted site-local → UTC per-timestamp
	 *      (DST-correct — see DateHelper::site_local_to_utc()).
	 *
	 * Status is deliberately ignored in both branches (mirrors the pre-v6
	 * user_received_email): a 'failed' row claims the delivery because the
	 * retry cron owns it — counting it stops the weekly cron double-claiming.
	 * The one exception is a STATUS_SUPERSEDED row: the retry dropped it because
	 * its prompt is no longer that week's content, it delivered nothing, and the
	 * prompt must still go out in its new week.
	 *
	 * One query per branch regardless of user count (preserves the PERF-3
	 * one-query-per-distinct-week dispatch shape).
	 *
	 * @param int   $course_id    Course ID (legacy-branch scope).
	 * @param int   $week_number  Week number (legacy-branch scope).
	 * @param array $week_prompts Prompt rows for this week (need id, timeline_id + created_at).
	 * @param int[] $user_ids     Candidate user IDs.
	 * @return array<int, array<int, bool>> Map of user_id => set of received prompt IDs.
	 */
	public function get_received_prompts_map( int $course_id, int $week_number, array $week_prompts, array $user_ids ): array {
		$user_ids   = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );
		$prompt_ids = array_values( array_unique( array_filter( array_map( static fn( $p ) => (int) ( $p['id'] ?? 0 ), $week_prompts ) ) ) );
		if ( empty( $user_ids ) || empty( $prompt_ids ) ) {
			return [];
		}

		global $wpdb;
		$map = [];

		// Branch 1 — content match.
		$uid_ph = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
		$pid_ph = implode( ',', array_fill( 0, count( $prompt_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; table via %i, dynamic IN lists via generated %d placeholders; caching at the service layer.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, prompt_id FROM %i WHERE user_id IN ( $uid_ph ) AND prompt_id IN ( $pid_ph ) AND ( status IS NULL OR status <> %s )",
				...array_merge( [ $this->table_name ], $user_ids, $prompt_ids, [ self::STATUS_SUPERSEDED ] )
			),
			ARRAY_A
		);
		foreach ( (array) $rows as $row ) {
			$map[ (int) $row['user_id'] ][ (int) $row['prompt_id'] ] = true;
		}

		// Branch 2 — legacy fallback: each NULL row vouches per-prompt by creation time, for prompts of
		// its own timeline only (a week number belongs to a timeline, not to the course).
		$legacy = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, timeline_id, sent_at FROM %i WHERE course_id = %d AND week_number = %d AND prompt_id IS NULL AND user_id IN ( $uid_ph ) AND ( status IS NULL OR status <> %s )",
				...array_merge( [ $this->table_name, $course_id, $week_number ], $user_ids, [ self::STATUS_SUPERSEDED ] )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! empty( $legacy ) ) {
			// Convert each prompt's site-local created_at once (not per legacy row), by timeline.
			$created_utc = [];
			foreach ( $week_prompts as $p ) {
				$pid = (int) ( $p['id'] ?? 0 );
				if ( $pid > 0 ) {
					$created_utc[ (int) ( $p['timeline_id'] ?? 0 ) ][ $pid ] = DateHelper::site_local_to_utc( (string) ( $p['created_at'] ?? '' ) );
				}
			}
			foreach ( (array) $legacy as $row ) {
				$uid     = (int) $row['user_id'];
				$sent_at = (string) $row['sent_at'];
				foreach ( $created_utc[ (int) $row['timeline_id'] ] ?? [] as $pid => $created ) {
					if ( $sent_at >= $created ) {
						$map[ $uid ][ $pid ] = true;
					}
				}
			}
		}

		return $map;
	}

	/**
	 * Shift legacy (prompt_id IS NULL) rows' week_number up by one from a
	 * position, in LOCKSTEP with a week insertion (DB v6).
	 *
	 * A legacy row means "this user got the content that WAS at week W" — when
	 * insert_week() moves that content to W+1, the row must follow it or the
	 * dual-read predicate inverts (old content re-sent, new content marked
	 * sent). Prompt-keyed rows are deliberately NOT shifted: their week_number
	 * is position-at-send-time (a historical fact for stats), and their dedupe
	 * runs on prompt_id. MUST be called inside the same transaction as
	 * PromptRepository::shift_weeks_up().
	 *
	 * @param int $timeline_id Timeline ID.
	 * @param int $position    First week number to shift (inclusive).
	 * @return int|false Rows shifted, or false on error.
	 */
	public function shift_legacy_week_rows( int $timeline_id, int $position ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write inside the insert_week transaction; not available via WP_Query.
		$shifted = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET week_number = week_number + 1 WHERE timeline_id = %d AND week_number >= %d AND prompt_id IS NULL',
				$this->table_name,
				$timeline_id,
				$position
			)
		);
		self::mark_changed();

		return $shifted;
	}

	/**
	 * Count legacy (prompt_id IS NULL) delivery rows at one week of a timeline.
	 *
	 * A legacy row vouches by POSITION, not content: it claims "this user got
	 * whatever was at week W". It is therefore the one thing that makes moving a
	 * single prompt unsafe — the row cannot follow the prompt unless the week
	 * holds exactly one prompt (see PromptService::get_move_preflight()).
	 *
	 * @since 1.0.0
	 * @param int $timeline_id Timeline ID.
	 * @param int $week_number Week number.
	 * @return int Legacy row count.
	 */
	public function count_legacy_rows_for_week( int $timeline_id, int $week_number ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; not available via WP_Query, called only on the admin move path.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE timeline_id = %d AND week_number = %d AND prompt_id IS NULL',
				$this->table_name,
				$timeline_id,
				$week_number
			)
		);
	}

	/**
	 * Count prompt-keyed delivery rows for one prompt (DB v6 content identity).
	 *
	 * Drives the "N people have already received this" advisory on the move
	 * dialog. Every recipient counts: trainers too, for a trainer or 'both' prompt. These rows are SAFE across a move — dedupe runs on prompt_id, so
	 * they follow their content automatically; their week_number stays as
	 * position-at-send-time history.
	 *
	 * @since 1.0.0
	 * @param int $prompt_id Prompt ID.
	 * @return int Delivery row count.
	 */
	public function count_sent_for_prompt( int $prompt_id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; not available via WP_Query, called only on the admin move path.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE prompt_id = %d',
				$this->table_name,
				$prompt_id
			)
		);
	}

	/**
	 * How many of one prompt's deliveries a re-send would change (1.1.0, D-31): its `sent`,
	 * `failed` and pre-status (NULL) rows, the set supersede_prompt_deliveries() marks.
	 * `waived` and already `superseded` rows are not counted.
	 *
	 * @param int $prompt_id Prompt ID.
	 * @return int Rows.
	 */
	public function count_resendable_for_prompt( int $prompt_id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; not available via WP_Query, called only on the admin move path.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE prompt_id = %d AND ( status IS NULL OR status IN ( 'sent', 'failed' ) )",
				$this->table_name,
				$prompt_id
			)
		);
	}

	/**
	 * Mark one prompt's deliveries to be sent again in a later week (1.1.0, D-31).
	 *
	 * Its `sent` and `failed` rows (and any from before delivery statuses, whose status is NULL) become STATUS_SUPERSEDED with the new week, so the "received"
	 * predicates stop counting them and the prompt goes out again in that week (record_sent()
	 * then converges each row back to `sent`). A failed row is included because the retry would
	 * otherwise still own it. `waived` rows are left alone: an operator's waiver stands.
	 *
	 * @param int $prompt_id   Prompt ID.
	 * @param int $target_week The week the prompt now sits in.
	 * @return int|false Rows changed, or false on a write error.
	 */
	public function supersede_prompt_deliveries( int $prompt_id, int $target_week ): int|false {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write on the admin move path.
		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = %s, week_number = %d WHERE prompt_id = %d AND ( status IS NULL OR status IN ( 'sent', 'failed' ) )",
				$this->table_name,
				self::STATUS_SUPERSEDED,
				$target_week,
				$prompt_id
			)
		);
		if ( false === $changed ) {
			return false;
		}
		self::mark_changed();
		return (int) $changed;
	}

	/**
	 * Distinct user IDs holding a legacy (prompt_id IS NULL) delivery row at one
	 * week of a timeline.
	 *
	 * Used by the audience-split move to partition legacy rows by recipient role:
	 * a user in the course's instructor list received the trainer email; everyone
	 * else received the student email (dispatch defines student recipients as
	 * enrolled-minus-instructors, so the two sets are disjoint by construction).
	 *
	 * @since 1.0.0
	 * @param int $timeline_id Timeline ID.
	 * @param int $week_number Week number.
	 * @return int[] Distinct user IDs.
	 */
	public function get_legacy_user_ids( int $timeline_id, int $week_number ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; not available via WP_Query, called only on the admin move path.
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT user_id FROM %i WHERE timeline_id = %d AND week_number = %d AND prompt_id IS NULL',
				$this->table_name,
				$timeline_id,
				$week_number
			)
		);
		return array_values( array_unique( array_filter( array_map( 'intval', (array) $rows ) ) ) );
	}

	/**
	 * Re-point the legacy (prompt_id IS NULL) delivery rows of SPECIFIC users from
	 * one week to another, in lockstep with an audience-split move (DB v6).
	 *
	 * The audience-aware counterpart to move_legacy_rows_for_week(): when a
	 * [student, trainer] week is split, only the rows belonging to the moving
	 * prompt's audience follow it — the sibling's recipients keep their rows at
	 * the old week. MUST be called inside the same transaction as
	 * PromptRepository::set_week_number().
	 *
	 * @since 1.0.0
	 * @param int   $timeline_id Timeline ID.
	 * @param int   $from_week   Week the rows currently sit at.
	 * @param int   $to_week     Week they move to.
	 * @param int[] $user_ids    Users whose legacy rows move (the moving prompt's audience).
	 * @return int|false Rows moved (0 when the user set is empty), or false on error.
	 */
	public function move_legacy_rows_for_users( int $timeline_id, int $from_week, int $to_week, array $user_ids ) {
		$user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );
		if ( empty( $user_ids ) ) {
			return 0;
		}
		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write inside the move_prompt transaction; table via %i, dynamic IN list via generated %d placeholders.
		$moved = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET week_number = %d WHERE timeline_id = %d AND week_number = %d AND prompt_id IS NULL AND user_id IN ( $placeholders )",
				...array_merge( [ $this->table_name, $to_week, $timeline_id, $from_week ], $user_ids )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		self::mark_changed();

		return $moved;
	}

	/**
	 * Re-point ALL legacy (prompt_id IS NULL) delivery rows from one week to
	 * another, in LOCKSTEP with a single-prompt move (DB v6).
	 *
	 * Only ever called when the source week holds exactly ONE prompt, so the
	 * legacy rows unambiguously refer to the prompt being moved and must follow
	 * it — otherwise the dual-read predicate in get_received_prompts_map()
	 * inverts (moved content re-sent, whatever lands at the old week marked
	 * already-sent). Prompt-keyed rows are deliberately untouched. MUST be called
	 * inside the same transaction as PromptRepository::set_week_number().
	 *
	 * @since 1.0.0
	 * @param int $timeline_id Timeline ID.
	 * @param int $from_week   Week the rows currently sit at.
	 * @param int $to_week     Week they move to.
	 * @return int|false Rows moved, or false on error.
	 */
	public function move_legacy_rows_for_week( int $timeline_id, int $from_week, int $to_week ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write inside the move_prompt transaction; not available via WP_Query.
		$moved = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET week_number = %d WHERE timeline_id = %d AND week_number = %d AND prompt_id IS NULL',
				$this->table_name,
				$to_week,
				$timeline_id,
				$from_week
			)
		);
		self::mark_changed();

		return $moved;
	}

	/**
	 * Get sent emails for a specific user and course
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID.
	 * @return array Array of sent email records.
	 */
	public function get_sent_for_user( int $course_id, int $user_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; not available via WP_Query, caching at the service layer.
		$result = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE course_id = %d AND user_id = %d ORDER BY week_number ASC',
				$this->table_name,
				$course_id,
				$user_id
			),
			ARRAY_A
		);

		return $result;
	}

	/**
	 * Delivery history for MANY users in one course, in one query — the batch form of
	 * get_sent_for_user() (same columns, same ordering, grouped per user). Users with no
	 * rows are simply absent from the result.
	 *
	 * @param int   $course_id Course ID.
	 * @param int[] $user_ids  User IDs.
	 * @return array<int, array<int, array>> user_id => that user's rows (week_number ASC).
	 */
	public function get_sent_for_users( int $course_id, array $user_ids ): array {
		global $wpdb;

		$user_ids = array_values( array_unique( array_filter( array_map( 'absint', $user_ids ) ) ) );
		if ( empty( $user_ids ) ) {
			return [];
		}

		$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders is only '%d,%d,…'; the values arrive as one merged array the sniff cannot count.
		$sql = $wpdb->prepare(
			"SELECT * FROM %i WHERE course_id = %d AND user_id IN ($placeholders) ORDER BY week_number ASC",
			array_merge( [ $this->table_name, $course_id ], $user_ids )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Custom plugin table read; $sql is the result of $wpdb->prepare() above, caching at the service layer.
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		$grouped = [];
		foreach ( (array) $rows as $row ) {
			$grouped[ (int) $row['user_id'] ][] = $row;
		}
		return $grouped;
	}

	/**
	 * Delivered-row counts per course for rows stamped at or after a UTC instant.
	 *
	 * Lets a caller read a dispatch's outcome back from the delivery log: snapshot before
	 * the send loop, again after, and a course whose count rose delivered something. Only
	 * status 'sent' rows count — failed and waived rows delivered nothing. Comparing two
	 * snapshots (rather than trusting "sent_at >= start" alone) keeps a row written earlier
	 * in the same second from reading as part of this run.
	 *
	 * @param string $utc_since  UTC MySQL datetime (DateHelper::get_current_mysql()).
	 * @param int[]  $course_ids Course IDs to restrict to.
	 * @return array<int, int> course_id => number of 'sent' rows with sent_at >= $utc_since.
	 */
	public function get_sent_counts_by_course_since( string $utc_since, array $course_ids ): array {
		global $wpdb;

		$course_ids = array_values( array_unique( array_filter( array_map( 'absint', $course_ids ) ) ) );
		if ( empty( $course_ids ) ) {
			return [];
		}

		$placeholders = implode( ',', array_fill( 0, count( $course_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders is only '%d,%d,…'; the values arrive as one merged array the sniff cannot count.
		$sql = $wpdb->prepare(
			"SELECT course_id, COUNT(*) AS delivered FROM %i WHERE status = %s AND sent_at >= %s AND course_id IN ($placeholders) GROUP BY course_id",
			array_merge( [ $this->table_name, 'sent', $utc_since ], $course_ids )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Custom plugin table read; $sql is the result of $wpdb->prepare() above, read once per dispatch.
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		$counts = [];
		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row['course_id'] ] = (int) $row['delivered'];
		}
		return $counts;
	}

	/**
	 * Record an operator WAIVER for a prompt the student has not received
	 * (W2c — dismiss without sending). A waived row satisfies the dual-read
	 * "received" predicate (get_sent_for_user returns all statuses), so the
	 * pending-catch-up calculator stops flagging the prompt; the retry cron
	 * ignores it (it selects status='failed' only) and delivery stats count
	 * neither sent nor failed for it.
	 *
	 * INSERT IGNORE, deliberately NOT the record_sent upsert: a waiver must
	 * never overwrite a real delivery state — if a sent row, or a failed row the
	 * retry cron still owns (retry_count < MAX_RETRIES), already exists for
	 * (user_id, prompt_id) the waiver is a no-op.
	 *
	 * The exceptions are the two rows that claim no delivery: an EXHAUSTED failure
	 * (status='failed' AND retry_count >= MAX_RETRIES), which the retry cron will
	 * never pick up again, and a STATUS_SUPERSEDED row, which the retry dropped
	 * because its prompt left that week. Both surface as a pending catch-up, so the
	 * operator's Dismiss converts that row in place to 'waived'. Restoring
	 * (delete_waived_weeks) then deletes the converted row, which leaves the
	 * undelivered prompt pending again.
	 *
	 * Note that 'waived' and STATUS_SUPERSEDED differ in exactly this: a waiver
	 * claims the delivery, a superseded row does not.
	 *
	 * @param array $data Email tracking data — prompt_id is REQUIRED and > 0.
	 * @return bool True when a waiver row was written or an unclaimed row was converted (false on no-op/refusal).
	 */
	public function record_waived( array $data ): bool {
		$normalized = [
			'course_id'   => absint( $data['course_id'] ),
			'timeline_id' => absint( $data['timeline_id'] ),
			'week_number' => absint( $data['week_number'] ),
			'user_id'     => absint( $data['user_id'] ),
			'prompt_id'   => absint( $data['prompt_id'] ?? 0 ),
		];

		// Same v6 guard as record_sent: a prompt_id of 0 would collide all of a
		// user's waivers under the (user_id, prompt_id) unique key. Refuse loudly.
		if ( $normalized['prompt_id'] < 1 ) {
			if ( class_exists( Logger::class ) ) {
				Logger::log_error( 'record_waived refused: prompt_id missing/invalid', [ 'data' => $data ] );
			}
			return false;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write; not available via WP_Query.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO %i ( course_id, timeline_id, week_number, user_id, prompt_id, sent_at, status )
				VALUES ( %d, %d, %d, %d, %d, %s, 'waived' )",
				$this->table_name,
				$normalized['course_id'],
				$normalized['timeline_id'],
				$normalized['week_number'],
				$normalized['user_id'],
				$normalized['prompt_id'],
				DateHelper::get_current_mysql()
			)
		);

		if ( $wpdb->rows_affected > 0 ) {
			self::mark_changed();
			return true;
		}

		// A row already holds (user_id, prompt_id). Convert it only when it claims no
		// delivery (an exhausted failure or a superseded row); sent rows and failures
		// with retries left stay untouched.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write; not available via WP_Query.
		$converted = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'waived'
				WHERE user_id = %d AND prompt_id = %d AND ( ( status = 'failed' AND retry_count >= %d ) OR status = %s )",
				$this->table_name,
				$normalized['user_id'],
				$normalized['prompt_id'],
				self::MAX_RETRIES,
				self::STATUS_SUPERSEDED
			)
		);
		if ( (int) $converted > 0 ) {
			self::mark_changed();
		}

		return (int) $converted > 0;
	}

	/**
	 * All waiver rows for a course (W2c) — feeds the review panel's
	 * "Dismissed" disclosure so waivers stay visible and restorable.
	 *
	 * @param int $course_id Course ID.
	 * @return array<int,array{user_id:int,week_number:int,prompt_id:int}> Rows.
	 */
	public function get_waived_for_course( int $course_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; not available via WP_Query, recomputed per review-panel load.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, week_number, prompt_id FROM %i
				WHERE course_id = %d AND status = 'waived'
				ORDER BY user_id ASC, week_number ASC",
				$this->table_name,
				$course_id
			),
			ARRAY_A
		);

		return array_map(
			static fn( $r ) => [
				'user_id'     => (int) $r['user_id'],
				'week_number' => (int) $r['week_number'],
				'prompt_id'   => (int) $r['prompt_id'],
			],
			$rows
		);
	}

	/**
	 * Delete a student's waiver rows for the given weeks (W2c restore/undo).
	 * Scoped to status='waived' — real sent/failed delivery rows are untouchable
	 * through this path by construction.
	 *
	 * @param int        $course_id Course ID.
	 * @param int        $user_id   Student user ID.
	 * @param array<int> $weeks     Week numbers to restore.
	 * @return int Rows deleted.
	 */
	public function delete_waived_weeks( int $course_id, int $user_id, array $weeks ): int {
		$weeks = array_values( array_unique( array_filter( array_map( 'absint', $weeks ) ) ) );
		if ( empty( $weeks ) ) {
			return 0;
		}

		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $weeks ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write; table via %i, dynamic IN list via generated %d placeholders.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i WHERE course_id = %d AND user_id = %d AND status = 'waived' AND week_number IN ( $placeholders )",
				...array_merge( [ $this->table_name, $course_id, $user_id ], $weeks )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		self::mark_changed();

		return (int) $deleted;
	}

	/**
	 * Delete one student's delivery rows for one course that were written before a UTC time
	 * (RE-ENROL, ruling Q1): the reset of a rolling re-enrolment, whose restarted week counter
	 * must be able to send the earlier enrolment's weeks again.
	 *
	 * Every status goes (sent, failed, waived, superseded), so the retry cron cannot re-send a
	 * failed week of the earlier enrolment either. Rows at or after the cutoff are kept, which
	 * makes a repeat call for the same enrolment a no-op.
	 *
	 * @param int    $course_id Course ID.
	 * @param int    $user_id   Student user ID.
	 * @param string $utc_until UTC MySQL DATETIME; rows with `sent_at` strictly before it are deleted.
	 * @return int Rows deleted.
	 */
	public function delete_for_user_course_before( int $course_id, int $user_id, string $utc_until ): int {
		if ( $course_id < 1 || $user_id < 1 || ! DateHelper::is_valid_date( $utc_until ) ) {
			return 0;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write; the stats cache is invalidated through mark_changed() below.
		$deleted = (int) $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE course_id = %d AND user_id = %d AND sent_at < %s',
				$this->table_name,
				$course_id,
				$user_id,
				$utc_until
			)
		);
		if ( $deleted > 0 ) {
			self::mark_changed();
		}

		return $deleted;
	}

	/**
	 * Mask email addresses in a mailer error string before it is written to the DB.
	 *
	 * SMTP error messages from some mail servers include the recipient address
	 * (e.g. "550 User unknown: jane@example.com"). Masking prevents the delivery
	 * log — which is retained for up to 365 days — from accumulating PII.
	 *
	 * @param string $error Raw error string from wp_mail or the SMTP transport.
	 * @return string Error string with email addresses masked.
	 */
	private static function redact_error_pii( string $error ): string {
		return (string) preg_replace(
			'/([A-Za-z0-9._%+-])[A-Za-z0-9._%+-]*(@[A-Za-z0-9.-]+\.[A-Za-z]{2,})/',
			'$1***$2',
			$error
		);
	}

	/**
	 * Redact a mailer error for storage, including the recipient's own identity.
	 *
	 * A mailer error can name the recipient as well as address them ("Jane Doe <...>"),
	 * and the address regex alone leaves the name in `last_error`, which is retained for
	 * up to 365 days. The row's user is resolved here (failure path only) and the
	 * display name, login and email are replaced by value before the address regex runs.
	 * Values under three characters are left alone: replacing them would mangle the text
	 * around them far more than it would hide.
	 *
	 * @param string $error   Raw error string from wp_mail or the SMTP transport.
	 * @param int    $user_id Recipient user ID (0 when unknown).
	 * @return string Error string with the recipient's identity and addresses masked.
	 */
	private static function redact_error_for_user( string $error, int $user_id ): string {
		if ( '' === $error ) {
			return '';
		}

		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( $user instanceof \WP_User ) {
			$identity = array_filter(
				array_unique( [ (string) $user->user_email, (string) $user->display_name, (string) $user->user_login ] ),
				static fn( string $value ): bool => mb_strlen( $value ) >= 3
			);
			// Longest first, so an address is replaced whole before its login part is.
			usort( $identity, static fn( string $a, string $b ): int => mb_strlen( $b ) <=> mb_strlen( $a ) );

			if ( ! empty( $identity ) ) {
				$error = str_ireplace( $identity, '***', $error );
			}
		}

		return self::redact_error_pii( $error );
	}

	/**
	 * Record a failed email send.
	 *
	 * @since 1.0.0
	 * @param array  $data  Email tracking data.
	 * @param string $error Error message from wp_mail.
	 * @return int Insert ID.
	 */
	public function record_failed( array $data, string $error = '' ): int {
		$normalized = [
			'course_id'   => absint( $data['course_id'] ),
			'timeline_id' => absint( $data['timeline_id'] ),
			'week_number' => absint( $data['week_number'] ),
			'user_id'     => absint( $data['user_id'] ),
			'prompt_id'   => absint( $data['prompt_id'] ?? 0 ),
			'sent_at'     => $data['sent_at'] ?? DateHelper::get_current_mysql(),
			'status'      => 'failed',
			'kind'        => self::normalize_kind( $data['kind'] ?? null ),
			'retry_count' => 0,
			'last_error'  => sanitize_text_field( mb_substr( self::redact_error_for_user( $error, absint( $data['user_id'] ) ), 0, 500 ) ),
		];

		// v6 guard — same rationale as record_sent(): 0 is not NULL and would
		// collide all of a user's rows under the (user_id, prompt_id) unique.
		if ( $normalized['prompt_id'] < 1 ) {
			if ( class_exists( Logger::class ) ) {
				Logger::log_error( 'record_failed refused: prompt_id missing/invalid', [ 'data' => $data ] );
			}
			return 0;
		}

		global $wpdb;

		// R-17 semantics on the v6 (user_id, prompt_id) identity. A failure only
		// records a fresh delivery state — if a row already exists (a prior 'sent'
		// that must not be downgraded, or a 'failed' whose retry_count the retry
		// path owns via update_retry_status), this is a no-op that returns the existing id.
		// One exception (1.1.0, D-31): a 'superseded' row is a delivery marked to go
		// again, so its failed re-send is recorded as a fresh failure the retry picks up.
		// The status assignment comes last: MySQL evaluates the SET list left to right,
		// so the other columns still see the row's old status.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write; not available via WP_Query.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i ( course_id, timeline_id, week_number, user_id, prompt_id, sent_at, status, kind, retry_count, last_error )
				VALUES ( %d, %d, %d, %d, %d, %s, %s, %s, %d, %s )
				ON DUPLICATE KEY UPDATE
					id = LAST_INSERT_ID( id ),
					week_number = IF( status = %s, VALUES( week_number ), week_number ),
					sent_at = IF( status = %s, VALUES( sent_at ), sent_at ),
					kind = IF( status = %s, VALUES( kind ), kind ),
					retry_count = IF( status = %s, 0, retry_count ),
					last_error = IF( status = %s, VALUES( last_error ), last_error ),
					status = IF( status = %s, VALUES( status ), status )',
				$this->table_name,
				$normalized['course_id'],
				$normalized['timeline_id'],
				$normalized['week_number'],
				$normalized['user_id'],
				$normalized['prompt_id'],
				$normalized['sent_at'],
				$normalized['status'],
				$normalized['kind'],
				$normalized['retry_count'],
				$normalized['last_error'],
				self::STATUS_SUPERSEDED,
				self::STATUS_SUPERSEDED,
				self::STATUS_SUPERSEDED,
				self::STATUS_SUPERSEDED,
				self::STATUS_SUPERSEDED,
				self::STATUS_SUPERSEDED
			)
		);
		// Read the id before mark_changed() — same reason as record_sent().
		$row_id = (int) $wpdb->insert_id;
		self::mark_changed();

		return $row_id;
	}

	/**
	 * Get failed emails eligible for retry (status=failed, retry_count < max).
	 *
	 * @since 1.0.0
	 * @param int $max_retries Maximum retry attempts.
	 * @param int $limit       Batch size.
	 * @return array Rows.
	 */
	public function get_retryable_emails( int $max_retries = self::MAX_RETRIES, int $limit = 50 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; not available via WP_Query, caching at the service layer.
		$result = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE status = 'failed' AND retry_count < %d ORDER BY sent_at ASC LIMIT %d",
				$this->table_name,
				$max_retries,
				$limit
			),
			ARRAY_A
		);

		return $result;
	}

	/**
	 * The failed emails, newest first, one row per email a person did not get (M6).
	 *
	 * The table holds one row per prompt, so the rows of one person, course, timeline, week and kind
	 * are one failed email, as the retry groups them (a failed catch-up keeps a row per week here,
	 * because the reader needs to know which weeks). `retry_count` is the lowest of the group: while
	 * any of its rows has a retry left, the retry run still owns the email.
	 *
	 * @param int $limit Most rows to return.
	 * @return array<int, array{user_id:string,course_id:string,timeline_id:string,week_number:string,kind:string,first_tried:string,retry_count:string,last_error:string|null}> Rows.
	 */
	public function get_failed_emails( int $limit ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read for one admin screen; the list must be current.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, course_id, timeline_id, week_number, kind, MIN( sent_at ) AS first_tried, MIN( retry_count ) AS retry_count, MAX( last_error ) AS last_error
				FROM %i WHERE status = 'failed'
				GROUP BY user_id, course_id, timeline_id, week_number, kind
				ORDER BY first_tried DESC, MAX( id ) DESC LIMIT %d",
				$this->table_name,
				$limit
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Mark a failed email as retrying / succeeded / permanently failed.
	 *
	 * @since 1.0.0
	 * @param int    $row_id  Row ID.
	 * @param string $status  New status.
	 * @param string $error   Error text (if failed again).
	 * @return bool True on success, including a no-op write; false on a DB error.
	 */
	public function update_retry_status( int $row_id, string $status, string $error = '' ): bool {
		global $wpdb;

		$user_id = 0;
		if ( '' !== $error ) {
			// The row's user, to redact their name from the error (failure path only).
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read of one column; not available via WP_Query; a failure-path lookup, not worth caching.
			$user_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT user_id FROM %i WHERE id = %d', $this->table_name, $row_id ) );
		}

		$safe_error = sanitize_text_field( mb_substr( self::redact_error_for_user( $error, $user_id ), 0, 500 ) );
		$data       = [
			'status'     => sanitize_key( $status ),
			'last_error' => $safe_error,
		];

		if ( 'failed' === $status ) {
			// Increment retry_count via raw query for atomicity.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write; not available via WP_Query.
			$updated = (bool) $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET status = 'failed', retry_count = retry_count + 1, last_error = %s WHERE id = %d",
					$this->table_name,
					$safe_error,
					$row_id
				)
			);
			self::mark_changed();

			return $updated;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write; not available via WP_Query.
		$updated = false !== $wpdb->update( $this->table_name, $data, [ 'id' => $row_id ], [ '%s', '%s' ], [ '%d' ] );
		self::mark_changed();

		return $updated;
	}

	/**
	 * Group form of update_retry_status(): mark every row of one retry group in one UPDATE.
	 *
	 * A retry group is one (user, course, week), so every row shares $user_id and the error is
	 * redacted once for that user instead of looking each row's user up. Writes exactly what the
	 * row form writes for each row: the status, the redacted error, and for 'failed' the
	 * retry_count increment.
	 *
	 * @param int[]  $row_ids Row IDs of one group.
	 * @param string $status  New status.
	 * @param string $error   Error text (if failed again).
	 * @param int    $user_id The group's user, whose name is redacted from the error.
	 * @return bool True on success, including an empty group or a no-op write; false on a DB error.
	 */
	public function update_retry_statuses( array $row_ids, string $status, string $error, int $user_id ): bool {
		global $wpdb;

		$row_ids = array_values( array_unique( array_filter( array_map( 'absint', $row_ids ) ) ) );
		if ( empty( $row_ids ) ) {
			return true;
		}

		$safe_error   = sanitize_text_field( mb_substr( self::redact_error_for_user( $error, $user_id ), 0, 500 ) );
		$placeholders = implode( ',', array_fill( 0, count( $row_ids ), '%d' ) );

		if ( 'failed' === $status ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write (retry_count increment in SQL for atomicity); table via %i, dynamic IN list via generated %d placeholders.
			$result = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET status = 'failed', retry_count = retry_count + 1, last_error = %s WHERE id IN ( $placeholders )",
					...array_merge( [ $this->table_name, $safe_error ], $row_ids )
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			self::mark_changed();

			return false !== $result;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table write; table via %i, dynamic IN list via generated %d placeholders.
		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = %s, last_error = %s WHERE id IN ( $placeholders )",
				...array_merge( [ $this->table_name, sanitize_key( $status ), $safe_error ], $row_ids )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		self::mark_changed();

		return false !== $result;
	}

	/**
	 * Get distinct calendar weeks that have email records.
	 *
	 * Returns an array of ['week_start' => 'YYYY-MM-DD', 'week_end' => 'YYYY-MM-DD']
	 * as site-local calendar dates: the Monday-start week containing each send,
	 * judged in the site timezone (sent_at itself is stored in UTC).
	 *
	 * @since 1.0.0
	 * @return array
	 */
	public function get_available_weeks(): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; table bound via %i (no other user input); %i-only prepare trips a false ReplacementsWrongNumber in this WPCS build; cached by EmailTrackingService::get_available_weeks().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT DISTINCT
				DATE_FORMAT(sent_at, \'%%Y-%%m-%%d %%H:%%i:00\') AS sent_minute
			FROM %i
			WHERE sent_at IS NOT NULL',
				$this->table_name
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! $rows ) {
			return [];
		}

		// sent_at is UTC; a calendar week is a site-local notion, so bucket in PHP.
		$utc    = new \DateTimeZone( 'UTC' );
		$site   = wp_timezone();
		$starts = [];
		foreach ( $rows as $row ) {
			$local                                = ( new \DateTimeImmutable( $row['sent_minute'], $utc ) )->setTimezone( $site );
			$monday                               = $local->modify( 'monday this week' );
			$starts[ $monday->format( 'Y-m-d' ) ] = true;
		}
		$starts = array_keys( $starts );
		rsort( $starts );

		$weeks = [];
		foreach ( $starts as $start ) {
			$weeks[] = [
				'week_start' => $start,
				'week_end'   => ( new \DateTimeImmutable( $start, $site ) )->modify( '+7 days' )->format( 'Y-m-d' ),
			];
		}

		return $weeks;
	}

	/**
	 * Get email delivery statistics with status breakdown.
	 *
	 * @since 1.0.0
	 * @param ?string $date_from  Date from.
	 * @param ?string $date_to    Date to.
	 * @param ?int[]  $course_ids Count only these courses' rows; null counts every course, an empty list counts none.
	 * @return array Aggregated stats.
	 */
	public function get_global_delivery_stats( ?string $date_from = null, ?string $date_to = null, ?array $course_ids = null ): array {
		$empty = [
			'total'             => 0,
			'sent'              => 0,
			'failed'            => 0,
			'unique_recipients' => 0,
			'distinct_emails'   => 0,
		];

		// The table also records "Dismiss — no email" waivers (status 'waived') and rows the retry
		// superseded (STATUS_SUPERSEDED); neither is sent nor failed.
		$where  = " WHERE (status IS NULL OR status NOT IN ( 'waived', %s ))";
		$params = [ self::STATUS_SUPERSEDED ];

		if ( null !== $course_ids ) {
			$course_ids = array_values( array_unique( array_filter( array_map( 'absint', $course_ids ) ) ) );
			if ( empty( $course_ids ) ) {
				return $empty;
			}
			$where .= ' AND course_id IN ( ' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ' )';
			$params = array_merge( $params, $course_ids );
		}

		if ( $date_from && $date_to ) {
			$where   .= ' AND sent_at >= %s AND sent_at < %s';
			$params[] = $date_from;
			$params[] = $date_to;
		}

		$sql = "SELECT
				COUNT(*) as total,
				COALESCE(SUM(CASE WHEN status = 'sent' OR status IS NULL THEN 1 ELSE 0 END), 0) as sent,
				COALESCE(SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END), 0) as failed,
				COUNT(DISTINCT CASE WHEN (status = 'sent' OR status IS NULL) THEN user_id END) as unique_recipients,
				COUNT(DISTINCT CASE WHEN (status = 'sent' OR status IS NULL) THEN CONCAT(course_id, '-', week_number) END) as distinct_emails
			FROM %i" . $where;
		// %i is only expanded inside prepare(), so always prepare (table is the first arg).
		array_unshift( $params, $this->table_name );

		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom plugin table read; table via %i, optional course list and date filter via placeholders; %i-only prepare (no date filter) trips a false ReplacementsWrongNumber in this WPCS build; cached by EmailTrackingService::get_global_delivery_stats().
		$stats = $wpdb->get_row( $wpdb->prepare( $sql, ...$params ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter

		return ! empty( $stats ) ? $stats : $empty;
	}

	/**
	 * Get email delivery statistics
	 *
	 * @param int         $course_id Course ID.
	 * @param int|null    $week_number Optional week number to filter by.
	 * @param string|null $date_from   Optional date-range start (inclusive).
	 * @param string|null $date_to     Optional date-range end (exclusive).
	 * @return array Statistics array.
	 */
	public function get_delivery_stats( int $course_id, ?int $week_number = null, ?string $date_from = null, ?string $date_to = null ): array {
		// Waivers (status 'waived') and superseded rows are neither sent nor failed; exclude them from every aggregate.
		$where_clauses = [ 'course_id = %d', "(status IS NULL OR status NOT IN ( 'waived', %s ))" ];
		$params        = [ $course_id, self::STATUS_SUPERSEDED ];

		if ( $week_number ) {
			$where_clauses[] = 'week_number = %d';
			$params[]        = $week_number;
		}
		if ( $date_from && $date_to ) {
			$where_clauses[] = 'sent_at >= %s';
			$where_clauses[] = 'sent_at < %s';
			$params[]        = $date_from;
			$params[]        = $date_to;
		}

		$sql = "SELECT
				COUNT(DISTINCT CASE WHEN (status = 'sent' OR status IS NULL) THEN user_id END) as unique_recipients,
				COUNT(DISTINCT CASE WHEN (status = 'sent' OR status IS NULL) THEN week_number END) as distinct_emails,
				COUNT(*) as total_emails,
				MIN(sent_at) as first_sent,
				MAX(sent_at) as last_sent
			FROM %i
			WHERE " . implode( ' AND ', $where_clauses );
		array_unshift( $params, $this->table_name );

		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom plugin table read; table via %i, values via placeholders; allowlisted fragments only; caching at the service layer.
		$prepared_sql = $wpdb->prepare( $sql, ...$params );
		$stats        = $wpdb->get_row( $prepared_sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter

		return ! empty( $stats ) ? $stats : [
			'unique_recipients' => 0,
			'distinct_emails'   => 0,
			'total_emails'      => 0,
			'first_sent'        => null,
			'last_sent'         => null,
		];
	}

	/**
	 * Returns aggregated email delivery stats for multiple courses in a single query.
	 *
	 * @since 1.0.0
	 * @param int[]       $course_ids Array of course IDs.
	 * @param string|null $date_from  Optional date-range start (inclusive).
	 * @param string|null $date_to    Optional date-range end (exclusive).
	 * @return array<int, array> Map of course_id => stats array with the same fields as get_delivery_stats().
	 */
	public function get_delivery_stats_for_courses( array $course_ids, ?string $date_from = null, ?string $date_to = null ): array {
		if ( empty( $course_ids ) ) {
			return [];
		}

		// Waivers (status 'waived') and superseded rows are neither sent nor failed; exclude them from every aggregate.
		$placeholders  = implode( ',', array_fill( 0, count( $course_ids ), '%d' ) );
		$where_clauses = [ "course_id IN ( $placeholders )", "(status IS NULL OR status NOT IN ( 'waived', %s ))" ];
		$params        = array_merge( array_values( $course_ids ), [ self::STATUS_SUPERSEDED ] );

		if ( $date_from && $date_to ) {
			$where_clauses[] = 'sent_at >= %s';
			$where_clauses[] = 'sent_at < %s';
			$params[]        = $date_from;
			$params[]        = $date_to;
		}

		$sql = "SELECT
				course_id,
				COUNT(DISTINCT CASE WHEN (status = 'sent' OR status IS NULL) THEN user_id END) as unique_recipients,
				COUNT(DISTINCT CASE WHEN (status = 'sent' OR status IS NULL) THEN week_number END) as distinct_emails,
				COUNT(*) as total_emails,
				MIN(sent_at) as first_sent,
				MAX(sent_at) as last_sent
			FROM %i
			WHERE " . implode( ' AND ', $where_clauses ) . '
			GROUP BY course_id';
		array_unshift( $params, $this->table_name );

		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom plugin table read; table via %i, values via placeholders (IN list + optional dates); caching at the service layer.
		$prepared_sql = $wpdb->prepare( $sql, ...$params );
		$rows         = $wpdb->get_results( $prepared_sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( ! $rows ) {
			return [];
		}

		$map = [];
		foreach ( $rows as $row ) {
			$map[ (int) $row['course_id'] ] = [
				'unique_recipients' => $row['unique_recipients'],
				'distinct_emails'   => $row['distinct_emails'],
				'total_emails'      => $row['total_emails'],
				'first_sent'        => $row['first_sent'],
				'last_sent'         => $row['last_sent'],
			];
		}

		return $map;
	}
}
