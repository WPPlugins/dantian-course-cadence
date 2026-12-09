<?php
/**
 * Database Helper
 *
 * Centralized management of database table names to avoid hardcoding throughout the codebase.
 *
 * @package DantianCourseCadence
 * @param string $table_name Table name.
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class DatabaseHelper
 */
final class DatabaseHelper {
	/**
	 * Sanitize a table identifier to safe characters only.
	 *
	 * @param string $table_name Raw table name.
	 * @return string Sanitized table name.
	 */
	public static function sanitize_table_name( string $table_name ): string {
		return preg_replace( '/[^A-Za-z0-9_]/', '', $table_name );
	}

	/**
	 * Get timelines table name
	 *
	 * @return string Table name.
	 */
	public static function get_timelines_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'dhcc_timelines';
	}

	/**
	 * Get prompts table name
	 *
	 * @return string Table name.
	 */
	public static function get_prompts_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'dhcc_prompts';
	}

	/**
	 * Get prompt edits table name
	 *
	 * @return string Table name.
	 */
	public static function get_prompt_edits_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'dhcc_prompt_edits';
	}

	/**
	 * Get prompt versions table name
	 *
	 * @return string Table name.
	 */
	public static function get_prompt_versions_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'dhcc_prompt_versions';
	}

	/**
	 * Get audit log table name
	 *
	 * @return string Table name.
	 */
	public static function get_audit_log_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'dhcc_audit_log';
	}

	/**
	 * Get emails sent table name
	 *
	 * @return string Table name.
	 */
	public static function get_emails_sent_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'dhcc_emails_sent';
	}

	/**
	 * Get all plugin table names
	 *
	 * @return array Array of table names.
	 */
	public static function get_all_tables(): array {
		return [
			'timelines'       => self::get_timelines_table(),
			'prompts'         => self::get_prompts_table(),
			'prompt_edits'    => self::get_prompt_edits_table(),
			'prompt_versions' => self::get_prompt_versions_table(),
			'audit_log'       => self::get_audit_log_table(),
			'emails_sent'     => self::get_emails_sent_table(),
		];
	}
}
