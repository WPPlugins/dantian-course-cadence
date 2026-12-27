<?php
/**
 * Service for copying timelines and their prompts.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

use DateTimeImmutable;
use DateTimeZone;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/repositories/TimelineRepository.php';
require_once DHCC_PLUGIN_DIR . '/src/php/repositories/PromptRepository.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CourseHelper.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptEditService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';

/**
 * Timeline copy service.
 */
final class TimelineCopyService {
	/**
	 * Timeline repo.
	 *
	 * @var TimelineRepository
	 */
	private TimelineRepository $timeline_repo;
	/**
	 * Prompt repo.
	 *
	 * @var PromptRepository
	 */
	private PromptRepository $prompt_repo;
	/**
	 * Edit service.
	 *
	 * @var PromptEditService
	 */
	private PromptEditService $edit_service;

	/**
	 * Initialize the class.
	 */
	public function __construct() {
		$this->timeline_repo = new TimelineRepository();
		$this->prompt_repo   = new PromptRepository();
		$this->edit_service  = new PromptEditService();
	}

	/**
	 * Copy a timeline and all its prompts to a new course.
	 *
	 * @param int    $source_timeline_id The timeline to copy from.
	 * @param int    $target_course_id   The course to copy to.
	 * @param string $start_date         Start date for new timeline.
	 * @param bool   $include_approved_edits Include approved edit suggestions in the copy. Defaults to FALSE
	 *                                       (D3-01): a clone copies what each prompt says now — an approved
	 *                                       suggestion can be older than the live text (e.g. after a rollback).
	 * @param int    $user_id            User performing the copy.
	 * @return int|false|\WP_Error New timeline ID, false on failure, or a WP_Error when the source or target does not exist or the date is not a date.
	 */
	public function copy_timeline( int $source_timeline_id, int $target_course_id, string $start_date, bool $include_approved_edits = false, int $user_id = 0 ): int|false|\WP_Error {
		$source_timeline = $this->timeline_repo->get_by_id( $source_timeline_id );

		if ( ! $source_timeline ) {
			return new \WP_Error( 'dhcc_timeline_not_found', __( 'Timeline not found.', 'dantian-course-cadence' ), [ 'status' => 404 ] );
		}

		// The route only absint()s the target id, so an unknown or 0 course would otherwise
		// create a timeline no screen can reach. Refuse before any write (D0017).
		if ( ! CourseHelper::exists( $target_course_id ) ) {
			return new \WP_Error(
				'dhcc_course_not_found',
				__( 'The target course was not found.', 'dantian-course-cadence' ),
				[ 'status' => 404 ]
			);
		}

		// Timeline dates are naive SITE-LOCAL calendar values (DECISIONS 2026-06-15). Parsing
		// them with strtotime() (UTC) and formatting with wp_date() (site timezone) shifted the
		// clone by the site's UTC offset. Do pure calendar arithmetic on the values instead —
		// one frame (UTC is only a neutral carrier, so no DST gap/overlap can move a date), no
		// conversion between parse and format.
		$new_start = $this->parse_calendar_datetime( $start_date );
		if ( null === $new_start ) {
			return new \WP_Error( 'dhcc_invalid_start_date', __( 'Enter a valid start date.', 'dantian-course-cadence' ), [ 'status' => 400 ] );
		}
		$new_start = $new_start->setTime( 0, 0, 0 );

		if ( TimelineService::is_rolling( $source_timeline ) ) {
			// A rolling timeline has no span — its end is the always-active sentinel; keep it verbatim.
			$new_end_date = (string) $source_timeline['end_date'];
		} else {
			$source_start = $this->parse_calendar_datetime( (string) $source_timeline['start_date'] );
			$source_end   = $this->parse_calendar_datetime( (string) $source_timeline['end_date'] );
			if ( null === $source_start || null === $source_end ) {
				return false;
			}

			// Length = whole calendar days between the two DATES; the end keeps its own time-of-day.
			$span          = $source_start->setTime( 0, 0, 0 )->diff( $source_end->setTime( 0, 0, 0 ) );
			$duration_days = $span->invert ? 0 : (int) $span->days;
			$new_end       = $new_start
				->modify( '+' . $duration_days . ' days' )
				->setTime( (int) $source_end->format( 'G' ), (int) $source_end->format( 'i' ), (int) $source_end->format( 's' ) );
			$new_end_date  = $new_end->format( 'Y-m-d H:i:s' );
		}

		// Create new timeline. `meta` is read from the DB as a JSON string; the
		// repository expects an array (it encodes once), so decode here — passing
		// the raw string would double-encode it and break break-period parsing.
		$source_meta  = $source_timeline['meta'] ?? '';
		$decoded_meta = is_string( $source_meta ) ? json_decode( $source_meta, true ) : $source_meta;
		$decoded_meta = is_array( $decoded_meta ) ? $decoded_meta : [];
		// H4: a Rolling source has no breaks, so a stale one left from a Fixed setup is not copied.
		if ( TimelineService::is_rolling( $source_timeline ) ) {
			unset( $decoded_meta['break_periods'] );
		}

		// A break belongs to a course week, not to a calendar date: move each one by the same gap
		// as the start date (K2), so the clone keeps the source's week structure.
		$delta_days = $this->start_delta_days( (string) $source_timeline['start_date'], $new_start );
		if ( 0 !== $delta_days && ! empty( $decoded_meta['break_periods'] ) && is_array( $decoded_meta['break_periods'] ) ) {
			foreach ( $decoded_meta['break_periods'] as $index => $period ) {
				$decoded_meta['break_periods'][ $index ] = $this->shift_break( $period, $delta_days );
			}
		}

		$new_timeline_data = [
			'course_id'     => $target_course_id,
			'timeline_type' => $source_timeline['timeline_type'],
			'start_date'    => $new_start->format( 'Y-m-d H:i:s' ),
			'end_date'      => $new_end_date,
			'meta'          => $decoded_meta,
		];

		// The timeline and all its prompts are written as one unit: a failed insert must not leave a
		// half-copied timeline that reports success (same pattern as PromptService::move_prompt()).
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control for the atomic timeline + prompts copy.
		$wpdb->query( 'START TRANSACTION' );

		$new_timeline_id = $this->timeline_repo->create_timeline( $new_timeline_data );

		if ( ! $new_timeline_id ) {
			$this->rollback_copy();
			return false;
		}

		// Get all prompts from source timeline.
		$source_prompts = $this->prompt_repo->get_by_timeline( $source_timeline_id );

		// Map old prompt IDs to new ones for tracking.
		$prompt_map = [];

		// The newest approved edit of every prompt, in one read (only when they are used).
		$latest_edits = $include_approved_edits
			? $this->edit_service->get_latest_approved_edits_for_prompts( array_column( $source_prompts, 'id' ) )
			: [];

		foreach ( $source_prompts as $prompt ) {
			// If including approved edits, use the latest approved version.
			if ( $include_approved_edits ) {
				$latest_approved = $latest_edits[ (int) $prompt['id'] ] ?? null;

				if ( $latest_approved ) {
					if ( null !== $latest_approved['suggested_subject'] ) {
						$prompt['subject'] = $latest_approved['suggested_subject'];
					}
					if ( null !== $latest_approved['suggested_body'] ) {
						$prompt['body'] = $latest_approved['suggested_body'];
					}
				}
			}

			// Create new prompt.
			$new_prompt_data = [
				'timeline_id'    => $new_timeline_id,
				'week_number'    => $prompt['week_number'],
				'day_offset'     => $prompt['day_offset'],
				'audience'       => $prompt['audience'],
				'prompt_type'    => PromptRepository::type_of( $prompt ), // D-21: a copied Notice stays a Notice.
				'subject'        => $prompt['subject'],
				'body'           => $prompt['body'],
				'attachments'    => $this->decode_json_array( $prompt['attachments'] ?? null ),
				'placeholders'   => $this->decode_json_array( $prompt['placeholders'] ?? null ),
				'linked_lessons' => [],
			];

			$new_prompt_id = $this->prompt_repo->create_prompt( $new_prompt_data );

			if ( ! $new_prompt_id ) {
				$this->rollback_copy();
				return false;
			}

			$prompt_map[ $prompt['id'] ] = $new_prompt_id;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
		$wpdb->query( 'COMMIT' );

		// The bump inside create_timeline() ran before the rows were visible to other connections.
		CacheService::bump_timeline_cache_version();

		// Log the copy action.
		if ( $user_id > 0 ) {
			$this->edit_service->log_audit(
				'timeline',
				$new_timeline_id,
				'copied',
				$user_id,
				[
					'source_timeline_id'      => $source_timeline_id,
					'target_course_id'        => $target_course_id,
					'prompts_copied'          => count( $prompt_map ),
					'included_approved_edits' => $include_approved_edits,
				]
			);
		}

		return $new_timeline_id;
	}

	/**
	 * Undo a half-written copy and drop any timeline cache the rolled-back writes primed.
	 *
	 * create_timeline() bumps the timeline cache version inside the transaction, so a read between
	 * that bump and the rollback can cache the timeline that is about to vanish; bump again.
	 */
	private function rollback_copy(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
		$wpdb->query( 'ROLLBACK' );
		CacheService::bump_timeline_cache_version();
	}

	/**
	 * Whole calendar days from the source timeline's start date to the new start date.
	 *
	 * Negative when the copy starts earlier. Zero when the source start cannot be read, so the
	 * breaks are then copied as they are.
	 *
	 * @param string            $source_start Source timeline start_date as stored.
	 * @param DateTimeImmutable $new_start    New start (already parsed).
	 * @return int Day delta.
	 */
	private function start_delta_days( string $source_start, DateTimeImmutable $new_start ): int {
		$from = $this->parse_calendar_datetime( $source_start );
		if ( null === $from ) {
			return 0;
		}

		return (int) $from->setTime( 0, 0, 0 )->diff( $new_start->setTime( 0, 0, 0 ) )->format( '%r%a' );
	}

	/**
	 * Move one break period by a number of whole days.
	 *
	 * An entry whose dates cannot be read is returned unchanged.
	 *
	 * @param mixed $period     One entry of meta.break_periods.
	 * @param int   $delta_days Days to move (negative moves it earlier).
	 * @return mixed The moved entry, or the entry as it was.
	 */
	private function shift_break( mixed $period, int $delta_days ): mixed {
		if ( ! is_array( $period ) || ! is_string( $period['start_date'] ?? null ) || ! is_string( $period['end_date'] ?? null ) ) {
			return $period;
		}
		$start = $this->parse_calendar_datetime( $period['start_date'] );
		$end   = $this->parse_calendar_datetime( $period['end_date'] );
		if ( null === $start || null === $end ) {
			return $period;
		}

		$modifier             = sprintf( '%+d days', $delta_days );
		$period['start_date'] = $start->modify( $modifier )->format( 'Y-m-d' );
		$period['end_date']   = $end->modify( $modifier )->format( 'Y-m-d' );

		return $period;
	}

	/**
	 * The source's usable break periods at the dates the copy would give them.
	 *
	 * @param array  $timeline   Source timeline row.
	 * @param string $start_date The New Start Date the admin chose ('' when none yet).
	 * @return list<array{name: string, start_date: string, end_date: string}> Empty without a readable start date.
	 */
	private function moved_breaks_for_preview( array $timeline, string $start_date ): array {
		$new_start = $this->parse_calendar_datetime( $start_date );
		if ( null === $new_start ) {
			return [];
		}

		$periods = TimelineService::break_periods( $timeline );
		$delta   = $this->start_delta_days( (string) ( $timeline['start_date'] ?? '' ), $new_start );

		$moved = [];
		foreach ( $periods as $period ) {
			if ( ! is_array( $period ) ) {
				continue;
			}
			$shifted = $this->shift_break( $period, $delta );
			if ( ! is_array( $shifted )
				|| null === $this->parse_calendar_datetime( (string) ( $shifted['start_date'] ?? '' ) )
				|| null === $this->parse_calendar_datetime( (string) ( $shifted['end_date'] ?? '' ) ) ) {
				continue;
			}
			$moved[] = [
				'name'       => is_string( $shifted['name'] ?? null ) ? $shifted['name'] : '',
				'start_date' => $shifted['start_date'],
				'end_date'   => $shifted['end_date'],
			];
		}

		return $moved;
	}

	/**
	 * Parse a naive site-local calendar value into a timezone-neutral DateTimeImmutable.
	 *
	 * Accepts 'Y-m-d' or 'Y-m-d H:i:s' (a 'T' separator and trailing fractional seconds /
	 * offset are ignored — the written wall-clock value is what is kept). The value is carried
	 * in UTC purely as a neutral frame: callers must format it back without converting, so the
	 * result is the same calendar value that went in. Impossible dates (e.g. 2026-02-30) are
	 * rejected rather than rolled over.
	 *
	 * @param string $value Raw date / datetime string.
	 * @return DateTimeImmutable|null Parsed value, or null when unparseable.
	 */
	private function parse_calendar_datetime( string $value ): ?DateTimeImmutable {
		if ( 1 !== preg_match( '/^(\d{4}-\d{2}-\d{2})(?:[ T](\d{2}:\d{2}:\d{2}))?/', trim( $value ), $matches ) ) {
			return null;
		}

		$normalized = $matches[1] . ' ' . ( $matches[2] ?? '00:00:00' );
		$parsed     = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $normalized, new DateTimeZone( 'UTC' ) );

		// createFromFormat() rolls impossible dates over (02-30 -> 03-02); a round-trip catches that.
		if ( false === $parsed || $parsed->format( 'Y-m-d H:i:s' ) !== $normalized ) {
			return null;
		}

		return $parsed;
	}

	/**
	 * Decode a JSON-encoded prompt column (as stored) to an array.
	 *
	 * get_by_timeline() returns raw DB rows, so attachments/placeholders arrive as JSON
	 * strings. create_prompt() re-encodes them with wp_json_encode(), so passing the raw
	 * string straight through would double-encode it (OOS-2E-403) — the cloned row stores
	 * "[]" and the attachments silently vanish. Decode here so exactly one encode happens.
	 *
	 * @param mixed $value Raw stored value (JSON string, array, or null).
	 * @return array Decoded array; empty on malformed or empty input.
	 */
	private function decode_json_array( $value ): array {
		if ( is_array( $value ) ) {
			return $value;
		}
		if ( ! is_string( $value ) || '' === $value ) {
			return [];
		}
		$decoded = json_decode( $value, true );
		return is_array( $decoded ) ? $decoded : [];
	}

	/**
	 * Get copy preview data showing what will be copied.
	 *
	 * Returns only what the copy dialog reads (PERF-25, owner ruling R7): the stats and, per
	 * prompt, whether its newest approved edit differs from the live text, whether that edit
	 * will be used, and the prompt's id, week and subject. No prompt body leaves the server.
	 *
	 * `breaks` lists the source's break periods at the dates the copy would give them for the chosen
	 * New Start Date (K2); it is empty until a start date is given.
	 *
	 * @param int    $source_timeline_id Source timeline ID.
	 * @param bool   $include_approved_edits Include approved edits.
	 * @param string $start_date The New Start Date the admin chose; '' when none yet.
	 * @return array{}|array{prompts: list<array{edit_differs_from_current: bool, has_approved_edit: bool, original: array{id: mixed, week_number: mixed, subject: mixed}}>, stats: array<string, int>, breaks: list<array{name: string, start_date: string, end_date: string}>}
	 *               Empty when the source timeline does not exist.
	 */
	public function get_copy_preview( int $source_timeline_id, bool $include_approved_edits = false, string $start_date = '' ): array {
		$timeline = $this->timeline_repo->get_by_id( $source_timeline_id );

		if ( ! $timeline ) {
			return [];
		}

		$prompts = $this->prompt_repo->get_by_timeline( $source_timeline_id );
		$preview = [
			'prompts' => [],
			'breaks'  => $this->moved_breaks_for_preview( $timeline, $start_date ),
			'stats'   => [
				'total_prompts'                => count( $prompts ),
				'with_approved_edits'          => 0,
				'edits_differing_from_current' => 0,
				'student_prompts'              => 0,
				'trainer_prompts'              => 0,
				'both_prompts'                 => 0,
			],
		];

		// The newest approved edit of every prompt, in one read.
		$latest_edits = $this->edit_service->get_latest_approved_edits_for_prompts( array_column( $prompts, 'id' ) );

		foreach ( $prompts as $prompt ) {
			$prompt_preview = [
				'edit_differs_from_current' => false,
				'has_approved_edit'         => false,
				'original'                  => [
					'id'          => $prompt['id'],
					'week_number' => $prompt['week_number'],
					'subject'     => $prompt['subject'],
				],
			];

			$edit = $latest_edits[ (int) $prompt['id'] ] ?? null;
			if ( null !== $edit ) {
				// The text the copy would carry if the suggestion were used.
				$edit_subject = $edit['suggested_subject'] ?? $prompt['subject'];
				$edit_body    = $edit['suggested_body'] ?? $prompt['body'];

				// D3-01: reported whether or not the option is on, so the admin can see what turning it on
				// would change. A suggestion that is already the live text is not a difference.
				if ( $edit_subject !== $prompt['subject'] || $edit_body !== $prompt['body'] ) {
					$prompt_preview['edit_differs_from_current'] = true;
					++$preview['stats']['edits_differing_from_current'];
				}

				if ( $include_approved_edits ) {
					$prompt_preview['has_approved_edit'] = true;
					++$preview['stats']['with_approved_edits'];
				}
			}

			// Count by audience.
			if ( 'student' === $prompt['audience'] ) {
				++$preview['stats']['student_prompts'];
			} elseif ( 'trainer' === $prompt['audience'] ) {
				++$preview['stats']['trainer_prompts'];
			} elseif ( 'both' === $prompt['audience'] ) {
				++$preview['stats']['both_prompts'];
			}

			$preview['prompts'][] = $prompt_preview;
		}

		return $preview;
	}

	/**
	 * Get timelines that can be copied (from other courses).
	 *
	 * @param int $target_course_id Target course ID.
	 */
	public function get_copyable_timelines( int $target_course_id ): array {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin tables; list refreshed per request for the clone UI.
		global $wpdb;

		// Only the active provider's timelines: course ids are unique only within one provider, so
		// another provider's course N would otherwise pass the existence filter below as course N.
		// NOTE: course names are resolved through the provider below — NOT via a
		// wp_posts JOIN, which is wrong under Native (course_id is a dthub_classes
		// row id, not a post id, so the old JOIN produced NULL course names).
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT t.*, COUNT(p.id) as prompt_count
            FROM %i t
            LEFT JOIN %i p ON t.id = p.timeline_id
            WHERE t.course_id != %d
            AND t.provider = %s
            GROUP BY t.id
            ORDER BY t.start_date DESC',
				$wpdb->prefix . 'dhcc_timelines',
				$wpdb->prefix . 'dhcc_prompts',
				$target_course_id,
				TimelineRepository::scoped_provider_id()
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! is_array( $rows ) ) {
			return [];
		}

		// Drop timelines whose course no longer resolves (deleted/unavailable): they
		// would surface as an "Unknown course" copy source. Filter only — never delete.
		// One existence lookup per distinct course id.
		$exists = [];
		foreach ( $rows as $row ) {
			$cid = (int) ( $row['course_id'] ?? 0 );
			if ( ! isset( $exists[ $cid ] ) ) {
				$exists[ $cid ] = CourseHelper::exists( $cid );
			}
		}
		$rows = array_values(
			array_filter(
				$rows,
				static function ( array $row ) use ( $exists ): bool {
					return $exists[ (int) ( $row['course_id'] ?? 0 ) ];
				}
			)
		);

		// Normalize to the shape the clone UI consumes ({id,type,start,end,...}) and
		// resolve course_name provider-side. ARRAY_A returns all columns as strings,
		// so cast the numeric fields the JS compares with `===`.
		return array_map(
			static function ( array $row ): array {
				$course_id = (int) ( $row['course_id'] ?? 0 );
				return [
					'id'           => (int) ( $row['id'] ?? 0 ),
					'course_id'    => $course_id,
					'course_name'  => CourseHelper::name( $course_id ),
					'type'         => (string) ( $row['timeline_type'] ?? 'fixed' ),
					'start'        => (string) ( $row['start_date'] ?? '' ),
					'end'          => (string) ( $row['end_date'] ?? '' ),
					'prompt_count' => (int) ( $row['prompt_count'] ?? 0 ),
				];
			},
			$rows
		);
	}
}
