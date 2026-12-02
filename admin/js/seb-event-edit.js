/**
 * Event edit screen: add and remove people category rows.
 *
 * @package Simple_Event_Booking
 */

( function () {
	'use strict';

	function init() {
		const body = document.querySelector( '[data-seb-categories]' );
		const template = document.getElementById( 'seb-category-template' );
		const addButton = document.querySelector( '[data-seb-add-category]' );

		if ( ! body || ! template || ! addButton ) {
			return;
		}

		// New rows get indexes after the existing ones, so names never collide.
		let nextIndex = body.querySelectorAll( 'tr' ).length;

		addButton.addEventListener( 'click', function () {
			const html = template.innerHTML.replace( /__INDEX__/g, String( nextIndex ) );
			nextIndex += 1;
			body.insertAdjacentHTML( 'beforeend', html );

			const label = body.lastElementChild.querySelector( 'input[type="text"]' );
			if ( label ) {
				label.focus();
			}
		} );

		body.addEventListener( 'click', function ( event ) {
			const button = event.target.closest( '[data-seb-remove-category]' );
			if ( button ) {
				button.closest( 'tr' ).remove();
				addButton.focus();
			}
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
