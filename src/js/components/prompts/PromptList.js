/**
 * Prompt List Component
 *
 * Displays the prompts grouped under one header per week (the week's start date, a "This
 * week" marker and a "Locked for trainers" badge, once, however many prompts the week holds),
 * with the rule behind the lock explained once above the list, an empty state
 * (only after a successful load), or a retryable error (when the load failed).
 *
 * @module components/prompts/PromptList
 */

const { createElement } = wp.element;
const { __, _n, sprintf } = wp.i18n;
import { PromptCard } from './PromptCard.js';
import { formatDate } from '../../utils/format.js';

/**
 * D-44: the week's dispatch, as one phrase. The date is the server's (the one the dispatch preview
 * names, breaks included).
 * The counts are of the week's emails, not of one prompt (C7).
 * - Sent, date passed: "Was due Mon 3 Feb · 24 of 26 emailed for this week" ("Was due Mon 3 Feb · sent" with no recipients now).
 * - Sent ahead of the date (Send now): "4 of 26 sent early · the rest go out Mon 3 Feb", or "All 26 sent early".
 * - Sent, no date (no weekly dispatch sends it): "Sent · 24 of 26 emailed for this week".
 *   With nobody who would receive it now among those sent it, just "Goes out Mon 3 Feb".
 * - Not sent: "Goes out Mon 3 Feb", or "Was due Mon 3 Feb · not sent" once the date has passed.
 * - Not sent and the timeline's email paused: "Email paused" (no week has a dispatch until it resumes).
 * - '' with no date and no recipients (a Rolling timeline), or no date and nothing sent.
 *
 * @param {Object} prompt - The first prompt of the week, carrying `send_date`, `send_past`,
 *                        `send_paused`, `sent`, `received` and `recipients`.
 * @return {string} The phrase, or ''.
 */
const sendState = (prompt) => {
	const date = prompt.send_date ? formatDate(prompt.send_date) : '';
	// A paused fixed timeline, even one with nobody to send to yet: say so for a week nobody had.
	if (prompt.send_paused && !prompt.sent) {
		return __('Email paused', 'dantian-course-cadence');
	}
	// A Rolling week has no shared dispatch and no counts: nothing to say here.
	if (!date && !(prompt.recipients > 0)) {
		return '';
	}
	// The date is the scheduled one: a catch-up may have sent the week later (N-1).
	if (prompt.sent && prompt.send_past && date) {
		return prompt.recipients > 0
			? sprintf(
					/* translators: 1: dispatch date, 2: people sent the week, 3: the week's recipients */
					__(
						'Was due %1$s · %2$d of %3$d emailed for this week',
						'dantian-course-cadence'
					),
					date,
					prompt.received,
					prompt.recipients
				)
			: sprintf(
					/* translators: %s: dispatch date */
					__('Was due %s · sent', 'dantian-course-cadence'),
					date
				);
	}
	if (prompt.sent && date && prompt.received > 0) {
		// Sent ahead of its dispatch (Send now): the date is still to come.
		if (prompt.received >= prompt.recipients) {
			return sprintf(
				/* translators: %d: people already sent the week */
				_n(
					'%d person sent early',
					'All %d sent early',
					prompt.received,
					'dantian-course-cadence'
				),
				prompt.received
			);
		}
		return sprintf(
			/* translators: 1: dispatch date, 2: people already sent the week, 3: the week's recipients */
			__(
				'%2$d of %3$d sent early · the rest go out %1$s',
				'dantian-course-cadence'
			),
			date,
			prompt.received,
			prompt.recipients
		);
	}
	if (prompt.sent && !date) {
		return sprintf(
			/* translators: 1: people sent the week, 2: the week's recipients */
			__('Sent · %1$d of %2$d emailed for this week', 'dantian-course-cadence'),
			prompt.received,
			prompt.recipients
		);
	}
	if (!date) {
		return '';
	}
	return prompt.send_past
		? sprintf(
				/* translators: %s: dispatch date */
				__('Was due %s · not sent', 'dantian-course-cadence'),
				date
			)
		: sprintf(
				/* translators: %s: dispatch date */
				__('Goes out %s', 'dantian-course-cadence'),
				date
			);
};

/**
 * Id of the one note that explains the week lock to an administrator.
 */
const LOCK_NOTE_ID = 'dcc-prompt-lock-note';

/**
 * Whether an administrator's shared lock note covers this prompt's week.
 *
 * Administrators are exempt from the lock and the Edit button beside it works, so the rule is
 * worded for them as a fact about trainers, once for the whole list, and each locked week only
 * carries a badge. A lock of any other kind keeps the server's own sentence on its week.
 *
 * @param {Object}  prompt           - Prompt object carrying `lock_reason` and `lock_kind`.
 * @param {boolean} canManageOptions - Whether the reader is an administrator (exempt from the lock).
 * @return {boolean} True when the week is locked and the shared note explains it.
 */
const isNoted = (prompt, canManageOptions) =>
	canManageOptions &&
	!!prompt.lock_reason &&
	('delivered' === prompt.lock_kind || 'past' === prompt.lock_kind);

/**
 * The one sentence that explains the week lock to an administrator.
 *
 * Whole phrases chosen by the set of lock kinds on the list, never concatenated.
 *
 * @param {Array} prompts - Prompt objects in display order.
 * @return {string} The note, or '' when no week is locked for the shared note to explain.
 */
const lockNote = (prompts) => {
	const kinds = new Set(prompts.map((prompt) => prompt.lock_kind));
	const delivered = kinds.has('delivered');
	const past = kinds.has('past');
	if (delivered && past) {
		return __(
			'Weeks marked Locked for trainers have been delivered or are in the past: trainers can no longer edit them. As an administrator you can still edit them.',
			'dantian-course-cadence'
		);
	}
	if (delivered) {
		return __(
			'Weeks marked Locked for trainers have been delivered: trainers can no longer edit them. As an administrator you can still edit them.',
			'dantian-course-cadence'
		);
	}
	if (past) {
		return __(
			'Trainers can no longer edit past weeks. As an administrator you can still edit them.',
			'dantian-course-cadence'
		);
	}
	return '';
};

/**
 * Group consecutive prompts of the same week, keeping the server's order.
 *
 * @param {Array} prompts - Prompt objects in display order.
 * @return {Array<{week: number, prompts: Array}>} One group per run of the same week.
 */
const groupByWeek = (prompts) => {
	const groups = [];
	prompts.forEach((prompt) => {
		const last = groups[groups.length - 1];
		if (last && last.week === prompt.week) {
			last.prompts.push(prompt);
		} else {
			groups.push({ week: prompt.week, prompts: [prompt] });
		}
	});
	return groups;
};

/**
 * The break periods that fall between two consecutive week groups.
 *
 * A break sits after the earlier week's start and before the later week's start: the weeks
 * after it were pushed back by it, so the gap between the two dates is where it belongs.
 * Dates are compared as 'Y-m-d' strings (site-local calendar days, no Date objects, so a DST
 * change cannot move a day). A break before the first group or after the last has no pair of
 * weeks around it and is not listed here.
 *
 * @param {Array}  breaks  - Saved break periods ({ name, start_date, end_date }).
 * @param {string} earlier - 'Y-m-d' start of the earlier week group.
 * @param {string} later   - 'Y-m-d' start of the later week group.
 * @return {Array<Object>} Breaks between the two weeks, in start-date order.
 */
const breaksBetween = (breaks, earlier, later) => {
	if (!earlier || !later) {
		return [];
	}
	const from = earlier.slice(0, 10);
	const to = later.slice(0, 10);
	return breaks
		.filter((b) => {
			const start = String(b.start_date).slice(0, 10);
			return start >= from && start < to;
		})
		.sort((a, b) => (a.start_date < b.start_date ? -1 : 1));
};

/**
 * One break as a sentence: "Break: Reading week, 2 Mar – 6 Mar. No prompts are sent these weeks."
 *
 * @param {Object} period - Break period with start_date, end_date and an optional name.
 * @return {string} Translated sentence.
 */
const breakSentence = (period) => {
	const start = formatDate(period.start_date);
	const end = formatDate(period.end_date);
	return period.name
		? sprintf(
				/* translators: 1: break name (e.g. "Reading week"), 2: break start date, 3: break end date */
				__(
					'Break: %1$s, %2$s – %3$s. No prompts are sent these weeks.',
					'dantian-course-cadence'
				),
				period.name,
				start,
				end
			)
		: sprintf(
				/* translators: 1: break start date, 2: break end date */
				__(
					'Break: %1$s – %2$s. No prompts are sent these weeks.',
					'dantian-course-cadence'
				),
				start,
				end
			);
};

/**
 * PromptList component
 *
 * @param {Object}   props                  - Component props
 * @param {Array}    props.prompts          - Array of prompt objects
 * @param {string}   props.status           - Load status: 'ok' or 'error'
 * @param {string}   props.errorMessage     - Visible message for the 'error' status
 * @param {Function} props.onRetry          - Callback to load the prompts again
 * @param {Function} props.onEdit           - Callback when edit button is clicked
 * @param {Function} props.onDelete         - Callback when delete button is clicked
 * @param {number}   props.deletingPromptId - ID of prompt currently being deleted
 * @param {string}   props.courseName       - Selected course name, for display-only subject rendering
 * @param {boolean}  props.canManageOptions - Whether the reader is an administrator (exempt from the week lock)
 * @param {Array}    props.breakPeriods     - The selected timeline's saved breaks, listed between the weeks they separate
 * @return {Element} React element
 */
export const PromptList = ({
	prompts,
	status,
	errorMessage,
	onRetry,
	onEdit,
	onDelete,
	deletingPromptId,
	courseName,
	canManageOptions = false,
	breakPeriods = [],
}) => {
	if ('error' === status) {
		return createElement(
			'div',
			{ className: 'dcc-empty-state' },
			createElement(
				'p',
				{ className: 'dcc-notice dcc-notice--error' },
				errorMessage ||
					__('Could not load prompts.', 'dantian-course-cadence')
			),
			createElement(
				'button',
				{
					type: 'button',
					className: 'dcc-button dcc-button--secondary',
					onClick: () => onRetry(),
				},
				__('Try again', 'dantian-course-cadence')
			)
		);
	}

	if (!prompts.length) {
		// "Nothing drafted" is only true after a successful load.
		if ('ok' !== status) {
			return null;
		}

		return createElement(
			'p',
			null,
			__('No prompts drafted yet.', 'dantian-course-cadence')
		);
	}

	const groups = groupByWeek(prompts);
	const breaks = (Array.isArray(breakPeriods) ? breakPeriods : []).filter(
		(b) => b && b.start_date && b.end_date
	);

	const noted = prompts.filter((prompt) => isNoted(prompt, canManageOptions));
	const note = lockNote(noted);

	return createElement(
		'div',
		{ className: 'dcc-prompt-list' },
		note &&
			createElement(
				'p',
				{ id: LOCK_NOTE_ID, className: 'dcc-prompt-list__note' },
				note
			),
		groups.flatMap((group, index) => {
			// The week's state is the same on every prompt of the week.
			const first = group.prompts[0];
			const titleId = `dcc-prompt-week-${group.week}-${index}`;
			const isLocked = !!first.lock_reason;
			const covered = isNoted(first, canManageOptions);

			const section = createElement(
				'section',
				{
					key: `${group.week}-${index}`,
					className: 'dcc-prompt-week-group',
					'aria-labelledby': titleId,
				},
				createElement(
					'div',
					{ className: 'dcc-prompt-week-group__header' },
					createElement(
						'h3',
						{ id: titleId, className: 'dcc-prompt-week-group__title' },
						sprintf(
							/* translators: %s: week number */
							__('Week %s', 'dantian-course-cadence'),
							group.week
						)
					),
					// A week that goes out on its first day names that day once, in the phrase.
					first.week_start &&
						!(
							sendState(first) &&
							(first.send_date || '').slice(0, 10) === first.week_start
						) &&
						createElement(
							'span',
							{ className: 'dcc-prompt-week-group__date' },
							formatDate(first.week_start)
						),
					sendState(first) &&
						createElement(
							'span',
							{ className: 'dcc-prompt-week-group__send' },
							sendState(first)
						),
					first.is_current_week &&
						createElement(
							'span',
							{
								className:
									'dcc-badge dcc-badge--compact dcc-badge--current',
							},
							__('This week', 'dantian-course-cadence')
						),
					// Administrators are exempt from the lock, so the badge describes trainers.
					isLocked &&
						createElement(
							'span',
							{
								className:
									'dcc-badge dcc-badge--compact dcc-badge--locked',
								'aria-describedby': covered
									? LOCK_NOTE_ID
									: undefined,
							},
							__('Locked for trainers', 'dantian-course-cadence')
						)
				),
				// The shared note explains administrators' locks; any other lock keeps the server's sentence.
				isLocked &&
					!covered &&
					createElement(
						'p',
						{ className: 'dcc-prompt-week-group__note' },
						first.lock_reason
					),
				createElement(
					'div',
					{ className: 'dcc-prompt-week-group__cards' },
					group.prompts.map((prompt) =>
						createElement(PromptCard, {
							key: prompt.id,
							prompt,
							onEdit,
							onDelete,
							isDeleting: deletingPromptId === prompt.id,
							courseName,
						})
					)
				)
			);

			// The breaks after this week and before the next one that has prompts. Rows sit
			// beside the week sections, not inside them, and say nothing is sent in the gap.
			const next = groups[index + 1];
			const rows = next
				? breaksBetween(
						breaks,
						first.week_start,
						next.prompts[0].week_start
					).map((period, breakIndex) =>
						createElement(
							'p',
							{
								key: `break-${index}-${breakIndex}`,
								className: 'dcc-prompt-break',
							},
							breakSentence(period)
						)
					)
				: [];

			return [section, ...rows];
		})
	);
};
