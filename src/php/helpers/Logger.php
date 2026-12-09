<?php
/**
 * Logger Helper
 *
 * Centralized logging for the plugin with consistent formatting.
 *
 * @package DantianCourseCadence
 * @param string $message Message.
 * @param array $context Context.
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Logger
 */
final class Logger {
	/**
	 * Log prefix
	 */
	private const LOG_PREFIX = '[DCC]';

	/**
	 * Log levels
	 */
	private const LEVEL_ERROR   = 'ERROR';
	private const LEVEL_WARNING = 'WARNING';
	private const LEVEL_INFO    = 'INFO';
	private const LEVEL_DEBUG   = 'DEBUG';

	/**
	 * Log an error message
	 *
	 * @param string $message Error message.
	 * @param array  $context Optional context data.
	 * @return void
	 */
	public static function log_error( string $message, array $context = [] ): void {
		self::log( self::LEVEL_ERROR, $message, $context );
	}

	/**
	 * Log a warning message
	 *
	 * @param string $message Warning message.
	 * @param array  $context Optional context data.
	 * @return void
	 */
	public static function log_warning( string $message, array $context = [] ): void {
		self::log( self::LEVEL_WARNING, $message, $context );
	}

	/**
	 * Log an info message
	 *
	 * @param string $message Info message.
	 * @param array  $context Optional context data.
	 * @return void
	 */
	public static function log_info( string $message, array $context = [] ): void {
		if ( ! self::should_log_info() ) {
			return;
		}

		self::log( self::LEVEL_INFO, $message, $context );
	}

	/**
	 * Log a debug message
	 *
	 * @param string $message Debug message.
	 * @param array  $context Optional context data.
	 * @return void
	 */
	public static function log_debug( string $message, array $context = [] ): void {
		if ( ! self::should_log_debug() ) {
			return;
		}

		self::log( self::LEVEL_DEBUG, $message, $context );
	}

	/**
	 * Core logging method
	 *
	 * @param string $level Log level.
	 * @param string $message Log message.
	 * @param array  $context Context data.
	 * @return void
	 */
	private static function log( string $level, string $message, array $context = [] ): void {
		if ( ! self::is_logging_enabled() ) {
			return;
		}

		// Redact once, before either sink: the debug notice and the log_entry action
		// below both receive only the redacted values.
		$message = self::redact_pii( $message );
		$context = self::redact_context( $context );

		$formatted_message = self::format_message( $level, $message, $context );

		// Core's debug sink (WP 6.4+): a user notice that lands in debug.log. This point is only
		// reached when is_logging_enabled() is true, i.e. WP_DEBUG and WP_DEBUG_LOG are both on,
		// so a production site never runs it.
		wp_trigger_error( __METHOD__, $formatted_message, E_USER_NOTICE );

		/**
		 * Fires after a log entry is written
		 *
		 * @param string $level Log level.
		 * @param string $message Log message.
		 * @param array  $context Context data.
		 */
		do_action( 'dantian_course_cadence_log_entry', $level, $message, $context );
	}

	/**
	 * Format log message
	 *
	 * @param string $level Log level.
	 * @param string $message Log message, already redacted.
	 * @param array  $context Context data, already redacted.
	 * @return string Formatted message.
	 */
	private static function format_message( string $level, string $message, array $context ): string {
		$formatted = sprintf( '%s [%s] %s', self::LOG_PREFIX, $level, $message );

		if ( ! empty( $context ) ) {
			$formatted .= ' - Context: ' . wp_json_encode( $context );
		}

		return $formatted;
	}

	/**
	 * Mask email addresses in a log message or context value.
	 *
	 * Defence-in-depth: even with WP_DEBUG_LOG enabled, no email address reaches
	 * the debug log or a log_entry listener in clear text (e.g. "jane@example.com"
	 * becomes "j***@example.com"). log() applies it to the message and, through
	 * redact_context(), to every string in the context.
	 *
	 * @param string $text Message or context string.
	 * @return string Text with email addresses masked.
	 */
	private static function redact_pii( string $text ): string {
		return (string) preg_replace(
			'/([A-Za-z0-9._%+-])[A-Za-z0-9._%+-]*(@[A-Za-z0-9.-]+\.[A-Za-z]{2,})/',
			'$1***$2',
			$text
		);
	}

	/**
	 * Mask personal-identifier values in a log context array before it is encoded.
	 *
	 * PRIV-O2 defence-in-depth: the email regex in redact_pii() is a denylist that
	 * only catches addresses. Today's call-sites pass IDs (not names), but a future
	 * one passing a display name / login under a known personal-identifier key would
	 * not be masked. This complements the email regex by masking the value of any
	 * context key that names a person (recursively), turning "Jane Doe" into "J***".
	 * Every other string leaf still goes through redact_pii(), so an address in an
	 * unrelated key (an error text, a query) is masked too.
	 *
	 * @param array $context Log context.
	 * @return array Context with personal-identifier values masked.
	 */
	private static function redact_context( array $context ): array {
		static $sensitive = [ 'display_name', 'first_name', 'last_name', 'full_name', 'email', 'user_email', 'user_login', 'ip', 'ip_address' ];

		foreach ( $context as $key => $value ) {
			if ( is_array( $value ) ) {
				$context[ $key ] = self::redact_context( $value );
			} elseif ( is_string( $value ) && '' !== $value && in_array( strtolower( (string) $key ), $sensitive, true ) ) {
				$first           = function_exists( 'mb_substr' ) ? mb_substr( $value, 0, 1 ) : substr( $value, 0, 1 );
				$context[ $key ] = $first . '***';
			} elseif ( is_string( $value ) ) {
				$context[ $key ] = self::redact_pii( $value );
			}
		}

		return $context;
	}

	/**
	 * Check if logging is enabled
	 *
	 * True only when both WP_DEBUG and WP_DEBUG_LOG are defined and on, which is what makes
	 * core's debug sink write to debug.log. The info and debug levels are additionally gated
	 * by their own filters (should_log_info() / should_log_debug()), which default to the DHCC_DEBUG
	 * constant; errors and warnings are not.
	 * Whether the notice is also shown on screen follows the site's WP_DEBUG_DISPLAY, like any
	 * core notice.
	 *
	 * @return bool True if logging is enabled.
	 */
	private static function is_logging_enabled(): bool {
		return defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG;
	}

	/**
	 * Check if info logging should be enabled
	 *
	 * Opt-in: a site that turns on WP_DEBUG for its own reasons does not get the plugin's
	 * informational lines as PHP notices. Define DHCC_DEBUG to receive them.
	 *
	 * @return bool True if info logging is enabled.
	 */
	private static function should_log_info(): bool {
		/**
		 * Filter whether to log info level messages
		 *
		 * @param bool $should_log Default is true only when DHCC_DEBUG is defined true.
		 */
		return apply_filters( 'dantian_course_cadence_log_info', defined( 'DHCC_DEBUG' ) && DHCC_DEBUG );
	}

	/**
	 * Check if debug logging should be enabled
	 *
	 * Opt-in through DHCC_DEBUG, like info logging.
	 *
	 * @return bool True if debug logging is enabled.
	 */
	private static function should_log_debug(): bool {
		/**
		 * Filter whether to log debug level messages
		 *
		 * @param bool $should_log Default is true only when DHCC_DEBUG is defined true.
		 */
		return apply_filters( 'dantian_course_cadence_log_debug', defined( 'DHCC_DEBUG' ) && DHCC_DEBUG );
	}

	/**
	 * Log database query error
	 *
	 * @param string $query Query that failed.
	 * @param string $error Error message.
	 * @return void
	 */
	public static function log_database_error( string $query, string $error ): void {
		self::log_error(
			'Database query failed',
			[
				'query' => $query,
				'error' => $error,
			]
		);
	}
}
