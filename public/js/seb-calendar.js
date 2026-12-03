/**
 * Booking calendar: loads one month at a time from the REST API and draws it.
 */
( function () {
	'use strict';

	const MARKS = { available: '○', few: '△', full: '×', closed: '－', deadline: '－' };

	function create( tag, className, text ) {
		const element = document.createElement( tag );
		if ( className ) {
			element.className = className;
		}
		if ( text !== undefined ) {
			element.textContent = text;
		}
		return element;
	}

	function setup( root ) {
		const config = JSON.parse( root.dataset.sebCalendar );
		const prev = root.querySelector( '[data-seb-prev]' );
		const next = root.querySelector( '[data-seb-next]' );
		const monthLabel = root.querySelector( '[data-seb-month]' );
		const eventList = root.querySelector( '[data-seb-events]' );
		const dayList = root.querySelector( '[data-seb-days]' );
		const message = root.querySelector( '[data-seb-message]' );
		let current = null;
		let requests = 0;

		function showMessage( text ) {
			message.textContent = text;
			message.hidden = text === '';
		}

		function formUrl( session, date ) {
			const url = new URL( config.form, window.location.href );
			url.searchParams.set( 'seb_event', session.event );
			url.searchParams.set( 'seb_date', date );
			url.searchParams.set( 'seb_time', session.time );
			url.hash = 'seb-booking';
			return url.href;
		}

		function drawSession( session, day, events ) {
			const event = events.get( session.event );
			const open = session.status === 'available' || session.status === 'few';
			const item = create( open ? 'a' : 'span', 'seb-session is-' + session.status );

			if ( open ) {
				item.href = formUrl( session, day.date );
			}
			item.title = event.title + ' ' + config.text[ session.status ];
			item.style.setProperty( '--seb-event-color', event.color );

			const mark = create( 'span', 'seb-session-mark', MARKS[ session.status ] );
			mark.setAttribute( 'aria-hidden', 'true' );
			item.append(
				create( 'span', 'seb-session-time', session.time ),
				' ',
				mark,
				' ',
				create( 'span', 'seb-session-event', event.title ),
				' ',
				create( 'span', 'seb-session-status', config.text[ session.status ] )
			);
			return item;
		}

		function drawDay( day, index, data, events ) {
			const item = create( 'li', 'seb-day seb-weekday-' + day.weekday );
			item.classList.toggle( 'is-holiday', day.holiday !== '' );
			item.classList.toggle( 'is-today', day.date === data.today );
			item.classList.toggle( 'is-empty', day.sessions.length === 0 );
			if ( index === 0 ) {
				item.style.setProperty( '--seb-first-column', data.offset + 1 );
			}

			const date = create( 'time', 'seb-day-date' );
			date.dateTime = day.date;
			const number = create( 'span', 'seb-day-number', day.day );
			number.setAttribute( 'aria-hidden', 'true' );
			date.append( number, create( 'span', 'seb-day-label', day.label ) );
			item.append( date );

			if ( day.holiday ) {
				item.append( create( 'span', 'seb-day-holiday', day.holiday ) );
			}
			day.sessions.forEach( ( session ) => item.append( drawSession( session, day, events ) ) );
			return item;
		}

		function draw( data ) {
			const events = new Map( data.events.map( ( event ) => [ event.id, event ] ) );

			current = data.month;
			monthLabel.textContent = data.label;
			prev.disabled = ! data.prev;
			next.disabled = ! data.next;
			prev.dataset.month = data.prev || '';
			next.dataset.month = data.next || '';

			eventList.replaceChildren( ...data.events.map( ( event ) => {
				const item = create( 'li', '', event.title );
				item.style.setProperty( '--seb-event-color', event.color );
				return item;
			} ) );
			dayList.replaceChildren( ...data.days.map( ( day, index ) => drawDay( day, index, data, events ) ) );
			showMessage( data.days.some( ( day ) => day.sessions.length ) ? '' : config.text.none );
		}

		async function load( month ) {
			const request = ++requests;
			const url = new URL( config.api, window.location.href );
			url.searchParams.set( 'events', config.events.join( ',' ) );
			if ( month ) {
				url.searchParams.set( 'month', month );
			}

			root.setAttribute( 'aria-busy', 'true' );
			try {
				const response = await fetch( url, { cache: 'no-store' } );
				if ( ! response.ok ) {
					throw new Error( 'HTTP ' + response.status );
				}
				const data = await response.json();
				// Ignore an answer that arrives after a newer request.
				if ( request === requests ) {
					draw( data );
				}
			} catch ( error ) {
				if ( request === requests ) {
					showMessage( config.text.error );
				}
			}
			if ( request === requests ) {
				root.setAttribute( 'aria-busy', 'false' );
			}
		}

		[ prev, next ].forEach( ( button ) => {
			button.addEventListener( 'click', () => load( button.dataset.month ) );
		} );

		// Coming back with the browser's Back button: refresh the seats.
		window.addEventListener( 'pageshow', ( event ) => {
			if ( event.persisted ) {
				load( current );
			}
		} );

		load( null );
	}

	function start() {
		document.querySelectorAll( '[data-seb-calendar]' ).forEach( setup );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );
