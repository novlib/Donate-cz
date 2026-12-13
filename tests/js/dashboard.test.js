import { afterEach, describe, expect, it, vi } from 'vitest';
import { act, render } from './render';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

const { default: apiFetch } = await import( '@wordpress/api-fetch' );
const { default: Dashboard, dashboardPath } =
	await import( '../../src/admin/dashboard/Dashboard' );

const DATA = {
	period: { choice: '30d', from: '2026-11-06', to: '2026-12-05' },
	test: true,
	campaign: 0,
	campaigns: [
		{ id: 7, title: 'Zima' },
		{ id: 9, title: 'Jaro' },
	],
	tiles: {
		total: { value: '2 230 Kč', change: null },
		count: { value: 3, average: '743 Kč' },
		monthly: { value: 1, mrr: '200 Kč', url: '' },
		attention: { waiting: 0, failed: 0, url: '' },
	},
	series: { unit: 'day', points: [] },
	latest: [],
	alerts: [ { type: 'warning', text: 'Test mode is on.', url: '' } ],
	links: {
		donations: '/wp-admin/admin.php?page=donate-cz-donations',
		reports: '',
		settings: '',
	},
};

const views = [];
afterEach( () => {
	views.splice( 0 ).forEach( ( view ) => view.unmount() );
	apiFetch.mockReset();
} );

describe( 'dashboardPath', () => {
	it( 'sends the period, and the range only when custom', () => {
		expect( dashboardPath( { period: '7d', from: 'x', to: 'y' } ) ).toBe(
			'/donate-cz/v1/admin/dashboard?period=7d'
		);
		expect(
			dashboardPath( {
				period: 'custom',
				from: '2026-01-01',
				to: '2026-01-31',
			} )
		).toBe(
			'/donate-cz/v1/admin/dashboard?period=custom&from=2026-01-01&to=2026-01-31'
		);
	} );

	it( 'sends a campaign ID only when one is chosen', () => {
		expect( dashboardPath( { period: '7d' }, '12' ) ).toBe(
			'/donate-cz/v1/admin/dashboard?period=7d&campaign=12'
		);
		expect( dashboardPath( { period: '7d' }, '' ) ).toBe(
			'/donate-cz/v1/admin/dashboard?period=7d'
		);
		expect( dashboardPath( { period: '7d' }, '0' ) ).toBe(
			'/donate-cz/v1/admin/dashboard?period=7d'
		);
		expect( dashboardPath( { period: '7d' }, '1 OR 1' ) ).toBe(
			'/donate-cz/v1/admin/dashboard?period=7d'
		);
	} );
} );

describe( 'Dashboard', () => {
	it( 'loads the last 30 days and reloads for another period', async () => {
		apiFetch.mockResolvedValue( DATA );
		const view = await render( <Dashboard /> );
		views.push( view );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/donate-cz/v1/admin/dashboard?period=30d',
		} );
		expect( view.container.textContent ).toContain( 'Test mode is on.' );
		expect( view.container.textContent ).toContain( '2 230 Kč' );

		const week = [
			...view.container.querySelectorAll( '.dcz-segmented__option' ),
		].find( ( b ) => b.textContent === '7 days' );
		await act( async () => week.click() );
		expect( apiFetch ).toHaveBeenLastCalledWith( {
			path: '/donate-cz/v1/admin/dashboard?period=7d',
		} );
		expect( week.getAttribute( 'aria-pressed' ) ).toBe( 'true' );
	} );

	it( 'shows the error message of a failed request', async () => {
		apiFetch.mockRejectedValue( {
			code: 'rest_forbidden',
			message: 'Sorry, you are not allowed to do that.',
		} );
		const view = await render( <Dashboard /> );
		views.push( view );
		expect(
			view.container.querySelector( '[role="alert"]' ).textContent
		).toBe( 'Sorry, you are not allowed to do that.' );
	} );
} );

describe( 'Dashboard campaign filter', () => {
	it( 'lists the campaigns and reloads for the chosen one', async () => {
		apiFetch.mockResolvedValue( DATA );
		const view = await render( <Dashboard /> );
		views.push( view );
		const select = view.container.querySelector( 'select' );
		expect( [ ...select.options ].map( ( o ) => o.textContent ) ).toEqual( [
			'All campaigns',
			'Zima',
			'Jaro',
		] );
		await act( async () => {
			select.value = '9';
			select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
		expect( apiFetch ).toHaveBeenLastCalledWith( {
			path: '/donate-cz/v1/admin/dashboard?period=30d&campaign=9',
		} );
		expect( view.container.textContent ).toContain(
			'the figures show test donations only'
		);
		expect( view.container.textContent ).not.toContain(
			'Include test donations'
		);
	} );
} );
