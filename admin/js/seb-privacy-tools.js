/**
 * Tools > Export Personal Data: shows why an export of this plugin stopped.
 *
 * WordPress expects the reason as text, but an error returned by an exporter arrives as a list of
 * codes and messages and would be shown as "[object Object]". Only responses with the error code of
 * this plugin are changed. WordPress sends these requests with jQuery, so they are changed there.
 */
( function ( $, error ) {
	'use strict';

	if ( ! $ || ! error ) {
		return;
	}

	function withReadableReason( body ) {
		let response;
		try {
			response = JSON.parse( body );
		} catch ( e ) {
			return body;
		}

		const isOurs = response && false === response.success && Array.isArray( response.data ) &&
			response.data.some( ( item ) => item && error.code === item.code );

		return isOurs ? JSON.stringify( { success: false, data: error.message } ) : body;
	}

	$.ajaxPrefilter( ( options ) => {
		const params = 'string' === typeof options.data ? new URLSearchParams( options.data ) : null;
		if ( ! params || 'wp-privacy-export-personal-data' !== params.get( 'action' ) ) {
			return;
		}

		const previous = options.dataFilter;
		options.dataFilter = ( body, type ) => withReadableReason( previous ? previous( body, type ) : body );
	} );
}( window.jQuery, window.sebPrivacyExportError ) );
