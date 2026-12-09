/**
 * Entity labels for the admin workspace.
 *
 * The thing timelines attach to is a "class" under the native provider and a
 * "course" under an LMS (R-10). The active provider's labels arrive in the
 * `dhcc-admin-app` module data as `entityLabels` (see
 * LmsProviderInterface::get_labels()); components read their noun from here
 * instead of hard-coding "course". Every label is a complete translated phrase
 * from the server — never a noun spliced into a sentence.
 *
 * @module components/entityLabels
 */

import { adminConfig } from '../core/config.js';

const { _n, sprintf } = wp.i18n;

/**
 * A whole-phrase entity label from the active provider.
 *
 * @param {string} key      Label key (e.g. 'singular', 'select_item').
 * @param {string} fallback Translated English "course" phrase used when the
 *                          module data does not carry the key.
 * @return {string} The provider's label, or the fallback.
 */
export const entityLabel = (key, fallback) => {
	const value = adminConfig.getPath(`entityLabels.${key}`, null);
	return typeof value === 'string' && value !== '' ? value : fallback;
};

/**
 * A counted entity phrase ("3 classes" / "3 courses").
 *
 * Selects between literal _n() pairs on the provider's untranslated `noun`
 * key, so translators get real singular/plural pairs and every plural form a
 * language needs. Any noun other than 'class' reads as 'course'.
 *
 * @param {number} count The number being counted.
 * @return {string} The formatted, translated phrase.
 */
export const entityCountLabel = (count) => {
	if (adminConfig.getPath('entityLabels.noun', 'course') === 'class') {
		return sprintf(
			/* translators: %d: number of classes */
			_n('%d class', '%d classes', count, 'dantian-course-cadence'),
			count
		);
	}
	return sprintf(
		/* translators: %d: number of courses */
		_n('%d course', '%d courses', count, 'dantian-course-cadence'),
		count
	);
};
