/**
 * Prompt Creation Modal Component
 *
 * Modal dialog for creating new prompts. Opens when
 * the "Add New Prompt" button is clicked.
 *
 * @module components/prompts/PromptCreationModal
 */

const { createElement, useState, useEffect, useRef } = wp.element;
const { __, sprintf } = wp.i18n;
import { Dialog, DialogFooter } from '../Dialog.js';
import { DiscardDialog } from '../DiscardDialog.js';
import { announce } from '../../utils/dom.js';
import { AUDIENCE_LABELS, promptTypeForSave } from '../../utils/audience.js';
import { AttachmentHelp } from './AttachmentHelp.js';
import { LessonPicker } from './LessonPicker.js';
import { canLinkSessions, SessionSelect } from './SessionPicker.js';
import { PromptTypeField } from './PromptTypeField.js';
import { PlaceholderHint, placeholderHintId } from './PlaceholderHint.js';
import {
	PROMPT_SUBJECT_MAX_LENGTH,
	httpUrl as validateHttpUrl,
	required as validateRequired,
} from '../../utils/validation.js';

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

// week_number is held as the raw input string so the field can be cleared and
// retyped; it is parsed and validated on submit (JS-S1-01).
// Ids of the validated inputs; each error element is `<id>-error`.
const FIELD_IDS = {
	week_number: 'dcc-create-week-number',
	day_offset: 'dcc-create-day-offset',
	subject: 'dcc-create-subject',
	body: 'dcc-create-body',
	attachments: 'dcc-create-attachment-url',
};

const getDefaultPromptForm = (defaultWeek = 1) => ({
	week_number: String(defaultWeek),
	day_offset: '0',
	audience: 'student',
	prompt_type: 'guidance',
	subject: '',
	body: '',
	attachments: '',
	linked_lessons: [],
	// Session-linked prompts (1.1.0): the chosen Training Hub session, which sets the week.
	session: null,
});

/**
 * Whether the form differs from a freshly opened one.
 *
 * @param {Object} form        - Current form state
 * @param {number} defaultWeek - Week a fresh form starts with
 * @return {boolean} True when the user has entered or changed anything
 */
const isFormDirty = (form, defaultWeek) => {
	const initial = getDefaultPromptForm(defaultWeek);
	return (
		form.linked_lessons.length > 0 ||
		null !== form.session ||
		[
			'week_number',
			'day_offset',
			'audience',
			'prompt_type',
			'subject',
			'body',
			'attachments',
		].some((key) => form[key] !== initial[key])
	);
};

/**
 * PromptCreationModal component
 *
 * @param {Object}   props                 - Component props
 * @param {boolean}  props.isOpen          - Whether modal is open
 * @param {number}   props.timelineId      - Selected timeline ID
 * @param {Object}   [props.timeline]      - Selected timeline (`type` decides session linking)
 * @param {Function} props.postJSON        - Function to post JSON data
 * @param {Function} props.onSuccess       - Success callback; receives the outcome message
 * @param {Function} props.onClose         - Close callback
 * @param {number}   props.courseId        - Course ID
 * @param {Function} props.fetchJSON       - Function to fetch JSON data
 * @param {number}   props.defaultWeek     - Week pre-selected for a new prompt
 * @param {Function} [props.returnFocus]   - () => Element|null, evaluated when the dialog closes
 * @param {Function} [props.fallbackFocus] - () => Element|null, used when no return target exists
 * @return {Element|null} React element or null when closed
 */
export const PromptCreationModal = ({
	isOpen,
	timelineId,
	timeline = null,
	courseId,
	defaultWeek = 1,
	postJSON,
	fetchJSON,
	onSuccess,
	onClose,
	returnFocus,
	fallbackFocus,
}) => {
	const [form, setForm] = useState(() => getDefaultPromptForm(defaultWeek));
	// Form-level error (no single field to blame: missing timeline, server
	// failure). Shown as visible text and spoken through announce(): a live
	// region mounted together with its message is not reliably announced.
	const [formError, setFormError] = useState('');
	const [loading, setLoading] = useState(false);
	// True while the "discard your draft?" alert dialog is showing.
	const [confirmingDiscard, setConfirmingDiscard] = useState(false);
	// Per-field validation messages keyed like FIELD_IDS; the form-level
	// `formError` below is only for problems that belong to no single field.
	const [fieldErrors, setFieldErrors] = useState({});
	// `{ id }` of the input to focus after a failed submit (new object each time).
	const [focusRequest, setFocusRequest] = useState(null);
	// Read at open time only: a later change to defaultWeek (e.g. prompts
	// reloading) must not clobber what the user has already typed.
	const defaultWeekRef = useRef(defaultWeek);
	defaultWeekRef.current = defaultWeek;

	const handleClose = () => {
		setFormError('');
		setLoading(false);
		setConfirmingDiscard(false);
		setFieldErrors({});
		// The next opening renders once before its reset runs: leave nothing for it to pick up (W-1).
		setForm(getDefaultPromptForm(defaultWeekRef.current));
		onClose();
	};

	// Escape, backdrop, the close button and Cancel all land here: a drafted
	// form asks before it is thrown away, a clean one closes directly.
	const handleRequestClose = () => {
		// A prompt on its way is not dismissed under itself.
		if (loading) {
			return;
		}
		if (isFormDirty(form, defaultWeekRef.current)) {
			setConfirmingDiscard(true);
			return;
		}
		handleClose();
	};

	// Reset form when modal opens
	useEffect(() => {
		if (!isOpen) {
			return;
		}
		setForm(getDefaultPromptForm(defaultWeekRef.current));
		setFormError('');
		setLoading(false);
		setConfirmingDiscard(false);
		setFieldErrors({});
	}, [isOpen]);

	// Move focus to the first invalid field once its error is rendered.
	useEffect(() => {
		if (!focusRequest) {
			return;
		}
		const field = document.getElementById(focusRequest.id);
		if (field) {
			field.focus();
		}
	}, [focusRequest]);

	if (!isOpen) {
		return null;
	}

	const handleSubmit = async (event) => {
		event.preventDefault();

		if (loading) {
			return;
		}

		if (!timelineId) {
			const message = __(
				'Select a timeline before creating prompts.',
				'dantian-course-cadence'
			);
			setFormError(message);
			announce(message, 'assertive');
			return;
		}

		const errors = {};

		const weekText = String(form.week_number).trim();
		const weekNumber = /^\d+$/.test(weekText) ? parseInt(weekText, 10) : 0;
		if (weekNumber < 1) {
			errors.week_number = __(
				'Week number must be a whole number of 1 or more.',
				'dantian-course-cadence'
			);
		}

		// The raw text is kept while typing; a blank offset means 0.
		const offsetText = String(form.day_offset).trim();
		const dayOffset = /^\d+$/.test(offsetText)
			? parseInt(offsetText, 10)
			: 0;
		if (offsetText !== '' && !/^\d+$/.test(offsetText)) {
			errors.day_offset = __(
				'Day offset must be a whole number of 0 or more.',
				'dantian-course-cadence'
			);
		}

		const subjectCheck = validateRequired(
			form.subject,
			__('Subject', 'dantian-course-cadence')
		);
		if (!subjectCheck.valid) {
			errors.subject = subjectCheck.message;
		}

		const bodyCheck = validateRequired(
			form.body,
			__('Body', 'dantian-course-cadence')
		);
		if (!bodyCheck.valid) {
			errors.body = bodyCheck.message;
		}

		if (form.attachments) {
			const urlCheck = validateHttpUrl(
				form.attachments,
				__('Attachment URL', 'dantian-course-cadence')
			);
			if (!urlCheck.valid) {
				errors.attachments = urlCheck.message;
			}
		}

		setFieldErrors(errors);
		const firstInvalid = Object.keys(FIELD_IDS).find((key) => errors[key]);
		if (firstInvalid) {
			setFormError('');
			setFocusRequest({ id: FIELD_IDS[firstInvalid] });
			return;
		}

		setLoading(true);
		setFormError('');

		const payload = {
			timeline_id: timelineId,
			week_number: weekNumber,
			day_offset: dayOffset,
			audience: form.audience,
			prompt_type: promptTypeForSave(form),
			subject: form.subject,
			body: form.body,
			// Canonical `{ url }` shape — the REST sanitizer stores `{ url, label }`.
			attachments: form.attachments ? [{ url: form.attachments }] : [],
			placeholders: [],
			linked_lessons: form.linked_lessons,
		};

		try {
			const created = await postJSON('prompts', payload);
			let message = sprintf(
				/* translators: %d: week number the prompt was added to */
				__('Prompt added to week %d.', 'dantian-course-cadence'),
				weekNumber
			);
			// The link is its own call; the week already matches the session's.
			if (form.session && created?.id) {
				try {
					await postJSON(`prompts/${created.id}/session-link`, {
						session_id: form.session.session_id,
						expected_week: weekNumber,
					});
					message = sprintf(
						/* translators: 1: week number, 2: session label */
						__(
							'Prompt added to week %1$d, linked to %2$s.',
							'dantian-course-cadence'
						),
						weekNumber,
						form.session.label
					);
				} catch (linkError) {
					message = sprintf(
						/* translators: 1: week number, 2: why the session link failed */
						__(
							'Prompt added to week %1$d, but it could not be linked to the session: %2$s Edit the prompt to link it.',
							'dantian-course-cadence'
						),
						weekNumber,
						linkError.message
					);
				}
			}
			handleClose();
			// The workspace shows and announces the outcome once this dialog is
			// gone (RF-10), so the dialog does not announce it too.
			onSuccess(message);
		} catch (error) {
			// The server can name the fields it refused (error.fieldErrors): show
			// each reason beside its own input and send focus to the first one.
			// Anything it refused that has no input here stays a form-level error.
			const serverFieldErrors = error.fieldErrors || {};
			const ownFieldErrors = {};
			const otherReasons = [];
			Object.keys(serverFieldErrors).forEach((key) => {
				if (FIELD_IDS[key]) {
					ownFieldErrors[key] = serverFieldErrors[key];
				} else {
					otherReasons.push(serverFieldErrors[key]);
				}
			});
			const firstRefused = Object.keys(FIELD_IDS).find(
				(key) => ownFieldErrors[key]
			);
			if (firstRefused) {
				setFieldErrors(ownFieldErrors);
				setFormError(otherReasons.join(' '));
				setFocusRequest({ id: FIELD_IDS[firstRefused] });
			} else {
				setFormError(error.message);
			}
			announce(error.message, 'assertive');
			setLoading(false);
		}
	};

	// aria-invalid / aria-describedby for a validated input. `helpId` keeps an
	// existing help-text id in the description list.
	const fieldA11y = (key, helpId) => {
		const ids = [helpId, fieldErrors[key] ? `${FIELD_IDS[key]}-error` : null]
			.filter(Boolean)
			.join(' ');
		const attrs = {};
		if (fieldErrors[key]) {
			attrs['aria-invalid'] = 'true';
		}
		if (ids) {
			attrs['aria-describedby'] = ids;
		}
		return attrs;
	};

	// Visible error element tied to its input through aria-describedby.
	const fieldErrorMessage = (key) =>
		fieldErrors[key] &&
		createElement(
			'p',
			{
				id: `${FIELD_IDS[key]}-error`,
				className: 'dcc-form-error',
			},
			fieldErrors[key]
		);

	// Update one field and drop its stale error as soon as the user edits it.
	const setField = (key, value) => {
		setForm((current) => ({ ...current, [key]: value }));
		if (fieldErrors[key]) {
			setFieldErrors({ ...fieldErrors, [key]: undefined });
		}
	};
	return createElement(
		Dialog,
		{
			labelledBy: 'dcc-prompt-create-modal-title',
			onClose: handleRequestClose,
			returnFocus,
			fallbackFocus,
		},
		// Header
		createElement(
			'div',
			{ className: 'dcc-modal-header' },
			createElement(
				'h2',
				{ id: 'dcc-prompt-create-modal-title' },
				__('New Prompt', 'dantian-course-cadence')
			),
			createElement(
				'button',
				{
					className: 'dcc-modal-close',
					onClick: handleRequestClose,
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
				{ onSubmit: handleSubmit, className: 'dcc-form', noValidate: true },
				requiredNote(),
				createElement(
					'div',
					{ className: 'dcc-form-row' },
					createElement(
						'label',
						{ htmlFor: 'dcc-create-week-number' },
						__('Week number', 'dantian-course-cadence'),
						' ',
						requiredMark()
					),
					createElement('input', {
						id: 'dcc-create-week-number',
						type: 'number',
						min: 1,
						value: form.week_number,
						onChange: (e) => setField('week_number', e.target.value),
						required: true,
						// A linked session sets the week.
						readOnly: loading || null !== form.session,
						...fieldA11y(
							'week_number',
							null !== form.session
								? 'dcc-create-session-help'
								: undefined
						),
					}),
					fieldErrorMessage('week_number')
				),
				canLinkSessions(timeline) &&
					createElement(
						'div',
						{ className: 'dcc-form-row' },
						createElement(
							'label',
							{ htmlFor: 'dcc-create-session' },
							__('Training Hub session', 'dantian-course-cadence')
						),
						createElement(SessionSelect, {
							id: 'dcc-create-session',
							timelineId,
							value: form.session ? form.session.session_id : 0,
							onChange: (session) =>
								setForm((current) => ({
									...current,
									session,
									week_number: session
										? String(session.week)
										: current.week_number,
								})),
							fetchJSON,
							disabled: loading,
							describedBy: 'dcc-create-session-help',
						}),
						createElement(
							'p',
							{
								id: 'dcc-create-session-help',
								className: 'dcc-form-help-text',
							},
							__(
								'Optional. Linking files the prompt in the week its session falls in. If the session later moves, the prompt stays where it is and is flagged for you to decide.',
								'dantian-course-cadence'
							)
						)
					),
				createElement(
					'div',
					{ className: 'dcc-form-row' },
					createElement(
						'label',
						{ htmlFor: 'dcc-create-day-offset' },
						__('Day offset', 'dantian-course-cadence')
					),
					createElement('input', {
						id: 'dcc-create-day-offset',
						type: 'number',
						min: 0,
						value: form.day_offset,
						readOnly: loading,
						onChange: (e) => setField('day_offset', e.target.value),
						...fieldA11y('day_offset', 'dcc-create-day-offset-help'),
					}),
					fieldErrorMessage('day_offset'),
					createElement(
						'p',
						{
							id: 'dcc-create-day-offset-help',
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
						{ htmlFor: 'dcc-create-audience' },
						__('Audience', 'dantian-course-cadence')
					),
					createElement(
						'select',
						{
							id: 'dcc-create-audience',
							value: form.audience,
							disabled: loading,
							onChange: (e) =>
								setForm((current) => ({
									...current,
									audience: e.target.value,
								})),
							'aria-describedby': 'dcc-create-audience-help',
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
					),
					createElement(
						'p',
						{
							id: 'dcc-create-audience-help',
							className: 'dcc-form-help-text',
						},
						__(
							'Who will receive this guidance email',
							'dantian-course-cadence'
						)
					)
				),
				'trainer' === form.audience &&
					createElement(PromptTypeField, {
						idPrefix: 'dcc-create',
						value: form.prompt_type,
						locked: loading,
						onChange: (type) =>
							setForm((current) => ({
								...current,
								prompt_type: type,
							})),
					}),
				createElement(
					'div',
					{ className: 'dcc-form-row' },
					createElement(
						'label',
						{ htmlFor: 'dcc-create-subject' },
						__('Subject', 'dantian-course-cadence'),
						' ',
						requiredMark()
					),
					createElement('input', {
						id: 'dcc-create-subject',
						type: 'text',
						value: form.subject,
						readOnly: loading,
						onChange: (e) => setField('subject', e.target.value),
						maxLength: PROMPT_SUBJECT_MAX_LENGTH,
						required: true,
						...fieldA11y('subject', placeholderHintId('dcc-create')),
					}),
					fieldErrorMessage('subject')
				),
				createElement(
					'div',
					{ className: 'dcc-form-row' },
					createElement(
						'label',
						{ htmlFor: 'dcc-create-body' },
						__('Body', 'dantian-course-cadence'),
						' ',
						requiredMark()
					),
					createElement('textarea', {
						id: 'dcc-create-body',
						rows: 6,
						value: form.body,
						readOnly: loading,
						onChange: (e) => setField('body', e.target.value),
						required: true,
						...fieldA11y('body', placeholderHintId('dcc-create')),
					}),
					createElement(PlaceholderHint, { idPrefix: 'dcc-create' }),
					fieldErrorMessage('body')
				),
				createElement(
					'div',
					{ className: 'dcc-form-row' },
					createElement(
						'label',
						{ htmlFor: 'dcc-create-attachment-url' },
						__('Attachment URL', 'dantian-course-cadence')
					),
					createElement('input', {
						id: 'dcc-create-attachment-url',
						type: 'url',
						value: form.attachments,
						readOnly: loading,
						onChange: (e) => setField('attachments', e.target.value),
						...fieldA11y('attachments', 'dcc-create-attachment-url-help'),
					}),
					fieldErrorMessage('attachments'),
					createElement(AttachmentHelp, { id: 'dcc-create-attachment-url-help' })
				),
				createElement(LessonPicker, {
					courseId,
					selectedLessons: form.linked_lessons,
					locked: loading,
					onChange: (lessons) =>
						setForm((current) => ({
							...current,
							linked_lessons: lessons,
						})),
					fetchJSON,
					postJSON,
				}),
				createElement(DialogFooter, {
					status:
						formError &&
						createElement(
							'p',
							{ className: 'dcc-form-status dcc-form-error' },
							formError
						),
					secondary: createElement(
						'button',
						{
							type: 'button',
							className: 'dcc-button dcc-button--ghost',
							onClick: handleRequestClose,
							disabled: loading,
						},
						__('Cancel', 'dantian-course-cadence')
					),
					primary: createElement(
						'button',
						{
							type: 'submit',
							className: 'dcc-button',
							// aria-disabled (not disabled) keeps focus on the button while it
							// saves; handleSubmit ignores a second submit.
							'aria-disabled': loading ? 'true' : undefined,
							'aria-busy': loading ? 'true' : 'false',
						},
						loading
							? __('Saving\u2026', 'dantian-course-cadence')
							: __('Create prompt', 'dantian-course-cadence')
					),
				})
			)
		),
		confirmingDiscard &&
			createElement(DiscardDialog, {
				idPrefix: 'dcc-prompt-create',
				title: __('Discard this prompt?', 'dantian-course-cadence'),
				confirmLabel: __('Discard prompt', 'dantian-course-cadence'),
				onKeep: () => setConfirmingDiscard(false),
				onDiscard: handleClose,
			})
	);
};
