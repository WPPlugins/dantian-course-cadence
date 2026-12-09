/**
 * Single source for the prompt audience labels (whole translated phrases).
 *
 * The audience is fixed vocabulary, not a provider noun, so it does not go through
 * CourseHelper::labels(). "Student + Trainer" is spelled out because a bare "Both"
 * does not explain itself as a badge, a select option or a confirm sentence (UXR-F11).
 *
 * @module utils/audience
 */

const { __ } = wp.i18n;

export const AUDIENCE_LABELS = {
	student: __('Student', 'dantian-course-cadence'),
	trainer: __('Trainer', 'dantian-course-cadence'),
	both: __('Student + Trainer', 'dantian-course-cadence'),
};

/**
 * Human label for an audience token.
 *
 * @param {string} value - Raw audience ('student' | 'trainer' | 'both').
 * @return {string} Localized label, or the raw token when unknown.
 */
export const audienceLabel = (value) => AUDIENCE_LABELS[value] || value || '';
