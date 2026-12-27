/**
 * Single source for the prompt audience labels (whole translated phrases).
 *
 * The audience is fixed vocabulary, not a provider noun, so it does not go through
 * CourseHelper::labels(). "Student + Trainer" is spelled out because a bare "Both"
 * does not explain itself as a badge, a select option or a confirm sentence (UXR-F11).
 *
 * @module utils/audience
 */

const { __, sprintf } = wp.i18n;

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

/**
 * Trainer-prompt type labels (DB v2, D-21). Stored `guidance` reads as "Session plan";
 * `notice` reaches every trainer of the class every week. The type applies to Trainer
 * prompts only: a Student or Student + Trainer prompt is always `guidance` (D-23).
 */
export const PROMPT_TYPE_LABELS = {
	guidance: __('Session plan', 'dantian-course-cadence'),
	notice: __('Notice', 'dantian-course-cadence'),
};

/**
 * Whether a prompt is a trainer Notice.
 *
 * @param {Object} prompt - Prompt with `audience` and optional `prompt_type`.
 * @return {boolean} True for a Trainer prompt stored as `notice`.
 */
export const isNotice = (prompt) =>
	!!prompt && 'trainer' === prompt.audience && 'notice' === prompt.prompt_type;

/**
 * The prompt type a form sends: the chosen type for a Trainer prompt, else `guidance`.
 *
 * @param {Object} form - Form state with `audience` and `prompt_type`.
 * @return {string} 'guidance' | 'notice'.
 */
export const promptTypeForSave = (form) =>
	'trainer' === form.audience && 'notice' === form.prompt_type
		? 'notice'
		: 'guidance';

/**
 * Type label for a Trainer prompt ("Session plan" | "Notice"); empty for any other audience,
 * whose prompts have no type to show.
 *
 * @param {Object} prompt - Prompt with `audience` and optional `prompt_type`.
 * @return {string} Localized label, or ''.
 */
export const promptTypeLabel = (prompt) => {
	if (!prompt || 'trainer' !== prompt.audience) {
		return '';
	}
	return isNotice(prompt)
		? PROMPT_TYPE_LABELS.notice
		: PROMPT_TYPE_LABELS.guidance;
};

/**
 * Audience label with the trainer type, for a sentence or a row ("Trainer · Notice").
 *
 * @param {Object} prompt - Prompt with `audience` and optional `prompt_type`.
 * @return {string} Localized label.
 */
export const audienceWithTypeLabel = (prompt) => {
	const type = promptTypeLabel(prompt);
	const audience = audienceLabel(prompt?.audience);
	return type
		? sprintf(
				/* translators: 1: audience (Trainer), 2: prompt type (Session plan or Notice) */
				__('%1$s · %2$s', 'dantian-course-cadence'),
				audience,
				type
			)
		: audience;
};
