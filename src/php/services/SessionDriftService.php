<?php
/**
 * Session drift check (1.1.0, S2: D-24, D-25, D-27, D-28, D-05′, D-02′, D-22).
 *
 * A linked prompt never moves on its own (D-23). This check compares each linked prompt with its
 * Training Hub session and FLAGS it when they disagree:
 *
 * - `moved`: the session's date now falls in another week of the timeline than the prompt's
 *   (the session moved, or a break / start / inserted week shifted the weeks).
 * - `outside`: the session's date falls outside the timeline's weeks.
 * - `gone`: the session is cancelled, deleted or replaced — on two consecutive checks, so one
 *   odd answer cannot raise it (D-05′). The prompt keeps sending in its week (D-27).
 * - `kept`: the admin chose to keep the prompt's week for the session's current date (D-25). A
 *   later change of the session's date is checked again.
 *
 * An answer Training Hub cannot give (null, malformed) changes nothing. Sessions are read by id
 * through `dthub_session_lookup` (Training Hub 3.2.0); an older Training Hub is read through the
 * v1 date-range contract, where an absent session counts as not found (D-22).
 *
 * Runs on Training Hub's `dthub_session_changed` signal, in the daily pass and before each weekly
 * dispatch (D-02′), and after a prompt is moved by hand (D-28). Per-prompt progress (a pending
 * "not found" strike, the date and week a flag reports) is kept in one non-autoloaded option.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

defined( 'ABSPATH' ) || exit;

require_once DHCC_PLUGIN_DIR . '/src/php/repositories/PromptRepository.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/SessionAllocation.php';

/**
 * Compares linked prompts with their sessions and flags the ones that drifted.
 */
final class SessionDriftService {

	/**
	 * Option holding each checked prompt's progress: prompt id => { strikes, date, week, replaced_by }.
	 */
	public const OPTION = 'dhcc_session_link_checks';

	/**
	 * Training Hub's lookup-by-id filter (its D0050).
	 */
	public const LOOKUP_FILTER = 'dthub_session_lookup';

	/**
	 * Lookup answer version this plugin understands.
	 */
	public const LOOKUP_VERSION = 1;

	/**
	 * Most ids one lookup may ask for (Training Hub's limit).
	 */
	public const LOOKUP_MAX = 200;

	/**
	 * Consecutive "not found / cancelled" answers before a session counts as gone (D-05′).
	 */
	public const STRIKES_FOR_GONE = 2;

	/**
	 * The states that need the admin (Overview panel, digest).
	 */
	public const FLAGGED = [ 'moved', 'gone', 'outside' ];

	/**
	 * Timeline service.
	 *
	 * @var TimelineService
	 */
	private TimelineService $timelines;

	/**
	 * Prompt service.
	 *
	 * @var PromptService
	 */
	private PromptService $prompts;

	/**
	 * Prompt repository.
	 *
	 * @var PromptRepository
	 */
	private PromptRepository $repository;

	/**
	 * Constructor.
	 *
	 * @param TimelineService|null $timelines Timeline service.
	 * @param PromptService|null   $prompts   Prompt service.
	 */
	public function __construct( ?TimelineService $timelines = null, ?PromptService $prompts = null ) {
		$this->timelines  = $timelines ?? new TimelineService();
		$this->prompts    = $prompts ?? new PromptService();
		$this->repository = new PromptRepository();
	}

	/**
	 * Listen for Training Hub's change signal.
	 */
	public static function register(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Training Hub's own action (its D0050); Cadence listens, never fires it.
		add_action( 'dthub_session_changed', [ self::class, 'on_session_changed' ], 10, 1 );
	}

	/**
	 * Training Hub changed a session: re-check the prompts linked to it now. It fires from
	 * Training Hub's `shutdown`, so nothing here may break that request.
	 *
	 * @param mixed $session_id The changed session's id.
	 */
	public static function on_session_changed( $session_id ): void {
		$id = is_numeric( $session_id ) ? (int) $session_id : 0;
		if ( $id <= 0 ) {
			return;
		}
		try {
			( new self() )->check_sessions( [ $id ] );
		} catch ( \Throwable $e ) {
			// The daily pass is the safety net (D-02′); a failed signal check loses nothing.
			unset( $e );
		}
	}

	/**
	 * Whether Training Hub can answer at all (either contract is registered).
	 */
	public static function is_available(): bool {
		return false !== has_filter( self::LOOKUP_FILTER ) || SessionAllocation::is_available();
	}

	/**
	 * Check every linked prompt on a fixed timeline that has not ended.
	 *
	 * @return array{checked:int, changed:int} What the pass did.
	 */
	public function check_all(): array {
		if ( ! self::is_available() ) {
			return [
				'checked' => 0,
				'changed' => 0,
			];
		}
		$this->forget_unlinked();
		return $this->check( $this->repository->get_linked_prompts() );
	}

	/**
	 * Check the prompts linked to the given sessions.
	 *
	 * @param int[] $session_ids Session ids.
	 * @return array{checked:int, changed:int}
	 */
	public function check_sessions( array $session_ids ): array {
		if ( ! self::is_available() ) {
			return [
				'checked' => 0,
				'changed' => 0,
			];
		}
		return $this->check( $this->repository->get_linked_prompts( $session_ids ) );
	}

	/**
	 * Re-check one prompt after an admin moved it by hand (D-28). A move to a week other than the
	 * session's is the admin's choice, so it is kept rather than flagged; a move to the session's
	 * week clears the flag.
	 *
	 * @param int $prompt_id Prompt ID.
	 */
	public function after_manual_move( int $prompt_id ): void {
		if ( ! self::is_available() ) {
			return;
		}
		$rows = $this->linked_rows( $prompt_id );
		if ( [] !== $rows ) {
			// Only someone who may resolve a flag (D-17) makes "kept" by moving; any other mover's
			// move is checked like any change, so a flag stays for the administrator.
			$this->check( $rows, current_user_can( SessionLinkService::CAP ) );
		}
	}

	/**
	 * The prompt's row when it is linked, as a one-row list (empty otherwise).
	 *
	 * @param int $prompt_id Prompt ID.
	 * @return array
	 */
	private function linked_rows( int $prompt_id ): array {
		return array_values(
			array_filter(
				$this->repository->get_prompts_by_ids( [ $prompt_id ] ),
				static fn( array $row ): bool => (int) ( $row['session_id'] ?? 0 ) > 0
			)
		);
	}

	/**
	 * Keep a flagged prompt's week (D-25): store the session's current date with state `kept`, so
	 * the flag clears until the session changes again. Only a `moved` or `outside` flag can be kept;
	 * a gone session has nothing to keep.
	 *
	 * @param int $prompt_id Prompt ID.
	 * @return true|string True, or prompt_not_found | not_linked | not_keepable |
	 *                     session_unconfirmed | keep_failed.
	 */
	public function keep( int $prompt_id ) {
		$prompt = $this->prompts->get_prompt_by_id( $prompt_id );
		if ( ! $prompt ) {
			return 'prompt_not_found';
		}
		if ( (int) ( $prompt['session_id'] ?? 0 ) <= 0 ) {
			return 'not_linked';
		}
		$check = self::checks()[ $prompt_id ] ?? null;
		// A strike means the last reading did not see the session live: its date is an old one, and
		// keeping would drop the count towards `gone` (D-05′). Only a clean reading can be kept.
		if ( ! in_array( (string) $prompt['session_state'], [ 'moved', 'outside' ], true ) || empty( $check['date'] ) ) {
			return 'not_keepable';
		}
		if ( 0 !== (int) ( $check['strikes'] ?? 0 ) ) {
			return 'session_unconfirmed';
		}
		$written = $this->prompts->update_prompt(
			$prompt_id,
			[
				'timeline_id'   => (int) $prompt['timeline_id'],
				'session_date'  => (string) $check['date'],
				'session_state' => 'kept',
			],
			'dhcc_prompt_session_kept',
			[
				'week_number'  => (int) $prompt['week_number'],
				'session_id'   => (int) $prompt['session_id'],
				'session_date' => (string) $check['date'],
				'session_week' => (int) ( $check['week'] ?? 0 ),
				'from_state'   => (string) $prompt['session_state'],
			]
		);
		if ( ! $written ) {
			return 'keep_failed';
		}
		self::forget( $prompt_id );
		return true;
	}

	/**
	 * Move a `moved` prompt to the week its session now falls in (D-25), through the sanctioned
	 * move (week locks, concurrency, audit). The move re-reads the session, so the flag clears.
	 *
	 * @param int           $prompt_id  Prompt ID.
	 * @param callable|null $weeks_open Optional lock check, fn( array $timeline, int $to_week ): bool.
	 * @param bool          $resend     Send it again in the later week to those who already had it
	 *                                  (D-26, D-31; the caller checks it is an administrator).
	 * @return array|string move_prompt()'s result, or prompt_not_found | not_linked |
	 *                      not_followable | session_unconfirmed | session_lookup_unavailable | week_locked |
	 *                      a move_prompt() refusal code.
	 */
	public function follow( int $prompt_id, ?callable $weeks_open = null, bool $resend = false ) {
		$prompt = $this->prompts->get_prompt_by_id( $prompt_id );
		if ( ! $prompt ) {
			return 'prompt_not_found';
		}
		if ( (int) ( $prompt['session_id'] ?? 0 ) <= 0 ) {
			return 'not_linked';
		}
		if ( 'moved' !== (string) $prompt['session_state'] ) {
			return 'not_followable';
		}
		// Read the session again first: if it moved since the last check, follow it where it is now.
		// No answer means nothing was read, so nothing moves on an old reading (D-05′).
		try {
			$read = $this->check( $this->linked_rows( $prompt_id ) );
		} catch ( \Throwable $e ) {
			unset( $e );
			$read = [ 'checked' => 0 ];
		}
		if ( $read['checked'] < 1 ) {
			return 'session_lookup_unavailable';
		}
		$prompt = $this->prompts->get_prompt_by_id( $prompt_id );
		$check  = self::checks()[ $prompt_id ] ?? [];
		$to     = (int) ( $check['week'] ?? 0 );
		// Only a reading that just saw the session live, of its type, in another week leaves the
		// prompt `moved` with no strike: a cancelled, missing or retyped session keeps the old week
		// in the check, so a strike means there is nothing to follow.
		if ( $prompt && 'moved' === (string) $prompt['session_state'] && 0 !== (int) ( $check['strikes'] ?? 0 ) ) {
			return 'session_unconfirmed';
		}
		if ( ! $prompt || 'moved' !== (string) $prompt['session_state'] || ! isset( $check['strikes'] ) || $to < 1 ) {
			return 'not_followable';
		}
		$timeline = $this->timelines->get_timeline_by_id( (int) $prompt['timeline_id'] );
		if ( ! $timeline ) {
			return 'prompt_not_found';
		}
		if ( null !== $weeks_open && ! $weeks_open( $timeline, $to ) ) {
			return 'week_locked';
		}
		// D-26/D-31: $resend is the administrator's choice to send it again in the session's later
		// week; move_prompt() refuses it under the same rules as any move (resend_refusal()).
		$moved = $this->prompts->move_prompt( $prompt_id, $to, (int) $prompt['week_number'], $resend );
		return is_array( $moved ) ? $moved : (string) $moved;
	}

	/**
	 * The flagged prompts, for the Overview panel and the digest, by course then week.
	 *
	 * @return list<array{prompt_id:int, subject:string, week:int, state:string, timeline_id:int, course_id:int, course_name:string, session_type:string, session_date:string, seen_date:string, seen_week:int, unconfirmed:bool, replacement:?array}>
	 */
	public function flags(): array {
		$checks = self::checks();
		$out    = [];
		$cache  = [];
		foreach ( $this->repository->get_linked_prompts() as $row ) {
			$state = (string) $row['session_state'];
			if ( ! in_array( $state, self::FLAGGED, true ) ) {
				continue;
			}
			$timeline_id = (int) $row['timeline_id'];
			if ( ! array_key_exists( $timeline_id, $cache ) ) {
				$timeline = $this->timelines->get_timeline_by_id( $timeline_id );
				// An ended timeline sends nothing more and is not checked, so its flags would never clear.
				if ( $timeline && TimelineService::has_ended( $timeline, current_time( 'mysql' ) ) ) {
					$timeline = null;
				}
				$course                = $timeline ? CourseRef::resolve( (int) $timeline['course_id'] ) : null;
				$cache[ $timeline_id ] = $timeline && $course ? [ (int) $timeline['course_id'], (string) $course->post_title ] : null;
			}
			if ( null === $cache[ $timeline_id ] ) {
				continue;
			}
			$check = $checks[ (int) $row['id'] ] ?? [];
			$out[] = [
				'prompt_id'    => (int) $row['id'],
				'subject'      => (string) $row['subject'],
				'week'         => (int) $row['week_number'],
				'state'        => $state,
				'timeline_id'  => $timeline_id,
				'course_id'    => $cache[ $timeline_id ][0],
				'course_name'  => $cache[ $timeline_id ][1],
				'session_type' => (string) $row['session_type'],
				'session_date' => (string) $row['session_date'],
				'seen_date'    => (string) ( $check['date'] ?? '' ),
				'seen_week'    => (int) ( $check['week'] ?? 0 ),
				// The last check did not see the session live: the reading above is an old one, and
				// Keep and Move are refused until a check settles it (keep(), follow()).
				'unconfirmed'  => 'gone' !== $state && (int) ( $check['strikes'] ?? 0 ) > 0,
				'replacement'  => isset( $check['replacement'] ) && is_array( $check['replacement'] ) ? $check['replacement'] : null,
			];
		}
		return $out;
	}

	/**
	 * Check a set of linked prompt rows, writing each state change.
	 *
	 * @param array $rows        Prompt rows (get_linked_prompts() shape).
	 * @param bool  $manual_move The rows were just moved by hand (D-28).
	 * @return array{checked:int, changed:int}
	 */
	private function check( array $rows, bool $manual_move = false ): array {
		$stats       = [
			'checked' => 0,
			'changed' => 0,
		];
		$by_timeline = [];
		foreach ( $rows as $row ) {
			$by_timeline[ (int) $row['timeline_id'] ][] = $row;
		}
		$today = current_time( 'mysql' );
		foreach ( $by_timeline as $timeline_id => $group ) {
			$timeline = $this->timelines->get_timeline_by_id( $timeline_id );
			if ( ! $timeline || TimelineService::is_rolling( $timeline ) || TimelineService::has_ended( $timeline, $today ) ) {
				continue;
			}
			$answers = $this->observe( $timeline, array_map( static fn( array $r ): int => (int) $r['session_id'], $group ) );
			if ( null === $answers ) {
				continue; // No trustworthy answer: no change (D-05′).
			}
			foreach ( $group as $row ) {
				++$stats['checked'];
				if ( $this->apply( $row, $timeline, $answers[ (int) $row['session_id'] ] ?? [ 'status' => 'not_found' ], $answers, $manual_move ) ) {
					++$stats['changed'];
				}
			}
		}
		return $stats;
	}

	/**
	 * Decide one prompt's state from its session's answer, and write it if it changed.
	 *
	 * @param array $row         Prompt row.
	 * @param array $timeline    Its timeline.
	 * @param array $answer      The session's observation: status, and type/date when live.
	 * @param array $answers     Every observation of this timeline (to read a replacement).
	 * @param bool  $manual_move The prompt was just moved by hand.
	 * @return bool Whether the stored state changed.
	 */
	private function apply( array $row, array $timeline, array $answer, array $answers, bool $manual_move ): bool {
		$prompt_id = (int) $row['id'];
		$state     = (string) ( $row['session_state'] ?? 'linked' );
		$state     = '' === $state ? 'linked' : $state;
		$stored    = (string) ( $row['session_date'] ?? '' );
		$checks    = self::checks();
		$check     = $checks[ $prompt_id ] ?? [];

		$live = 'live' === $answer['status'] && (string) $answer['type'] === (string) $row['session_type'];
		if ( ! $live ) {
			// Cancelled, deleted, replaced, never there, or a reused id of another type (D-04′).
			$check['strikes'] = (int) ( $check['strikes'] ?? 0 ) + 1;
			$replacement      = null;
			$replaced_by      = (int) ( $answer['replaced_by'] ?? 0 );
			if ( $replaced_by > 0 && 'live' === ( $answers[ $replaced_by ]['status'] ?? '' ) ) {
				$replacement = [
					'session_id' => $replaced_by,
					'date'       => (string) $answers[ $replaced_by ]['date'],
					'week'       => $this->week_of( $timeline, (string) $answers[ $replaced_by ]['date'] ),
				];
			}
			$check['replacement'] = $replacement;
			self::save_check( $prompt_id, $check );
			if ( 'gone' === $state || $check['strikes'] < self::STRIKES_FOR_GONE ) {
				return false;
			}
			return $this->write( $row, 'gone', $stored, $answer );
		}

		$date = (string) $answer['date'];
		$week = $this->week_of( $timeline, $date );
		if ( $manual_move ) {
			$next = ( $week === (int) $row['week_number'] ) ? 'linked' : 'kept';
		} elseif ( 'kept' === $state && $date === $stored ) {
			$next = 'kept';
		} elseif ( $week < 1 ) {
			$next = 'outside';
		} elseif ( $week !== (int) $row['week_number'] ) {
			$next = 'moved';
		} else {
			$next = 'linked';
		}

		if ( in_array( $next, [ 'moved', 'outside' ], true ) ) {
			self::save_check(
				$prompt_id,
				[
					'strikes'     => 0,
					'date'        => $date,
					'week'        => $week,
					'replacement' => null,
				]
			);
			$new_date = $stored;
		} else {
			self::forget( $prompt_id );
			$new_date = $date; // Linked or kept: the stored date follows the session.
		}

		if ( $next === $state && ( $new_date === $stored || 'moved' === $next || 'outside' === $next ) ) {
			return false;
		}
		return $this->write( $row, $next, $new_date, $answer + [ 'week' => $week ] );
	}

	/**
	 * Store a prompt's new link state and audit it. The link stays; the prompt never moves here.
	 *
	 * @param array  $row    Prompt row.
	 * @param string $state  New state.
	 * @param string $date   Session date to store.
	 * @param array  $answer What the check saw.
	 */
	private function write( array $row, string $state, string $date, array $answer ): bool {
		$from = (string) ( $row['session_state'] ?? '' );
		if ( $from === $state ) {
			$action = 'dhcc_prompt_session_rechecked';
		} elseif ( in_array( $state, self::FLAGGED, true ) ) {
			$action = 'dhcc_prompt_session_flagged';
		} else {
			$action = 'dhcc_prompt_session_cleared';
		}
		$data = [
			'timeline_id'   => (int) $row['timeline_id'],
			'session_state' => $state,
		];
		if ( '' !== $date ) {
			$data['session_date'] = $date;
		}
		$meta = [
			'week_number' => (int) $row['week_number'],
			'session_id'  => (int) $row['session_id'],
			'from_state'  => '' === $from ? 'linked' : $from,
			'state'       => $state,
		];
		if ( isset( $answer['date'] ) ) {
			$meta['session_date'] = (string) $answer['date'];
		}
		if ( isset( $answer['week'] ) ) {
			$meta['session_week'] = (int) $answer['week'];
		}
		return $this->prompts->update_prompt( (int) $row['id'], $data, $action, $meta );
	}

	/**
	 * The week a site-local date falls in, or 0 when outside the timeline's weeks.
	 *
	 * @param array  $timeline Timeline row.
	 * @param string $date     Y-m-d.
	 */
	private function week_of( array $timeline, string $date ): int {
		$week  = $this->timelines->calculate_week_number( $timeline, $date . ' 00:00:00' );
		$total = TimelineService::get_total_weeks( $timeline );
		return ( $week >= 1 && $week <= $total ) ? $week : 0;
	}

	/**
	 * What Training Hub says about these sessions of a timeline's course, replacements included.
	 *
	 * @param array $timeline    Timeline row.
	 * @param int[] $session_ids Session ids.
	 * @return array<int, array{status:string, type?:string, date?:string, replaced_by?:?int}>|null
	 *         Null when there is no trustworthy answer.
	 */
	private function observe( array $timeline, array $session_ids ): ?array {
		$provider = Providers\LmsProviderRegistry::active();
		if ( null === $provider ) {
			return null;
		}
		$provider_id = (string) $provider->get_id();
		$course_ref  = (int) $timeline['course_id'];
		if ( false !== has_filter( self::LOOKUP_FILTER ) ) {
			$answers = self::lookup( $provider_id, $course_ref, $session_ids );
			if ( null === $answers ) {
				return null;
			}
			$replacements = [];
			foreach ( $answers as $answer ) {
				$replaced_by = (int) ( $answer['replaced_by'] ?? 0 );
				if ( $replaced_by > 0 && ! isset( $answers[ $replaced_by ] ) ) {
					$replacements[] = $replaced_by;
				}
			}
			if ( [] !== $replacements ) {
				// A replacement that cannot be read is simply not offered.
				$answers += self::lookup( $provider_id, $course_ref, $replacements ) ?? [];
			}
			return $answers;
		}
		return $this->observe_by_range( $timeline, $session_ids );
	}

	/**
	 * An older Training Hub (v1 contract only): read the timeline's whole span and look for each
	 * id; an id that is not there counts as not found (D-22).
	 *
	 * @param array $timeline    Timeline row.
	 * @param int[] $session_ids Session ids.
	 * @return array<int, array{status:string, type?:string, date?:string}>|null
	 */
	private function observe_by_range( array $timeline, array $session_ids ): ?array {
		$sessions = ( new SessionLinkService( $this->timelines, $this->prompts ) )->sessions_for_timeline( $timeline );
		if ( null === $sessions ) {
			return null;
		}
		$found = [];
		foreach ( $sessions as $session ) {
			$found[ $session['session_id'] ] = [
				'status' => 'live',
				'type'   => $session['type'],
				'date'   => $session['date_local'],
			];
		}
		$out = [];
		foreach ( $session_ids as $id ) {
			$out[ $id ] = $found[ $id ] ?? [ 'status' => 'not_found' ];
		}
		return $out;
	}

	/**
	 * Ask Training Hub's lookup about up to LOOKUP_MAX ids at a time and validate the answer.
	 *
	 * Strict: one entry that does not conform voids the whole answer, since a misread would raise
	 * a flag the admin then acts on.
	 *
	 * @param string $provider_id Cadence's LMS provider id.
	 * @param int    $course_ref  That provider's course reference.
	 * @param int[]  $session_ids Session ids.
	 * @return array<int, array{status:string, type?:string, date?:string, replaced_by:?int}>|null
	 */
	public static function lookup( string $provider_id, int $course_ref, array $session_ids ): ?array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $session_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( '' === $provider_id || $course_ref <= 0 || [] === $ids ) {
			return null;
		}
		$out = [];
		foreach ( array_chunk( $ids, self::LOOKUP_MAX ) as $chunk ) {
			$query = [
				'provider'    => $provider_id,
				'course_ref'  => $course_ref,
				'session_ids' => $chunk,
			];
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Training Hub's own filter (its D0050); Cadence consumes it, never registers it.
			$answer = apply_filters( 'dthub_session_lookup', null, $query );
			if ( ! is_array( $answer ) || self::LOOKUP_VERSION !== ( $answer['version'] ?? null ) || ! isset( $answer['sessions'] ) || ! is_array( $answer['sessions'] ) ) {
				return null;
			}
			foreach ( $chunk as $id ) {
				$entry = self::validate_entry( $answer['sessions'][ $id ] ?? null );
				if ( null === $entry ) {
					return null;
				}
				$out[ $id ] = $entry;
			}
		}
		return $out;
	}

	/**
	 * One lookup entry against the v1 lookup shape; null when it does not conform.
	 *
	 * @param mixed $entry Raw entry.
	 * @return array{status:string, type?:string, date?:string, replaced_by:?int}|null
	 */
	private static function validate_entry( $entry ): ?array {
		if ( ! is_array( $entry ) || ! isset( $entry['status'] ) || ! is_string( $entry['status'] ) ) {
			return null;
		}
		$replaced_by = $entry['replaced_by'] ?? null;
		if ( null !== $replaced_by && ( ! is_int( $replaced_by ) || $replaced_by <= 0 ) ) {
			return null;
		}
		switch ( $entry['status'] ) {
			case 'not_found':
			case 'deleted':
				return [
					'status'      => 'not_found',
					'replaced_by' => $replaced_by,
				];
			case 'live':
			case 'cancelled':
				$type = $entry['type'] ?? null;
				$date = $entry['date_local'] ?? null;
				if ( ! is_string( $type ) || ! in_array( $type, SessionAllocation::SESSION_TYPES, true ) || ! is_string( $date ) ) {
					return null;
				}
				$parsed = \DateTime::createFromFormat( '!Y-m-d', $date );
				if ( false === $parsed || $parsed->format( 'Y-m-d' ) !== $date ) {
					return null;
				}
				return [
					'status'      => $entry['status'],
					'type'        => $type,
					'date'        => $date,
					'replaced_by' => $replaced_by,
				];
			default:
				return null;
		}
	}

	/**
	 * Every stored check.
	 *
	 * @return array<int, array>
	 */
	public static function checks(): array {
		$value = get_option( self::OPTION, [] );
		return is_array( $value ) ? $value : [];
	}

	/**
	 * Store one prompt's check.
	 *
	 * @param int   $prompt_id Prompt ID.
	 * @param array $check     Check.
	 */
	private static function save_check( int $prompt_id, array $check ): void {
		$checks               = self::checks();
		$checks[ $prompt_id ] = $check;
		update_option( self::OPTION, $checks, false );
	}

	/**
	 * Drop one prompt's check (it is linked and in step, kept, unlinked or deleted).
	 *
	 * @param int $prompt_id Prompt ID.
	 */
	public static function forget( int $prompt_id ): void {
		$checks = self::checks();
		if ( isset( $checks[ $prompt_id ] ) ) {
			unset( $checks[ $prompt_id ] );
			update_option( self::OPTION, $checks, false );
		}
	}

	/**
	 * The check that runs before every weekly dispatch, scheduled or triggered by hand, and in the
	 * daily pass (D-02′, D-37f). It only flags, so a failure must never hold up a send; the next
	 * pass tries again. It also settles whether the daily event is needed.
	 */
	public static function check_before_dispatch(): void {
		try {
			( new self() )->check_all();
			require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CronScheduler.php';
			CronScheduler::sync_session_plan_pass( true );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * A prompt was linked, unlinked or deleted: keep the daily pass scheduled exactly while any
	 * prompt is linked (D-02′). Never fails the caller.
	 */
	public static function links_changed(): void {
		try {
			require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CronScheduler.php';
			CronScheduler::sync_session_plan_pass( true );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Drop the checks of prompts that are no longer linked.
	 */
	private function forget_unlinked(): void {
		$checks = self::checks();
		if ( [] === $checks ) {
			return;
		}
		$linked = [];
		foreach ( $this->repository->get_linked_prompts() as $row ) {
			$linked[ (int) $row['id'] ] = true;
		}
		$kept = array_intersect_key( $checks, $linked );
		if ( count( $kept ) !== count( $checks ) ) {
			update_option( self::OPTION, $kept, false );
		}
	}
}
