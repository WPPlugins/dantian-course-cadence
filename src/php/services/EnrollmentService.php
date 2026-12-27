<?php
/**
 * Handles enrollment-triggered events like catch-up emails for late enrollments.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CourseHelper.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CourseRef.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/OptionLock.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/EmailService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/EmailTrackingService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/ajax/EmailPrefsAjaxHandler.php';

/**
 * Class EnrollmentService
 *
 * Handles enrollment-triggered events such as catch-up emails for students
 * who enroll after a course has already started.
 *
 * @package DantianCourseCadence
 */
final class EnrollmentService {
	/**
	 * Delay in seconds before sending catch-up email after enrollment
	 *
	 * @var int
	 */
	private const CATCHUP_EMAIL_DELAY_SECONDS = 300; // 5 minutes

	/**
	 * Cron hook that drains the per-course catch-up queues (no args).
	 */
	public const QUEUE_DRAIN_HOOK = 'dantian_course_cadence_catchup_queue_drain';

	/**
	 * Option family of a course's catch-up queue: `dhcc_catchup_queue_{course_id}`, holding
	 * user_id => the time the student was queued. Not autoloaded. An option, not a transient,
	 * so it has no expiry: WP-Cron only runs on a request, so on a quiet site the drain fires
	 * well after it is due, and a queue that expired first silently dropped the student's
	 * welcome catch-up (R3-04). The drain removes each entry as it sends it.
	 */
	public const QUEUE_OPTION_PREFIX = 'dhcc_catchup_queue_';

	/**
	 * Option family of a course queue's lock row: `dhcc_catchup_queue_lock_{course_id}`.
	 */
	public const QUEUE_LOCK_PREFIX = 'dhcc_catchup_queue_lock_';

	/**
	 * Option family of the lock-free overflow rows: `dhcc_catchup_queue_overflow_{uuid}`, holding
	 * [ course_id => [ user_id => enrolled_at ] ]. A shutdown flush that cannot take a course's
	 * lock writes its entries here instead of dropping them, and the next drain merges them into
	 * the course queue under the lock (PR S1-03 / HR S1-06). Not autoloaded. It sits inside the
	 * QUEUE_OPTION_PREFIX family, so StoredNames and uninstall already cover it.
	 */
	public const QUEUE_OVERFLOW_PREFIX = 'dhcc_catchup_queue_overflow_';

	/**
	 * A queue lock older than this belongs to a run that died; it is reclaimed.
	 */
	private const QUEUE_LOCK_STALE_SECONDS = 60;

	/**
	 * Students one drain run sends unless the batch filter says otherwise.
	 */
	private const DRAIN_BATCH_DEFAULT = 20;

	/**
	 * Seconds between two drain runs while due students remain.
	 */
	private const DRAIN_RETRY_SECONDS = 60;

	/**
	 * The request's enrolments not yet written to their queues: course_id => [ user_id => time ].
	 *
	 * @var array<int, array<int, int>>
	 */
	private static array $enrol_buffer = [];

	/**
	 * Whether the shutdown flush is registered for this request.
	 *
	 * @var bool
	 */
	private static bool $flush_hooked = false;

	/**
	 * The pause a drain takes before a delivery attempt; null outside a drain.
	 *
	 * @var \Closure|null
	 */
	private ?\Closure $send_pacer = null;

	/**
	 * Timeline service.
	 *
	 * @var TimelineService
	 */
	private TimelineService $timeline_service;
	/**
	 * Prompt service.
	 *
	 * @var PromptService
	 */
	private PromptService $prompt_service;
	/**
	 * Email tracking service.
	 *
	 * @var EmailTrackingService
	 */
	private EmailTrackingService $email_tracking_service;
	/**
	 * Email service — owns the branded shell and the plain-text sender every catch-up send uses.
	 *
	 * @var EmailService
	 */
	private EmailService $email_service;

	/**
	 * Initialize the class.
	 */
	public function __construct() {
		$this->timeline_service       = new TimelineService();
		$this->prompt_service         = new PromptService();
		$this->email_tracking_service = new EmailTrackingService();
		$this->email_service          = new EmailService();
	}

	/**
	 * Register hooks for enrollment events.
	 *
	 * LMS adapters fire `dantian_course_cadence_enrollment_created` when a new
	 * enrollment is created — this is the canonical enrollment hook. The legacy
	 * `tutor_after_enrolled` hook was removed when the TutorLmsProvider adapter was
	 * introduced (pre-release) to prevent duplicate catch-up emails on Tutor LMS
	 * enrollment paths.
	 */
	public function register_hooks(): void {
		// PERF-C: clear the per-user enrolled-courses cache first (priority 5) so a
		// newly enrolled student sees the course immediately, not after the TTL.
		// RE-ENROL (ruling Q1): priority 2 runs after TimelineService::forget_enrollment_date (1),
		// so the provider's enrolment date is the new enrolment's, and before the cache and buffer.
		add_action( 'dantian_course_cadence_enrollment_created', [ $this, 'reset_ledger_on_rolling_reenrolment' ], 2, 2 );
		add_action( 'dantian_course_cadence_enrollment_created', [ $this, 'invalidate_enrollment_caches' ], 5, 2 );
		add_action( 'dantian_course_cadence_enrollment_created', [ $this, 'handle_new_enrollment' ], 10, 2 );
	}

	/**
	 * Clear a re-enrolled student's earlier delivery rows on a rolling course (RE-ENROL, ruling Q1).
	 *
	 * A rolling timeline counts weeks from the student's own enrolment date, so a student who
	 * left and re-enrolled restarts at week 1. The ledger's identity is (user_id, prompt_id),
	 * which would treat every week the earlier enrolment received as already sent. This deletes
	 * that student's rows for this course whose `sent_at` (UTC) is before the current enrolment
	 * started. A first enrolment has no such rows, and a repeat firing for the same enrolment
	 * finds only rows sent after its start, so the call is idempotent. A fixed timeline returns
	 * before any ledger read or write: its dedup is unchanged. Accepted cost (Q1): the earlier
	 * delivery history for the course leaves Analytics and the privacy export.
	 *
	 * @param int $course_id The course ID.
	 * @param int $user_id   The user ID.
	 */
	public function reset_ledger_on_rolling_reenrolment( int $course_id, int $user_id ): void {
		if ( $course_id < 1 || $user_id < 1 ) {
			return;
		}

		$timeline = $this->timeline_service->get_active_timeline( $course_id );
		if ( ! $timeline || ! TimelineService::is_rolling( $timeline ) ) {
			return;
		}

		$provider = Providers\LmsProviderRegistry::active();
		if ( null === $provider ) {
			return;
		}

		// Site-local by the provider contract; the ledger's sent_at is UTC (D0009).
		$local_start = $provider->get_enrollment_date( $user_id, $course_id );
		if ( null === $local_start || ! DateHelper::is_valid_date( $local_start ) ) {
			return;
		}

		// The cutoff is an instant. A provider that holds it (Native, Tutor) hands it over as stored, because
		// a local wall clock is ambiguous for the hour DST ends and converting it back can name the wrong
		// pass: a rolling week sent after the enrolment would then be cleared and sent again. LifterLMS
		// exposes the date only as a site-local string, so it keeps the conversion (that one hour a year).
		$utc_start = method_exists( $provider, 'get_enrollment_date_gmt' ) ? $provider->get_enrollment_date_gmt( $user_id, $course_id ) : null;
		if ( null === $utc_start || ! DateHelper::is_valid_date( $utc_start ) ) {
			$utc_start = DateHelper::site_local_to_utc( $local_start );
		}

		$deleted = ( new EmailTrackingRepository() )->delete_for_user_course_before( $course_id, $user_id, $utc_start );
		if ( $deleted > 0 ) {
			Logger::log_info(
				'Rolling re-enrolment cleared earlier delivery rows',
				[
					'course_id' => $course_id,
					'user_id'   => $user_id,
					'rows'      => $deleted,
				]
			);
		}
	}

	/**
	 * Clear caches affected by an enrolment change (PERF-C).
	 *
	 * @param int $course_id The course ID (required by the action signature).
	 * @param int $user_id   The user ID whose enrolled-courses list changed.
	 */
	public function invalidate_enrollment_caches( int $course_id, int $user_id ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- $course_id is part of the action signature; only the per-user list is cached here.
		if ( $user_id ) {
			( new CacheService() )->invalidate_user_enrolled_courses( $user_id );
		}
	}

	/**
	 * Buffer a new enrolment for its course's catch-up queue (PERF-16, R3 2026-11-09).
	 *
	 * Nothing is written here: the request's enrolments are written once per course by
	 * flush_enrolment_buffer(), which a bulk caller runs when its loop ends and `shutdown` runs
	 * for everyone else. A bulk add of N students is then one queue write per course and at most
	 * one cron write, instead of a transient and a cron event per student. The student-only
	 * guards and the send-catch-up filter run at the flush, once per course.
	 *
	 * @param int $course_id The course ID.
	 * @param int $user_id   The user ID.
	 */
	public function handle_new_enrollment( int $course_id, int $user_id ): void {
		if ( ! $course_id || ! $user_id ) {
			return;
		}

		// The first enrolment time wins: a re-fired event cannot push the student's delay back.
		self::$enrol_buffer[ $course_id ][ $user_id ] ??= time();

		if ( ! self::$flush_hooked ) {
			add_action( 'shutdown', [ self::class, 'flush_enrolment_buffer' ] );
			self::$flush_hooked = true;
		}
	}

	/**
	 * Write the request's buffered enrolments into their course queues and arm one drain event.
	 *
	 * Each buffered student passes or fails the same guards handle_new_enrollment() used to run
	 * per student (not an instructor account, not an instructor of the course, the
	 * `dantian_course_cadence_send_catchup_emails` filter), read once per course here. Only a
	 * course with an active fixed timeline queues (PendingCatchupService::queues_automatic_catchup()).
	 * A rolling course queues only a student who joined on the send day after the send time, for
	 * week 1 (H4, PendingCatchupService::queues_rolling_week_one()): the next run sends everyone else
	 * their week 1, so a queued entry would be a false label (ruling M2). A course with no
	 * active timeline queues no one (ruling N1): a timeline created before the drain ran would
	 * have it send half-written prompts; the pending summary lists the student once a timeline
	 * is active, for a manual send. The queue
	 * is a read-modify-write of one option, so it runs under the course's lock: two requests
	 * enrolling at once would otherwise each drop the other's students.
	 */
	public static function flush_enrolment_buffer(): void {
		$buffer             = self::$enrol_buffer;
		self::$enrol_buffer = [];
		if ( empty( $buffer ) ) {
			return;
		}

		$provider = Providers\LmsProviderRegistry::active();
		$queued   = false;
		// One read for every buffered course's active timeline: only an active timeline
		// queues an automatic catch-up (PendingCatchupService::queues_automatic_catchup(), and
		// queues_rolling_week_one() for a rolling one).
		$timelines = ( new TimelineService() )->get_active_timelines_for_courses( array_map( 'intval', array_keys( $buffer ) ) );

		foreach ( $buffer as $course_id => $users ) {
			$course_id = (int) $course_id;
			$timeline  = $timelines[ $course_id ] ?? null;
			if ( ! PendingCatchupService::queues_automatic_catchup( $timeline ) ) {
				if ( null === $provider || empty( $timeline ) ) {
					continue;
				}
				$dates = ( new self() )->resolve_enrollment_dates( $provider, $course_id, array_map( 'intval', array_keys( $users ) ) );
				$users = array_filter(
					$users,
					static fn( $joined_at, $user_id ): bool => PendingCatchupService::queues_rolling_week_one( $timeline, (int) $joined_at, $dates[ (int) $user_id ] ?? null ),
					ARRAY_FILTER_USE_BOTH
				);
				if ( [] === $users ) {
					continue;
				}
			}
			$user_ids = array_map( 'intval', array_keys( $users ) );

			// Defensive guards, batched: trainer accounts and the course's instructors never
			// receive a student catch-up. With no active provider every student passes, as before.
			$instructor_accounts = null === $provider ? [] : array_fill_keys( array_map( 'intval', $provider->get_instructor_account_ids( $user_ids ) ), true );
			$course_instructors  = null === $provider ? [] : array_fill_keys( array_map( 'intval', $provider->get_course_instructors( $course_id ) ), true );

			$accepted = [];
			foreach ( $users as $user_id => $enrolled_at ) {
				$user_id = (int) $user_id;
				if ( isset( $instructor_accounts[ $user_id ] ) || isset( $course_instructors[ $user_id ] ) ) {
					continue;
				}
				if ( ! apply_filters( 'dantian_course_cadence_send_catchup_emails', true, $course_id, $user_id ) ) {
					continue;
				}
				$accepted[ $user_id ] = (int) $enrolled_at;
			}

			if ( ! empty( $accepted ) && self::enqueue( $course_id, $accepted ) ) {
				$queued = true;
			}
		}

		if ( $queued ) {
			// A queued student is no longer "behind and sendable" (R12): the cached pending
			// totals and summaries read the queue, so they move with it.
			PendingCatchupService::invalidate_totals_cache();
			self::schedule_drain( time() + self::CATCHUP_EMAIL_DELAY_SECONDS );
		}
	}

	/**
	 * Merge students into a course's queue under its lock. An entry already queued keeps its
	 * earlier time. At shutdown, a held lock parks the entries in an overflow row instead.
	 *
	 * @param int             $course_id Course ID.
	 * @param array<int, int> $entries   user_id => enrolled_at.
	 * @return bool True when the entries were stored (in the queue or an overflow row).
	 */
	private static function enqueue( int $course_id, array $entries ): bool {
		$at_shutdown = doing_action( 'shutdown' );
		$lock        = self::QUEUE_LOCK_PREFIX . $course_id;
		// At shutdown one attempt: the overflow row below needs no lock, so waiting buys nothing.
		$token = self::acquire_queue_lock( $lock, $at_shutdown ? 1 : 20 );
		if ( null === $token ) {
			// Never drop a student. Before shutdown, hand the entries back so the shutdown flush
			// retries them; at shutdown, park them in an overflow row the next drain merges.
			if ( $at_shutdown ) {
				return self::write_overflow( $course_id, $entries );
			}
			foreach ( $entries as $user_id => $enrolled_at ) {
				self::$enrol_buffer[ $course_id ][ $user_id ] ??= $enrolled_at;
			}
			if ( ! self::$flush_hooked ) {
				add_action( 'shutdown', [ self::class, 'flush_enrolment_buffer' ] );
				self::$flush_hooked = true;
			}
			return false;
		}

		try {
			$name = self::QUEUE_OPTION_PREFIX . $course_id;
			// Re-read under the lock: another request may have written the queue since this one
			// last read it.
			wp_cache_delete( $name, 'options' );
			$queue = get_option( $name, [] );
			$queue = is_array( $queue ) ? $queue : [];
			foreach ( $entries as $user_id => $enrolled_at ) {
				if ( ! isset( $queue[ $user_id ] ) || (int) $queue[ $user_id ] > $enrolled_at ) {
					$queue[ $user_id ] = $enrolled_at;
				}
			}
			update_option( $name, $queue, false );
			return true;
		} finally {
			OptionLock::release( $lock, $token );
		}
	}

	/**
	 * Park a course's entries in a fresh overflow row: a new, uniquely named option, so no other
	 * request writes it and no lock is needed. The next drain merges it into the course queue.
	 *
	 * @param int             $course_id Course ID.
	 * @param array<int, int> $entries   user_id => enrolled_at.
	 * @return bool True when the entries were stored (a drain must then be armed).
	 */
	private static function write_overflow( int $course_id, array $entries ): bool {
		if ( add_option( self::QUEUE_OVERFLOW_PREFIX . wp_generate_uuid4(), [ $course_id => $entries ], '', false ) ) {
			return true;
		}
		Logger::log_error(
			'Catch-up queue — lock held and overflow write failed; enrolments not queued',
			[
				'course_id' => $course_id,
				'students'  => count( $entries ),
			]
		);
		return false;
	}

	/**
	 * Take a course queue's lock, waiting briefly for a holder: every holder only rewrites one
	 * option, so a wait of a second covers any live one.
	 *
	 * @param string $lock     Lock option name.
	 * @param int    $attempts Tries, 50 ms apart (20 is the one-second wait).
	 * @return string|null The lock token, or null when the lock stayed held.
	 */
	private static function acquire_queue_lock( string $lock, int $attempts = 20 ): ?string {
		for ( $attempt = 0; $attempt < $attempts; $attempt++ ) {
			if ( $attempt > 0 ) {
				usleep( 50000 );
			}
			$token = OptionLock::acquire( $lock, self::QUEUE_LOCK_STALE_SECONDS );
			if ( null !== $token ) {
				return $token;
			}
		}
		return null;
	}

	/**
	 * Make sure a drain runs at or before $at: one cron write when none is pending, none when an
	 * earlier one already is.
	 *
	 * @param int $at Unix time the drain is wanted.
	 */
	private static function schedule_drain( int $at ): void {
		$next = wp_next_scheduled( self::QUEUE_DRAIN_HOOK );
		if ( false !== $next && $next <= $at ) {
			return;
		}
		if ( false !== $next ) {
			wp_unschedule_event( $next, self::QUEUE_DRAIN_HOOK );
		}
		wp_schedule_single_event( $at, self::QUEUE_DRAIN_HOOK );
	}

	/**
	 * Every course queue, overflow rows folded in (the earliest time wins): course_id =>
	 * [ user_id => enrolled_at ]. What is still waiting, for re-arming the drain.
	 *
	 * @return array<int, array<int, int>>
	 */
	private static function read_queues(): array {
		[ $queues, $overflow ] = self::read_queue_rows();
		foreach ( $overflow as $courses ) {
			foreach ( $courses as $course_id => $entries ) {
				$queues[ $course_id ] = self::merge_entries( $queues[ $course_id ] ?? [], $entries );
			}
		}
		return $queues;
	}

	/**
	 * Which students of the given courses have an automatic catch-up waiting in the queue
	 * (L-13): the course queue option and the lock-free overflow rows both count. A read only,
	 * for the pending-catch-up surfaces to show "queued" in place of a manual Send. It takes no
	 * lock and writes nothing, and reads every queue row in one query whatever the number of
	 * courses or students.
	 *
	 * @param int[] $course_ids Courses to report on.
	 * @return array<int, array<int, true>> course_id => [ user_id => true ]; a course with nothing queued is absent.
	 */
	public static function queued_user_ids( array $course_ids ): array {
		$wanted = array_fill_keys( array_map( 'intval', $course_ids ), true );
		$found  = [];
		foreach ( self::read_queues() as $course_id => $entries ) {
			if ( isset( $wanted[ $course_id ] ) && ! empty( $entries ) ) {
				$found[ $course_id ] = array_fill_keys( array_map( 'intval', array_keys( $entries ) ), true );
			}
		}
		return $found;
	}

	/**
	 * Merge entries into a queue: one entry per student, the earliest time kept.
	 *
	 * @param array<int, int> $queue   user_id => enrolled_at.
	 * @param array<int, int> $entries user_id => enrolled_at.
	 * @return array<int, int>
	 */
	private static function merge_entries( array $queue, array $entries ): array {
		foreach ( $entries as $user_id => $enrolled_at ) {
			if ( ! isset( $queue[ $user_id ] ) || (int) $queue[ $user_id ] > (int) $enrolled_at ) {
				$queue[ $user_id ] = (int) $enrolled_at;
			}
		}
		return $queue;
	}

	/**
	 * Merge the overflow rows into their course queues, each course under its lock with one
	 * queue write; a row is deleted only after its course queue holds its entries. A course whose
	 * lock is held keeps its rows for the next drain. A merge that dies before the delete is
	 * repeated by the next drain: merging the same entries again changes nothing.
	 *
	 * @param array<string, array<int, array<int, int>>> $overflow option_name => [ course_id => entries ].
	 */
	private static function merge_overflow( array $overflow ): void {
		$by_course = [];
		foreach ( $overflow as $name => $courses ) {
			foreach ( array_keys( $courses ) as $course_id ) {
				$by_course[ $course_id ][] = $name;
			}
		}

		$merged = [];
		foreach ( $by_course as $course_id => $names ) {
			$lock  = self::QUEUE_LOCK_PREFIX . $course_id;
			$token = self::acquire_queue_lock( $lock );
			if ( null === $token ) {
				continue;
			}
			try {
				$queue_name = self::QUEUE_OPTION_PREFIX . $course_id;
				wp_cache_delete( $queue_name, 'options' );
				$queue = get_option( $queue_name, [] );
				$queue = is_array( $queue ) ? $queue : [];
				foreach ( $names as $name ) {
					$queue = self::merge_entries( $queue, $overflow[ $name ][ $course_id ] );
				}
				update_option( $queue_name, $queue, false );
				foreach ( $names as $name ) {
					$merged[ $name ][ $course_id ] = true;
				}
			} finally {
				OptionLock::release( $lock, $token );
			}
		}

		// A row goes once every course it names is merged.
		foreach ( $overflow as $name => $courses ) {
			if ( count( $merged[ $name ] ?? [] ) === count( $courses ) ) {
				delete_option( $name );
			}
		}
	}

	/**
	 * Every course queue and every overflow row, read in one query.
	 *
	 * The values are a plan only; each send claims its entries under the course lock first.
	 *
	 * @return array{0: array<int, array<int, int>>, 1: array<string, array<int, array<int, int>>>}
	 *         [ course_id => [ user_id => enrolled_at ], overflow option_name => [ course_id => entries ] ].
	 */
	private static function read_queue_rows(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one read of every course queue row by its registered prefix; no WP API lists options by prefix, and a cached copy could miss another request's write.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s AND option_name NOT LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( self::QUEUE_OPTION_PREFIX ) . '%',
				$wpdb->esc_like( self::QUEUE_LOCK_PREFIX ) . '%'
			),
			ARRAY_A
		);

		$queues   = [];
		$overflow = [];
		foreach ( (array) $rows as $row ) {
			$name  = (string) $row['option_name'];
			$value = maybe_unserialize( $row['option_value'] );
			if ( ! is_array( $value ) || empty( $value ) ) {
				continue;
			}
			if ( 0 === strpos( $name, self::QUEUE_OVERFLOW_PREFIX ) ) {
				if ( ! wp_is_uuid( substr( $name, strlen( self::QUEUE_OVERFLOW_PREFIX ) ), 4 ) ) {
					continue;
				}
				foreach ( $value as $course_id => $entries ) {
					if ( (int) $course_id > 0 && is_array( $entries ) && ! empty( $entries ) ) {
						$overflow[ $name ][ (int) $course_id ] = array_map( 'intval', $entries );
					}
				}
				continue;
			}
			$suffix = substr( $name, strlen( self::QUEUE_OPTION_PREFIX ) );
			if ( ctype_digit( $suffix ) ) {
				$queues[ (int) $suffix ] = array_map( 'intval', $value );
			}
		}
		return [ $queues, $overflow ];
	}

	/**
	 * Remove a drain batch's students from one course queue under its lock, in one write of the
	 * remainder (PR S1-02). Only the run whose claim removed an entry sends it, so two drains
	 * cannot both mail the same student.
	 *
	 * @param int   $course_id Course ID.
	 * @param int[] $user_ids  The batch's students queued in this course.
	 * @return array<int, true> user_id => true for each entry this run removed.
	 */
	private static function claim_batch( int $course_id, array $user_ids ): array {
		$lock  = self::QUEUE_LOCK_PREFIX . $course_id;
		$token = self::acquire_queue_lock( $lock );
		if ( null === $token ) {
			return [];
		}

		try {
			$name = self::QUEUE_OPTION_PREFIX . $course_id;
			wp_cache_delete( $name, 'options' );
			$queue = get_option( $name, [] );
			if ( ! is_array( $queue ) ) {
				return [];
			}
			$claimed = [];
			foreach ( $user_ids as $user_id ) {
				if ( isset( $queue[ $user_id ] ) ) {
					unset( $queue[ $user_id ] );
					$claimed[ $user_id ] = true;
				}
			}
			if ( empty( $claimed ) ) {
				return [];
			}
			if ( empty( $queue ) ) {
				delete_option( $name );
			} else {
				update_option( $name, $queue, false );
			}
			// The claimed students leave the queue, so the cached pending figures read it again
			// (R12) even when the drain then finds nothing to send them.
			PendingCatchupService::invalidate_totals_cache();
			return $claimed;
		} finally {
			OptionLock::release( $lock, $token );
		}
	}

	/**
	 * Cron: send the catch-ups that are due, a batch at a time, and re-arm while any remain.
	 *
	 * A student is due once any of their entries is older than the catch-up delay. In
	 * consolidated mode the student gets one email for every course they are queued in, so the
	 * courses joined before the drain runs ride together (today's rule); in individual mode each
	 * due course is its own email. Each entry is claimed before it is sent, and a pause is taken
	 * only between two real delivery attempts.
	 */
	public function drain_catchup_queue(): void {
		[ $queues, $overflow ] = self::read_queue_rows();
		if ( ! empty( $overflow ) ) {
			// Entries a held lock parked at shutdown join their course queues before the plan.
			self::merge_overflow( $overflow );
			[ $queues ] = self::read_queue_rows();
		}
		if ( empty( $queues ) ) {
			// An overflow row whose course lock was held stays queued: try again shortly.
			if ( ! empty( $overflow ) && ! empty( self::read_queues() ) ) {
				self::schedule_drain( time() + self::DRAIN_RETRY_SECONDS );
			}
			return;
		}

		$now    = time();
		$cutoff = $now - self::CATCHUP_EMAIL_DELAY_SECONDS;

		// user_id => [ course_id => enrolled_at ], and each user's oldest entry.
		$by_user = [];
		foreach ( $queues as $course_id => $queue ) {
			foreach ( $queue as $user_id => $enrolled_at ) {
				$by_user[ (int) $user_id ][ (int) $course_id ] = (int) $enrolled_at;
			}
		}
		$due = [];
		foreach ( $by_user as $user_id => $courses ) {
			$oldest = min( $courses );
			if ( $oldest <= $cutoff ) {
				$due[ $user_id ] = $oldest;
			}
		}
		// Oldest enrolment first; ties in user order, so the order is stable.
		uksort(
			$due,
			static fn( int $a, int $b ): int => [ $due[ $a ], $a ] <=> [ $due[ $b ], $b ]
		);

		$batch = absint( apply_filters( 'dantian_course_cadence_catchup_drain_batch', self::DRAIN_BATCH_DEFAULT ) );
		if ( $batch < 1 ) {
			$batch = self::DRAIN_BATCH_DEFAULT;
		}
		$user_ids = array_slice( array_keys( $due ), 0, $batch );

		if ( ! empty( $user_ids ) ) {
			$this->send_due( $user_ids, $by_user, $cutoff );
		}

		self::arm_for( self::read_queues(), $now );
	}

	/**
	 * Re-arm a lost drain event while a queue is still waiting.
	 *
	 * The drain is a single event, armed by an enrolment flush and by the drain itself. If it is
	 * lost (a cron-array overwrite, a deactivation), nothing else re-arms it and the queued students
	 * are never sent their catch-up. The cron self-heal calls this; the pending-event check is a read
	 * of the autoloaded cron option, so the queue query runs only when the event is missing.
	 */
	public static function ensure_drain_armed(): void {
		if ( false !== wp_next_scheduled( self::QUEUE_DRAIN_HOOK ) ) {
			return;
		}
		self::arm_for( self::read_queues(), time() );
	}

	/**
	 * Arm the drain for the oldest waiting entry: when it falls due, or shortly if it already has.
	 *
	 * @param array<int, array<int, int>> $queues course_id => [ user_id => enrolled_at ].
	 * @param int                         $now    Unix time of this run.
	 */
	private static function arm_for( array $queues, int $now ): void {
		$oldest = PHP_INT_MAX;
		foreach ( $queues as $queue ) {
			if ( ! empty( $queue ) ) {
				$oldest = min( $oldest, min( $queue ) );
			}
		}
		if ( PHP_INT_MAX === $oldest ) {
			return;
		}
		$next_due = $oldest + self::CATCHUP_EMAIL_DELAY_SECONDS;
		self::schedule_drain( $next_due <= $now ? $now + self::DRAIN_RETRY_SECONDS : $next_due );
	}

	/**
	 * Claim and send one drain batch.
	 *
	 * The batch is claimed first, one claim per course (one lock, one queue write), then sent in
	 * order. A run that dies mid-send loses the unsent rest of its claimed batch, the same
	 * claim-before-send trade the per-entry claim made for one entry.
	 *
	 * @param int[]                       $user_ids Due students, in send order.
	 * @param array<int, array<int, int>> $by_user  user_id => [ course_id => enrolled_at ].
	 * @param int                         $cutoff   An entry at or before this time is due.
	 */
	private function send_due( array $user_ids, array $by_user, int $cutoff ): void {
		$consolidate = get_option( 'dhcc_email_consolidate', 'consolidated' ) === 'consolidated';

		cache_users( $user_ids );

		// Each student's courses, in the order the student joined them; in individual mode only
		// the due ones. The same plan decides what is claimed and what is sent.
		$plan     = [];
		$to_claim = [];
		foreach ( $user_ids as $user_id ) {
			$courses = $by_user[ $user_id ];
			if ( ! $consolidate ) {
				$courses = array_filter( $courses, static fn( int $enrolled_at ): bool => $enrolled_at <= $cutoff );
			}
			uksort(
				$courses,
				static fn( int $a, int $b ): int => [ $courses[ $a ], $a ] <=> [ $courses[ $b ], $b ]
			);
			$plan[ $user_id ] = array_keys( $courses );
			foreach ( $plan[ $user_id ] as $course_id ) {
				$to_claim[ $course_id ][] = $user_id;
			}
		}

		$claimed_by_course = [];
		foreach ( $to_claim as $course_id => $course_users ) {
			$claimed_by_course[ $course_id ] = self::claim_batch( (int) $course_id, $course_users );
		}

		$attempted        = false;
		$this->send_pacer = static function () use ( &$attempted ): void {
			if ( $attempted ) {
				usleep( 100000 );
			}
			$attempted = true;
		};

		try {
			foreach ( $user_ids as $user_id ) {
				$claimed = [];
				foreach ( $plan[ $user_id ] as $course_id ) {
					if ( isset( $claimed_by_course[ $course_id ][ $user_id ] ) ) {
						$claimed[] = $course_id;
					}
				}

				if ( $consolidate ) {
					if ( ! empty( $claimed ) ) {
						$this->send_catchup_for_courses( $user_id, $claimed );
					}
					continue;
				}
				foreach ( $claimed as $course_id ) {
					$this->send_catchup_email( $course_id, $user_id );
				}
			}
		} finally {
			$this->send_pacer = null;
		}
	}

	/**
	 * Called just before each real delivery attempt; paces a drain's sends.
	 */
	private function before_send(): void {
		if ( null !== $this->send_pacer ) {
			( $this->send_pacer )();
		}
	}

	/**
	 * Send catch-up email to a newly enrolled student.
	 *
	 * Reports what actually happened so callers (the manual send button, tests) never
	 * guess success. `reason` is one of: `sent`, `suppressed` (an external consumer owns
	 * delivery via the suppress_dispatch filter and the weeks are recorded as sent, so
	 * `sent` is true), `nothing_to_send` (the student already has every due prompt),
	 * `mail_failed` (wp_mail returned false; the failure is recorded for the retry cron),
	 * `ineligible` (instructor, opted out, no course/timeline, a rolling
	 * timeline outside its week 1 window (H4), or user missing).
	 *
	 * @param int    $course_id The course ID.
	 * @param int    $user_id   The student user ID.
	 * @param string $mode      'welcome' (a newly enrolled student) or 'pending' (an existing
	 *                          student being sent guidance they have not yet received).
	 * @return array{sent:bool,reason:string,weeks_sent:int[]} The send outcome.
	 */
	public function send_catchup_email( int $course_id, int $user_id, string $mode = 'welcome' ): array {
		$prepared = $this->prepare_catchup( $course_id, $user_id );
		if ( isset( $prepared['reason'] ) ) {
			return $this->catchup_outcome( false, $prepared['reason'] );
		}

		$user = get_user_by( 'ID', $user_id );
		if ( ! $user ) {
			return $this->catchup_outcome( false, 'ineligible' );
		}

		return $this->deliver_catchup( $user, $prepared, $mode );
	}

	/**
	 * Gather one student's catch-up for one course: the eligibility re-check, the course and its
	 * active timeline, the due week (a rolling student: week 1 only, H4), and the student-visible prompts not yet received,
	 * grouped by week.
	 *
	 * @param int $course_id The course ID.
	 * @param int $user_id   The student user ID.
	 * @return array Either `reason` (`ineligible` or `nothing_to_send`), or the catch-up:
	 *               `course`, `timeline`, `current_week` (the due week) and `prompts_by_week`.
	 * @phpstan-return array{reason:'ineligible'|'nothing_to_send'}|array{course:CourseRef,timeline:array<string,mixed>,current_week:int,prompts_by_week:array<int,array<int,array<string,mixed>>>}
	 */
	private function prepare_catchup( int $course_id, int $user_id ): array {
		if ( ! $this->is_catchup_eligible( $course_id, $user_id ) ) {
			return [ 'reason' => 'ineligible' ];
		}

		$course = CourseRef::resolve( $course_id );
		if ( null === $course ) {
			return [ 'reason' => 'ineligible' ];
		}

		$timeline = $this->timeline_service->get_active_timeline( $course_id );
		if ( ! $timeline ) {
			return [ 'reason' => 'ineligible' ];
		}

		$now = current_time( 'mysql' );
		if ( TimelineService::is_rolling( $timeline ) ) {
			// H4: week 1 only, and only when no weekly run will send it. Asked again here because the
			// class can be paused, or the send day changed, while the student waits in the queue.
			if ( ! PendingCatchupService::rolling_week_one_missed( $timeline, $this->timeline_service->enrollment_date( $user_id, $course_id ), $now ) ) {
				return [ 'reason' => 'ineligible' ];
			}
			$current_week = 1;
		} else {
			// The DUE week — last dispatch not suppressed by a break — not the calendar week,
			// so an enrolment during a break is caught up only to what has actually gone out.
			$current_week = $this->timeline_service->calculate_due_week( $timeline, $now );
		}

		// Student-visible prompts up to the current week. The audience prefilter
		// matters here (not only at render time, where it always applied): DB v6
		// records delivery PER PROMPT, and a trainer-only week must never be
		// marked delivered to a student (it previously recorded a week row and
		// rendered an empty week heading).
		$all_prompts     = $this->prompt_service->get_all_prompts_for_timeline( $timeline['id'] );
		$catchup_prompts = array_filter(
			$all_prompts,
			static fn( $prompt ) => (int) $prompt['week_number'] <= $current_week
				&& in_array( $prompt['audience'] ?? '', [ 'student', 'both' ], true )
		);

		// v6 dedupe — this path previously had none (it relied on the upsert to
		// absorb re-records): only prompts the student has NOT received survive,
		// so a re-fired enrollment hook or a prompt added after a prior catch-up
		// sends exactly the missing content.
		$catchup_prompts = $this->email_tracking_service->filter_unreceived_prompts( $course_id, $user_id, array_values( $catchup_prompts ) );

		if ( empty( $catchup_prompts ) ) {
			return [ 'reason' => 'nothing_to_send' ];
		}

		// Group prompts by week.
		$prompts_by_week = [];
		foreach ( $catchup_prompts as $prompt ) {
			$week = (int) $prompt['week_number'];
			if ( ! isset( $prompts_by_week[ $week ] ) ) {
				$prompts_by_week[ $week ] = [];
			}
			$prompts_by_week[ $week ][] = $prompt;
		}

		return [
			'course'          => $course,
			'timeline'        => $timeline,
			'current_week'    => $current_week,
			'prompts_by_week' => $prompts_by_week,
		];
	}

	/**
	 * Send a gathered catch-up to the student and record delivery per prompt.
	 *
	 * @param \WP_User $user     The student.
	 * @param array    $prepared A prepare_catchup() result that is not a `reason`; a precomputed
	 *                           `student_week` is used as is.
	 * @param string   $mode     'welcome' or 'pending' (see send_catchup_email()).
	 * @phpstan-param array{course:CourseRef,timeline:array<string,mixed>,current_week:int,prompts_by_week:array<int,array<int,array<string,mixed>>>,student_week?:int} $prepared
	 * @return array{sent:bool,reason:string,weeks_sent:int[]} The send outcome.
	 */
	private function deliver_catchup( \WP_User $user, array $prepared, string $mode ): array {
		$course          = $prepared['course'];
		$timeline        = $prepared['timeline'];
		$current_week    = $prepared['current_week'];
		$prompts_by_week = $prepared['prompts_by_week'];
		$course_id       = $course->ID;
		$user_id         = (int) $user->ID;
		if ( 'pending' !== $mode && TimelineService::is_rolling( $timeline ) ) {
			$mode = 'first_week'; // H4: a rolling student's own week 1. They have missed nothing.
		}

		$context = $this->student_context( $user, $course, $current_week );

		// The sentence names the student's CALENDAR week (what the Overview and student page
		// show); $current_week stays the due week and only bounds the catch-up content.
		$student_week = $prepared['student_week'] ?? $this->timeline_service->calculate_student_week( $timeline, $user_id, current_time( 'mysql' ) );

		// Send consolidated catch-up email.
		if ( 'pending' === $mode ) {
			$subject = self::pending_subject( $course );
		} elseif ( 'first_week' === $mode ) {
			$subject = sprintf(
				/* translators: %s: course title */
				__( 'Welcome to %s - Your week 1 guidance', 'dantian-course-cadence' ),
				$course->post_title
			);
		} else {
			$subject = sprintf(
				/* translators: %s: course title */
				__( 'Welcome to %s - Your guidance catch-up', 'dantian-course-cadence' ),
				$course->post_title
			);
		}

		$body = $this->email_service->render_branded_email(
			$this->catchup_heading( $course, $mode ),
			$this->build_catchup_email_body( $prompts_by_week, $context, $course, $current_week, $mode, $student_week ),
			$context
		);

		// B2: suppress_dispatch filter for catch-up email. When suppressed, an
		// external consumer owns delivery by contract — that still counts as sent.
		$sent       = true;
		$suppressed = false;
		$today      = substr( current_time( 'mysql' ), 0, 10 );
		if ( $this->email_service->is_dispatch_suppressed(
			[
				'dispatch_type' => 'catchup',
				'student_id'    => $user_id,
				'course_id'     => $course_id,
				'week_start'    => $today,
				'week_end'      => $today,
				'audience'      => 'student',
			]
		) ) {
			$suppressed = true;
		} else {
			$this->before_send();
			$sent = $this->email_service->send_html_email( $user->user_email, $subject, $body );
		}

		// Record delivery state per prompt (DB v6), gated on the real send result —
		// a failed row is what the retry cron re-sends; recording sent on a failure
		// would hide the miss permanently.
		foreach ( $prompts_by_week as $week => $week_prompts ) {
			if ( $sent ) {
				$this->email_tracking_service->record_sent_prompts( $course_id, $timeline['id'], $week, $user_id, $week_prompts, EmailTrackingRepository::KIND_CATCHUP );
			} else {
				$this->email_tracking_service->record_failed_prompts( $course_id, $timeline['id'], $week, $user_id, $week_prompts, EmailService::failure_reason( 'wp_mail returned false (catch-up)' ), EmailTrackingRepository::KIND_CATCHUP );
			}
		}

		if ( ! $sent ) {
			// Not announced as sent, so its listener will not run; failed rows were just written,
			// so drop the cached pending totals here.
			PendingCatchupService::invalidate_totals_cache();
			return $this->catchup_outcome( false, 'mail_failed' );
		}

		// Log the catch-up email (a suppressed send counts as sent by contract).
		do_action( 'dantian_course_cadence_catchup_email_sent', $user_id, $course_id, $current_week );

		return $this->catchup_outcome( true, $suppressed ? 'suppressed' : 'sent', array_map( 'intval', array_keys( $prompts_by_week ) ) );
	}

	/**
	 * Full placeholder context for a catch-up send — the canonical build_context() set plus the
	 * salutation — so {first_name}/{last_name}/{instructor_name}/{current_date} resolve (EMF-02).
	 *
	 * @param object    $user   The student (WP_User or a minimal user object).
	 * @param CourseRef $course The course reference.
	 * @param int       $week   Week number for {week_number}.
	 * @return array<string,string> Placeholder context.
	 */
	private function student_context( object $user, CourseRef $course, int $week ): array {
		return array_merge(
			PlaceholderHelper::build_context( $user, $course, $week ),
			[ 'greeting_name' => PlaceholderHelper::resolve_greeting_name( $user ) ]
		);
	}

	/**
	 * Heading shown in the branded shell of a single-course catch-up email.
	 *
	 * @param CourseRef $course The course reference.
	 * @param string    $mode   'welcome', 'first_week' or 'pending'.
	 * @return string Heading text.
	 */
	private function catchup_heading( CourseRef $course, string $mode ): string {
		if ( 'pending' === $mode ) {
			return sprintf(
				/* translators: %s: course title */
				__( 'New guidance for %s', 'dantian-course-cadence' ),
				$course->post_title
			);
		}

		if ( 'first_week' === $mode ) {
			return __( 'Your week 1 guidance', 'dantian-course-cadence' );
		}

		return __( 'Your guidance catch-up', 'dantian-course-cadence' );
	}

	/**
	 * Whether a student may be sent a catch-up for a course right now.
	 *
	 * The single source of truth for every catch-up send path (single, consolidated and pending),
	 * so the guards cannot drift between them. Catch-ups are student-only and are sent minutes
	 * after the enrolment that queued them, so everything is asked at send time: an active LMS
	 * provider, not an instructor account, not an instructor of this course, enrolled NOW, and
	 * not opted out of the course's emails (A7).
	 *
	 * A batch caller (send_pending_weeks_batch()) passes the course-level facts it read once for
	 * every student; the predicate is the same, only where the answers come from differs.
	 *
	 * @param int        $course_id The course ID.
	 * @param int        $user_id   The student user ID.
	 * @param array|null $primed    Null to read everything now, or the batch's course-level reads:
	 *                              `provider` (the active provider), `instructor_accounts` and
	 *                              `course_instructors` (user_id => true sets).
	 * @phpstan-param array{provider:Contracts\LmsProviderInterface,instructor_accounts:array<int,true>,course_instructors:array<int,true>}|null $primed
	 * @return bool True when the catch-up may be sent.
	 */
	private function is_catchup_eligible( int $course_id, int $user_id, ?array $primed = null ): bool {
		$provider = null === $primed ? Providers\LmsProviderRegistry::active() : $primed['provider'];
		if ( null === $provider ) {
			return false;
		}

		$is_instructor_account = null === $primed
			? $provider->is_user_instructor_account( $user_id )
			: isset( $primed['instructor_accounts'][ $user_id ] );
		if ( $is_instructor_account ) {
			return false;
		}

		// Providers differ on the id type they return; compare as ints so none can slip past.
		$instructs_course = null === $primed
			? in_array( $user_id, array_map( 'intval', $provider->get_course_instructors( $course_id ) ), true )
			: isset( $primed['course_instructors'][ $user_id ] );
		if ( $instructs_course ) {
			return false;
		}

		// R3-05: only a student who is enrolled NOW is caught up, so a cancelled or expired
		// enrolment is never mailed (or recorded as delivered).
		if ( ! $provider->is_user_enrolled( $user_id, $course_id ) ) {
			return false;
		}

		return ! EmailPrefsAjaxHandler::is_opted_out( $user_id, $course_id );
	}

	/**
	 * Build a catch-up send outcome.
	 *
	 * @param bool   $sent       Whether the catch-up counts as delivered.
	 * @param string $reason     Outcome reason (see send_catchup_email()).
	 * @param int[]  $weeks_sent Week numbers delivered.
	 * @return array{sent:bool,reason:string,weeks_sent:int[]}
	 */
	private function catchup_outcome( bool $sent, string $reason, array $weeks_sent = [] ): array {
		return [
			'sent'       => $sent,
			'reason'     => $reason,
			'weeks_sent' => $weeks_sent,
		];
	}

	/**
	 * Send one student a single catch-up email covering the given courses.
	 *
	 * Gathers the owed prompts of each course and sends one combined email; a course that is no
	 * longer eligible or owes nothing is left out, and when only one course remains the
	 * single-course template is used.
	 *
	 * @param int   $user_id    The student user ID.
	 * @param int[] $course_ids The queued course IDs, in the order the student joined them.
	 */
	public function send_catchup_for_courses( int $user_id, array $course_ids ): void {
		if ( Providers\LmsProviderRegistry::active()?->is_user_instructor_account( $user_id ) ?? false ) {
			return;
		}

		$course_ids = array_values( array_unique( array_map( 'intval', $course_ids ) ) );
		if ( empty( $course_ids ) ) {
			return;
		}

		$user = get_user_by( 'ID', $user_id );
		if ( ! $user ) {
			return;
		}

		// If only one course queued, delegate to the single-course sender.
		if ( count( $course_ids ) === 1 ) {
			$this->send_catchup_email( $course_ids[0], $user_id );
			return;
		}

		// Gather per-course catch-up data.
		$course_sections = [];

		foreach ( $course_ids as $course_id ) {
			$course_id = (int) $course_id;

			// Re-checked per course at send time: an enrolment may have ended, the user may now
			// instruct the course, or have opted out, while the catch-up was queued. The gather is
			// send_catchup_email()'s own: student-visible, not-yet-received prompts up to the due week.
			$prepared = $this->prepare_catchup( $course_id, $user_id );
			if ( isset( $prepared['reason'] ) ) {
				continue;
			}

			$prepared['timeline_id'] = $prepared['timeline']['id'];
			// The "Joining in week N" line names the student's CALENDAR week, like the
			// single-course welcome; current_week stays the due week and bounds the content.
			$prepared['student_week'] = $this->timeline_service->calculate_student_week( $prepared['timeline'], $user_id, current_time( 'mysql' ) );
			$course_sections[]        = $prepared;
		}

		if ( empty( $course_sections ) ) {
			return;
		}

		// Only one queued course actually has catch-up content: use the single-course
		// template rather than a "consolidated" email about one course. The caller has
		// already cleared the queued entries; the section just gathered is delivered and
		// recorded as send_catchup_email() would ('welcome' mode), without gathering it again.
		if ( 1 === count( $course_sections ) ) {
			$this->deliver_catchup( $user, $course_sections[0], 'welcome' );
			return;
		}

		$body = $this->email_service->render_branded_email(
			__( 'Your guidance catch-up', 'dantian-course-cadence' ),
			$this->build_consolidated_catchup_body( $course_sections, $user ),
			[
				'greeting_name' => PlaceholderHelper::resolve_greeting_name( $user ),
				'student_name'  => (string) $user->display_name,
				'course_name'   => CourseHelper::labels()['multiple_items'],
				'week_number'   => '',
			]
		);

		$courses_count = count( $course_sections );
		$subject       = CourseHelper::count_label( $courses_count, 'catchup_subject' );

		// B2: suppress_dispatch filter for consolidated catch-up email. When
		// suppressed, an external consumer owns delivery — that counts as sent.
		$sent  = true;
		$today = substr( current_time( 'mysql' ), 0, 10 );
		if ( ! $this->email_service->is_dispatch_suppressed(
			[
				'dispatch_type' => 'catchup',
				'student_id'    => $user_id,
				'course_id'     => 0,
				'week_start'    => $today,
				'week_end'      => $today,
				'audience'      => 'student',
			]
		) ) {
			$this->before_send();
			$sent = $this->email_service->send_html_email( $user->user_email, $subject, $body );
		}

		// Record delivery state per prompt (DB v6), gated on the real send result
		// (a failure must stay visible to the retry cron, never read as sent).
		foreach ( $course_sections as $section ) {
			foreach ( $section['prompts_by_week'] as $week => $week_prompts ) {
				if ( $sent ) {
					$this->email_tracking_service->record_sent_prompts(
						$section['course']->ID,
						$section['timeline_id'],
						$week,
						$user_id,
						$week_prompts,
						EmailTrackingRepository::KIND_CATCHUP
					);
				} else {
					$this->email_tracking_service->record_failed_prompts(
						$section['course']->ID,
						$section['timeline_id'],
						$week,
						$user_id,
						$week_prompts,
						EmailService::failure_reason( 'wp_mail returned false (consolidated catch-up)' ),
						EmailTrackingRepository::KIND_CATCHUP
					);
				}
			}
			if ( $sent ) {
				do_action( 'dantian_course_cadence_catchup_email_sent', $user_id, $section['course']->ID, $section['current_week'] );
			}
		}
	}

	/**
	 * Send a single student exactly the missing weeks chosen during a
	 * pending-catch-up review (FR-MODEL-002 / W2b).
	 *
	 * Unlike send_catchup_email() (a cumulative 1..current welcome for late
	 * joiners), this sends ONLY the supplied weeks — the gap-set the operator
	 * approved. Idempotent: any supplied week the student has already received
	 * is skipped and never re-sent, so an accidental double-submit is safe.
	 *
	 * @param int        $course_id Course ID.
	 * @param int        $user_id   Student user ID.
	 * @param array<int> $weeks     Week numbers to send (the student's approved missing weeks).
	 * @return array{sent:bool,reason:string,weeks_sent:array<int,int>} Result with the weeks actually delivered and the outcome reason (same vocabulary as send_catchup_email()).
	 */
	public function send_pending_weeks( int $course_id, int $user_id, array $weeks ): array {
		return $this->send_pending_weeks_batch( $course_id, [ $user_id => $weeks ] )[ $user_id ];
	}

	/**
	 * Send many students of one course exactly their approved missing weeks (PERF-08).
	 *
	 * The batch form of send_pending_weeks(), with the same per-student outcome: the
	 * course-level reads (provider, course, active timeline, prompt pool, instructor
	 * accounts, the course's instructors, enrolment dates, the users and their meta) are
	 * made once for the batch instead of once per student. Each student still gets the
	 * per-student checks at send time (enrolled now, opted out, prompts not yet received).
	 *
	 * @param int                         $course_id   Course ID.
	 * @param array<int,array<int,mixed>> $selection   user_id => week numbers to send, in send order.
	 * @param callable|null               $before_each Called with the user ID just before each real
	 *                                                 delivery attempt (send or suppress), never for a
	 *                                                 student who is not mailed. Pacing hooks in here.
	 * @param callable|null               $after_each  Called with the user ID and its outcome as soon as
	 *                                                 each student's outcome is final, in selection order.
	 *                                                 A queued send persists its progress here.
	 * @param int                         $only_prompt Send only this prompt of the selected weeks (Send now), without
	 *                                                 the due-week cap; 0 sends every prompt of those weeks the
	 *                                                 student lacks, up to the due week.
	 * @return array<int,array{sent:bool,reason:string,weeks_sent:array<int,int>}> user_id => outcome, in selection order.
	 */
	public function send_pending_weeks_batch( int $course_id, array $selection, ?callable $before_each = null, ?callable $after_each = null, int $only_prompt = 0 ): array {
		$pending = [];
		foreach ( $selection as $uid => $weeks ) {
			$pending[ (int) $uid ] = array_values( array_unique( array_filter( array_map( 'absint', (array) $weeks ) ) ) );
		}

		$batch   = $this->pending_batch_context( $course_id, array_keys( array_filter( $pending ) ), $only_prompt );
		$results = [];
		foreach ( $pending as $user_id => $weeks ) {
			if ( empty( $weeks ) ) {
				$result = $this->catchup_outcome( false, 'nothing_to_send' );
			} elseif ( null === $batch ) {
				$result = $this->catchup_outcome( false, 'ineligible' );
			} else {
				$result = $this->send_pending_weeks_to( $batch, $user_id, $weeks, $before_each );
			}
			$results[ $user_id ] = $result;
			if ( null !== $after_each ) {
				$after_each( $user_id, $result );
			}
		}

		return $results;
	}

	/**
	 * The course-level reads of a pending batch, made once: provider, course, active timeline,
	 * its student/both prompts, the users (and their meta, which holds the opt-out flags), the
	 * instructor accounts among them, the course's instructors and their enrolment dates.
	 *
	 * @param int   $course_id Course ID.
	 * @param int[] $user_ids  Students in the batch who have weeks to send.
	 * @param int   $only_prompt Keep only this prompt (Send now, which the due week does not cap); 0 keeps them all.
	 * @return array<string,mixed>|null The batch context, or null when the provider, course or
	 *                                  active timeline is missing (every student is ineligible).
	 */
	private function pending_batch_context( int $course_id, array $user_ids, int $only_prompt = 0 ): ?array {
		if ( empty( $user_ids ) ) {
			return null;
		}
		$provider = Providers\LmsProviderRegistry::active();
		if ( null === $provider ) {
			return null;
		}
		$course = CourseRef::resolve( $course_id );
		if ( null === $course ) {
			return null;
		}
		$timeline = $this->timeline_service->get_active_timeline( $course_id );
		if ( ! $timeline ) {
			return null;
		}

		cache_users( $user_ids );

		$student_prompts = [];
		foreach ( $this->prompt_service->get_all_prompts_for_timeline( $timeline['id'] ) as $prompt ) {
			if ( $only_prompt > 0 && (int) $prompt['id'] !== $only_prompt ) {
				continue;
			}
			$audience = $prompt['audience'] ?? '';
			if ( 'student' === $audience || 'both' === $audience ) {
				$student_prompts[] = $prompt;
			}
		}

		$rolling = TimelineService::is_rolling( $timeline );

		return [
			'course'           => $course,
			'timeline'         => $timeline,
			'catchup'          => new PendingCatchupService( $this->timeline_service, $this->prompt_service, $this->email_tracking_service ),
			'rolling'          => $rolling,
			'enrollment_dates' => $rolling ? $this->resolve_enrollment_dates( $provider, $course_id, $user_ids ) : [],
			'student_prompts'  => $student_prompts,
			// Send now's week is sent although its slot is to come, but only while it still counts as
			// gone out: a job can run late, after the class was given a break or re-dated.
			'past_due_cap'     => $only_prompt > 0 && [] !== $student_prompts
				&& $this->prompt_service->week_has_gone_out( (int) $timeline['id'], (int) $student_prompts[0]['week_number'] ),
			'subject'          => self::pending_subject( $course ),
			'eligibility'      => [
				'provider'            => $provider,
				'instructor_accounts' => array_fill_keys( array_map( 'intval', $provider->get_instructor_account_ids( $user_ids ) ), true ),
				'course_instructors'  => array_fill_keys( array_map( 'intval', $provider->get_course_instructors( $course_id ) ), true ),
			],
		];
	}

	/**
	 * One student's pending send, against the batch's course-level reads.
	 *
	 * @param array<string,mixed> $batch       pending_batch_context().
	 * @param int                 $user_id     Student user ID.
	 * @param int[]               $weeks       Approved week numbers (non-empty, unique).
	 * @param callable|null       $before_each Called with the user ID just before the delivery attempt.
	 * @return array{sent:bool,reason:string,weeks_sent:array<int,int>}
	 */
	private function send_pending_weeks_to( array $batch, int $user_id, array $weeks, ?callable $before_each ): array {
		$course    = $batch['course'];
		$course_id = (int) $course->ID;
		$timeline  = $batch['timeline'];

		if ( ! $this->is_catchup_eligible( $course_id, $user_id, $batch['eligibility'] ) ) {
			return $this->catchup_outcome( false, 'ineligible' );
		}

		// Per-type DUE week (rolling: from the enrolment date), the cap every catch-up surface
		// but Send now shares — caps the send window and feeds the intro line.
		$current_week = $batch['catchup']->student_due_week( $timeline, current_time( 'mysql' ), $batch['rolling'] ? ( $batch['enrollment_dates'][ $user_id ] ?? null ) : null );

		// Send now names one prompt in a week whose emails have already gone out, which a manual
		// dispatch can do before that week's slot. The admin asked for that week, so it is not capped.
		if ( $batch['past_due_cap'] ) {
			$current_week = max( $current_week, max( $weeks ) );
		}

		$selected = array_flip( $weeks );

		// The selected weeks' prompts (capped at the week above), then only the
		// prompts this student has NOT received (DB v6 per-prompt predicate — a week the
		// student partially received now sends exactly the missing prompts, not nothing).
		$candidates = [];
		foreach ( $batch['student_prompts'] as $prompt ) {
			$week = (int) $prompt['week_number'];
			if ( isset( $selected[ $week ] ) && $week <= $current_week ) {
				$candidates[] = $prompt;
			}
		}

		$prompts_by_week = [];
		foreach ( $this->email_tracking_service->filter_unreceived_prompts( $course_id, $user_id, $candidates ) as $prompt ) {
			$prompts_by_week[ (int) $prompt['week_number'] ][] = $prompt;
		}
		ksort( $prompts_by_week );

		if ( empty( $prompts_by_week ) ) {
			return $this->catchup_outcome( false, 'nothing_to_send' );
		}

		$user = get_user_by( 'ID', $user_id );
		if ( ! $user ) {
			return $this->catchup_outcome( false, 'ineligible' );
		}

		return $this->deliver_pending_weeks( $course, (int) $timeline['id'], $user, $current_week, $prompts_by_week, $batch['subject'], $before_each );
	}

	/**
	 * Subject of a catch-up sent to an existing student (pending catch-up, retried catch-up).
	 *
	 * @param CourseRef $course The course.
	 * @return string The subject.
	 */
	private static function pending_subject( CourseRef $course ): string {
		return sprintf(
			/* translators: %s: course title */
			__( 'New guidance for %s', 'dantian-course-cadence' ),
			$course->post_title
		);
	}

	/**
	 * The subject and branded body of a retried catch-up: one email for every week of a failed
	 * catch-up (R-08, RULINGS J2), not one weekly email per week.
	 *
	 * Rendered in the 'pending' mode, the existing-student framing: a retry arrives hours after
	 * the enrolment, so the welcome framing ("you're joining us in week N") is not reused. The
	 * caller (EmailRetryService::process_retries()) has already re-checked each week's content
	 * and the recipient, sends the email and records the outcome on the failed rows.
	 *
	 * @param object                      $user            The student (a WP_User or the retry's minimal user row).
	 * @param CourseRef                   $course          The course.
	 * @param array<int,array<int,array>> $prompts_by_week The still-applicable prompts, grouped by week.
	 * @return array{subject:string,body:string}
	 */
	public function render_retry_catchup( object $user, CourseRef $course, array $prompts_by_week ): array {
		ksort( $prompts_by_week );
		$last_week = (int) array_key_last( $prompts_by_week );
		$context   = $this->student_context( $user, $course, $last_week );

		return [
			'subject' => self::pending_subject( $course ),
			'body'    => $this->email_service->render_branded_email(
				$this->catchup_heading( $course, 'pending' ),
				$this->build_catchup_email_body( $prompts_by_week, $context, $course, $last_week, 'pending' ),
				$context
			),
		];
	}

	/**
	 * Mail one student their missing prompts and record the outcome (the tail of a pending send).
	 *
	 * @param CourseRef                   $course          The course.
	 * @param int                         $timeline_id     The active timeline's ID.
	 * @param \WP_User                    $user            The student.
	 * @param int                         $current_week    The student's due week.
	 * @param array<int,array<int,array>> $prompts_by_week Missing prompts grouped by week, ascending.
	 * @param string                      $subject         Email subject.
	 * @param callable|null               $before_each     Called with the user ID before the attempt.
	 * @return array{sent:bool,reason:string,weeks_sent:array<int,int>}
	 */
	private function deliver_pending_weeks( CourseRef $course, int $timeline_id, \WP_User $user, int $current_week, array $prompts_by_week, string $subject, ?callable $before_each ): array {
		$course_id = (int) $course->ID;
		$user_id   = (int) $user->ID;
		$result    = $this->catchup_outcome( false, 'mail_failed' );
		$context   = $this->student_context( $user, $course, $current_week );

		$body = $this->email_service->render_branded_email(
			$this->catchup_heading( $course, 'pending' ),
			$this->build_catchup_email_body( $prompts_by_week, $context, $course, $current_week, 'pending' ),
			$context
		);

		if ( null !== $before_each ) {
			$before_each( $user_id );
		}

		// B2: suppress_dispatch filter — an external consumer (e.g. TH digest) may
		// claim delivery. When suppressed we skip wp_mail but still record the send,
		// because the external consumer now owns delivery (matches send_catchup_email).
		$sent       = true;
		$suppressed = false;
		$today      = substr( current_time( 'mysql' ), 0, 10 );
		if ( $this->email_service->is_dispatch_suppressed(
			[
				'dispatch_type' => 'pending_catchup',
				'student_id'    => $user_id,
				'course_id'     => $course_id,
				'week_start'    => $today,
				'week_end'      => $today,
				'audience'      => 'student',
			]
		) ) {
			$suppressed = true;
		} else {
			$sent = $this->email_service->send_html_email( $user->user_email, $subject, $body );
		}

		// Gate recording on the real send result: a failed row stays visible to the
		// retry cron, and the REST caller sees sent=false instead of a false green.
		// One row per prompt (DB v6 content identity).
		foreach ( $prompts_by_week as $week => $week_prompts ) {
			if ( $sent ) {
				$this->email_tracking_service->record_sent_prompts( $course_id, $timeline_id, $week, $user_id, $week_prompts, EmailTrackingRepository::KIND_CATCHUP );
				$result['weeks_sent'][] = $week;
			} else {
				$this->email_tracking_service->record_failed_prompts( $course_id, $timeline_id, $week, $user_id, $week_prompts, EmailService::failure_reason( 'wp_mail returned false (pending catch-up)' ), EmailTrackingRepository::KIND_CATCHUP );
			}
		}
		$result['sent']   = $sent;
		$result['reason'] = $sent ? ( $suppressed ? 'suppressed' : 'sent' ) : 'mail_failed';

		if ( $sent ) {
			do_action( 'dantian_course_cadence_pending_catchup_sent', $user_id, $course_id, $result['weeks_sent'] );
		}

		return $result;
	}

	/**
	 * Enrolment dates for many users in one call where the provider can batch them
	 * (a get_enrollment_dates() method; settled #9: never by widening the interface), else
	 * one read per user — the EmailService::resolve_enrollment_dates() pattern.
	 *
	 * @param Contracts\LmsProviderInterface $provider  Active provider.
	 * @param int                            $course_id Course reference.
	 * @param int[]                          $user_ids  User IDs.
	 * @return array<int,string|null> user_id => MySQL DATETIME (absent or null when unknown).
	 */
	private function resolve_enrollment_dates( Contracts\LmsProviderInterface $provider, int $course_id, array $user_ids ): array {
		if ( method_exists( $provider, 'get_enrollment_dates' ) ) {
			return $provider->get_enrollment_dates( $course_id, $user_ids );
		}
		$map = [];
		foreach ( $user_ids as $uid ) {
			$map[ (int) $uid ] = $provider->get_enrollment_date( (int) $uid, $course_id );
		}
		return $map;
	}

	/**
	 * Build the email body for catch-up emails.
	 *
	 * @param array     $prompts_by_week Prompts grouped by week number.
	 * @param array     $context         Placeholder context.
	 * @param CourseRef $course          The course reference (provider-agnostic).
	 * @param int       $current_week    The due week (last dispatched) — bounds the content, not the wording.
	 * @param string    $mode            'welcome' (new enrolment), 'first_week' (new enrolment on a rolling timeline) or
	 *                                   'pending' (existing student, guidance not yet received).
	 * @param int       $student_week    The student's calendar week, named in the welcome sentence; 0 falls back to the due week.
	 * @return string The email body HTML.
	 */
	private function build_catchup_email_body( array $prompts_by_week, array $context, CourseRef $course, int $current_week, string $mode = 'welcome', int $student_week = 0 ): string {
		$sections = [];
		$pending  = 'pending' === $mode;

		if ( $pending ) {
			$opening = sprintf(
				/* translators: %s: course title */
				esc_html__( 'Here is the guidance for %s that you haven\'t received yet:', 'dantian-course-cadence' ),
				esc_html( $course->post_title )
			);
		} elseif ( 'first_week' === $mode ) {
			$opening = sprintf(
				/* translators: %s: course title */
				esc_html__( 'Welcome to %s! Here is your guidance for week 1:', 'dantian-course-cadence' ),
				esc_html( $course->post_title )
			);
		} else {
			$opening = sprintf(
				/* translators: 1: course title, 2: the student's current calendar week number */
				esc_html__( 'Welcome to %1$s! You\'re joining us in week %2$d. Here\'s what you\'ve missed:', 'dantian-course-cadence' ),
				esc_html( $course->post_title ),
				$student_week > 0 ? $student_week : $current_week
			);
		}
		$sections[] = sprintf( '<p>%s</p>', $opening );

		ksort( $prompts_by_week );

		foreach ( $prompts_by_week as $week => $prompts ) {
			$sections[] = sprintf(
				'<h2>%s</h2>',
				sprintf(
					/* translators: %d: week number */
					esc_html__( 'Week %d', 'dantian-course-cadence' ),
					$week
				)
			);

			foreach ( $prompts as $prompt ) {
				if ( 'student' !== $prompt['audience'] && 'both' !== $prompt['audience'] ) {
					continue;
				}

				$week_context  = array_merge( $context, [ 'week_number' => (string) $week ] );
				$rendered_body = $this->prompt_service->render_prompt_body( $prompt, $week_context, 4 );

				$sections[] = EmailSectionRenderer::callout_block(
					$this->prompt_service->render_prompt_subject( $prompt, $week_context ),
					$rendered_body,
					'h3'
				);
			}
		}

		// R3-06: the first email a student gets links to their guidance, like every weekly email does.
		$deep_link = GuidanceLink::for_course_week( (int) $course->ID, self::last_listed_week( $prompts_by_week, $current_week ) );
		if ( '' !== $deep_link ) {
			$sections[] = EmailSectionRenderer::view_online_link( $deep_link );
		}

		// The weekly-emails closing belongs to a welcome only — an existing student already receives them.
		if ( ! $pending ) {
			$sections[] = sprintf(
				'<p>%s</p>',
				esc_html__( 'From now on, you\'ll receive weekly guidance emails to keep you on track.', 'dantian-course-cadence' )
			);
		}

		return apply_filters( 'dantian_course_cadence_catchup_email_body', implode( "\n", $sections ), $course, $current_week, $prompts_by_week, $mode );
	}

	/**
	 * The latest week a catch-up email lists student guidance for, so its "View online" link opens
	 * on that guidance and not on a later week that has none (R-08).
	 *
	 * @param array<int, array<int, array<string, mixed>>> $prompts_by_week Prompts grouped by week number.
	 * @param int                                          $fallback        Week to use when nothing is listed.
	 * @return int Week number.
	 */
	private static function last_listed_week( array $prompts_by_week, int $fallback ): int {
		$listed = array_keys(
			array_filter(
				$prompts_by_week,
				static fn( array $prompts ): bool => [] !== array_intersect( [ 'student', 'both' ], array_column( $prompts, 'audience' ) )
			)
		);

		return [] === $listed ? $fallback : (int) max( $listed );
	}

	/**
	 * Build a consolidated catch-up email body for multiple courses.
	 *
	 * @param array  $course_sections Array of course data with prompts_by_week.
	 * @param object $user            The user object.
	 * @return string The email body HTML.
	 */
	private function build_consolidated_catchup_body( array $course_sections, object $user ): string {
		$sections = [];

		$sections[] = sprintf(
			'<p>%s</p>',
			sprintf(
				/* translators: %s: user display name */
				esc_html__( 'Welcome, %s.', 'dantian-course-cadence' ),
				esc_html( $user->display_name )
			) . ' ' . esc_html( CourseHelper::count_label( count( $course_sections ), 'catchup_enrolled' ) )
		);

		foreach ( $course_sections as $cs ) {
			$course          = $cs['course'];
			$current_week    = $cs['current_week'];
			$student_week    = (int) ( $cs['student_week'] ?? 0 );
			$prompts_by_week = $cs['prompts_by_week'];

			$sections[] = sprintf(
				'<hr style="border:0;border-top:2px solid #0073aa;margin:30px 0;" /><h2 style="margin:0 0 12px;">%s</h2><p style="color:#5B616F;margin:0 0 16px;">%s</p>',
				esc_html( $course->post_title ),
				sprintf(
					/* translators: %d: week number */
					esc_html__( 'Joining in week %d', 'dantian-course-cadence' ),
					$student_week > 0 ? $student_week : $current_week
				)
			);

			$context = $this->student_context( $user, $course, $current_week );

			ksort( $prompts_by_week );

			foreach ( $prompts_by_week as $week => $prompts ) {
				$sections[] = sprintf(
					'<h3>%s</h3>',
					sprintf(
						/* translators: %d: week number */
						esc_html__( 'Week %d', 'dantian-course-cadence' ),
						$week
					)
				);

				foreach ( $prompts as $prompt ) {
					if ( 'student' !== $prompt['audience'] && 'both' !== $prompt['audience'] ) {
						continue;
					}

					$week_context  = array_merge( $context, [ 'week_number' => (string) $week ] );
					$rendered_body = $this->prompt_service->render_prompt_body( $prompt, $week_context, 5 );

					$sections[] = EmailSectionRenderer::callout_block(
						$this->prompt_service->render_prompt_subject( $prompt, $week_context ),
						$rendered_body,
						'h4'
					);
				}
			}

			// R3-06: each course links to its own guidance (TL-1: the link names its course).
			$deep_link = GuidanceLink::for_course_week( (int) $course->ID, self::last_listed_week( $prompts_by_week, (int) $current_week ) );
			if ( '' !== $deep_link ) {
				$sections[] = EmailSectionRenderer::view_online_link( $deep_link );
			}
		}

		$sections[] = sprintf(
			'<p>%s</p>',
			esc_html__( 'From now on, you\'ll receive weekly guidance emails to keep you on track.', 'dantian-course-cadence' )
		);

		return apply_filters( 'dantian_course_cadence_catchup_email_body_consolidated', implode( "\n", $sections ), $course_sections, $user );
	}
}
