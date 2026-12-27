/**
 * "Send it again" on a move to a later week (1.1.0, D-31), and the message after a move.
 *
 * Moving a prompt people already received never re-sends it on its own: a cadence is planned,
 * so sending it again is the administrator's choice, made here. The server marks the earlier
 * deliveries as superseded and the prompt goes out again with the new week's emails.
 *
 * @module components/prompts/ResendChoice
 */

import { adminConfig } from '../../core/config.js';

const { createElement } = wp.element;
const { __, _n, sprintf } = wp.i18n;

/**
 * How many people "Send it again" would reach for a move from one week to another, or 0 when it
 * is not offered. Mirrors PromptService::resend_refusal(): administrators only, a later week of a
 * fixed timeline whose emails have not gone out yet (`due_week` is null on a rolling timeline),
 * and no delivery records from before the tracking upgrade. The count is the deliveries the
 * re-send would mark (`resendable_count`: sent and failed, not waived).
 *
 * @param {Object|null} preflight  - The move-preflight response.
 * @param {number}      fromWeek   - The week the prompt is in.
 * @param {number}      targetWeek - The week it would move to.
 * @return {number} People, or 0.
 */
export const resendCount = (preflight, fromWeek, targetWeek) => {
	if (
		!adminConfig.getPath('canManageOptions', false) ||
		!preflight ||
		typeof preflight !== 'object' ||
		!Number.isInteger(targetWeek) ||
		targetWeek <= fromWeek
	) {
		return 0;
	}
	const due = Number(preflight.due_week);
	if (
		preflight.due_week === null ||
		preflight.due_week === undefined ||
		!Number.isFinite(due) ||
		targetWeek <= due ||
		Number(preflight.legacy_rows) > 0
	) {
		return 0;
	}
	return Math.max(0, Math.floor(Number(preflight.resendable_count) || 0));
};

/**
 * The "Send it again in week N" checkbox.
 *
 * @param {Object}   props
 * @param {string}   props.id       - Checkbox id.
 * @param {boolean}  props.checked  - Ticked.
 * @param {Function} props.onChange - Receives the new boolean.
 * @param {boolean}  props.disabled - Disable while a request is in flight.
 * @param {number}   props.count    - People it was sent to, or failed to send to.
 * @param {number}   props.week     - The later week it moves to.
 * @return {Element} React element.
 */
export const ResendChoice = ({
	id,
	checked,
	onChange,
	disabled,
	count,
	week,
}) =>
	createElement(
		'div',
		{ className: 'dcc-resend-choice' },
		createElement(
			'label',
			{ htmlFor: id },
			createElement('input', {
				id,
				type: 'checkbox',
				checked,
				disabled,
				onChange: (event) => onChange(event.target.checked),
				'aria-describedby': `${id}-help`,
			}),
			' ',
			sprintf(
				/* translators: %d: week number */
				__('Send it again in week %d', 'dantian-course-cadence'),
				week
			)
		),
		createElement(
			'p',
			{ id: `${id}-help`, className: 'dcc-form-help-text' },
			sprintf(
				/* translators: %d: number of people the prompt was already sent to (or failed to send to) */
				_n(
					'%d person was already sent this prompt, or had a send that failed. Tick this to send it to them again with that week’s emails; leave it unticked to send it only to people who have not had it.',
					'%d people were already sent this prompt, or had a send that failed. Tick this to send it to them again with that week’s emails; leave it unticked to send it only to people who have not had it.',
					count,
					'dantian-course-cadence'
				),
				count
			)
		)
	);

/**
 * What a move (or a link that moved the prompt) did, for the status line.
 *
 * @param {number} week   - The week the prompt is now in.
 * @param {Object} result - The move response: resent_count, target_dispatched.
 * @return {string} Message.
 */
export const moveOutcomeMessage = (week, result) => {
	const parts = [
		sprintf(
			/* translators: %d: destination week number */
			__('Prompt moved to week %d.', 'dantian-course-cadence'),
			week
		),
	];
	const resent = Number(result?.resent_count) || 0;
	if (result?.target_dispatched) {
		parts.push(
			adminConfig.getPath('canManageOptions', false)
				? __(
						'That week’s emails have already gone out, so it will not be sent automatically. It is listed on the Overview, where you can send it to anyone who has not had it, or dismiss it.',
						'dantian-course-cadence'
					)
				: __(
						'That week’s emails have already gone out, so it will not be sent automatically. An administrator can send it from the Overview.',
						'dantian-course-cadence'
					)
		);
	} else if (resent > 0) {
		parts.push(
			sprintf(
				/* translators: %d: number of people */
				_n(
					'It will be sent again to %d person with that week’s emails.',
					'It will be sent again to %d people with that week’s emails.',
					resent,
					'dantian-course-cadence'
				),
				resent
			)
		);
	}
	return parts.join(' ');
};
