/**
 * Timeline Creation Modal Component
 *
 * Modal dialog for creating new timelines or copying existing ones.
 * Supports two modes: "Create New" and "Copy Existing".
 *
 * @module components/timeline/TimelineModal
 */

const { createElement, useState, useEffect, useCallback, useRef } =
	wp.element;
const { __, _n, sprintf } = wp.i18n;
import { BreakPeriodsManager } from '../BreakPeriodsManager.js';
import { Dialog, DialogFooter } from '../Dialog.js';
import { useAsyncResource } from '../useLatestRequest.js';
import {
	formatDate,
	formatTimelineType,
	renderListSubject,
} from '../../utils/format.js';
import { announce } from '../../utils/dom.js';
import { entityLabel } from '../entityLabels.js';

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

/** Tab ids in display order (APG tabs pattern). */
const TAB_ORDER = ['new', 'copy'];

/**
 * Whether a copyable timeline is a rolling one.
 *
 * A rolling timeline stores creation time and the 2099 sentinel as its
 * start/end; neither is meaningful, so the UI shows the type instead.
 *
 * @param {Object} timeline - Normalised copyable timeline.
 * @return {boolean} True for rolling.
 */
const isRollingTimeline = (timeline) =>
	!!timeline && 'rolling' === timeline.type;

/**
 * Normalise the copyable-timelines payload at the fetch boundary.
 *
 * Anything that is not a list of timeline objects becomes an empty list;
 * missing scalar fields get safe defaults so render code never has to guard.
 *
 * @param {*} raw - Response body.
 * @return {Array} Normalised timelines.
 */
const normalizeCopyableTimelines = (raw) => {
	if (!Array.isArray(raw)) {
		return [];
	}

	return raw
		.filter((item) => item && 'object' === typeof item)
		.map((item) => ({
			id: Number(item.id) || 0,
			course_name:
				'string' === typeof item.course_name ? item.course_name : '',
			type: 'string' === typeof item.type ? item.type : '',
			start: 'string' === typeof item.start ? item.start : '',
			end: 'string' === typeof item.end ? item.end : '',
			prompt_count: Number(item.prompt_count) || 0,
		}))
		.filter((item) => item.id > 0);
};

/**
 * Normalise the copy-preview payload at the fetch boundary.
 *
 * @param {*} raw - Response body.
 * @return {Object|null} Normalised preview, or null when the shape is wrong.
 */
const normalizePreview = (raw) => {
	if (
		!raw ||
		'object' !== typeof raw ||
		!raw.stats ||
		'object' !== typeof raw.stats ||
		!Array.isArray(raw.prompts)
	) {
		return null;
	}

	const num = (value) => Number(value) || 0;

	return {
		stats: {
			total_prompts: num(raw.stats.total_prompts),
			student_prompts: num(raw.stats.student_prompts),
			trainer_prompts: num(raw.stats.trainer_prompts),
			both_prompts: num(raw.stats.both_prompts),
			with_approved_edits: num(raw.stats.with_approved_edits),
			edits_differing_from_current: num(
				raw.stats.edits_differing_from_current
			),
		},
		breaks: (Array.isArray(raw.breaks) ? raw.breaks : [])
			.filter((item) => item && 'object' === typeof item)
			.map((item) => ({
				name: 'string' === typeof item.name ? item.name : '',
				start_date:
					'string' === typeof item.start_date ? item.start_date : '',
				end_date: 'string' === typeof item.end_date ? item.end_date : '',
			}))
			.filter((item) => item.start_date && item.end_date),
		prompts: raw.prompts
			.filter(
				(item) =>
					item && item.original && 'object' === typeof item.original
			)
			.map((item) => ({
				edit_differs_from_current: !!item.edit_differs_from_current,
				original: {
					week_number: num(item.original.week_number),
					subject:
						'string' === typeof item.original.subject
							? item.original.subject
							: '',
				},
			})),
	};
};

/**
 * One label/value row in the copy preview statistics.
 *
 * @param {string}  label     - Visible label.
 * @param {number}  value     - Count.
 * @param {boolean} highlight - Whether to use the highlighted style.
 * @return {Element} React element
 */
const renderStat = (label, value, highlight = false) =>
	createElement(
		'div',
		{
			className: highlight ? 'dcc-stat dcc-stat-highlight' : 'dcc-stat',
		},
		createElement('span', { className: 'dcc-stat-label' }, label),
		createElement('span', { className: 'dcc-stat-value' }, value)
	);

/**
 * TimelineCreationModal component
 *
 * @param {Object}   props                            - Component props
 * @param {number}   props.courseId                   - Selected course ID
 * @param {boolean}  props.isOpen                     - Whether modal is open
 * @param {Function} props.onClose                    - Close callback
 * @param {Function} props.onSuccess                  - Success callback; receives (timelineId, message)
 * @param {Array}    props.courses                    - List of all courses
 * @param {Function} props.fetchJSON                  - Function to fetch JSON data
 * @param {Function} props.postJSON                   - Function to post JSON data
 * @param {boolean}  [props.showActiveTimelineNotice] - Warn that the course already has a running timeline
 * @param {Function} [props.returnFocus]              - () => Element|null, focus target at close
 * @param {Function} [props.fallbackFocus]            - () => Element|null, used when returnFocus gives nothing
 * @return {Element|null} React element or null if closed
 */
export const TimelineCreationModal = ({
	courseId,
	isOpen,
	onClose,
	onSuccess,
	courses,
	fetchJSON,
	postJSON,
	showActiveTimelineNotice = false,
	returnFocus,
	fallbackFocus,
}) => {
	const [activeTab, setActiveTab] = useState('new');

	// Create New Tab states
	const [form, setForm] = useState(getDefaultTimelineForm);
	const [status, setStatus] = useState('');
	// statusType drives success/error styling. Set explicitly by the create handler
	// (try/catch) — never inferred from message text. The old
	// status.includes('successfully') matched an English literal against a translated
	// string, so a successful create rendered with the error style in every non-English
	// locale (JS-MED-01).
	const [statusType, setStatusType] = useState('success');

	// Copy Existing Tab states
	const [selectedTimeline, setSelectedTimeline] = useState('');
	const [startDate, setStartDate] = useState('');
	const [includeEdits, setIncludeEdits] = useState(false);
	const [loading, setLoading] = useState(false);
	const [error, setError] = useState(null);
	const [success, setSuccess] = useState(null);
	// Whether the user asked for a preview. The preview itself is a resource keyed on
	// the source timeline and the "include approved edits" option, so changing either
	// refetches it and a superseded response is dropped.
	const [previewOn, setPreviewOn] = useState(false);

	// Post-success close: one timer, owned here. `loading` stays true until the
	// modal has closed, so a second create/copy cannot be submitted in the window,
	// and the timer is cleared on close, on unmount and when the modal is closed
	// from outside - a reopened modal can never be closed by a stale timer.
	const closeTimerRef = useRef(null);
	const latestCloseRef = useRef(null);

	const clearCloseTimer = useCallback(() => {
		if (null !== closeTimerRef.current) {
			clearTimeout(closeTimerRef.current);
			closeTimerRef.current = null;
		}
	}, []);

	const scheduleClose = () => {
		clearCloseTimer();
		// Brief confirmation flash rather than dwelling over the modal's own
		// success text (R-9).
		closeTimerRef.current = setTimeout(() => {
			if (latestCloseRef.current) {
				latestCloseRef.current();
			}
		}, 600);
	};

	useEffect(() => clearCloseTimer, [clearCloseTimer]);

	// Closed from outside during the success window: drop the timer and settle.
	useEffect(() => {
		if (!isOpen && null !== closeTimerRef.current) {
			clearCloseTimer();
			setForm(getDefaultTimelineForm());
			setLoading(false);
		}
	}, [isOpen, clearCloseTimer]);

	// The copyable-timelines list is fetched when the Copy tab is first shown for
	// a course, then kept while the modal stays open: toggling Copy -> New -> Copy
	// must not re-run the GROUP BY and provider lookups behind it. The visited
	// course is stored by id, so a different course invalidates it with no extra
	// render, and the reset on close makes a reopen fetch a fresh list.
	const [copyVisitedCourse, setCopyVisitedCourse] = useState(0);
	useEffect(() => {
		if (!isOpen) {
			setCopyVisitedCourse(0);
		} else if (courseId && 'copy' === activeTab) {
			setCopyVisitedCourse(courseId);
		}
	}, [isOpen, courseId, activeTab]);

	const copyEnabled =
		isOpen &&
		!!courseId &&
		('copy' === activeTab || copyVisitedCourse === courseId);

	// Copyable timelines for the target course.
	const copyList = useAsyncResource(
		copyEnabled
			? (signal) =>
					fetchJSON(`/timelines/copyable?course_id=${courseId}`, {
						signal,
					}).then(normalizeCopyableTimelines)
			: null,
		[copyEnabled, courseId, fetchJSON]
	);

	const previewEnabled = copyEnabled && previewOn && !!selectedTimeline;
	const previewResource = useAsyncResource(
		previewEnabled
			? (signal) =>
					fetchJSON(
						`/timelines/${selectedTimeline}/preview?include_approved_edits=${includeEdits}&start_date=${encodeURIComponent(
							startDate
						)}`,
						{ signal }
					).then((raw) => {
						const normalized = normalizePreview(raw);
						if (!normalized) {
							throw new Error(
								__(
									'Unexpected response from server.',
									'dantian-course-cadence'
								)
							);
						}
						return normalized;
					})
			: null,
		[previewEnabled, selectedTimeline, includeEdits, startDate, fetchJSON]
	);

	const copyListError =
		'error' === copyList.status
			? sprintf(
					/* translators: %s: error message string */
					__('Failed to load timelines: %s', 'dantian-course-cadence'),
					copyList.error && copyList.error.message
						? copyList.error.message
						: ''
			  )
			: '';
	const previewError =
		'error' === previewResource.status
			? sprintf(
					/* translators: %s: error message */
					__('Failed to load preview: %s', 'dantian-course-cadence'),
					previewResource.error && previewResource.error.message
						? previewResource.error.message
						: ''
			  )
			: '';

	// C12: the preview (or its error) is drawn under the buttons, below the visible part of the
	// dialog on most screens. After "Preview Copy" is pressed, focus moves to it, which scrolls it
	// into view. A reload caused by changing an option keeps focus on that option.
	const previewResultRef = useRef(null);
	const previewRequestedRef = useRef(false);
	useEffect(() => {
		if (
			!previewRequestedRef.current ||
			('ok' !== previewResource.status && 'error' !== previewResource.status)
		) {
			return;
		}
		previewRequestedRef.current = false;
		if (previewResultRef.current) {
			previewResultRef.current.focus();
		}
	}, [previewResource.status]);

	// Screen-reader channel for load failures; the visible notices below stay in
	// the Copy panel. The list and preview stay loaded off the Copy tab, so a
	// failure that lands while another tab shows is announced when the operator
	// returns to Copy and can see it, never while its panel is hidden.
	const copyTabShown = 'copy' === activeTab;
	useEffect(() => {
		if (copyListError && copyTabShown) {
			announce(copyListError, 'assertive');
		}
	}, [copyListError, copyTabShown]);
	useEffect(() => {
		if (previewError && copyTabShown) {
			announce(previewError, 'assertive');
		}
	}, [previewError, copyTabShown]);

	// The loading note is plain text (a live region mounted with its message is
	// not reliably announced); the shared announcer speaks the state change.
	const copyListLoading =
		copyEnabled &&
		'copy' === activeTab &&
		('loading' === copyList.status || 'idle' === copyList.status);
	useEffect(() => {
		if (copyListLoading) {
			announce(
				__('Loading available timelines…', 'dantian-course-cadence')
			);
		}
	}, [copyListLoading]);

	// A different course has different copy sources: drop the selection and preview.
	useEffect(() => {
		setSelectedTimeline('');
		setPreviewOn(false);
	}, [courseId]);

	const copyableTimelines =
		'ok' === copyList.status && Array.isArray(copyList.data)
			? copyList.data
			: [];

	// The load's outcome is spoken too. Without it the polite region keeps the
	// "Loading…" message and a screen-reader user never hears the list arrive.
	const copyListLoaded = copyEnabled && copyTabShown && 'ok' === copyList.status;
	const copyableCount = copyableTimelines.length;
	useEffect(() => {
		if (!copyListLoaded) {
			return;
		}
		announce(
			0 === copyableCount
				? entityLabel(
						'no_timelines_to_copy',
						__(
							'No timelines available to copy. Create timelines in other courses first.',
							'dantian-course-cadence'
						)
				  )
				: sprintf(
						/* translators: %d: number of timelines that can be copied */
						_n(
							'%d timeline available to copy',
							'%d timelines available to copy',
							copyableCount,
							'dantian-course-cadence'
						),
						copyableCount
				  )
		);
	}, [copyListLoaded, copyableCount]);
	const preview =
		'ok' === previewResource.status ? previewResource.data : null;

	// Report a copy-tab error visibly and to assistive technology.
	const reportError = (message) => {
		setError(message);
		announce(message, 'assertive');
	};

	// Handle create new timeline
	const handleCreateNew = async (event) => {
		event.preventDefault();

		if (loading || null !== closeTimerRef.current) {
			return;
		}

		if (!courseId) {
			const message = entityLabel(
				'none_selected',
				__('No course selected.', 'dantian-course-cadence')
			);
			setStatusType('error');
			setStatus(message);
			announce(message, 'assertive');
			return;
		}

		setLoading(true);
		setStatus('');
		let closing = false;

		const payload = {
			course_id: courseId,
			timeline_type: form.timeline_type,
			start_date: form.start_date,
			end_date: form.end_date,
			meta: {
				// Breaks are a Fixed-period setting, hidden for Rolling: a Rolling timeline is
				// created without any break typed in before the type was switched (H4).
				break_periods:
					'rolling' === form.timeline_type ? [] : form.break_periods || [],
			},
		};

		try {
			const response = await postJSON('timelines', payload);

			if (!response || typeof response.id === 'undefined') {
				const message = __(
					'Unexpected response from server.',
					'dantian-course-cadence'
				);
				setStatusType('error');
				setStatus(message);
				announce(message, 'assertive');
				return;
			}

			const successMessage = __(
				'Timeline created.',
				'dantian-course-cadence'
			);
			setStatusType('success');
			setStatus(successMessage);

			// The workspace repeats the outcome on screen and aloud once this
			// dialog is gone (RF-10), so the dialog does not announce it too.
			if (onSuccess) {
				onSuccess(response.id, successMessage);
			}

			// Reset and close shortly; submit stays blocked until then.
			closing = true;
			scheduleClose();
		} catch (err) {
			setStatusType('error');
			setStatus(err.message);
			announce(err.message, 'assertive');
		} finally {
			if (!closing) {
				setLoading(false);
			}
		}
	};

	// Handle copy timeline
	const handleCopyTimeline = async (e) => {
		e.preventDefault();

		if (loading || null !== closeTimerRef.current) {
			return;
		}

		if (!selectedTimeline || !courseId || !startDate) {
			reportError(
				__(
					'Please fill in all required fields.',
					'dantian-course-cadence'
				)
			);
			return;
		}

		setLoading(true);
		setError(null);
		setSuccess(null);
		let closing = false;

		try {
			const result = await postJSON(
				`/timelines/${selectedTimeline}/copy`,
				{
					target_course_id: parseInt(courseId, 10),
					start_date: startDate,
					include_approved_edits: includeEdits,
				}
			);

			if (!result || typeof result.timeline_id === 'undefined') {
				reportError(
					__(
						'Unexpected response from server.',
						'dantian-course-cadence'
					)
				);
				return;
			}

			const successMessage = __(
				'Timeline copied. Its prompts are dated from the new start date.',
				'dantian-course-cadence'
			);
			setSuccess(successMessage);

			// Reset form
			setSelectedTimeline('');
			setStartDate('');
			setPreviewOn(false);

			// The workspace announces the outcome once this dialog is gone (RF-10).
			if (onSuccess) {
				onSuccess(result.timeline_id, successMessage);
			}

			// Close shortly; submit stays blocked until then.
			closing = true;
			scheduleClose();
		} catch (err) {
			// A copy that ran out of time may have been made, so it is not called a failure.
			reportError(
				'timeout' === err.code
					? err.message
					: sprintf(
							/* translators: %s: error message */
							__(
								'Failed to copy timeline: %s',
								'dantian-course-cadence'
							),
							err.message
						)
			);
		} finally {
			if (!closing) {
				setLoading(false);
			}
		}
	};

	const handlePreview = () => {
		if (!selectedTimeline) {
			return;
		}

		previewRequestedRef.current = true;
		if (previewOn) {
			previewResource.reload();
		} else {
			setPreviewOn(true);
		}
	};

	const handleClose = useCallback(() => {
		// Closing inside the success window ends it: the timeline already exists,
		// so reset the form and re-arm submit for the next open.
		if (null !== closeTimerRef.current) {
			clearCloseTimer();
			setForm(getDefaultTimelineForm());
			setLoading(false);
		}
		setStatus('');
		setError(null);
		setSuccess(null);
		setPreviewOn(false);
		onClose();
	}, [onClose, clearCloseTimer]);

	// The timer always calls the newest close handler.
	useEffect(() => {
		latestCloseRef.current = handleClose;
	}, [handleClose]);

	// Escape, the backdrop and the close buttons: refused while a request is out, so a timeline is not
	// created behind a closed dialog. Once it is created, closing early is fine.
	const requestClose = () => {
		if (loading && null === closeTimerRef.current) {
			return;
		}
		handleClose();
	};

	// APG tabs: Arrow keys wrap, Home/End jump; focus follows selection.
	const handleTabKeyDown = (e) => {
		const currentIndex = TAB_ORDER.indexOf(activeTab);
		let nextTab = null;
		if ('ArrowRight' === e.key) {
			nextTab = TAB_ORDER[(currentIndex + 1) % TAB_ORDER.length];
		} else if ('ArrowLeft' === e.key) {
			nextTab =
				TAB_ORDER[
					(currentIndex - 1 + TAB_ORDER.length) % TAB_ORDER.length
				];
		} else if ('Home' === e.key) {
			nextTab = TAB_ORDER[0];
		} else if ('End' === e.key) {
			nextTab = TAB_ORDER[TAB_ORDER.length - 1];
		}

		if (nextTab) {
			e.preventDefault();
			setActiveTab(nextTab);
			// Both tab buttons are always in the DOM, so the target focuses now.
			const target = document.getElementById('dcc-tab-' + nextTab);
			if (target) {
				target.focus();
			}
		}
	};

	if (!isOpen) {
		return null;
	}

	const availableCourses = Array.isArray(courses) ? courses : [];
	const selectedCourse = availableCourses.find(
		(course) => course.id === courseId
	);
	const courseName = selectedCourse
		? selectedCourse.title
		: entityLabel(
				'selected_item',
				__('Selected course', 'dantian-course-cadence')
		  );
	const selectedTimelineData = copyableTimelines.find(
		(t) => t.id === parseInt(selectedTimeline, 10)
	);
	const createButtonText =
		loading && 'new' === activeTab
			? __('Creating…', 'dantian-course-cadence')
			: __('Create timeline', 'dantian-course-cadence');
	const copyTimelineTypeLabel = selectedTimelineData
		? formatTimelineType(selectedTimelineData.type)
		: null;
	const headerTitle = sprintf(
		/* translators: %s: course name */
		__('Create timeline for %s', 'dantian-course-cadence'),
		courseName
	);
	const copyButtonText = loading
		? __('Copying…', 'dantian-course-cadence')
		: __('Copy timeline', 'dantian-course-cadence');
	const rollingRangeLabel = __(
		"Rolling — starts at each student's enrolment",
		'dantian-course-cadence'
	);

	return createElement(
		Dialog,
		{
			labelledBy: 'dcc-modal-title',
			onClose: requestClose,
			returnFocus,
			fallbackFocus,
		},
		createElement(
			'div',
			{ className: 'dcc-modal-header' },
			createElement('h2', { id: 'dcc-modal-title' }, headerTitle),
			createElement(
				'button',
				{
					className: 'dcc-modal-close',
					onClick: requestClose,
					'aria-label': __('Close modal', 'dantian-course-cadence'),
					type: 'button',
				},
				'×'
			)
		),
		showActiveTimelineNotice &&
			createElement(
				'p',
				{
					id: 'dcc-duplicate-timeline-notice',
					className: 'dcc-notice dcc-notice--warning',
				},
				entityLabel(
					'duplicate_timeline',
					__(
						'This course already has a running timeline. Creating another is only needed if you intend to run multiple timelines for this course.',
						'dantian-course-cadence'
					)
				)
			),
		createElement(
			'div',
			{
				className: 'dcc-modal-tabs',
				role: 'tablist',
				'aria-label': __(
					'Timeline creation options',
					'dantian-course-cadence'
				),
				onKeyDown: handleTabKeyDown,
			},
			createElement(
				'button',
				{
					id: 'dcc-tab-new',
					className:
						'new' === activeTab ? 'dcc-tab dcc-tab-active' : 'dcc-tab',
					onClick: () => setActiveTab('new'),
					role: 'tab',
					'aria-selected': 'new' === activeTab,
					'aria-controls': 'dcc-tab-panel-new',
					// Roving tabindex: only the active tab is in the tab order.
					tabIndex: 'new' === activeTab ? 0 : -1,
					type: 'button',
				},
				__('Create New', 'dantian-course-cadence')
			),
			createElement(
				'button',
				{
					id: 'dcc-tab-copy',
					className:
						'copy' === activeTab
							? 'dcc-tab dcc-tab-active'
							: 'dcc-tab',
					onClick: () => setActiveTab('copy'),
					role: 'tab',
					'aria-selected': 'copy' === activeTab,
					'aria-controls': 'dcc-tab-panel-copy',
					tabIndex: 'copy' === activeTab ? 0 : -1,
					type: 'button',
				},
				__('Copy Existing', 'dantian-course-cadence')
			)
		),
		// Create New panel
		createElement(
			'div',
			{
				className: 'dcc-modal-body',
				role: 'tabpanel',
				id: 'dcc-tab-panel-new',
				'aria-labelledby': 'dcc-tab-new',
				hidden: 'new' !== activeTab,
			},
			'new' === activeTab &&
				createElement(
					'form',
					{
						onSubmit: handleCreateNew,
						'aria-label': __(
							'Create new timeline form',
							'dantian-course-cadence'
						),
					},
					form.timeline_type !== 'rolling' && requiredNote(),
					createElement(
						'div',
						{ className: 'dcc-form-row' },
						createElement(
							'label',
							{ htmlFor: 'timeline-type' },
							__('Type', 'dantian-course-cadence')
						),
						createElement(
							'select',
							{
								id: 'timeline-type',
								value: form.timeline_type,
								disabled: loading,
								onChange: (event) =>
									setForm({
										...form,
										timeline_type: event.target.value,
									}),
								'aria-label': __(
									'Timeline type',
									'dantian-course-cadence'
								),
								'aria-describedby': 'timeline-type-help',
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
						),
						createElement(
							'p',
							{
								id: 'timeline-type-help',
								className:
									'dcc-form-help-text dcc-timeline-type-help',
							},
							timelineTypeCopy[form.timeline_type]
						)
					),
					form.timeline_type !== 'rolling' &&
						createElement(
							'div',
							{ className: 'dcc-form-row' },
							createElement(
								'label',
								{ htmlFor: 'timeline-start-date' },
								__('Start date', 'dantian-course-cadence'),
								' ',
								requiredMark()
							),
							createElement('input', {
								id: 'timeline-start-date',
								type: 'date',
								value: form.start_date,
								readOnly: loading,
								onChange: (event) =>
									setForm({
										...form,
										start_date: event.target.value,
									}),
								required: true,
								'aria-required': 'true',
							})
						),
					form.timeline_type !== 'rolling' &&
						createElement(
							'div',
							{ className: 'dcc-form-row' },
							createElement(
								'label',
								{ htmlFor: 'timeline-end-date' },
								__('End date', 'dantian-course-cadence'),
								' ',
								requiredMark()
							),
							createElement('input', {
								id: 'timeline-end-date',
								type: 'date',
								value: form.end_date,
								readOnly: loading,
								onChange: (event) =>
									setForm({
										...form,
										end_date: event.target.value,
									}),
								required: true,
								'aria-required': 'true',
							})
						),
					form.timeline_type !== 'rolling' &&
						createElement(BreakPeriodsManager, {
							breakPeriods: form.break_periods || [],
							locked: loading,
							onChange: (breaks) =>
								setForm({ ...form, break_periods: breaks }),
						}),

					createElement(DialogFooter, {
						// Visible text only: the screen-reader copy goes through announce().
						status:
							status &&
							createElement(
								'p',
								{
									className:
										'success' === statusType
											? 'dcc-form-status dcc-form-success'
											: 'dcc-form-status dcc-form-error',
								},
								status
							),
						secondary: createElement(
							'button',
							{
								type: 'button',
								className: 'dcc-button dcc-button--ghost',
								onClick: requestClose,
								disabled: loading,
								'aria-label': __(
									'Cancel and close modal',
									'dantian-course-cadence'
								),
							},
							__('Cancel', 'dantian-course-cadence')
						),
						primary: createElement(
							'button',
							{
								type: 'submit',
								className: 'dcc-button',
								// aria-disabled (not disabled) keeps focus on the button while
								// it saves; handleCreateNew ignores a second submit.
								'aria-disabled': loading ? 'true' : undefined,
								'aria-busy': loading ? 'true' : 'false',
							},
							createButtonText
						),
					})
				)
		),

		// Copy Existing panel
		createElement(
			'div',
			{
				className: 'dcc-modal-body',
				role: 'tabpanel',
				id: 'dcc-tab-panel-copy',
				'aria-labelledby': 'dcc-tab-copy',
				hidden: 'copy' !== activeTab,
			},
			'copy' === activeTab &&
				createElement(
					'div',
					null,
					success &&
						createElement(
							'div',
							{ className: 'notice notice-success' },
							createElement('p', null, success)
						),
					copyListError &&
						createElement(
							'div',
							{ className: 'notice notice-error' },
							createElement('p', null, copyListError),
							createElement(
								'p',
								null,
								createElement(
									'button',
									{
										type: 'button',
										className: 'dcc-button dcc-button--secondary',
										onClick: copyList.reload,
									},
									__('Try again', 'dantian-course-cadence')
								)
							)
						),
					copyListLoading &&
						createElement(
							'p',
							null,
							__(
								'Loading available timelines…',
								'dantian-course-cadence'
							)
						),
					'ok' === copyList.status &&
						copyableTimelines.length === 0 &&
						createElement(
							'p',
							{ className: 'dcc-hint' },
							entityLabel(
								'no_timelines_to_copy',
								__(
									'No timelines available to copy. Create timelines in other courses first.',
									'dantian-course-cadence'
								)
							)
						),
					'ok' === copyList.status &&
						copyableTimelines.length > 0 &&
						createElement(
							'form',
							{
								onSubmit: handleCopyTimeline,
								className: 'dcc-timeline-copy-form',
							},
							requiredNote(),
							createElement(
								'div',
								{ className: 'dcc-form-row' },
								createElement(
									'label',
									{ htmlFor: 'source-timeline' },
									__(
										'Select Timeline to Copy',
										'dantian-course-cadence'
									),
									' ',
									requiredMark()
								),
								createElement(
									'select',
									{
										id: 'source-timeline',
										value: selectedTimeline,
										disabled: loading,
										onChange: (e) => {
											setSelectedTimeline(e.target.value);
											// A new source needs a new preview request.
											setPreviewOn(false);
										},
										required: true,
									},
									createElement(
										'option',
										{ value: '' },
										__(
											'Select a timeline',
											'dantian-course-cadence'
										)
									),
									copyableTimelines.map((timeline) => {
										// course_name is resolved provider-side
										// in the REST payload (correct for both
										// post-backed and Native providers).
										const courseLabel =
											timeline.course_name ||
											entityLabel(
												'unknown_item',
												__(
													'Unknown course',
													'dantian-course-cadence'
												)
											);
										const typeLabel = formatTimelineType(
											timeline.type
										);
										// A rolling timeline has no fixed range: its stored
										// dates are internal values, so the type stands alone.
										const optionLabel = isRollingTimeline(
											timeline
										)
											? `${courseLabel} — ${typeLabel}`
											: `${courseLabel} — ${typeLabel} (${formatDate(timeline.start)} – ${formatDate(timeline.end)})`;
										return createElement(
											'option',
											{
												key: timeline.id,
												value: timeline.id,
											},
											optionLabel
										);
									})
								)
							),
							selectedTimeline &&
								selectedTimelineData &&
								createElement(
									'div',
									{ className: 'dcc-timeline-info' },
									createElement(
										'p',
										null,
										createElement(
											'strong',
											null,
											__('Timeline:', 'dantian-course-cadence')
										),
										' ',
										sprintf(
											/* translators: %s: timeline type name */
											__('%s timeline', 'dantian-course-cadence'),
											copyTimelineTypeLabel
										)
									),
									createElement(
										'p',
										null,
										createElement(
											'strong',
											null,
											__(
												'Date Range:',
												'dantian-course-cadence'
											)
										),
										' ',
										isRollingTimeline(selectedTimelineData)
											? rollingRangeLabel
											: sprintf(
													/* translators: 1: start date, 2: end date */
													__(
														'%1$s to %2$s',
														'dantian-course-cadence'
													),
													formatDate(
														selectedTimelineData.start
													),
													formatDate(selectedTimelineData.end)
											  )
									),
									createElement(
										'p',
										null,
										createElement(
											'strong',
											null,
											__(
												'Total Prompts:',
												'dantian-course-cadence'
											)
										),
										' ',
										String(selectedTimelineData.prompt_count || 0)
									)
								),
							createElement(
								'div',
								{ className: 'dcc-form-row' },
								createElement(
									'label',
									{ htmlFor: 'copy-start-date' },
									__('New Start Date', 'dantian-course-cadence'),
									' ',
									requiredMark()
								),
								createElement('input', {
									id: 'copy-start-date',
									type: 'date',
									value: startDate,
									readOnly: loading,
									onChange: (e) => setStartDate(e.target.value),
									required: true,
								})
							),
							createElement(
								'div',
								{ className: 'dcc-form-row' },
								createElement(
									'label',
									null,
									createElement('input', {
										type: 'checkbox',
										checked: includeEdits,
										'aria-disabled': loading ? 'true' : undefined,
										onChange: (e) =>
											!loading &&
											setIncludeEdits(e.target.checked),
										'aria-describedby':
											'dcc-copy-include-edits-hint',
									}),
									__(
										'Include approved edit suggestions',
										'dantian-course-cadence'
									)
								),
								createElement(
									'p',
									{
										id: 'dcc-copy-include-edits-hint',
										className: 'dcc-hint',
									},
									__(
										'Off by default: every prompt is copied as it reads now. Turn this on to use an approved suggestion instead of the current text.',
										'dantian-course-cadence'
									)
								)
							),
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
										className: 'dcc-button dcc-button--secondary',
										onClick: handlePreview,
										disabled:
											loading ||
											!selectedTimeline ||
											'loading' === previewResource.status,
									},
									__('Preview Copy', 'dantian-course-cadence')
								),
								primary: createElement(
									'button',
									{
										type: 'submit',
										className: 'dcc-button',
										disabled: !startDate,
										'aria-disabled': loading ? 'true' : undefined,
									},
									copyButtonText
								),
							}),

							previewError &&
								createElement(
									'div',
									{
										className: 'notice notice-error',
										ref: previewResultRef,
										tabIndex: -1,
									},
									createElement('p', null, previewError)
								),
							previewEnabled &&
								'loading' === previewResource.status &&
								createElement(
									'p',
									{ className: 'dcc-hint' },
									__('Loading preview…', 'dantian-course-cadence')
								),
							preview &&
								createElement(
									'div',
									{ className: 'dcc-copy-preview' },
									createElement(
										'h3',
										{ ref: previewResultRef, tabIndex: -1 },
										__('Copy Preview', 'dantian-course-cadence')
									),
									createElement(
										'div',
										{ className: 'dcc-preview-stats' },
										renderStat(
											__(
												'Total Prompts:',
												'dantian-course-cadence'
											),
											preview.stats.total_prompts
										),
										renderStat(
											__(
												'Student Prompts:',
												'dantian-course-cadence'
											),
											preview.stats.student_prompts
										),
										renderStat(
											__(
												'Trainer Prompts:',
												'dantian-course-cadence'
											),
											preview.stats.trainer_prompts
										),
										renderStat(
											__(
												'Student + Trainer Prompts:',
												'dantian-course-cadence'
											),
											preview.stats.both_prompts
										),
										preview.stats.with_approved_edits > 0 &&
											renderStat(
												__(
													'With Approved Edits:',
													'dantian-course-cadence'
												),
												preview.stats.with_approved_edits,
												true
											)
									),
									createElement(
										'p',
										{ className: 'description' },
										includeEdits &&
											preview.stats.with_approved_edits > 0
											? sprintf(
													/* translators: %d: number of prompts using an approved suggestion */
													_n(
														'%d prompt will use an approved suggestion instead of the text it has now.',
														'%d prompts will use an approved suggestion instead of the text they have now.',
														preview.stats.with_approved_edits,
														'dantian-course-cadence'
													),
													preview.stats.with_approved_edits
											  )
											: __(
													'Every prompt will be copied as it reads now.',
													'dantian-course-cadence'
											  )
									),
									// K2: breaks move with the start date; list where they will land.
									preview.breaks.length > 0 &&
										createElement(
											'div',
											{
												className: 'dcc-copy-breaks',
												role: 'note',
											},
											createElement(
												'p',
												{ className: 'description' },
												_n(
													'This break moves with the new start date:',
													'These breaks move with the new start date:',
													preview.breaks.length,
													'dantian-course-cadence'
												)
											),
											createElement(
												'ul',
												null,
												preview.breaks.map(
													(item, index) =>
														createElement(
															'li',
															{ key: index },
															sprintf(
																/* translators: 1: break name, 2: break start date, 3: break end date */
																__(
																	'%1$s: %2$s – %3$s',
																	'dantian-course-cadence'
																),
																item.name ||
																	__(
																		'Break',
																		'dantian-course-cadence'
																	),
																formatDate(
																	item.start_date
																),
																formatDate(
																	item.end_date
																)
															)
														)
												)
											)
										),
									// D3-01: say which approved suggestions differ from the live text, whether or not the option is on.
									preview.stats.edits_differing_from_current >
										0 &&
										createElement(
											'div',
											{
												className: 'dcc-copy-differences',
												role: 'note',
											},
											createElement(
												'p',
												{ className: 'description' },
												sprintf(
													/* translators: %d: number of approved suggestions that differ from the prompt's current text */
													_n(
														'%d approved suggestion differs from the text its prompt has now:',
														'%d approved suggestions differ from the text their prompts have now:',
														preview.stats
															.edits_differing_from_current,
														'dantian-course-cadence'
													),
													preview.stats
														.edits_differing_from_current
												)
											),
											createElement(
												'ul',
												null,
												preview.prompts
													.filter(
														(item) =>
															item.edit_differs_from_current
													)
													.map((item, index) =>
														createElement(
															'li',
															{ key: index },
															sprintf(
																/* translators: 1: week number, 2: prompt subject */
																__(
																	'Week %1$d: %2$s',
																	'dantian-course-cadence'
																),
																item.original.week_number,
																// The subject as a student sees it, not the stored template.
																renderListSubject(
																	item.original.subject,
																	{
																		week: item
																			.original
																			.week_number,
																		courseName:
																			selectedTimelineData
																				? selectedTimelineData.course_name
																				: '',
																	}
																)
															)
														)
													)
											)
										)
								)
						)
				)
		)
	);
};
