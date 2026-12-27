/**
 * Class Member Picker (W3 — Enrollment UX)
 *
 * Progressive-enhancement typeahead for the Native-provider Classes → Manage
 * Members page. Reveals a debounced user search with multi-select chips so an
 * operator can add several people at once by name/email, instead of typing raw
 * numeric WP user IDs. Without JS the server-rendered numeric-ID field still
 * works; this script hides that fallback and shows the picker.
 *
 * Delivered as a native WordPress Script Module — it cannot use @wordpress/i18n
 * (modules can't depend on the classic wp-i18n handle), so the few UI strings
 * are read from data-* attributes the PHP side translated. Native DOM + fetch
 * only (no jQuery); user-supplied text is written via textContent.
 *
 * @module modules/class-member-picker
 */

import { announce, ensureLiveRegions } from 'dhcc-dom';
import { createLatestGate, isExpiredRestNonce } from 'dhcc-api';

const SELECTOR = '.dcc-member-picker';
const MIN_TERM = 2;

/**
 * Debounce a function.
 *
 * @param {Function} fn    Callback.
 * @param {number}   delay Milliseconds.
 * @return {Function} Debounced callback.
 */
function debounce( fn, delay ) {
	let timer;
	return ( ...args ) => {
		clearTimeout( timer );
		timer = setTimeout( () => fn( ...args ), delay );
	};
}

/**
 * Wire one picker container.
 *
 * @param {HTMLElement} container The .dcc-member-picker element.
 */
function init( container ) {
	const restRoot = container.dataset.restRoot;
	const classId = container.dataset.classId;
	const search = container.querySelector( '#dcc-member-search' );
	const results = container.querySelector( '#dcc-member-results' );
	const chosen = container.querySelector( '.dcc-member-chosen' );
	if ( ! restRoot || ! classId || ! search || ! results || ! chosen ) {
		return;
	}

	const nonce = container.dataset.nonce;
	const status = container.querySelector( '.dcc-member-status' );
	const form = container.closest( 'form' );
	const manual = form ? form.querySelector( '.dcc-member-manual' ) : null;
	const addUserUrl = container.dataset.addUserUrl || '';
	const i18n = {
		// Template carrying a %s placeholder for the person's name.
		remove: container.dataset.i18nRemove || '',
		student: container.dataset.i18nStudent || '',
		trainer: container.dataset.i18nTrainer || '',
		noResults: container.dataset.i18nNoresults || '',
		addUser: container.dataset.i18nAdduser || '',
		chosen: container.dataset.i18nChosen || '',
		added: container.dataset.i18nAdded || '',
		removed: container.dataset.i18nRemoved || '',
		searchError: container.dataset.i18nSearcherror || '',
		sessionExpired: container.dataset.i18nSessionexpired || '',
		noSelection: container.dataset.i18nNoselection || '',
	};

	// Persistent live regions must exist before the first announcement.
	ensureLiveRegions();

	// Reveal the picker, retire the no-JS numeric fallback.
	container.hidden = false;
	if ( manual ) {
		manual.hidden = true;
		const manualInput = manual.querySelector( '#student_id' );
		if ( manualInput ) {
			manualInput.disabled = true;
		}
	}

	const selected = new Map();
	// Only the newest search may render: older in-flight requests are aborted.
	const searchGate = createLatestGate();
	let current = [];
	let activeIndex = -1;

	const showStatus = ( message, withAddUserLink = false ) => {
		if ( ! status ) {
			return;
		}
		if ( message ) {
			status.textContent = message;
			if ( withAddUserLink && addUserUrl && i18n.addUser ) {
				const link = document.createElement( 'a' );
				link.href = addUserUrl;
				link.textContent = i18n.addUser;
				status.append( ' ', link );
			}
			status.hidden = false;
		} else {
			status.textContent = '';
			status.hidden = true;
		}
	};

	// Visible message plus the screen-reader announcement (visible text is not a live region).
	const showError = ( message ) => {
		showStatus( message );
		announce( message, 'assertive' );
	};

	// Empty-submit state: the message is tied to the input until a person is chosen.
	let invalid = false;
	const clearInvalid = () => {
		if ( ! invalid ) {
			return;
		}
		invalid = false;
		search.removeAttribute( 'aria-invalid' );
		search.removeAttribute( 'aria-describedby' );
		showStatus( '' );
	};

	const closeResults = () => {
		// Closing the list also retires any search still in flight, so a late
		// response can never reopen it under a cleared or abandoned input.
		searchGate.abort();
		results.hidden = true;
		results.replaceChildren();
		search.setAttribute( 'aria-expanded', 'false' );
		search.removeAttribute( 'aria-activedescendant' );
		activeIndex = -1;
		current = [];
	};

	// Fill a "%s" template with a person's name. A function replacer keeps
	// "$" sequences in the name literal.
	const withName = ( template, name ) =>
		template ? template.replace( '%s', () => name ) : '';
	const removeLabel = ( name ) => withName( i18n.remove, name ) || name;

	const renderChips = () => {
		chosen.replaceChildren();
		selected.forEach( ( data, id ) => {
			const li = document.createElement( 'li' );
			li.className = 'dcc-member-chip';

			const label = document.createElement( 'span' );
			label.className = 'dcc-member-chip__label';
			label.textContent = data.name;

			const field = document.createElement( 'input' );
			field.type = 'hidden';
			field.name = 'student_ids[]';
			field.value = String( id );

			const remove = document.createElement( 'button' );
			remove.type = 'button';
			remove.className = 'dcc-member-chip__remove';
			remove.setAttribute( 'aria-label', removeLabel( data.name ) );
			remove.textContent = '×';
			remove.addEventListener( 'click', () => {
				selected.delete( id );
				renderChips();
				announce( withName( i18n.removed, data.name ) );
				search.focus();
			} );

			li.append( label, field, remove );
			chosen.appendChild( li );
		} );
	};

	// Mark a result row as already chosen. Re-adding is a no-op, so expose it as
	// unavailable and say so in visible text (is-selected is a styling hook only).
	const markChosen = ( li ) => {
		if ( li.classList.contains( 'is-selected' ) ) {
			return;
		}
		li.classList.add( 'is-selected' );
		li.setAttribute( 'aria-disabled', 'true' );
		if ( i18n.chosen ) {
			const added = document.createElement( 'span' );
			added.className =
				'dcc-member-result__tag dcc-member-result__tag--added';
			added.textContent = i18n.chosen;
			li.appendChild( added );
		}
	};

	// A pick keeps the query and the open list so several people can be added
	// from one search. The picked row is updated in place (not re-rendered): the
	// outside-click handler tests event.target against the container, and a row
	// removed during its own click would read as an outside click and close the list.
	// Escape, a click outside, or a new query still close it.
	const addSelection = ( item ) => {
		clearInvalid();
		if ( ! selected.has( item.id ) ) {
			selected.set( item.id, { name: item.name } );
			renderChips();
			announce( withName( i18n.added, item.name ) );
			results.querySelectorAll( '.dcc-member-result' ).forEach( ( el, index ) => {
				if ( current[ index ] && current[ index ].id === item.id ) {
					markChosen( el );
				}
			} );
		}
		showStatus( '' );
		search.focus();
	};

	const roleTag = ( rolesInClass ) => {
		if ( ! Array.isArray( rolesInClass ) || ! rolesInClass.length ) {
			return '';
		}
		if ( rolesInClass.includes( 'instructor' ) ) {
			return i18n.trainer;
		}
		return i18n.student;
	};

	const renderResults = ( items ) => {
		current = items;
		activeIndex = -1;
		results.replaceChildren();

		if ( ! items.length ) {
			closeResults();
			showStatus( i18n.noResults, true );
			announce( i18n.noResults );
			return;
		}
		showStatus( '' );

		items.forEach( ( item, index ) => {
			const li = document.createElement( 'li' );
			li.className = 'dcc-member-result';
			li.id = `dcc-member-result-${ index }`;
			li.setAttribute( 'role', 'option' );
			li.setAttribute( 'aria-selected', 'false' );

			const name = document.createElement( 'span' );
			name.className = 'dcc-member-result__name';
			name.textContent = item.name;

			const email = document.createElement( 'span' );
			email.className = 'dcc-member-result__email';
			email.textContent = item.email;

			li.append( name, email );

			const tag = roleTag( item.roles_in_class );
			if ( tag ) {
				const badge = document.createElement( 'span' );
				badge.className = 'dcc-member-result__tag';
				badge.textContent = tag;
				li.appendChild( badge );
			}

			if ( selected.has( item.id ) ) {
				markChosen( li );
			}

			li.addEventListener( 'click', () => addSelection( item ) );
			results.appendChild( li );
		} );

		results.hidden = false;
		search.setAttribute( 'aria-expanded', 'true' );
	};

	const moveActive = ( direction ) => {
		const items = results.querySelectorAll( '.dcc-member-result' );
		if ( ! items.length ) {
			return;
		}
		activeIndex = ( activeIndex + direction + items.length ) % items.length;
		items.forEach( ( el, index ) => {
			const on = index === activeIndex;
			el.setAttribute( 'aria-selected', on ? 'true' : 'false' );
			el.classList.toggle( 'is-active', on );
			if ( on ) {
				search.setAttribute( 'aria-activedescendant', el.id );
				el.scrollIntoView( { block: 'nearest' } );
			}
		} );
	};

	const runSearch = debounce( async ( term ) => {
		if ( term.length < MIN_TERM ) {
			closeResults();
			showStatus( '' );
			return;
		}
		const ticket = searchGate.next();
		try {
			const res = await fetch(
				`${ restRoot }classes/${ classId }/user-search?term=${ encodeURIComponent( term ) }`,
				{ headers: { 'X-WP-Nonce': nonce }, signal: ticket.signal }
			);
			if ( ! ticket.isLatest() ) {
				return;
			}
			if ( ! res.ok ) {
				const body = await res.json().catch( () => null );
				if ( ! ticket.isLatest() ) {
					return;
				}
				closeResults();
				showError( ( isExpiredRestNonce( body ) && i18n.sessionExpired ) || i18n.searchError );
				return;
			}
			const data = await res.json();
			if ( ! ticket.isLatest() ) {
				return;
			}
			if ( ! Array.isArray( data ) ) {
				closeResults();
				showError( i18n.searchError );
				return;
			}
			renderResults( data );
		} catch ( err ) {
			if ( ! ticket.isLatest() ) {
				return;
			}
			closeResults();
			showError( i18n.searchError );
		}
	}, 250 );

	search.addEventListener( 'input', () => {
		// Whatever is still in flight answers an older term: drop it now, not
		// only when the debounced search for the new term starts.
		searchGate.abort();
		clearInvalid();
		runSearch( search.value.trim() );
	} );

	search.addEventListener( 'keydown', ( event ) => {
		if ( results.hidden ) {
			return;
		}
		if ( event.key === 'ArrowDown' ) {
			event.preventDefault();
			moveActive( 1 );
		} else if ( event.key === 'ArrowUp' ) {
			event.preventDefault();
			moveActive( -1 );
		} else if ( event.key === 'Enter' ) {
			// While the list is open Enter never submits the form: it picks the
			// active option, or does nothing when none is active.
			event.preventDefault();
			if ( activeIndex >= 0 && current[ activeIndex ] ) {
				addSelection( current[ activeIndex ] );
			}
		} else if ( event.key === 'Escape' ) {
			closeResults();
		}
	} );

	document.addEventListener( 'click', ( event ) => {
		if ( ! container.contains( event.target ) ) {
			closeResults();
		}
	} );

	// Block an empty submit when the picker is active and nothing is chosen.
	if ( form ) {
		form.addEventListener( 'submit', ( event ) => {
			if ( selected.size === 0 ) {
				event.preventDefault();
				invalid = true;
				search.setAttribute( 'aria-invalid', 'true' );
				if ( status && status.id ) {
					search.setAttribute( 'aria-describedby', status.id );
				}
				showError( i18n.noSelection );
				search.focus();
			}
		} );
	}
}

const boot = () => {
	document.querySelectorAll( SELECTOR ).forEach( init );
};

if ( document.readyState !== 'loading' ) {
	boot();
} else {
	document.addEventListener( 'DOMContentLoaded', boot );
}
