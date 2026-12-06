import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render } from './render';
import {
	listPath,
	nextSort,
	queryString,
	readQuery,
} from '../../src/admin/lists/query';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

const { default: apiFetch } = await import( '@wordpress/api-fetch' );
const { default: Donations } =
	await import( '../../src/admin/lists/Donations' );
const { default: Subscriptions, cancelPath } =
	await import( '../../src/admin/lists/Subscriptions' );
const { default: Donors } = await import( '../../src/admin/lists/Donors' );

const UUID = '11111111-1111-4111-8111-111111111111';

const views = [];
const show = async ( element ) => {
	const view = await render( element );
	views.push( view );
	return view.container;
};
const flush = () => act( async () => {} );

beforeEach( () => {
	window.history.replaceState(
		null,
		'',
		'/wp-admin/admin.php?page=donate-cz-donations'
	);
} );
afterEach( () => {
	views.splice( 0 ).forEach( ( view ) => view.unmount() );
	apiFetch.mockReset();
} );

describe( 'list query', () => {
	it( 'reads known keys and builds paths of non-empty values only', () => {
		const keys = [ 's', 'status', 'paged' ];
		expect(
			readQuery( keys, '?page=donate-cz-donations&s=eva&x=1' )
		).toEqual( { s: 'eva', status: '', paged: '' } );
		expect(
			queryString( keys, { s: 'a&b', status: '', paged: '2' } )
		).toBe( 's=a%26b&paged=2' );
		expect( listPath( '/r', keys, { s: '', status: '' } ) ).toBe( '/r' );
	} );

	it( 'flips the sort of the same column and starts new ones descending', () => {
		expect( nextSort( {}, 'date', 'date' ) ).toEqual( {
			orderby: 'date',
			order: 'asc',
		} );
		expect(
			nextSort( { orderby: 'date', order: 'asc' }, 'date', 'date' )
		).toEqual( { orderby: 'date', order: 'desc' } );
		expect( nextSort( {}, 'amount', 'date' ) ).toEqual( {
			orderby: 'amount',
			order: 'desc',
		} );
	} );
} );

const DONATIONS = {
	rows: [
		{
			id: 12,
			url: 'javascript:alert(1)',
			date: '2. 3. 2027 9:00',
			test: true,
			donor: '<b>Eva</b>',
			email: 'eva@example.org',
			amount: '515 Kč',
			refunded: '100 Kč',
			campaign: '',
			status: 'partially_refunded',
			status_label: 'Partially refunded',
			method: 'Card (stripe)',
		},
	],
	total: 41,
	per_page: 20,
	filters: { page: 1 },
	statuses: [ { value: 'paid', label: 'Paid' } ],
	export: {
		url: '/wp-admin/admin-post.php',
		fields: { action: 'dcz_export', _wpnonce: 'n', type: 'donations' },
	},
};

describe( 'Donations', () => {
	it( 'loads the filters of the address and renders values as text', async () => {
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=donate-cz-donations&status=paid&campaign=7'
		);
		apiFetch.mockResolvedValue( DONATIONS );
		const c = await show( <Donations /> );
		await flush();
		expect( apiFetch.mock.calls[ 0 ][ 0 ].path ).toBe(
			'/donate-cz/v1/admin/donations?status=paid&campaign=7'
		);
		expect( c.querySelector( 'b' ) ).toBeNull();
		expect( c.textContent ).toContain( '<b>Eva</b>' );
		expect( c.querySelector( 'tbody a' ) ).toBeNull();
		expect( c.textContent ).toContain( 'refunded 100 Kč' );
		expect( c.textContent ).toContain( '1–20 of 41' );
		expect( c.textContent ).toContain( 'One campaign only' );

		const form = c.querySelector( 'form[method="post"]' );
		expect( form.getAttribute( 'action' ) ).toBe(
			'/wp-admin/admin-post.php'
		);
		expect( form.querySelector( 'input[name="_wpnonce"]' ).value ).toBe(
			'n'
		);
	} );

	it( 'sorts, pages and searches through the address', async () => {
		apiFetch.mockResolvedValue( DONATIONS );
		const c = await show( <Donations /> );
		await flush();
		const amount = [ ...c.querySelectorAll( 'th' ) ].find( ( th ) =>
			th.textContent.startsWith( 'Amount' )
		);
		await act( async () => amount.querySelector( 'button' ).click() );
		await flush();
		expect( apiFetch.mock.calls.at( -1 )[ 0 ].path ).toBe(
			'/donate-cz/v1/admin/donations?orderby=amount&order=desc'
		);
		expect( window.location.search ).toBe(
			'?page=donate-cz-donations&orderby=amount&order=desc'
		);
		expect(
			[ ...c.querySelectorAll( 'th' ) ]
				.find( ( th ) => th.textContent.startsWith( 'Amount' ) )
				.getAttribute( 'aria-sort' )
		).toBe( 'descending' );

		const next = [ ...c.querySelectorAll( 'button' ) ].find(
			( b ) => b.textContent === 'Next'
		);
		await act( async () => next.click() );
		await flush();
		expect( apiFetch.mock.calls.at( -1 )[ 0 ].path ).toContain( 'paged=2' );

		const input = c.querySelector( 'input[type="search"]' );
		await act( async () => {
			const setter = Object.getOwnPropertyDescriptor(
				window.HTMLInputElement.prototype,
				'value'
			).set;
			setter.call( input, 'novak' );
			input.dispatchEvent(
				new window.Event( 'input', { bubbles: true } )
			);
		} );
		await act( async () =>
			c.querySelector( 'form[role="search"]' ).dispatchEvent(
				new window.Event( 'submit', {
					bubbles: true,
					cancelable: true,
				} )
			)
		);
		await flush();
		const last = apiFetch.mock.calls.at( -1 )[ 0 ].path;
		expect( last ).toContain( 's=novak' );
		expect( last ).not.toContain( 'paged=' );
	} );

	it( 'has no export form without the export data', async () => {
		apiFetch.mockResolvedValue( { ...DONATIONS, export: null } );
		const c = await show( <Donations /> );
		await flush();
		expect( c.querySelector( 'form[method="post"]' ) ).toBeNull();
	} );
} );

const SUBSCRIPTIONS = {
	rows: [
		{
			id: UUID,
			donor: 'Eva',
			email: 'eva@example.org',
			amount: '200 Kč',
			campaign: '',
			gateway: 'stripe',
			gateway_id: 'sub_1',
			status: 'active',
			status_label: 'Active',
			reason: '',
			attention: true,
			payments: '3 / 12',
			failed: 1,
			next: '1. 4. 2027',
			created: '1. 1. 2027',
			can_cancel: true,
		},
	],
	total: 1,
	per_page: 30,
	filters: { status: '', page: 1 },
	statuses: [ { value: 'active', label: 'Active' } ],
};

describe( 'Subscriptions', () => {
	it( 'builds the cancel path only for public IDs', () => {
		expect( cancelPath( UUID ) ).toBe(
			`/donate-cz/v1/admin/subscriptions/${ UUID }/cancel`
		);
		expect( cancelPath( '../dashboard' ) ).toBe( '' );
	} );

	it( 'cancels only after the confirmation and reloads', async () => {
		apiFetch.mockImplementation( ( options ) =>
			Promise.resolve(
				options.method === 'POST'
					? {
							ok: true,
							message: 'The monthly donation has been cancelled.',
						}
					: SUBSCRIPTIONS
			)
		);
		const c = await show( <Subscriptions /> );
		await flush();
		expect( c.textContent ).toContain( 'Requires action' );
		expect( c.textContent ).toContain( '1 failed' );

		const button = ( text ) =>
			[ ...c.querySelectorAll( 'button' ) ].find(
				( b ) => b.textContent === text
			);
		await act( async () => button( 'Cancel monthly donation' ).click() );
		expect(
			apiFetch.mock.calls.filter( ( [ o ] ) => o.method === 'POST' )
		).toHaveLength( 0 );
		await act( async () => button( 'Keep it' ).click() );
		await act( async () => button( 'Cancel monthly donation' ).click() );
		await act( async () => button( 'Yes, cancel' ).click() );
		await flush();
		const posts = apiFetch.mock.calls.filter(
			( [ o ] ) => o.method === 'POST'
		);
		expect( posts ).toHaveLength( 1 );
		expect( posts[ 0 ][ 0 ] ).toEqual( {
			path: `/donate-cz/v1/admin/subscriptions/${ UUID }/cancel`,
			method: 'POST',
			data: { confirm: true },
		} );
		expect( c.querySelector( '[role="status"]' ).textContent ).toBe(
			'The monthly donation has been cancelled.'
		);
		expect(
			apiFetch.mock.calls.filter( ( [ o ] ) => ! o.method )
		).toHaveLength( 2 );
	} );

	it( 'shows no cancel button when the server does not allow it', async () => {
		apiFetch.mockResolvedValue( {
			...SUBSCRIPTIONS,
			rows: [ { ...SUBSCRIPTIONS.rows[ 0 ], can_cancel: false } ],
		} );
		const c = await show( <Subscriptions /> );
		await flush();
		expect( c.textContent ).not.toContain( 'Cancel monthly donation' );
	} );

	it( 'filters by status', async () => {
		apiFetch.mockResolvedValue( SUBSCRIPTIONS );
		const c = await show( <Subscriptions /> );
		await flush();
		const active = [
			...c.querySelectorAll( '.dcz-segmented__option' ),
		].find( ( b ) => b.textContent === 'Active' );
		await act( async () => active.click() );
		await flush();
		expect( apiFetch.mock.calls.at( -1 )[ 0 ].path ).toBe(
			'/donate-cz/v1/admin/subscriptions?status=active'
		);
		expect( active.getAttribute( 'aria-pressed' ) ).toBe( 'true' );
	} );
} );

describe( 'Donors', () => {
	it( 'announces due anonymizations and filters them', async () => {
		apiFetch.mockResolvedValue( {
			rows: [
				{
					id: UUID,
					url:
						'/wp-admin/admin.php?page=donate-cz-donors&donor=' +
						UUID,
					name: 'Spolek <i>X</i>',
					email: 's@example.org',
					donations: 3,
					total: '1 500 Kč',
					last: '',
					tags: [ 'vip' ],
					status: 'restricted',
					status_label: 'Restricted (waiting for anonymization)',
				},
			],
			total: 1,
			per_page: 20,
			filters: { page: 1 },
			statuses: [],
			due: 2,
			export: null,
		} );
		const c = await show( <Donors /> );
		await flush();
		const link = c.querySelector( 'tbody a' );
		expect( link.textContent ).toBe( 'Spolek <i>X</i>' );
		expect( link.getAttribute( 'href' ) ).toContain( 'donor=' + UUID );
		expect( c.textContent ).toContain( 'for 2 donors' );
		const showDue = [ ...c.querySelectorAll( 'button' ) ].find(
			( b ) => b.textContent === 'Show them'
		);
		await act( async () => showDue.click() );
		await flush();
		expect( apiFetch.mock.calls.at( -1 )[ 0 ].path ).toBe(
			'/donate-cz/v1/admin/donors?due=1'
		);
		expect( c.textContent ).toContain( 'Anonymization due' );
	} );
} );
