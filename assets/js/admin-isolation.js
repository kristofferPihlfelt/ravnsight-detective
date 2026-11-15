/* Ravnsight Detective — isolation screen. While a session is active, refresh the
 * page periodically so its live verdict/log update. Flag comes from
 * wp_localize_script as window.ravndetIsolation.reload. */
( function () {
	if ( window.ravndetIsolation && window.ravndetIsolation.reload ) {
		setTimeout( function () { window.location.reload(); }, 10000 );
	}
} )();
