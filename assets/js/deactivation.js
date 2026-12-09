/* A voluntary question when Ravnsight Detective (free) is switched off on the
 * Plugins screen. "Skip" goes straight to WordPress' own deactivate link and
 * sends nothing. "Send" posts the answer to this site's admin-ajax, which passes
 * it on, and then goes to the same link whether or not that worked. */
( function () {
	'use strict';
	var cfg = window.ravndetDeactivation;
	if ( ! cfg || ! document.querySelector ) {
		return;
	}
	var row = document.querySelector( 'tr[data-plugin="' + cfg.plugin + '"]' );
	var link = row ? row.querySelector( '.deactivate a' ) : null;
	if ( ! link ) {
		return;
	}

	function el( tag, style, text ) {
		var node = document.createElement( tag );
		if ( style ) {
			node.setAttribute( 'style', style );
		}
		if ( text ) {
			node.textContent = text;
		}
		return node;
	}

	function go() {
		window.location.href = link.href;
	}

	function open() {
		var overlay = el( 'div', 'position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:100000;display:flex;align-items:center;justify-content:center;padding:16px' );
		var box = el( 'div', 'background:#fff;border-radius:6px;max-width:520px;width:100%;padding:22px 24px;box-shadow:0 8px 30px rgba(0,0,0,.25)' );
		box.setAttribute( 'role', 'dialog' );
		box.setAttribute( 'aria-modal', 'true' );
		box.setAttribute( 'aria-label', cfg.text.title );
		box.appendChild( el( 'h2', 'margin:0 0 8px;font-size:17px;line-height:1.35', cfg.text.title ) );
		box.appendChild( el( 'p', 'margin:0 0 14px;color:#50575e;font-size:13px;line-height:1.5', cfg.text.intro ) );

		var first = null;
		Object.keys( cfg.reasons ).forEach( function ( key ) {
			var label = el( 'label', 'display:block;margin:0 0 8px;font-size:14px' );
			var radio = el( 'input', 'margin-right:8px' );
			radio.type = 'radio';
			radio.name = 'ravndet_reason';
			radio.value = key;
			first = first || radio;
			label.appendChild( radio );
			label.appendChild( document.createTextNode( cfg.reasons[ key ] ) );
			box.appendChild( label );
		} );

		var note = el( 'textarea', 'display:block;width:100%;margin:10px 0 16px;min-height:70px' );
		note.maxLength = 500;
		note.placeholder = cfg.text.placeholder;
		note.setAttribute( 'aria-label', cfg.text.placeholder );
		box.appendChild( note );

		var actions = el( 'div', 'display:flex;flex-wrap:wrap;gap:8px;align-items:center' );
		var send = el( 'button', '', cfg.text.send );
		send.type = 'button';
		send.className = 'button button-primary';
		var skip = el( 'button', '', cfg.text.skip );
		skip.type = 'button';
		skip.className = 'button';
		var cancel = el( 'button', 'margin-left:auto', cfg.text.cancel );
		cancel.type = 'button';
		cancel.className = 'button-link';
		actions.appendChild( send );
		actions.appendChild( skip );
		actions.appendChild( cancel );
		box.appendChild( actions );
		overlay.appendChild( box );
		document.body.appendChild( overlay );
		if ( first ) {
			first.focus();
		}

		function close() {
			document.removeEventListener( 'keydown', onKey );
			overlay.parentNode.removeChild( overlay );
			link.focus();
		}
		function onKey( e ) {
			if ( 'Escape' === e.key ) {
				close();
			}
		}
		document.addEventListener( 'keydown', onKey );
		cancel.addEventListener( 'click', close );
		skip.addEventListener( 'click', go ); // nothing is sent.
		send.addEventListener( 'click', function () {
			var chosen = box.querySelector( 'input[name="ravndet_reason"]:checked' );
			if ( ! chosen ) {
				go(); // no answer chosen: nothing to send.
				return;
			}
			send.disabled = true;
			skip.disabled = true;
			var done = false;
			function finish() {
				if ( ! done ) {
					done = true;
					go();
				}
			}
			window.setTimeout( finish, cfg.timeout ); // deactivate even if the request hangs.
			try {
				var body = new URLSearchParams();
				body.append( 'action', cfg.action );
				body.append( 'nonce', cfg.nonce );
				body.append( 'reason', chosen.value );
				body.append( 'note', note.value || '' );
				window.fetch( cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body } ).then( finish, finish );
			} catch ( e ) {
				finish();
			}
		} );
	}

	link.addEventListener( 'click', function ( e ) {
		e.preventDefault();
		open();
	} );
}() );
