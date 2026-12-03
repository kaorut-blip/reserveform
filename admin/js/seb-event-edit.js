/**
 * Add, remove and move rows in repeatable tables
 * (people categories, schedule rules, date changes, booking form fields).
 *
 * Markup: <tbody data-seb-rows="NAME">, <template id="seb-NAME-template"> with __INDEX__
 * placeholders, <button data-seb-add-row="NAME">, and <button data-seb-remove-row> in each row.
 * Optional: <button data-seb-move-row="up|down"> in each row. Rows are saved in the order shown.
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

			const move = event.target.closest( '[data-seb-move-row]' );
			if ( move ) {
				const row = move.closest( 'tr' );
				if ( 'up' === move.dataset.sebMoveRow && row.previousElementSibling ) {
					row.previousElementSibling.before( row );
				} else if ( 'down' === move.dataset.sebMoveRow && row.nextElementSibling ) {
					row.nextElementSibling.after( row );
				}
				move.focus();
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
