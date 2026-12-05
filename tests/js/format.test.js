import { describe, expect, it } from 'vitest';
import { crowns, signedPercent } from '../../src/admin/format';
import { safeUrl } from '../../src/admin/url';

const SPACES = new RegExp(
	'[' + String.fromCharCode( 0xa0, 0x202f ) + ']',
	'g'
);
const plain = ( text ) => text.replace( SPACES, ' ' );

describe( 'format', () => {
	it( 'formats whole crowns from haléře in Czech', () => {
		expect( plain( crowns( 123456700, 'cs-CZ' ) ) ).toBe( '1 234 567 Kč' );
		expect( plain( crowns( 0, 'cs-CZ' ) ) ).toBe( '0 Kč' );
	} );

	it( 'formats a signed change', () => {
		expect( plain( signedPercent( 12.5, 'cs-CZ' ) ) ).toBe( '+12,5 %' );
		expect( plain( signedPercent( -3, 'cs-CZ' ) ) ).toBe( '-3 %' );
		expect( plain( signedPercent( 0, 'cs-CZ' ) ) ).toBe( '0 %' );
	} );
} );

describe( 'safeUrl', () => {
	it( 'keeps http(s) and root-relative URLs only', () => {
		expect(
			safeUrl( 'https://example.org/wp-admin/admin.php?page=donate-cz' )
		).toBe( 'https://example.org/wp-admin/admin.php?page=donate-cz' );
		expect( safeUrl( '/wp-admin/' ) ).toBe( '/wp-admin/' );
		expect( safeUrl( 'javascript:alert(1)' ) ).toBe( '' );
		expect( safeUrl( ' JavaScript:alert(1)' ) ).toBe( '' );
		expect( safeUrl( 'data:text/html,x' ) ).toBe( '' );
		expect( safeUrl( '//evil.example' ) ).toBe( '' );
		expect( safeUrl( null ) ).toBe( '' );
	} );
} );
