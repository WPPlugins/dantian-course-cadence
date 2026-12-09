/**
 * First-activation notice — persist its dismissal.
 *
 * Core's `is-dismissible` only hides the notice for the current page view. When the user clicks
 * the notice's dismiss button this posts the dismissal to admin-ajax so the cue is retired for
 * good. The AJAX action, nonce and URL arrive via the `dhcc-welcome-notice` Script Module data
 * island (no URL guessing, nothing spliced into script source).
 */
import { readModuleData } from '../core/config.js';

( function () {
	'use strict';

	const data = readModuleData( 'dhcc-welcome-notice' ) || {};
	if ( ! data.action || ! data.nonce || ! data.ajaxUrl ) {
		return;
	}

	// Core adds the dismiss button after load, so listen at the document.
	document.addEventListener( 'click', function ( event ) {
		const target = event.target instanceof Element ? event.target : null;
		if ( ! target || ! target.closest( '.dcc-welcome-notice .notice-dismiss' ) ) {
			return;
		}
		const body = new FormData();
		body.append( 'action', data.action );
		body.append( '_wpnonce', data.nonce );
		fetch( data.ajaxUrl, { method: 'POST', credentials: 'same-origin', body } );
	} );
}() );
