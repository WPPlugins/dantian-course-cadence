<?php
/**
 * Audit Logging Service
 *
 * Comprehensive logging for all user actions and changes.
 *
 * @package DantianCourseCadence
 * @param ?AuditRepository $repository Repository.
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/repositories/AuditRepository.php';

/**
 * Class AuditService
 */
final class AuditService {
	/**
	 * Repository for audit operations
	 *
	 * @var AuditRepository
	 */
	private AuditRepository $repository;

	/**
	 * Constructor with dependency injection
	 *
	 * @param AuditRepository|null $repository Optional repository instance.
	 */
	public function __construct( ?AuditRepository $repository = null ) {
		$this->repository = $repository ?? new AuditRepository();
	}

	/**
	 * Log an action
	 *
	 * @param string $action Action performed, stored as-is and matched exactly by the audit-log filters. Live writers use the past-tense slugs created, updated, deleted, suggested, approved, rejected, copied, dhcc_week_inserted, dhcc_prompt_moved, dhcc_catchup_dismissed, dhcc_catchup_restored.
	 * @param string $entity_type Entity type: timeline, prompt, prompt_edit, class, or course.
	 * @param int    $entity_id Entity ID.
	 * @param array  $metadata Additional metadata.
	 * @param int    $user_id User ID (defaults to current user).
	 * @return int|false Log entry ID or false on failure.
	 */
	public function log( string $action, string $entity_type, int $entity_id, array $metadata = [], int $user_id = 0 ): int|false {
		if ( ! $user_id ) {
			$user_id = get_current_user_id();
		}

		$log_id = $this->repository->create_log(
			[
				'user_id'     => $user_id,
				'action'      => $action,
				'entity_type' => $entity_type,
				'entity_id'   => $entity_id,
				'metadata'    => $metadata,
				'created_at'  => DateHelper::get_current_mysql(),
			]
		);

		if ( $log_id ) {
			/**
			 * Fires after an audit log entry is created
			 *
			 * @param int    $log_id Log entry ID.
			 * @param string $action Action performed.
			 * @param string $entity_type Entity type.
			 * @param int    $entity_id Entity ID.
			 * @param array  $metadata Metadata.
			 */
			do_action( 'dantian_course_cadence_audit_log_created', $log_id, $action, $entity_type, $entity_id, $metadata );
		}

		return $log_id ? $log_id : false;
	}

	/**
	 * Get audit logs
	 *
	 * @param array $args Query arguments.
	 * @return array Audit log entries.
	 */
	public function get_logs( array $args = [] ): array {
		$defaults = [
			'entity_type' => '',
			'entity_id'   => 0,
			'user_id'     => 0,
			'action'      => '',
			'limit'       => 50,
			'offset'      => 0,
			'order'       => 'DESC',
		];

		$args = wp_parse_args( $args, $defaults );

		// Clean up empty values.
		if ( empty( $args['entity_type'] ) ) {
			unset( $args['entity_type'] );
		}
		if ( empty( $args['entity_id'] ) ) {
			unset( $args['entity_id'] );
		}
		if ( empty( $args['user_id'] ) ) {
			unset( $args['user_id'] );
		}
		if ( empty( $args['action'] ) ) {
			unset( $args['action'] );
		}

		$results = $this->repository->get_logs( $args );

		// Decode metadata for backward compatibility.
		foreach ( $results as &$result ) {
			if ( isset( $result['metadata'] ) && is_string( $result['metadata'] ) ) {
				$result['metadata'] = json_decode( $result['metadata'], true );
			}
		}

		return $results;
	}

	/**
	 * Get logs count
	 *
	 * @param array $args Query arguments.
	 * @return int Total count.
	 */
	public function get_logs_count( array $args = [] ): int {
		// Clean up empty values.
		if ( empty( $args['entity_type'] ) ) {
			unset( $args['entity_type'] );
		}
		if ( empty( $args['entity_id'] ) ) {
			unset( $args['entity_id'] );
		}
		if ( empty( $args['user_id'] ) ) {
			unset( $args['user_id'] );
		}

		return $this->repository->get_logs_count( $args );
	}
}
