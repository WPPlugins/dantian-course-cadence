<?php
/**
 * Send now (1.1.0, S3b, D-35s): a prompt moved into a week whose emails already went out.
 *
 * Moving a prompt never sends it on its own (D-10′). When a move, or a link that moves it, lands
 * in a week that has already gone out, the prompt goes on a short list here. The Overview and the
 * admin digest name each one with **Send now** and **Dismiss**:
 *
 * - Send now sends it to the people in its audience who have not had it. Students go through the
 *   queued pending catch-up send (PendingCatchupJobService, limited to this one prompt, so another
 *   prompt of the week that was dismissed here stays unsent), and trainers
 *   through the manual trainer send (EmailService::send_prompt_to_trainers_now()). Opt-outs and
 *   the per-prompt ledger hold, so a second Send now owes nothing.
 * - Dismiss takes it off the list and sends nothing.
 *
 * A later move takes it off the list (and puts it back if the new week has also gone out). A
 * deleted prompt, or one that has since moved by other means, drops off when the list is read.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/repositories/EmailTrackingRepository.php';

/**
 * The Send now list and its two actions.
 */
final class SendNowService {

	/**
	 * Option: prompt_id => [ 'week' => int, 'timeline_id' => int, 'at' => int ]. Listed in
	 * StoredNames::OPTIONS. Not autoloaded: only the Overview, the digest and a move read it.
	 */
	public const OPTION = 'dhcc_send_now_prompts';

	/**
	 * Most entries kept. The oldest go first; a prompt that drops off can still be sent from the
	 * Pending catch-up list (students) or Email Delivery (trainers).
	 */
	public const MAX_ENTRIES = 100;

	/**
	 * Put a prompt on the list (a move into a week that already went out).
	 *
	 * @param int $prompt_id   Prompt ID.
	 * @param int $timeline_id Its timeline.
	 * @param int $week        The week it now sits in.
	 */
	public static function record( int $prompt_id, int $timeline_id, int $week ): void {
		$entries               = self::raw();
		$entries[ $prompt_id ] = [
			'week'        => $week,
			'timeline_id' => $timeline_id,
			'at'          => time(),
		];
		if ( count( $entries ) > self::MAX_ENTRIES ) {
			uasort( $entries, static fn( array $a, array $b ): int => $a['at'] <=> $b['at'] );
			$entries = array_slice( $entries, -self::MAX_ENTRIES, null, true );
		}
		update_option( self::OPTION, $entries, false );
	}

	/**
	 * Take a prompt off the list.
	 *
	 * @param int $prompt_id Prompt ID.
	 * @return bool Whether it was on the list.
	 */
	public static function forget( int $prompt_id ): bool {
		$entries = self::raw();
		if ( ! isset( $entries[ $prompt_id ] ) ) {
			return false;
		}
		unset( $entries[ $prompt_id ] );
		if ( [] === $entries ) {
			delete_option( self::OPTION );
		} else {
			update_option( self::OPTION, $entries, false );
		}
		return true;
	}

	/**
	 * The stored list, shape-checked.
	 *
	 * @return array<int, array{week:int, timeline_id:int, at:int}>
	 */
	private static function raw(): array {
		$out = [];
		foreach ( (array) get_option( self::OPTION, [] ) as $prompt_id => $entry ) {
			if ( (int) $prompt_id > 0 && is_array( $entry ) ) {
				$out[ (int) $prompt_id ] = [
					'week'        => (int) ( $entry['week'] ?? 0 ),
					'timeline_id' => (int) ( $entry['timeline_id'] ?? 0 ),
					'at'          => (int) ( $entry['at'] ?? 0 ),
				];
			}
		}
		return $out;
	}

	/**
	 * The list as it stands: each prompt that still exists in the week it was moved to, with its
	 * course and who is still owed it. Entries that no longer hold are dropped from the option.
	 *
	 * @return array<int, array{prompt_id:int, subject:string, week:int, audience:string, timeline_id:int, course_id:int, course_name:string, students:int, trainers:int}>
	 *         Newest first.
	 */
	public function entries(): array {
		$raw = self::raw();
		$out = [];
		uasort( $raw, static fn( array $a, array $b ): int => $b['at'] <=> $a['at'] );
		foreach ( $raw as $prompt_id => $entry ) {
			$row = $this->resolve( $prompt_id, $entry );
			if ( null === $row ) {
				// Re-read and remove just this key, so a record() made meanwhile is kept.
				self::forget( $prompt_id );
				continue;
			}
			$owed            = $this->owed( $row['prompt'], $row['course_id'] );
			$row['students'] = count( $owed['students'] );
			$row['trainers'] = count( $owed['trainers'] );
			unset( $row['prompt'] );
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * One list entry checked against the prompt as it is now: it still exists, in the week and
	 * timeline it was moved to, its course still resolves, and that week has gone out. A timeline
	 * given a break, moved later or switched to Rolling since the move sends the week itself.
	 *
	 * @param int                                      $prompt_id Prompt ID.
	 * @param array{week:int, timeline_id:int, at:int} $entry     The stored entry.
	 * @return array{prompt_id:int, subject:string, week:int, audience:string, timeline_id:int, course_id:int, course_name:string, prompt:array}|null
	 *         Null when the entry no longer holds.
	 */
	private function resolve( int $prompt_id, array $entry ): ?array {
		$prompts  = new PromptService();
		$prompt   = $prompts->get_prompt_by_id( $prompt_id );
		$timeline = $prompt ? ( new TimelineService() )->get_timeline_by_id( (int) $prompt['timeline_id'] ) : null;
		if ( ! $prompt || ! $timeline || (int) $prompt['week_number'] !== $entry['week'] || (int) $prompt['timeline_id'] !== $entry['timeline_id'] ) {
			return null;
		}
		if ( ! $prompts->week_has_gone_out( $entry['timeline_id'], $entry['week'] ) ) {
			return null;
		}
		$course_id = (int) $timeline['course_id'];
		$course    = CourseRef::resolve( $course_id );
		if ( null === $course ) {
			return null;
		}
		return [
			'prompt_id'   => $prompt_id,
			'subject'     => (string) $prompt['subject'],
			'week'        => $entry['week'],
			'audience'    => (string) $prompt['audience'],
			'timeline_id' => $entry['timeline_id'],
			'course_id'   => $course_id,
			'course_name' => (string) $course->post_title,
			'prompt'      => $prompt,
		];
	}

	/**
	 * Who in the prompt's audience has not had it: students (enrolled, not an instructor, not
	 * opted out of the course's email) and trainers (the course's instructors, not opted out of
	 * the weekly trainer guidance). "Had it" is the ledger's received predicate, so a waived
	 * delivery counts as had.
	 *
	 * @param array $prompt    Prompt row.
	 * @param int   $course_id Its course.
	 * @return array{students:int[], trainers:int[]}
	 */
	public function owed( array $prompt, int $course_id ): array {
		$email    = new EmailService();
		$audience = (string) $prompt['audience'];
		$students = in_array( $audience, [ 'student', 'both' ], true ) ? $email->get_student_recipients( $course_id ) : [];
		$trainers = [];
		if ( in_array( $audience, [ 'trainer', 'both' ], true ) ) {
			$trainers = array_values(
				array_filter(
					$email->get_users_for_course( $course_id, 'trainer' ),
					static fn( int $uid ): bool => ! EmailPrefsAjaxHandler::is_trainer_opted_out( $uid, EmailPrefsAjaxHandler::TRAINER_WEEKLY_GUIDANCE )
				)
			);
		}
		$everyone = array_values( array_unique( array_merge( $students, $trainers ) ) );
		if ( [] === $everyone ) {
			return [
				'students' => [],
				'trainers' => [],
			];
		}
		$received = ( new EmailTrackingRepository() )->get_received_prompts_map( $course_id, (int) $prompt['week_number'], [ $prompt ], $everyone );
		$lacks    = static fn( int $uid ): bool => empty( $received[ $uid ][ (int) $prompt['id'] ] );
		return [
			'students' => array_values( array_filter( $students, $lacks ) ),
			'trainers' => array_values( array_filter( $trainers, $lacks ) ),
		];
	}

	/**
	 * Send the prompt now to the people in its audience who have not had it, then take it off the
	 * list. The caller has checked the user is an administrator.
	 *
	 * @param int $prompt_id Prompt ID.
	 * @return array{students_queued:int, trainers_sent:int, trainers_failed:int, job_id:string}|string
	 *         The outcome, or an error code: not_listed | not_active_timeline | catchup_running |
	 *         dispatch_running.
	 */
	public function send( int $prompt_id ) {
		$stored = self::raw()[ $prompt_id ] ?? null;
		$listed = null !== $stored ? $this->resolve( $prompt_id, $stored ) : null;
		if ( null === $listed ) {
			if ( null !== $stored ) {
				self::forget( $prompt_id );
			}
			return 'not_listed';
		}
		$course_id = $listed['course_id'];
		$active    = ( new TimelineService() )->get_active_timeline( $course_id );
		// The catch-up send works on the course's active timeline; a prompt on another one cannot go
		// through it.
		if ( ! is_array( $active ) || (int) $active['id'] !== $listed['timeline_id'] ) {
			return 'not_active_timeline';
		}

		// Nothing goes out while a weekly run is sending (a pass holds the lock or a capped run
		// waits for its next pass): it may be sending this very week.
		if ( EmailService::dispatch_in_progress() ) {
			return 'dispatch_running';
		}

		$prompt = $listed['prompt'];
		$owed   = $this->owed( $prompt, $course_id );

		// Trainers first, sent here and recorded in the ledger: if the dispatch lock is held nothing
		// has been sent yet. Then the students are queued; if a catch-up is already running for the
		// course the entry stays, and a second Send now owes only the students.
		$trainers = [
			'sent'   => 0,
			'failed' => 0,
		];
		if ( [] !== $owed['trainers'] ) {
			$result = ( new EmailService() )->send_prompt_to_trainers_now( $prompt, $course_id, $owed['trainers'] );
			if ( null === $result ) {
				return 'dispatch_running';
			}
			$trainers = $result;
		}

		$job_id = '';
		if ( [] !== $owed['students'] ) {
			require_once DHCC_PLUGIN_DIR . '/src/php/services/PendingCatchupJobService.php';
			$selection = array_fill_keys( $owed['students'], [ $listed['week'] ] );
			$queued    = ( new PendingCatchupJobService() )->queue( $course_id, $selection, $prompt_id );
			// A live job for the course is returned instead of ours, without our students in it.
			if ( null === $queued || ! empty( $queued['existing'] ) ) {
				if ( $trainers['sent'] + $trainers['failed'] > 0 ) {
					// The trainer half went out; the log records it, and the entry stays for the students.
					$this->audit(
						'dhcc_prompt_send_now',
						$prompt_id,
						[
							'timeline_id'     => $listed['timeline_id'],
							'week_number'     => $listed['week'],
							'students_queued' => 0,
							'trainers_sent'   => $trainers['sent'],
							'trainers_failed' => $trainers['failed'],
						]
					);
				}
				return 'catchup_running';
			}
			$job_id = (string) $queued['job']['id'];
		}

		self::forget( $prompt_id );
		$this->audit(
			'dhcc_prompt_send_now',
			$prompt_id,
			[
				'timeline_id'     => $listed['timeline_id'],
				'week_number'     => $listed['week'],
				'students_queued' => count( $owed['students'] ),
				'trainers_sent'   => $trainers['sent'],
				'trainers_failed' => $trainers['failed'],
			]
		);
		return [
			'students_queued' => count( $owed['students'] ),
			'trainers_sent'   => $trainers['sent'],
			'trainers_failed' => $trainers['failed'],
			'job_id'          => $job_id,
		];
	}

	/**
	 * Take the prompt off the list without sending it.
	 *
	 * @param int $prompt_id Prompt ID.
	 * @return bool Whether it was listed.
	 */
	public function dismiss( int $prompt_id ): bool {
		$entry = self::raw()[ $prompt_id ] ?? null;
		if ( null === $entry || ! self::forget( $prompt_id ) ) {
			return false;
		}
		$this->audit(
			'dhcc_prompt_send_now_dismissed',
			$prompt_id,
			[
				'timeline_id' => $entry['timeline_id'],
				'week_number' => $entry['week'],
			]
		);
		return true;
	}

	/**
	 * Record an audit-log entry.
	 *
	 * @param string $action    Action.
	 * @param int    $prompt_id Prompt ID.
	 * @param array  $metadata  Context.
	 */
	private function audit( string $action, int $prompt_id, array $metadata ): void {
		require_once DHCC_PLUGIN_DIR . '/src/php/services/AuditService.php';
		( new AuditService() )->log( $action, 'prompt', $prompt_id, $metadata, get_current_user_id() );
	}
}
