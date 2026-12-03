/**
 * Booking form: input → confirmation → done. Every check is made by the server.
 */
( function () {
	'use strict';

	function setup( root ) {
		const config = JSON.parse( root.dataset.sebBooking );
		const form = root.querySelector( 'form' );
		const message = root.querySelector( '[data-seb-message]' );
		const buttons = root.querySelectorAll( 'button' );
		const turnstile = root.querySelector( '[data-seb-turnstile]' );

		// A Turnstile token can be used once, so a new check is needed after each send.
		function resetTurnstile() {
			if ( turnstile && window.turnstile ) {
				window.turnstile.reset( turnstile );
			}
		}

		function showStep( name ) {
			root.querySelectorAll( '[data-seb-step]' ).forEach( ( step ) => {
				step.hidden = step.dataset.sebStep !== name;
			} );
			const heading = root.querySelector( '[data-seb-step="' + name + '"] h3' );
			if ( heading ) {
				heading.focus();
			}
		}

		function showMessage( text, link ) {
			message.textContent = text;
			message.hidden = text === '';
			if ( link ) {
				const anchor = document.createElement( 'a' );
				anchor.href = link;
				anchor.textContent = config.text.inquiry;
				message.append( ' ', anchor );
			}
		}

		function showErrors( errors ) {
			let first = null;
			root.querySelectorAll( '[data-seb-error]' ).forEach( ( element ) => {
				const text = errors[ element.dataset.sebError ] || '';
				const inputs = element.parentElement.querySelectorAll( 'input, select, textarea' );
				element.textContent = text;
				element.hidden = text === '';
				inputs.forEach( ( input ) => input.setAttribute( 'aria-invalid', String( text !== '' ) ) );
				if ( text && ! first ) {
					first = inputs[ 0 ];
				}
			} );
			if ( first ) {
				first.focus();
			}
		}

		function collect( check ) {
			const data = {
				event: config.event,
				date: config.date,
				time: config.time,
				check,
				website: form.querySelector( '[data-seb-website]' ).value,
				turnstile: turnstile ? ( turnstile.querySelector( '[name="cf-turnstile-response"]' ) || { value: '' } ).value : '',
				quantities: {},
				fields: {},
			};
			form.querySelectorAll( '[data-seb-quantity]' ).forEach( ( input ) => {
				data.quantities[ input.dataset.sebQuantity ] = input.value;
			} );
			form.querySelectorAll( '[data-seb-field]' ).forEach( ( input ) => {
				data.fields[ input.dataset.sebField ] = input.type === 'checkbox' && ! input.checked ? '' : input.value;
			} );
			return data;
		}

		function showFailure( error ) {
			const known = String( error.code ).startsWith( 'seb_' );
			const data = ( known && error.data ) || {};

			if ( known ) {
				showMessage( error.message, data.inquiry );
			} else {
				const expired = [ 'rest_cookie_invalid_nonce', 'rest_forbidden' ].includes( error.code );
				showMessage( config.text[ expired ? 'expired' : 'error' ] );
			}
			if ( data.fields ) {
				showStep( 'input' );
				showErrors( data.fields );
			} else {
				message.scrollIntoView( { block: 'center' } );
			}
		}

		// Sends the form. Returns the answer, or null after showing what went wrong.
		async function post( check ) {
			let body = {};
			let ok = false;

			buttons.forEach( ( button ) => {
				button.disabled = true;
			} );
			showMessage( '' );
			showErrors( {} );
			try {
				const response = await fetch( config.api, {
					method: 'POST',
					headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce },
					body: JSON.stringify( collect( check ) ),
				} );
				body = await response.json();
				ok = response.ok;
			} catch ( exception ) {
				ok = false;
			}
			buttons.forEach( ( button ) => {
				button.disabled = false;
			} );

			if ( ! ok ) {
				showFailure( body );
				return null;
			}
			return body;
		}

		form.addEventListener( 'submit', async ( event ) => {
			event.preventDefault();
			const result = await post( true );
			if ( ! result ) {
				return;
			}
			const rows = result.summary.flatMap( ( row ) => {
				const label = document.createElement( 'dt' );
				const value = document.createElement( 'dd' );
				label.textContent = row.label;
				value.textContent = row.value;
				return [ label, value ];
			} );
			root.querySelector( '[data-seb-summary]' ).replaceChildren( ...rows );
			showStep( 'confirm' );
		} );

		root.querySelector( '[data-seb-back]' ).addEventListener( 'click', () => {
			showMessage( '' );
			showStep( 'input' );
			form.querySelector( 'input' ).focus();
		} );

		root.querySelector( '[data-seb-send]' ).addEventListener( 'click', async () => {
			const result = await post( false );
			resetTurnstile();
			if ( result ) {
				root.querySelector( '[data-seb-number]' ).textContent = result.number;
				form.reset();
				showStep( 'done' );
			}
		} );
	}

	function start() {
		document.querySelectorAll( '[data-seb-booking]' ).forEach( setup );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );
