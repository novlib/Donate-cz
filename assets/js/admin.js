/**
 * Donate CZ administration helpers (no dependencies).
 *
 * Copy buttons: <button data-dcz-copy="input-id" data-dcz-copied="Copied">.
 */
( function () {
	'use strict';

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
}() );
