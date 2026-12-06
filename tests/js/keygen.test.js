import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * Markup as rendered by includes/Admin/EncryptionKeyHelp.php.
 *
 * @return {string} HTML.
 */
const page = () => `
<table><tbody><tr><th scope="row">Secret encryption</th><td>Warning</td><td>Recommended: define DCZ_ENCRYPTION_KEY.
	<button type="button" id="dcz-keygen-button" data-dcz-keygen="dcz-keygen" aria-controls="dcz-keygen-result" hidden>Generate key</button></td></tr></tbody></table>
<section id="dcz-keygen" class="dcz-keygen" data-dcz-keygen-section aria-labelledby="dcz-keygen-title">
	<h2 id="dcz-keygen-title">Encryption key for wp-config.php</h2>
	<p data-dcz-keygen-nojs>The generator needs JavaScript.</p>
	<div data-dcz-keygen-insecure hidden><p>This page is not loaded over HTTPS.</p></div>
	<div id="dcz-keygen-result" data-dcz-keygen-result hidden>
		<p><label for="dcz-key-line">Line for wp-config.php</label>
		<input type="text" id="dcz-key-line" value="" readonly autocomplete="off">
		<button type="button" id="copy" data-dcz-copy="dcz-key-line" data-dcz-copied="Copied" data-dcz-copy-status="dcz-keygen-status">Copy</button>
		<button type="button" id="again" data-dcz-keygen="dcz-keygen">Generate another key</button></p>
	</div>
	<p role="status" id="dcz-keygen-status" data-dcz-keygen-status data-dcz-generated="A new key was generated."></p>
</section>`;

const LINE = /^define\( 'DCZ_ENCRYPTION_KEY', '([0-9a-f]{64})' \);$/;

const load = async () => {
	document.body.innerHTML = page();
	vi.resetModules();
	await import( '../../assets/js/admin.js' );
};
const field = () => document.getElementById( 'dcz-key-line' );
const generate = ( id = 'dcz-keygen-button' ) => {
	document.getElementById( id ).click();
	return field().value;
};
const keyOf = ( line ) => LINE.exec( line )[ 1 ];

let sent;

beforeEach( () => {
	window.localStorage.clear();
	window.sessionStorage.clear();
	sent = [];
	// jsdom has no clipboard: the copy button falls back to execCommand.
	document.execCommand = vi.fn( () => true );
	const record = ( name ) =>
		vi.fn( ( ...args ) => {
			sent.push( [ name, args ] );
		} );
	vi.stubGlobal( 'fetch', record( 'fetch' ) );
	vi.stubGlobal( 'XMLHttpRequest', record( 'XMLHttpRequest' ) );
	vi.stubGlobal( 'WebSocket', record( 'WebSocket' ) );
	vi.stubGlobal( 'EventSource', record( 'EventSource' ) );
	Object.defineProperty( window.navigator, 'sendBeacon', {
		value: record( 'sendBeacon' ),
		configurable: true,
	} );
} );

afterEach( () => {
	vi.restoreAllMocks();
	vi.unstubAllGlobals();
} );

describe( 'encryption key generator', () => {
	it( 'shows the buttons only with the script and hides the no-script note', async () => {
		await load();
		expect( document.getElementById( 'dcz-keygen-button' ).hidden ).toBe(
			false
		);
		expect(
			document.querySelector( '[data-dcz-keygen-nojs]' ).hidden
		).toBe( true );
		expect(
			document.querySelector( '[data-dcz-keygen-result]' ).hidden
		).toBe( true );
		expect( field().value ).toBe( '' );
	} );

	it( 'makes a wp-config.php line with 32 random bytes as 64 hexadecimal characters', async () => {
		await load();
		const spy = vi.spyOn( window.crypto, 'getRandomValues' );
		const line = generate();
		expect( line ).toMatch( LINE );
		expect( spy ).toHaveBeenCalledTimes( 1 );
		const bytes = spy.mock.calls[ 0 ][ 0 ];
		expect( bytes ).toBeInstanceOf( Uint8Array );
		expect( bytes.length ).toBe( 32 );
		expect( keyOf( line ) ).toHaveLength( 64 );
	} );

	it( 'writes every byte as two lower-case hexadecimal digits, leading zeros kept', async () => {
		await load();
		vi.spyOn( window.crypto, 'getRandomValues' ).mockImplementation(
			( bytes ) => {
				bytes.set( [ 0, 1, 15, 16, 171, 255 ] );
				return bytes;
			}
		);
		expect( keyOf( generate() ) ).toBe( '00010f10abff' + '0'.repeat( 52 ) );
	} );

	it( 'gives a new key each time, spread over all hexadecimal digits', async () => {
		await load();
		const keys = new Set();
		const counts = {};
		for ( let i = 0; i < 500; i++ ) {
			const key = keyOf(
				generate( i % 2 ? 'again' : 'dcz-keygen-button' )
			);
			keys.add( key );
			for ( const digit of key ) {
				counts[ digit ] = ( counts[ digit ] || 0 ) + 1;
			}
		}
		expect( keys.size ).toBe( 500 );
		// 32,000 digits, 2,000 expected for each of the 16; a broken encoding
		// (missing digits, one digit far too common) falls outside 10 %.
		expect( Object.keys( counts ).sort().join( '' ) ).toBe(
			'0123456789abcdef'
		);
		for ( const count of Object.values( counts ) ) {
			expect( count ).toBeGreaterThan( 1800 );
			expect( count ).toBeLessThan( 2200 );
		}
	} );

	it( 'sends and stores nothing', async () => {
		await load();
		const line = generate();
		document.getElementById( 'copy' ).click();
		generate( 'again' );
		window.dispatchEvent( new Event( 'pagehide' ) );
		expect( sent ).toEqual( [] );
		expect( window.localStorage.length ).toBe( 0 );
		expect( window.sessionStorage.length ).toBe( 0 );
		expect( document.cookie ).not.toContain( keyOf( line ) );
	} );

	it( 'puts the focus on the line and announces the new key', async () => {
		vi.useFakeTimers();
		try {
			await load();
			generate();
			expect( document.activeElement ).toBe( field() );
			expect(
				document.querySelector( '[data-dcz-keygen-result]' ).hidden
			).toBe( false );
			vi.advanceTimersByTime( 100 );
			expect(
				document.getElementById( 'dcz-keygen-status' ).textContent
			).toBe( 'A new key was generated.' );
		} finally {
			vi.useRealTimers();
		}
	} );

	it( 'wipes the key when the page is left', async () => {
		await load();
		generate();
		window.dispatchEvent( new Event( 'pagehide' ) );
		expect( field().value ).toBe( '' );
		expect(
			document.querySelector( '[data-dcz-keygen-result]' ).hidden
		).toBe( true );
	} );

	it( 'warns on a page that is not loaded over HTTPS', async () => {
		// jsdom serves the test page from http://localhost.
		await load();
		expect(
			document.querySelector( '[data-dcz-keygen-insecure]' ).hidden
		).toBe( false );
	} );

	it( 'announces a copied line', async () => {
		await load();
		generate();
		document.getElementById( 'copy' ).click();
		await Promise.resolve();
		expect(
			document.getElementById( 'dcz-keygen-status' ).textContent
		).toBe( 'Copied' );
	} );
} );

describe( 'encryption key announcements', () => {
	it( 'keeps "Copied" when the line is copied right after it was made', async () => {
		vi.useFakeTimers();
		try {
			await load();
			generate();
			document.getElementById( 'copy' ).click();
			vi.advanceTimersByTime( 100 );
			expect(
				document.getElementById( 'dcz-keygen-status' ).textContent
			).toBe( 'Copied' );
		} finally {
			vi.useRealTimers();
		}
	} );
} );
