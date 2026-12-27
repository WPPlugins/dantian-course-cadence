/**
 * Settings → Emails: "Insert example" puts the example template into the editor as markup (M8).
 *
 * The example is HTML and the editor opens on Visual, where pasted HTML becomes visible tags. The
 * button inserts it at the cursor, through TinyMCE in Visual and into the textarea in Code, so the rest
 * of the template is kept. The button is hidden until this module runs.
 */
( function () {
	'use strict';

	const button = document.getElementById( 'dcc-insert-email-example' );
	const example = document.getElementById( 'dcc-email-example' );
	const field = document.getElementById( 'dhcc_email_template' );
	if ( ! button || ! example || ! field ) {
		return;
	}

	button.hidden = false;
	button.addEventListener( 'click', () => {
		const html = example.textContent;
		const visual = window.tinymce?.get( field.id );
		if ( visual && ! visual.isHidden() ) {
			visual.focus();
			visual.undoManager.transact( () => visual.insertContent( html ) );
			return;
		}
		field.focus();
		field.setRangeText( html, field.selectionStart, field.selectionEnd, 'end' );
		field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	} );
}() );
