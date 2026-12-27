/**
 * Shared display formatters for the admin app (R2-9).
 *
 * Humanise raw DB values before they reach the UI: timeline type tokens
 * ('fixed' → 'Fixed period') and MySQL datetimes ('2026-06-01 00:00:00' →
 * a localized date with no midnight suffix).
 *
 * @module utils/format
 */

const { __ } = wp.i18n;

const TIMELINE_TYPE_LABELS = {
	fixed: __('Fixed period', 'dantian-course-cadence'),
	rolling: __('Rolling', 'dantian-course-cadence'),
};

/**
 * Human label for a timeline type token.
 *
 * @param {string} type - Raw type ('fixed' | 'rolling' | legacy values).
 * @return {string} Localized label, or the raw token when unknown.
 */
export const formatTimelineType = (type) =>
	TIMELINE_TYPE_LABELS[type] || type || '';

/**
 * Extract the calendar date (Y-m-d) from a MySQL date/datetime string.
 *
 * A calendar date is a string, never an instant: no Date object is built, so
 * the browser timezone can never shift the day.
 *
 * @param {string} mysqlDate - 'YYYY-MM-DD' or 'YYYY-MM-DD HH:MM:SS'.
 * @return {string} 'YYYY-MM-DD', or '' when the input does not match.
 */
export const toYmd = (mysqlDate) => {
	const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(mysqlDate || '');
	return match ? `${ match[1] }-${ match[2] }-${ match[3] }` : '';
};

/**
 * The site's PHP-style date format (Settings → General → Date Format).
 * Empty until admin-new.js hands it over from the module data.
 */
let siteDateFormat = '';

/**
 * Record the site date format used by formatDate().
 *
 * @param {string} format - PHP date format string, e.g. 'd/m/Y'.
 */
export const setSiteDateFormat = (format) => {
	siteDateFormat = typeof format === 'string' ? format : '';
};

/**
 * Format a MySQL date/datetime as a date in the site's configured format (date only).
 *
 * Uses wp.date.dateI18n() with the site date format when both are available, and falls
 * back to the browser locale otherwise. Parses the Y-m-d part directly — `new Date(<mysql string>)` parsing is
 * implementation-defined and can shift the day across timezones.
 *
 * @param {string} mysqlDate - 'YYYY-MM-DD' or 'YYYY-MM-DD HH:MM:SS'.
 * @return {string} Localized date, or the input unchanged when unparseable.
 */
export const formatDate = (mysqlDate) => {
	const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(mysqlDate || '');
	if (!match) {
		return mysqlDate || '';
	}
	const year = Number(match[1]);
	const month = Number(match[2]) - 1;
	const day = Number(match[3]);
	if (siteDateFormat && typeof window.wp?.date?.dateI18n === 'function') {
		// dateI18n() converts the instant it is given into the site timezone, which
		// would move a calendar day. Build the day at midnight UTC and ask for the
		// output in a +00:00 offset so the Y-m-d components come back unchanged.
		return window.wp.date.dateI18n(
			siteDateFormat,
			new Date(Date.UTC(year, month, day)),
			'+00:00'
		);
	}
	const date = new Date(year, month, day);
	return date.toLocaleDateString(undefined, {
		year: 'numeric',
		month: 'short',
		day: 'numeric',
	});
};

/**
 * Render a prompt subject for an admin LIST — a card, a dialog title, a confirmation or an
 * accessible name (UXR3-002).
 *
 * The stored subject is a template; printing it raw shows `Week {week_number}: Welcome,
 * {student_name}` beside the value it should hold, and a screen reader reads the braces aloud.
 * Where the context is known the list shows the subject as a student will see it: the real week and
 * course, and a neutral LABELLED sample for the person. The editor field keeps the raw template.
 * Unknown tokens are left alone. Mirrors PlaceholderHelper::render_for_listing() (PHP, the "This week"
 * table); tests/unit/listing-token-parity.test.php keeps the two token sets in step.
 *
 * @param {string} subject              - Stored subject (a template).
 * @param {Object} [context]            - What the list knows.
 * @param {number} [context.week]       - Week number.
 * @param {string} [context.courseName] - Course / class name.
 * @return {string} Subject for display.
 */
export const renderListSubject = (subject, { week, courseName } = {}) => {
	const text = typeof subject === 'string' ? subject : '';
	const person = __('[student]', 'dantian-course-cadence');
	const values = {
		week_number: week ? String(week) : __('[week]', 'dantian-course-cadence'),
		course_name: courseName || __('[course]', 'dantian-course-cadence'),
		student_name: person,
		first_name: person,
		last_name: person,
		instructor_name: __('[instructor]', 'dantian-course-cadence'),
		current_date: __('[date]', 'dantian-course-cadence'),
	};

	// `{key}`, or the legacy `{{key}}` taught before R-2 (mirrors PlaceholderHelper::TOKEN_PATTERN).
	return text.replace(/\{\{([a-z_]+)\}\}|\{([a-z_]+)\}/g, (match, doubleKey, singleKey) => {
		const key = doubleKey || singleKey;
		return Object.prototype.hasOwnProperty.call(values, key) ? values[key] : match;
	});
};
