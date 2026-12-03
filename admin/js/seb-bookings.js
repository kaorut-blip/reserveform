/**
 * Bookings list: asks before approving bookings in bulk, because emails are sent at once.
 */
( function () {
	'use strict';

	document.querySelectorAll( '[data-seb-bulk-confirm]' ).forEach( ( form ) => {
		const text = JSON.parse( form.dataset.sebBulkConfirm );

		form.addEventListener( 'submit', ( event ) => {
			// The list has a bulk action menu above (action) and below (action2) the table.
			const button = event.submitter;
			const name = button && 'doaction2' === button.id ? 'action2' : 'action';
			const select = form.querySelector( 'select[name="' + name + '"]' );
			if ( ! button || ! [ 'doaction', 'doaction2' ].includes( button.id ) || ! select || select.value !== text.action ) {
				return;
			}

			const count = form.querySelectorAll( 'input[name="booking[]"]:checked' ).length;
			if ( 0 === count ) {
				event.preventDefault();
				window.alert( text.none );
				return;
			}

			const question = ( 1 === count ? text.one : text.many ).replace( '%d', String( count ) );
			if ( ! window.confirm( question ) ) {
				event.preventDefault();
			}
		} );
	} );
}() );
