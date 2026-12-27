/**
 * Pending Suggestions admin page — confirm bulk Approve selected / Reject selected.
 *
 * The dialog is the shared one from admin-confirm.js, which also asks the per-row
 * Approve / Reject (`data-dcc-confirm`) questions.
 *
 * Progressive enhancement: without JS the bulk form submits as before and the
 * server-side handler is unchanged. Strings arrive via the
 * `dhcc-pending-suggestions` Script Module data island.
 */
import { readModuleData } from '../core/config.js';
import { ask } from './admin-confirm.js';

( function () {
	'use strict';

	function init() {
		const table = document.querySelector( '.wp-list-table' );
		const form = table ? table.closest( 'form' ) : null;
		if ( ! form || 'function' !== typeof form.requestSubmit ) {
			return;
		}
		const strings = ( readModuleData( 'dhcc-pending-suggestions' ) || {} ).strings || {};
		let confirmed = false;

		form.addEventListener( 'submit', function ( event ) {
			if ( confirmed ) {
				confirmed = false;
				return;
			}
			const submitter = event.submitter;
			// WP_List_Table posts the top select as `action`, the bottom as `action2`.
			const selectName = submitter && 'doaction2' === submitter.id ? 'action2' : 'action';
			const select = form.querySelector( 'select[name="' + selectName + '"]' );
			const action = select ? select.value : '';
			if ( 'bulk-approve' !== action && 'bulk-reject' !== action ) {
				return;
			}

			const count = form.querySelectorAll( 'tbody input[name="edit_ids[]"]:checked' ).length;
			if ( 0 === count ) {
				return;
			}

			// PHP renders one finished string per possible count (real plural forms per locale).
			const forms = strings[ 'bulk-approve' === action ? 'approve' : 'reject' ] || {};
			const message = forms[ String( count ) ];
			if ( ! message ) {
				return;
			}

			event.preventDefault();
			const rejecting = 'bulk-reject' === action;
			const labels = {
				...strings,
				confirm: rejecting ? strings.verb : strings.confirm,
				note: rejecting ? strings.note : '',
			};
			ask( message, labels, function ( note ) {
				confirmed = true;
				if ( rejecting ) {
					// One reason for every row rejected together; a textarea keeps its line breaks.
					let field = form.querySelector( 'textarea[name="review_note"]' );
					if ( ! field ) {
						field = document.createElement( 'textarea' );
						field.name = 'review_note';
						field.hidden = true;
						form.appendChild( field );
					}
					field.value = note;
				}
				form.requestSubmit( submitter || undefined );
			} );
		} );
	}

	// Deferred modules normally run before DOMContentLoaded, but a late or dynamic
	// load would miss that event entirely, so check the state rather than assume.
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
