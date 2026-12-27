<?php
/**
 * Tracks which emails have been sent to prevent editing after sending.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/repositories/EmailTrackingRepository.php';

/**
 * Email tracking service.
 *
 * @param ?EmailTrackingRepository $repository Repository.
 */
final class EmailTrackingService {
	/**
	 * Lifetime of a cached delivery-stats report (seconds), the backstop behind the
	 * write-driven invalidation.
	 */
	private const STATS_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Repository for email tracking operations
	 *
	 * @var EmailTrackingRepository
	 */
	private EmailTrackingRepository $repository;

	/**
	 * Constructor with dependency injection
	 *
	 * @param EmailTrackingRepository|null $repository Optional repository instance.
	 */
	public function __construct( ?EmailTrackingRepository $repository = null ) {
		$this->repository = $repository ?? new EmailTrackingRepository();
	}

	/**
	 * Record that a prompt was delivered to a user (DB v6: content identity —
	 * one row per prompt actually included in the email).
	 *
	 * @param int $course_id   Course ID (position-at-send-time, for stats/display).
	 * @param int $timeline_id Timeline ID.
	 * @param int $week_number Week number (position-at-send-time).
	 * @param int $user_id     User ID.
	 * @param int $prompt_id   Prompt ID — the send identity; required > 0.
	 * @return void
	 */
	public function record_sent_email( int $course_id, int $timeline_id, int $week_number, int $user_id, int $prompt_id ): void {
		$this->repository->record_sent(
			[
				'course_id'   => $course_id,
				'timeline_id' => $timeline_id,
				'week_number' => $week_number,
				'user_id'     => $user_id,
				'prompt_id'   => $prompt_id,
				'sent_at'     => DateHelper::get_current_mysql(),
			]
		);
	}

	/**
	 * Record delivery of a set of prompts in one call (one row per prompt, one upsert).
	 *
	 * @param int    $course_id   Course ID.
	 * @param int    $timeline_id Timeline ID.
	 * @param int    $week_number Week number (position-at-send-time).
	 * @param int    $user_id     User ID.
	 * @param array  $prompts     Prompt rows (need 'id').
	 * @param string $kind        Delivery kind (DB v10): EmailTrackingRepository::KIND_WEEKLY or KIND_CATCHUP.
	 * @return void
	 */
	public function record_sent_prompts( int $course_id, int $timeline_id, int $week_number, int $user_id, array $prompts, string $kind = EmailTrackingRepository::KIND_WEEKLY ): void {
		// One email, one delivery time for every prompt it carried.
		$sent_at = DateHelper::get_current_mysql();
		$rows    = [];
		foreach ( $prompts as $prompt ) {
			$rows[] = [
				'course_id'   => $course_id,
				'timeline_id' => $timeline_id,
				'week_number' => $week_number,
				'user_id'     => $user_id,
				'prompt_id'   => (int) ( $prompt['id'] ?? 0 ),
				'sent_at'     => $sent_at,
				'kind'        => $kind,
			];
		}
		$this->repository->record_sent_many( $rows );
	}

	/**
	 * Record a failed delivery for a set of prompts (one failed row per prompt —
	 * the retry cron re-sends by content identity).
	 *
	 * @param int    $course_id   Course ID.
	 * @param int    $timeline_id Timeline ID.
	 * @param int    $week_number Week number.
	 * @param int    $user_id     User ID.
	 * @param array  $prompts     Prompt rows (need 'id').
	 * @param string $error       Error description.
	 * @param string $kind        Delivery kind (DB v10): EmailTrackingRepository::KIND_WEEKLY or KIND_CATCHUP.
	 * @return void
	 */
	public function record_failed_prompts( int $course_id, int $timeline_id, int $week_number, int $user_id, array $prompts, string $error = '', string $kind = EmailTrackingRepository::KIND_WEEKLY ): void {
		foreach ( $prompts as $prompt ) {
			$this->record_failed_email( $course_id, $timeline_id, $week_number, $user_id, (int) ( $prompt['id'] ?? 0 ), $error, $kind );
		}
	}

	/**
	 * Record an operator WAIVER for a set of prompts (W2c — dismiss without
	 * sending; one waived row per prompt). A waiver satisfies the "received"
	 * predicate so the pending-catch-up calculator stops flagging the content;
	 * INSERT IGNORE at the repository means an existing sent/failed row is
	 * never overwritten.
	 *
	 * @param int   $course_id   Course ID.
	 * @param int   $timeline_id Timeline ID.
	 * @param int   $week_number Week number.
	 * @param int   $user_id     User ID.
	 * @param array $prompts     Prompt rows (need 'id').
	 * @return int Waiver rows actually written.
	 */
	public function record_waived_prompts( int $course_id, int $timeline_id, int $week_number, int $user_id, array $prompts ): int {
		$written = 0;
		foreach ( $prompts as $prompt ) {
			if ( $this->repository->record_waived(
				[
					'course_id'   => $course_id,
					'timeline_id' => $timeline_id,
					'week_number' => $week_number,
					'user_id'     => $user_id,
					'prompt_id'   => (int) ( $prompt['id'] ?? 0 ),
				]
			) ) {
				++$written;
			}
		}
		return $written;
	}

	/**
	 * A course's waivers grouped per student: user_id => sorted unique week
	 * numbers (W2c — feeds the review panel's "Dismissed" disclosure).
	 *
	 * @param int $course_id Course ID.
	 * @return array<int,array<int,int>> user_id => week numbers.
	 */
	public function get_waived_weeks_by_user( int $course_id ): array {
		$grouped = [];
		foreach ( $this->repository->get_waived_for_course( $course_id ) as $row ) {
			$grouped[ $row['user_id'] ][ $row['week_number'] ] = true;
		}
		$out = [];
		foreach ( $grouped as $uid => $weeks ) {
			$week_list = array_keys( $weeks );
			sort( $week_list );
			$out[ $uid ] = $week_list;
		}
		return $out;
	}

	/**
	 * Delete a student's waiver rows for the given weeks (W2c restore/undo) —
	 * the weeks become pending again and can be sent normally.
	 *
	 * @param int        $course_id Course ID.
	 * @param int        $user_id   Student user ID.
	 * @param array<int> $weeks     Week numbers to restore.
	 * @return int Rows deleted.
	 */
	public function restore_waived_weeks( int $course_id, int $user_id, array $weeks ): int {
		return $this->repository->delete_waived_weeks( $course_id, $user_id, $weeks );
	}

	/**
	 * Has anything of a timeline's week been delivered? See
	 * EmailTrackingRepository::has_sent_for_timeline_week().
	 *
	 * @param int $timeline_id Timeline ID.
	 * @param int $week_number Week number.
	 * @return bool True if anything of the week was delivered.
	 */
	public function has_sent_for_timeline_week( int $timeline_id, int $week_number ): bool {
		return $this->repository->has_sent_for_timeline_week( $timeline_id, $week_number );
	}

	/**
	 * The delivered week numbers of a timeline, as a set (array_flip'd) for O(1) isset checks in
	 * week loops. See EmailTrackingRepository::get_sent_weeks_for_timeline().
	 *
	 * @param int $timeline_id Timeline ID.
	 * @return array<int, int> Keys are week numbers that have been sent; values are original array indices.
	 */
	public function get_sent_weeks_for_timeline( int $timeline_id ): array {
		return $this->repository->get_sent_weeks_for_timeline( $timeline_id );
	}

	/**
	 * Batch dual-read dedupe map: which of this week's prompts has each user
	 * already received? See EmailTrackingRepository::get_received_prompts_map().
	 *
	 * @param int   $course_id    Course ID.
	 * @param int   $week_number  Week number.
	 * @param array $week_prompts Prompt rows for this week (need id, timeline_id + created_at; a legacy row vouches only for its own timeline's week).
	 * @param int[] $user_ids     Candidate user IDs.
	 * @return array<int, array<int, bool>> user_id => set of received prompt IDs.
	 */
	public function get_received_prompts_map( int $course_id, int $week_number, array $week_prompts, array $user_ids ): array {
		return $this->repository->get_received_prompts_map( $course_id, $week_number, $week_prompts, $user_ids );
	}

	/**
	 * Filter a prompt list down to the prompts this user has NOT yet received
	 * for the course (DB v6 dual-read predicate, single-user form).
	 *
	 * One query for the user's whole delivery history, then a PHP filter:
	 * a prompt is received when a row matches its prompt_id, OR a legacy row
	 * (prompt_id NULL) for its week was sent at/after the prompt's creation
	 * (site-local created_at converted to UTC per-timestamp).
	 *
	 * Status rule — a row claims the delivery whatever its status (sent, waived,
	 * or failed) EXCEPT a superseded row (EmailTrackingRepository::STATUS_SUPERSEDED:
	 * the retry dropped it because its prompt left that week, so it delivered nothing
	 * and the prompt must still reach the student in its new week — unlike a waiver,
	 * the operator's deliberate dismissal) and an EXHAUSTED failure: status='failed' with
	 * retry_count >= EmailTrackingRepository::MAX_RETRIES. While retries remain the
	 * retry cron owns the delivery, so the failed row still claims it; once they
	 * run out the cron never touches the row again and the content was never
	 * delivered, so it must surface as a catch-up for the operator to act on
	 * (ADM-01 — sending stays operator-approved, nothing is auto-resent). This
	 * deliberately differs from get_received_prompts_map(), the weekly dispatch
	 * dedupe, which counts every row but a superseded one so the send loop never
	 * re-sends on its own.
	 * A successful catch-up send upserts the row to 'sent' (record_sent), which
	 * converges the failure.
	 *
	 * @param int   $course_id Course ID.
	 * @param int   $user_id   User ID.
	 * @param array $prompts   Prompt rows (need id, timeline_id, week_number, created_at; a legacy row vouches only for its own timeline's week).
	 * @return array The subset of $prompts not yet received, order preserved.
	 */
	public function filter_unreceived_prompts( int $course_id, int $user_id, array $prompts ): array {
		if ( empty( $prompts ) ) {
			return [];
		}

		return $this->apply_received_predicate( $this->repository->get_sent_for_user( $course_id, $user_id ), $prompts );
	}

	/**
	 * Batch form of filter_unreceived_prompts(): one delivery-history query for all the
	 * users, the identical predicate applied per user.
	 *
	 * @param int               $course_id Course ID.
	 * @param int[]             $user_ids  User IDs.
	 * @param array<int, array> $prompts_by_user user_id => prompt rows to test (need id, timeline_id, week_number, created_at; a legacy row vouches only for its own timeline's week).
	 * @return array<int, array> user_id => the subset of that user's prompts not yet received, order preserved.
	 */
	public function filter_unreceived_prompts_for_users( int $course_id, array $user_ids, array $prompts_by_user ): array {
		$rows_by_user = $this->repository->get_sent_for_users( $course_id, $user_ids );

		$out = [];
		foreach ( $user_ids as $uid ) {
			$uid         = (int) $uid;
			$prompts     = $prompts_by_user[ $uid ] ?? [];
			$out[ $uid ] = empty( $prompts ) ? [] : $this->apply_received_predicate( $rows_by_user[ $uid ] ?? [], $prompts );
		}
		return $out;
	}

	/**
	 * The shared DB v6 dual-read "received" predicate (see filter_unreceived_prompts()
	 * for the status rule): drop the prompts a user's delivery rows already claim.
	 *
	 * @param array $rows    The user's delivery rows for the course.
	 * @param array $prompts Prompt rows (need id, timeline_id, week_number, created_at).
	 * @return array The subset of $prompts not yet received, order preserved.
	 */
	private function apply_received_predicate( array $rows, array $prompts ): array {
		if ( empty( $rows ) ) {
			return array_values( $prompts );
		}

		$received_ids = [];
		$legacy_weeks = []; // "timeline_id:week_number" => latest legacy sent_at (UTC); a week belongs to its timeline.
		foreach ( $rows as $row ) {
			$status = (string) ( $row['status'] ?? '' );
			// A superseded row or an exhausted failure is not a delivery claim — in either branch below.
			if ( EmailTrackingRepository::STATUS_SUPERSEDED === $status ) {
				continue;
			}
			if ( 'failed' === $status && (int) ( $row['retry_count'] ?? 0 ) >= EmailTrackingRepository::MAX_RETRIES ) {
				continue;
			}
			$pid = (int) ( $row['prompt_id'] ?? 0 );
			if ( $pid > 0 ) {
				$received_ids[ $pid ] = true;
				continue;
			}
			$wk = (int) ( $row['timeline_id'] ?? 0 ) . ':' . (int) $row['week_number'];
			if ( ! isset( $legacy_weeks[ $wk ] ) || $row['sent_at'] > $legacy_weeks[ $wk ] ) {
				$legacy_weeks[ $wk ] = (string) $row['sent_at'];
			}
		}

		return array_values(
			array_filter(
				$prompts,
				static function ( $p ) use ( $received_ids, $legacy_weeks ) {
					$pid = (int) ( $p['id'] ?? 0 );
					if ( isset( $received_ids[ $pid ] ) ) {
						return false;
					}
					$wk = (int) ( $p['timeline_id'] ?? 0 ) . ':' . (int) ( $p['week_number'] ?? 0 );
					if ( isset( $legacy_weeks[ $wk ] ) ) {
						$created_utc = DateHelper::site_local_to_utc( (string) ( $p['created_at'] ?? '' ) );
						if ( $legacy_weeks[ $wk ] >= $created_utc ) {
							return false;
						}
					}
					return true;
				}
			)
		);
	}

	/**
	 * Record a failed prompt delivery attempt.
	 *
	 * @since 1.0.0
	 * @param int    $course_id   Course ID.
	 * @param int    $timeline_id Timeline ID.
	 * @param int    $week_number Week number.
	 * @param int    $user_id     User ID.
	 * @param int    $prompt_id   Prompt ID — the send identity; required > 0.
	 * @param string $error       Error description.
	 * @param string $kind        Delivery kind (DB v10): EmailTrackingRepository::KIND_WEEKLY or KIND_CATCHUP.
	 * @return void
	 */
	public function record_failed_email( int $course_id, int $timeline_id, int $week_number, int $user_id, int $prompt_id, string $error = '', string $kind = EmailTrackingRepository::KIND_WEEKLY ): void {
		$this->repository->record_failed(
			[
				'course_id'   => $course_id,
				'timeline_id' => $timeline_id,
				'week_number' => $week_number,
				'user_id'     => $user_id,
				'prompt_id'   => $prompt_id,
				'sent_at'     => DateHelper::get_current_mysql(),
				'kind'        => $kind,
			],
			$error
		);
	}

	/**
	 * Get failed emails eligible for retry.
	 *
	 * @since 1.0.0
	 * @param int $max_retries Maximum retry attempts (default EmailTrackingRepository::MAX_RETRIES).
	 * @param int $limit       Batch size.
	 * @return array Rows.
	 */
	public function get_retryable_emails( int $max_retries = EmailTrackingRepository::MAX_RETRIES, int $limit = 50 ): array {
		return $this->repository->get_retryable_emails( $max_retries, $limit );
	}

	/**
	 * Mark a retry result.
	 *
	 * @since 1.0.0
	 * @param int    $row_id Row ID.
	 * @param string $status 'sent', 'failed', 'waived' or EmailTrackingRepository::STATUS_SUPERSEDED.
	 * @param string $error  Error text if failed again.
	 * @return bool
	 */
	public function update_retry_status( int $row_id, string $status, string $error = '' ): bool {
		return $this->repository->update_retry_status( $row_id, $status, $error );
	}

	/**
	 * Mark a retry result on every row of one retry group (one user, course and week) at once.
	 *
	 * @param int[]  $row_ids Row IDs of the group.
	 * @param string $status  'sent', 'failed', 'waived' or EmailTrackingRepository::STATUS_SUPERSEDED.
	 * @param string $error   Error text if failed again.
	 * @param int    $user_id The group's user (for redacting their name from the error).
	 * @return bool
	 */
	public function update_retry_statuses( array $row_ids, string $status, string $error, int $user_id ): bool {
		return $this->repository->update_retry_statuses( $row_ids, $status, $error, $user_id );
	}

	/**
	 * Global delivery stats for the admin reports, cached until the next ledger write.
	 *
	 * Same row as EmailTrackingRepository::get_global_delivery_stats(). Readers that must
	 * see a write made earlier in another part of the same flow (the dispatch "after"
	 * snapshot) call the repository directly.
	 *
	 * @param ?string $date_from  Range start, UTC (inclusive); both bounds or neither.
	 * @param ?string $date_to    Range end, UTC (exclusive).
	 * @param ?int[]  $course_ids Count only these courses (the Overview's Year/Class filter); null counts every course.
	 * @return array Aggregated stats.
	 */
	public function get_global_delivery_stats( ?string $date_from = null, ?string $date_to = null, ?array $course_ids = null ): array {
		// The repository applies a range only when both bounds are given; key the cache the same way.
		$range = ( $date_from && $date_to ) ? $date_from . '|' . $date_to : 'all';
		$key   = 'stats:' . $range;
		if ( null !== $course_ids ) {
			// A scope is part of the entry's identity: the same ids in any order are one entry.
			$ids = array_values( array_unique( array_map( 'absint', $course_ids ) ) );
			sort( $ids );
			$key = 'stats:courses:' . md5( implode( ',', $ids ) ) . '|' . $range;
		}

		return $this->cached_report(
			$key,
			fn() => $this->repository->get_global_delivery_stats( $date_from, $date_to, $course_ids )
		);
	}

	/**
	 * Calendar weeks that hold delivery records, cached until the next ledger write.
	 *
	 * Weeks are bucketed in the site timezone, so the cache entry is keyed by it: a
	 * timezone change never serves weeks bucketed in the old zone.
	 *
	 * @return array Same shape as EmailTrackingRepository::get_available_weeks().
	 */
	public function get_available_weeks(): array {
		return $this->cached_report(
			'weeks:' . wp_timezone_string(),
			fn() => $this->repository->get_available_weeks()
		);
	}

	/**
	 * Serve one report from the shared stats transient, computing and storing it on a miss.
	 *
	 * Every ledger writer marks the repository changed, and the transient is deleted at the
	 * end of that request. Until then this request reads live and stores nothing, so it
	 * neither sees nor caches numbers older than its own write. Each entry records the stats
	 * generation it was computed under, read before the compute, and is served only while that
	 * generation is current: a write moves it, so a reader that computed before a write and
	 * saved after the writer's flush stores an entry that is never served. Entries of an old
	 * generation are dropped when an entry is stored. Each entry also carries its own age
	 * against STATS_TTL, the backstop for a write that bypassed the repository (a schema
	 * migration), since storing a new entry renews the transient's expiry.
	 *
	 * @param string   $key     Report key within the transient.
	 * @param callable $compute Live read: returns the report array.
	 * @return array The report.
	 */
	private function cached_report( string $key, callable $compute ): array {
		if ( EmailTrackingRepository::has_unflushed_changes() ) {
			return $compute();
		}

		$generation = EmailTrackingRepository::stats_generation();
		$cache      = get_transient( EmailTrackingRepository::STATS_TRANSIENT );
		$cache      = is_array( $cache ) ? $cache : [];
		$now        = time();

		$entry = $cache[ $key ] ?? null;
		if ( is_array( $entry ) && isset( $entry['at'], $entry['value'], $entry['gen'] ) && is_array( $entry['value'] ) && $generation === $entry['gen'] && $now - (int) $entry['at'] < self::STATS_TTL ) {
			return $entry['value'];
		}

		$value = $compute();
		$cache = array_filter(
			$cache,
			static fn( $kept ): bool => is_array( $kept ) && ( $kept['gen'] ?? null ) === $generation
		);

		$cache[ $key ] = [
			'at'    => $now,
			'gen'   => $generation,
			'value' => $value,
		];
		set_transient( EmailTrackingRepository::STATS_TRANSIENT, $cache, self::STATS_TTL );

		return $value;
	}
}
