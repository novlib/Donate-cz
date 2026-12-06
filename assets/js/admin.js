/**
 * Donate CZ administration helpers (no dependencies).
 *
 * Copy buttons: <button data-dcz-copy="input-id" data-dcz-copied="Copied">.
 * Confirmation: <button data-dcz-confirm="Question?"> (cancelled when declined).
 *
 * Settings tabs (includes/Admin/Tabs.php): <div data-dcz-tabs> with a
 * hidden [data-dcz-tablist] and role="tabpanel" sections. Without this
 * script every panel stays visible.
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

	var start = function () {
		Array.prototype.forEach.call( document.querySelectorAll( '[data-dcz-tabs]' ), initTabs );
	};
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );
