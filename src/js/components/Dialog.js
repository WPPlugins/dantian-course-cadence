/**
 * Dialog primitive (native <dialog> + showModal)
 *
 * One modal primitive for every admin dialog. The browser supplies inertness
 * of the page behind, top-layer containment and Escape routing (only the
 * topmost dialog receives it); this component adds deterministic initial focus,
 * focus return, a safe backdrop-click rule and a single teardown, all through
 * `openDialog()` in utils/modal-manager.js.
 *
 * Mounting <Dialog> opens it; unmounting closes it. The primitive never closes
 * itself: Escape and backdrop clicks call `onClose(reason)` and the parent
 * decides whether to unmount (so a dirty form can ask for confirmation first).
 *
 * Props:
 *  - onClose(reason)   required. reason is 'escape' | 'backdrop'. Held in a ref,
 *                      so a new function identity never re-runs the effect.
 *  - labelledBy        required. id of the element that names the dialog.
 *  - describedBy       optional. id of the element that describes it.
 *  - role              'dialog' (default) | 'alertdialog'. The attribute is only
 *                      written for 'alertdialog'; <dialog> is already a dialog.
 *  - initialFocus      optional ref object or CSS selector resolved inside the
 *                      dialog. Default: first enabled visible field, else first
 *                      focusable control, else the <dialog> itself. Synchronous
 *                      after showModal(); no timers.
 *  - returnFocus       optional () => Element|null, evaluated AT CLOSE TIME.
 *                      Default: the element focused when the dialog opened, if
 *                      still connected.
 *  - fallbackFocus     optional () => Element|null, used when neither of the
 *                      above is available. If it is null too, focus is left alone.
 *  - dismissOnBackdrop default true. Closes with 'backdrop' only when BOTH
 *                      pointerdown and click land on the <dialog> itself. Read
 *                      once, at mount.
 *  - className         extra classes for the inner box (.dcc-modal-dialog).
 *  - children          dialog content.
 *
 * Rule: return focus by stable id, never by a stored node across a re-render.
 * A node captured before a re-render may be detached by the time the dialog
 * closes; `returnFocus: () => document.getElementById('my-trigger')` resolves
 * the live element at close time.
 *
 * @module components/Dialog
 */

import { openDialog } from '../utils/modal-manager.js';

const { createElement, useEffect, useLayoutEffect, useRef } = wp.element;

/**
 * Dialog component
 *
 * @param {Object}        props                     - Component props
 * @param {Function}      props.onClose             - Called with 'escape' | 'backdrop'
 * @param {string}        props.labelledBy          - id of the labelling element
 * @param {string}        [props.describedBy]       - id of the describing element
 * @param {string}        [props.role]              - 'dialog' | 'alertdialog'
 * @param {Object|string} [props.initialFocus]      - Ref object or selector
 * @param {Function}      [props.returnFocus]       - () => Element|null, at close time
 * @param {Function}      [props.fallbackFocus]     - () => Element|null
 * @param {boolean}       [props.dismissOnBackdrop] - Default true
 * @param {string}        [props.className]         - Extra classes for the inner box
 * @param {*}             props.children            - Dialog content
 * @return {Element} React element
 */
export const Dialog = (props) => {
	const {
		labelledBy,
		describedBy,
		role,
		className = '',
		children,
	} = props;

	const dialogRef = useRef(null);
	const latest = useRef(props);

	// Always read the newest callbacks at event/close time without re-running the open effect.
	useLayoutEffect(() => {
		latest.current = props;
	});

	useEffect(() => {
		const dialogEl = dialogRef.current;
		if (!dialogEl) {
			return undefined;
		}

		const handle = openDialog(dialogEl, {
			initialFocus: (() => {
				const { initialFocus } = latest.current;
				if (initialFocus && typeof initialFocus === 'object') {
					return initialFocus.current || null;
				}
				return initialFocus || null;
			})(),
			onRequestClose: (reason) => latest.current.onClose(reason),
			returnFocus: () =>
				typeof latest.current.returnFocus === 'function'
					? latest.current.returnFocus()
					: null,
			fallbackFocus: () =>
				typeof latest.current.fallbackFocus === 'function'
					? latest.current.fallbackFocus()
					: null,
			dismissOnBackdrop: latest.current.dismissOnBackdrop !== false,
		});

		return () => handle.close();
		// Open once per mount; later prop changes are read through `latest`.
	}, []);

	const attrs = {
		ref: dialogRef,
		className: 'dcc-dialog',
		'aria-labelledby': labelledBy,
	};
	if (describedBy) {
		attrs['aria-describedby'] = describedBy;
	}
	if (role === 'alertdialog') {
		attrs.role = 'alertdialog';
	}

	return createElement(
		'dialog',
		attrs,
		createElement(
			'div',
			{ className: ['dcc-modal-dialog', className].filter(Boolean).join(' ') },
			children
		)
	);
};

/**
 * Dialog footer: the one button order for every admin dialog (matches WordPress
 * core and Gutenberg). Secondary actions (Cancel, Close, Keep editing, Preview)
 * come first in the DOM, the primary or destructive action last, aligned to the
 * end of the row. On a narrow screen the footer stacks with the primary on top
 * (CSS `column-reverse`), so the tab order stays secondary first.
 *
 * `status` is the outcome of the last save. It belongs here, not at the end of the form: the footer
 * is pinned over the scrolling body, so a message above it can be out of sight (H5).
 *
 * @param {Object}                 props             - Component props
 * @param {Element|null}           [props.status]    - Visible outcome of the last save, above the buttons
 * @param {Element|Element[]|null} [props.secondary] - Secondary action(s), rendered first
 * @param {Element|null}           [props.primary]   - Primary or destructive action, rendered last
 * @return {Element} React element
 */
export const DialogFooter = ({ status = null, secondary = null, primary = null }) =>
	createElement(
		'div',
		{ className: 'dcc-modal-footer' },
		status &&
			createElement('div', { className: 'dcc-modal-footer__status' }, status),
		...[].concat(secondary),
		primary
	);

export default Dialog;
