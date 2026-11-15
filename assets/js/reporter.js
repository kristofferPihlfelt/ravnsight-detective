/**
 * Ravnsight Detective JS error reporter. Same-origin only: reports go to
 * this site's own REST API, never anywhere else. Dedupes per page load.
 */
( function () {
	'use strict';
	if ( ! window.ravndetReporter || ! window.ravndetReporter.endpoint ) {
		return;
	}
	var seen = {};
	var sent = 0;

	// The visitor's own browser extension / in-app browser — never the site.
	function isExtension( s ) {
		s = String( s || '' );
		return s.indexOf( 'chrome-extension://' ) === 0 ||
			s.indexOf( 'moz-extension://' ) === 0 ||
			s.indexOf( 'safari-web-extension://' ) === 0 ||
			s.indexOf( 'safari-extension://' ) === 0;
	}

	function report( message, source, line, col, stack ) {
		// Drop errors coming from a browser extension outright — not our site's code.
		if ( isExtension( source ) || isExtension( stack ) ) {
			return;
		}
		var key = message + '|' + source + '|' + line + '|' + col;
		if ( seen[ key ] || sent >= 5 ) {
			return;
		}
		seen[ key ] = true;
		sent++;
		try {
			var body = JSON.stringify( {
				message: String( message ).slice( 0, 500 ),
				source: String( source || '' ).split( '?' )[ 0 ].slice( 0, 300 ),
				line: line || 0,
				col: col || 0,
				stack: String( stack || '' ).slice( 0, 1000 ),
				page: window.location.pathname,
				_wpnonce: window.ravndetReporter.nonce || ''
			} );
			if ( navigator.sendBeacon ) {
				navigator.sendBeacon( window.ravndetReporter.endpoint, new Blob( [ body ], { type: 'application/json' } ) );
			} else {
				var xhr = new XMLHttpRequest();
				xhr.open( 'POST', window.ravndetReporter.endpoint, true );
				xhr.setRequestHeader( 'Content-Type', 'application/json' );
				xhr.send( body );
			}
		} catch ( e ) { /* the reporter must never cause errors itself */ }
	}

	window.addEventListener( 'error', function ( event ) {
		if ( event && event.message ) {
			var stack = event.error && event.error.stack ? String( event.error.stack ) : '';
			report( event.message, event.filename, event.lineno, event.colno, stack );
		}
	} );
	window.addEventListener( 'unhandledrejection', function ( event ) {
		var reason = '';
		var stack = '';
		if ( event && event.reason ) {
			reason = event.reason.message || String( event.reason );
			stack = event.reason.stack ? String( event.reason.stack ) : '';
		} else {
			reason = 'Unhandled promise rejection';
		}
		// Source is unknown for rejections; the server attributes from the stack/message.
		report( 'Unhandled rejection: ' + reason, '', 0, 0, stack );
	} );
}() );
