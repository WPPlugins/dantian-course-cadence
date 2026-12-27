/**
 * Native dialog helper
 *
 * `openDialog()` drives an existing `<dialog>` element opened with
 * `showModal()` and adds what the browser does not:
 * - Deterministic initial focus
 * - Focus return management
 * - A safe backdrop-click rule
 * - Escape routed through the caller
 *
 * @package
 * @since 1.0.0
 */

import { isVisible, releaseLiveRegions } from 'dhcc-dom';

/**
 * Selector for text-entry fields that can take initial focus.
 */
const FIELD_SELECTOR =
	'input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled])';

/**
 * Selector for any control that can take initial focus.
 */
const FOCUSABLE_SELECTOR = [
	'a[href]',
	'button:not([disabled])',
	'summary',
	'[tabindex]:not([tabindex="-1"])',
	FIELD_SELECTOR,
].join(', ');

/**
 * First visible match for a selector inside a root.
 *
 * @param {HTMLElement} root     - Search root
 * @param {string}      selector - CSS selector
 * @return {HTMLElement|null} The first visible match, or null
 */
const firstShown = (root, selector) =>
	Array.from(root.querySelectorAll(selector)).find(isVisible) || null;

/**
 * Open an existing `<dialog>` element as a modal, with unified behaviour.
 *
 * The browser supplies inertness, Escape routing (topmost dialog only) and
 * top-layer containment via `showModal()`. This adds the parts it does not:
 * deterministic initial focus, focus return, a safe backdrop-click rule and a
 * single idempotent teardown.
 *
 * Backdrop rule: a click dismisses only when BOTH pointerdown and click land on
 * the `<dialog>` element itself, so a text-selection drag that ends outside the
 * box never closes it.
 *
 * Focus return order at close time: `returnFocus()` -> the element focused when
 * the dialog opened (if still connected) -> `fallbackFocus()` -> leave focus
 * alone. Return focus by a stable id, never by a stored node across a re-render.
 *
 * @param {HTMLDialogElement}  dialogEl                  - The dialog element
 * @param {Object}             options                   - Configuration options
 * @param {Function}           options.onRequestClose    - Called with 'escape' | 'backdrop'; default closes the dialog. The caller decides whether to honour it.
 * @param {Function}           options.onClose           - Called once after the dialog has closed and focus has been restored
 * @param {HTMLElement|string} options.initialFocus      - Element, or selector resolved inside the dialog. Default: first enabled visible field, else first focusable control, else the dialog itself
 * @param {Function}           options.returnFocus       - () => Element|null, evaluated at close time
 * @param {Function}           options.fallbackFocus     - () => Element|null, used when nothing else can take focus
 * @param {boolean}            options.dismissOnBackdrop - Request close on backdrop click (default: true)
 * @return {{close: Function}} Handle; close() is idempotent
 */
export function openDialog(dialogEl, options = {}) {
	const {
		onRequestClose = null,
		onClose = null,
		initialFocus = null,
		returnFocus = null,
		fallbackFocus = null,
		dismissOnBackdrop = true,
	} = options;

	const doc = dialogEl.ownerDocument;
	const active = doc.activeElement;
	const opener = active && active !== doc.body ? active : null;

	let closed = false;
	let addedTabindex = false;
	let pointerStartedOnDialog = false;
	let focusBeforeNativeClose = null;

	const requestClose = (reason) => {
		if (closed) {
			return;
		}
		if (typeof onRequestClose === 'function') {
			onRequestClose(reason);
		} else {
			handle.close();
		}
	};

	const handleCancel = (event) => {
		// Keep the dialog open until the caller decides; Escape never closes it natively.
		if (!event.cancelable) {
			// The browser is about to close it whatever we do: handleNativeClose() re-opens it
			// and asks then. Asking now would put the caller's question under the re-opened dialog.
			focusBeforeNativeClose = doc.activeElement;
			return;
		}
		event.preventDefault();
		requestClose('escape');
	};

	const handlePointerDown = (event) => {
		pointerStartedOnDialog = event.target === dialogEl;
	};

	const handleClick = (event) => {
		const startedOnDialog = pointerStartedOnDialog;
		pointerStartedOnDialog = false;
		if (dismissOnBackdrop && startedOnDialog && event.target === dialogEl) {
			requestClose('backdrop');
		}
	};

	// Chromium closes a dialog natively on a repeated Escape with no user
	// activation in between (the cancel event is then not cancelable). Re-open it
	// and route the request through the caller like any other Escape.
	const handleNativeClose = () => {
		if (closed) {
			return;
		}
		if (dialogEl.isConnected) {
			dialogEl.showModal();
			// showModal() moves focus to the first control: put it back where the user was.
			if (
				focusBeforeNativeClose &&
				dialogEl.contains(focusBeforeNativeClose)
			) {
				focusBeforeNativeClose.focus();
			}
		}
		focusBeforeNativeClose = null;
		requestClose('escape');
	};

	const focusInitial = () => {
		let target = null;
		if (typeof initialFocus === 'string') {
			target = dialogEl.querySelector(initialFocus);
		} else if (initialFocus instanceof Element) {
			target = initialFocus;
		}
		if (!target || !dialogEl.contains(target)) {
			target =
				firstShown(dialogEl, FIELD_SELECTOR) ||
				firstShown(dialogEl, FOCUSABLE_SELECTOR);
		}
		if (!target) {
			if (!dialogEl.hasAttribute('tabindex')) {
				dialogEl.setAttribute('tabindex', '-1');
				addedTabindex = true;
			}
			target = dialogEl;
		}
		target.focus();
	};

	const restoreFocus = () => {
		const candidates = [
			typeof returnFocus === 'function' ? returnFocus() : null,
			opener,
			typeof fallbackFocus === 'function' ? fallbackFocus() : null,
		];
		const target = candidates.find(
			(el) => el instanceof Element && el.isConnected
		);
		if (target) {
			target.focus();
		}
	};

	const handle = {
		close() {
			if (closed) {
				return;
			}
			closed = true;

			dialogEl.removeEventListener('cancel', handleCancel);
			dialogEl.removeEventListener('pointerdown', handlePointerDown);
			dialogEl.removeEventListener('click', handleClick);
			dialogEl.removeEventListener('close', handleNativeClose);

			if (dialogEl.open) {
				dialogEl.close();
			}
			if (addedTabindex) {
				dialogEl.removeAttribute('tabindex');
				addedTabindex = false;
			}

			// Live regions announce() moved into this dialog go back to the page
			// before React removes it; otherwise a pending announcement is lost.
			releaseLiveRegions(dialogEl);

			restoreFocus();

			if (typeof onClose === 'function') {
				onClose();
			}
		},
	};

	dialogEl.addEventListener('cancel', handleCancel);
	dialogEl.addEventListener('pointerdown', handlePointerDown);
	dialogEl.addEventListener('click', handleClick);
	dialogEl.addEventListener('close', handleNativeClose);

	// showModal() throws on an already-open dialog (React StrictMode re-runs effects).
	if (!dialogEl.open) {
		dialogEl.showModal();
	}
	focusInitial();

	return handle;
}
