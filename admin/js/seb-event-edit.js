/**
 * Event edit screen: add and remove rows in repeatable tables
 * (people categories, schedule rules, date changes).
 *
 * Markup: <tbody data-seb-rows="NAME">, <template id="seb-NAME-template"> with __INDEX__
 * placeholders, <button data-seb-add-row="NAME">, and <button data-seb-remove-row> in each row.
 *
 * @package Simple_Event_Booking
 */

( function () {
	'use strict';

	function initRows( body ) {
		const name = body.getAttribute( 'data-seb-rows' );
		const template = document.getElementById( 'seb-' + name + '-template' );
		const addButton = document.querySelector( '[data-seb-add-row="' + name + '"]' );

		if ( ! template || ! addButton ) {
			return;
		}

		// New rows get indexes after the existing ones, so field names never collide.
		let nextIndex = body.querySelectorAll( ':scope > tr' ).length;

		addButton.addEventListener( 'click', function () {
			const html = template.innerHTML.replace( /__INDEX__/g, String( nextIndex ) );
			nextIndex += 1;
			body.insertAdjacentHTML( 'beforeend', html );

			const first = body.lastElementChild.querySelector( 'input:not([type="hidden"]), select' );
			if ( first ) {
				first.focus();
			}
		} );

		body.addEventListener( 'click', function ( event ) {
			const button = event.target.closest( '[data-seb-remove-row]' );
			if ( button ) {
				button.closest( 'tr' ).remove();
				addButton.focus();
			}
		} );
	}

	function init() {
		document.querySelectorAll( '[data-seb-rows]' ).forEach( initRows );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
