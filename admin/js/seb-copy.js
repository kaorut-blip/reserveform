/**
 * "Copy" buttons for shortcodes on the events list. Copies plain text, so that pasting into the
 * block editor does not turn the shortcode into inline code.
 */
( function () {
	'use strict';

	// The clipboard API needs HTTPS; execCommand also works on http:// development sites.
	function copy( input ) {
		input.focus();
		input.select();
		if ( window.isSecureContext && navigator.clipboard ) {
			return navigator.clipboard.writeText( input.value ).then( () => true, () => document.execCommand( 'copy' ) );
		}

		return Promise.resolve( document.execCommand( 'copy' ) );
	}

	document.addEventListener( 'click', ( event ) => {
		const box = event.target.closest( '.seb-copy' );
		if ( ! box ) {
			return;
		}

		const input = box.querySelector( '.seb-copy-text' );
		if ( event.target === input ) {
			input.select();
			return;
		}
		if ( ! event.target.closest( '.seb-copy-button' ) ) {
			return;
		}

		const result = box.querySelector( '.seb-copy-result' );
		copy( input ).then( ( copied ) => {
			result.textContent = copied ? box.dataset.copied : box.dataset.manual;
		}, () => {
			result.textContent = box.dataset.manual;
		} );
	} );
}() );
