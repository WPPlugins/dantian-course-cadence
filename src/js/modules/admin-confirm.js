/**
 * Admin confirmation prompts — one delegated listener for every `[data-dcc-confirm]`.
 *
 * A link or form that needs a "are you sure?" carries its question as plain data:
 *
 *     <a href="…" data-dcc-confirm="Reject this suggestion?">Reject</a>
 *     <form method="post" data-dcc-confirm="Remove this member?">…</form>
 *
 * There is no inline handler, so a translation containing an apostrophe cannot break out of a JS
 * string and silently skip the confirmation (PHP-18). The question is asked in the native modal
 * <dialog> from `dhcc-modal-manager`. Dialog labels arrive via the `dhcc-admin-confirm` Script
 * Module data island.
 *
 * Progressive enhancement: without JS a link is followed and a form submits, exactly as before.
 */
import { readModuleData } from '../core/config.js';
import { openDialog } from 'dhcc-modal-manager';

/**
 * Ask the user to confirm via a native modal <dialog>.
 *
 * The dialog is named by a short heading and described by the question, so a screen reader
 * announces the name once and the question as its description. Cancel holds initial focus: the
 * actions guarded here are destructive, so the safe answer is the default.
 *
 * @param {string}      message   Question text.
 * @param {Object}      labels    Strings ({ title, confirm, cancel }).
 * @param {Function}    onConfirm Called when the user confirms.
 * @param {HTMLElement} trigger   Control that started the action; focus returns to it.
 */
export function ask( message, labels, onConfirm, trigger ) {
	const dialog = document.createElement( 'dialog' );
	dialog.className = 'dcc-dialog dcc-confirm-dialog';
	dialog.setAttribute( 'aria-labelledby', 'dcc-confirm-title' );
	dialog.setAttribute( 'aria-describedby', 'dcc-confirm-text' );

	const box = document.createElement( 'div' );
	box.className = 'dcc-modal-dialog';

	const header = document.createElement( 'div' );
	header.className = 'dcc-modal-header';
	const title = document.createElement( 'h2' );
	title.id = 'dcc-confirm-title';
	title.textContent = labels.title || labels.confirm || 'Confirm';
	header.appendChild( title );

	const body = document.createElement( 'div' );
	body.className = 'dcc-modal-body';
	const text = document.createElement( 'p' );
	text.id = 'dcc-confirm-text';
	text.textContent = message;
	body.appendChild( text );

	const footer = document.createElement( 'div' );
	footer.className = 'dcc-modal-footer';
	const yes = document.createElement( 'button' );
	yes.type = 'button';
	yes.className = 'button button-primary';
	yes.textContent = labels.confirm || 'OK';
	const no = document.createElement( 'button' );
	no.type = 'button';
	no.className = 'button';
	no.textContent = labels.cancel || 'Cancel';
	// Secondary first, primary last: the one footer order of every dialog.
	footer.append( no, yes );

	box.append( header, body, footer );
	dialog.appendChild( box );
	document.body.appendChild( dialog );

	const handle = openDialog( dialog, {
		initialFocus: no,
		returnFocus() {
			return trigger;
		},
		onClose() {
			dialog.remove();
		},
	} );

	yes.addEventListener( 'click', function () {
		handle.close();
		onConfirm();
	} );
	no.addEventListener( 'click', function () {
		handle.close();
	} );
}

/**
 * Delegate click (links) and submit (forms) for `[data-dcc-confirm]`.
 *
 * Bound once per document: another bundle on the page may import this module too, and a second
 * pair of listeners would open two dialogs for one click.
 */
function bind() {
	const root = document.documentElement;
	if ( root.hasAttribute( 'data-dcc-confirm-bound' ) ) {
		return;
	}
	root.setAttribute( 'data-dcc-confirm-bound', '' );

	const labels = ( readModuleData( 'dhcc-admin-confirm' ) || {} ).strings || {};
	// Forms the user has already confirmed; their re-submission must not ask again.
	const confirmed = new WeakSet();

	document.addEventListener( 'click', function ( event ) {
		const link = event.target instanceof Element ? event.target.closest( 'a[data-dcc-confirm]' ) : null;
		if ( ! link || event.defaultPrevented ) {
			return;
		}
		event.preventDefault();
		// Read the modifiers now: the event is gone by the time the user confirms. A modified
		// click is still confirmed, then opens where the browser would have opened it.
		const inNewContext = event.ctrlKey || event.metaKey || event.shiftKey;
		ask( link.getAttribute( 'data-dcc-confirm' ) || '', labels, function () {
			if ( inNewContext ) {
				window.open( link.href, '_blank', 'noopener' );
			} else {
				window.location.assign( link.href );
			}
		}, link );
	} );

	document.addEventListener( 'submit', function ( event ) {
		const form = event.target;
		if ( ! ( form instanceof HTMLFormElement ) || ! form.hasAttribute( 'data-dcc-confirm' ) ) {
			return;
		}
		if ( confirmed.has( form ) ) {
			confirmed.delete( form );
			return;
		}
		event.preventDefault();
		const submitter = event.submitter || undefined;
		ask( form.getAttribute( 'data-dcc-confirm' ) || '', labels, function () {
			confirmed.add( form );
			if ( 'function' === typeof form.requestSubmit ) {
				form.requestSubmit( submitter );
			} else {
				confirmed.delete( form );
				form.submit();
			}
		}, submitter || form );
	} );
}

bind();
