<?php
/**
 * Settings sanitization helpers for SettingsService.
 *
 * Holds the register_setting() sanitize callbacks and the default email
 * template factory. Composed into SettingsService; the callbacks resolve
 * against the live instance at hook-fire time.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CronScheduler.php';

/**
 * Settings sanitization trait.
 */
trait SettingsSanitizationTrait {

	/**
	 * Sanitize retain days.
	 *
	 * @param mixed $value Value.
	 */
	public function sanitize_retain_days( $value ): int {
		$days = absint( $value );
		if ( $days < 30 ) {
			$days = 30;
		}
		if ( $days > 3650 ) {
			$days = 3650;
		}
		return $days;
	}

	/**
	 * Sanitize allowed attachment domains.
	 *
	 * @param mixed $value Value.
	 */
	public function sanitize_allowed_attachment_domains( $value ): array {
		if ( is_string( $value ) ) {
			$value = preg_split( "/[\r\n]+/", str_replace( [ "\r\n", "\r", ',' ], "\n", $value ) );
		}

		if ( ! is_array( $value ) ) {
			return [];
		}

		// A nested array (`field[a][]=x`) is not a hostname; drop it before trim() would throw.
		$normalized = array_filter( array_map( 'trim', array_filter( $value, 'is_string' ) ) );
		$normalized = array_map( [ $this, 'sanitize_domain_entry' ], $normalized );
		$normalized = array_filter( $normalized );

		return array_values( array_unique( $normalized ) );
	}

	/**
	 * Sanitize domain entry.
	 *
	 * Entries are matched by host equality / dot-anchored suffix in
	 * BaseRestController, so only a bare hostname is meaningful. Strip any
	 * scheme and path, then reject anything that is not a plausible hostname —
	 * a rejected entry becomes '' and is filtered out by the caller.
	 *
	 * @param string $domain Domain.
	 */
	private function sanitize_domain_entry( string $domain ): string {
		$domain = strtolower( preg_replace( '/^https?:\/\//', '', trim( sanitize_text_field( $domain ) ) ) );
		$parts  = preg_split( '/[\/?#]/', $domain );
		$domain = ltrim( is_array( $parts ) ? $parts[0] : '', '.' );

		return preg_match( '/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/', $domain ) ? $domain : '';
	}

	/**
	 * Sanitize a yes/no checkbox option (hidden-'no'-fallback pattern; UXR-07).
	 *
	 * @param mixed $value Raw value from the settings form.
	 */
	public function sanitize_yes_no( $value ): string {
		return 'yes' === $value ? 'yes' : 'no';
	}

	/**
	 * Sanitize the email consolidation mode against its two legal values.
	 *
	 * @param mixed $value Raw value from the settings form.
	 */
	public function sanitize_email_consolidate( $value ): string {
		return in_array( $value, [ 'consolidated', 'individual' ], true ) ? $value : 'consolidated';
	}

	/**
	 * Sanitize the edit-approval mode; anything unknown fails safe to review.
	 *
	 * @param mixed $value Raw value from the settings form.
	 */
	public function sanitize_edit_approval( $value ): string {
		return 'auto_approve' === $value ? 'auto_approve' : 'require_approval';
	}

	/**
	 * Sanitize the notification recipients selection against its allowlist.
	 *
	 * @param mixed $value Raw value from the settings form.
	 */
	public function sanitize_notification_recipients( $value ): string {
		return in_array( $value, [ 'both', 'admin', 'trainer' ], true ) ? $value : 'both';
	}

	/**
	 * Sanitize the dispatch time to a zero-padded HH:MM (24-hour) value.
	 *
	 * Registered as the `dhcc_email_time` sanitize_callback; the rule itself lives
	 * with the option's reader so the stored shape and every read agree on one
	 * definition (CronScheduler::sanitize_time(), the sibling of sanitize_day()).
	 *
	 * @param mixed $value Raw value from the settings form.
	 */
	public function sanitize_email_time( $value ): string {
		return CronScheduler::sanitize_time( $value );
	}

	/**
	 * Sanitize email template.
	 *
	 * A non-string submission (a nested array in a malformed POST) is not a template: the stored
	 * value is kept, so the request cannot blank or corrupt the saved template. An empty stored
	 * value means "use the built-in template" (EmailService), and stays empty.
	 *
	 * @param mixed $template Template.
	 */
	public function sanitize_email_template( $template ): string {
		if ( ! is_string( $template ) ) {
			return (string) get_option( 'dhcc_email_template', '' );
		}
		return wp_kses_post( $template );
	}

	/**
	 * Get default email template.
	 *
	 * The read-only example shown under the Email Template editor. Placeholder tokens are passed
	 * to sprintf() as arguments, never written into a msgid, so a translation cannot break one.
	 * The footer is added by the email shell, so the example does not carry its own.
	 */
	private function get_default_email_template(): string {
		/* translators: %s: the {first_name} placeholder token; keep it as %s, it is filled in with the recipient's first name when the email is sent. */
		$greeting = sprintf( __( 'Hello %s,', 'dantian-course-cadence' ), '{first_name}' );
		/* translators: %s: the {week_number} placeholder token; keep it as %s, it is filled in with the week number when the email is sent. */
		$week  = sprintf( __( 'Week %s', 'dantian-course-cadence' ), '{week_number}' );
		$intro = sprintf(
			/* translators: 1: the week label, e.g. "Week 3"; 2: the {course_name} placeholder token. Keep both as %1$s and %2$s. */
			__( 'Here is your guidance for %1$s of %2$s:', 'dantian-course-cadence' ),
			'<strong>' . $week . '</strong>',
			'<strong>{course_name}</strong>'
		);

		return '<div style="font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto;">'
			. '<p>' . $greeting . '</p>'
			. '<p>' . $intro . '</p>'
			. '{prompts}'
			. '</div>';
	}
}
