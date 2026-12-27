/**
 * Timeline Explorer Component
 *
 * Main component for managing course timelines and prompts.
 * Orchestrates all timeline and prompt operations.
 *
 * @module components/timeline/TimelineExplorer
 */

const { createElement, createInterpolateElement, useState, useEffect, useRef } = wp.element;
const { __, _n, sprintf } = wp.i18n;
import { CourseSelector } from '../CourseSelector.js';
import { Dialog, DialogFooter } from '../Dialog.js';
import { useAsyncResource } from '../useLatestRequest.js';
import { announce, retractAnnouncement } from '../../utils/dom.js';
import { audienceWithTypeLabel } from '../../utils/audience.js';
import { adminConfig } from '../../core/config.js';
import { entityLabel } from '../entityLabels.js';
import { TimelineItem } from './TimelineItem.js';
import { TimelineEditModal } from './TimelineEditModal.js';
import { TimelineCreationModal } from './TimelineModal.js';
import { PromptCreationModal } from '../prompts/PromptCreationModal.js';
import { PromptList } from '../prompts/PromptList.js';
import { PromptEditModal } from '../prompts/PromptEditModal.js';
import { PendingCatchupBanner } from './PendingCatchupBanner.js';

/**
 * Remove the one-shot "Class created!" notice that PHP renders after the
 * create-class redirect, once it has done its job.
 */
const dismissClassCreatedNotice = () => {
	const notice = document.getElementById('dcc-class-created-notice');
	if (notice) {
		notice.remove();
	}
};

/**
 * Strip the one-shot redirect args so a reload does not bring the notice back.
 */
const stripClassCreatedArgs = () => {
	try {
		const url = new URL(window.location.href);
		if (
			url.searchParams.has('dhcc_class_created') ||
			url.searchParams.has('dhcc_new_class_id')
		) {
			url.searchParams.delete('dhcc_class_created');
			url.searchParams.delete('dhcc_new_class_id');
			window.history.replaceState(window.history.state, '', url.toString());
		}
	} catch (e) {
		// Non-critical: the notice simply stays until the next navigation.
	}
};
import { formatDate, renderListSubject } from '../../utils/format.js';

/**
 * Keep the user's chosen class in the address bar so a reload (or a shared
 * link) returns to it. The timeline/prompt/pending args belonged to the
 * previous class, so they are dropped. replaceState: no history spam.
 *
 * @param {number|string} courseId Newly selected class ID.
 */
const rememberSelectedCourse = (courseId) => {
	const id = parseInt(courseId, 10);
	if (!id || id < 1) {
		return;
	}
	try {
		const url = new URL(window.location.href);
		url.searchParams.set('dhcc_course_id', String(id));
		url.searchParams.delete('dhcc_timeline_id');
		url.searchParams.delete('dhcc_prompt_id');
		url.searchParams.delete('dhcc_pending');
		window.history.replaceState(window.history.state, '', url.toString());
	} catch (e) {
		// Non-critical: the selection simply is not remembered across reloads.
	}
};

/** Drop the class link from the address bar once it is known to lead nowhere. */
const forgetCourseLink = () => {
	try {
		const url = new URL(window.location.href);
		[
			'dhcc_course_id',
			'dhcc_timeline_id',
			'dhcc_prompt_id',
			'dhcc_pending',
		].forEach((name) => url.searchParams.delete(name));
		window.history.replaceState(window.history.state, '', url.toString());
	} catch (e) {
		// Non-critical: a reload shows the same message again.
	}
};

const readPromptDeepLink = () => {
	if (typeof window === 'undefined') {
		return null;
	}

	const params = new URLSearchParams(window.location.search);
	const courseId = parseInt(params.get('dhcc_course_id') || '0', 10);
	const timelineId = parseInt(params.get('dhcc_timeline_id') || '0', 10);
	const promptId = parseInt(params.get('dhcc_prompt_id') || '0', 10);

	if (courseId > 0 && timelineId > 0 && promptId > 0) {
		return { courseId, timelineId, promptId };
	}

	// Course-only deep link (?dhcc_course_id=N — e.g. the Overview page's
	// pending-catch-up "Review & send" links): select the course and let the
	// timeline default resolve; the zeroed timeline/prompt ids keep the
	// prompt-modal deep-link effect inert (its timelineId match never passes).
	if (courseId > 0) {
		return { courseId, timelineId: 0, promptId: 0 };
	}

	return null;
};

// Stable empty list so derived "no items" values keep one identity between renders.
const NO_ITEMS = [];

// Stable ids: a focus target is resolved by id at the moment it is needed, never by a
// node captured before a re-render (the list refresh replaces nodes).
const IDS = {
	timelineHeading: 'dcc-timeline-heading',
	promptsHeading: 'dcc-prompts-heading',
	createTimelineTrigger: 'dcc-create-timeline-trigger',
	addPromptTrigger: 'dcc-add-prompt-trigger',
	insertWeekTrigger: 'dcc-insert-week-trigger',
	promptCoverage: 'dcc-prompt-coverage',
};

const focusTargetById = (id) => () => document.getElementById(id);

/**
 * Which weeks of the selected timeline have no prompt a student receives (R2-02).
 *
 * Recomputed from the prompts the explorer holds, so the line follows an add, an edit, a
 * delete or an inserted week without reloading the timeline list. The same rule as
 * TimelineService::coverage(): a prompt counts when its audience is 'student' or 'both';
 * `total` is the timeline's length from the server (0 for a rolling timeline, which has
 * none), and a rolling timeline only reports gaps inside its last written week.
 *
 * @param {Array}  prompts The selected timeline's prompts.
 * @param {number} total   Weeks in a fixed timeline, 0 for a rolling one.
 * @return {{total: number, covered: number, missing: Array<Array<number>>}} Inclusive [first, last] gap ranges.
 */
const studentCoverage = (prompts, total) => {
	const have = new Set();
	prompts.forEach((prompt) => {
		const week = Number(prompt.week) || 0;
		const reaches = 'student' === prompt.audience || 'both' === prompt.audience;
		if (reaches && week >= 1 && (0 === total || week <= total)) {
			have.add(week);
		}
	});
	const last = 0 === total ? Math.max(0, ...have) : total;
	const missing = [];
	let open = 0;
	for (let week = 1; week <= last; week += 1) {
		if (have.has(week)) {
			if (open) {
				missing.push([open, week - 1]);
				open = 0;
			}
		} else if (!open) {
			open = week;
		}
	}
	if (open) {
		missing.push([open, last]);
	}
	return { total, covered: have.size, missing };
};

/**
 * "3", "5–18" — the gap ranges as a comma-separated list.
 *
 * @param {Array<Array<number>>} ranges Inclusive [first, last] week ranges.
 * @return {string} Readable list.
 */
const formatWeekRanges = (ranges) =>
	ranges
		.map(([first, last]) => (first === last ? String(first) : `${first}–${last}`))
		.join(', ');

/**
 * Announce an error through the shared assertive live region whenever a new
 * message appears. The visible text stays in the component; it is not a live region.
 *
 * @param {string} message Error message ('' when there is none).
 */
const useAnnounceError = (message) => {
	useEffect(() => {
		if (message) {
			announce(message, 'assertive');
		}
	}, [message]);
};

/**
 * What failed, then the server's own reason: a bare "cookie check failed" does not say what is missing (UX-06).
 *
 * @param {string}     lead    Sentence naming what could not be loaded.
 * @param {Error|null} failure The request's error, if it carried one.
 * @return {string} Message for the notice and the live region.
 */
const loadFailure = (lead, failure) =>
	failure && failure.message
		? sprintf(
				/* translators: 1: what could not be loaded (a sentence), 2: the server's reason (a sentence) */
				__('%1$s %2$s', 'dantian-course-cadence'),
				lead,
				failure.message
			)
		: lead;

/**
 * TimelineExplorer component
 *
 * @param {Object}   props                - Component props
 * @param {Function} props.fetchJSON      - Function to fetch JSON data
 * @param {Function} props.postJSON       - Function to post JSON data
 * @param {Function} props.putJSON        - Function to put JSON data
 * @param {Function} props.deleteJSON     - Function to delete JSON data
 * @param {string}   props.entityAdminUrl - Admin URL where the active provider's classes/courses are created
 * @return {Element} React element
 */
export const TimelineExplorer = ({
	fetchJSON,
	postJSON,
	putJSON,
	deleteJSON,
	entityAdminUrl,
}) => {
	const [deepLinkTarget, setDeepLinkTarget] = useState(readPromptDeepLink);
	// The loaders resolve the deep-linked course/timeline from this ref, not
	// from state: clearing deepLinkTarget once the editor opens must not
	// re-trigger the course/timeline loads (which would reset the selection
	// and close the editor again).
	const deepLinkSelectionRef = useRef(deepLinkTarget);
	useEffect(() => {
		stripClassCreatedArgs();
	}, []);
	const [selectedCourse, setSelectedCourse] = useState(0);
	// True when the link asked for a class this workspace does not list (archived, deleted).
	const [courseUnavailable, setCourseUnavailable] = useState(false);
	const [selectedTimelineId, setSelectedTimelineId] = useState(0);
	// Mutation errors (delete failures). Load failures come from the resources below.
	const [error, setError] = useState('');
	const [editingPrompt, setEditingPrompt] = useState(null);
	const [deletingPromptId, setDeletingPromptId] = useState(0);
	const [editingTimeline, setEditingTimeline] = useState(null);
	const [deletingTimelineId, setDeletingTimelineId] = useState(0);
	const [pausingTimelineId, setPausingTimelineId] = useState(0);
	const [showTimelineModal, setShowTimelineModal] = useState(false);
	const [showPromptModal, setShowPromptModal] = useState(false);
	const [confirmDialog, setConfirmDialog] = useState(null);
	const confirmCancelRef = useRef(null);
	// True once the user confirmed: the row is going away, so focus goes to the section
	// heading instead of back to a trigger that is about to be removed (or disabled).
	const confirmedRef = useRef(false);
	// The catch-up refresh trigger: bumped by every prompt mutation (create,
	// edit, delete, move, insert-week, restore) and every timeline write
	// (create, edit, delete). The banner refetches its summary only when this
	// or the course changes, not when another timeline card is selected.
	const [promptsVersion, setPromptsVersion] = useState(0);
	const [showInsertWeekDialog, setShowInsertWeekDialog] = useState(false);
	const [insertPosition, setInsertPosition] = useState('');
	const [insertBusy, setInsertBusy] = useState(false);
	const [insertError, setInsertError] = useState('');
	const [insertErrorCount, setInsertErrorCount] = useState(0);
	const [insertWarning, setInsertWarning] = useState('');
	// R29 / RF-10: outcome of a dialog that closed itself (a prompt or timeline
	// save, copy, move or restore), kept visible after the dialog is gone.
	const [workspaceNotice, setWorkspaceNotice] = useState('');
	// Timeline a just-finished create/copy/update selects: its notice survives
	// that one selection change instead of being cleared with it.
	const keepNoticeForTimelineRef = useRef(0);
	const insertInputRef = useRef(null);
	// Timeline to select once the next timelines load settles (0 = first in the list).
	const preferredTimelineRef = useRef(0);
	// Prompt whose editor was last open: its Edit button is the focus-return target.
	const lastEditedPromptIdRef = useRef(0);

	// Courses. A failed load is an error with a retry, never an empty list.
	const coursesRes = useAsyncResource(async (signal) => {
		const response = await fetchJSON('courses', { signal });
		return Array.isArray(response) ? response : NO_ITEMS;
	}, [fetchJSON]);
	// A silent refresh (after a timeline change) must not wipe the list if it fails.
	const lastGoodCoursesRef = useRef(NO_ITEMS);
	const selectedCourseRef = useRef(selectedCourse);
	selectedCourseRef.current = selectedCourse;
	if (coursesRes.status === 'ok') {
		lastGoodCoursesRef.current = coursesRes.data;
	}
	const courses = lastGoodCoursesRef.current;
	// Shown (and announced) only when there is no list to fall back on.
	const coursesError =
		coursesRes.status === 'error' && courses.length === 0
			? loadFailure(
					entityLabel(
						'load_failed',
						__('Could not load courses.', 'dantian-course-cadence')
					),
					coursesRes.error
				)
			: '';
	// UX-05: no list yet is not the same as no classes. A later silent refresh keeps the list.
	const coursesLoading =
		coursesRes.status !== 'ok' &&
		coursesRes.status !== 'error' &&
		courses.length === 0;
	const selectedCourseRecord =
		courses.find((c) => Number(c.id) === Number(selectedCourse)) || null;
	// UXR3-002: lists name the selected course so a subject's {course_name} reads as the real name.
	const selectedCourseName = (selectedCourseRecord || {}).title || '';

	// Timelines of the selected course. The payload is keyed by course so a response
	// (or the previous course's data kept during a reload) never stands in for another.
	const timelinesRes = useAsyncResource(
		selectedCourse
			? async (signal) => {
					const response = await fetchJSON(
						`course-timelines/${selectedCourse}`,
						{ signal }
					);
					return {
						courseId: selectedCourse,
						items: Array.isArray(response) ? response : [],
					};
				}
			: null,
		[selectedCourse, fetchJSON]
	);
	const timelinesForCourse =
		timelinesRes.data && timelinesRes.data.courseId === selectedCourse
			? timelinesRes.data
			: null;
	const timelines = timelinesForCourse ? timelinesForCourse.items : NO_ITEMS;
	const loading = timelinesRes.status === 'loading';
	const timelinesError =
		timelinesRes.status === 'error'
			? loadFailure(
					__('Could not load timelines.', 'dantian-course-cadence'),
					timelinesRes.error
				)
			: '';

	// Prompts of the selected timeline, keyed the same way. While the same timeline
	// reloads after a change the current list stays rendered (no placeholder swap), so
	// the control that opened an editor survives and focus can return to it.
	const promptsRes = useAsyncResource(
		selectedTimelineId
			? async (signal) => {
					const response = await fetchJSON(
						`timeline-prompts/${selectedTimelineId}`,
						{ signal }
					);
					return {
						timelineId: selectedTimelineId,
						items: Array.isArray(response) ? response : [],
					};
				}
			: null,
		[selectedTimelineId, fetchJSON]
	);
	const promptsForTimeline =
		promptsRes.data && promptsRes.data.timelineId === selectedTimelineId
			? promptsRes.data
			: null;
	const prompts = promptsForTimeline ? promptsForTimeline.items : NO_ITEMS;
	// Timeline id whose prompts are currently held — lets the deep-link effect tell
	// fresh prompts from a previous timeline's.
	const promptsTimelineId = promptsForTimeline
		? promptsForTimeline.timelineId
		: 0;
	const promptLoading = promptsRes.status === 'loading';
	const promptsReady = promptsTimelineId === selectedTimelineId;
	const promptsError =
		promptsRes.status === 'error'
			? loadFailure(
					__('Could not load prompts.', 'dantian-course-cadence'),
					promptsRes.error
				)
			: '';

	const canManageOptions = adminConfig.get('canManageOptions', false) === true;
	// Head-counts for the selected course's students: `enrolled` (everyone on its roster) and
	// `recipients` (those who have not opted out of its email). The route is manage_options,
	// so it is only requested for an administrator (`canManageOptions` from the module data);
	// for anyone else there is no request and every cue that reads it stays silent. One request serves the "no students" cue (L-20b, O1-WARN) and the
	// delete-timeline confirm (M-6). Keyed by course like the lists above.
	const studentsRes = useAsyncResource(
		selectedCourse > 0 && canManageOptions
			? async (signal) => {
					const response = await fetchJSON(
						`course-students/${selectedCourse}/summary`,
						{ signal }
					);
					return {
						courseId: selectedCourse,
						enrolled: Number(response && response.enrolled) || 0,
						recipients: Number(response && response.recipients) || 0,
					};
				}
			: null,
		[selectedCourse, canManageOptions, fetchJSON]
	);
	// null until the counts are known for THIS course: never "0" while loading or after a failure.
	const studentCounts =
		studentsRes.status === 'ok' &&
		studentsRes.data &&
		studentsRes.data.courseId === selectedCourse
			? studentsRes.data
			: null;
	// Everyone enrolled, opted out or not: the delete confirm names who is on the timeline.
	const studentCount = studentCounts ? studentCounts.enrolled : null;

	const unavailableText = entityLabel(
		'item_unavailable',
		__(
			'The course you opened is not available here. It may be unpublished or deleted. Select another course below.',
			'dantian-course-cadence'
		)
	);
	const loadingCoursesText = entityLabel(
		'loading_items',
		__('Loading courses…', 'dantian-course-cadence')
	);
	useEffect(() => {
		if (coursesLoading) {
			announce(loadingCoursesText);
			return () => retractAnnouncement(loadingCoursesText);
		}
		return undefined;
	}, [coursesLoading, loadingCoursesText]);
	const displayError = error || timelinesError;
	useAnnounceError(courseUnavailable ? unavailableText : '');
	useAnnounceError(coursesError);
	useAnnounceError(displayError);
	useAnnounceError(promptsError);

	if (editingPrompt) {
		lastEditedPromptIdRef.current = editingPrompt.id;
	}

	// Default the selection once the courses settle (and only if the current one is gone).
	useEffect(() => {
		if (coursesRes.status !== 'ok' || !courses.length) {
			return;
		}

		const preferredCourseId = deepLinkSelectionRef.current?.courseId || 0;
		const hasPreferredCourse =
			preferredCourseId > 0 &&
			courses.some((course) => course.id === preferredCourseId);

		// DS-01 / S-07: never stand another class in for the one that was asked for. Say so,
		// select nothing, and spend the link so its "open the send panel" flag cannot apply
		// to whichever class is chosen next.
		if (preferredCourseId > 0 && !hasPreferredCourse) {
			deepLinkSelectionRef.current = null;
			setDeepLinkTarget(null);
			forgetCourseLink();
			setSelectedCourse(0);
			setCourseUnavailable(true);
			return;
		}
		if (courseUnavailable) {
			return;
		}
		// The selected class left the list on a refresh (archived in another tab): the same rule.
		// Read through a ref: this judges a new list, not a new choice in the picker.
		const selected = selectedCourseRef.current;
		if (
			selected > 0 &&
			!courses.some((course) => course.id === selected)
		) {
			setSelectedCourse(0);
			setCourseUnavailable(true);
			return;
		}

		// UXR-01: default to the course whose timeline is running now,
		// then any course with a timeline, then first in the list — so
		// the workspace opens on the live course a trainer manages, not
		// whichever course happens to sort first.
		const defaultCourse =
			courses.find((course) => course.is_active_now) ||
			courses.find((course) => course.has_timeline) ||
			courses[0];

		const initialCourseId = hasPreferredCourse
			? preferredCourseId
			: defaultCourse.id;

		setSelectedCourse((current) =>
			courses.some((course) => course.id === current)
				? current
				: initialCourseId
		);
	}, [coursesRes.status, courses, courseUnavailable]);

	useEffect(() => {
		setEditingPrompt(null);
		setEditingTimeline(null);
		setSelectedTimelineId(0);
		setError('');
		// A notice about the previous class does not follow the selection.
		keepNoticeForTimelineRef.current = 0;
		setWorkspaceNotice('');
		const linkSelection = deepLinkSelectionRef.current;
		preferredTimelineRef.current =
			linkSelection && linkSelection.courseId === selectedCourse
				? linkSelection.timelineId
				: 0;
	}, [selectedCourse]);

	// Pick the timeline once this course's list settles.
	useEffect(() => {
		if (timelinesRes.status === 'error' || timelinesRes.status === 'idle') {
			setSelectedTimelineId(0);
			return;
		}
		if (timelinesRes.status !== 'ok' || !timelinesForCourse) {
			return;
		}

		const items = timelinesForCourse.items;
		const preferredTimelineId = preferredTimelineRef.current;
		preferredTimelineRef.current = 0;

		if (items.length) {
			const preferredAvailable =
				preferredTimelineId &&
				items.some((timeline) => timeline.id === preferredTimelineId);
			// A refresh of the same list keeps the chosen timeline; only a new class, or one whose
			// timeline is gone, falls back to the first.
			setSelectedTimelineId((current) => {
				if (preferredAvailable) {
					return preferredTimelineId;
				}
				return items.some((timeline) => timeline.id === current)
					? current
					: items[0].id;
			});
		} else {
			setSelectedTimelineId(0);
		}
	}, [timelinesRes.status, timelinesForCourse]);

	useEffect(() => {
		setEditingPrompt(null);
		// Insert-week state is per-timeline — reset when the selection changes.
		setShowInsertWeekDialog(false);
		setInsertWarning('');
		// A create/copy/update notice belongs to the timeline it just selected.
		const keepFor = keepNoticeForTimelineRef.current;
		if (0 === selectedTimelineId && keepFor) {
			return;
		}
		keepNoticeForTimelineRef.current = 0;
		if (keepFor !== selectedTimelineId) {
			setWorkspaceNotice('');
		}
	}, [selectedTimelineId]);

	useEffect(() => {
		if (!deepLinkTarget || !selectedTimelineId || !prompts.length) {
			return;
		}

		// Wait until the explorer has settled on the deep-linked course and
		// timeline, with that timeline's prompts loaded and no fetch pending.
		if (
			loading ||
			promptLoading ||
			deepLinkTarget.courseId !== selectedCourse ||
			deepLinkTarget.timelineId !== selectedTimelineId ||
			promptsTimelineId !== selectedTimelineId
		) {
			return;
		}

		const matchedPrompt = prompts.find(
			(prompt) => prompt.id === deepLinkTarget.promptId
		);
		if (!matchedPrompt) {
			return;
		}

		setEditingPrompt(matchedPrompt);
		deepLinkSelectionRef.current = null;
		setDeepLinkTarget(null);

		if (
			typeof window !== 'undefined' &&
			window.history &&
			typeof window.history.replaceState === 'function'
		) {
			const cleanedUrl = new URL(window.location.href);
			cleanedUrl.searchParams.delete('dhcc_course_id');
			cleanedUrl.searchParams.delete('dhcc_timeline_id');
			cleanedUrl.searchParams.delete('dhcc_prompt_id');
			window.history.replaceState(
				{},
				document.title,
				cleanedUrl.toString()
			);
		}
	}, [
		deepLinkTarget,
		selectedCourse,
		selectedTimelineId,
		prompts,
		promptsTimelineId,
		loading,
		promptLoading,
	]);

	// Move focus to the first field that failed once an insert-week error is shown.
	useEffect(() => {
		if (insertErrorCount > 0 && insertInputRef.current) {
			insertInputRef.current.focus();
		}
	}, [insertErrorCount]);

	const reportInsertError = (message) => {
		setInsertError(message);
		setInsertErrorCount((count) => count + 1);
		announce(message, 'assertive');
	};

	const bumpPromptsVersion = () => setPromptsVersion((version) => version + 1);

	const reloadPrompts = () => {
		if (selectedTimelineId) {
			promptsRes.reload();
		}
	};

	const openConfirm = (config) => {
		confirmedRef.current = false;
		setConfirmDialog(config);
	};

	const handleTimelineSuccess = (preferredTimelineId = 0, message = '') => {
		dismissClassCreatedNotice();
		setError('');
		setEditingTimeline(null);
		// The dialog's own status goes with it: say the outcome here, both aloud
		// (D0033) and on screen, once the dialog no longer holds the live region.
		const notice = typeof message === 'string' ? message : '';
		keepNoticeForTimelineRef.current = notice
			? preferredTimelineId || selectedTimelineId
			: 0;
		setWorkspaceNotice(notice);
		announce(notice);

		if (selectedCourse) {
			preferredTimelineRef.current =
				preferredTimelineId || selectedTimelineId;
			timelinesRes.reload();
			// The course's "active now" flag may have changed.
			coursesRes.reload();
			// A timeline write can change who is behind: refresh the catch-up summary.
			bumpPromptsVersion();
		}
	};

	const handleEditTimeline = (timeline) => {
		setWorkspaceNotice('');
		setEditingTimeline(timeline);
		setSelectedTimelineId(timeline.id);
	};

	const handleCancelTimelineEdit = () => {
		setEditingTimeline(null);
	};

	const handleTimelineDelete = (timeline) => {
		if (!timeline?.id) {
			return;
		}

		// M-6: the server refuses to let anyone but an administrator delete a running
		// timeline (403). Say so up front instead of offering a Delete that cannot work.
		if (timeline.can_delete === false) {
			openConfirm({
				focusId: IDS.timelineHeading,
				title: __(
					'Cannot delete a running timeline',
					'dantian-course-cadence'
				),
				message: __(
					'This timeline is running now. Only an administrator can delete a timeline that is currently running.',
					'dantian-course-cadence'
				),
				informational: true,
			});
			return;
		}

		// The prompt count is only known for the timeline whose prompts are loaded.
		const promptCount =
			promptsTimelineId === timeline.id ? prompts.length : null;
		let consequence = __(
			'This also deletes all of its prompts and their history.',
			'dantian-course-cadence'
		);
		if (promptCount > 0) {
			consequence = sprintf(
				/* translators: %d: number of prompts deleted along with the timeline */
				_n(
					'This also deletes its %d prompt and its history.',
					'This also deletes its %d prompts and their history.',
					promptCount,
					'dantian-course-cadence'
				),
				promptCount
			);
		} else if (promptCount === 0) {
			consequence = '';
		}

		// A rolling timeline has no real range (its stored dates are internal
		// sentinels), so it is described by its type rather than by dates.
		const deleteQuestion =
			'rolling' === timeline.type
				? __(
						"Are you sure you want to delete the rolling timeline that starts at each student's enrolment?",
						'dantian-course-cadence'
					)
				: sprintf(
						/* translators: %1$s: timeline start date, %2$s: timeline end date */
						__(
							'Are you sure you want to delete the timeline that runs from %1$s to %2$s?',
							'dantian-course-cadence'
						),
						formatDate(timeline.start),
						formatDate(timeline.end)
					);

		// M-6: a running timeline has students on it. The week comes from the server
		// (break-aware); the head-count is left out until it is actually known.
		const runningLines = [];
		if (timeline.is_running) {
			runningLines.push(
				timeline.current_week
					? sprintf(
							/* translators: %d: the week number the running timeline is in now */
							__(
								'This timeline is running now and is in week %d.',
								'dantian-course-cadence'
							),
							timeline.current_week
						)
					: __(
							'This timeline is running now and its students are at different weeks.',
							'dantian-course-cadence'
						)
			);
			if (studentCount > 0) {
				runningLines.push(
					sprintf(
						/* translators: %d: number of enrolled students on the running timeline */
						_n(
							'%d enrolled student is on it.',
							'%d enrolled students are on it.',
							studentCount,
							'dantian-course-cadence'
						),
						studentCount
					)
				);
			}
		}

		openConfirm({
			focusId: IDS.timelineHeading,
			title: __('Delete timeline?', 'dantian-course-cadence'),
			message: [
				deleteQuestion,
				...runningLines,
				consequence,
				__('This cannot be undone.', 'dantian-course-cadence'),
			]
				.filter(Boolean)
				.join(' '),
			onConfirm: async () => {
				confirmedRef.current = true;
				setConfirmDialog(null);
				setError('');
				setDeletingTimelineId(timeline.id);

				try {
					await deleteJSON(`timelines/${timeline.id}`);
					setEditingTimeline(null);
					announce(__('Timeline deleted.', 'dantian-course-cadence'));

					if (selectedCourse) {
						preferredTimelineRef.current = 0;
						timelinesRes.reload();
						coursesRes.reload();
						// The deleted timeline's prompts are gone: refresh the catch-up summary.
						bumpPromptsVersion();
					}
				} catch (deleteError) {
					setError(deleteError.message);
				} finally {
					setDeletingTimelineId(0);
				}
			},
		});
	};

	// H6: pause or resume a timeline's emails (meta.email_paused through /email-pause).
	// Reversible and immediate, so no confirm: the card's badge and the notice say what changed.
	const handleTimelinePauseToggle = async (timeline) => {
		// The button stays focusable while it saves (M7), so a second press is ignored here.
		if (pausingTimelineId === timeline.id) {
			return;
		}
		const pause = true !== timeline.meta?.email_paused;
		setError('');
		setPausingTimelineId(timeline.id);

		try {
			await postJSON(`timelines/${timeline.id}/email-pause`, {
				paused: pause,
			});
			const notice = pause
				? __(
						'Emails paused for this timeline. The weekly dispatch skips it until you resume it.',
						'dantian-course-cadence'
					)
				: __(
						'Emails resumed for this timeline. The next weekly dispatch includes it again.',
						'dantian-course-cadence'
					);
			setWorkspaceNotice(notice);
			announce(notice);
			timelinesRes.reload();
			coursesRes.reload();
			// Each week's heading says when it goes out, or that it is paused (M5).
			// Unconditional: the reload follows the selection, which may have moved while this saved.
			promptsRes.reload();
		} catch (pauseError) {
			setError(pauseError.message);
			announce(pauseError.message, 'assertive');
		} finally {
			setPausingTimelineId(0);
		}
	};

	// Highest week currently in the series — the insert position may be 1..maxWeek.
	// The server also accepts maxWeek+1, but that appends a final week and shifts
	// nothing, so the dialog does not offer it. Only the selected timeline's own
	// prompts count: null while they are not loaded.
	const maxWeek = promptsReady
		? prompts.reduce(
				(max, prompt) => Math.max(max, Number(prompt.week) || 0),
				0
			)
		: null;
	// Read at open/submit time so the bounds always come from the freshest committed
	// prompts, never from a closure created before a reload.
	const maxWeekRef = useRef(maxWeek);
	maxWeekRef.current = maxWeek;

	// Default week for a new prompt: the first week with no prompt yet. Only
	// trusted when the loaded prompts belong to the selected timeline. No
	// timeline-length helper exists client-side (the series length is whatever
	// the prompts span), so the result is not clamped above.
	let defaultPromptWeek = 1;
	if (promptsTimelineId === selectedTimelineId) {
		const takenWeeks = new Set(
			prompts.map((prompt) => Number(prompt.week) || 0)
		);
		while (takenWeeks.has(defaultPromptWeek)) {
			defaultPromptWeek += 1;
		}
	}

	// R2-02: which weeks of the selected timeline have no student prompt. Only once its own
	// prompts are loaded (never another timeline's); the length comes from the server.
	const selectedTimeline = timelines.find((t) => t.id === selectedTimelineId);
	const coverage =
		selectedTimeline && promptsReady
			? studentCoverage(
					prompts,
					Number(selectedTimeline.coverage?.total) || 0
				)
			: null;
	const coverageMissingWeeks = coverage
		? coverage.missing.reduce((sum, [first, last]) => sum + (last - first + 1), 0)
		: 0;

	// The position typed so far, for the live "Week N becomes week N+1" preview.
	const previewPosition = /^\d+$/.test(String(insertPosition))
		? parseInt(insertPosition, 10)
		: 0;

	const openInsertWeekDialog = () => {
		const currentMax = maxWeekRef.current;
		if (currentMax === null) {
			return;
		}
		if (currentMax < 1) {
			return;
		}
		// The first week that actually shifts. On a running Fixed timeline that is
		// the week after the current one (the lowest week a trainer may use too);
		// on a Rolling or not-yet-started timeline it is week 1.
		const currentWeek = Number(
			timelines.find((t) => t.id === selectedTimelineId)?.current_week
		);
		const firstShiftable = currentWeek > 0 ? currentWeek + 1 : 1;
		setInsertPosition(String(Math.min(firstShiftable, currentMax)));
		setInsertError('');
		setInsertErrorCount(0);
		setShowInsertWeekDialog(true);
	};

	const closeInsertWeekDialog = () => {
		if (!insertBusy) {
			setShowInsertWeekDialog(false);
		}
	};

	const handleInsertWeekSubmit = async (event) => {
		event.preventDefault();

		const currentMax = maxWeekRef.current;
		const position = parseInt(insertPosition, 10);
		if (
			currentMax === null ||
			!Number.isInteger(position) ||
			position < 1 ||
			position > currentMax
		) {
			reportInsertError(
				sprintf(
					/* translators: %d: highest allowed insert position (the last week with guidance) */
					__(
						'Enter a position between 1 and %d.',
						'dantian-course-cadence'
					),
					currentMax || 0
				)
			);
			return;
		}

		setInsertBusy(true);
		setInsertError('');

		try {
			const response = await postJSON(
				`timelines/${selectedTimelineId}/weeks/insert`,
				{ position }
			);
			const exceeds = !!(response && response.weeks_exceed_timeline);
			const warning = exceeds
				? __(
						"The series now extends past the timeline's end date — extend the end date or the extra weeks will not send.",
						'dantian-course-cadence'
					)
				: '';
			setShowInsertWeekDialog(false);
			setInsertWarning(warning);
			const notice = __('Week inserted.', 'dantian-course-cadence');
			setWorkspaceNotice(notice);
			announce(notice);
			if (warning) {
				announce(warning, 'assertive');
			}
			bumpPromptsVersion();
			reloadPrompts();
		} catch (insertErr) {
			reportInsertError(insertErr.message);
		} finally {
			setInsertBusy(false);
		}
	};

	const handlePromptSuccess = (message) => {
		setEditingPrompt(null);
		setShowPromptModal(false);
		// The dialog's own live region went with it: say the outcome here, both
		// aloud (D0033) and on screen.
		const notice = typeof message === 'string' ? message : '';
		setWorkspaceNotice(notice);
		announce(notice);
		bumpPromptsVersion();
		reloadPrompts();
	};

	const handleEditPrompt = (prompt) => {
		setWorkspaceNotice('');
		setEditingPrompt(prompt);
	};

	const handleCancelEdit = () => {
		setEditingPrompt(null);
	};

	const handlePromptDelete = (prompt) => {
		if (!prompt?.id) {
			return;
		}

		openConfirm({
			focusId: IDS.promptsHeading,
			title: __('Delete prompt?', 'dantian-course-cadence'),
			message: sprintf(
				/* translators: %1$d: week number, %2$s: audience (Student, Trainer or Student + Trainer; a Trainer prompt adds its type, e.g. "Trainer · Notice"), %3$s: prompt subject */
				__(
					'Delete the week %1$d %2$s prompt "%3$s"? Its version history is deleted too.',
					'dantian-course-cadence'
				),
				prompt.week,
				audienceWithTypeLabel(prompt),
				renderListSubject(prompt.subject, {
					week: prompt.week,
					courseName: selectedCourseName,
				})
			),
			onConfirm: async () => {
				confirmedRef.current = true;
				setConfirmDialog(null);
				setError('');
				setDeletingPromptId(prompt.id);

				try {
					await deleteJSON(`prompts/${prompt.id}`);

					if (editingPrompt && editingPrompt.id === prompt.id) {
						setEditingPrompt(null);
					}

					const notice = __('Prompt deleted.', 'dantian-course-cadence');
					setWorkspaceNotice(notice);
					announce(notice);
					bumpPromptsVersion();
					reloadPrompts();
				} catch (deleteError) {
					setError(deleteError.message);
				} finally {
					setDeletingPromptId(0);
				}
			},
		});
	};

	if (coursesRes.status === 'ok' && courses.length === 0) {
		return createElement(
			'section',
			{ className: 'dcc-timeline-panel' },
			createElement(
				'div',
				{ className: 'dcc-timeline-section' },
				createElement(
					'div',
					{ className: 'dcc-section-header' },
					createElement(
						'h2',
						null,
						__( 'Timeline Management', 'dantian-course-cadence' )
					)
				),
				createElement(
					'div',
					{ className: 'dcc-empty-state' },
					createElement(
						'p',
						null,
						entityLabel(
							'not_found',
							__( 'No courses found.', 'dantian-course-cadence' )
						)
					),
					entityAdminUrl &&
						createElement(
							'p',
							null,
							createInterpolateElement(
								entityLabel(
									'no_items_help',
									/* translators: <a> and </a> wrap a link to the courses admin screen; keep the tags. */
									__( 'Publish a course under <a>Courses</a> first, then return here to create a timeline.', 'dantian-course-cadence' )
								),
								{ a: createElement( 'a', { href: entityAdminUrl } ) }
							)
						)
				)
			)
		);
	}

	if (coursesLoading) {
		return createElement(
			'section',
			{ className: 'dcc-timeline-panel', 'aria-busy': 'true' },
			createElement(
				'div',
				{ className: 'dcc-timeline-section' },
				createElement(
					'div',
					{ className: 'dcc-section-header' },
					createElement(
						'h2',
						null,
						__('Timeline Management', 'dantian-course-cadence')
					)
				),
				createElement('p', null, loadingCoursesText)
			)
		);
	}

	// The courses request failed and there is nothing to show: say so and offer a retry
	// (never the "publish a course" empty state, which would be wrong advice).
	if (coursesError) {
		return createElement(
			'section',
			{ className: 'dcc-timeline-panel' },
			createElement(
				'div',
				{ className: 'dcc-timeline-section' },
				createElement(
					'div',
					{ className: 'dcc-section-header' },
					createElement(
						'h2',
						null,
						__('Timeline Management', 'dantian-course-cadence')
					)
				),
				createElement(
					'div',
					{ className: 'dcc-empty-state' },
					createElement(
						'p',
						{ className: 'dcc-notice dcc-notice--error' },
						coursesError
					),
					createElement(
						'button',
						{
							type: 'button',
							className: 'dcc-button dcc-button--secondary',
							onClick: () => coursesRes.reload(),
						},
						__('Try again', 'dantian-course-cadence')
					)
				)
			)
		);
	}

	// Only an active timeline warrants the "already has an active timeline" notice, and
	// "active" is the server's own predicate (courses carry it as is_active_now).
	const showActiveTimelineNotice =
		selectedCourse > 0 &&
		timelines.length > 0 &&
		!!(selectedCourseRecord && selectedCourseRecord.is_active_now);

	// R6: members screen of a Native class (empty under an LMS, where enrolment lives in the LMS).
	const membersUrlBase = adminConfig.get('membersUrlBase', '');

	return createElement(
		'section',
		{ className: 'dcc-timeline-panel' },
		createElement(TimelineCreationModal, {
			courseId: selectedCourse,
			isOpen: showTimelineModal,
			onClose: () => setShowTimelineModal(false),
			onSuccess: handleTimelineSuccess,
			courses,
			fetchJSON,
			postJSON,
			showActiveTimelineNotice,
			returnFocus: focusTargetById(IDS.createTimelineTrigger),
			fallbackFocus: focusTargetById(IDS.timelineHeading),
		}),
		confirmDialog &&
			createElement(
				Dialog,
				{
					role: 'alertdialog',
					labelledBy: 'dcc-confirm-title',
					describedBy: 'dcc-confirm-message',
					initialFocus: confirmCancelRef,
					onClose: () => setConfirmDialog(null),
					// After a confirmed delete the trigger is going away: land on the heading.
					// Otherwise null → the element that opened the dialog.
					returnFocus: () =>
						confirmedRef.current
							? document.getElementById(confirmDialog.focusId)
							: null,
					fallbackFocus: focusTargetById(confirmDialog.focusId),
				},
				createElement(
					'div',
					{ className: 'dcc-modal-header' },
					createElement(
						'h3',
						{ id: 'dcc-confirm-title' },
						confirmDialog.title ||
							__('Confirm Delete', 'dantian-course-cadence')
					),
					createElement(
						'button',
						{
							className: 'dcc-modal-close',
							onClick: () => setConfirmDialog(null),
							'aria-label': __(
								'Close dialog',
								'dantian-course-cadence'
							),
							type: 'button',
						},
						'×'
					)
				),
				createElement(
					'div',
					{ className: 'dcc-modal-body' },
					createElement(
						'p',
						{ id: 'dcc-confirm-message' },
						confirmDialog.message
					)
				),
				createElement(DialogFooter, {
					secondary: createElement(
						'button',
						{
							type: 'button',
							className:
								'dcc-button dcc-button--ghost dcc-confirm-cancel',
							ref: confirmCancelRef,
							onClick: () => setConfirmDialog(null),
						},
						confirmDialog.informational
							? __('Close', 'dantian-course-cadence')
							: __('Cancel', 'dantian-course-cadence')
					),
					primary:
						!confirmDialog.informational &&
						createElement(
							'button',
							{
								type: 'button',
								className: 'dcc-button dcc-button--danger',
								onClick: confirmDialog.onConfirm,
							},
							__('Delete', 'dantian-course-cadence')
						),
				})
			),
		createElement(
			'div',
			{ className: 'dcc-timeline-section' },
			createElement(
				'div',
				{ className: 'dcc-section-header' },
				createElement(
					'h2',
					{ id: IDS.timelineHeading, tabIndex: -1 },
					__('Timeline Management', 'dantian-course-cadence')
				),
				createElement(
					'p',
					{ className: 'dcc-section-description' },
					entityLabel(
						'timelines_help',
						__(
							'Manage course timelines. A course usually runs one timeline at a time; add another only to run a separate intake.',
							'dantian-course-cadence'
						)
					)
				)
			),
			courseUnavailable &&
				createElement(
					'p',
					{
						id: 'dcc-course-unavailable',
						className: 'dcc-notice dcc-notice--warning',
					},
					unavailableText
				),
			createElement(CourseSelector, {
				courses,
				selectedCourse,
				requireChoice: courseUnavailable,
				onChange: (courseId) => {
					dismissClassCreatedNotice();
					setCourseUnavailable(false);
					// The link has done its work: a later reload of the list must not judge it again.
					deepLinkSelectionRef.current = null;
					setSelectedCourse(courseId);
					rememberSelectedCourse(courseId);
				},
			}),
			displayError &&
				createElement(
					'p',
					{ className: 'dcc-notice dcc-notice--error' },
					displayError
				),
			loading &&
				createElement(
					'p',
					null,
					__('Loading timelines…', 'dantian-course-cadence')
				),
			// L-20b: a class nobody is enrolled in looks like any other. Shown only once the
			// head-count is KNOWN to be zero (not while loading, not after a failed read).
			studentCounts &&
				studentCounts.enrolled === 0 &&
				createElement(
					'p',
					{ className: 'dcc-notice dcc-notice--warning' },
					entityLabel(
						'no_students',
						__(
							'No enrolled students found for this course.',
							'dantian-course-cadence'
						)
					),
					' ',
					__(
						'Student guidance has no recipients until students enrol; trainer prompts still go out.',
						'dantian-course-cadence'
					),
					// R6: the one-shot "Class created" notice carried this link; the warning
					// reflects the real state, so it keeps the way to the members screen.
					' ',
					// C3: under an LMS there is no members screen here, so say where students enrol.
					!membersUrlBase && entityLabel('enrol_help', ''),
					membersUrlBase &&
						createElement(
							'a',
							{ href: membersUrlBase + Number(selectedCourse) },
							__('Enrol students →', 'dantian-course-cadence')
						)
				),
			// O1-WARN: students are enrolled but every one opted out: a different state, with no
			// Enrol link (enrolling more people is not the fix).
			studentCounts &&
				studentCounts.enrolled > 0 &&
				studentCounts.recipients === 0 &&
				createElement(
					'p',
					{ className: 'dcc-notice dcc-notice--warning' },
					entityLabel(
						'all_opted_out',
						__(
							'Every student enrolled in this course has opted out of guidance emails, so student guidance has no recipients; trainer prompts still go out.',
							'dantian-course-cadence'
						)
					)
				),
			createElement(
				'div',
				{
					className: 'dcc-timeline-list-container',
					'aria-busy': loading ? 'true' : 'false',
				},
				timelinesRes.status === 'ok' &&
					timelinesForCourse &&
					timelines.length === 0 &&
					createElement(
						'p',
						{ className: 'dcc-empty-state' },
						__(
							'No timelines yet. Click "Create Timeline" to get started.',
							'dantian-course-cadence'
						)
					),
				timelines.map((timeline) =>
					createElement(TimelineItem, {
						key: timeline.id,
						timeline,
						selected: timeline.id === selectedTimelineId,
						onSelect: setSelectedTimelineId,
						onEdit: handleEditTimeline,
						onDelete: handleTimelineDelete,
						isDeleting: deletingTimelineId === timeline.id,
						onTogglePause: handleTimelinePauseToggle,
						isPausing: pausingTimelineId === timeline.id,
					})
				)
			),
			// The trigger follows the list so the active timeline leads; the standing
			// "already has an active timeline" warning now lives in the Create dialog.
			createElement(
				'div',
				{ className: 'dcc-timeline-controls' },
				createElement(
					'button',
					{
						id: IDS.createTimelineTrigger,
						className: `dcc-button${
							timelines.length > 0 ? ' dcc-button--secondary' : ''
						}`,
						onClick: () => {
							setWorkspaceNotice('');
							setShowTimelineModal(true);
						},
						disabled: !selectedCourse,
					},
					timelines.length > 0
						? __('+ Create another timeline', 'dantian-course-cadence')
						: __('+ Create Timeline', 'dantian-course-cadence')
				)
			),
			editingTimeline &&
				createElement(TimelineEditModal, {
					courseId: selectedCourse,
					onSuccess: handleTimelineSuccess,
					putJSON,
					editingTimeline,
					onClose: handleCancelTimelineEdit,
					fallbackFocus: focusTargetById(IDS.timelineHeading),
				})
		),
		selectedTimelineId > 0 &&
			createElement(
				'div',
				{ className: 'dcc-prompt-section' },
				createElement(PendingCatchupBanner, {
					courseId: selectedCourse,
					timelineId: selectedTimelineId,
					refreshKey: promptsVersion,
					fetchJSON,
					postJSON,
				}),
				createElement(PromptEditModal, {
					prompt: editingPrompt,
					courseId: selectedCourse,
					courseName: selectedCourseName,
					putJSON,
					postJSON,
					fetchJSON,
					deleteJSON,
					timeline: selectedTimeline || null,
					onSuccess: handlePromptSuccess,
					onClose: handleCancelEdit,
					returnFocus: () =>
						document.getElementById(
							'dcc-prompt-edit-' + lastEditedPromptIdRef.current
						),
					fallbackFocus: focusTargetById(IDS.promptsHeading),
				}),
				createElement(PromptCreationModal, {
					isOpen: showPromptModal,
					timelineId: selectedTimelineId,
					timeline: selectedTimeline || null,
					// The first week students get nothing in; with none, the first week with no prompt.
					defaultWeek:
						coverageMissingWeeks > 0
							? coverage.missing[0][0]
							: defaultPromptWeek,
					courseId: selectedCourse,
					postJSON,
					fetchJSON,
					onSuccess: handlePromptSuccess,
					onClose: () => setShowPromptModal(false),
					returnFocus: focusTargetById(IDS.addPromptTrigger),
					fallbackFocus: focusTargetById(IDS.promptsHeading),
				}),
				createElement(
					'div',
					{
						className:
							'dcc-section-header dcc-section-header--actions',
					},
					createElement(
						'h2',
						{ id: IDS.promptsHeading, tabIndex: -1 },
						__('Weekly Prompts', 'dantian-course-cadence')
					),
					createElement(
						'div',
						{ className: 'dcc-prompt-controls' },
						createElement(
							'button',
							{
								id: IDS.addPromptTrigger,
								className: 'dcc-button',
								onClick: () => {
									setWorkspaceNotice('');
									setShowPromptModal(true);
								},
							},
							__('+ Add New Prompt', 'dantian-course-cadence')
						),
						createElement(
							'button',
							{
								id: IDS.insertWeekTrigger,
								type: 'button',
								className: 'dcc-button dcc-button--secondary',
								onClick: openInsertWeekDialog,
								// Bounds need this timeline's own prompts.
								disabled: !promptsReady || 0 === maxWeek,
								'aria-describedby':
									promptsReady && 0 === maxWeek
										? 'dcc-insert-week-unavailable'
										: undefined,
							},
							__('Insert week…', 'dantian-course-cadence')
						)
					)
				),
				coverage &&
					(coverage.total > 0 || coverageMissingWeeks > 0) &&
					createElement(
						'div',
						{ id: IDS.promptCoverage, className: 'dcc-prompt-coverage' },
						createElement(
							'p',
							{ className: 'dcc-hint' },
							coverage.total > 0 &&
								(coverageMissingWeeks > 0
									? sprintf(
											/* translators: 1: number of weeks that have a student prompt, 2: number of weeks in the timeline */
											_n(
												'Prompts cover %1$d of %2$d week.',
												'Prompts cover %1$d of %2$d weeks.',
												coverage.total,
												'dantian-course-cadence'
											),
											coverage.covered,
											coverage.total
										) + ' '
									: sprintf(
											/* translators: %d: number of weeks in the timeline */
											_n(
												'Prompts cover the whole %d-week timeline.',
												'Prompts cover all %d weeks.',
												coverage.total,
												'dantian-course-cadence'
											),
											coverage.total
										)),
							coverageMissingWeeks > 0 &&
								sprintf(
									/* translators: %s: list of week numbers or ranges, such as "5–18" or "3, 7–9" */
									_n(
										'Week %s has no student prompt yet.',
										'Weeks %s have no student prompt yet.',
										coverageMissingWeeks,
										'dantian-course-cadence'
									),
									formatWeekRanges(coverage.missing)
								)
						)
					),
				promptsReady &&
					0 === maxWeek &&
					createElement(
						'p',
						{
							id: 'dcc-insert-week-unavailable',
							className: 'dcc-hint',
						},
						__(
							'Add a prompt first. There is no week to insert before yet.',
							'dantian-course-cadence'
						)
					),
				insertWarning &&
					createElement(
						'p',
						{ className: 'dcc-notice dcc-notice--warning' },
						insertWarning
					),
				workspaceNotice &&
					createElement(
						'p',
						{ className: 'dcc-notice dcc-notice--success' },
						workspaceNotice
					),
				showInsertWeekDialog &&
					createElement(
						Dialog,
						{
							labelledBy: 'dcc-insert-week-title',
							initialFocus: insertInputRef,
							onClose: closeInsertWeekDialog,
							returnFocus: focusTargetById(IDS.insertWeekTrigger),
							fallbackFocus: focusTargetById(IDS.promptsHeading),
						},
						createElement(
							'div',
							{ className: 'dcc-modal-header' },
							createElement(
								'h3',
								{ id: 'dcc-insert-week-title' },
								__('Insert Week', 'dantian-course-cadence')
							),
							createElement(
								'button',
								{
									className: 'dcc-modal-close',
									onClick: closeInsertWeekDialog,
									'aria-label': __(
										'Close dialog',
										'dantian-course-cadence'
									),
									type: 'button',
								},
								'×'
							)
						),
						createElement(
							'form',
							{ onSubmit: handleInsertWeekSubmit },
							createElement(
								'div',
								{ className: 'dcc-modal-body' },
								createElement(
									'p',
									null,
									__(
										'Insert an empty week before the week you choose. That week and every week after it move one week later.',
										'dantian-course-cadence'
									)
								),
								createElement(
									'div',
									{ className: 'dcc-form-row' },
									createElement(
										'label',
										{ htmlFor: 'dcc-insert-week-position' },
										__(
											'Insert at week position',
											'dantian-course-cadence'
										)
									),
									createElement('input', {
										id: 'dcc-insert-week-position',
										ref: insertInputRef,
										type: 'number',
										min: 1,
										max: maxWeek || 0,
										step: 1,
										value: insertPosition,
										onChange: (e) =>
											setInsertPosition(e.target.value),
										required: true,
										'aria-invalid': insertError
											? 'true'
											: 'false',
										'aria-describedby': insertError
											? 'dcc-insert-week-help dcc-insert-week-preview dcc-insert-week-error'
											: 'dcc-insert-week-help dcc-insert-week-preview',
									}),
									createElement(
										'p',
										{
											id: 'dcc-insert-week-help',
											className: 'dcc-hint',
										},
										sprintf(
											/* translators: %d: last week with guidance, which is also the highest allowed insert position */
											__(
												'Choose a week from 1 to %d. To fill a later week, add a prompt to it.',
												'dantian-course-cadence'
											),
											maxWeek || 0
										)
									),
									previewPosition >= 1 &&
										previewPosition <= (maxWeek || 0) &&
										createElement(
											'p',
											{
												id: 'dcc-insert-week-preview',
												className: 'dcc-hint',
											},
											sprintf(
												/* translators: 1: the chosen week number, 2: the week number it moves to (the chosen week + 1) */
												__(
													'Week %1$d becomes week %2$d, and so on. Week %1$d is left empty for you to fill.',
													'dantian-course-cadence'
												),
												previewPosition,
												previewPosition + 1
											)
										)
								),
								insertError &&
									createElement(
										'p',
										{
											id: 'dcc-insert-week-error',
											className: 'dcc-field-error',
										},
										insertError
									)
							),
							createElement(DialogFooter, {
								secondary: createElement(
									'button',
									{
										type: 'button',
										className: 'dcc-button dcc-button--ghost',
										onClick: closeInsertWeekDialog,
										disabled: insertBusy,
									},
									__('Cancel', 'dantian-course-cadence')
								),
								primary: createElement(
									'button',
									{
										type: 'submit',
										className: 'dcc-button',
										disabled: insertBusy,
										'aria-busy': insertBusy
											? 'true'
											: 'false',
									},
									insertBusy
										? __(
												'Inserting…',
												'dantian-course-cadence'
											)
										: __(
												'Insert week',
												'dantian-course-cadence'
											)
								),
							})
						)
					),
				createElement(
					'div',
					{
						className: 'dcc-prompt-list-container',
						'aria-busy': promptLoading ? 'true' : 'false',
					},
					!promptsReady && !promptsError
						? createElement(
								'p',
								null,
								__(
									'Loading prompts…',
									'dantian-course-cadence'
								)
							)
						: createElement(PromptList, {
								prompts,
								status: promptsError ? 'error' : 'ok',
								errorMessage: promptsError,
								onRetry: () => promptsRes.reload(),
								onEdit: handleEditPrompt,
								onDelete: handlePromptDelete,
								deletingPromptId,
								courseName: selectedCourseName,
								canManageOptions,
								breakPeriods:
									timelines.find(
										(t) => t.id === selectedTimelineId
									)?.meta?.break_periods || [],
							})
				)
			)
	);
};
