/**
 * Timeline: when the page is opened with #sig-<id> (a deep link from an
 * Investigation evidence line), expand that row and scroll it into view.
 */
( function () {
	function reveal() {
		var hash = window.location.hash || '';
		if ( hash.indexOf( '#sig-' ) !== 0 ) {
			return;
		}
		var row = document.getElementById( hash.slice( 1 ) );
		if ( ! row ) {
			return;
		}
		if ( row.tagName === 'DETAILS' ) {
			row.open = true;
		}
		row.classList.add( 'ravndet-signal-target' );
		row.scrollIntoView( { block: 'start' } );
	}
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', reveal );
	} else {
		reveal();
	}
	window.addEventListener( 'hashchange', reveal );
} )();
