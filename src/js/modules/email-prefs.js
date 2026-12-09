/**
 * Email Preferences Module
 *
 * Handles the per-course email opt-in / opt-out toggle checkboxes, and a
 * trainer's per-kind trainer email toggles, rendered by the [dhcc_email_prefs]
 * shortcode.
 *
 * @module email-prefs
 * @since 1.0.0
 */

import { frontendConfig, getAjaxUrl } from 'dhcc-config';

/**
 * Set a badge element inside a status container using DOM APIs.
 *
 * @param {HTMLElement} statusEl   - The status container element
 * @param {string}      badgeClass - The modifier class for the badge (e.g. 'dcc-badge--pending')
 * @param {string}      text       - The text content to display
 */
const setBadge = (statusEl, badgeClass, text) => {
	const span = document.createElement('span');
	span.className = `dcc-badge dcc-badge--small ${badgeClass}`;
	span.textContent = text;
	while (statusEl.firstChild) {
		statusEl.removeChild(statusEl.firstChild);
	}
	statusEl.appendChild(span);
};

/**
 * Set the settled subscription badge for a course: the active "Subscribed"
 * badge when opted in, the inactive "Unsubscribed" badge when opted out.
 * No-ops when there is no status element. Used for both the success result
 * and the revert path, so the active/inactive mapping lives in one place.
 *
 * @param {HTMLElement|null} statusEl - The status container element
 * @param {boolean}          optedIn  - The effective opted-in state to reflect
 */
const setResolvedBadge = (statusEl, optedIn) => {
	if (!statusEl) {
		return;
	}
	setBadge(
		statusEl,
		optedIn ? 'dcc-badge--active' : 'dcc-badge--inactive',
		optedIn
			? frontendConfig.getPath('i18n.subscribed', 'Subscribed')
			: frontendConfig.getPath('i18n.unsubscribed', 'Unsubscribed')
	);
};

/**
 * Append a short plain-text note after the badge in a status container.
 * The container is an aria-live region, so the note is announced.
 *
 * @param {HTMLElement|null} statusEl - The status container element
 * @param {string}           text     - The note to display
 * @param {string}           modifier - Class modifier (saved|error)
 */
const addNote = (statusEl, text, modifier) => {
	if (!statusEl) {
		return;
	}
	const note = document.createElement('span');
	note.className = `dcc-email-pref-note dcc-email-pref-note--${modifier}`;
	note.textContent = ` ${text}`;
	statusEl.appendChild(note);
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
			const revert = () => {
				checkbox.checked = !optedIn;
				setResolvedBadge(statusEl, !optedIn);
				addNote(
					statusEl,
					frontendConfig.getPath(
						'i18n.saveFailed',
						'Could not save. Please try again.'
					),
					'error'
				);
			};

			// Disable during request and show an optimistic pending badge.
			inFlightCount += 1;
			checkbox.disabled = true;
			if (statusEl) {
				setBadge(
					statusEl,
					'dcc-badge--pending',
					optedIn
						? frontendConfig.getPath(
								'i18n.subscribing',
								'Subscribing…'
							)
						: frontendConfig.getPath(
								'i18n.unsubscribing',
								'Unsubscribing…'
							)
				);
			}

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
					setResolvedBadge(statusEl, optedIn);
					addNote(
						statusEl,
						frontendConfig.getPath('i18n.saved', 'Saved'),
						'saved'
					);
				} else {
					revert();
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
};
