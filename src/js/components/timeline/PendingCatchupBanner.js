/**
 * Pending Catch-up Banner + Review Panel (FR-MODEL-002 / W2b)
 *
 * Surfaces students who are behind the content that currently applies to them
 * (because prompts were added, or they enrolled, after the weekly cron had
 * already passed those weeks). Shows a banner when anyone is behind, and a
 * two-axis review panel (weeks × students) where every eligible cell is
 * selected by default and individually deselectable. Nothing sends until the
 * operator clicks Send — deselected students simply stay pending.
 *
 * @module components/timeline/PendingCatchupBanner
 */

import { announce } from '../../utils/dom.js';
import { useLatestRequest } from '../useLatestRequest.js';

const {
	createElement,
	memo,
	useState,
	useEffect,
	useCallback,
	useMemo,
	useRef,
} = wp.element;
const { __, _n, sprintf } = wp.i18n;

const cellKey = (userId, week) => `${userId}:${week}`;

/**
 * Count phrase for students ("1 student" / "3 students"). Each count gets its
 * own plural-aware string; sentences compose these via whole-string templates.
 *
 * @param {number} count - Number of students.
 * @return {string} Localised count phrase.
 */
const studentsPhrase = (count) =>
	sprintf(
		/* translators: %d: number of students */
		_n('%d student', '%d students', count, 'dantian-course-cadence'),
		count
	);

/**
 * Count phrase for weeks ("1 week" / "3 weeks").
 *
 * @param {number} count - Number of weeks.
 * @return {string} Localised count phrase.
 */
const weeksPhrase = (count) =>
	sprintf(
		/* translators: %d: number of weeks */
		_n('%d week', '%d weeks', count, 'dantian-course-cadence'),
		count
	);

const isRecord = (value) =>
	null !== value && 'object' === typeof value && !Array.isArray(value);

/**
 * Coerce a value to a non-negative whole number (0 when it is not one).
 *
 * @param {*} value - Raw value.
 * @return {number} Non-negative integer.
 */
const toCount = (value) => {
	const number = Math.floor(Number(value));
	return Number.isFinite(number) && number > 0 ? number : 0;
};

/**
 * Coerce a value to a sorted, de-duplicated array of positive week numbers.
 *
 * @param {*} value - Raw value.
 * @return {number[]} Week numbers.
 */
const toWeekList = (value) =>
	Array.isArray(value)
		? [...new Set(value.map(toCount).filter((week) => week > 0))].sort(
				(a, b) => a - b
			)
		: [];

// Queued send (PERF-16): poll the job every 2 s, backing off to 5 s after 30 s.
const POLL_FAST_MS = 2000;
const POLL_SLOW_MS = 5000;
const POLL_BACKOFF_AFTER_MS = 30000;
// Consecutive poll failures after which the send is reported as stopped.
const MAX_POLL_ERRORS = 3;
// Watching ends after 15 minutes: a job WP-Cron has not finished by then is
// reported as still running in the background, not polled forever.
const POLL_CEILING_MS = 15 * 60 * 1000;

/**
 * Whether a value is a job id (a UUID, the shape the jobs route accepts).
 *
 * @param {*} value - Raw value.
 * @return {boolean} True for a job id.
 */
const isJobId = (value) =>
	'string' === typeof value && /^[a-f0-9-]{36}$/.test(value);

/**
 * Normalise a queued-send job status (GET …/jobs/{id}). Returns null when the
 * payload is not a job.
 *
 * @param {*} data - Raw REST response.
 * @return {Object|null} Job status with whole-number counts, or null.
 */
const normalizeJob = (data) => {
	if (!isRecord(data) || !isJobId(data.job_id)) {
		return null;
	}
	const out = {
		job_id: data.job_id,
		status: 'string' === typeof data.status ? data.status : '',
	};
	[
		'total',
		'processed',
		'students_sent',
		'students_failed',
		'students_skipped',
		'weeks_sent_total',
	].forEach((key) => {
		out[key] = toCount(data[key]);
	});
	return out;
};

/**
 * Normalise a pending-catchups summary at the fetch boundary so rendering
 * never meets a missing array. Returns null when the payload is not an object.
 *
 * @param {*} data - Raw REST response.
 * @return {Object|null} { students, weeks, dismissed, active_job, total_students, total_queued, total_weeks } or null.
 */
const normalizeSummary = (data) => {
	if (!isRecord(data)) {
		return null;
	}
	const students = (Array.isArray(data.students) ? data.students : [])
		.filter((student) => isRecord(student) && toCount(student.user_id) > 0)
		.map((student) => ({
			user_id: toCount(student.user_id),
			name: 'string' === typeof student.name ? student.name : '',
			missing_weeks: toWeekList(student.missing_weeks),
			// L-13: the automatic catch-up is already queued; the drain sends it.
			queued: true === student.queued,
		}));
	const dismissed = (Array.isArray(data.dismissed) ? data.dismissed : [])
		.filter((entry) => isRecord(entry) && toCount(entry.user_id) > 0)
		.map((entry) => ({
			user_id: toCount(entry.user_id),
			name: 'string' === typeof entry.name ? entry.name : '',
			weeks: toWeekList(entry.weeks),
		}))
		.filter((entry) => entry.weeks.length > 0);
	const weeks = Array.isArray(data.weeks)
		? toWeekList(data.weeks)
		: toWeekList(students.flatMap((student) => student.missing_weeks));
	const activeJob =
		isRecord(data.active_job) && isJobId(data.active_job.job_id)
			? { job_id: data.active_job.job_id }
			: null;
	return {
		students,
		weeks,
		dismissed,
		active_job: activeJob,
		// R12: `total_students` is behind AND sendable now; queued students
		// (the drain mails them) are `total_queued`, never offered a send.
		total_students:
			'undefined' === typeof data.total_students
				? students.filter((student) => !student.queued).length
				: toCount(data.total_students),
		total_queued:
			'undefined' === typeof data.total_queued
				? students.filter((student) => student.queued).length
				: toCount(data.total_queued),
		total_weeks:
			'undefined' === typeof data.total_weeks
				? weeks.length
				: toCount(data.total_weeks),
	};
};

/**
 * Normalise a send/dismiss result. The required key proves the payload is the
 * expected envelope; every listed count is coerced to a whole number.
 *
 * @param {*}        res         - Raw REST response.
 * @param {string}   requiredKey - Key that must be present on a valid result.
 * @param {string[]} countKeys   - Keys to coerce to non-negative integers.
 * @return {Object|null} Map of counts, or null when the shape is unexpected.
 */
const normalizeActionResult = (res, requiredKey, countKeys) => {
	if (!isRecord(res) || 'undefined' === typeof res[requiredKey]) {
		return null;
	}
	const out = {};
	countKeys.forEach((key) => {
		out[key] = toCount(res[key]);
	});
	return out;
};

/**
 * One student's row of the review grid. Memoised on primitive-comparable props
 * (`selectedSig` is the student's ticked weeks as a string), so ticking one
 * checkbox re-renders that student's row only, not the whole students x weeks
 * grid.
 *
 * @param {Object}   props              - Component props.
 * @param {Object}   props.student      - { user_id, name, missing_weeks, queued }.
 * @param {number[]} props.weeks        - Week columns of the grid.
 * @param {string}   props.selectedSig  - This student's ticked weeks, sorted and comma-joined.
 * @param {Function} props.onToggleCell - (userId, week) toggle.
 * @param {Function} props.onToggleRow  - (student, value) set every eligible week.
 * @return {Element} The table row.
 */
const PendingCatchupRow = memo(function PendingCatchupRow({
	student,
	weeks,
	selectedSig,
	onToggleCell,
	onToggleRow,
}) {
	const eligibleWeeks = useMemo(
		() => new Set(student.missing_weeks),
		[student.missing_weeks]
	);
	const selectedWeeks = useMemo(
		() => new Set(selectedSig ? selectedSig.split(',').map(Number) : []),
		[selectedSig]
	);

	// A queued student (L-13) gets a status in place of the All / None controls.
	const nameControls = student.queued
		? [
				createElement(
					'span',
					{ key: 'queued', className: 'dcc-pending-queued' },
					__('Automatic catch-up queued', 'dantian-course-cadence')
				),
		  ]
		: [
				createElement(
					'button',
					{
						key: 'all',
						type: 'button',
						className: 'dcc-pending-linkbtn',
						onClick: () => onToggleRow(student, true),
						'aria-label': sprintf(
							/* translators: %s: student name. The accessible name must start with the visible word "All". */
							__('All: select every week for %s', 'dantian-course-cadence'),
							student.name
						),
					},
					__('All', 'dantian-course-cadence')
				),
				createElement(
					'button',
					{
						key: 'none',
						type: 'button',
						className: 'dcc-pending-linkbtn',
						onClick: () => onToggleRow(student, false),
						'aria-label': sprintf(
							/* translators: %s: student name. The accessible name must start with the visible word "None". */
							__('None: clear every week for %s', 'dantian-course-cadence'),
							student.name
						),
					},
					__('None', 'dantian-course-cadence')
				),
		  ];

	return createElement(
		'tr',
		null,
		createElement(
			'th',
			{ scope: 'row' },
			createElement('span', { className: 'dcc-pending-name' }, student.name),
			...nameControls
		),
		weeks.map((week) => {
			if (!eligibleWeeks.has(week)) {
				return createElement(
					'td',
					{
						key: week,
						className: 'dcc-pending-cell dcc-pending-cell--na',
						'aria-label': __('Not applicable', 'dantian-course-cadence'),
					},
					'—'
				);
			}
			if (student.queued) {
				// L-13: nothing to tick; the queued catch-up covers this student.
				return createElement(
					'td',
					{ key: week, className: 'dcc-pending-cell dcc-pending-cell--na' },
					createElement(
						'span',
						{ className: 'screen-reader-text' },
						__('Queued', 'dantian-course-cadence')
					),
					'—'
				);
			}
			return createElement(
				'td',
				{
					key: week,
					className: 'dcc-pending-cell',
				},
				createElement('input', {
					type: 'checkbox',
					checked: selectedWeeks.has(week),
					onChange: () => onToggleCell(student.user_id, week),
					'aria-label': sprintf(
						/* translators: 1: week number, 2: student name */
						__('Send week %1$d to %2$s', 'dantian-course-cadence'),
						week,
						student.name
					),
				})
			);
		})
	);
});
PendingCatchupRow.displayName = 'PendingCatchupRow';

/**
 * PendingCatchupBanner component.
 *
 * @param {Object}   props            - Component props.
 * @param {number}   props.courseId   - Selected course ID.
 * @param {number}   props.timelineId - Selected timeline ID (resets the panel; no refetch).
 * @param {number}   props.refreshKey - Bumps when prompts change, to recompute.
 * @param {Function} props.fetchJSON  - Fetch JSON helper.
 * @param {Function} props.postJSON   - Post JSON helper.
 * @return {Element|null} React element or null when nobody is behind.
 */
export const PendingCatchupBanner = ({
	courseId,
	timelineId,
	refreshKey,
	fetchJSON,
	postJSON,
}) => {
	// The summary is stored with the course it was loaded for, so a response for
	// a previous course can never be rendered (or sent) under the current one.
	const [loaded, setLoaded] = useState(null);
	const [loading, setLoading] = useState(false);
	// loadError: the summary could not be fetched — blocks the component and
	// offers Retry. actionError: a send/dismiss/restore failed — reported inline
	// beside the retained review grid, with the operator's selection intact.
	const [loadError, setLoadError] = useState(null);
	const [actionError, setActionError] = useState(null);
	const [isOpen, setIsOpen] = useState(false);
	const [selected, setSelected] = useState({});
	const [sending, setSending] = useState(false);
	const [dismissing, setDismissing] = useState(false);
	const [restoringKey, setRestoringKey] = useState('');
	const [result, setResult] = useState(null);
	// 'done' = success styling; 'warning' = nothing sent / partial failure.
	const [resultTone, setResultTone] = useState('done');
	// The queued send being watched: { jobId, total, processed }, or null.
	const [job, setJob] = useState(null);
	const run = useLatestRequest();
	// Job polls have their own latest-request slot, so a poll and a summary
	// reload never abort each other; it aborts on unmount.
	const pollRun = useLatestRequest();
	// The poll timer, the generation that invalidates an older poll chain, and
	// the job id that chain is watching.
	const pollRef = useRef({ timer: null, generation: 0, jobId: '' });
	// The latest completion handlers, read by the poll chain when it settles.
	const jobHandlersRef = useRef({});
	// True from a reported stop until the next send: if the summary reload shows
	// the job still live, the resumed chain's first good poll retracts the stop.
	const stoppedRef = useRef(false);
	const courseRef = useRef(courseId);
	courseRef.current = courseId;
	const summary = loaded && loaded.courseId === courseId ? loaded.data : null;
	const actionErrorRef = useRef(null);
	const rootRef = useRef(null);
	const toggleRef = useRef(null);
	const sendRef = useRef(null);
	const resultRef = useRef(null);
	const panelRef = useRef(null);
	// True once the deep-link arrival has scrolled to and focused the panel, so
	// later toggles and refetches never move the operator again.
	const landedRef = useRef(false);
	// Set after a successful action: once the summary has reloaded, focus is
	// moved to a surviving control if the one the operator used was removed.
	const pendingFocusRef = useRef(false);

	// Auto-open the review panel when arriving from the Overview page's
	// "Review & send" link (?dhcc_pending=1) — the operator lands directly on
	// the open grid instead of a second click on the banner. The flag stays
	// ARMED through the whole initial load cascade (course → timeline →
	// summary re-fetches each reset isOpen) and disarms only on the first
	// user interaction — clearing it on the first fetch loses the race with
	// the timeline-selection reset and the panel snaps shut again.
	const autoOpenRef = useRef(
		typeof window !== 'undefined' &&
			new URLSearchParams(window.location.search).get('dhcc_pending') === '1'
	);

	// One-shot per navigation: strip the flag from the URL immediately so a
	// refresh or back/forward doesn't re-trigger the auto-open.
	useEffect(() => {
		if (
			autoOpenRef.current &&
			typeof window !== 'undefined' &&
			window.history &&
			window.history.replaceState
		) {
			const cleaned = new URL(window.location.href);
			cleaned.searchParams.delete('dhcc_pending');
			window.history.replaceState({}, document.title, cleaned.toString());
		}
	}, []);

	// Land on the panel once when it opens through the deep link. The panel
	// renders only after the summary fetch, so a #fragment cannot do this: move
	// focus to the region (its aria-label is announced) and scroll it to the top
	// of the viewport. Default scroll behaviour is instant, so reduced-motion
	// preferences are respected. It runs only while the deep-link flag is still
	// armed, so a manual toggle never triggers it.
	useEffect(() => {
		const panel = panelRef.current;
		if (!isOpen || landedRef.current || !autoOpenRef.current || !panel) {
			return;
		}
		landedRef.current = true;
		panel.focus({ preventScroll: true });
		panel.scrollIntoView({ block: 'start' });
	}, [isOpen, summary]);

	// Initialise the selection map to every (student, missing-week) cell. With
	// keepSelection, cells the operator already ticked or unticked keep their
	// state and only newly eligible cells default to selected.
	const selectAll = useCallback((data, keepSelection = false) => {
		setSelected((prev) => {
			const next = {};
			if (data && Array.isArray(data.students)) {
				data.students.forEach((student) => {
					student.missing_weeks.forEach((week) => {
						const key = cellKey(student.user_id, week);
						// A queued student is never pre-selected: the drain sends them.
						const keep = keepSelection && key in prev;
						if (student.queued) {
							next[key] = false;
						} else {
							next[key] = keep ? prev[key] : true;
						}
					});
				});
			}
			return next;
		});
	}, []);

	// Only the latest request may write state: a superseded or unmounted load
	// resolves as stale, so switching courses can never show or send an older
	// course's grid.
	const loadSummary = useCallback(
		async ({ keepSelection = false } = {}) => {
			if (!courseId) {
				// Supersede anything in flight before clearing.
				run(() => Promise.resolve());
				setLoaded(null);
				setLoading(false);
				return;
			}
			setLoading(true);
			setLoadError(null);
			try {
				const outcome = await run(async (signal) => {
					const data = normalizeSummary(
						await fetchJSON(`pending-catchups/${courseId}`, { signal })
					);
					if (!data) {
						throw new Error(
							__(
								'The server sent an unexpected response.',
								'dantian-course-cadence'
							)
						);
					}
					return data;
				});
				if (outcome.stale) {
					return;
				}
				const data = outcome.data;
				setLoaded({ courseId, data });
				selectAll(data, keepSelection);
				// Stays armed (no clearing here) — see autoOpenRef above.
				if (autoOpenRef.current && data.total_students > 0) {
					setIsOpen(true);
				}
				setLoading(false);
			} catch (err) {
				setLoadError(err.message);
				setLoading(false);
				announce(
					sprintf(
						/* translators: %s: error message */
						__(
							'Could not load pending catch-ups: %s',
							'dantian-course-cadence'
						),
						err.message
					),
					'assertive'
				);
			}
		},
		[courseId, fetchJSON, selectAll, run]
	);

	// Fetch the summary when the course changes or the parent bumps refreshKey
	// (a prompt or timeline write). The server computes it from the course's
	// active timeline, so selecting another timeline card does not need a new
	// request — and must not re-run selectAll(), which would wipe the
	// operator's deselections.
	useEffect(() => {
		loadSummary();
		// refreshKey is a deliberate refetch trigger: loadSummary does not read it.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [courseId, refreshKey]);

	// Reset the panel whenever the view it described changes: a different
	// course or timeline, or a bumped refreshKey. This is a UI reset only.
	useEffect(() => {
		// While the deep-link auto-open is armed, the initial course/timeline
		// cascade must not snap the panel shut between re-fetches.
		if (!autoOpenRef.current) {
			setIsOpen(false);
		}
		setResult(null);
		setActionError(null);
	}, [courseId, timelineId, refreshKey]);

	// Selection handlers and the derived payload live above the early returns
	// (rules of hooks) and are stable, so the memoised rows below only re-render
	// when their own student's selection changes.
	const toggleCell = useCallback((userId, week) => {
		const key = cellKey(userId, week);
		setSelected((prev) => ({ ...prev, [key]: !prev[key] }));
	}, []);

	const toggleRow = useCallback((student, value) => {
		setSelected((prev) => {
			const next = { ...prev };
			student.missing_weeks.forEach((week) => {
				next[cellKey(student.user_id, week)] = value;
			});
			return next;
		});
	}, []);

	// The send/dismiss payload ({ user_id, weeks }[] of ticked cells), and per
	// student the ticked weeks as a sorted, comma-joined string so a row's prop
	// compares by value.
	const { payload, rowSigs } = useMemo(() => {
		const sigs = new Map();
		if (!summary) {
			return { payload: [], rowSigs: sigs };
		}
		const entries = summary.students
			.filter((student) => !student.queued)
			.map((student) => ({
				user_id: student.user_id,
				weeks: student.missing_weeks.filter(
					(week) => selected[cellKey(student.user_id, week)]
				),
			}))
			.filter((entry) => entry.weeks.length > 0);
		entries.forEach((entry) => {
			sigs.set(
				entry.user_id,
				[...entry.weeks].sort((a, b) => a - b).join(',')
			);
		});
		return { payload: entries, rowSigs: sigs };
	}, [summary, selected]);

	// Stop watching a queued send: the pending timer is cleared and any poll
	// still in flight is invalidated by the generation bump.
	const stopPolling = useCallback(() => {
		clearTimeout(pollRef.current.timer);
		pollRef.current = {
			timer: null,
			generation: pollRef.current.generation + 1,
			jobId: '',
		};
	}, []);

	// Watch a queued send with a setTimeout chain (never setInterval, so polls
	// cannot overlap): every 2 s, every 5 s after the first 30 s. The chain
	// ends at done or failed, after MAX_POLL_ERRORS consecutive failures, at
	// once when the job is gone (404), or after POLL_CEILING_MS.
	const startPolling = useCallback(
		(jobId, forCourse) => {
			stopPolling();
			const generation = pollRef.current.generation;
			pollRef.current.jobId = jobId;
			const startedAt = Date.now();
			const isCurrent = () => generation === pollRef.current.generation;
			let errors = 0;
			let last = null;

			const settle = (handler, status) => {
				pollRef.current.jobId = '';
				jobHandlersRef.current[handler](status);
			};

			async function tick() {
				let status;
				try {
					const outcome = await pollRun((signal) =>
						fetchJSON(`pending-catchups/${forCourse}/jobs/${jobId}`, {
							signal,
						})
					);
					if (outcome.stale || !isCurrent()) {
						return;
					}
					status = normalizeJob(outcome.data);
					if (!status) {
						throw new Error('unexpected job status');
					}
				} catch (err) {
					if (!isCurrent()) {
						return;
					}
					errors += 1;
					if (404 === err.status || errors >= MAX_POLL_ERRORS) {
						settle('onStopped', last);
						return;
					}
					schedule();
					return;
				}
				errors = 0;
				last = status;
				jobHandlersRef.current.onProgress(status);
				if ('done' === status.status) {
					settle('onDone', status);
				} else if ('failed' === status.status) {
					settle('onStopped', status);
				} else {
					schedule();
				}
			}

			function schedule() {
				const elapsed = Date.now() - startedAt;
				if (elapsed >= POLL_CEILING_MS) {
					settle('onTimedOut', last);
					return;
				}
				const delay =
					elapsed >= POLL_BACKOFF_AFTER_MS ? POLL_SLOW_MS : POLL_FAST_MS;
				pollRef.current.timer = setTimeout(tick, delay);
			}

			schedule();
		},
		[fetchJSON, pollRun, stopPolling]
	);

	// Polling stops on unmount and on a course change: a job belongs to the
	// course it was sent for.
	useEffect(() => {
		setJob(null);
		setSending(false);
		stoppedRef.current = false;
		return stopPolling;
	}, [courseId, stopPolling]);

	// A reload (or a return to this course) while a send is still running
	// resumes watching it. Nothing is announced: the job did not start now.
	const activeJobId =
		summary && summary.active_job ? summary.active_job.job_id : '';
	useEffect(() => {
		if (activeJobId && pollRef.current.jobId !== activeJobId) {
			setSending(true);
			setJob({ jobId: activeJobId, total: 0, processed: 0 });
			startPolling(activeJobId, courseId);
		}
	}, [activeJobId, courseId, startPolling]);

	// The disclosure toggle keeps focus when the panel opens (APG disclosure
	// pattern): the panel is always rendered, `hidden` while collapsed, so the
	// toggle's aria-controls target exists in both states.

	// Outcome of a completed action: shown as visible text and spoken once
	// through the shared persistent announcer (the visible node is not a live
	// region, so it can mount with its text and still be reliable).
	const showResult = (tone, message) => {
		setResultTone(tone);
		setResult(message);
		announce(message);
	};

	// Focus-out half of the disclosure: a send, dismiss or restore can remove
	// the focused control (the panel closes, the Restore button disappears, or
	// the whole banner is replaced by the result). Hand focus to the first
	// surviving successor — the disclosure toggle, else the result message —
	// instead of letting it drop to <body>.
	useEffect(() => {
		if (!pendingFocusRef.current || loading) {
			return;
		}
		pendingFocusRef.current = false;
		const root = rootRef.current;
		if (!root) {
			return;
		}
		const active = root.ownerDocument.activeElement;
		const stranded =
			!active ||
			active === root.ownerDocument.body ||
			!active.isConnected ||
			0 === active.getClientRects().length;
		if (!stranded) {
			return;
		}
		const successor = toggleRef.current || resultRef.current;
		if (successor) {
			successor.focus();
		}
	}, [loading, summary]);

	// An action failure moves focus to the inline error so a keyboard or
	// screen-reader user lands on the message instead of losing their place.
	useEffect(() => {
		if (actionError && actionErrorRef.current) {
			actionErrorRef.current.focus();
		}
	}, [actionError]);

	// Inline action-failure message. The element stays mounted (empty when
	// idle) so the alert is a text change inside an existing live region.
	const renderActionError = () =>
		createElement(
			'span',
			{
				className: 'dcc-field-error',
				role: 'alert',
				tabIndex: -1,
				ref: actionErrorRef,
			},
			actionError || ''
		);

	// Visible progress of a running send: a labelled <progress> and a count.
	// Declared above the early returns: the nothing-pending branch renders it too.
	// Not a live region: the start and the end are announced once each.
	// Named by aria-labelledby as well as <label for>: not every accessible-name
	// implementation takes a <progress>'s name from its associated <label>
	// (Playwright 1.60's does not), and aria-labelledby is honoured by all of them.
	const renderProgress = () => {
		if (!job) {
			return null;
		}
		return createElement(
			'div',
			{ className: 'dcc-pending-progress' },
			createElement(
				'label',
				{
					id: 'dcc-pending-progress-label',
					className: 'dcc-pending-progress__label',
					htmlFor: 'dcc-pending-progress',
				},
				__('Sending catch-up guidance', 'dantian-course-cadence')
			),
			createElement('progress', {
				id: 'dcc-pending-progress',
				'aria-labelledby': 'dcc-pending-progress-label',
				max: Math.max(job.total, 1),
				value: Math.min(job.processed, Math.max(job.total, 1)),
			}),
			createElement(
				'span',
				{ className: 'dcc-pending-progress__text' },
				job.total > 0
					? sprintf(
							/* translators: 1: number of students processed so far, 2: number of students in the send */
							_n(
								'Sent to %1$s of %2$s student…',
								'Sent to %1$s of %2$s students…',
								job.total,
								'dantian-course-cadence'
							),
							job.processed,
							job.total
						)
					: __('Starting the send…', 'dantian-course-cadence')
			)
		);
	};

	// Outcome of a finished send, from the job's totals: the same parts and
	// strings the synchronous send used, without "click Send again" (the job
	// sends the whole selection).
	const finishSend = (status) => {
		const sent = status.students_sent;
		const weeksSent = status.weeks_sent_total;
		const failed = status.students_failed;
		const skipped = status.students_skipped;

		const parts = [];
		if (sent === 0 && failed === 0) {
			parts.push(
				__(
					'Nothing was sent. The selected students have already received these weeks or are no longer eligible.',
					'dantian-course-cadence'
				)
			);
		} else {
			if (sent > 0) {
				parts.push(
					sprintf(
						/* translators: 1: number of students (e.g. "3 students"), 2: number of weeks covered (e.g. "2 weeks"; one email per student) */
						__(
							'Sent catch-up guidance to %1$s covering %2$s.',
							'dantian-course-cadence'
						),
						studentsPhrase(sent),
						weeksPhrase(weeksSent)
					)
				);
			}
			if (failed > 0) {
				parts.push(
					sprintf(
						/* translators: %d: number of students whose email failed to send */
						_n(
							'%d student could not be sent; failed sends are retried automatically.',
							'%d students could not be sent; failed sends are retried automatically.',
							failed,
							'dantian-course-cadence'
						),
						failed
					)
				);
			}
			if (skipped > 0) {
				parts.push(
					sprintf(
						/* translators: %d: number of students skipped */
						_n(
							'%d student was skipped (already received these weeks or no longer eligible).',
							'%d students were skipped (already received these weeks or no longer eligible).',
							skipped,
							'dantian-course-cadence'
						),
						skipped
					)
				);
			}
		}

		setSending(false);
		setJob(null);
		showResult(sent > 0 && failed === 0 ? 'done' : 'warning', parts.join(' '));

		// Close only when something was actually sent; "nothing sent" keeps the
		// panel open for the next action.
		pendingFocusRef.current = true;
		if (sent > 0) {
			autoOpenRef.current = false;
			// Move focus out of the panel before it closes.
			toggleRef.current?.focus();
			setIsOpen(false);
		}
		loadSummary();
	};

	// A send that stopped (the job failed, the job was lost, or its progress
	// could not be read three times running): report what is known, inline and
	// focused, and re-fetch so the grid shows what actually went out.
	const stopSend = (status) => {
		stoppedRef.current = true;
		setSending(false);
		setJob(null);
		setActionError(
			status && status.total > 0
				? sprintf(
						/* translators: 1: number of students processed so far, 2: number of students in the send */
						_n(
							'Sending stopped after %1$s of %2$s student. Check which catch-ups went out before sending again.',
							'Sending stopped after %1$s of %2$s students. Check which catch-ups went out before sending again.',
							status.total,
							'dantian-course-cadence'
						),
						status.processed,
						status.total
					)
				: __(
						'Sending stopped. Check which catch-ups went out before sending again.',
						'dantian-course-cadence'
					)
		);
		loadSummary({ keepSelection: true });
	};

	// Assigned on every render, above the early returns: a job resumed while
	// nothing is pending renders an early branch, and its poll chain must still
	// find this render's handlers (never an empty object or an older closure).
	// A job reported as stopped that is being watched again (the summary reload
	// still showed it live) retracts the stop at its first good poll: the alert
	// is cleared, the resumption is said once, and focus leaves the emptied
	// alert for Send, which reads "Sending…" again.
	const retractStop = () => {
		stoppedRef.current = false;
		const errorNode = actionErrorRef.current;
		const alertHadFocus =
			!!errorNode && errorNode.ownerDocument.activeElement === errorNode;
		setActionError(null);
		announce(
			__(
				'Sending resumed: the send is still running.',
				'dantian-course-cadence'
			)
		);
		if (alertHadFocus && sendRef.current) {
			sendRef.current.focus();
		}
	};

	// A job still queued or running at the polling ceiling: stop watching and
	// say so politely. Not an error, and no resend prompt: the job carries on
	// server-side and the next summary load resumes watching it.
	const stillRunning = () => {
		setSending(false);
		setJob(null);
		showResult(
			'warning',
			__(
				'The send is still running in the background. Check back later to see which catch-ups went out.',
				'dantian-course-cadence'
			)
		);
	};

	jobHandlersRef.current = {
		onProgress: (status) => {
			if (stoppedRef.current) {
				retractStop();
			}
			setJob({
				jobId: status.job_id,
				total: status.total,
				processed: status.processed,
			});
		},
		onDone: finishSend,
		onStopped: stopSend,
		onTimedOut: stillRunning,
	};

	// Restore (undo) a single dismissed week for a student — the week flags as
	// pending again and becomes sendable.
	const handleRestore = async (userId, week) => {
		setRestoringKey(cellKey(userId, week));
		setActionError(null);
		try {
			const res = await postJSON(`pending-catchups/${courseId}/restore`, {
				students: [{ user_id: userId, weeks: [week] }],
			});
			const remaining = isRecord(res) ? toCount(res.remaining) : 0;
			const parts = [
				sprintf(
					/* translators: %d: week number */
					__('Week %d restored — it is pending again.', 'dantian-course-cadence'),
					week
				),
			];
			// A request handles at most 100 students; say so if any were left.
			if (remaining > 0) {
				parts.push(
					sprintf(
						/* translators: %d: number of students not yet processed */
						_n(
							'%d more student remaining — click Restore again.',
							'%d more students remaining — click Restore again.',
							remaining,
							'dantian-course-cadence'
						),
						remaining
					)
				);
			}
			showResult('done', parts.join(' '));
			pendingFocusRef.current = true;
			loadSummary();
		} catch (err) {
			setActionError(err.message);
		} finally {
			setRestoringKey('');
		}
	};

	// "Dismissed" disclosure — waived weeks stay visible and individually
	// restorable. Rendered both under the review panel and (when nothing is
	// pending any more) on its own.
	const renderDismissedSection = () => {
		if (dismissed.length === 0) {
			return null;
		}
		const totalDismissedWeeks = dismissed.reduce(
			(sum, entry) => sum + entry.weeks.length,
			0
		);
		return createElement(
			'details',
			{ className: 'dcc-pending-dismissed' },
			createElement(
				'summary',
				{ className: 'dcc-pending-dismissed__summary' },
				sprintf(
					/* translators: 1: number of dismissed weeks (e.g. "3 weeks"), 2: number of students they belong to (e.g. "1 student") */
					__(
						'%1$s dismissed (%2$s) — view or restore',
						'dantian-course-cadence'
					),
					weeksPhrase(totalDismissedWeeks),
					studentsPhrase(dismissed.length)
				)
			),
			createElement(
				'p',
				{ className: 'dcc-pending-panel__help' },
				__(
					'These weeks were dismissed without sending — they no longer count as behind. Restore a week to make it pending (and sendable) again. New guidance added to a dismissed week will flag again on its own.',
					'dantian-course-cadence'
				)
			),
			createElement(
				'ul',
				{ className: 'dcc-pending-dismissed__list' },
				dismissed.map((entry) =>
					createElement(
						'li',
						{ key: entry.user_id, className: 'dcc-pending-dismissed__row' },
						createElement(
							'span',
							{ className: 'dcc-pending-name' },
							entry.name
						),
						entry.weeks.map((week) =>
							createElement(
								'button',
								{
									key: week,
									type: 'button',
									className: 'dcc-button dcc-button--secondary dcc-pending-dismissed__restore',
									disabled: restoringKey !== '',
									'aria-busy':
										restoringKey === cellKey(entry.user_id, week)
											? 'true'
											: 'false',
									onClick: () => handleRestore(entry.user_id, week),
									'aria-label': sprintf(
										/* translators: 1: week number, 2: student name */
										__(
											'Restore week %1$d for %2$s',
											'dantian-course-cadence'
										),
										week,
										entry.name
									),
								},
								sprintf(
									/* translators: %d: week number */
									__('Restore week %d', 'dantian-course-cadence'),
									week
								)
							)
						)
					)
				)
			)
		);
	};

	if (loading && !summary) {
		return null;
	}

	if (loadError) {
		return createElement(
			'div',
			{ className: 'dcc-pending-banner dcc-pending-banner--error' },
			createElement(
				'span',
				{ className: 'dcc-pending-banner__text' },
				sprintf(
					/* translators: %s: error message */
					__('Could not load pending catch-ups: %s', 'dantian-course-cadence'),
					loadError
				)
			),
			createElement(
				'button',
				{
					type: 'button',
					className: 'dcc-button dcc-button--secondary',
					onClick: () => loadSummary(),
				},
				__('Retry', 'dantian-course-cadence')
			)
		);
	}

	const dismissed = (summary && summary.dismissed) || [];

	// R12: students whose automatic catch-up is queued, as their own line with
	// no Send control (the drain mails them).
	const queuedCount = summary ? summary.total_queued : 0;
	const queuedLine =
		queuedCount > 0 &&
		createElement(
			'p',
			{ className: 'dcc-pending-queued-total' },
			sprintf(
				/* translators: %d: number of students whose automatic catch-up email is queued */
				_n(
					'%d automatic catch-up queued. It goes out on its own; there is nothing to send.',
					'%d automatic catch-ups queued. They go out on their own; there is nothing to send.',
					queuedCount,
					'dantian-course-cadence'
				),
				queuedCount
			)
		);

	if (!summary || summary.total_students === 0) {
		// Nothing to send — but show the queued automatic catch-ups, a
		// post-action confirmation and the progress of a send still running,
		// and keep any dismissed weeks visible and restorable (a waiver must
		// never be a black hole: with no pending banner left, this disclosure
		// is the only way back).
		if (!result && !job && dismissed.length === 0 && !queuedLine) {
			return null;
		}
		return createElement(
			'div',
			{ className: 'dcc-pending', ref: rootRef },
			queuedLine,
			result &&
				createElement(
					'div',
					{
						className:
							'done' === resultTone
								? 'dcc-pending-banner dcc-pending-banner--done'
								: 'dcc-pending-banner',
						ref: resultRef,
						tabIndex: -1,
					},
					result
				),
			renderProgress(),
			renderActionError(),
			renderDismissedSection()
		);
	}

	const { students, weeks } = summary;

	const toggleColumn = (week, value) => {
		setSelected((prev) => {
			const next = { ...prev };
			students.forEach((student) => {
				if (student.missing_weeks.includes(week)) {
					next[cellKey(student.user_id, week)] = value;
				}
			});
			return next;
		});
	};

	const selectedStudentCount = payload.length;
	const selectedWeekCount = payload.reduce(
		(sum, entry) => sum + entry.weeks.length,
		0
	);

	// Queue the send (202 + job id), then watch the job until it finishes.
	const handleSend = async () => {
		if (sending || payload.length === 0) {
			return;
		}
		const forCourse = courseId;
		stoppedRef.current = false;
		setSending(true);
		setActionError(null);
		setResult(null);
		let queued;
		try {
			const res = await postJSON(`pending-catchups/${forCourse}/send`, {
				students: payload,
			});
			queued = isRecord(res) && isJobId(res.job_id) ? res : null;
			if (!queued) {
				throw new Error(
					__(
						'The server sent an unexpected response. Check which catch-ups went out before sending again.',
						'dantian-course-cadence'
					)
				);
			}
		} catch (err) {
			if (courseRef.current !== forCourse) {
				return;
			}
			setSending(false);
			setActionError(err.message);
			// A request can fail part-way (timeout, expired nonce): re-fetch so the
			// grid shows what actually went out, keeping the operator's ticks.
			loadSummary({ keepSelection: true });
			return;
		}
		if (courseRef.current !== forCourse) {
			return;
		}
		const total = toCount(queued.total);
		setJob({ jobId: queued.job_id, total, processed: 0 });
		announce(
			sprintf(
				/* translators: %s: number of students (e.g. "3 students") */
				__('Sending catch-up guidance to %s.', 'dantian-course-cadence'),
				studentsPhrase(total)
			)
		);
		startPolling(queued.job_id, forCourse);
	};

	// Dismiss the selection WITHOUT sending (W2c) — the ticked weeks stop
	// counting as behind. Reversible from the "Dismissed" disclosure.
	const handleDismiss = async () => {
		// While a send runs Dismiss is aria-disabled (it stays focusable, as Send
		// does): the job may be mailing the very weeks it would dismiss.
		if (sending || payload.length === 0) {
			return;
		}
		autoOpenRef.current = false;
		setDismissing(true);
		setActionError(null);
		try {
			const res = normalizeActionResult(
				await postJSON(`pending-catchups/${courseId}/dismiss`, {
					students: payload,
				}),
				'students_dismissed',
				['students_dismissed', 'weeks_dismissed_total', 'remaining']
			);
			if (!res) {
				throw new Error(
					__(
						'The server sent an unexpected response. Reload to see what was dismissed.',
						'dantian-course-cadence'
					)
				);
			}
			const studentsDismissed = res.students_dismissed;
			const weeksDismissed = res.weeks_dismissed_total;
			const parts = [
				sprintf(
					/* translators: 1: number of weeks (e.g. "3 weeks"), 2: number of students (e.g. "2 students") */
					__(
						'Dismissed %1$s for %2$s — nothing was sent. Restore them any time from the Dismissed list.',
						'dantian-course-cadence'
					),
					weeksPhrase(weeksDismissed),
					studentsPhrase(studentsDismissed)
				),
			];
			// A request handles at most 100 students; the panel stays open for the rest.
			if (res.remaining > 0) {
				parts.push(
					sprintf(
						/* translators: %d: number of students not yet processed */
						_n(
							'%d more student remaining — click Dismiss again.',
							'%d more students remaining — click Dismiss again.',
							res.remaining,
							'dantian-course-cadence'
						),
						res.remaining
					)
				);
			}
			showResult('done', parts.join(' '));
			pendingFocusRef.current = true;
			loadSummary();
		} catch (err) {
			setActionError(err.message);
		} finally {
			setDismissing(false);
		}
	};

	const weeksText = sprintf(
		/* translators: %d: number of weeks */
		_n(
			'%d week of guidance is behind',
			'%d weeks of guidance are behind',
			summary.total_weeks,
			'dantian-course-cadence'
		),
		summary.total_weeks
	);
	const studentsText = studentsPhrase(summary.total_students);

	return createElement(
		'div',
		{ className: 'dcc-pending', ref: rootRef },
		createElement(
			'div',
			{
				className: 'dcc-pending-banner',
			},
			createElement(
				'span',
				{ className: 'dcc-pending-banner__text' },
				sprintf(
					/* translators: 1: weeks-behind phrase, 2: students-affected phrase */
					__('%1$s — %2$s affected.', 'dantian-course-cadence'),
					weeksText,
					studentsText
				)
			),
			createElement(
				'button',
				{
					type: 'button',
					className: 'dcc-button dcc-button--secondary',
					ref: toggleRef,
					onClick: () => {
						// First user interaction disarms the deep-link auto-open.
						autoOpenRef.current = false;
						setIsOpen((open) => !open);
					},
					'aria-expanded': isOpen ? 'true' : 'false',
					'aria-controls': 'dcc-pending-panel',
				},
				isOpen
					? __('Hide review', 'dantian-course-cadence')
					: __('Review & send', 'dantian-course-cadence')
			)
		),
		queuedLine,
		result &&
			createElement(
				'div',
				{
					className:
						'done' === resultTone
							? 'dcc-pending-banner dcc-pending-banner--done'
							: 'dcc-pending-banner',
					ref: resultRef,
					tabIndex: -1,
				},
				result
			),
		renderProgress(),
		createElement(
			'div',
			{
				className: 'dcc-pending-panel',
				id: 'dcc-pending-panel',
				ref: panelRef,
				tabIndex: -1,
				hidden: !isOpen,
				role: 'region',
				'aria-label': __(
					'Pending catch-up review',
					'dantian-course-cadence'
				),
			},
			createElement(
				'p',
				{ className: 'dcc-pending-panel__help' },
				__(
					'Each student receives one email with only the weeks ticked below. Untick anyone you do not want to send to — they stay pending and can be sent later. Or dismiss the ticked weeks to stop them being flagged without sending anything (reversible).',
					'dantian-course-cadence'
				)
			),
			createElement(
				'div',
				{ className: 'dcc-pending-table-wrap' },
				createElement(
					'table',
					{ className: 'dcc-pending-table' },
					createElement(
						'thead',
						null,
						createElement(
							'tr',
							null,
							createElement(
								'th',
								{ scope: 'col' },
								__('Student', 'dantian-course-cadence')
							),
							weeks.map((week) => {
								const weekLabel = sprintf(
									/* translators: %d: week number */
									__('Week %d', 'dantian-course-cadence'),
									week
								);
								return createElement(
									'th',
									{ key: week, scope: 'col' },
									createElement(
										'span',
										{ className: 'dcc-pending-th__label' },
										weekLabel
									),
									createElement(
										'button',
										{
											type: 'button',
											className: 'dcc-pending-linkbtn',
											onClick: () => toggleColumn(week, true),
											'aria-label': sprintf(
												/* translators: %s: week label, e.g. "Week 3". The accessible name must start with the visible word "All". */
												__(
													'All: select every student for %s',
													'dantian-course-cadence'
												),
												weekLabel
											),
										},
										__('All', 'dantian-course-cadence')
									),
									createElement(
										'button',
										{
											type: 'button',
											className: 'dcc-pending-linkbtn',
											onClick: () => toggleColumn(week, false),
											'aria-label': sprintf(
												/* translators: %s: week label, e.g. "Week 3". The accessible name must start with the visible word "None". */
												__(
													'None: clear every student for %s',
													'dantian-course-cadence'
												),
												weekLabel
											),
										},
										__('None', 'dantian-course-cadence')
									)
								);
							})
						)
					),
					createElement(
						'tbody',
						null,
						students.map((student) =>
							createElement(PendingCatchupRow, {
								key: student.user_id,
								student,
								weeks,
								selectedSig: rowSigs.get(student.user_id) || '',
								onToggleCell: toggleCell,
								onToggleRow: toggleRow,
							})
						)
					)
				)
			),
			createElement(
				'div',
				{ className: 'dcc-pending-panel__actions' },
				createElement(
					'button',
					{
						type: 'button',
						className: 'dcc-button',
						ref: sendRef,
						// While a send runs the button stays focusable (aria-disabled,
						// not disabled, so focus is never dropped); a click is a no-op.
						disabled:
							!sending && (dismissing || selectedStudentCount === 0),
						'aria-disabled': sending ? 'true' : undefined,
						'aria-busy': sending ? 'true' : 'false',
						onClick: handleSend,
					},
					sending
						? __('Sending…', 'dantian-course-cadence')
						: sprintf(
								/* translators: 1: number of students (e.g. "3 students"), 2: number of weeks covered (e.g. "2 weeks"; one email per student) */
								__(
									'Send to %1$s (%2$s)',
									'dantian-course-cadence'
								),
								studentsPhrase(selectedStudentCount),
								weeksPhrase(selectedWeekCount)
							)
				),
				createElement(
					'button',
					{
						type: 'button',
						className: 'dcc-button dcc-button--secondary',
						// Unavailable while a send runs, by the same aria-disabled
						// pattern as Send, so it stays focusable; a click is a no-op.
						disabled:
							!sending && (dismissing || selectedStudentCount === 0),
						'aria-disabled': sending ? 'true' : undefined,
						'aria-busy': dismissing ? 'true' : 'false',
						onClick: handleDismiss,
					},
					dismissing
						? __('Dismissing…', 'dantian-course-cadence')
						: sprintf(
								/* translators: %d: number of weeks selected */
								_n(
									'Dismiss %d week — no email',
									'Dismiss %d weeks — no email',
									selectedWeekCount,
									'dantian-course-cadence'
								),
								selectedWeekCount
							)
				),
				renderActionError()
			),
			renderDismissedSection()
		)
	);
};
