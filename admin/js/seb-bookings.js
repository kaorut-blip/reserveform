/**
 * Bookings list: asks before approving bookings in bulk, because emails are sent at once, and
 * before deleting bookings, which cannot be undone.
 * Booking details: asks before deleting the booking.
 * "Add a booking": shows the sessions of the day as soon as the event or the date is changed, and
 * chooses "Time not in the schedule" when a time is typed in.
 */
( function () {
	'use strict';

	document.querySelectorAll( '[data-seb-auto-submit]' ).forEach( ( form ) => {
		form.querySelectorAll( 'select, input[type="date"]' ).forEach( ( field ) => {
			field.addEventListener( 'change', () => {
				// An unfinished date (typed digit by digit) is empty until it is complete.
				if ( '' !== field.value ) {
					form.submit();
				}
			} );
		} );
	} );

	document.querySelectorAll( '[data-seb-other-time]' ).forEach( ( field ) => {
		const choice = document.getElementById( 'seb-add-other-time-choice' );
		[ 'focus', 'input' ].forEach( ( type ) => {
			field.addEventListener( type, () => {
				if ( choice ) {
					choice.checked = true;
				}
			} );
		} );
	} );

	document.querySelectorAll( '[data-seb-bulk-confirm]' ).forEach( ( form ) => {
		// Questions keyed by the bulk action.
		const texts = JSON.parse( form.dataset.sebBulkConfirm );

		form.addEventListener( 'submit', ( event ) => {
			// The list has a bulk action menu above (action) and below (action2) the table.
			const button = event.submitter;
			const name = button && 'doaction2' === button.id ? 'action2' : 'action';
			const select = form.querySelector( 'select[name="' + name + '"]' );
			if ( ! button || ! [ 'doaction', 'doaction2' ].includes( button.id ) || ! select || ! Object.prototype.hasOwnProperty.call( texts, select.value ) ) {
				return;
			}

			const text = texts[ select.value ];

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

	document.querySelectorAll( 'form[data-seb-confirm]' ).forEach( ( form ) => {
		form.addEventListener( 'submit', ( event ) => {
			if ( ! window.confirm( form.dataset.sebConfirm ) ) {
				event.preventDefault();
			}
		} );
	} );
}() );
