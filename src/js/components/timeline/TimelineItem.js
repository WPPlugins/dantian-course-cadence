/**
 * Timeline Item Component
 *
 * Displays a timeline card with details and action buttons.
 *
 * @module components/timeline/TimelineItem
 */

const { createElement } = wp.element;
const { __, sprintf } = wp.i18n;
import { formatDate, formatTimelineType } from '../../utils/format.js';

/**
 * A rolling timeline has no calendar range: the server stores its creation time
 * as `start` and a far-future sentinel as `end`, neither of which means anything
 * to the user. The REST payload carries the canonical `type` token.
 *
 * @param {Object} timeline - Timeline object with a canonical `type`
 * @return {boolean} True when the timeline is rolling
 */
const isRolling = (timeline) => 'rolling' === timeline.type;

/**
 * The saved break periods of a timeline, from the list response's `meta`.
 *
 * @param {Object} timeline - Timeline object, optionally with meta.break_periods
 * @return {Array<Object>} Break periods that have both dates, in saved order
 */
const savedBreaks = (timeline) => {
	const breaks = timeline.meta?.break_periods;
	return Array.isArray(breaks)
		? breaks.filter((b) => b && b.start_date && b.end_date)
		: [];
};

/**
 * Whether the timeline's emails are paused (`meta.email_paused`, set by /email-pause).
 *
 * @param {Object} timeline - Timeline object, optionally with meta.email_paused
 * @return {boolean} True when the weekly dispatch skips this timeline
 */
const isEmailPaused = (timeline) => true === timeline.meta?.email_paused;

/**
 * The words that tell this timeline apart from its neighbours in an accessible name.
 *
 * @param {Object} timeline - Timeline object
 * @return {string} "Rolling", or "from <start> to <end>"
 */
const timelineName = (timeline) =>
	isRolling(timeline)
		? formatTimelineType(timeline.type)
		: sprintf(
				/* translators: %1$s: start date, %2$s: end date */
				__('from %1$s to %2$s', 'dantian-course-cadence'),
				formatDate(timeline.start),
				formatDate(timeline.end)
		  );

/**
 * One break as a line of text: "Break: Reading week, 2 Mar – 6 Mar".
 *
 * @param {Object} period - Break period with start_date, end_date and an optional name
 * @return {string} Translated line
 */
const breakLabel = (period) => {
	const start = formatDate(period.start_date);
	const end = formatDate(period.end_date);
	return period.name
		? sprintf(
				/* translators: 1: break name (e.g. "Reading week"), 2: break start date, 3: break end date */
				__('Break: %1$s, %2$s – %3$s', 'dantian-course-cadence'),
				period.name,
				start,
				end
		  )
		: sprintf(
				/* translators: 1: break start date, 2: break end date */
				__('Break: %1$s – %2$s', 'dantian-course-cadence'),
				start,
				end
		  );
};

/**
 * TimelineItem component
 *
 * @param {Object}   props               - Component props
 * @param {Object}   props.timeline      - Timeline object with id, type, start, end
 * @param {boolean}  props.selected      - Whether this timeline is currently selected
 * @param {Function} props.onSelect      - Callback when timeline is selected
 * @param {Function} props.onEdit        - Callback when edit button is clicked
 * @param {Function} props.onDelete      - Callback when delete button is clicked
 * @param {boolean}  props.isDeleting    - Whether delete operation is in progress
 * @param {Function} props.onTogglePause - Called with the timeline to pause or resume its emails
 * @param {boolean}  props.isPausing     - Whether a pause/resume request is in progress
 * @return {Element} React element
 */
export const TimelineItem = ({
	timeline,
	selected,
	onSelect,
	onEdit,
	onDelete,
	isDeleting,
	onTogglePause,
	isPausing,
}) => {
	const rolling = isRolling(timeline);
	// H6: the per-timeline email pause the weekly dispatch, retries and alerts honour.
	const paused = isEmailPaused(timeline);
	const which = timelineName(timeline);
	// A Rolling timeline has no breaks (H4): a break left from an earlier Fixed setup is not listed.
	const breaks = rolling ? [] : savedBreaks(timeline);

	return createElement(
		'article',
		{
			className: `dcc-timeline-card${selected ? ' is-selected' : ''}`,
			// Stable hook for tests and deep links: the card's identity is its timeline id,
			// never its position in a list that sorts by start date.
			'data-timeline-id': String(timeline.id),
		},
		createElement(
			'button',
			{
				type: 'button',
				className: 'dcc-timeline-card__select',
				onClick: () => onSelect(timeline.id),
				'aria-pressed': selected ? 'true' : 'false',
				// No aria-label: the visible text is the accessible name (WCAG 2.5.3),
				// and aria-pressed carries the selected state.
			},
			createElement(
				'span',
				{ className: 'dcc-timeline-meta' },
				createElement(
					'strong',
					null,
					__('Type:', 'dantian-course-cadence')
				),
				' ',
				formatTimelineType(timeline.type)
			),
			rolling
				? createElement(
						'span',
						null,
						__(
							"Starts at each student's enrolment",
							'dantian-course-cadence'
						)
				  )
				: [
						createElement(
							'span',
							{ key: 'start' },
							sprintf(
								/* translators: %s: timeline start date */
								__('Starts: %s', 'dantian-course-cadence'),
								formatDate(timeline.start)
							)
						),
						createElement(
							'span',
							{ key: 'end' },
							sprintf(
								/* translators: %s: timeline end date */
								__('Ends: %s', 'dantian-course-cadence'),
								formatDate(timeline.end)
							)
						),
				  ]
		),
		// R26: the saved breaks, so a reopened timeline does not look break-free.
		// Outside the select button: a list is not phrasing content.
		breaks.length > 0 &&
			createElement(
				'ul',
				{ className: 'dcc-timeline-breaks' },
				breaks.map((period, index) =>
					createElement(
						'li',
						{ key: `${period.start_date}-${index}` },
						breakLabel(period)
					)
				)
			),
		paused &&
			createElement(
				'p',
				{ className: 'dcc-timeline-paused' },
				createElement(
					'span',
					{ className: 'dcc-badge dcc-badge--compact dcc-badge--paused' },
					__('Emails paused', 'dantian-course-cadence')
				),
				' ',
				__(
					'The weekly dispatch skips this timeline, and its failed weekly emails are not retried, until you resume it. Catch-up emails still send, and students can still see their guidance online.',
					'dantian-course-cadence'
				)
			),
		createElement(
			'div',
			{ className: 'dcc-timeline-actions' },
			createElement(
				'button',
				{
					type: 'button',
					className: 'dcc-button dcc-button--ghost',
					onClick: () => onEdit(timeline),
					'aria-label': rolling
						? sprintf(
								/* translators: %s: timeline type (e.g. "Rolling") */
								__('Edit timeline (%s)', 'dantian-course-cadence'),
								formatTimelineType(timeline.type)
						  )
						: sprintf(
								/* translators: %1$s: start date, %2$s: end date */
								__(
									'Edit timeline from %1$s to %2$s',
									'dantian-course-cadence'
								),
								formatDate(timeline.start),
								formatDate(timeline.end)
						  ),
				},
				__('Edit timeline', 'dantian-course-cadence')
			),
			createElement(
				'button',
				{
					type: 'button',
					className: 'dcc-button dcc-button--ghost',
					onClick: () => onTogglePause(timeline),
					// aria-disabled (not disabled) keeps focus on the button while it saves (M7).
					'aria-disabled': isPausing ? 'true' : undefined,
					'aria-label': paused
						? sprintf(
								/* translators: %s: which timeline ("Rolling", or "from <start> to <end>") */
								__(
									'Resume emails for the timeline %s',
									'dantian-course-cadence'
								),
								which
						  )
						: sprintf(
								/* translators: %s: which timeline ("Rolling", or "from <start> to <end>") */
								__(
									'Pause emails for the timeline %s',
									'dantian-course-cadence'
								),
								which
						  ),
				},
				(() => {
					if (isPausing) {
						return __('Saving…', 'dantian-course-cadence');
					}
					return paused
						? __('Resume emails', 'dantian-course-cadence')
						: __('Pause emails', 'dantian-course-cadence');
				})()
			),
			createElement(
				'button',
				{
					type: 'button',
					className: 'dcc-button dcc-button--link',
					onClick: () => onDelete(timeline),
					disabled: isDeleting,
					'aria-label': rolling
						? sprintf(
								/* translators: %s: timeline type (e.g. "Rolling") */
								__('Delete timeline (%s)', 'dantian-course-cadence'),
								formatTimelineType(timeline.type)
						  )
						: sprintf(
								/* translators: %1$s: start date, %2$s: end date */
								__(
									'Delete timeline from %1$s to %2$s',
									'dantian-course-cadence'
								),
								formatDate(timeline.start),
								formatDate(timeline.end)
						  ),
				},
				isDeleting
					? __('Deleting…', 'dantian-course-cadence')
					: __('Delete', 'dantian-course-cadence')
			)
		)
	);
};
