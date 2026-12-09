/**
 * Validation Utilities
 *
 * Common form validation functions with consistent error messages.
 * All validators return { valid: boolean, message: string }.
 *
 * @module utils/validation
 */

// Resolve wp.i18n defensively: fall back to identity/basic implementations when
// window.wp.i18n is absent instead of throwing at module-eval. This module is
// imported by the admin bundles only (where wp-i18n is enqueued and strings are
// translated); it is not part of the frontend Script Module graph, which has no
// wp.i18n.
const i18n =
	(typeof window !== 'undefined' && window.wp && window.wp.i18n) || null;
const __ = i18n ? i18n.__ : (text) => text;
const sprintf = i18n
	? i18n.sprintf
	: (format, ...args) => {
			let i = 0;
			return String(format).replace(/%(\d+\$)?[sd]/g, (match, pos) =>
				String(pos ? args[parseInt(pos, 10) - 1] : args[i++])
			);
		};

/**
 * Validation result object
 *
 * @typedef {Object} ValidationResult
 * @property {boolean} valid   - Whether validation passed
 * @property {string}  message - Error message (empty if valid)
 */

/**
 * Longest prompt subject, in characters: the `subject` column is varchar(255). Mirrors
 * `PromptContent::SUBJECT_MAX_LENGTH`, which is the gate; the inputs' `maxLength` is the UX layer.
 */
export const PROMPT_SUBJECT_MAX_LENGTH = 255;

/**
 * Check if value is not empty
 *
 * @param {any}    value     - Value to validate
 * @param {string} fieldName - Field name for error message
 * @return {ValidationResult} Validation result
 */
export const required = (
	value,
	fieldName = __('This field', 'dantian-course-cadence')
) => {
	const isEmpty =
		value === null ||
		value === undefined ||
		(typeof value === 'string' && value.trim() === '') ||
		(Array.isArray(value) && value.length === 0);

	const msg = isEmpty
		? sprintf(
				// translators: %s: field name
				__('%s is required.', 'dantian-course-cadence'),
				fieldName
			)
		: '';
	return { valid: !isEmpty, message: msg };
};

/**
 * Validate an absolute http(s) URL
 *
 * `javascript:`, `ftp:`, `mailto:` and other schemes are rejected, matching what the server accepts for lesson/attachment links.
 *
 * @param {string} value     - URL to validate
 * @param {string} fieldName - Field name for error message
 * @return {ValidationResult} Validation result
 */
export const httpUrl = (
	value,
	fieldName = __('URL', 'dantian-course-cadence')
) => {
	if (!value) {
		return { valid: true, message: '' };
	}

	let isValid = false;
	try {
		const { protocol } = new URL(value);
		isValid = protocol === 'http:' || protocol === 'https:';
	} catch {
		isValid = false;
	}

	const msg = isValid
		? ''
		: sprintf(
				// translators: %s: field name
				__(
					'%s must be a valid URL starting with http:// or https://.',
					'dantian-course-cadence'
				),
				fieldName
			);
	return { valid: isValid, message: msg };
};
