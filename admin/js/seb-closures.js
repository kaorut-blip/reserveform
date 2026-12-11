/**
 * Closures: asks before removing all upcoming closures of the target.
 */
( function () {
	'use strict';

	document.querySelectorAll( 'form[data-seb-confirm]' ).forEach( ( form ) => {
		form.addEventListener( 'submit', ( event ) => {
			if ( ! window.confirm( form.dataset.sebConfirm ) ) {
				event.preventDefault();
			}
		} );
	} );
}() );
