/**
 * Session-linked prompts (1.1.0): pick a Training Hub session for a prompt.
 *
 * A linked prompt is filed in the week its session falls in, once. After that it never moves on
 * its own; a moved session only flags it (a later slice). Linking is admin-only for now, so the
 * picker shows only when `adminConfig.sessionLinking` is true (Training Hub answers and the user
 * holds the link capability) and the timeline is fixed.
 *
 * @module components/prompts/SessionPicker
 */

import { adminConfig } from '../../core/config.js';
import { useAsyncResource } from '../useLatestRequest.js';
import { announce } from '../../utils/dom.js';
import { formatDate } from '../../utils/format.js';
import {
	ResendChoice,
	moveOutcomeMessage,
	resendCount,
} from './ResendChoice.js';

const { createElement, useEffect, useState } = wp.element;
const { __, sprintf } = wp.i18n;

/**
 * Whether prompts on this timeline can be linked to sessions.
 *
 * @param {Object|null|undefined} timeline - Timeline as the workspace lists it (`type`: fixed | rolling).
 * @return {boolean} True when the picker should show.
 */
export const canLinkSessions = (timeline) =>
	!!adminConfig.getPath('sessionLinking', false) &&
	!!timeline &&
	'rolling' !== timeline.type;

// A timeline's sessions, by timeline id, as a Promise. Both prompt dialogs mount a new picker on
// every open, so without this each open re-asked Training Hub. A failed request is dropped so the
// next open retries; a reload clears the cache (sessions are edited in Training Hub, not here).
const sessionsByTimeline = new Map();

/**
 * Fetch (once per timeline per page view) the timeline's linkable sessions.
 *
 * @param {number}   timelineId - Timeline ID.
 * @param {Function} fetchJSON  - REST helper (endpoint → Promise).
 * @return {Promise<Array>} Sessions: { session_id, type, date_local, week, label, ... }.
 */
const getTimelineSessions = (timelineId, fetchJSON) => {
	if (!sessionsByTimeline.has(timelineId)) {
		const request = Promise.resolve(
			fetchJSON(`timelines/${timelineId}/sessions`)
		)
			.then((response) =>
				Array.isArray(response?.sessions) ? response.sessions : []
			)
			.catch((err) => {
				sessionsByTimeline.delete(timelineId);
				throw err;
			});
		sessionsByTimeline.set(timelineId, request);
	}
	return sessionsByTimeline.get(timelineId);
};

/**
 * The short label of a stored link, for badges: "Tutorial · 22 Jan 2030".
 *
 * @param {Object|null} link - A prompt's `session_link`.
 * @return {string} Label, '' when not linked.
 */
export const sessionLinkLabel = (link) => {
	if (!link || !link.session_id) {
		return '';
	}
	const type =
		'clinic' === link.session_type
			? __('Clinic', 'dantian-course-cadence')
			: __('Tutorial', 'dantian-course-cadence');
	return link.session_date
		? sprintf(
				/* translators: 1: session type (Tutorial or Clinic), 2: session date */
				__('%1$s · %2$s', 'dantian-course-cadence'),
				type,
				formatDate(link.session_date)
			)
		: type;
};

/**
 * What a link's state means for the admin, '' while it is simply linked.
 *
 * @param {Object|null} link - A prompt's `session_link`.
 * @return {string} Short warning.
 */
export const sessionLinkWarning = (link) => {
	switch (link?.session_state) {
		case 'moved':
			return __('Session moved', 'dantian-course-cadence');
		case 'gone':
			return __('Session cancelled or removed', 'dantian-course-cadence');
		case 'outside':
			return __('Session outside timeline', 'dantian-course-cadence');
		default:
			return '';
	}
};

/**
 * A select of the timeline's sessions. The first option is "not linked".
 *
 * @param {Object}   props
 * @param {string}   props.id            - Select id (its label points here).
 * @param {number}   props.timelineId    - Timeline ID.
 * @param {number}   props.value         - Selected session id, 0 for none.
 * @param {Function} props.onChange      - Receives the chosen session object, or null for none.
 * @param {Function} props.fetchJSON     - REST helper.
 * @param {boolean}  [props.disabled]    - Disable the select.
 * @param {string}   [props.describedBy] - Extra aria-describedby id.
 * @param {string}   [props.noneLabel]   - Text of the "not linked" option.
 * @return {Element} React element.
 */
export const SessionSelect = ({
	id,
	timelineId,
	value,
	onChange,
	fetchJSON,
	disabled = false,
	describedBy = '',
	noneLabel = '',
}) => {
	const { status, data, error } = useAsyncResource(
		timelineId
			? async () => ({
					timelineId,
					sessions: await getTimelineSessions(timelineId, fetchJSON),
				})
			: null,
		[timelineId, fetchJSON]
	);
	const isCurrent = !!data && data.timelineId === timelineId;
	const sessions = isCurrent ? data.sessions : [];
	const loading = 'error' !== status && !('ok' === status && isCurrent);
	const statusId = `${id}-status`;

	useEffect(() => {
		if (loading) {
			announce(__('Loading sessions…', 'dantian-course-cadence'));
		}
	}, [loading]);

	const choose = (event) => {
		const chosen = parseInt(event.target.value, 10) || 0;
		onChange(sessions.find((s) => s.session_id === chosen) || null);
	};

	let note = '';
	if (loading) {
		note = __('Loading sessions…', 'dantian-course-cadence');
	} else if ('error' === status) {
		note =
			error?.message ||
			__('The sessions could not be loaded.', 'dantian-course-cadence');
	} else if (0 === sessions.length) {
		note = __(
			'Training Hub has no tutorials or clinics for this course within the timeline.',
			'dantian-course-cadence'
		);
	}

	return createElement(
		'div',
		{ className: 'dcc-session-select' },
		createElement(
			'select',
			{
				id,
				value: String(value || 0),
				onChange: choose,
				disabled: disabled || loading || 'error' === status,
				'aria-describedby':
					[note ? statusId : '', describedBy]
						.filter(Boolean)
						.join(' ') || undefined,
			},
			createElement(
				'option',
				{ value: '0' },
				noneLabel ||
					__(
						'Not linked — choose the week yourself',
						'dantian-course-cadence'
					)
			),
			sessions.map((session) =>
				createElement(
					'option',
					{
						key: session.session_id,
						value: String(session.session_id),
						disabled: session.week < 1,
					},
					session.week >= 1
						? sprintf(
								/* translators: 1: session label, e.g. "Tutorial 6 — Tue 22 Jan 2030, 18:00–20:00, Room 3", 2: week number */
								__('%1$s (week %2$d)', 'dantian-course-cadence'),
								session.label,
								session.week
							)
						: sprintf(
								/* translators: %s: session label */
								__(
									'%s (outside the timeline)',
									'dantian-course-cadence'
								),
								session.label
							)
				)
			)
		),
		note
			? createElement(
					'p',
					{
						id: statusId,
						className:
							'error' === status
								? 'dcc-field-error'
								: 'description',
					},
					note
				)
			: null
	);
};

/**
 * The edit dialog's session-link section: shows the link, links, relinks and unlinks.
 *
 * Linking is its own explicit call (like a week move), never part of the prompt save.
 *
 * @param {Object}   props
 * @param {Object}   props.prompt           - Prompt being edited.
 * @param {Function} props.fetchJSON        - REST helper.
 * @param {Function} props.postJSON         - REST POST helper.
 * @param {Function} props.deleteJSON       - REST DELETE helper.
 * @param {boolean}  props.busy             - Another mutation is in flight.
 * @param {string}   [props.blockedMessage] - Why linking must wait, '' when it need not.
 * @param {Function} props.onBusy           - Receives true / false around this panel's request.
 * @param {Function} props.onDone           - Receives the success message.
 * @return {Element} React element.
 */
export const SessionLinkPanel = ({
	prompt,
	fetchJSON,
	postJSON,
	deleteJSON,
	busy,
	blockedMessage = '',
	onBusy,
	onDone,
}) => {
	const link = prompt.session_link || null;
	const [chosen, setChosen] = useState(null);
	const [error, setError] = useState('');
	// D-31: when the chosen session moves the prompt to a later week whose emails have not gone
	// out and people already had it, an administrator may send it again there (resendCount()
	// over the move preflight).
	const [sentCount, setSentCount] = useState(0);
	const [resend, setResend] = useState(false);
	const laterWeek =
		!!chosen &&
		chosen.week > prompt.week &&
		!!adminConfig.getPath('canManageOptions', false);

	useEffect(() => {
		setResend(false);
		if (!laterWeek) {
			setSentCount(0);
			return undefined;
		}
		let live = true;
		Promise.resolve(fetchJSON(`prompts/${prompt.id}/move-preflight`))
			.then((res) => {
				if (live) {
					setSentCount(resendCount(res, prompt.week, chosen.week));
				}
			})
			.catch(() => {
				if (live) {
					setSentCount(0);
				}
			});
		return () => {
			live = false;
		};
	}, [laterWeek, prompt.id, prompt.week, fetchJSON, chosen]);
	const selectId = `dcc-session-link-${prompt.id}`;
	const helpId = `${selectId}-help`;
	const errorId = `${selectId}-error`;

	const fail = (message) => {
		setError(message);
		announce(message, 'assertive');
		onBusy(false);
	};

	const doLink = async () => {
		if (!chosen) {
			return;
		}
		if (blockedMessage) {
			fail(blockedMessage);
			return;
		}
		setError('');
		onBusy(true);
		try {
			const result = await postJSON(`prompts/${prompt.id}/session-link`, {
				session_id: chosen.session_id,
				// Concurrency check: refused with 409 if the prompt moved since opening.
				expected_week: prompt.week,
				resend: laterWeek && sentCount > 0 && resend,
			});
			const toWeek = result?.to_week || chosen.week;
			onDone(
				toWeek !== prompt.week
					? sprintf(
							/* translators: 1: session label, 2: what the move did, e.g. "Prompt moved to week 6." */
							__(
								'Linked to %1$s. %2$s',
								'dantian-course-cadence'
							),
							chosen.label,
							moveOutcomeMessage(toWeek, result)
						)
					: sprintf(
							/* translators: %s: session label */
							__('Linked to %s.', 'dantian-course-cadence'),
							chosen.label
						)
			);
		} catch (linkErr) {
			fail(linkErr.message);
		}
	};

	const doUnlink = async () => {
		if (blockedMessage) {
			fail(blockedMessage);
			return;
		}
		setError('');
		onBusy(true);
		try {
			await deleteJSON(`prompts/${prompt.id}/session-link`);
			onDone(
				__(
					'Unlinked from its session. The prompt stays in its week.',
					'dantian-course-cadence'
				)
			);
		} catch (unlinkErr) {
			fail(unlinkErr.message);
		}
	};

	const warning = sessionLinkWarning(link);

	return createElement(
		'fieldset',
		{ className: 'dcc-form-row dcc-session-link' },
		createElement(
			'legend',
			null,
			__('Training Hub session', 'dantian-course-cadence')
		),
		link
			? createElement(
					'p',
					{ className: 'dcc-session-link__current' },
					sprintf(
						/* translators: %s: session type and date, e.g. "Tutorial · 22 Jan 2030" */
						__('Linked to %s.', 'dantian-course-cadence'),
						sessionLinkLabel(link)
					),
					warning
						? createElement(
								'span',
								{
									className:
										'dcc-badge dcc-badge--session-warning',
								},
								warning
							)
						: null
				)
			: null,
		createElement(
			'label',
			{ htmlFor: selectId },
			link
				? __('Link to a different session', 'dantian-course-cadence')
				: __('Link to a session', 'dantian-course-cadence')
		),
		createElement(SessionSelect, {
			id: selectId,
			timelineId: prompt.timeline_id,
			value: chosen ? chosen.session_id : 0,
			onChange: (session) => {
				setChosen(session);
				setError('');
			},
			fetchJSON,
			disabled: busy,
			describedBy: [helpId, error ? errorId : ''].filter(Boolean).join(' '),
			noneLabel: __('Choose a session', 'dantian-course-cadence'),
		}),
		laterWeek && sentCount > 0
			? createElement(ResendChoice, {
					id: `${selectId}-resend`,
					checked: resend,
					onChange: setResend,
					disabled: busy,
					count: sentCount,
					week: chosen.week,
				})
			: null,
		createElement(
			'p',
			{ id: helpId, className: 'description' },
			__(
				'Linking files the prompt in the week its session falls in. If the session later moves, the prompt stays where it is and is flagged for you to decide.',
				'dantian-course-cadence'
			)
		),
		error
			? createElement(
					'p',
					{ id: errorId, className: 'dcc-field-error', role: 'alert' },
					error
				)
			: null,
		createElement(
			'div',
			{ className: 'dcc-session-link__actions' },
			createElement(
				'button',
				{
					type: 'button',
					className: 'dcc-button dcc-button--secondary dcc-button--sm',
					onClick: doLink,
					disabled: busy || !chosen,
				},
				link
					? __('Change session', 'dantian-course-cadence')
					: __('Link session', 'dantian-course-cadence')
			),
			link
				? createElement(
						'button',
						{
							type: 'button',
							className: 'dcc-button dcc-button--ghost dcc-button--sm',
							onClick: doUnlink,
							disabled: busy,
						},
						__('Unlink', 'dantian-course-cadence')
					)
				: null
		)
	);
};
