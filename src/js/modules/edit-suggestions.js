/**
 * Edit Suggestions Module
 *
 * Manages the trainer edit suggestion modal and submission functionality.
 * Allows trainers to suggest edits to guidance prompts.
 *
 * @module modules/edit-suggestions
 */

import {
	announce,
	ensureLiveRegions,
	on,
	delegate,
	byId,
	query,
	queryAll,
	create,
	show,
	hide,
	setText,
} from 'dhcc-dom';
import { DIALOG_TIMEOUT_MS, createAjaxClient } from 'dhcc-api';
import { frontendConfig } from 'dhcc-config';
import { openDialog } from 'dhcc-modal-manager';

/**
 * Initialize edit suggestions functionality
 *
 * Sets up the edit suggestion modal with form validation and AJAX submission.
 */
export const initEditSuggestions = () => {
	const modalElement = byId('dcc-edit-modal');

	if (!modalElement) {
		return;
	}

	// Setup AJAX client (check before allocating DOM references)
	const ajaxUrl = frontendConfig.get('ajaxUrl');
	const nonce = frontendConfig.get('nonce');
	if (!ajaxUrl || !nonce) {
		return;
	}

	// Persistent live regions must exist before the first announcement.
	ensureLiveRegions();

	// The modal is a native <dialog>: the browser supplies inertness, Escape and
	// focus containment; openDialog() adds initial focus, focus return and the
	// backdrop rule. `dialogHandle` is non-null while the dialog is open.
	let dialogHandle = null;

	// The "discard this suggestion?" question over it, while that is open.
	const discardElement = byId('dcc-edit-discard-modal');
	let discardHandle = null;

	// The field values the dialog opened with (or last submitted): anything else
	// is typing that closing would lose.
	let savedValues = '';

	// Pending success auto-close. Owned here so a manual close or a re-open
	// cancels it instead of letting it close a different prompt's dialog.
	let autoCloseTimer = null;

	// An applied edit is waiting for the page to reload: until then the card and its button
	// hold the old text. Closing early reloads at once, so no other dialog can open over it.
	let reloadOwed = false;

	const clearAutoCloseTimer = () => {
		if (autoCloseTimer !== null) {
			clearTimeout(autoCloseTimer);
			autoCloseTimer = null;
		}
	};

	// Get form elements
	const promptIdInput = byId('dcc-edit-prompt-id');
	const subjectInput = byId('dcc-edit-subject');
	const bodyInput = byId('dcc-edit-body');
	const reasonInput = byId('dcc-edit-reason');
	const messageDiv = byId('dcc-edit-message');
	const submitButton = byId('dcc-edit-submit');

	// The frontend has no wp.i18n: these come from the server-translated data
	// island and fall back to the request layer's generic text when absent.
	const ajaxClient = createAjaxClient({
		ajaxUrl,
		nonce,
		genericMessage: frontendConfig.get('submitError'),
		sessionExpiredMessage: frontendConfig.get('sessionExpiredMessage'),
		networkMessage: frontendConfig.get('networkMessage'),
		timeoutMs: DIALOG_TIMEOUT_MS,
		timeoutMessage: frontendConfig.get('timeoutMessage'),
	});

	// True from the moment a submission starts until the dialog closes (or the
	// request fails). The button uses aria-disabled plus this flag, never native
	// `disabled`: the button holds focus, and disabling it would drop focus to
	// <body> inside the open dialog.
	let submitting = false;

	// True only while the request itself is out: the dialog cannot be closed then.
	let sending = false;

	const setSubmitting = (busy) => {
		submitting = busy;
		// Read-only until the dialog closes or the request fails: what is typed then would
		// be lost when the dialog closes by itself. Focus stays in the field.
		[subjectInput, bodyInput, reasonInput].forEach((input) => {
			input.readOnly = busy;
		});
		if (!submitButton) {
			return;
		}
		if (busy) {
			submitButton.setAttribute('aria-disabled', 'true');
		} else {
			submitButton.removeAttribute('aria-disabled');
		}
	};

	const currentValues = () =>
		JSON.stringify([subjectInput.value, bodyInput.value, reasonInput.value]);

	/**
	 * Restore the submit button to its idle state.
	 */
	const resetSubmitButton = () => {
		setSubmitting(false);
		setText(
			submitButton,
			frontendConfig.get('submitLabel', 'Submit Suggestion')
		);
	};

	/**
	 * Open modal and populate with prompt data
	 * @param {HTMLElement} button
	 */
	const openModal = (button) => {
		// Re-opening while open (not reachable through the UI) must not stack.
		if (dialogHandle) {
			return;
		}

		const promptId = button.dataset.promptId;
		const promptSubject = button.dataset.promptSubject;
		const promptBody = button.dataset.promptBody;

		// Populate form
		promptIdInput.value = promptId;
		subjectInput.value = promptSubject;
		bodyInput.value = promptBody;
		reasonInput.value = '';
		savedValues = currentValues();

		clearAutoCloseTimer();
		resetSubmitButton();

		// Reset message and any per-field errors from a previous attempt
		hide(messageDiv);
		setText(messageDiv, '');
		requiredFields.forEach(clearFieldError);

		// Focus returns to the suggest button that opened the dialog. Named
		// explicitly because a click does not focus a button in every browser,
		// so the dialog's captured opener can be empty. The prompt list is not
		// re-rendered, so the node stays connected.
		dialogHandle = openDialog(modalElement, {
			returnFocus: () => button,
			onRequestClose: requestClose,
			onClose() {
				dialogHandle = null;
				clearAutoCloseTimer();
				resetSubmitButton();
				if (reloadOwed) {
					window.location.reload();
				}
			},
		});
	};

	/**
	 * Close the dialog (idempotent).
	 */
	const closeModal = () => {
		if (dialogHandle) {
			dialogHandle.close();
		}
	};

	/**
	 * Escape, the backdrop, the close button and Cancel: close, but ask first when
	 * that would lose typing. Refused while a submission is on its way.
	 */
	const requestClose = () => {
		if (sending) {
			return;
		}
		if (!discardElement || currentValues() === savedValues) {
			closeModal();
			return;
		}
		if (!discardHandle) {
			discardHandle = openDialog(discardElement, {
				initialFocus: '#dcc-edit-keep-editing',
				onClose() {
					discardHandle = null;
				},
			});
		}
	};

	/**
	 * Show message in modal
	 *
	 * The visible message is plain text (not a live region); the screen-reader
	 * announcement goes through the shared persistent live regions.
	 *
	 * @param {string}  message
	 * @param {boolean} isError
	 */
	const showMessage = (message, isError = false) => {
		messageDiv.className = isError
			? 'dcc-notice dcc-notice--error'
			: 'dcc-notice dcc-notice--success';
		setText(messageDiv, message);
		show(messageDiv);
		announce(message, isError ? 'assertive' : 'polite');
	};

	/**
	 * Required fields in DOM order, each with its visible per-field error.
	 * Messages come from the server-translated data island (the frontend has
	 * no wp.i18n).
	 */
	const requiredFields = [
		{
			input: subjectInput,
			error: byId('dcc-edit-subject-error'),
			configKey: 'subjectRequired',
			fallback: 'Subject is required.',
		},
		{
			input: bodyInput,
			error: byId('dcc-edit-body-error'),
			configKey: 'bodyRequired',
			fallback: 'Body is required.',
		},
		{
			input: reasonInput,
			error: byId('dcc-edit-reason-error'),
			configKey: 'reasonRequired',
			fallback: 'Please provide a reason for this change.',
		},
	];

	/**
	 * Tie a field to its error, when it has one, and keep the help the page tied to it (M12).
	 *
	 * @param {Object}  field    Entry of requiredFields.
	 * @param {boolean} hasError Whether its error is showing.
	 */
	const describeField = (field, hasError) => {
		const others = (field.input.getAttribute('aria-describedby') || '')
			.split(/\s+/)
			.filter((id) => id && id !== field.error.id);
		const ids = hasError ? [field.error.id, ...others] : others;
		if (ids.length) {
			field.input.setAttribute('aria-describedby', ids.join(' '));
		} else {
			field.input.removeAttribute('aria-describedby');
		}
	};

	/**
	 * Clear one field's invalid state and its visible error.
	 *
	 * @param {Object} field Entry of requiredFields.
	 */
	const clearFieldError = (field) => {
		field.input.removeAttribute('aria-invalid');
		describeField(field, false);
		setText(field.error, '');
		hide(field.error);
	};

	/**
	 * Mark one field invalid and show its error, tied to it by aria-describedby.
	 *
	 * @param {Object} field Entry of requiredFields.
	 */
	const setFieldError = (field) => {
		const message = frontendConfig.get(field.configKey, field.fallback);
		field.input.setAttribute('aria-invalid', 'true');
		describeField(field, true);
		setText(field.error, message);
		show(field.error);
	};

	/**
	 * Validate form inputs
	 *
	 * Every empty required field is marked invalid with its own error; focus
	 * moves to the first one, which reads its error via aria-describedby.
	 *
	 * @return {boolean} True when every required field has a value.
	 */
	const validateForm = () => {
		let firstInvalid = null;

		requiredFields.forEach((field) => {
			if (field.input.value.trim() === '') {
				setFieldError(field);
				if (!firstInvalid) {
					firstInvalid = field.input;
				}
			} else {
				clearFieldError(field);
			}
		});

		if (firstInvalid) {
			// The error renders once, inline on the field: focus lands on the
			// field and its aria-describedby error is read there. The modal
			// notice is kept for server results, so clear any stale one.
			hide(messageDiv);
			firstInvalid.focus();
			return false;
		}

		return true;
	};

	/**
	 * Reflect a just-submitted pending suggestion on the prompt card itself.
	 *
	 * The PENDING badge (`.dcc-badge--pending`) is otherwise server-rendered
	 * only (see PromptRenderer::render()), so without this the trainer's only
	 * confirmation is the transient in-modal message — it vanishes with the
	 * modal and nothing on the page reflects the new state until the next
	 * full page load. Matches the server markup exactly (same badge class
	 * list, appended to the card header; the `.dcc-suggest-edit-btn` now sits
	 * in the card footer, after the content) and updates an existing badge in
	 * place rather than stacking a duplicate, so repeat submissions against
	 * the same prompt stay idempotent.
	 *
	 * @param {string} promptId Prompt ID the suggestion was submitted for.
	 */
	const markPromptPending = (promptId) => {
		if (!promptId || typeof CSS === 'undefined' || !CSS.escape) {
			return;
		}

		const card = query(
			`.dcc-prompt[data-prompt-id="${CSS.escape(String(promptId))}"]`
		);
		if (!card) {
			return;
		}

		const pendingLabel = frontendConfig.get(
			'pendingBadge',
			'Edit Pending'
		);

		const header = card.querySelector('header');
		if (header) {
			const existingBadge = header.querySelector('.dcc-badge');
			if (existingBadge) {
				existingBadge.className =
					'dcc-badge dcc-badge--small dcc-badge--pending';
				setText(existingBadge, pendingLabel);
			} else {
				const badge = create(
					'span',
					{ class: 'dcc-badge dcc-badge--small dcc-badge--pending' },
					pendingLabel
				);
				header.appendChild(badge);
			}
		}

		// The trainer now has a suggestion waiting on this prompt: relabel the control as the
		// server does on the next load, so a second one reads as an addition, not a duplicate.
		// The aria-label string carries a %s placeholder for the prompt subject.
		const editButton = card.querySelector('.dcc-suggest-edit-btn');
		if (editButton) {
			setText(
				editButton,
				frontendConfig.get('suggestAnotherLabel', 'Suggest another edit')
			);
			const subjectEl = card.querySelector('.dcc-prompt__subject');
			editButton.setAttribute(
				'aria-label',
				frontendConfig
					.get(
						'suggestAnotherAria',
						'Suggest another edit to guidance: %s'
					)
					.replace('%s', subjectEl ? subjectEl.textContent.trim() : '')
			);
		}

		if (!card.querySelector('.dcc-edit-pending-notice')) {
			const notice = create(
				'p',
				{ class: 'dcc-edit-pending-notice' },
				frontendConfig.get(
					'pendingNotice',
					'Suggestion pending review'
				)
			);
			card.appendChild(notice);
		}
	};

	/**
	 * Submit edit suggestion
	 */
	const submitSuggestion = async () => {
		if (submitting) {
			return;
		}

		// Validate form
		if (!validateForm()) {
			return;
		}

		const promptId = promptIdInput.value;
		const subject = subjectInput.value.trim();
		const body = bodyInput.value.trim();
		const reason = reasonInput.value.trim();

		// Block re-submission and show loading (focus stays on the button)
		setSubmitting(true);
		setText(
			submitButton,
			frontendConfig.get('submittingLabel', 'Submitting…')
		);
		hide(messageDiv);
		sending = true;

		try {
			const response = await ajaxClient.post('dhcc_suggest_edit', {
				prompt_id: promptId,
				subject,
				body,
				reason,
			});

			// Sent: closing loses nothing now.
			sending = false;
			savedValues = currentValues();

			// Show success message
			showMessage(
				response.message ||
					frontendConfig.get(
						'submitSuccess',
						'Your edit suggestion has been submitted for review.'
					),
				false
			);

			// R2-11: keep Submit blocked through the success window so the
			// 2-second auto-close can't be raced into a double submission.
			setText(
				submitButton,
				frontendConfig.get('submittedLabel', 'Submitted ✓')
			);

			// If auto-approved, reload page to show updated content
			if (response.auto_applied) {
				reloadOwed = true;
				setTimeout(() => {
					window.location.reload();
				}, 1500);
			} else {
				// Optimistically reflect the pending suggestion on the prompt
				// card now — the modal is about to close and the server-side
				// PENDING badge would otherwise not appear until next page load.
				markPromptPending(promptId);

				// Close modal after 2 seconds
				clearAutoCloseTimer();
				autoCloseTimer = setTimeout(() => {
					autoCloseTimer = null;
					closeModal();
				}, 2000);
			}
		} catch (error) {
			sending = false;
			showMessage(
				error.message ||
					frontendConfig.get(
						'submitError',
						'Failed to submit suggestion.'
					),
				true
			);
			resetSubmitButton();
		}
	};

	// Event listeners

	// A field's error clears as soon as the user edits it
	requiredFields.forEach((field) => {
		on(field.input, 'input', () => clearFieldError(field));
	});

	// Header close (x) and Cancel
	queryAll('.dcc-modal-close, [data-modal-close]', modalElement).forEach(
		(closeButton) => {
			on(closeButton, 'click', (e) => {
				e.preventDefault();
				requestClose();
			});
		}
	);

	// The question's two answers
	on(byId('dcc-edit-keep-editing'), 'click', () => discardHandle?.close());
	on(byId('dcc-edit-discard'), 'click', () => {
		discardHandle?.close();
		closeModal();
	});

	// Open modal when suggest edit button clicked
	delegate(document, 'click', '.dcc-suggest-edit-btn', (e) => {
		e.preventDefault();
		openModal(e.target.closest('.dcc-suggest-edit-btn'));
	});

	// Submit button
	if (submitButton) {
		on(submitButton, 'click', (e) => {
			e.preventDefault();
			submitSuggestion();
		});
	}

	// PromptRenderer emits the suggest-edit buttons hidden. Reveal them only now
	// that the handlers above are bound, so a page without a working script
	// shows no inert controls. (A locked, disabled button is never hidden.)
	queryAll('.dcc-suggest-edit-btn[hidden]').forEach((button) => show(button));
};
