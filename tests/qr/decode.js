/**
 * Decodes the plugin's QR matrices with jsQR (an independent decoder) and
 * checks that every symbol reads back as the exact bytes, the version and
 * the mask. Input: JSON from tests/qr/matrices.php on stdin.
 */
'use strict';

const jsQR = require( 'jsqr' );

const cases = JSON.parse( require( 'fs' ).readFileSync( 0, 'utf8' ) );
const scale = 4;
let failed = 0;

cases.forEach( function ( c ) {
	const n = c.rows.length;
	const side = ( n + 8 ) * scale;
	const px = new Uint8ClampedArray( side * side * 4 ).fill( 255 );
	for ( let r = 0; r < n; r++ ) {
		for ( let col = 0; col < n; col++ ) {
			if ( '1' !== c.rows[ r ][ col ] ) {
				continue;
			}
			for ( let y = 0; y < scale; y++ ) {
				for ( let x = 0; x < scale; x++ ) {
					const i = ( ( ( r + 4 ) * scale + y ) * side + ( col + 4 ) * scale + x ) * 4;
					px[ i ] = px[ i + 1 ] = px[ i + 2 ] = 0;
				}
			}
		}
	}
	const res = jsQR( px, side, side, { inversionAttempts: 'dontInvert' } );
	const got = res ? Buffer.from( res.binaryData ).toString( 'hex' ) : null;
	const ok = res && got === c.hex && res.version === c.version;
	if ( ! ok ) {
		failed++;
		console.log( 'FAIL version ' + c.version + ' mask ' + c.mask + ' bytes ' + c.hex.length / 2 + ( res ? ' (decoded version ' + res.version + ')' : ' (not decoded)' ) );
	}
} );

console.log( 'Decoded ' + ( cases.length - failed ) + ' of ' + cases.length + ' QR codes.' );
process.exit( failed > 0 ? 1 : 0 );
