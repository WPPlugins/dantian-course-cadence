/**
 * Email Preferences Module
 *
 * Handles the per-course email opt-in / opt-out toggle checkboxes, a
 * trainer's per-kind trainer email toggles, and a trainer's per-course
 * session choice, rendered by the [dhcc_email_prefs] shortcode.
 *
 * @module email-prefs
 * @since 1.0.0
 */

import { frontendConfig, getAjaxUrl } from 'dhcc-config';
import { isSessionExpiredReply } from 'dhcc-api';

/**
 * Why a preference was not saved, in words the reader can act on.
 *
 * @param {*}      [reply]  - Parsed admin-ajax reply, when one arrived.
 * @param {number} [status] - Its HTTP status.
 * @return {string} Message
 */
const saveFailedText = (reply = null, status = 0) =>
	null !== reply && 'object' !== typeof reply && isSessionExpiredReply(reply, status)
		? frontendConfig.get(
				'sessionExpiredMessage',
				'Your session has expired. Reload the page and try again.'
			)
		: frontendConfig.getPath(
				'i18n.saveFailed',
				'Could not save. Please try again.'
			);

/**
 * Replace what a status container says. The box beside it already shows whether the reader is
 * subscribed, so the line only reports the save (UX-27). The container is an aria-live region,
 * so the note is announced.
 *
 * @param {HTMLElement|null} statusEl - The status container element
 * @param {string}           text     - The note to display
 * @param {string}           modifier - Class modifier (pending|saved|error)
 */
const setNote = (statusEl, text, modifier) => {
	if (!statusEl) {
		return;
	}
	const note = document.createElement('span');
	note.className = `dcc-email-pref-note dcc-email-pref-note--${modifier}`;
	note.textContent = text;
	statusEl.replaceChildren(note);
};

/**
 * Initialize email preference toggle handlers.
 */
export const initEmailPrefs = () => {
	const form = document.querySelector('.dcc-email-prefs-form');
	if (!form) {
		return;
	}

	const nonce = form.querySelector('[name="dhcc_email_prefs_nonce"]')?.value;

	const ajaxUrl = getAjaxUrl(frontendConfig);

	if (!nonce || !ajaxUrl) {
		return;
	}

	// Autosave is wired from here on: tell the truth in the markup. The hint is
	// server-rendered `hidden` (false without JS) and the Save row is hidden by
	// CSS on an enhanced form, leaving one honest affordance.
	form.classList.add('dcc-email-prefs-form--enhanced');
	const hint = form.querySelector('.dcc-email-prefs-hint');
	if (hint) {
		hint.hidden = false;
	}

	const toggles = form.querySelectorAll('.dcc-email-pref-toggle');

	// Autosave races the fallback "Save preferences" POST: while a toggle's
	// checkbox is mid-flight it is disabled, and HTML drops disabled controls
	// from serialized form data — so a same-window submit would silently
	// persist the pre-toggle state while still reporting success. Track how
	// many autosaves are in flight and defer any submit that lands during
	// that window until they have all settled, then replay it from the
	// now-consistent DOM.
	//
	// The replay uses form.requestSubmit(submitter), not form.submit():
	// submit() sends no submitter, so the Save button's name/value
	// (dhcc_email_prefs_submit=1) would be missing and the server would ignore
	// the POST (EmailPrefsShortcodeRenderer::handle_post()). requestSubmit()
	// also re-fires this listener, which is safe: by then nothing is in
	// flight, so it passes straight through.
	let inFlightCount = 0;
	let deferredSubmit = null;

	form.addEventListener('submit', (event) => {
		if (inFlightCount > 0) {
			event.preventDefault();
			// Repeated clicks while deferred collapse into one replay; the latest
			// submitter wins.
			deferredSubmit = { submitter: event.submitter };
		}
	});

	/**
	 * Replay the deferred submit with its original submitter, once.
	 */
	const replayDeferredSubmit = () => {
		const { submitter } = deferredSubmit;
		// Clear first so the submit event this triggers cannot replay again.
		deferredSubmit = null;

		if (submitter && submitter.form === form) {
			form.requestSubmit(submitter);
		} else {
			// Implicit submission (Enter in a field) has a default submitter
			// only when the browser supplies one; otherwise submit as-is.
			form.requestSubmit();
		}
	};

	toggles.forEach((checkbox) => {
		checkbox.addEventListener('change', async () => {
			// A course toggle carries data-course-id; a trainer email toggle
			// carries data-trainer-category and saves through its own action.
			const courseId = checkbox.dataset.courseId;
			const trainerCategory = checkbox.dataset.trainerCategory;
			const optedIn = checkbox.checked;
			const statusEl = trainerCategory
				? form.querySelector(
						`.dcc-email-pref-status[data-trainer-category="${trainerCategory}"]`
					)
				: form.querySelector(
						`.dcc-email-pref-status[data-course-id="${courseId}"]`
					);

			// Restore the prior settled state if the request does not succeed.
			const revert = (message = saveFailedText()) => {
				checkbox.checked = !optedIn;
				setNote(statusEl, message, 'error');
			};

			// Disable during request and say what is happening.
			inFlightCount += 1;
			checkbox.disabled = true;
			setNote(
				statusEl,
				optedIn
					? frontendConfig.getPath('i18n.subscribing', 'Subscribing…')
					: frontendConfig.getPath(
							'i18n.unsubscribing',
							'Unsubscribing…'
						),
				'pending'
			);

			const body = new FormData();
			body.append('nonce', nonce);
			if (trainerCategory) {
				body.append('action', 'dhcc_update_trainer_email_prefs');
				body.append('category', trainerCategory);
			} else {
				body.append('action', 'dhcc_update_email_prefs');
				body.append('course_id', courseId);
			}
			body.append('opted_in', optedIn ? 'true' : 'false');

			try {
				const response = await fetch(ajaxUrl, {
					method: 'POST',
					credentials: 'same-origin',
					body,
				});

				const data = await response.json();

				if (data.success) {
					setNote(
						statusEl,
						frontendConfig.getPath('i18n.saved', 'Saved'),
						'saved'
					);
				} else {
					revert(saveFailedText(data, response.status));
				}
			} catch {
				revert();
			} finally {
				checkbox.disabled = false;
				inFlightCount -= 1;
				if (inFlightCount === 0 && deferredSubmit) {
					replayDeferredSubmit();
				}
			}
		});
	});

	// A trainer's per-course session choice (D-09): one radio group per
	// course, saved through its own action. The settled value is tracked per
	// course so a failed save restores the radio that was checked before.
	form.querySelectorAll('.dcc-trainer-course-mode').forEach((group) => {
		const courseId = group.dataset.courseId;
		const radios = group.querySelectorAll('.dcc-trainer-course-mode-option');
		const statusEl = group.querySelector('.dcc-trainer-course-mode-status');
		let settled = group.querySelector(
			'.dcc-trainer-course-mode-option:checked'
		)?.value;

		const showStatus = (text, modifier) =>
			setNote(statusEl, text, modifier);

		radios.forEach((radio) => {
			radio.addEventListener('change', async () => {
				if (!radio.checked) {
					return;
				}
				const mode = radio.value;
				const revert = (message = saveFailedText()) => {
					radios.forEach((other) => {
						other.checked = other.value === settled;
					});
					showStatus(
						message,
						'error'
					);
				};

				inFlightCount += 1;
				radios.forEach((other) => {
					other.disabled = true;
				});
				showStatus(
					frontendConfig.getPath('i18n.saving', 'Saving…'),
					'pending'
				);

				const body = new FormData();
				body.append('nonce', nonce);
				body.append('action', 'dhcc_update_trainer_course_mode');
				body.append('course_id', courseId);
				body.append('mode', mode);

				try {
					const response = await fetch(ajaxUrl, {
						method: 'POST',
						credentials: 'same-origin',
						body,
					});
					const data = await response.json();
					if (data.success) {
						settled = mode;
						showStatus(
							typeof data.data?.message === 'string'
								? data.data.message
								: frontendConfig.getPath('i18n.saved', 'Saved'),
							'saved'
						);
					} else {
						revert(saveFailedText(data, response.status));
					}
				} catch {
					revert();
				} finally {
					radios.forEach((other) => {
						other.disabled = false;
					});
					inFlightCount -= 1;
					if (inFlightCount === 0 && deferredSubmit) {
						replayDeferredSubmit();
					}
				}
			});
		});
	});
};
