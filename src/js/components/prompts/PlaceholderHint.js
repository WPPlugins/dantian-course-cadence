/**
 * Placeholder hint for the prompt dialogs.
 *
 * Subject and body both accept placeholders ({student_name} and friends), but
 * the dialogs never said so — the only reference sat in Settings. The server
 * ships the active provider's list in the `dhcc-admin-app` module data as
 * `placeholders` (PlaceholderHelper::get_advertised_placeholders(), the same
 * source Settings reads), so the list is never hard-coded here.
 *
 * Renders one line of help plus a native <details> disclosure of token and
 * description. Subject and Body reference the help line through
 * aria-describedby, using placeholderHintId().
 *
 * @module components/prompts/PlaceholderHint
 */

const { createElement } = wp.element;
const { __ } = wp.i18n;
import { adminConfig } from '../../core/config.js';

/**
 * The advertised placeholders as [token, description] pairs.
 *
 * @return {Array<Array<string>>} Pairs, in the server's canonical order.
 */
const placeholderEntries = () => {
	const list = adminConfig.getPath('placeholders', null);
	return list && 'object' === typeof list ? Object.entries(list) : [];
};

/**
 * The id of the help line, or '' when there is nothing to describe by.
 *
 * @param {string} idPrefix Dialog-specific prefix (e.g. 'dcc-create').
 * @return {string} Element id, or '' when the server sent no placeholders.
 */
export const placeholderHintId = (idPrefix) =>
	placeholderEntries().length ? `${idPrefix}-placeholders-help` : '';

/**
 * Help line and disclosure listing the placeholders.
 *
 * @param {Object} props          Component props.
 * @param {string} props.idPrefix Dialog-specific prefix for the element ids.
 * @return {?Object} Element, or null when there are no placeholders.
 */
export const PlaceholderHint = ({ idPrefix }) => {
	const entries = placeholderEntries();
	if (!entries.length) {
		return null;
	}
	const id = placeholderHintId(idPrefix);

	return createElement(
		'div',
		{ className: 'dcc-placeholder-hint' },
		createElement(
			'p',
			{ id, className: 'dcc-form-help-text' },
			__(
				"The subject and body can use placeholders, which are replaced with each student's details when the email is sent.",
				'dantian-course-cadence'
			)
		),
		createElement(
			'details',
			{ className: 'dcc-placeholder-hint__list' },
			createElement(
				'summary',
				null,
				__('Available placeholders', 'dantian-course-cadence')
			),
			createElement(
				'dl',
				null,
				entries.flatMap(([token, description]) => [
					createElement('dt', { key: `${token}-t` }, token),
					createElement('dd', { key: `${token}-d` }, description),
				])
			)
		)
	);
};
