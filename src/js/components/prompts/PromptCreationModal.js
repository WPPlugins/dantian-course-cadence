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
import { announce } from '../../utils/dom.js';
import { AUDIENCE_LABELS } from '../../utils/audience.js';
import { LessonPicker } from './LessonPicker.js';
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
	subject: '',
	body: '',
	attachments: '',
	linked_lessons: [],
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
		[
			'week_number',
			'day_offset',
			'audience',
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
		onClose();
	};

	// Escape, backdrop, the close button and Cancel all land here: a drafted
	// form asks before it is thrown away, a clean one closes directly.
	const handleRequestClose = () => {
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
			subject: form.subject,
			body: form.body,
			// Canonical `{ url }` shape — the REST sanitizer stores `{ url, label }`.
			attachments: form.attachments ? [{ url: form.attachments }] : [],
			placeholders: [],
			linked_lessons: form.linked_lessons,
		};

		try {
			await postJSON('prompts', payload);
			handleClose();
			// The workspace shows and announces the outcome once this dialog is
			// gone (RF-10), so the dialog does not announce it too.
			onSuccess(
				sprintf(
					/* translators: %d: week number the prompt was added to */
					__('Prompt added to week %d.', 'dantian-course-cadence'),
					weekNumber
				)
			);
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
		setForm({ ...form, [key]: value });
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
						...fieldA11y('week_number'),
					}),
					fieldErrorMessage('week_number')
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
							onChange: (e) =>
								setForm({
									...form,
									audience: e.target.value,
								}),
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
						onChange: (e) => setField('attachments', e.target.value),
						...fieldA11y('attachments', 'dcc-create-attachment-url-help'),
					}),
					fieldErrorMessage('attachments'),
					createElement(
						'p',
						{
							id: 'dcc-create-attachment-url-help',
							className: 'dcc-form-help-text',
						},
						__(
							'Links to this site, Google Drive, Dropbox or OneDrive. Add other domains in Settings \u2192 Workflow \u2192 Guidance-page attachment links \u2192 Allowed Attachment Domains.',
							'dantian-course-cadence'
						)
					)
				),
				createElement(LessonPicker, {
					courseId,
					selectedLessons: form.linked_lessons,
					onChange: (lessons) =>
						setForm({ ...form, linked_lessons: lessons }),
					fetchJSON,
				}),
				formError &&
					createElement(
						'div',
						{ className: 'dcc-form-status dcc-form-error' },
						formError
					),
				createElement(DialogFooter, {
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
							disabled: loading,
							'aria-busy': loading ? 'true' : 'false',
						},
						loading
							? __('Saving\u2026', 'dantian-course-cadence')
							: __('Create prompt', 'dantian-course-cadence')
					),
				})
			)
		),
		// Discard confirmation: a nested alert dialog, never window.confirm().
		confirmingDiscard &&
			createElement(
				Dialog,
				{
					role: 'alertdialog',
					labelledBy: 'dcc-prompt-create-discard-title',
					describedBy: 'dcc-prompt-create-discard-desc',
					initialFocus: '#dcc-prompt-create-keep-editing',
					onClose: () => setConfirmingDiscard(false),
				},
				createElement(
					'div',
					{ className: 'dcc-modal-header' },
					createElement(
						'h2',
						{ id: 'dcc-prompt-create-discard-title' },
						__('Discard this prompt?', 'dantian-course-cadence')
					)
				),
				createElement(
					'div',
					{ className: 'dcc-modal-body' },
					createElement(
						'p',
						{ id: 'dcc-prompt-create-discard-desc' },
						__(
							'What you have entered will be lost if you close this window.',
							'dantian-course-cadence'
						)
					)
				),
				createElement(DialogFooter, {
					secondary: createElement(
						'button',
						{
							id: 'dcc-prompt-create-keep-editing',
							type: 'button',
							className: 'dcc-button dcc-button--ghost',
							onClick: () => setConfirmingDiscard(false),
						},
						__('Keep editing', 'dantian-course-cadence')
					),
					primary: createElement(
						'button',
						{
							type: 'button',
							className: 'dcc-button dcc-button--danger',
							onClick: handleClose,
						},
						__('Discard prompt', 'dantian-course-cadence')
					),
				})
			)
	);
};
