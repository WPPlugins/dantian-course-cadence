<?php
/**
 * Date Helper
 *
 * Centralized date handling, formatting, and timezone management.
 *
 * @package DantianCourseCadence
 * @param mixed $date Date.
 */

namespace DantianCourseCadence;

use DateTime;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class DateHelper
 */
final class DateHelper {
	/**
	 * Days per week constant
	 */
	public const DAYS_PER_WEEK = 7;

	/**
	 * UTC bounds of a site-local calendar week, for querying UTC timestamp columns.
	 *
	 * Takes the site-local Monday date and returns that Monday 00:00 and the
	 * following Monday 00:00 (the +7 days is calendar arithmetic on the local wall
	 * clock, so a DST change inside the week is honoured), each converted to UTC.
	 *
	 * @param string $week_start Site-local Monday, Y-m-d.
	 * @return array{from:string,to:string} UTC 'Y-m-d H:i:s' half-open interval [from, to).
	 */
	public static function local_week_utc_bounds( string $week_start ): array {
		$utc   = new \DateTimeZone( 'UTC' );
		$start = new \DateTimeImmutable( $week_start . ' 00:00:00', wp_timezone() );
		$end   = $start->modify( '+7 days' );

		return [
			'from' => $start->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
			'to'   => $end->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
		];
	}

	/**
	 * Get current datetime as UTC MySQL string.
	 *
	 * Always UTC, so every DB timestamp column (created_at, sent_at, reviewed_at)
	 * shares the frame of the gmdate()-based retention cutoff. Use this for all
	 * DB timestamp columns. For calendar-date comparisons against user-entered
	 * dates (e.g. timeline start_date), use current_time('mysql') at the call
	 * site so the comparison stays in the site's local timezone.
	 *
	 * @return string UTC MySQL datetime string (Y-m-d H:i:s).
	 */
	public static function get_current_mysql(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Convert a site-local MySQL datetime string to its UTC equivalent.
	 *
	 * dhcc_prompts.created_at is written with current_time('mysql') — SITE-LOCAL —
	 * while dhcc_emails_sent.sent_at is UTC (get_current_mysql()). Any comparison
	 * between the two MUST convert through this helper first: on a UTC+10 site a
	 * raw compare mis-orders events created within 10 hours of a send, which is
	 * exactly the prompt-authored-the-morning-it-dispatches case. Uses
	 * DateTimeImmutable with wp_timezone() so historical DST transitions convert
	 * correctly per-timestamp (a constant offset would be wrong for part of the
	 * year). Introduced for the DB v6 content-identity predicate (2026-07-12).
	 *
	 * @param string $local_datetime Site-local MySQL datetime (Y-m-d H:i:s).
	 * @return string UTC MySQL datetime string, or the input unchanged if unparsable.
	 */
	public static function site_local_to_utc( string $local_datetime ): string {
		// ADV-1: validate BEFORE converting — a try/catch around DateTimeImmutable is not
		// input validation. PHP's parser is lenient and does not THROW on the two bad values
		// that actually occur in this column, so the "input unchanged" contract below was
		// unreachable for exactly the cases it existed to cover:
		// '0000-00-00 00:00:00' (MySQL zero-date) -> '-0001-11-30 …'  (MySQL then rejects it)
		// ''                    (empty)           -> now              (silently plausible)
		// The empty case is the more dangerous: a plausible timestamp, no error, and every
		// earlier row silently excluded from whatever predicate consumes it. is_valid_date()
		// (createFromFormat + exact round-trip) already rejects both, plus malformed input.
		if ( ! self::is_valid_date( $local_datetime ) ) {
			return $local_datetime;
		}

		try {
			$dt = new \DateTimeImmutable( $local_datetime, wp_timezone() );
		} catch ( \Exception $e ) {
			return $local_datetime;
		}

		return $dt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Convert a UTC MySQL datetime string to the site-local wall clock (the inverse of
	 * site_local_to_utc()).
	 *
	 * For a UTC column that has to cross a seam promising the SITE-LOCAL clock: the class-member
	 * `added_at` is stored in UTC (shared with Training Hub) while LmsProviderInterface::get_enrollment_date()
	 * promises the clock dispatch compares it with, `current_time( 'mysql' )`. Uses wp_timezone() per
	 * timestamp, so the offset in force on that date applies (a constant offset would be wrong across
	 * a DST change). A UTC instant maps to exactly one local time, so there is no ambiguous case.
	 *
	 * @param string $utc_datetime UTC MySQL datetime (Y-m-d H:i:s).
	 * @return string Site-local MySQL datetime, or the input unchanged when it is not a valid datetime
	 *                ('' and the MySQL zero date included: validated first, like site_local_to_utc()).
	 */
	public static function utc_to_site_local( string $utc_datetime ): string {
		if ( ! self::is_valid_date( $utc_datetime ) ) {
			return $utc_datetime;
		}

		try {
			$dt = new \DateTimeImmutable( $utc_datetime, new \DateTimeZone( 'UTC' ) );
		} catch ( \Exception $e ) {
			return $utc_datetime;
		}

		return $dt->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * A UTC MySQL datetime as an ISO 8601 instant ("2026-11-09T17:42:08+00:00"), for an API
	 * response that must name its own frame instead of handing a client a bare "Y-m-d H:i:s".
	 *
	 * @param string $utc_datetime UTC MySQL datetime (Y-m-d H:i:s).
	 * @return string ISO 8601 string, or '' when the input is not a valid datetime.
	 */
	public static function utc_to_iso8601( string $utc_datetime ): string {
		if ( ! self::is_valid_date( $utc_datetime ) ) {
			return '';
		}

		try {
			$dt = new \DateTimeImmutable( $utc_datetime, new \DateTimeZone( 'UTC' ) );
		} catch ( \Exception $e ) {
			return '';
		}

		return $dt->format( 'c' );
	}

	/**
	 * Format a UTC-stored MySQL datetime for display in the site's timezone.
	 *
	 * Which columns are UTC (written via get_current_mysql() / gmdate(), DECISIONS 2026-06-15)
	 * and therefore MUST be passed through this helper before display:
	 *  - dhcc_audit_log.created_at
	 *  - dhcc_emails_sent.sent_at (including MIN/MAX aggregates of it)
	 *  - prompt-edit suggestion created_at (Pending Suggestions)
	 *  - native class created_at / updated_at and class-member added_at (the dthub_classes tables
	 *    shared with Training Hub, which stores UTC in them; D0059 supersedes D0055 here)
	 *
	 * Which columns are SITE-LOCAL (written via current_time('mysql')) and MUST NOT be passed
	 * through it — doing so would shift them a second time:
	 *  - dhcc_prompts.created_at
	 *  - prompt version created_at (PromptVersionRepository)
	 *
	 * Input is validated first: '' / null / the MySQL zero-date / malformed values return ''
	 * rather than rendering as 1970 (get_date_from_gmt() on bad input) or "now".
	 *
	 * @param string|null $utc    UTC MySQL datetime (Y-m-d H:i:s).
	 * @param string|null $format Optional date format; defaults to the site's date + time formats.
	 * @return string Formatted site-timezone date, or '' when the input is not a valid datetime.
	 */
	public static function format_utc_for_display( ?string $utc, ?string $format = null ): string {
		if ( null === $utc || ! self::is_valid_date( $utc ) ) {
			return '';
		}

		try {
			$dt = new \DateTimeImmutable( $utc, new \DateTimeZone( 'UTC' ) );
		} catch ( \Exception $e ) {
			return '';
		}

		if ( null === $format || '' === $format ) {
			$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		}

		return (string) wp_date( $format, $dt->getTimestamp() );
	}

	/**
	 * Format a SITE-LOCAL datetime (written via current_time('mysql')) for display, unshifted.
	 *
	 * The counterpart of format_utc_for_display() for the columns that are already site-local
	 * (prompt versions and prompts — see its docblock): passing those through the
	 * UTC helper would shift them a second time, but printing them raw leaves a machine timestamp
	 * beside prose in the site format. This formats the wall-clock value as written: construction
	 * and formatting are both pinned to UTC, so the value cannot move.
	 *
	 * @param string|null $local  Site-local MySQL datetime (Y-m-d H:i:s).
	 * @param string|null $format Optional date format; defaults to the site's date + time formats.
	 * @return string Formatted date and time, or '' when the input is not a valid datetime.
	 */
	public static function format_local_datetime_for_display( ?string $local, ?string $format = null ): string {
		if ( null === $local || ! self::is_valid_date( $local ) ) {
			return '';
		}

		$utc = new \DateTimeZone( 'UTC' );
		$dt  = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $local, $utc );
		if ( ! $dt ) {
			return '';
		}

		if ( null === $format || '' === $format ) {
			$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		}

		return (string) wp_date( $format, $dt->getTimestamp(), $utc );
	}

	/**
	 * Format a calendar date (a day, not an instant) for display.
	 *
	 * Timeline and week dates are naive site-local calendar values (DECISIONS 2026-06-15), not
	 * moments in time. `wp_date( $fmt, strtotime( 'Y-m-d' ) )` reads the date as midnight UTC and
	 * re-expresses that instant in the site timezone, so on any site west of UTC the label shows
	 * the PREVIOUS day. This helper pins both the construction and the formatting to UTC: month and
	 * day names are still localised by wp_date(), but the calendar value can never move.
	 *
	 * @param string      $date   Calendar date, 'Y-m-d' or 'Y-m-d H:i:s' (only the date part is used).
	 * @param string|null $format Optional date format; defaults to the site's date format.
	 * @return string Formatted date, or '' when the input is not a real calendar date.
	 */
	public static function format_calendar_date( string $date, ?string $format = null ): string {
		if ( ! preg_match( '/^(\d{4}-\d{2}-\d{2})/', $date, $m ) ) {
			return '';
		}

		$utc = new \DateTimeZone( 'UTC' );
		$dt  = \DateTimeImmutable::createFromFormat( '!Y-m-d', $m[1], $utc );
		if ( ! $dt || $dt->format( 'Y-m-d' ) !== $m[1] ) {
			return '';
		}

		if ( null === $format || '' === $format ) {
			$format = (string) get_option( 'date_format', 'j M Y' );
		}

		return (string) wp_date( $format, $dt->getTimestamp(), $utc );
	}

	/**
	 * Validate date string
	 *
	 * @param string $date Date string.
	 * @param string $format Optional format to validate against.
	 * @return bool True if valid date.
	 */
	public static function is_valid_date( string $date, string $format = 'Y-m-d H:i:s' ): bool {
		if ( empty( $date ) ) {
			return false;
		}

		$datetime = DateTime::createFromFormat( $format, $date );

		return $datetime && $datetime->format( $format ) === $date;
	}
}
