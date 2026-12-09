<?php
/**
 * Efficient batch loading of user data.
 *
 * Provides utilities to load multiple users in a single query,
 * eliminating N+1 query patterns in email dispatch and other operations.
 *
 * @package    Tutor_Learning_Guidance
 * @subpackage Helpers
 * @since      1.0.0
 * @param array $user_ids User IDs.
 */

namespace DantianCourseCadence;

use WP_User_Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * User batch loader utility class.
 *
 * @since 1.0.0
 */
final class UserBatchLoader {

	/**
	 * Load multiple users in single query.
	 *
	 * Returns a map of user_id => WP_User object for efficient O(1) lookup.
	 * Filters out invalid IDs and removes duplicates automatically.
	 *
	 * @since 1.0.0
	 *
	 * @param array $user_ids Array of user IDs to load.
	 * @return array Map of user_id => WP_User object.
	 */
	public static function load_users( array $user_ids ): array {
		if ( empty( $user_ids ) ) {
			return [];
		}

		// Remove duplicates and filter invalid IDs.
		$user_ids = array_unique( array_filter( array_map( 'absint', $user_ids ) ) );

		if ( empty( $user_ids ) ) {
			return [];
		}

		// Use WP_User_Query for batch loading. 'blog_id' => 0 lifts the default
		// current-site scope: this is an ID lookup, so on multisite a network
		// user with no role on this site must still resolve.
		$query = new WP_User_Query(
			[
				'include' => $user_ids,
				'fields'  => 'all', // Load all user fields.
				'blog_id' => 0,
				'number'  => count( $user_ids ),
			]
		);

		$users = $query->get_results();

		// Create map for O(1) lookup.
		$user_map = [];
		foreach ( $users as $user ) {
			$user_map[ $user->ID ] = $user;
		}

		return $user_map;
	}

	/**
	 * Load users with only the minimal scalar field set (lighter query).
	 *
	 * Returns a map of user_id => stdClass with the fixed minimal columns
	 * (ID, user_login, user_email, display_name, user_registered). This is
	 * more efficient than loading full WP_User objects when only a few
	 * fields are needed (e.g., email, display name for email dispatch).
	 * The field list is fixed — callers always receive the full minimal set
	 * rather than a per-call projection.
	 *
	 * @since 1.0.0
	 *
	 * @param array $user_ids Array of user IDs to load.
	 * @return array Map of user_id => stdClass with the minimal field set.
	 */
	public static function load_users_minimal( array $user_ids ): array {
		if ( empty( $user_ids ) ) {
			return [];
		}

		// Remove duplicates and filter invalid IDs.
		$user_ids = array_unique( array_filter( array_map( 'absint', $user_ids ) ) );

		if ( empty( $user_ids ) ) {
			return [];
		}

		// Core's user query with a field projection: a stdClass row per user.
		// 'blog_id' => 0 keeps the lookup network-wide, so on multisite a
		// recipient with no role on the current site is not dropped from
		// dispatch.
		$query = new WP_User_Query(
			[
				'include'     => $user_ids,
				'fields'      => [ 'ID', 'user_login', 'user_email', 'display_name', 'user_registered' ],
				'blog_id'     => 0,
				'number'      => count( $user_ids ),
				'count_total' => false,
				'orderby'     => 'include',
			]
		);

		$users = $query->get_results();

		// Create map for O(1) lookup.
		$user_map = [];
		foreach ( $users as $user ) {
			$user_map[ $user->ID ] = $user;
		}

		return $user_map;
	}
}
