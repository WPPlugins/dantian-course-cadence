/**
 * Test Email Shared Helpers
 *
 * Select population, the visible result notice and the send flow are the same
 * for the single-course and the combined test email forms, so they live here.
 *
 * @module modules/test-email-shared
 */

import {
	setText,
	setDisabled,
	empty,
	announce,
} from '../utils/dom.js';

const { __ } = window.wp.i18n;

/**
 * Read the value of an optional form control.
 *
 * @param {HTMLInputElement|HTMLSelectElement|null} control  Control, or null when the template omits it
 * @param {string}                                  fallback Value when the control is missing
 * @return {string} The control value, or the fallback
 */
export const readValue = (control, fallback = '') =>
	control ? control.value : fallback;

/**
 * The idle label of a send button.
 *
 * The template renders it (data-label) so a noun the active provider names
 * differently is never hard-coded here.
 *
 * @param {HTMLElement} button Send button
 * @return {string} Label to restore after a send
 */
export const getIdleLabel = (button) =>
	button.getAttribute('data-label') || button.textContent.trim();

/**
 * Replace a select's options with an optional placeholder followed by items.
 *
 * @param {HTMLSelectElement}                     select      Select to fill
 * @param {Array<{value: string, label: string}>} items       Options to add
 * @param {string|null}                           placeholder Text for a leading empty-value option, or null for none
 * @return {HTMLOptionElement|null} The placeholder option, or null
 */
export const fillSelect = (select, items, placeholder = null) => {
	empty(select);

	let placeholderOption = null;
	if (null !== placeholder) {
		placeholderOption = new Option(placeholder, '');
		select.add(placeholderOption);
	}

	items.forEach(({ value, label }) => {
		select.add(new Option(label, value));
	});

	return placeholderOption;
};

/**
 * Whether a send button is busy.
 *
 * @param {HTMLElement} button Send button
 * @return {boolean} True while a send is in flight
 */
export const isBusy = (button) => 'true' === button.getAttribute('aria-disabled');

/**
 * Mark a send button busy without removing it from the focus order.
 *
 * A natively disabled button that holds focus drops it to the body in some
 * browsers, so while sending the button is only aria-disabled; callers ignore
 * activation through isBusy().
 *
 * @param {HTMLElement} button Send button
 * @param {boolean}     busy   True while a send is in flight
 */
export const setBusy = (button, busy) => {
	if (busy) {
		button.setAttribute('aria-disabled', 'true');
	} else {
		button.removeAttribute('aria-disabled');
	}
	button.classList.toggle('disabled', busy);
};

/**
 * Clear the visible result notice.
 *
 * @param {HTMLElement|null} notice Notice element, if the template has one
 */
export const clearNotice = (notice) => {
	if (notice) {
		notice.className = '';
		setText(notice, '');
	}
};

/**
 * Show a visible result notice and announce it.
 *
 * The notice carries no live-region attributes; announce() is the screen-reader
 * channel, assertive for errors and polite otherwise.
 *
 * @param {HTMLElement|null} notice Notice element, if the template has one
 * @param {string}           type   'success', 'warning' or 'error'
 * @param {string}           text   Message
 */
export const showNotice = (notice, type, text) => {
	if (notice) {
		notice.className = `notice notice-${type}`;
		setText(notice, text);
	}
	announce(text, 'error' === type ? 'assertive' : 'polite');
};

/**
 * Run a test email send: busy state, request, notice, then restore the button.
 *
 * @param {Object}                options
 * @param {HTMLElement}           options.button    Send button
 * @param {HTMLElement|null}      options.notice    Visible result notice
 * @param {string}                options.idleLabel Button label to restore
 * @param {() => boolean}         options.isReady   Whether a recipient is chosen (re-enables the button)
 * @param {() => Promise<Object>} options.send      Performs the request; resolves to the response data
 */
export const runSend = async ({ button, notice, idleLabel, isReady, send }) => {
	if (isBusy(button)) {
		return;
	}

	setBusy(button, true);
	setText(button, __('Sending…', 'dantian-course-cadence'));
	clearNotice(notice);

	try {
		const result = await send();
		showNotice(
			notice,
			'success',
			result?.message ||
				__('Test email sent successfully.', 'dantian-course-cadence')
		);
	} catch (error) {
		showNotice(
			notice,
			'error',
			error.message || __('The test email could not be sent. Please try again.', 'dantian-course-cadence')
		);
	} finally {
		setBusy(button, false);
		setDisabled(button, !isReady());
		setText(button, idleLabel);
	}
};
