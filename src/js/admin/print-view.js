/**
 * Standalone admin report print view — the toolbar's Print button.
 *
 * Progressive enhancement: the button ships `hidden` and this module reveals it,
 * so a page without JS never shows a control that does nothing; the toolbar's
 * visible hint (use the browser's Print command) covers that case.
 */
const buttons = document.querySelectorAll( 'button[data-dcc-print]' );

buttons.forEach( ( button ) => {
	button.hidden = false;
	button.addEventListener( 'click', () => {
		window.print();
	} );
} );
