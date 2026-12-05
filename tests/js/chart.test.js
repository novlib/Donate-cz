import { describe, expect, it } from 'vitest';
import {
	geometry,
	keyIndex,
	nearestIndex,
	niceMax,
} from '../../src/admin/chart';

describe( 'niceMax', () => {
	it( 'rounds up to 1, 2, 2.5 or 5 times a power of ten', () => {
		expect( niceMax( 0 ) ).toBe( 0 );
		expect( niceMax( -5 ) ).toBe( 0 );
		expect( niceMax( 1 ) ).toBe( 1 );
		expect( niceMax( 1.2 ) ).toBe( 2 );
		expect( niceMax( 230000 ) ).toBe( 250000 );
		expect( niceMax( 260000 ) ).toBe( 500000 );
		expect( niceMax( 600000 ) ).toBe( 1000000 );
	} );
} );

describe( 'geometry', () => {
	it( 'maps values to the box with the baseline at the bottom', () => {
		const g = geometry( [ 0, 50, 100 ], 800, 200 );
		expect( g.max ).toBe( 100 );
		expect( g.xs ).toEqual( [ 0, 400, 800 ] );
		expect( g.ys ).toEqual( [ 200, 100, 0 ] );
		expect( g.line ).toBe( 'M0 200 L400 100 L800 0' );
		expect( g.area ).toBe( 'M0 200 L400 100 L800 0 L800 200 L0 200 Z' );
	} );

	it( 'keeps an empty or all-zero series on the baseline', () => {
		expect( geometry( [], 800, 200 ).area ).toBe( '' );
		const zero = geometry( [ 0, 0 ], 800, 200 );
		expect( zero.max ).toBe( 0 );
		expect( zero.ys ).toEqual( [ 200, 200 ] );
	} );

	it( 'centres a single point', () => {
		expect( geometry( [ 5 ], 800, 200 ).xs ).toEqual( [ 400 ] );
	} );
} );

describe( 'nearestIndex and keyIndex', () => {
	it( 'finds the nearest point and clamps', () => {
		expect( nearestIndex( 0, 800, 31 ) ).toBe( 0 );
		expect( nearestIndex( 800, 800, 31 ) ).toBe( 30 );
		expect( nearestIndex( 395, 800, 3 ) ).toBe( 1 );
		expect( nearestIndex( -50, 800, 3 ) ).toBe( 0 );
		expect( nearestIndex( 10, 800, 0 ) ).toBe( -1 );
	} );

	it( 'moves with arrows, Home and End', () => {
		expect( keyIndex( 'ArrowRight', -1, 5 ) ).toBe( 0 );
		expect( keyIndex( 'ArrowLeft', -1, 5 ) ).toBe( 4 );
		expect( keyIndex( 'ArrowRight', 4, 5 ) ).toBe( 4 );
		expect( keyIndex( 'ArrowLeft', 0, 5 ) ).toBe( 0 );
		expect( keyIndex( 'Home', 3, 5 ) ).toBe( 0 );
		expect( keyIndex( 'End', 0, 5 ) ).toBe( 4 );
		expect( keyIndex( 'Enter', 0, 5 ) ).toBeNull();
		expect( keyIndex( 'ArrowRight', -1, 0 ) ).toBeNull();
	} );
} );
