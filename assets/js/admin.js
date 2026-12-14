/**
 * Donate CZ administration helpers (no dependencies).
 *
 * Copy buttons: <button data-dcz-copy="input-id" data-dcz-copied="Copied">.
 * Confirmation: <button data-dcz-confirm="Question?"> (cancelled when declined).
 *
 * Settings tabs (includes/Admin/Tabs.php): <div data-dcz-tabs> with a
 * hidden [data-dcz-tablist] and role="tabpanel" sections. Without this
 * script every panel stays visible.
 *
 * E-mail editors (includes/Admin/EmailsPage.php): [data-dcz-email-picker]
 * with a <select data-dcz-email-select> shows one [data-dcz-email] section;
 * [data-dcz-insert] buttons put a tag into a field, [data-dcz-reset]
 * empties an e-mail's subject and text (the default text applies).
 *
 * Receipt PDF template (includes/Admin/ReceiptTemplatePage.php):
 * [data-dcz-insert] with data-dcz-target="@last" inserts into the last
 * focused [data-dcz-placeholder-field]; [data-dcz-media] rows pick an image
 * from the media library (wp.media) into their [data-dcz-media-id] field.
 * Without this script the attachment ID is typed in.
 *
 * Encryption key generator (includes/Admin/EncryptionKeyHelp.php):
 * [data-dcz-keygen-section] with [data-dcz-keygen] buttons. The key is made
 * here with crypto.getRandomValues() (32 bytes, 64 hexadecimal characters),
 * never sent or stored, and wiped when the page is left.
 */
( function () {
	'use strict';

	document.addEventListener( 'click', function ( event ) {
		var ask = event.target instanceof Element ? event.target.closest( '[data-dcz-confirm]' ) : null;
		if ( ask && ! window.confirm( ask.getAttribute( 'data-dcz-confirm' ) || '' ) ) {
			event.preventDefault();
		}
	} );

	document.addEventListener( 'click', function ( event ) {
		var button = event.target instanceof Element ? event.target.closest( '[data-dcz-copy]' ) : null;
		if ( ! button ) {
			return;
		}
		var input = document.getElementById( button.getAttribute( 'data-dcz-copy' ) || '' );
		if ( ! input ) {
			return;
		}
		var done = function () {
			var label = button.textContent;
			button.textContent = button.getAttribute( 'data-dcz-copied' ) || label;
			window.setTimeout( function () {
				button.textContent = label;
			}, 2000 );
			var status = document.getElementById( button.getAttribute( 'data-dcz-copy-status' ) || '' );
			if ( status ) {
				status.textContent = button.getAttribute( 'data-dcz-copied' ) || '';
			}
		};
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( input.value ).then( done );
		} else {
			input.select();
			document.execCommand( 'copy' );
			done();
		}
	} );

	// The open tab survives the redirect after saving (per admin page).
	var STORE = 'dcz-tab:' + ( /[?&]page=([a-z0-9-]+)/.exec( window.location.search ) || [ '', '' ] )[ 1 ];

	function initTabs( root ) {
		var list = root.querySelector( '[data-dcz-tablist]' );
		if ( ! list ) {
			return;
		}
		var tabs = Array.prototype.slice.call( list.querySelectorAll( '[role="tab"]' ) );
		var panels = tabs.map( function ( tab ) {
			return document.getElementById( tab.getAttribute( 'aria-controls' ) || '' );
		} );
		if ( ! tabs.length || panels.indexOf( null ) !== -1 ) {
			return;
		}
		var keyOf = function ( index ) {
			return panels[ index ].id.replace( /^dcz-tab-/, '' );
		};
		var select = function ( index, focus, remember ) {
			tabs.forEach( function ( tab, i ) {
				var on = i === index;
				tab.setAttribute( 'aria-selected', on ? 'true' : 'false' );
				tab.tabIndex = on ? 0 : -1;
				panels[ i ].hidden = ! on;
			} );
			if ( focus ) {
				tabs[ index ].focus();
			}
			if ( remember && window.history.replaceState ) {
				window.history.replaceState( null, '', '#' + keyOf( index ) );
			}
		};
		var indexOfKey = function ( key ) {
			for ( var i = 0; i < panels.length; i++ ) {
				if ( keyOf( i ) === key ) {
					return i;
				}
			}
			return -1;
		};
		var panelIndex = function ( node ) {
			var panel = node instanceof Element ? node.closest( '[role="tabpanel"]' ) : null;
			return panels.indexOf( panel );
		};

		list.hidden = false;
		root.classList.add( 'dcz-intabs--ready' );

		// The tab from the address, else the one open before saving, else the first.
		var start = indexOfKey( window.location.hash.replace( /^#/, '' ) );
		var stored = null;
		try {
			stored = window.sessionStorage.getItem( STORE );
			window.sessionStorage.removeItem( STORE );
		} catch ( e ) {}
		if ( start < 0 && stored ) {
			start = indexOfKey( stored );
		}
		select( start < 0 ? 0 : start, false, false );

		list.addEventListener( 'click', function ( event ) {
			var tab = event.target instanceof Element ? event.target.closest( '[role="tab"]' ) : null;
			if ( tab && tabs.indexOf( tab ) !== -1 ) {
				select( tabs.indexOf( tab ), false, true );
			}
		} );
		list.addEventListener( 'keydown', function ( event ) {
			var current = tabs.indexOf( document.activeElement );
			var next = { ArrowRight: current + 1, ArrowLeft: current - 1, Home: 0, End: tabs.length - 1 }[ event.key ];
			if ( current < 0 || next === undefined ) {
				return;
			}
			event.preventDefault();
			select( ( next + tabs.length ) % tabs.length, true, true );
		} );

		// Unsaved changes: a dot on the tab and the note in the save bar.
		var form = root.closest( 'form' );
		var note = form ? form.querySelector( '[data-dcz-savebar-text]' ) : null;
		var label = root.getAttribute( 'data-dcz-unsaved' ) || '';
		var changed = function ( event ) {
			var index = panelIndex( event.target );
			// Fields of another form (e.g. the Stripe key) are not saved by this one.
			if ( form && event.target.form && event.target.form !== form ) {
				return;
			}
			if ( index < 0 || tabs[ index ].classList.contains( 'dcz-intabs__tab--dirty' ) ) {
				return;
			}
			tabs[ index ].classList.add( 'dcz-intabs__tab--dirty' );
			var hint = document.createElement( 'span' );
			hint.className = 'dcz-visually-hidden';
			hint.textContent = ' (' + label + ')';
			tabs[ index ].appendChild( hint );
			if ( note ) {
				note.hidden = false;
			}
		};
		root.addEventListener( 'input', changed );
		root.addEventListener( 'change', changed );

		// A field the browser refuses opens its tab.
		root.addEventListener(
			'invalid',
			function ( event ) {
				var index = panelIndex( event.target );
				if ( index >= 0 && panels[ index ].hidden ) {
					select( index, false, true );
				}
			},
			true
		);

		if ( form ) {
			form.addEventListener( 'submit', function () {
				var open = tabs.map( function ( tab ) {
					return tab.getAttribute( 'aria-selected' );
				} ).indexOf( 'true' );
				try {
					window.sessionStorage.setItem( STORE, keyOf( open < 0 ? 0 : open ) );
				} catch ( e ) {}
			} );
		}
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target instanceof Element ? event.target.closest( '[data-dcz-insert]' ) : null;
		var target = button ? button.getAttribute( 'data-dcz-target' ) || '' : '';
		var field = '@last' === target ? lastPlaceholderField : button ? document.getElementById( target ) : null;
		if ( ! field ) {
			return;
		}
		var text = button.getAttribute( 'data-dcz-insert' ) || '';
		var from = field.selectionStart === null ? field.value.length : field.selectionStart;
		var to = field.selectionEnd === null ? from : field.selectionEnd;
		field.value = field.value.slice( 0, from ) + text + field.value.slice( to );
		field.focus();
		field.setSelectionRange( from + text.length, from + text.length );
		field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	} );

	var lastPlaceholderField = null;
	document.addEventListener( 'focusin', function ( event ) {
		if ( event.target instanceof Element && event.target.hasAttribute( 'data-dcz-placeholder-field' ) ) {
			lastPlaceholderField = event.target;
		}
	} );

	function initMedia( row ) {
		var input = row.querySelector( '[data-dcz-media-id]' );
		var choose = row.querySelector( '[data-dcz-media-choose]' );
		var remove = row.querySelector( '[data-dcz-media-remove]' );
		var thumb = row.querySelector( '[data-dcz-media-thumb]' );
		if ( ! input || ! choose || ! remove || ! thumb || ! window.wp || ! window.wp.media ) {
			return;
		}
		var frame = null;
		var sync = function () {
			remove.hidden = '0' === input.value || '' === input.value;
		};
		choose.hidden = false;
		sync();
		choose.addEventListener( 'click', function () {
			if ( ! frame ) {
				frame = window.wp.media( {
					title: choose.getAttribute( 'data-dcz-media-title' ) || '',
					library: { type: [ 'image/jpeg', 'image/png' ] },
					multiple: false,
				} );
				frame.on( 'select', function () {
					var picked = frame.state().get( 'selection' ).first().toJSON();
					var url = picked.sizes && picked.sizes.thumbnail ? picked.sizes.thumbnail.url : picked.url;
					input.value = String( picked.id );
					thumb.textContent = '';
					if ( url ) {
						var img = document.createElement( 'img' );
						img.src = url;
						img.alt = '';
						img.className = 'dcz-media__preview';
						thumb.appendChild( img );
					}
					sync();
				} );
			}
			frame.open();
		} );
		remove.addEventListener( 'click', function () {
			input.value = '0';
			thumb.textContent = '';
			sync();
		} );
		input.addEventListener( 'input', sync );
	}

	function initEmailPicker( root ) {
		var select = root.querySelector( '[data-dcz-email-select]' );
		var sections = Array.prototype.slice.call( root.querySelectorAll( '[data-dcz-email]' ) );
		if ( ! select || ! sections.length ) {
			return;
		}
		var key = STORE + ':' + select.id;
		var show = function ( id ) {
			sections.forEach( function ( section ) {
				section.hidden = section.getAttribute( 'data-dcz-email' ) !== id;
			} );
		};
		var stored = null;
		try {
			stored = window.sessionStorage.getItem( key );
			window.sessionStorage.removeItem( key );
		} catch ( e ) {}
		if ( stored && root.querySelector( '[data-dcz-email="' + stored + '"]' ) ) {
			select.value = stored;
		}
		show( select.value );
		select.addEventListener( 'change', function () {
			show( select.value );
		} );
		Array.prototype.forEach.call( root.querySelectorAll( '[data-dcz-reset]' ), function ( button ) {
			button.hidden = false;
			button.addEventListener( 'click', function () {
				var section = button.closest( '[data-dcz-email]' );
				Array.prototype.forEach.call( section.querySelectorAll( 'input[type="text"], textarea' ), function ( field ) {
					field.value = '';
					field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
				} );
			} );
		} );
		// A field the browser refuses opens its e-mail.
		root.addEventListener(
			'invalid',
			function ( event ) {
				var section = event.target instanceof Element ? event.target.closest( '[data-dcz-email]' ) : null;
				if ( section && section.hidden ) {
					select.value = section.getAttribute( 'data-dcz-email' ) || '';
					show( select.value );
				}
			},
			true
		);
		var form = root.closest( 'form' );
		if ( form ) {
			form.addEventListener( 'submit', function () {
				try {
					window.sessionStorage.setItem( key, select.value );
				} catch ( e ) {}
			} );
		}
	}

	// Bytes of a new DCZ_ENCRYPTION_KEY (written as 64 hexadecimal characters).
	var KEY_BYTES = 32;

	function newKeyLine() {
		var bytes = new Uint8Array( KEY_BYTES );
		window.crypto.getRandomValues( bytes );
		var hex = '';
		for ( var i = 0; i < bytes.length; i++ ) {
			hex += ( bytes[ i ] < 16 ? '0' : '' ) + bytes[ i ].toString( 16 );
		}
		return "define( 'DCZ_ENCRYPTION_KEY', '" + hex + "' );";
	}

	function initKeyGenerator( section ) {
		var result = section.querySelector( '[data-dcz-keygen-result]' );
		var field = result ? result.querySelector( 'input' ) : null;
		var status = section.querySelector( '[data-dcz-keygen-status]' );
		if ( ! field || ! status || ! window.crypto || ! window.crypto.getRandomValues ) {
			return;
		}
		var buttons = document.querySelectorAll( '[data-dcz-keygen="' + section.id + '"]' );
		Array.prototype.forEach.call( buttons, function ( button ) {
			button.hidden = false;
			button.addEventListener( 'click', function () {
				field.value = newKeyLine();
				result.hidden = false;
				// Cleared first, so the same message is announced again.
				status.textContent = '';
				window.setTimeout( function () {
					// Unless a quick "Copy" has announced something since.
					if ( '' === status.textContent ) {
						status.textContent = status.getAttribute( 'data-dcz-generated' ) || '';
					}
				}, 50 );
				field.focus();
				field.select();
			} );
		} );
		Array.prototype.forEach.call( section.querySelectorAll( '[data-dcz-keygen-nojs]' ), function ( el ) {
			el.hidden = true;
		} );
		var insecure = section.querySelector( '[data-dcz-keygen-insecure]' );
		if ( insecure && 'https:' !== window.location.protocol ) {
			insecure.hidden = false;
		}
		// Not kept for the back button (back/forward cache) or another visit.
		window.addEventListener( 'pagehide', function () {
			field.value = '';
			result.hidden = true;
			status.textContent = '';
		} );
	}

	var start = function () {
		Array.prototype.forEach.call( document.querySelectorAll( '[data-dcz-tabs]' ), initTabs );
		Array.prototype.forEach.call( document.querySelectorAll( '[data-dcz-email-picker]' ), initEmailPicker );
		Array.prototype.forEach.call( document.querySelectorAll( '[data-dcz-keygen-section]' ), initKeyGenerator );
		Array.prototype.forEach.call( document.querySelectorAll( '[data-dcz-media]' ), initMedia );
	};
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );
