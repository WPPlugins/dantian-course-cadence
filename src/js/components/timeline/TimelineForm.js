/**
 * Timeline Form Component
 *
 * Form for editing an existing course timeline. It is rendered only by
 * TimelineEditModal; the create form lives in TimelineModal.
 *
 * @module components/timeline/TimelineForm
 */

const { createElement, useState, useEffect, useRef } = wp.element;
const { __ } = wp.i18n;
import { BreakPeriodsManager } from '../BreakPeriodsManager.js';
import { toYmd } from '../../utils/format.js';
import { announce } from '../../utils/dom.js';
import { DialogFooter } from '../Dialog.js';

// Visible required-field marker. The control's own `required` attribute carries
// the state for assistive technology, so the asterisk is decorative.
const requiredMark = () =>
	createElement(
		'span',
		{ className: 'dcc-required', 'aria-hidden': 'true' },
		'*'
	);

// One-line key for the marker, shown at the top of the form.
const requiredNote = () =>
	createElement(
		'p',
		{ className: 'dcc-form-help-text' },
		__('* Required', 'dantian-course-cadence')
	);

/**
 * Get default form values
 */
const getDefaultTimelineForm = () => ({
	timeline_type: 'fixed',
	start_date: '',
	end_date: '',
	break_periods: [],
});

/**
 * Form values of a stored timeline.
 *
 * @param {Object} timeline - The timeline being edited.
 * @return {Object} Form state.
 */
const buildFormFromTimeline = (timeline) => {
	const type = canonicalTimelineType(timeline.type);
	const rolling = 'rolling' === type;
	return {
		timeline_type: type,
		start_date: rolling ? '' : normalizeTimelineDateValue(timeline.start),
		end_date: rolling ? '' : normalizeTimelineDateValue(timeline.end),
		break_periods: timeline.meta?.break_periods || [],
	};
};

/** Map legacy DB type values to canonical types. */
const LEGACY_TYPE_MAP = { semester: 'fixed', custom: 'fixed', enrolment: 'rolling' };
const canonicalTimelineType = (type) => LEGACY_TYPE_MAP[type] ?? type;

/**
 * Normalize timeline date value to a Y-m-d calendar string (no Date round-trip).
 * @param {string} dateString
 */
const normalizeTimelineDateValue = (dateString) => toYmd(dateString);

/**
 * Timeline type descriptions
 */
const timelineTypeCopy = {
	fixed: __(
		'Fixed period timeline. All students follow the same schedule between defined start and end dates.',
		'dantian-course-cadence'
	),
	rolling: __(
		"Rolling timeline. Each student's week count starts from their own enrolment date — no fixed start or end date needed.",
		'dantian-course-cadence'
	),
};

/**
 * TimelineForm component
 *
 * @param {Object}   props                 - Component props
 * @param {number}   props.courseId        - Selected course ID
 * @param {Function} props.onSuccess       - Success callback; receives (timelineId, message)
 * @param {Function} props.putJSON         - Function to put JSON data
 * @param {Object}   props.editingTimeline - Timeline being edited
 * @param {Function} props.onSaved         - Called after a save, once onSuccess has run
 * @param {Function} props.onCancel        - Cancel button callback; the dialog decides whether to ask first
 * @param {Object}   props.stateRef        - Ref the form keeps `{ dirty, submitting }` in, for the dialog
 * @return {Element} React element
 */
export const TimelineForm = ({
	courseId,
	onSuccess,
	putJSON,
	editingTimeline,
	onSaved,
	onCancel,
	stateRef,
}) => {
	const [form, setForm] = useState(() =>
		editingTimeline
			? buildFormFromTimeline(editingTimeline)
			: getDefaultTimelineForm()
	);
	// Visible inline error only. Success closes the dialog, so it is announced
	// through the persistent live region instead (announce()).
	const [error, setError] = useState('');

	// `submitting` drives the busy UI; the ref is the synchronous guard that
	// ignores a second submit fired before React re-renders.
	const [submitting, setSubmitting] = useState(false);
	const inFlightRef = useRef(false);

	const showError = (message) => {
		setError(message);
		announce(message, 'assertive');
	};

	useEffect(() => {
		setError('');

		if (editingTimeline) {
			setForm(buildFormFromTimeline(editingTimeline));
		}
	}, [editingTimeline]);

	// Tell the dialog, which owns Escape and the close button, what closing would lose.
	useEffect(() => {
		stateRef.current = {
			dirty:
				!!editingTimeline &&
				JSON.stringify(form) !==
					JSON.stringify(buildFormFromTimeline(editingTimeline)),
			submitting,
		};
	});

	const handleSubmit = async (event) => {
		event.preventDefault();

		if (inFlightRef.current) {
			return;
		}
		inFlightRef.current = true;
		setSubmitting(true);

		const payload = {
			course_id: courseId,
			timeline_type: form.timeline_type,
			start_date: form.start_date,
			end_date: form.end_date,
			meta: {
				// Breaks are a Fixed-period setting and the editor hides them for Rolling, so a
				// Rolling save clears any breaks left from an earlier Fixed setup (H4).
				break_periods:
					'rolling' === form.timeline_type ? [] : form.break_periods || [],
			},
		};

		try {
			const response = await putJSON(
				`timelines/${editingTimeline.id}`,
				payload
			);

			// JS-2: validate the response shape before treating the save as confirmed.
			if (!response) {
				showError(
					__(
						'The timeline could not be confirmed — please reload and try again.',
						'dantian-course-cadence'
					)
				);
				return;
			}

			// The workspace shows and announces the outcome once this form and its
			// dialog are gone (RF-10), so the form does not announce it too.
			if (onSuccess) {
				onSuccess(
					editingTimeline.id,
					__('Timeline updated.', 'dantian-course-cadence')
				);
			}

			onSaved();
		} catch (err) {
			showError(err.message);
		} finally {
			inFlightRef.current = false;
			setSubmitting(false);
		}
	};

	return createElement(
		'form',
		{ className: 'dcc-form', onSubmit: handleSubmit },
		form.timeline_type !== 'rolling' && requiredNote(),
		// The dialog's own title already says "Edit timeline".
		createElement(
			'div',
			{ className: 'dcc-form-row' },
			createElement(
				'label',
				{ htmlFor: 'dcc-timeline-type' },
				__('Type', 'dantian-course-cadence')
			),
			createElement(
				'select',
				{
					id: 'dcc-timeline-type',
					value: form.timeline_type,
					disabled: submitting,
					onChange: (event) =>
						setForm({ ...form, timeline_type: event.target.value }),
				},
				createElement(
					'option',
					{ value: 'fixed' },
					__('Fixed period', 'dantian-course-cadence')
				),
				createElement(
					'option',
					{ value: 'rolling' },
					__('Rolling', 'dantian-course-cadence')
				)
			)
		),
		form.timeline_type !== 'rolling' &&
		createElement(
			'div',
			{ className: 'dcc-form-row' },
			createElement(
				'label',
				{ htmlFor: 'dcc-timeline-start-date' },
				__('Start date', 'dantian-course-cadence'),
				' ',
				requiredMark()
			),
			createElement('input', {
				id: 'dcc-timeline-start-date',
				type: 'date',
				value: form.start_date,
				readOnly: submitting,
				onChange: (event) =>
					setForm({ ...form, start_date: event.target.value }),
				required: true,
			})
		),
		form.timeline_type !== 'rolling' &&
		createElement(
			'div',
			{ className: 'dcc-form-row' },
			createElement(
				'label',
				{ htmlFor: 'dcc-timeline-end-date' },
				__('End date', 'dantian-course-cadence'),
				' ',
				requiredMark()
			),
			createElement('input', {
				id: 'dcc-timeline-end-date',
				type: 'date',
				value: form.end_date,
				readOnly: submitting,
				min: form.start_date || undefined,
				onChange: (event) =>
					setForm({ ...form, end_date: event.target.value }),
				required: true,
			})
		),
		createElement(
			'p',
			{ className: 'dcc-hint' },
			timelineTypeCopy[form.timeline_type]
		),
		form.timeline_type !== 'rolling' &&
		createElement(BreakPeriodsManager, {
			breakPeriods: form.break_periods || [],
			locked: submitting,
			onChange: (breaks) => setForm({ ...form, break_periods: breaks }),
		}),
		createElement(DialogFooter, {
			status:
				error &&
				createElement(
					'p',
					{ className: 'dcc-form-status dcc-form-error' },
					error
				),
			secondary: createElement(
				'button',
				{
					type: 'button',
					className: 'dcc-button dcc-button--ghost',
					onClick: onCancel,
				},
				__('Cancel', 'dantian-course-cadence')
			),
			primary: createElement(
				'button',
				{
					type: 'submit',
					className: 'dcc-button',
					// aria-disabled (not disabled) keeps the focused button focusable;
					// handleSubmit ignores a submit while one is in flight.
					'aria-disabled': submitting ? 'true' : undefined,
					'aria-busy': submitting ? 'true' : undefined,
				},
				submitting
					? __('Updating…', 'dantian-course-cadence')
					: __('Update timeline', 'dantian-course-cadence')
			),
		})
	);
};
