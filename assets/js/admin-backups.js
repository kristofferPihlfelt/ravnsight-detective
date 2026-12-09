/* Ravnsight Detective — backups/restore progress polling. Enqueued on the
 * backups screen; data (nonce, ajax URL, strings) comes from wp_localize_script
 * as window.ravndetBackups. */
( function () {
	var d = window.ravndetBackups || {};
	var nonce = d.nonce;
	var ajax = d.ajax;
	var polling = false;

	function post( action, extra ) {
		var body = new URLSearchParams( Object.assign( { action: action, nonce: nonce }, extra || {} ) );
		return fetch( ajax, { method: 'POST', body: body, credentials: 'same-origin' } ).then( function ( r ) { return r.json(); } );
	}

	function activeBackup( data ) {
		return ( data.backups || [] ).find( function ( b ) { return b.status === 'in_progress'; } );
	}

	function render( data ) {
		var bk = activeBackup( data );
		var rs = data.restore && data.restore.status === 'in_progress' ? data.restore : null;
		var prog = document.getElementById( 'ravndet-bk-progress' );
		if ( bk ) {
			var pct = Math.min( 99, Math.round( 100 * ( bk.chunks_completed || 0 ) / Math.max( 1, bk.chunks_total || 1 ) ) );
			prog.style.display = 'block';
			document.getElementById( 'ravndet-bk-bar' ).style.width = pct + '%';
			document.getElementById( 'ravndet-bk-label' ).textContent = d.backingUp + ' ' + pct + '%';
		} else if ( rs ) {
			var phase = ( d.phases || {} )[ rs.phase ] || '';
			var rpct = Math.max( 1, Math.min( 99, parseInt( rs.progress, 10 ) || 1 ) );
			prog.style.display = 'block';
			document.getElementById( 'ravndet-bk-bar' ).style.width = rpct + '%';
			document.getElementById( 'ravndet-bk-label' ).textContent = ( rs.is_rollback ? d.rollingBack : d.restoring ) + ' ' + rpct + '%' + ( phase ? ' (' + phase + ')' : '' );
		}
		if ( ! bk && ! rs && polling ) { location.reload(); }
	}

	// The polling stopped without a result. During a restore that is nearly always
	// the login: it was newer than the backup, or the password is another one there.
	// It used to stop without a word, on a bar that stood still.
	function stopped( restoring ) {
		polling = false;
		document.getElementById( 'ravndet-bk-bar' ).style.width = '0';
		document.getElementById( 'ravndet-bk-label' ).textContent = restoring ? d.lostSession : d.error;
	}

	function show() {
		var prog = document.getElementById( 'ravndet-bk-progress' );
		prog.style.display = 'block';
		if ( prog.scrollIntoView ) { prog.scrollIntoView( { block: 'center' } ); }
	}

	function loop( restoring ) {
		post( 'ravndet_backup_tick' ).then( function ( res ) {
			if ( ! res || ! res.success ) { stopped( restoring ); return; }
			render( res.data );
			if ( activeBackup( res.data ) || ( res.data.restore && res.data.restore.status === 'in_progress' ) ) {
				setTimeout( function () { loop( restoring ); }, 1200 );
			} else { polling = false; location.reload(); }
		} ).catch( function () { stopped( restoring ); } );
	}

	function start( type ) {
		polling = true;
		show();
		post( 'ravndet_backup_start', { type: type } ).then( function ( res ) {
			if ( ! res.success ) { alert( res.data && res.data.message || d.error ); polling = false; return; }
			render( res.data ); loop( false );
		} ).catch( function () { stopped( false ); } );
	}

	var f = document.getElementById( 'ravndet-bk-full' );
	var db = document.getElementById( 'ravndet-bk-db' );
	if ( f ) { f.addEventListener( 'click', function () { start( 'full' ); } ); }
	if ( db ) { db.addEventListener( 'click', function () { start( 'database' ); } ); }
	document.querySelectorAll( '.ravndet-restore' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			if ( ! confirm( d.restoreConfirm ) ) { return; }
			polling = true;
			show();
			document.getElementById( 'ravndet-bk-label' ).textContent = d.restoring;
			post( 'ravndet_restore_start', { backup_id: btn.getAttribute( 'data-id' ) } ).then( function ( res ) {
				if ( ! res.success ) { alert( res.data && res.data.message || d.error ); polling = false; return; }
				render( res.data ); loop( true );
			} ).catch( function () { stopped( true ); } );
		} );
	} );
} )();
