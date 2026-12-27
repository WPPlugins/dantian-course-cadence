<?php
/**
 * Native Class Service
 *
 * The one write path for Native classes and their members. Both front ends
 * (the Classes admin page and the dhcc/v1 classes REST routes) call it, so a
 * class write has the same validation, audit trail and enrollment event
 * whichever screen made it. The front ends keep routing, permission checks
 * and the mapping of results to redirects or HTTP responses.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence\Native;

use DantianCourseCadence\AuditService;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Validates, writes and audit-logs Native class and member changes.
 */
final class NativeClassService {

	/**
	 * Audit-log entity type for every Native class write.
	 */
	private const ENTITY = 'class';

	/**
	 * Create a class and log it.
	 *
	 * @param array<string, mixed> $data Class data (see NativeClassRepository::create()).
	 * @return int|WP_Error New class ID, or WP_Error on failure.
	 */
	public function create( array $data ) {
		$result = NativeClassRepository::create( $data );
		if ( is_int( $result ) && $result > 0 ) {
			$this->log( 'created', $result, [ 'label' => sanitize_text_field( (string) ( $data['label'] ?? '' ) ) ] );
		}
		return $result;
	}

	/**
	 * Update a class and log it.
	 *
	 * @param int                  $class_id Class row ID.
	 * @param array<string, mixed> $data     Partial update; only supplied fields are written.
	 * @return true|WP_Error True on success, WP_Error on a refused or failed write.
	 */
	public function update( int $class_id, array $data ) {
		// An UPDATE that matches no row is not a failure to $wpdb, so ask first (DS-04).
		if ( null === NativeClassRepository::find( $class_id ) ) {
			return new WP_Error( 'dhcc_class_not_found', __( 'Class not found.', 'dantian-course-cadence' ), [ 'status' => 404 ] );
		}
		$result = NativeClassRepository::update( $class_id, $data );
		if ( true === $result ) {
			$class = NativeClassRepository::find( $class_id );
			$this->log( 'updated', $class_id, [ 'label' => (string) ( $class['label'] ?? '' ) ] );
			// The edit form can archive or restore too.
			if ( array_key_exists( 'status', $data ) ) {
				self::refresh_catchup_totals();
			}
		}
		return $result;
	}

	/**
	 * Archive or restore a class and log the lifecycle change.
	 *
	 * @param int    $class_id Class row ID.
	 * @param string $status   NativeClassRepository::STATUS_ARCHIVED or STATUS_ACTIVE.
	 * @return bool True when the class exists and the status was written.
	 */
	public function set_status( int $class_id, string $status ): bool {
		$class = NativeClassRepository::find( $class_id );
		if ( null === $class ) {
			return false;
		}
		if ( true !== NativeClassRepository::update( $class_id, [ 'status' => $status ] ) ) {
			return false;
		}
		self::refresh_catchup_totals();
		$archive = NativeClassRepository::STATUS_ARCHIVED === NativeClassRepository::normalise_status( $status );
		$this->log( $archive ? 'archived' : 'restored', $class_id, [ 'label' => (string) $class['label'] ] );
		return true;
	}

	/**
	 * Permanently delete a class and everything that belongs to it, and log the delete.
	 *
	 * Removes each of the class's timelines through the transactional
	 * TimelineService::delete_timeline() cascade (prompts, versions and pending
	 * edits go with it; delivery rows are deliberately kept), then its members,
	 * then the class row. If any timeline cannot be removed the class row is
	 * left in place so nothing is orphaned.
	 *
	 * @param int $class_id Class row ID.
	 * @return array{members:int,timelines:int,prompts:int,failed:bool}|WP_Error Counts of what was
	 *         removed (`failed` when part of it could not be), or WP_Error `dhcc_class_not_found`.
	 */
	public function delete( int $class_id ) {
		$class = NativeClassRepository::find( $class_id );
		if ( null === $class ) {
			return new WP_Error( 'dhcc_class_not_found', __( 'Class not found.', 'dantian-course-cadence' ), [ 'status' => 404 ] );
		}
		$counts = self::delete_class_and_content( $class_id );
		if ( ! $counts['failed'] ) {
			$this->log(
				'deleted',
				$class_id,
				[
					'label'             => (string) $class['label'],
					'members_removed'   => $counts['members'],
					'timelines_removed' => $counts['timelines'],
					'prompts_removed'   => $counts['prompts'],
				]
			);
		}
		return $counts;
	}

	/**
	 * Add a member to a class; a new student enrollment is announced and every new membership logged.
	 *
	 * Re-adding an existing member is a success that changes nothing: no event, no audit row.
	 *
	 * @param int    $class_id   Class row ID.
	 * @param int    $student_id WP user ID.
	 * @param string $role       'student' or 'instructor'.
	 * @return int|WP_Error 1 when the membership was created, 0 when it already existed;
	 *                      WP_Error `dhcc_class_not_found` or `dhcc_user_not_found` (404), or a failed write.
	 */
	public function add_member( int $class_id, int $student_id, string $role = 'student' ) {
		$role = 'instructor' === $role ? 'instructor' : 'student';

		if ( null === NativeClassRepository::find( $class_id ) ) {
			return new WP_Error( 'dhcc_class_not_found', __( 'Class not found.', 'dantian-course-cadence' ), [ 'status' => 404 ] );
		}

		// A network user who is not on this site reads exactly as a missing one (no existence oracle).
		if ( $student_id <= 0 || ! get_userdata( $student_id ) || ! is_user_member_of_blog( $student_id ) ) {
			return new WP_Error( 'dhcc_user_not_found', __( 'User not found.', 'dantian-course-cadence' ), [ 'status' => 404 ] );
		}

		$inserted = NativeClassRepository::add_member( $class_id, $student_id, $role );
		if ( false === $inserted ) {
			return new WP_Error( 'dhcc_member_add_failed', __( 'Could not add the member to the class.', 'dantian-course-cadence' ), [ 'status' => 500 ] );
		}
		if ( 0 === $inserted ) {
			return 0;
		}

		if ( 'student' === $role ) {
			do_action( 'dantian_course_cadence_enrollment_created', $class_id, $student_id );
		}
		$this->log(
			'member_added',
			$class_id,
			[
				'student_id' => $student_id,
				'role'       => $role,
			]
		);
		return $inserted;
	}

	/**
	 * Remove a member from a class and log it when a membership was removed.
	 *
	 * @param int         $class_id   Class row ID.
	 * @param int         $student_id WP user ID.
	 * @param string|null $role       Optional. 'student' or 'instructor'; null removes every role.
	 * @return int|false Memberships removed (0 when the person was not a member), or false on failure.
	 */
	public function remove_member( int $class_id, int $student_id, ?string $role = null ): int|false {
		$removed = NativeClassRepository::remove_member( $class_id, $student_id, $role );
		if ( false === $removed ) {
			return false;
		}
		if ( $removed > 0 ) {
			self::refresh_catchup_totals();
			$this->log(
				'member_removed',
				$class_id,
				[
					'student_id' => $student_id,
					'role'       => $role ?? 'all',
				]
			);
		}
		return $removed;
	}

	/**
	 * Drop the cached catch-up totals after a write that changes who is behind (DS-01).
	 *
	 * Without this the Overview went on offering "Review & send" for a class that had just been
	 * archived, until the cache expired. A new enrolment drops them through its own event.
	 */
	private static function refresh_catchup_totals(): void {
		require_once DHCC_PLUGIN_DIR . '/src/php/services/PendingCatchupService.php';
		\DantianCourseCadence\PendingCatchupService::invalidate_totals_cache();
	}

	/**
	 * Remove a class's timelines, members and row, without logging.
	 *
	 * @param int $class_id Class row ID.
	 * @return array{members:int,timelines:int,prompts:int,failed:bool} Counts of what was removed.
	 */
	public static function delete_class_and_content( int $class_id ): array {
		$counts = [
			'members'   => 0,
			'timelines' => 0,
			'prompts'   => 0,
			'failed'    => false,
		];
		if ( $class_id <= 0 ) {
			return $counts;
		}

		// Before the cascade: a delete that stops part way has still changed who is behind.
		self::refresh_catchup_totals();

		require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/repositories/PromptRepository.php';
		$timeline_service = new \DantianCourseCadence\TimelineService();
		$prompt_repo      = new \DantianCourseCadence\PromptRepository();

		foreach ( $timeline_service->get_course_timelines( $class_id ) as $timeline ) {
			$timeline_id  = (int) $timeline['id'];
			$prompt_total = count( $prompt_repo->get_ids_by_timeline( $timeline_id ) );
			if ( $timeline_service->delete_timeline( $timeline_id ) ) {
				++$counts['timelines'];
				$counts['prompts'] += $prompt_total;
			} else {
				$counts['failed'] = true;
			}
		}

		if ( $counts['failed'] ) {
			return $counts;
		}

		$members_removed = NativeClassRepository::delete_members_of_class( $class_id );
		if ( false === $members_removed ) {
			// Keep the class row, so its remaining members are never orphaned.
			$counts['failed'] = true;
			return $counts;
		}
		$counts['members'] = $members_removed;

		if ( ! NativeClassRepository::delete_class_row( $class_id ) ) {
			$counts['failed'] = true;
		}
		return $counts;
	}

	/**
	 * Record a Native-class action in the audit log.
	 *
	 * @param string               $action   created | updated | archived | restored | deleted | member_added | member_removed.
	 * @param int                  $class_id Class row ID.
	 * @param array<string, mixed> $metadata Additional context.
	 */
	private function log( string $action, int $class_id, array $metadata = [] ): void {
		require_once DHCC_PLUGIN_DIR . '/src/php/services/AuditService.php';
		( new AuditService() )->log( $action, self::ENTITY, $class_id, $metadata, get_current_user_id() );
	}
}
