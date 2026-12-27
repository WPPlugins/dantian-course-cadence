<?php
/**
 * Session-linked trainer routing: the adapter over Training Hub's `dthub_session_allocation`
 * contract (v1) and the routing rule that narrows a week's trainer recipients by it.
 *
 * Training Hub owns the session data and publishes who runs which tutorial or clinic through a
 * filter it owns and tests (D-01). Cadence never reads Training Hub's tables: this class asks the
 * filter, validates the answer defensively against the v1 shape (D-02) and turns it into the
 * trainer recipient set for one course week. Anything it cannot trust (no filter, a null answer,
 * an unknown version, a malformed session) reads as "not session-linked", so the week goes to
 * every course trainer exactly as it does today.
 *
 * The routing rule (D-05, D-06, D-08):
 * - Sessions narrow the recipients and never widen them: the result is a subset of the course's
 *   own trainers, so an allocated non-instructor is never added.
 * - A week whose live tutorials and clinics have no allocated COURSE trainer goes to every trainer.
 * - Otherwise a trainer on "only my sessions" gets the week only when allocated to one of its
 *   sessions; every allocated trainer gets it.
 *
 * Read-only: no writes, no mail. EmailService::owed_prompts_for_entry() calls it in Pass 1 of
 * recipient selection (D-04), so the send and the preview share one answer.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CourseHelper.php';
require_once DHCC_PLUGIN_DIR . '/src/php/ajax/EmailPrefsAjaxHandler.php';

/**
 * Session allocation adapter and trainer routing predicate.
 */
final class SessionAllocation {

	/**
	 * Training Hub's filter (D-01). Owned and registered by Training Hub; Cadence only asks it.
	 */
	public const FILTER = 'dthub_session_allocation';

	/**
	 * The contract shape version this adapter understands (D-02). Any other version is null.
	 */
	public const VERSION = 1;

	/**
	 * Session types Cadence routes by: tutorials and clinics (ruling R1).
	 */
	public const SESSION_TYPES = [ 'tutorial', 'clinic' ];

	/**
	 * Site-wide mode option (D-03).
	 */
	public const OPTION_MODE = 'dhcc_trainer_session_mode';

	/**
	 * Every course trainer gets every week: today's behaviour, and no session is read.
	 */
	public const MODE_ALL_WEEKS = 'all_weeks';

	/**
	 * Forced: a trainer gets a week only when allocated to one of its sessions (D-06 fallback).
	 */
	public const MODE_ALLOCATED = 'allocated';

	/**
	 * Each trainer chooses per course; a trainer who has not chosen gets every week (D-03, D-09).
	 */
	public const MODE_TRAINER_CHOICE = 'trainer_choice';

	/**
	 * The default mode (D-03, Jason 2026-11-16): trainer choice, with every trainer on all weeks.
	 */
	public const DEFAULT_MODE = self::MODE_TRAINER_CHOICE;

	/**
	 * Whether Training Hub publishes the allocation on this site (D-17 gates every screen on it).
	 */
	public static function is_available(): bool {
		return false !== has_filter( self::FILTER );
	}

	/**
	 * The three modes, value => label, in display order.
	 *
	 * @return array<string, string>
	 */
	public static function modes(): array {
		return [
			self::MODE_ALL_WEEKS      => __( 'All weeks', 'dantian-course-cadence' ),
			self::MODE_ALLOCATED      => __( 'Allocated sessions only', 'dantian-course-cadence' ),
			self::MODE_TRAINER_CHOICE => __( 'Trainers choose per course', 'dantian-course-cadence' ),
		];
	}

	/**
	 * Sanitize the mode option: anything unknown is the default.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function sanitize_mode( $value ): string {
		$value = is_string( $value ) ? $value : '';
		return array_key_exists( $value, self::modes() ) ? $value : self::DEFAULT_MODE;
	}

	/**
	 * The site's mode.
	 */
	public static function mode(): string {
		return self::sanitize_mode( get_option( self::OPTION_MODE, self::DEFAULT_MODE ) );
	}

	/**
	 * Whether a trainer receives a course's week only when allocated to one of its sessions.
	 *
	 * `allocated` forces it for everyone. Under `trainer_choice` it is the trainer's own per-course
	 * choice (D-09), and a trainer who has not chosen is on all weeks. `all_weeks` never narrows.
	 *
	 * @param int    $user_id    Trainer.
	 * @param int    $course_ref Course reference.
	 * @param string $mode       Site mode.
	 */
	public static function wants_own_sessions_only( int $user_id, int $course_ref, string $mode ): bool {
		if ( self::MODE_ALLOCATED === $mode ) {
			return true;
		}
		return self::MODE_TRAINER_CHOICE === $mode && EmailPrefsAjaxHandler::wants_own_sessions_only( $user_id, $course_ref );
	}

	/**
	 * Whether trainers make the per-course choice on their preferences page: only when Training
	 * Hub publishes the allocation and the site runs `trainer_choice` (D-09, D-17).
	 */
	public static function offers_trainer_choice(): bool {
		return self::is_available() && self::MODE_TRAINER_CHOICE === self::mode();
	}

	/**
	 * A trainer's active cadences (D-10): the courses the user currently teaches that have an
	 * active fixed timeline today (started, not ended). Rolling timelines are left out, since
	 * routing never narrows them (D-07).
	 *
	 * @param int                  $user_id   Trainer.
	 * @param TimelineService|null $timelines Timeline service.
	 * @return array<int, array{id: int, title: string}> Courses, in the provider's order.
	 */
	public static function active_cadences( int $user_id, ?TimelineService $timelines = null ): array {
		$taught = CourseHelper::instructor_courses_for( $user_id );
		if ( empty( $taught ) ) {
			return [];
		}
		$timelines = $timelines ?? new TimelineService();
		$active    = $timelines->get_active_timelines_for_courses( array_map( static fn( array $c ): int => (int) $c['id'], $taught ) );

		$courses = [];
		foreach ( $taught as $course ) {
			$timeline = $active[ (int) $course['id'] ] ?? null;
			if ( is_array( $timeline ) && ! TimelineService::is_rolling( $timeline ) ) {
				$courses[] = [
					'id'    => (int) $course['id'],
					'title' => (string) ( $course['title'] ?? '' ),
				];
			}
		}
		return $courses;
	}

	/**
	 * The inclusive site-local window of a timeline week (D-07): its first day through +6 days.
	 * Fixed timelines only: a rolling timeline's trainer week is the timeline's age, while
	 * sessions are cohort events, so a rolling timeline is never session-linked.
	 *
	 * @param TimelineService $timelines Timeline service.
	 * @param array           $timeline  Timeline row.
	 * @param int             $week      Week number (1-based).
	 * @return array{from:string, to:string}|null Null for a rolling timeline or an unparseable start.
	 */
	public static function week_window( TimelineService $timelines, array $timeline, int $week ): ?array {
		if ( $week < 1 || TimelineService::is_rolling( $timeline ) ) {
			return null;
		}
		$start = $timelines->week_start_date( $timeline, $week );
		if ( null === $start ) {
			return null;
		}
		return [
			'from' => $start->format( 'Y-m-d' ),
			'to'   => ( clone $start )->modify( '+6 days' )->format( 'Y-m-d' ),
		];
	}

	/**
	 * Ask Training Hub for a course's live tutorials and clinics in a window.
	 *
	 * @param string $provider_id Cadence's active LMS provider id ('native' | 'tutorlms' | 'lifterlms').
	 * @param int    $course_ref  That provider's course reference.
	 * @param string $from        Site-local Y-m-d, inclusive.
	 * @param string $to          Site-local Y-m-d, inclusive.
	 * @return list<array{session_id:int, type:string, date_local:string, start_local:string, end_local:string, location:string, instructor_ids:list<int>}>|null
	 *         The validated sessions (possibly none), or null when there is no trustworthy answer.
	 */
	public static function sessions( string $provider_id, int $course_ref, string $from, string $to ): ?array {
		if ( '' === $provider_id || $course_ref <= 0 || ! self::is_available() ) {
			return null;
		}
		$query = [
			'provider'      => $provider_id,
			'course_ref'    => $course_ref,
			'from'          => $from,
			'to'            => $to,
			'session_types' => self::SESSION_TYPES,
		];
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Training Hub's own filter (D-01); Cadence consumes it, never registers it.
		$answer = apply_filters( 'dthub_session_allocation', null, $query );

		return self::validate( $answer, $query );
	}

	/**
	 * Validate a contract answer against v1 and the query it answers (D-02).
	 *
	 * Strict on purpose: a partial answer could drop the trainer who runs the session, so one
	 * malformed session voids the whole answer and the week falls back to every trainer. Keys
	 * outside the v1 session shape are dropped, so nothing else (a note, a join link) can reach
	 * an email.
	 *
	 * @param mixed $answer The filter's return.
	 * @param array $query  The query asked: from, to, session_types.
	 * @return list<array{session_id:int, type:string, date_local:string, start_local:string, end_local:string, location:string, instructor_ids:list<int>}>|null
	 */
	public static function validate( $answer, array $query ): ?array {
		if ( ! is_array( $answer ) || ! isset( $answer['version'], $answer['sessions'] ) ) {
			return null;
		}
		if ( self::VERSION !== $answer['version'] || ! is_array( $answer['sessions'] ) ) {
			return null;
		}

		$from  = (string) ( $query['from'] ?? '' );
		$to    = (string) ( $query['to'] ?? '' );
		$types = (array) ( $query['session_types'] ?? self::SESSION_TYPES );

		$sessions = [];
		foreach ( $answer['sessions'] as $session ) {
			$clean = self::validate_session( $session, $from, $to, $types );
			if ( null === $clean ) {
				return null;
			}
			$sessions[] = $clean;
		}

		return $sessions;
	}

	/**
	 * One session against the v1 shape, normalised; null when it does not conform.
	 *
	 * @param mixed    $session Raw session.
	 * @param string   $from    Window start, Y-m-d.
	 * @param string   $to      Window end, Y-m-d.
	 * @param string[] $types   Types asked for.
	 * @return array{session_id:int, type:string, date_local:string, start_local:string, end_local:string, location:string, instructor_ids:list<int>}|null
	 */
	private static function validate_session( $session, string $from, string $to, array $types ): ?array {
		if ( ! is_array( $session ) ) {
			return null;
		}
		foreach ( [ 'session_id', 'type', 'date_local', 'start_local', 'end_local', 'location', 'instructor_ids' ] as $key ) {
			if ( ! array_key_exists( $key, $session ) ) {
				return null;
			}
		}

		$id = $session['session_id'];
		if ( ! is_int( $id ) || $id <= 0 ) {
			return null;
		}
		if ( ! is_string( $session['type'] ) || ! in_array( $session['type'], $types, true ) ) {
			return null;
		}
		$date = $session['date_local'];
		if ( ! is_string( $date ) || ! self::is_date( $date ) || $date < $from || $date > $to ) {
			return null;
		}
		foreach ( [ 'start_local', 'end_local' ] as $key ) {
			if ( ! is_string( $session[ $key ] ) || ( '' !== $session[ $key ] && 1 !== preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $session[ $key ] ) ) ) {
				return null;
			}
		}
		if ( ! is_string( $session['location'] ) || ! is_array( $session['instructor_ids'] ) ) {
			return null;
		}

		$instructors = [];
		foreach ( $session['instructor_ids'] as $uid ) {
			if ( ! is_int( $uid ) || $uid <= 0 ) {
				return null;
			}
			$instructors[ $uid ] = $uid;
		}

		return [
			'session_id'     => $id,
			'type'           => $session['type'],
			'date_local'     => $date,
			'start_local'    => $session['start_local'],
			'end_local'      => $session['end_local'],
			'location'       => sanitize_text_field( $session['location'] ),
			'instructor_ids' => array_values( $instructors ),
		];
	}

	/**
	 * Whether a string is a real calendar date in Y-m-d.
	 *
	 * @param string $date Candidate.
	 */
	private static function is_date( string $date ): bool {
		$parsed = \DateTime::createFromFormat( '!Y-m-d', $date );
		return false !== $parsed && $parsed->format( 'Y-m-d' ) === $date;
	}

	/**
	 * The routing rule over one course week (D-05, D-06, D-08). Pure.
	 *
	 * @param int[]                  $trainer_ids The course's trainers.
	 * @param array<int, array>|null $sessions    Validated sessions, or null when not session-linked.
	 * @param callable(int): bool    $narrows     Whether a trainer gets the week only when allocated.
	 * @return array{linked:bool, fallback:bool, recipients:list<int>, allocated:list<int>, sessions:list<array>}
	 *         `recipients` ⊆ $trainer_ids, in the trainers' order. `allocated`: the course trainers
	 *         allocated to a session this week. `fallback`: linked, but no course trainer is allocated.
	 */
	public static function route( array $trainer_ids, ?array $sessions, callable $narrows ): array {
		$trainers = array_values( array_unique( array_filter( array_map( 'intval', $trainer_ids ) ) ) );
		if ( null === $sessions ) {
			return [
				'linked'     => false,
				'fallback'   => false,
				'recipients' => $trainers,
				'allocated'  => [],
				'sessions'   => [],
			];
		}

		$staffed = [];
		foreach ( $sessions as $session ) {
			foreach ( $session['instructor_ids'] as $uid ) {
				$staffed[ (int) $uid ] = true;
			}
		}
		// D-05: only the course's own trainers count; an allocated non-instructor is ignored.
		$allocated = array_values( array_filter( $trainers, static fn( int $uid ): bool => isset( $staffed[ $uid ] ) ) );

		if ( empty( $allocated ) ) {
			// D-06: no live session this week has an allocated course trainer → every trainer.
			return [
				'linked'     => true,
				'fallback'   => true,
				'recipients' => $trainers,
				'allocated'  => [],
				'sessions'   => array_values( $sessions ),
			];
		}

		$allocated_set = array_flip( $allocated );
		$recipients    = array_values(
			array_filter(
				$trainers,
				static fn( int $uid ): bool => isset( $allocated_set[ $uid ] ) || ! $narrows( $uid )
			)
		);

		return [
			'linked'     => true,
			'fallback'   => false,
			'recipients' => $recipients,
			'allocated'  => $allocated,
			'sessions'   => array_values( $sessions ),
		];
	}

	/**
	 * The route for one dispatch course entry at a moment: who of its trainers is owed the week.
	 *
	 * Not session-linked (every trainer, nothing read) when the filter is absent, the mode is
	 * `all_weeks`, the timeline is rolling, there is no provider, or the answer is untrustworthy.
	 *
	 * @param TimelineService $timelines Timeline service.
	 * @param array           $entry     Dispatch course entry: course, is_rolling, timeline, week, trainer_ids.
	 * @param object|null     $provider  Active LMS provider.
	 * @param string          $now       Site-local datetime of the dispatch (Y-m-d H:i:s).
	 * @return array{linked:bool, fallback:bool, recipients:list<int>, allocated:list<int>, sessions:list<array>, mode:string, late:list<array>}
	 *         `late`: the week's sessions that start before $now, whose plan therefore arrives after them (D-14).
	 */
	public static function route_for_entry( TimelineService $timelines, array $entry, ?object $provider, string $now ): array {
		$mode     = self::mode();
		$trainers = (array) ( $entry['trainer_ids'] ?? [] );
		$sessions = null;

		if ( self::MODE_ALL_WEEKS !== $mode && self::is_available() && null !== $provider && method_exists( $provider, 'get_id' )
			&& empty( $entry['is_rolling'] ) && isset( $entry['timeline'] ) && is_array( $entry['timeline'] ) ) {
			$window = self::week_window( $timelines, $entry['timeline'], (int) $entry['week'] );
			if ( null !== $window ) {
				$sessions = self::sessions( (string) $provider->get_id(), (int) $entry['course']->ID, $window['from'], $window['to'] );
			}
		}

		$course_ref = (int) $entry['course']->ID;
		$route      = self::route(
			$trainers,
			$sessions,
			static fn( int $uid ): bool => self::wants_own_sessions_only( $uid, $course_ref, $mode )
		);

		$route['mode'] = $mode;
		$route['late'] = $route['linked'] ? self::sessions_before( $route['sessions'], $now ) : [];
		return $route;
	}

	/**
	 * The sessions that begin before a moment (D-14): an earlier day, or earlier the same day.
	 * A session with no start time on the moment's own day is not counted late.
	 *
	 * @param array<int, array> $sessions Validated sessions.
	 * @param string            $now      Site-local datetime (Y-m-d H:i:s).
	 * @return list<array>
	 */
	public static function sessions_before( array $sessions, string $now ): array {
		$day  = substr( $now, 0, 10 );
		$time = substr( $now, 11, 5 );
		return array_values(
			array_filter(
				$sessions,
				static fn( array $s ): bool => $s['date_local'] < $day
					|| ( $s['date_local'] === $day && '' !== $s['start_local'] && $s['start_local'] < $time )
			)
		);
	}

	/**
	 * The sessions a trainer is allocated to.
	 *
	 * @param array<int, array> $sessions Validated sessions.
	 * @param int               $user_id  Trainer.
	 * @return list<array>
	 */
	public static function sessions_for( array $sessions, int $user_id ): array {
		return array_values(
			array_filter(
				$sessions,
				static fn( array $s ): bool => in_array( $user_id, $s['instructor_ids'], true )
			)
		);
	}

	/**
	 * One session as a plain-text line: "Tutorial, Tuesday 18 November 2026, 18:00–20:00, Room 3".
	 * Unescaped; the renderer escapes it.
	 *
	 * @param array $session Validated session.
	 */
	public static function describe( array $session ): string {
		$type  = 'clinic' === $session['type'] ? __( 'Clinic', 'dantian-course-cadence' ) : __( 'Tutorial', 'dantian-course-cadence' );
		$parts = [ $type ];

		$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', $session['date_local'], wp_timezone() );
		if ( false !== $day ) {
			// The site's own date format, with the weekday in front unless it already shows one
			// (an unescaped D or l), so "D j M Y" reads "Mon 16 Nov 2026", not "Monday Mon 16 Nov 2026".
			$format = (string) get_option( 'date_format' );
			if ( ! preg_match( '/(?<!\\\\)[Dl]/', $format ) ) {
				$format = 'l ' . $format;
			}
			$parts[] = wp_date( $format, $day->getTimestamp() );
		}
		if ( '' !== $session['start_local'] ) {
			$parts[] = '' !== $session['end_local']
				/* translators: 1: start time (24-hour H:i), 2: end time */
				? sprintf( __( '%1$s–%2$s', 'dantian-course-cadence' ), $session['start_local'], $session['end_local'] )
				: $session['start_local'];
		}
		if ( '' !== $session['location'] ) {
			$parts[] = $session['location'];
		}

		return implode( ', ', $parts );
	}

	/**
	 * The one-line session header of a trainer's weekly email for one course (D-15). Plain text,
	 * unescaped; '' when the week is not session-linked.
	 *
	 * @param array $route   A route_for_entry() result.
	 * @param int   $user_id The trainer.
	 */
	public static function header_text( array $route, int $user_id ): string {
		if ( empty( $route['linked'] ) ) {
			return '';
		}
		$mine = self::sessions_for( $route['sessions'], $user_id );
		if ( ! empty( $mine ) ) {
			return sprintf(
				/* translators: %s: one or more sessions, e.g. "Tutorial, Tuesday 18 November 2026, 18:00–20:00, Room 3" */
				_n( 'Your session this week: %s', 'Your sessions this week: %s', count( $mine ), 'dantian-course-cadence' ),
				implode( '; ', array_map( [ self::class, 'describe' ], $mine ) )
			);
		}
		$noun = CourseHelper::labels()['noun'] ?? '';
		if ( ! empty( $route['fallback'] ) ) {
			return sprintf(
				/* translators: %s: the entity noun, e.g. "class" or "course" */
				__( 'No trainer is allocated to a tutorial or clinic in this %s this week, so every trainer receives this week’s guidance.', 'dantian-course-cadence' ),
				$noun
			);
		}
		return sprintf(
			/* translators: %s: the entity noun, e.g. "class" or "course" */
			__( 'You are not running a tutorial or clinic in this %s this week. You receive this guidance because you get every week.', 'dantian-course-cadence' ),
			$noun
		);
	}

	/**
	 * The admin-facing routing lines for one course week (D-04, D-14): who the trainer guidance
	 * goes to, and a warning for each session whose plan arrives after it. Plain text, unescaped;
	 * none when the week is not session-linked.
	 *
	 * @param array $route         A route_for_entry() result, as EmailService::owed_prompts_for_entry() returns it
	 *                             (with `owed_trainers`, `notice_only`, `notice_recipients` and `opted_out`).
	 *                             The count line counts session-plan recipients only; trainers the
	 *                             routing leaves out who still get the week's notices are named on
	 *                             a line of their own (D-28).
	 * @param int   $trainer_count How many trainers the course has.
	 * @param bool  $owed_only     True for the preview ("will send"): name the trainers still owed this
	 *                             week, after the opt-out and the already-sent dedup. False for the
	 *                             digest: name the week's routed recipients minus the opted-out — the
	 *                             same answer on every pass of a run, where the owed set shrinks as
	 *                             earlier passes deliver.
	 * @return string[]
	 */
	public static function admin_lines( array $route, int $trainer_count, bool $owed_only = true ): array {
		if ( empty( $route['linked'] ) ) {
			return [];
		}
		$names = static function ( array $ids ): string {
			$out = [];
			foreach ( $ids as $uid ) {
				$user  = get_userdata( (int) $uid );
				$out[] = $user ? (string) $user->display_name : '#' . (int) $uid;
			}
			return implode( ', ', $out );
		};

		if ( ! empty( $route['fallback'] ) ) {
			$lines = [ __( 'No trainer is allocated to a tutorial or clinic this week, so the trainer guidance is not narrowed to the allocated trainers.', 'dantian-course-cadence' ) ];
		} else {
			$opted_out = array_flip( array_map( 'intval', (array) ( $route['opted_out'] ?? [] ) ) );
			$owed      = $owed_only && isset( $route['owed_trainers'] )
				? (array) $route['owed_trainers']
				: array_values( array_filter( (array) $route['recipients'], static fn( $uid ): bool => ! isset( $opted_out[ (int) $uid ] ) ) );
			if ( empty( $owed ) ) {
				$lines = [
					sprintf(
						/* translators: %d: number of course trainers */
						_n( 'Trainer guidance goes to none of the %d trainer this week.', 'Trainer guidance goes to none of the %d trainers this week.', $trainer_count, 'dantian-course-cadence' ),
						$trainer_count
					),
				];
			} else {
				$lines = [
					sprintf(
						/* translators: 1: number of trainers receiving, 2: number of course trainers, 3: their names */
						__( 'Trainer guidance goes to %1$d of %2$d trainers: %3$s.', 'dantian-course-cadence' ),
						count( $owed ),
						$trainer_count,
						$names( $owed )
					),
				];
			}
			// D-24/D-28: the trainers the routing leaves out still get the week's notices.
			$notice_only = $owed_only && isset( $route['notice_only'] )
				? (array) $route['notice_only']
				: (array) ( $route['notice_recipients'] ?? [] );
			if ( ! empty( $notice_only ) ) {
				$lines[] = sprintf(
					/* translators: %s: trainer names */
					__( 'Notices only (no session this week): %s.', 'dantian-course-cadence' ),
					$names( $notice_only )
				);
			}
		}
		if ( ! empty( $route['opted_out'] ) ) {
			$lines[] = sprintf(
				/* translators: %s: trainer names */
				__( 'Opted out of weekly trainer guidance, so not sent: %s.', 'dantian-course-cadence' ),
				$names( $route['opted_out'] )
			);
		}
		foreach ( $route['late'] as $session ) {
			$lines[] = sprintf(
				/* translators: %s: a session, e.g. "Tutorial, Tuesday 18 November 2026, 18:00–20:00, Room 3" */
				__( 'Plan arrives after the session: %s is before the dispatch. Set the dispatch day to the start of the teaching week.', 'dantian-course-cadence' ),
				self::describe( $session )
			);
		}
		return $lines;
	}
}
