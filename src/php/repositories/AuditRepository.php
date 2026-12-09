<?php
/**
 * Repository for audit log persistence and retrieval.
 * Handles all database operations for audit trail tracking.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Audit repository.
 */
final class AuditRepository {

	/**
	 * Audit log table name
	 *
	 * @var string
	 */
	private string $table_name;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->table_name = DatabaseHelper::sanitize_table_name( DatabaseHelper::get_audit_log_table() );
	}

	/**
	 * Create an audit log entry
	 *
	 * @param array $data Log data.
	 * @return int Log ID.
	 */
	public function create_log( array $data ): int {
		$normalized = [
			'user_id'     => absint( $data['user_id'] ?? get_current_user_id() ),
			'action'      => sanitize_key( $data['action'] ),
			'entity_type' => sanitize_key( $data['entity_type'] ),
			'entity_id'   => absint( $data['entity_id'] ),
			'metadata'    => is_string( $data['metadata'] ?? '' ) ? $data['metadata'] : wp_json_encode( $data['metadata'] ?? [] ),
			'created_at'  => $data['created_at'] ?? DateHelper::get_current_mysql(),
		];

		$formats = [ '%d', '%s', '%s', '%d', '%s', '%s' ];

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom plugin table write; not available via WP_Query.
		$result = $wpdb->insert( $this->table_name, $normalized, $formats );

		if ( false === $result ) {
			Logger::log_database_error(
				'INSERT audit log',
				$wpdb->last_error
			);
			return 0;
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Get audit logs with optional filters
	 *
	 * @param array $args Query arguments.
	 * @return array Array of log entries.
	 */
	public function get_logs( array $args = [] ): array {
		$defaults = [
			'entity_type' => null,
			'entity_id'   => null,
			'user_id'     => null,
			'action'      => null,
			'limit'       => 50,
			'offset'      => 0,
			'order_by'    => 'created_at',
			'order'       => 'DESC',
		];

		$args = wp_parse_args( $args, $defaults );

		$allowed_order_by = [ 'id', 'created_at', 'action', 'entity_type', 'entity_id', 'user_id' ];
		$order_by_column  = in_array( $args['order_by'], $allowed_order_by, true ) ? $args['order_by'] : 'created_at';
		$limit            = absint( $args['limit'] );
		$offset           = absint( $args['offset'] );

		// Each filter is a fixed `(<on> = 0 OR column = value)` term: a filter that is off binds 0 and
		// the term is true for every row, a filter that is on binds 1 and the term is the column test.
		// The statement is therefore one literal with a fixed placeholder list, whatever filters are set.
		$has_type   = (bool) $args['entity_type'];
		$has_entity = (bool) $args['entity_id'];
		$has_user   = (bool) $args['user_id'];
		$has_action = (bool) $args['action'];

		$order_direction = 'ASC' === strtoupper( (string) $args['order'] ) ? 'ASC' : 'DESC';

		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table read; table and ORDER BY column bound via %i, every filter value and the paging via placeholders; the only concatenated fragment is the ASC/DESC direction, one of two literals, with id as a literal tie-break; caching at the service layer.
		$result = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i
				WHERE (%d = 0 OR entity_type = %s)
				AND (%d = 0 OR entity_id = %d)
				AND (%d = 0 OR user_id = %d)
				AND (%d = 0 OR action = %s)
				ORDER BY %i ' . $order_direction . ', id ' . $order_direction . ' LIMIT %d OFFSET %d',
				$this->table_name,
				(int) $has_type,
				$has_type ? (string) $args['entity_type'] : '',
				(int) $has_entity,
				$has_entity ? (int) $args['entity_id'] : 0,
				(int) $has_user,
				$has_user ? (int) $args['user_id'] : 0,
				(int) $has_action,
				$has_action ? (string) $args['action'] : '',
				$order_by_column,
				$limit,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return $result;
	}

	/**
	 * Get audit logs count with optional filters
	 *
	 * @param array $args Query arguments.
	 * @return int Count of matching logs.
	 */
	public function get_logs_count( array $args = [] ): int {
		$defaults = [
			'entity_type' => null,
			'entity_id'   => null,
			'user_id'     => null,
			'action'      => null,
		];

		$args = wp_parse_args( $args, $defaults );

		$where   = [ '1=1' ];
		$prepare = [];

		if ( $args['entity_type'] ) {
			$where[]   = 'entity_type = %s';
			$prepare[] = $args['entity_type'];
		}

		if ( $args['entity_id'] ) {
			$where[]   = 'entity_id = %d';
			$prepare[] = $args['entity_id'];
		}

		if ( $args['user_id'] ) {
			$where[]   = 'user_id = %d';
			$prepare[] = $args['user_id'];
		}

		if ( $args['action'] ) {
			$where[]   = 'action = %s';
			$prepare[] = $args['action'];
		}

		$where_clause = implode( ' AND ', $where );
		$sql          = 'SELECT COUNT(*) FROM %i WHERE ' . $where_clause;
		// %i is only expanded inside prepare(), so always prepare (table is the first arg).
		array_unshift( $prepare, $this->table_name );

		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom plugin table read; table bound via %i, values via placeholders; caching at the service layer.
		$count = (int) $wpdb->get_var( $wpdb->prepare( $sql, ...$prepare ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter

		return $count;
	}
}
