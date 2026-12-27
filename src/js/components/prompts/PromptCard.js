/**
 * Prompt Card Component
 *
 * Collapsed by default: shows the audience badge, truncated subject, and action buttons in a
 * single compact row. The week's number, start date, "This week" marker and lock note sit once
 * on the week header PromptList draws above the week's cards. Click the expand toggle or
 * anywhere on the summary row to reveal full body, day offset, and attachments.
 *
 * @module components/prompts/PromptCard
 */

const { createElement, useState } = wp.element;
const { __, sprintf } = wp.i18n;
import { renderListSubject } from '../../utils/format.js';
import {
	audienceLabel as audienceLabelFor,
	isNotice,
	promptTypeLabel,
} from '../../utils/audience.js';
import { sessionLinkLabel, sessionLinkWarning } from './SessionPicker.js';

const isSafeUrl = (url) => {
	try {
		const parsed = new URL(url);
		return parsed.protocol === 'https:' || parsed.protocol === 'http:';
	} catch {
		return false;
	}
};

/**
 * Normalise a stored attachment to `{ url, label }`. The canonical stored shape is
 * `{ url, label }`; older rows may hold a bare URL string. Anything else yields an
 * empty URL, which the isSafeUrl filter then drops.
 *
 * @param {Object|string} attachment - Stored attachment.
 * @return {{url: string, label: string}} Normalised attachment.
 */
const normaliseAttachment = (attachment) => {
	if (typeof attachment === 'string') {
		return { url: attachment, label: '' };
	}
	if (attachment && typeof attachment.url === 'string') {
		return {
			url: attachment.url,
			label: typeof attachment.label === 'string' ? attachment.label : '',
		};
	}
	return { url: '', label: '' };
};

const truncate = (str, max = 72) =>
	str && str.length > max ? str.slice(0, max).trimEnd() + '…' : str || '';

/**
 * PromptCard component
 *
 * @param {Object}   props            - Component props
 * @param {Object}   props.prompt     - Prompt object
 * @param {Function} props.onEdit     - Callback when edit button is clicked
 * @param {Function} props.onDelete   - Callback when delete button is clicked
 * @param {boolean}  props.isDeleting - Whether delete operation is in progress
 * @param {string}   props.courseName - Selected course name, for display-only subject rendering
 * @return {Element} React element
 */
export const PromptCard = ({
	prompt,
	onEdit,
	onDelete,
	isDeleting,
	courseName,
}) => {
	const [isExpanded, setIsExpanded] = useState(false);
	// UXR3-002: lists show the subject and body as a student sees them (the editor keeps the raw template).
	const listSubject = renderListSubject(prompt.subject, {
		week: prompt.week,
		courseName,
	});

	// L-20g: the body goes through the same renderer, so one block never mixes rendered and raw tokens.
	const listBody = renderListSubject(prompt.body, {
		week: prompt.week,
		courseName,
	});

	let attachments = [];
	if (Array.isArray(prompt.attachments)) {
		attachments = prompt.attachments;
	} else if (prompt.attachments) {
		attachments = [prompt.attachments];
	}
	attachments = attachments
		.map(normaliseAttachment)
		.filter((attachment) => isSafeUrl(attachment.url));

	const audienceLabel = audienceLabelFor(prompt.audience);
	const typeLabel = promptTypeLabel(prompt);
	const noticePrompt = isNotice(prompt);
	const sessionLabel = sessionLinkLabel(prompt.session_link);
	const sessionWarning = sessionLinkWarning(prompt.session_link);

	const expandId = `dcc-prompt-expand-${prompt.id}`;

	// Hidden half of the Edit/Delete names: which prompt the control acts on.
	const promptNameLabel = sprintf(
		/* translators: %1$s: prompt subject, %2$s: week number */
		__('prompt "%1$s", week %2$s', 'dantian-course-cadence'),
		listSubject,
		prompt.week
	);

	return createElement(
		'article',
		{
			className: `dcc-prompt-card${isExpanded ? ' dcc-prompt-card--expanded' : ''}`,
		},
		// ── Summary row (always visible) ────────────────────────────────────
		createElement(
			'div',
			{ className: 'dcc-prompt-summary' },
			createElement(
				'button',
				{
					type: 'button',
					className: 'dcc-prompt-toggle',
					onClick: () => setIsExpanded((v) => !v),
					'aria-expanded': isExpanded ? 'true' : 'false',
					'aria-controls': expandId,
					// Static name: aria-expanded carries the open/closed state, and the
					// subject keeps each card's toggle distinct from its siblings.
					'aria-label': sprintf(
						/* translators: %1$s: week number, %2$s: prompt subject */
						__(
							'Prompt details for week %1$s: %2$s',
							'dantian-course-cadence'
						),
						prompt.week,
						listSubject
					),
				},
				createElement(
					'span',
					{
						className: 'dcc-prompt-toggle__icon',
						'aria-hidden': 'true',
					},
					isExpanded ? '▲' : '▼'
				)
			),
			createElement(
				'div',
				// No onClick/cursor here: this meta row was a pointer-only convenience toggle
				// with no keyboard equivalent (JS-LOW-06). The dcc-prompt-toggle button above
				// is the accessible control (aria-expanded/-controls + label); a second handler
				// here would either strand keyboard users or add a competing tab stop for the
				// same action.
				{
					className: 'dcc-prompt-meta',
				},
				createElement(
					'span',
					{
						className: `dcc-badge dcc-badge--audience dcc-badge--${prompt.audience}`,
					},
					audienceLabel
				),
				// DB v2: a Trainer prompt also names its type; a Notice is highlighted.
				typeLabel &&
					createElement(
						'span',
						{
							className: `dcc-badge dcc-badge--audience dcc-badge--${noticePrompt ? 'notice' : 'session-plan'}`,
						},
						typeLabel
					),
				// 1.1.0: the Training Hub session a prompt is linked to; a moved or cancelled
				// session reads as a warning until the admin decides.
				sessionLabel &&
					createElement(
						'span',
						{
							className: `dcc-badge dcc-badge--session${sessionWarning ? ' dcc-badge--session-warning' : ''}`,
						},
						createElement(
							'span',
							{ className: 'screen-reader-text' },
							__('Linked session:', 'dantian-course-cadence'),
							' '
						),
						sessionWarning
							? sprintf(
									/* translators: 1: session type and date, 2: warning such as "Session moved" */
									__('%1$s — %2$s', 'dantian-course-cadence'),
									sessionLabel,
									sessionWarning
								)
							: sessionLabel
					),
				createElement(
					'span',
					{ className: 'dcc-prompt-subject-preview' },
					truncate(listSubject)
				)
			),
			createElement(
				'div',
				{ className: 'dcc-prompt-actions' },
				// Core's row-action pattern: the visible verb starts the accessible
				// name and a hidden span names the prompt, so repeated controls are
				// unique and still contain their visible text.
				createElement(
					'button',
					{
						type: 'button',
						id: `dcc-prompt-edit-${prompt.id}`,
						className:
							'dcc-button dcc-button--ghost dcc-button--sm',
						onClick: () => onEdit(prompt),
					},
					__('Edit', 'dantian-course-cadence'),
					' ',
					createElement(
						'span',
						{ className: 'screen-reader-text' },
						promptNameLabel
					)
				),
				createElement(
					'button',
					{
						type: 'button',
						id: `dcc-prompt-delete-${prompt.id}`,
						className: 'dcc-button dcc-button--link dcc-button--sm',
						onClick: () => onDelete(prompt),
						disabled: isDeleting,
					},
					isDeleting
						? __('Deleting…', 'dantian-course-cadence')
						: __('Delete', 'dantian-course-cadence'),
					' ',
					createElement(
						'span',
						{ className: 'screen-reader-text' },
						promptNameLabel
					)
				)
			)
		),
		// ── Expanded body ────────────────────────────────────────────────────
		isExpanded &&
			createElement(
				'div',
				{ id: expandId, className: 'dcc-prompt-body' },
				createElement(
					'p',
					{ className: 'dcc-prompt-body__subject' },
					createElement('strong', null, listSubject)
				),
				prompt.body &&
					createElement(
						'div',
						{ className: 'dcc-prompt-body__content' },
						createElement('p', null, listBody)
					),
				prompt.day_offset !== undefined &&
					createElement(
						'p',
						{ className: 'dcc-prompt-body__meta' },
						createElement(
							'span',
							{ className: 'dcc-label' },
							__('Day offset:', 'dantian-course-cadence')
						),
						' ',
						prompt.day_offset
					),
				attachments.length > 0 &&
					createElement(
						'ul',
						{ className: 'dcc-prompt-attachments' },
						attachments.map((attachment, index) =>
							createElement(
								'li',
								{ key: `${attachment.url}-${index}` },
								createElement(
									'a',
									{
										href: attachment.url,
										target: '_blank',
										rel: 'noreferrer noopener',
									},
									attachment.label || attachment.url
								)
							)
						)
					)
			)
	);
};
