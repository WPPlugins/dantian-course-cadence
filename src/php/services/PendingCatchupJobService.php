<?php
/**
 * The queued pending catch-up send (PERF-16, R3 2026-11-09).
 *
 * POST /pending-catchups/{course_id}/send no longer mails inside the request: it stores the
 * operator-approved selection as a job and WP-Cron sends it in chunks, so a large selection
 * cannot run past max_execution_time and leave a partial send the operator cannot see. The UI
 * polls GET /pending-catchups/{course_id}/jobs/{job_id} for progress.
 *
 * Job state lives in options, not transients: an object-cache eviction must not lose a
 * half-sent job. The student list is its own option, written once when the job is created and
 * never rewritten; the job option holds only the small, mutable progress record (a cursor into
 * that fixed-order list plus the counters), so a per-student progress write is O(1) in size
 * (PR S1-01, 2026-11-09). Every send goes through EnrollmentService::send_pending_weeks_batch(), which
 * skips prompts a student already received, so a chunk that re-runs after a crash cannot
 * double-send.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/helpers/OptionLock.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/EnrollmentService.php';

/**
 * Pending catch-up send job: creation, chunked runner, status and cleanup.
 */
final class PendingCatchupJobService {

	/**
	 * Cron hook that sends one chunk of a job (args: [ job_id ]).
	 */
	public const CHUNK_HOOK = 'dantian_course_cadence_pending_catchup_chunk';

	/**
	 * Cron hook that deletes a finished job's state a day later (args: [ job_id ]).
	 */
	public const CLEANUP_HOOK = 'dantian_course_cadence_pending_catchup_cleanup';

	/**
	 * Option family of the job state: `dhcc_catchup_job_{uuid}`.
	 */
	public const JOB_OPTION_PREFIX = 'dhcc_catchup_job_';

	/**
	 * Option family of a job's student list, written once at creation:
	 * `dhcc_catchup_job_queue_{uuid}` (user_id => approved weeks, in send order). It sits inside
	 * the JOB_OPTION_PREFIX family, so StoredNames and uninstall already cover it.
	 */
	public const QUEUE_OPTION_PREFIX = 'dhcc_catchup_job_queue_';

	/**
	 * Option family of the per-course pointer to the live job: `dhcc_catchup_job_course_{course_id}`.
	 */
	public const COURSE_OPTION_PREFIX = 'dhcc_catchup_job_course_';

	/**
	 * Option family of the lock rows: `dhcc_catchup_job_lock_{uuid}` (the runner) and
	 * `dhcc_catchup_job_lock_course_{course_id}` (job creation for a course).
	 */
	public const LOCK_OPTION_PREFIX = 'dhcc_catchup_job_lock_';

	/**
	 * Most students one job accepts.
	 */
	public const MAX_STUDENTS_PER_JOB = 2000;

	/**
	 * Students sent per chunk unless the chunk-size filter says otherwise.
	 */
	public const DEFAULT_CHUNK_SIZE = 20;

	/**
	 * A runner lock older than this belongs to a run that died; it is reclaimed.
	 */
	private const LOCK_STALE_SECONDS = 600;

	/**
	 * A creation lock older than this is reclaimed.
	 */
	private const CREATE_LOCK_STALE_SECONDS = 60;

	/**
	 * A live job whose progress has not moved for this long is stalled: WP-Cron is not running
	 * its chunks (DISABLE_WP_CRON with no system cron, a blocked loopback). It is well past the
	 * runner lock's own staleness, and a live run saves progress after every student.
	 */
	public const STALL_SECONDS = 30 * MINUTE_IN_SECONDS;

	/**
	 * Seconds between one chunk and the next.
	 */
	private const NEXT_CHUNK_DELAY = 5;

	/**
	 * Statuses of a job that is still sending.
	 */
	private const LIVE_STATUSES = [ 'queued', 'running' ];

	/**
	 * Send pipeline.
	 *
	 * @var EnrollmentService
	 */
	private EnrollmentService $enrollment_service;

	/**
	 * The pause taken between two real delivery attempts.
	 *
	 * @var callable
	 */
	private $pacer;

	/**
	 * Initialize dependencies.
	 *
	 * @param EnrollmentService|null $enrollment_service Send pipeline.
	 * @param callable|null          $pacer              The pause between two real sends (default 100 ms).
	 */
	public function __construct( ?EnrollmentService $enrollment_service = null, ?callable $pacer = null ) {
		$this->enrollment_service = $enrollment_service ?? new EnrollmentService();
		$this->pacer              = $pacer ?? static function (): void {
			usleep( 100000 );
		};
	}

	/**
	 * Queue a send of the selection, or return the course's live job if it has one.
	 *
	 * A live job that has stalled (no progress for STALL_SECONDS) does not block the course: it
	 * is marked failed, its counts kept, and the new selection is queued. The new job cannot mail
	 * a student twice: send_pending_weeks_batch() skips prompts the student already received.
	 *
	 * @param int                       $course_id Course ID.
	 * @param array<int,array<int,int>> $selection user_id => approved weeks, in send order.
	 * @param int                       $prompt_id Send only this prompt of those weeks (Send now); 0 sends every
	 *                                             prompt of those weeks the student lacks.
	 * @return array{job:array<string,mixed>,existing:bool}|null The job and whether it already
	 *         existed, or null when another request is creating this course's job right now.
	 */
	public function queue( int $course_id, array $selection, int $prompt_id = 0 ): ?array {
		$lock  = self::LOCK_OPTION_PREFIX . 'course_' . $course_id;
		$token = OptionLock::acquire( $lock, self::CREATE_LOCK_STALE_SECONDS );
		if ( null === $token ) {
			return null;
		}

		try {
			$live = $this->active_job( $course_id );
			if ( null !== $live && $this->retire_if_stalled( $live ) ) {
				$live = null;
			}
			if ( null !== $live ) {
				$this->ensure_scheduled( $live );
				return [
					'job'      => $live,
					'existing' => true,
				];
			}

			$now = time();
			$job = [
				'id'               => wp_generate_uuid4(),
				'course_id'        => $course_id,
				'prompt_id'        => $prompt_id,
				'created_by'       => get_current_user_id(),
				'created_at'       => $now,
				'updated_at'       => $now,
				'status'           => 'queued',
				'total'            => count( $selection ),
				'processed'        => 0,
				'students_sent'    => 0,
				'students_failed'  => 0,
				'students_skipped' => 0,
				'weeks_sent_total' => 0,
				'error'            => '',
			];

			// The list first: a job row is never visible without the students it names.
			add_option( self::QUEUE_OPTION_PREFIX . $job['id'], $selection, '', false );
			add_option( self::JOB_OPTION_PREFIX . $job['id'], $job, '', false );
			update_option( self::COURSE_OPTION_PREFIX . $course_id, $job['id'], false );
			wp_schedule_single_event( $now, self::CHUNK_HOOK, [ $job['id'] ] );

			return [
				'job'      => $job,
				'existing' => false,
			];
		} finally {
			OptionLock::release( $lock, $token );
		}
	}

	/**
	 * Mark a stalled job failed so its course can queue a new one.
	 *
	 * Taken under the job's runner lock, so a chunk that is running right now is never marked
	 * failed under its feet, and the job is re-read under that lock before it is judged.
	 *
	 * @param array<string,mixed> $job A live job.
	 * @return bool True when the job no longer blocks its course (retired here, or finished
	 *              meanwhile); false when it is still moving or a chunk holds its lock.
	 */
	private function retire_if_stalled( array $job ): bool {
		if ( ! self::is_stalled( $job ) ) {
			return false;
		}

		$job_id = (string) $job['id'];
		$lock   = self::LOCK_OPTION_PREFIX . $job_id;
		$token  = OptionLock::acquire( $lock, self::LOCK_STALE_SECONDS );
		if ( null === $token ) {
			return false;
		}

		try {
			wp_cache_delete( self::JOB_OPTION_PREFIX . $job_id, 'options' );
			$current = $this->get_job( $job_id );
			if ( null === $current || ! in_array( $current['status'], self::LIVE_STATUSES, true ) ) {
				return true;
			}
			if ( ! self::is_stalled( $current ) ) {
				return false;
			}

			$current['status'] = 'failed';
			$current['error']  = __( 'Sending stalled because WP-Cron did not run it. Check that WP-Cron is working, then send again.', 'dantian-course-cadence' );
			$this->finish( $current );
			Logger::log_error(
				'Pending catch-up job stalled',
				[
					'job_id'    => $job_id,
					'course_id' => (int) $current['course_id'],
					'processed' => (int) $current['processed'],
					'total'     => (int) $current['total'],
				]
			);
			return true;
		} finally {
			OptionLock::release( $lock, $token );
		}
	}

	/**
	 * Whether a live job's progress has not moved for STALL_SECONDS.
	 *
	 * @param array<string,mixed> $job The job.
	 */
	private static function is_stalled( array $job ): bool {
		return time() - (int) ( $job['updated_at'] ?? 0 ) >= self::STALL_SECONDS;
	}

	/**
	 * A job by ID.
	 *
	 * @param string $job_id Job UUID.
	 * @return array<string,mixed>|null The job, or null when there is none.
	 *
	 * @phpstan-impure Another request (a chunk run) rewrites the job, so a second read can differ.
	 */
	public function get_job( string $job_id ): ?array {
		if ( ! wp_is_uuid( $job_id, 4 ) ) {
			return null;
		}
		$job = get_option( self::JOB_OPTION_PREFIX . $job_id, null );
		return is_array( $job ) && isset( $job['id'], $job['course_id'], $job['status'] ) ? $job : null;
	}

	/**
	 * The course's job that is still sending, if any.
	 *
	 * @param int $course_id Course ID.
	 * @return array<string,mixed>|null
	 */
	public function active_job( int $course_id ): ?array {
		$job_id = get_option( self::COURSE_OPTION_PREFIX . $course_id, '' );
		if ( ! is_string( $job_id ) || '' === $job_id ) {
			return null;
		}
		$job = $this->get_job( $job_id );
		if ( null === $job || (int) $job['course_id'] !== $course_id || ! in_array( $job['status'], self::LIVE_STATUSES, true ) ) {
			return null;
		}
		return $job;
	}

	/**
	 * The progress a client may see: totals only, never the queue (it names students).
	 *
	 * @param array<string,mixed> $job The job.
	 * @return array<string,mixed>
	 */
	public static function status_payload( array $job ): array {
		$total     = (int) $job['total'];
		$processed = (int) $job['processed'];
		return [
			'job_id'           => (string) $job['id'],
			'status'           => (string) $job['status'],
			'total'            => $total,
			'processed'        => $processed,
			'students_sent'    => (int) $job['students_sent'],
			'students_failed'  => (int) $job['students_failed'],
			'students_skipped' => (int) $job['students_skipped'],
			'weeks_sent_total' => (int) $job['weeks_sent_total'],
			'remaining'        => max( 0, $total - $processed ),
			'error'            => (string) $job['error'],
		];
	}

	/**
	 * Make sure a live job has a chunk event coming. WP-Cron can lose an event (a site that
	 * clears its cron array, a run that died between chunks); a poll or a repeat POST re-arms it.
	 * A duplicate is harmless: the runner lock lets one chunk run at a time and core refuses an
	 * identical event within ten minutes of another.
	 *
	 * @param array<string,mixed> $job The job.
	 */
	public function ensure_scheduled( array $job ): void {
		if ( ! in_array( $job['status'], self::LIVE_STATUSES, true ) ) {
			return;
		}
		if ( false === wp_next_scheduled( self::CHUNK_HOOK, [ (string) $job['id'] ] ) ) {
			wp_schedule_single_event( time(), self::CHUNK_HOOK, [ (string) $job['id'] ] );
		}
	}

	/**
	 * Cron: send the next chunk of a job.
	 *
	 * Each student's outcome is persisted as soon as it is known, so a crash re-runs at most the
	 * one student in flight, and that student's received prompts are skipped on the re-run.
	 *
	 * @param string $job_id Job UUID.
	 */
	public function handle_chunk( string $job_id ): void {
		if ( null === $this->get_job( $job_id ) ) {
			return;
		}

		$lock  = self::LOCK_OPTION_PREFIX . $job_id;
		$token = OptionLock::acquire( $lock, self::LOCK_STALE_SECONDS );
		if ( null === $token ) {
			// Another chunk of this job is running; it schedules the next one. Keep one queued
			// in case that run dies (core drops this if an identical event is already due).
			wp_schedule_single_event( time() + self::NEXT_CHUNK_DELAY, self::CHUNK_HOOK, [ $job_id ] );
			return;
		}

		try {
			// Re-read under the lock: the state may have moved while this event waited.
			wp_cache_delete( self::JOB_OPTION_PREFIX . $job_id, 'options' );
			$job = $this->get_job( $job_id );
			if ( null === $job || ! in_array( $job['status'], self::LIVE_STATUSES, true ) ) {
				return;
			}

			try {
				$this->run_chunk( $job );
			} catch ( \Throwable $e ) {
				$job['status'] = 'failed';
				$job['error']  = __( 'The send stopped unexpectedly.', 'dantian-course-cadence' );
				$this->finish( $job );
				Logger::log_error(
					'Pending catch-up job failed',
					[
						'job_id'    => $job_id,
						'course_id' => (int) $job['course_id'],
						'exception' => get_class( $e ),
					]
				);
			}
		} finally {
			OptionLock::release( $lock, $token );
		}
	}

	/**
	 * Send one chunk of a job and persist each student's outcome as it lands.
	 *
	 * The chunk is the next slice of the fixed-order student list, starting at the job's
	 * `processed` cursor. Each student's outcome advances the cursor and the counters in the small
	 * job record only; the list itself is never rewritten.
	 *
	 * @param array<string,mixed> $job The job, updated in place (the caller marks it failed on a throw).
	 */
	private function run_chunk( array &$job ): void {
		$job['status'] = 'running';
		$this->save( $job );

		$size = absint( apply_filters( 'dantian_course_cadence_pending_catchup_chunk_size', self::DEFAULT_CHUNK_SIZE ) );
		if ( $size < 1 ) {
			$size = self::DEFAULT_CHUNK_SIZE;
		}
		$queue = get_option( self::QUEUE_OPTION_PREFIX . $job['id'], [] );
		$chunk = array_slice( is_array( $queue ) ? $queue : [], (int) $job['processed'], $size, true );

		$this->enrollment_service->send_pending_weeks_batch(
			(int) $job['course_id'],
			$chunk,
			$this->pacing(),
			function ( int $user_id, array $result ) use ( &$job ): void {
				++$job['processed'];
				if ( $result['sent'] ) {
					++$job['students_sent'];
					$job['weeks_sent_total'] += count( $result['weeks_sent'] );
				} elseif ( 'mail_failed' === $result['reason'] ) {
					// Recorded for the retry cron; surfaced so the UI never reads it as "nothing to do".
					++$job['students_failed'];
				} else {
					// nothing_to_send | ineligible — already received, or no longer eligible.
					++$job['students_skipped'];
				}
				$this->save( $job );
			},
			(int) ( $job['prompt_id'] ?? 0 )
		);

		if ( (int) $job['processed'] < (int) $job['total'] && ! empty( $chunk ) ) {
			wp_schedule_single_event( time() + self::NEXT_CHUNK_DELAY, self::CHUNK_HOOK, [ (string) $job['id'] ] );
			return;
		}

		$job['status'] = 'done';
		$this->finish( $job );
	}

	/**
	 * Cron: delete a finished job's state.
	 *
	 * @param string $job_id Job UUID.
	 */
	public static function cleanup( string $job_id ): void {
		if ( ! wp_is_uuid( $job_id, 4 ) ) {
			return;
		}
		$job = get_option( self::JOB_OPTION_PREFIX . $job_id, null );
		if ( is_array( $job ) && in_array( $job['status'] ?? '', self::LIVE_STATUSES, true ) ) {
			return;
		}
		delete_option( self::QUEUE_OPTION_PREFIX . $job_id );
		delete_option( self::JOB_OPTION_PREFIX . $job_id );
	}

	/**
	 * Clear every scheduled job event (deactivation; uninstall uses the hook names directly).
	 * The events carry args, so wp_unschedule_hook(), which ignores them.
	 */
	public static function unschedule(): void {
		wp_unschedule_hook( self::CHUNK_HOOK );
		wp_unschedule_hook( self::CLEANUP_HOOK );
	}

	/**
	 * The before-attempt callback that pauses only between two real delivery attempts: a student
	 * who is not mailed and the last student never cost a pause.
	 *
	 * @return callable
	 */
	private function pacing(): callable {
		$attempted = false;
		return function () use ( &$attempted ): void {
			if ( $attempted ) {
				( $this->pacer )();
			}
			$attempted = true;
		};
	}

	/**
	 * Persist the job.
	 *
	 * @param array<string,mixed> $job The job.
	 */
	private function save( array $job ): void {
		$job['updated_at'] = time();
		update_option( self::JOB_OPTION_PREFIX . $job['id'], $job, false );
	}

	/**
	 * Persist a finished (done or failed) job, release its course and schedule its cleanup.
	 * The student list is no longer needed once nothing will send from it.
	 *
	 * @param array<string,mixed> $job The job.
	 */
	private function finish( array $job ): void {
		$this->save( $job );
		delete_option( self::QUEUE_OPTION_PREFIX . (string) $job['id'] );
		$pointer = self::COURSE_OPTION_PREFIX . (int) $job['course_id'];
		if ( get_option( $pointer ) === $job['id'] ) {
			delete_option( $pointer );
		}
		wp_schedule_single_event( time() + DAY_IN_SECONDS, self::CLEANUP_HOOK, [ (string) $job['id'] ] );
	}
}
