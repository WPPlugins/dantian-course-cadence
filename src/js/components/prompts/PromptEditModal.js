/**
 * Prompt Edit Modal Component
 *
 * Modal dialog for editing existing prompts inline without scrolling
 * away from the prompt list. Uses AJAX save + refresh pattern.
 *
 * @module components/prompts/PromptEditModal
 */

const { createElement, useState, useEffect, useRef, useCallback } = wp.element;
const { __, _n, sprintf } = wp.i18n;
import { Dialog, DialogFooter } from '../Dialog.js';
import { DiscardDialog } from '../DiscardDialog.js';
import { announce } from '../../utils/dom.js';
import { AUDIENCE_LABELS, promptTypeForSave } from '../../utils/audience.js';
import { AttachmentHelp } from './AttachmentHelp.js';
import { LessonPicker } from './LessonPicker.js';
import {
	ResendChoice,
	moveOutcomeMessage,
	resendCount,
} from './ResendChoice.js';
import { PromptTypeField } from './PromptTypeField.js';
import { canLinkSessions, SessionLinkPanel } from './SessionPicker.js';
import { PlaceholderHint, placeholderHintId } from './PlaceholderHint.js';
import {
	PROMPT_SUBJECT_MAX_LENGTH,
	httpUrl as validateHttpUrl,
} from '../../utils/validation.js';
import { renderListSubject } from '../../utils/format.js';

// Visible required-field marker. The control's own `required` attribute carries
// the state for assistive technology, so the asterisk is decorative.
const requiredMark = () =>
	createElement(
		'span',
		{ className: 'dcc-required', 'aria-hidden': 'true' },
		'*'
	);

// What a history row records: the snapshot is the prompt as it was BEFORE the change
// that made it, so the label says what replaced it. Unknown sources get no label.
const versionSourceLabel = (source) => {
	switch (source) {
		case 'approval':
			return __(
				'Before an approved suggestion',
				'dantian-course-cadence'
			);
		case 'manual':
			return __('Before a manual edit', 'dantian-course-cadence');
		case 'rollback':
			return __('Before a restore', 'dantian-course-cadence');
		default:
			return '';
	}
};

// What a version's preview panel says: its body once read, else why there is none yet.
const previewText = (entry) => {
	if (entry?.status === 'error') {
		return __(
			'This version’s text could not be loaded. Close the preview and open it again to retry.',
			'dantian-course-cadence'
		);
	}
	if (entry?.status === 'ready') {
		return entry.text || __('(empty body)', 'dantian-course-cadence');
	}
	return __('Loading preview…', 'dantian-course-cadence');
};

// Screen-reader-only tail of a version's Restore button: which version it
// restores. The visible label stays "Restore"; a name that begins with it keeps
// the accessible name containing the visible one (WCAG 2.5.3).
const restoreAccessibleSuffix = (version) => {
	const when = version.created_at_display || version.created_at || '';
	const who = version.changed_by_name || '';
	if (!who) {
		return sprintf(
			/* translators: %s: version date and time. Follows the visible word "Restore" inside one button label. */
			__('version from %s', 'dantian-course-cadence'),
			when
		);
	}
	return sprintf(
		/* translators: 1: version date and time, 2: name of the user who made that version. Follows the visible word "Restore" inside one button label. */
		__('version from %1$s by %2$s', 'dantian-course-cadence'),
		when,
		who
	);
};

// One-line key for the marker, shown at the top of the form.
const requiredNote = () =>
	createElement(
		'p',
		{ className: 'dcc-form-help-text' },
		__('* Required', 'dantian-course-cadence')
	);

/**
 * Read the URL out of a stored attachment. The canonical stored shape is
 * `{ url, label }`; older rows may hold a bare URL string.
 *
 * @param {Object|string|undefined} attachment - Stored attachment.
 * @return {string} The attachment URL, or '' when there is none.
 */
const getAttachmentUrl = (attachment) => {
	if (typeof attachment === 'string') {
		return attachment;
	}
	return attachment?.url ?? '';
};

/**
 * Validate and normalise the move-preflight response before it is used.
 *
 * @param {*} res - Parsed response body.
 * @return {Object|null} `{ can_move, sent_count, blocked_message, legacy_note, resendable_count, due_week, legacy_rows }`,
 *                       or null when the response is not the expected shape.
 */
const normaliseMovePreflight = (res) => {
	if (!res || typeof res !== 'object' || typeof res.can_move !== 'boolean') {
		return null;
	}
	const sent = Number(res.sent_count);
	return {
		can_move: res.can_move,
		sent_count: Number.isFinite(sent) && sent > 0 ? Math.floor(sent) : 0,
		blocked_message:
			typeof res.blocked_message === 'string' ? res.blocked_message : '',
		legacy_note: typeof res.legacy_note === 'string' ? res.legacy_note : '',
		resendable_count: res.resendable_count,
		due_week: res.due_week,
		legacy_rows: res.legacy_rows,
	};
};

/**
 * Build the editable form state from a stored prompt.
 *
 * @param {Object} prompt - Prompt being edited.
 * @return {Object} Form state.
 */
const buildFormFromPrompt = (prompt) => {
	const validAudiences = ['student', 'trainer', 'both'];
	return {
		week_number: prompt.week,
		day_offset: prompt.day_offset ?? 0,
		audience: validAudiences.includes(prompt.audience)
			? prompt.audience
			: 'student',
		// DB v2: a Trainer prompt is a Session plan ('guidance') or a Notice.
		prompt_type: 'notice' === prompt.prompt_type ? 'notice' : 'guidance',
		subject: prompt.subject,
		body: prompt.body,
		attachments: getAttachmentUrl(prompt.attachments?.[0]),
		linked_lessons: Array.isArray(prompt.linked_lessons)
			? prompt.linked_lessons
			: [],
	};
};

/**
 * PromptEditModal component
 *
 * @param {Object}      props                 - Component props
 * @param {Object|null} props.prompt          - Prompt being edited (null = closed)
 * @param {Function}    props.putJSON         - Function to PUT JSON data
 * @param {Function}    props.postJSON        - Function to POST JSON data (version rollback)
 * @param {Function}    props.onSuccess       - Callback after a successful save or restore, once the dialog has closed; receives an optional message for the workspace
 * @param {Function}    props.onClose         - Callback to close the modal
 * @param {number}      props.courseId        - Course ID
 * @param {string}      props.courseName      - Course name, for the display-only dialog title
 * @param {Function}    props.fetchJSON       - REST helper (endpoint → Promise)
 * @param {Function}    [props.deleteJSON]    - REST DELETE helper (session unlink)
 * @param {Object|null} [props.timeline]      - The prompt's timeline (`type` decides session linking)
 * @param {Function}    [props.returnFocus]   - () => Element|null, resolved when the dialog closes
 * @param {Function}    [props.fallbackFocus] - () => Element|null, used when returnFocus gives nothing
 * @return {Element|null} React element or null when closed
 */
export const PromptEditModal = ({
	prompt,
	courseId,
	courseName,
	putJSON,
	postJSON,
	fetchJSON,
	deleteJSON,
	timeline = null,
	onSuccess,
	onClose,
	returnFocus,
	fallbackFocus,
}) => {
	const [form, setForm] = useState(() => ({
		week_number: 1,
		day_offset: 0,
		audience: 'student',
		prompt_type: 'guidance',
		subject: '',
		body: '',
		attachments: '',
		linked_lessons: [],
	}));
	const [status, setStatus] = useState('');
	// Explicit success/error flag set by the restore/save handlers — not inferred from
	// message text. The old status.includes(__('Prompt updated.')) check (JS-LOW-01) both
	// coupled display logic to a translated string AND mis-flagged the "Version restored."
	// success (which never contains "Prompt updated.") as an error.
	const [statusType, setStatusType] = useState('success');
	const [loading, setLoading] = useState(false);
	// Attachment URL validation error, tied to its input (aria-invalid +
	// aria-describedby). `attachmentFocus` is a counter: bumping it moves focus to
	// the field once the error is rendered.
	const [attachmentError, setAttachmentError] = useState('');
	const [attachmentFocus, setAttachmentFocus] = useState(0);
	const [versions, setVersions] = useState([]);
	// The history is keyset-paged (PERF-29, R9): `nextBefore` is the cursor for the
	// next older page, null once the oldest version is loaded.
	const [nextBefore, setNextBefore] = useState(null);
	const [loadingOlder, setLoadingOlder] = useState(false);
	// Version whose Restore button takes focus once a "Load older versions" page renders.
	const [focusVersionId, setFocusVersionId] = useState(0);
	const historyPromptRef = useRef(0);
	const historyListRef = useRef(null);
	const [historyOpen, setHistoryOpen] = useState(false);
	// Body previews by version id: { open, status: 'loading' | 'ready' | 'error', text }.
	// A body is read on first open (GET prompts/{id}/versions/{vid}) and kept for the session.
	const [previews, setPreviews] = useState({});
	const [restoringId, setRestoringId] = useState(0);
	// Version whose Restore awaits confirmation because the form has unsaved edits.
	const [confirmRestoreId, setConfirmRestoreId] = useState(0);
	// True while the "discard your changes?" alert dialog is showing.
	const [confirmingDiscard, setConfirmingDiscard] = useState(false);
	const keepEditingRef = useRef(null);
	const focusedRestoreRef = useRef(0);
	// Week move (DB v6). The week field is read-only here on purpose: a plain PUT
	// carrying week_number is a 422, because a stale modal renumbering content is
	// a mass-assignment hazard. Moving is a separate, explicit, audited call that
	// states the week the user is moving FROM.
	const [movePanelOpen, setMovePanelOpen] = useState(false);
	const [movePreflight, setMovePreflight] = useState(null);
	const [moveTarget, setMoveTarget] = useState('');
	const [moveBusy, setMoveBusy] = useState(false);
	const [moveError, setMoveError] = useState('');
	// 1.1.0 (D-31): send a moved prompt again in its later week. Off by default.
	const [moveResend, setMoveResend] = useState(false);
	const moveToggleRef = useRef(null);
	const movePanelRef = useRef(null);
	const moveTargetRef = useRef(null);
	// Post-success close: one timer, owned here, so it can be cleared on close,
	// unmount or prompt change and can only ever fire once.
	const finishRef = useRef({ timer: null, message: '' });
	const latestFinishRef = useRef(null);

	// Load the newest page of version history when the modal opens for a prompt. The modal
	// stays mounted while closed (`prompt` is null), so every disclosure state is reset here,
	// on close and on a different prompt: the list, its cursor, the focus target and whether
	// the <details> is open. Without it the next session would reopen already expanded.
	useEffect(() => {
		historyPromptRef.current = prompt?.id || 0;
		setVersions([]);
		setNextBefore(null);
		setLoadingOlder(false);
		setFocusVersionId(0);
		setHistoryOpen(false);
		setPreviews({});
		if (!prompt || !prompt.id || typeof fetchJSON !== 'function') {
			return;
		}
		let cancelled = false;
		fetchJSON(`prompts/${prompt.id}/versions`)
			.then((res) => {
				if (!cancelled) {
					setVersions(
						Array.isArray(res?.versions) ? res.versions : []
					);
					setNextBefore(res?.has_more ? res.next_before : null);
				}
			})
			.catch(() => {
				if (!cancelled) {
					setVersions([]);
				}
			});
		return () => {
			cancelled = true;
		};
	}, [prompt, fetchJSON]);

	// Open or close one version's body preview. The first open reads the body from the
	// single-version route; later opens reuse it. A failed read is announced and retried
	// on the next open.
	const togglePreview = (versionId) => {
		const current = previews[versionId];
		if (current?.open) {
			setPreviews((all) => ({
				...all,
				[versionId]: { ...all[versionId], open: false },
			}));
			return;
		}
		if (current?.status === 'ready' || current?.status === 'loading') {
			setPreviews((all) => ({
				...all,
				[versionId]: { ...all[versionId], open: true },
			}));
			return;
		}
		const promptId = prompt?.id;
		setPreviews((all) => ({
			...all,
			[versionId]: { open: true, status: 'loading', text: '' },
		}));
		fetchJSON(`prompts/${promptId}/versions/${versionId}`)
			.then((res) => {
				if (historyPromptRef.current !== promptId) {
					return;
				}
				setPreviews((all) => ({
					...all,
					[versionId]: {
						...all[versionId],
						status: 'ready',
						text: typeof res?.body_text === 'string' ? res.body_text : '',
					},
				}));
			})
			.catch(() => {
				if (historyPromptRef.current !== promptId) {
					return;
				}
				setPreviews((all) => ({
					...all,
					[versionId]: { ...all[versionId], status: 'error' },
				}));
				announce(
					__(
						'Could not load this version’s text.',
						'dantian-course-cadence'
					),
					'assertive'
				);
			});
	};

	// Append the next older page. Announced through the polite live region; focus
	// moves to the first newly loaded version's Restore button once it renders.
	const loadOlderVersions = async () => {
		if (!prompt || !prompt.id || nextBefore === null || loadingOlder) {
			return;
		}
		const promptId = prompt.id;
		setLoadingOlder(true);
		try {
			const res = await fetchJSON(
				`prompts/${promptId}/versions?before=${encodeURIComponent(
					nextBefore
				)}`
			);
			if (historyPromptRef.current !== promptId) {
				return;
			}
			const older = Array.isArray(res?.versions) ? res.versions : [];
			setVersions((current) => {
				const seen = new Set(current.map((v) => v.id));
				return current.concat(older.filter((v) => !seen.has(v.id)));
			});
			setNextBefore(res?.has_more ? res.next_before : null);
			if (older.length > 0) {
				setFocusVersionId(older[0].id);
			}
			announce(
				sprintf(
					/* translators: %d: number of older versions just loaded */
					_n(
						'%d older version loaded.',
						'%d older versions loaded.',
						older.length,
						'dantian-course-cadence'
					),
					older.length
				)
			);
		} catch (error) {
			if (historyPromptRef.current === promptId) {
				announce(error.message, 'assertive');
			}
		} finally {
			if (historyPromptRef.current === promptId) {
				setLoadingOlder(false);
			}
		}
	};

	// Reset the move panel whenever the modal switches prompt. moveBusy MUST be
	// cleared here: a successful move sets it true and never resets it (the modal
	// just closes), and this component instance is reused across prompts — so
	// without this the next prompt's move field stays disabled until a page
	// refresh remounts the component.
	useEffect(() => {
		setMovePanelOpen(false);
		setMovePreflight(null);
		setMoveError('');
		setMoveTarget('');
		setMoveBusy(false);
		setConfirmingDiscard(false);
		setConfirmRestoreId(0);
		setAttachmentError('');
	}, [prompt]);

	// Focus the attachment field after a failed submit, once its error and
	// aria-invalid state are in the DOM.
	useEffect(() => {
		if (attachmentFocus > 0) {
			const field = document.getElementById('dcc-edit-attachment-url');
			if (field) {
				field.focus();
			}
		}
	}, [attachmentFocus]);

	// Disclosure focus: opening moves focus to the move-target field; the toggle
	// itself is never unmounted, so closing simply leaves focus on it.
	useEffect(() => {
		if (movePanelOpen && moveTargetRef.current) {
			moveTargetRef.current.focus();
		}
	}, [movePanelOpen]);

	// When the preflight says this prompt cannot move, the field is disabled —
	// park focus on the panel so it does not fall out of the dialog.
	useEffect(() => {
		const field = moveTargetRef.current;
		if (!movePanelOpen || !movePreflight || movePreflight.can_move) {
			return;
		}
		if (!movePanelRef.current || !field) {
			return;
		}
		const active = field.ownerDocument.activeElement;
		if (active === field || active === field.ownerDocument.body) {
			movePanelRef.current.focus();
		}
	}, [movePanelOpen, movePreflight]);

	// Visible message, plus a screen-reader announcement for an error. The visible
	// text is not a live region; announce() writes to the persistent regions on
	// <body>. A success is not announced here: this modal unmounts, so the
	// workspace announces it after the close (scheduleFinish -> onSuccess, RF-10).
	const reportStatus = (type, message) => {
		setStatusType(type);
		setStatus(message);
		if (type === 'error') {
			announce(message, 'assertive');
		}
	};
	const reportMoveError = (message) => {
		setMoveError(message);
		announce(message, 'assertive');
	};

	const closeMovePanel = () => {
		// Focus the always-mounted toggle first: the focused Cancel is about to be hidden.
		if (moveToggleRef.current) {
			moveToggleRef.current.focus();
		}
		setMovePanelOpen(false);
		setMoveError('');
	};

	const unsavedFirstMessage = () =>
		__(
			'Save your other changes first. This closes the prompt, and they would be lost.',
			'dantian-course-cadence'
		);

	const cannotMoveMessage = () =>
		__('This prompt cannot be moved.', 'dantian-course-cadence');

	const openMovePanel = async () => {
		if (!prompt || !prompt.id || typeof fetchJSON !== 'function') {
			return;
		}
		setMovePanelOpen(true);
		setMoveError('');
		setMoveBusy(false);
		setMoveResend(false);
		setMoveTarget(String(form.week_number));
		try {
			const res = await fetchJSON(`prompts/${prompt.id}/move-preflight`);
			const preflight = normaliseMovePreflight(res);
			if (!preflight) {
				throw new Error('Unexpected move-preflight response');
			}
			setMovePreflight(preflight);
			if (!preflight.can_move) {
				announce(
					preflight.blocked_message || cannotMoveMessage(),
					'assertive'
				);
			}
		} catch (preflightErr) {
			setMovePreflight(null);
			reportMoveError(
				__(
					'Could not check whether this prompt can be moved.',
					'dantian-course-cadence'
				)
			);
		}
	};

	const toggleMovePanel = () => {
		if (busy) {
			return;
		}
		if (movePanelOpen) {
			closeMovePanel();
			return;
		}
		openMovePanel();
	};

	const handleMove = async () => {
		if (!prompt || !prompt.id || typeof postJSON !== 'function') {
			return;
		}

		const targetWeek = parseInt(moveTarget, 10);
		if (!Number.isInteger(targetWeek) || targetWeek < 1) {
			reportMoveError(
				__(
					'Enter a week number of 1 or higher.',
					'dantian-course-cadence'
				)
			);
			return;
		}
		if (targetWeek === form.week_number) {
			reportMoveError(
				__(
					'The prompt is already at that week.',
					'dantian-course-cadence'
				)
			);
			return;
		}

		// The move closes this dialog, so it would take the unsaved edits with it.
		if (isDirty()) {
			reportMoveError(unsavedFirstMessage());
			return;
		}

		setMoveBusy(true);
		setMoveError('');

		try {
			const result = await postJSON(`prompts/${prompt.id}/move`, {
				target_week: targetWeek,
				// Concurrency check — the server refuses with 409 if the prompt
				// moved since this modal was opened.
				expected_week: form.week_number,
				resend: canResendTo(targetWeek) && moveResend,
			});
			const movedMessage = moveOutcomeMessage(targetWeek, result);
			reportStatus('success', movedMessage);
			scheduleFinish(movedMessage);
		} catch (moveErr) {
			reportMoveError(moveErr.message);
			setMoveBusy(false);
		}
	};

	// D-31: offered to an administrator moving a prompt that people already received to a later
	// week whose emails have not gone out yet (resendCount()).
	const resendTo = (targetWeek) =>
		resendCount(movePreflight, form.week_number, targetWeek);
	const canResendTo = (targetWeek) => resendTo(targetWeek) > 0;

	// One busy gate for every mutating control: save, move and restore. It holds until the dialog
	// closes, and the fields take no typing under it: what is typed then would close with the dialog.
	const busy = loading || moveBusy || restoringId !== 0;

	// True when the form differs from the stored prompt (unsaved edits).
	const isDirty = () =>
		!!prompt &&
		JSON.stringify(form) !== JSON.stringify(buildFormFromPrompt(prompt));

	// The move field opens on the prompt's own week, so any other value was typed.
	const hasTypedMove = () =>
		movePanelOpen &&
		'' !== moveTarget &&
		parseInt(moveTarget, 10) !== form.week_number;

	const focusRestoreButton = (versionId) => {
		const button = keepEditingRef.current?.ownerDocument.getElementById(
			`dcc-restore-version-${versionId}`
		);
		if (button) {
			button.focus();
		}
	};

	const cancelRestoreConfirm = () => {
		const versionId = confirmRestoreId;
		setConfirmRestoreId(0);
		focusRestoreButton(versionId);
	};

	// Hand focus to the first version a "Load older versions" page added.
	useEffect(() => {
		if (!focusVersionId) {
			return;
		}
		const button = historyListRef.current?.querySelector(
			`#dcc-restore-version-${focusVersionId}`
		);
		if (button) {
			button.focus();
		}
		setFocusVersionId(0);
	}, [focusVersionId]);

	// Move focus into the confirmation when it appears.
	useEffect(() => {
		if (confirmRestoreId && keepEditingRef.current) {
			keepEditingRef.current.focus();
		}
	}, [confirmRestoreId]);

	const handleRestore = async (versionId, confirmed = false) => {
		if (!prompt || !prompt.id || typeof postJSON !== 'function') {
			return;
		}
		// The focused Restore button is aria-disabled rather than disabled, so
		// its click still arrives — ignore it while anything is in flight.
		if (busy) {
			return;
		}
		// Restoring replaces the form and closes the modal: never discard
		// unsaved edits without asking first.
		if (!confirmed && (isDirty() || hasTypedMove())) {
			setConfirmRestoreId(versionId);
			return;
		}
		if (confirmed) {
			focusRestoreButton(versionId);
			setConfirmRestoreId(0);
		}
		setRestoringId(versionId);
		setStatus('');
		try {
			await postJSON(`prompts/${prompt.id}/rollback/${versionId}`, {});
			reportStatus(
				'success',
				__('Version restored.', 'dantian-course-cadence')
			);
			// The dialog closes in 600 ms, so the workspace repeats the outcome
			// after it is gone (R29). Generic wording: the rollback response does
			// not return the new version number.
			scheduleFinish(
				__(
					'Version restored. The text it replaced is saved in version history.',
					'dantian-course-cadence'
				)
			);
		} catch (error) {
			reportStatus('error', error.message);
			setRestoringId(0);
		}
	};

	// Populate form when prompt changes
	useEffect(() => {
		if (!prompt) {
			return;
		}

		setForm(buildFormFromPrompt(prompt));
		setStatus('');
	}, [prompt]);

	const handleClose = useCallback(() => {
		if (finishRef.current.timer !== null) {
			clearTimeout(finishRef.current.timer);
			finishRef.current.timer = null;
		}
		setStatus('');
		setLoading(false);
		setRestoringId(0);
		setConfirmRestoreId(0);
		setConfirmingDiscard(false);
		onClose();
	}, [onClose]);

	// Keep the newest close/success callbacks for the timer to call.
	useEffect(() => {
		latestFinishRef.current = { handleClose, onSuccess };
	});

	// Unmounting drops any pending success timer. (Closing clears it in
	// handleClose, so a later open can never be closed by a stale timer.)
	useEffect(() => {
		const finish = finishRef.current;
		return () => {
			if (finish.timer !== null) {
				clearTimeout(finish.timer);
				finish.timer = null;
			}
		};
	}, []);

	// After a successful save/move/restore: let the user see the confirmation,
	// then close and refresh — once.
	const scheduleFinish = (message = '') => {
		const finish = finishRef.current;
		if (finish.timer !== null) {
			return;
		}
		finish.message = message;
		finish.timer = setTimeout(() => {
			finish.timer = null;
			if (latestFinishRef.current) {
				latestFinishRef.current.handleClose();
				latestFinishRef.current.onSuccess(finish.message);
			}
		}, 600);
	};

	if (!prompt) {
		return null;
	}

	const handleSubmit = async (event) => {
		event.preventDefault();
		// A save under a move, link or restore would send the old week and text back.
		if (busy) {
			return;
		}

		if (form.attachments) {
			const urlCheck = validateHttpUrl(
				form.attachments,
				__('Attachment URL', 'dantian-course-cadence')
			);
			if (!urlCheck.valid) {
				setStatus('');
				setAttachmentError(urlCheck.message);
				announce(urlCheck.message, 'assertive');
				setAttachmentFocus((count) => count + 1);
				return;
			}
		}

		setAttachmentError('');
		setLoading(true);
		setStatus('');

		// The form edits only the first attachment. Send the canonical `{ url, label }`
		// shape the REST sanitizer stores, keeping the existing label when the URL is
		// unchanged (otherwise it falls back to the file's basename at render time),
		// and carry every further attachment through unchanged so saving never drops them.
		const existingAttachments = Array.isArray(prompt.attachments)
			? prompt.attachments
			: [];
		const existingAttachment = existingAttachments[0];
		const attachment = { url: form.attachments };
		if (
			typeof existingAttachment?.label === 'string' &&
			existingAttachment.label &&
			getAttachmentUrl(existingAttachment) === form.attachments
		) {
			attachment.label = existingAttachment.label;
		}
		const attachments = [
			...(form.attachments ? [attachment] : []),
			...existingAttachments.slice(1),
		];

		const payload = {
			timeline_id: prompt.timeline_id,
			week_number: form.week_number,
			day_offset: form.day_offset,
			audience: form.audience,
			prompt_type: promptTypeForSave(form),
			subject: form.subject,
			body: form.body,
			attachments,
			placeholders: [],
			linked_lessons: form.linked_lessons,
		};

		try {
			await putJSON(`prompts/${prompt.id}`, payload);
			// A week typed in the move panel is a separate step: say that it was not taken.
			const updatedMessage = hasTypedMove()
				? sprintf(
						/* translators: %d: the week the prompt is in */
						__(
							'Prompt updated. It is still in week %d: to change the week, use Move prompt.',
							'dantian-course-cadence'
						),
						form.week_number
					)
				: __('Prompt updated.', 'dantian-course-cadence');
			reportStatus('success', updatedMessage);

			// Brief pause so user sees success, then close and refresh; the
			// workspace keeps the outcome visible and announces it (RF-10).
			scheduleFinish(updatedMessage);
		} catch (error) {
			// A refused attachment URL belongs beside its input, not in the
			// form-wide status line. Other refusals keep the status line.
			const attachmentReason = error.fieldErrors?.attachments;
			if (attachmentReason) {
				const otherReasons = Object.keys(error.fieldErrors)
					.filter((key) => 'attachments' !== key)
					.map((key) => error.fieldErrors[key]);
				setStatus(otherReasons.join(' '));
				setStatusType('error');
				setAttachmentError(attachmentReason);
				announce(error.message, 'assertive');
				setAttachmentFocus((count) => count + 1);
			} else {
				reportStatus('error', error.message);
			}
			setLoading(false);
		}
	};

	// Escape, backdrop and the close buttons are refused while a request is in
	// flight, so a half-finished save/move/restore cannot be dismissed under it.
	// Unsaved edits ask first, as New Prompt does.
	const requestClose = () => {
		if (busy) {
			return;
		}
		if (isDirty() || hasTypedMove()) {
			setConfirmingDiscard(true);
			return;
		}
		handleClose();
	};

	const isError = statusType === 'error';
	const weekDescriptor = sprintf(
		/* translators: %s: week number */
		__('Week %s', 'dantian-course-cadence'),
		form.week_number
	);
	const headerTitle = sprintf(
		/* translators: %s: prompt subject or week descriptor */
		__('Edit prompt — %s', 'dantian-course-cadence'),
		// UXR3-002: the title is a display surface — the subject as a student sees it, not the raw template
		// (the editable field below keeps the template).
		(prompt.subject &&
			renderListSubject(prompt.subject, {
				week: form.week_number,
				courseName,
			})) ||
			weekDescriptor
	);

	return createElement(
		Dialog,
		{
			labelledBy: 'dcc-prompt-edit-modal-title',
			initialFocus: '#dcc-edit-subject',
			onClose: requestClose,
			returnFocus,
			fallbackFocus,
		},
			// Header
			createElement(
				'div',
				{ className: 'dcc-modal-header' },
				createElement(
					'h2',
					{ id: 'dcc-prompt-edit-modal-title' },
					headerTitle
				),
				createElement(
					'button',
					{
						className: 'dcc-modal-close',
						onClick: requestClose,
						'aria-label': __(
							'Close modal',
							'dantian-course-cadence'
						),
						type: 'button',
					},
					'\u00d7'
				)
			),
			// Body — form fields
			createElement(
				'div',
				{ className: 'dcc-modal-body' },
				createElement(
					'form',
					{ onSubmit: handleSubmit, className: 'dcc-form' },
					requiredNote(),
					// D-44: before an edit to a week that has gone out, say who it reaches.
					prompt.sent &&
						createElement(
							'p',
							{
								className: 'dcc-notice dcc-notice--warning',
								role: 'note',
							},
							__(
								'This week has already gone out. Saving changes the text only for people sent it later; anyone who already received it is not sent it again.',
								'dantian-course-cadence'
							)
						),
					createElement(
						'div',
						{ className: 'dcc-form-row' },
						// A value the user cannot change is text, not a form control:
						// a read-only input looks editable and takes the first focus.
						createElement(
							'span',
							{ className: 'dcc-form-label' },
							__('Week number', 'dantian-course-cadence')
						),
						createElement(
							'p',
							{
								id: 'dcc-edit-week-number',
								className: 'dcc-edit-week-value',
							},
							sprintf(
								/* translators: %d: week number of the prompt being edited */
								__('Week %d', 'dantian-course-cadence'),
								form.week_number
							)
						),
						createElement(
							'p',
							{
								id: 'dcc-edit-week-number-help',
								className: 'dcc-form-help-text',
							},
							__(
								'The week is changed with a separate move, so delivery records stay correct.',
								'dantian-course-cadence'
							)
						),
						createElement(
							'button',
							{
								ref: moveToggleRef,
								type: 'button',
								className: 'dcc-button dcc-button--ghost dcc-button--small dcc-form-row__action',
								onClick: toggleMovePanel,
								'aria-expanded': movePanelOpen ? 'true' : 'false',
								'aria-controls': 'dcc-edit-move-panel',
							},
								__(
									'Move to another week…',
									'dantian-course-cadence'
								)
							),
						createElement(
							'div',
							{
								id: 'dcc-edit-move-panel',
								ref: movePanelRef,
								hidden: !movePanelOpen,
								tabIndex: -1,
								className: 'dcc-move-panel',
								},
								// Advisory: sent prompts move safely — delivery is
								// keyed to the prompt, not to its position.
								movePreflight &&
									movePreflight.can_move &&
									movePreflight.sent_count > 0 &&
									createElement(
										'p',
										{ className: 'dcc-form-help-text' },
										sprintf(
											/* translators: %d: number of people (students, and trainers for a trainer or Student + Trainer prompt) who already received this prompt */
											_n(
												'%d person has already received this prompt. They will not receive it again — moving it only changes when it reaches people who have not had it yet.',
												'%d people have already received this prompt. They will not receive it again — moving it only changes when it reaches people who have not had it yet.',
												movePreflight.sent_count,
												'dantian-course-cadence'
											),
											movePreflight.sent_count
										)
									),
								movePreflight &&
									!movePreflight.can_move &&
									createElement(
										'p',
										{
											className: 'dcc-status-message dcc-status-error',
										},
										movePreflight.blocked_message ||
											cannotMoveMessage()
									),
								// Note when the move IS allowed but will re-point
								// pre-upgrade delivery records with the prompt.
								movePreflight &&
									movePreflight.can_move &&
									movePreflight.legacy_note &&
									createElement(
										'p',
										{ className: 'dcc-form-help-text' },
										movePreflight.legacy_note
									),
								createElement(
									'label',
									{
										htmlFor: 'dcc-edit-move-target',
										className: 'dcc-block',
									},
									__(
										'Move to week',
										'dantian-course-cadence'
									)
								),
								createElement('input', {
									id: 'dcc-edit-move-target',
									ref: moveTargetRef,
									type: 'number',
									min: 1,
									value: moveTarget,
									disabled:
										busy ||
										!!(
											movePreflight &&
											!movePreflight.can_move
										),
									onChange: (e) =>
										setMoveTarget(e.target.value),
								}),
								canResendTo(parseInt(moveTarget, 10)) &&
									createElement(ResendChoice, {
										id: 'dcc-edit-move-resend',
										checked: moveResend,
										onChange: setMoveResend,
										disabled: busy,
										count: resendTo(
											parseInt(moveTarget, 10)
										),
										week: parseInt(moveTarget, 10),
									}),
								moveError &&
									createElement(
										'p',
										{
											className:
												'dcc-status-message dcc-status-error',
										},
										moveError
									),
								createElement(
									'div',
									{ className: 'dcc-mt-xs' },
									createElement(
										'button',
										{
											type: 'button',
											className: 'dcc-button dcc-button--small',
											onClick: handleMove,
											disabled:
												busy ||
												!!(
													movePreflight &&
													!movePreflight.can_move
												),
										},
										moveBusy
											? __(
													'Moving…',
													'dantian-course-cadence'
												)
											: __(
													'Move prompt',
													'dantian-course-cadence'
												)
									),
									createElement(
										'button',
										{
											type: 'button',
											className:
												'dcc-button dcc-button--ghost dcc-button--small dcc-ms-xs',
											onClick: closeMovePanel,
											disabled: busy,
										},
										__('Cancel', 'dantian-course-cadence')
									)
								)
							)
					),
					// Session-linked prompts (1.1.0): its own explicit call, like a week move.
					canLinkSessions(timeline) &&
						createElement(SessionLinkPanel, {
							prompt,
							fetchJSON,
							postJSON,
							deleteJSON,
							busy,
							blockedMessage: isDirty() ? unsavedFirstMessage() : '',
							onBusy: setMoveBusy,
							onDone: (message) => {
								reportStatus('success', message);
								scheduleFinish(message);
							},
						}),
					createElement(
						'div',
						{ className: 'dcc-form-row' },
						createElement(
							'label',
							{ htmlFor: 'dcc-edit-day-offset' },
							__('Day offset', 'dantian-course-cadence')
						),
						createElement('input', {
							id: 'dcc-edit-day-offset',
							type: 'number',
							min: 0,
							value: form.day_offset,
							readOnly: busy,
							onChange: (e) =>
								setForm({
									...form,
									day_offset:
										parseInt(e.target.value, 10) || 0,
								}),
							'aria-describedby': 'dcc-edit-day-offset-help',
						}),
						createElement(
							'p',
							{
								id: 'dcc-edit-day-offset-help',
								className: 'dcc-form-help-text',
							},
							__(
								'Orders prompts within the week; lower numbers appear first. It does not change when the email is sent: all of a week\'s guidance goes out together on the dispatch day.',
								'dantian-course-cadence'
							)
						)
					),
					createElement(
						'div',
						{ className: 'dcc-form-row' },
						createElement(
							'label',
							{ htmlFor: 'dcc-edit-audience' },
							__('Audience', 'dantian-course-cadence')
						),
						createElement(
							'select',
							{
								id: 'dcc-edit-audience',
								value: form.audience,
								disabled: busy,
								onChange: (e) =>
									setForm({
										...form,
										audience: e.target.value,
									}),
							},
							createElement(
								'option',
								{ value: 'student' },
								AUDIENCE_LABELS.student
							),
							createElement(
								'option',
								{ value: 'trainer' },
								AUDIENCE_LABELS.trainer
							),
							createElement(
								'option',
								{ value: 'both' },
								AUDIENCE_LABELS.both
							)
						)
					),
					'trainer' === form.audience &&
						createElement(PromptTypeField, {
							idPrefix: 'dcc-edit',
							value: form.prompt_type,
							locked: busy,
							onChange: (type) =>
								setForm({ ...form, prompt_type: type }),
						}),
					createElement(
						'div',
						{ className: 'dcc-form-row' },
						createElement(
							'label',
							{ htmlFor: 'dcc-edit-subject' },
							__('Subject', 'dantian-course-cadence'),
							' ',
							requiredMark()
						),
						createElement('input', {
							id: 'dcc-edit-subject',
							type: 'text',
							value: form.subject,
							readOnly: busy,
							onChange: (e) =>
								setForm({ ...form, subject: e.target.value }),
							maxLength: PROMPT_SUBJECT_MAX_LENGTH,
							required: true,
							...(placeholderHintId('dcc-edit')
								? {
										'aria-describedby':
											placeholderHintId('dcc-edit'),
									}
								: {}),
						})
					),
					createElement(
						'div',
						{ className: 'dcc-form-row' },
						createElement(
							'label',
							{ htmlFor: 'dcc-edit-body' },
							__('Body', 'dantian-course-cadence'),
							' ',
							requiredMark()
						),
						createElement('textarea', {
							id: 'dcc-edit-body',
							rows: 6,
							value: form.body,
							readOnly: busy,
							onChange: (e) =>
								setForm({ ...form, body: e.target.value }),
							required: true,
							...(placeholderHintId('dcc-edit')
								? {
										'aria-describedby':
											placeholderHintId('dcc-edit'),
									}
								: {}),
						}),
						createElement(PlaceholderHint, { idPrefix: 'dcc-edit' })
					),
					createElement(
						'div',
						{ className: 'dcc-form-row' },
						createElement(
							'label',
							{ htmlFor: 'dcc-edit-attachment-url' },
							__('Attachment URL', 'dantian-course-cadence')
						),
						createElement('input', {
							id: 'dcc-edit-attachment-url',
							type: 'url',
							value: form.attachments,
							readOnly: busy,
							onChange: (e) => {
								setForm({
									...form,
									attachments: e.target.value,
								});
								if (attachmentError) {
									setAttachmentError('');
								}
							},
							'aria-describedby': attachmentError
								? 'dcc-edit-attachment-url-help dcc-edit-attachment-url-error'
								: 'dcc-edit-attachment-url-help',
							...(attachmentError ? { 'aria-invalid': 'true' } : {}),
						}),
						attachmentError &&
							createElement(
								'p',
								{
									id: 'dcc-edit-attachment-url-error',
									className: 'dcc-form-error',
								},
								attachmentError
							),
						createElement(AttachmentHelp, { id: 'dcc-edit-attachment-url-help' })
					),
					createElement(LessonPicker, {
						courseId,
						selectedLessons: form.linked_lessons,
						locked: busy,
						onChange: (lessons) =>
							setForm({ ...form, linked_lessons: lessons }),
						fetchJSON,
						postJSON,
					}),
					versions.length > 0 &&
						createElement(
							'details',
							{
								className: 'dcc-version-history',
								open: historyOpen,
								onToggle: (e) =>
									setHistoryOpen(e.target.open),
							},
							createElement(
								'summary',
								{ className: 'dcc-version-history__summary' },
								nextBefore === null
									? sprintf(
											/* translators: %d: number of saved versions */
											__(
												'Version history (%d)',
												'dantian-course-cadence'
											),
											versions.length
										)
									: sprintf(
											/* translators: %d: number of saved versions loaded so far; more, older ones exist */
											__(
												'Version history (%d+)',
												'dantian-course-cadence'
											),
											versions.length
										)
							),
							createElement(
								'ul',
								{
									className: 'dcc-version-history__list',
									ref: historyListRef,
								},
								versions.map((v) =>
									createElement(
										'li',
										{
											key: v.id,
											className:
												'dcc-version-history__item',
										},
										createElement(
											'div',
											{
												className:
													'dcc-version-history__meta',
											},
											createElement(
												'span',
												{
													className:
														'dcc-version-history__subject',
												},
												v.subject ||
													__(
														'(no subject)',
														'dantian-course-cadence'
													)
											),
											versionSourceLabel(v.change_source) &&
												createElement(
													'span',
													{
														className:
															'dcc-version-history__source',
													},
													versionSourceLabel(
														v.change_source
													)
												),
											createElement(
												'span',
												{
													className:
														'dcc-version-history__detail',
												},
												`${
													v.created_at_display ||
													v.created_at ||
													''
												} · ${
													v.changed_by_name || ''
												}`
											)
										),
										createElement(
											'div',
											{
												className:
													'dcc-version-history__actions',
											},
											createElement(
												'button',
												{
													type: 'button',
													className:
														'dcc-button dcc-button--ghost dcc-button--small',
													id: `dcc-preview-version-${v.id}`,
													'aria-expanded':
														previews[v.id]?.open
															? 'true'
															: 'false',
													'aria-controls': `dcc-version-preview-${v.id}`,
													onClick: () =>
														togglePreview(v.id),
												},
												[
													__(
														'Preview',
														'dantian-course-cadence'
													),
													// The visible word stays first (WCAG 2.5.3); the
													// rest tells N identical buttons apart (2.4.6).
													' ',
													createElement(
														'span',
														{
															key: 'sr',
															className:
																'screen-reader-text',
														},
														restoreAccessibleSuffix(
															v
														)
													),
												]
											),
										createElement(
											'button',
											{
												type: 'button',
												className:
													'dcc-button dcc-button--ghost dcc-button--small',
												id: `dcc-restore-version-${v.id}`,
												// While anything is in flight the other Restore
												// buttons are disabled; the one holding focus is
												// aria-disabled instead so focus is never dropped.
												disabled:
													busy &&
													focusedRestoreRef.current !==
														v.id &&
													restoringId !== v.id,
												'aria-disabled':
													busy ? 'true' : undefined,
												onFocus: () => {
													focusedRestoreRef.current =
														v.id;
												},
												onBlur: () => {
													focusedRestoreRef.current = 0;
												},
												onClick: () =>
													handleRestore(v.id),
											},
											restoringId === v.id
												? __(
														'Restoring…',
														'dantian-course-cadence'
													)
												: [
														__(
															'Restore',
															'dantian-course-cadence'
														),
														// The visible label stays first (WCAG 2.5.3); the
														// rest tells N identical buttons apart (2.4.6).
														' ',
														createElement(
															'span',
															{
																key: 'sr',
																className:
																	'screen-reader-text',
															},
															restoreAccessibleSuffix(
																v
															)
														),
													]
										)
										),
										createElement(
											'div',
											{
												id: `dcc-version-preview-${v.id}`,
												className:
													'dcc-version-history__preview',
												hidden: !previews[v.id]?.open,
											},
											previewText(previews[v.id])
										)
									)
								)
							),
							nextBefore !== null &&
								createElement(
									'button',
									{
										type: 'button',
										className:
											'dcc-button dcc-button--ghost dcc-button--small dcc-mt-xs',
										// aria-disabled, not disabled, while a page loads,
										// so the button keeps focus.
										'aria-disabled': loadingOlder
											? 'true'
											: undefined,
										'aria-busy': loadingOlder
											? 'true'
											: undefined,
										onClick: loadOlderVersions,
									},
									loadingOlder
										? __(
												'Loading older versions…',
												'dantian-course-cadence'
											)
										: __(
												'Load older versions',
												'dantian-course-cadence'
											)
								),
							confirmRestoreId !== 0 &&
								createElement(
									'div',
									{
										className:
											'dcc-version-history__confirm dcc-mt-xs',
									},
									createElement(
										'p',
										{
											id: 'dcc-restore-confirm-text',
											className: 'dcc-mt-0',
										},
										__(
											'You have unsaved changes. Restoring this version will discard them.',
											'dantian-course-cadence'
										)
									),
									createElement(
										'button',
										{
											type: 'button',
											className: 'dcc-button dcc-button--small',
											onClick: () =>
												handleRestore(
													confirmRestoreId,
													true
												),
											disabled: busy,
										},
										__(
											'Restore and discard changes',
											'dantian-course-cadence'
										)
									),
									createElement(
										'button',
										{
											ref: keepEditingRef,
											type: 'button',
											className:
												'dcc-button dcc-button--ghost dcc-button--small dcc-ms-xs',
											'aria-describedby':
												'dcc-restore-confirm-text',
											onClick: cancelRestoreConfirm,
										},
										__('Keep editing', 'dantian-course-cadence')
									)
								)
						),
					createElement(DialogFooter, {
						status:
							status &&
							createElement(
								'p',
								{
									className: isError
										? 'dcc-form-status dcc-form-error'
										: 'dcc-form-status dcc-form-success',
								},
								status
							),
						secondary: createElement(
							'button',
							{
								type: 'button',
								className: 'dcc-button dcc-button--ghost',
								onClick: requestClose,
								disabled: busy,
							},
							__('Cancel', 'dantian-course-cadence')
						),
						primary: createElement(
							'button',
							{
								type: 'submit',
								className: 'dcc-button',
								// aria-disabled (not disabled) keeps focus on the button while
								// it saves; handleSubmit ignores a submit while busy.
								'aria-disabled': busy ? 'true' : undefined,
								'aria-busy': loading ? 'true' : 'false',
							},
							loading
								? __('Saving\u2026', 'dantian-course-cadence')
								: __('Update prompt', 'dantian-course-cadence')
						),
					})
				)
			),
			confirmingDiscard &&
				createElement(DiscardDialog, {
					idPrefix: 'dcc-prompt-edit',
					title: __(
						'Discard your changes to this prompt?',
						'dantian-course-cadence'
					),
					confirmLabel: __(
						'Discard changes',
						'dantian-course-cadence'
					),
					onKeep: () => setConfirmingDiscard(false),
					onDiscard: handleClose,
				})
	);
};
