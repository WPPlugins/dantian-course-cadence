/**
 * Attachment Help Component
 *
 * The help line under the Attachment URL field, shared by the New and Edit
 * Prompt dialogs. An administrator gets a link straight to the allow-list
 * (UX-29); it opens in a new tab so what they have typed stays put. Anyone
 * else cannot open Settings, so the line says who can.
 *
 * @module components/prompts/AttachmentHelp
 */

const { createElement } = wp.element;
const { __ } = wp.i18n;
import { adminConfig } from '../../core/config.js';

/**
 * @param {Object} props
 * @param {string} props.id - Element id the field's aria-describedby points at
 * @return {Object} Help line
 */
export const AttachmentHelp = ({ id }) => {
	const url = adminConfig.get('attachmentDomainsUrl', '');

	return createElement(
		'p',
		{ id, className: 'dcc-form-help-text' },
		__(
			'Links to this site, Google Drive, Dropbox or OneDrive.',
			'dantian-course-cadence'
		),
		' ',
		url
			? createElement(
					'a',
					{ href: url, target: '_blank', rel: 'noopener' },
					__(
						'Allow other domains in Settings (opens in a new tab)',
						'dantian-course-cadence'
					)
				)
			: __(
					'An administrator can allow other domains in Settings.',
					'dantian-course-cadence'
				)
	);
};
