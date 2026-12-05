import { afterEach, describe, expect, it, vi } from 'vitest';
import Alerts from '../../src/admin/components/Alerts';
import LatestTable, { initials } from '../../src/admin/components/LatestTable';
import LineChart from '../../src/admin/components/LineChart';
import StatusBadge from '../../src/admin/components/StatusBadge';
import Tiles from '../../src/admin/components/Tiles';
import { act, render } from './render';

const views = [];
const show = async ( element ) => {
	const view = await render( element );
	views.push( view );
	return view.container;
};
afterEach( () => {
	views.splice( 0 ).forEach( ( view ) => view.unmount() );
	vi.restoreAllMocks();
} );

const TILES = {
	total: { value: '2 230 Kč', change: 12.5 },
	count: { value: 3, average: '743 Kč' },
	monthly: { value: 4, mrr: '1 200 Kč', url: '' },
	attention: {
		waiting: 2,
		failed: 1,
		url: 'https://example.org/wp-admin/admin.php?page=donate-cz-donations',
	},
};

describe( 'StatusBadge', () => {
	it( 'always shows an icon and the text', async () => {
		for ( const status of [
			'paid',
			'pending',
			'awaiting_transfer',
			'failed',
			'abandoned',
			'refunded',
			'partially_refunded',
			'cancelled',
			'something',
		] ) {
			const c = await show(
				<StatusBadge status={ status } label={ `Label ${ status }` } />
			);
			expect(
				c.querySelector( 'svg[aria-hidden="true"]' )
			).not.toBeNull();
			expect( c.textContent ).toBe( `Label ${ status }` );
		}
	} );
} );

describe( 'Alerts', () => {
	it( 'renders server text as text and drops unsafe links', async () => {
		const c = await show(
			<Alerts
				alerts={ [
					{
						type: 'error',
						text: '<img src=x onerror=alert(1)>',
						url: 'javascript:alert(1)',
					},
					{
						type: 'warning',
						text: 'Test mode is on.',
						url: 'https://example.org/wp-admin/admin.php?page=donate-cz-settings',
					},
				] }
			/>
		);
		expect( c.querySelector( 'img' ) ).toBeNull();
		expect( c.textContent ).toContain( '<img src=x onerror=alert(1)>' );
		const links = c.querySelectorAll( 'a' );
		expect( links ).toHaveLength( 1 );
		expect( links[ 0 ].getAttribute( 'href' ) ).toContain(
			'page=donate-cz-settings'
		);
		expect(
			c.querySelector( '.dcz-alert--error .dcz-visually-hidden' )
				.textContent
		).toContain( 'Error:' );
	} );

	it( 'renders nothing without alerts', async () => {
		expect( ( await show( <Alerts alerts={ [] } /> ) ).innerHTML ).toBe(
			''
		);
	} );
} );

describe( 'Tiles', () => {
	it( 'shows the four figures', async () => {
		const c = await show( <Tiles tiles={ TILES } /> );
		const values = [ ...c.querySelectorAll( '.dcz-tile__value' ) ].map(
			( n ) => n.textContent
		);
		expect( values ).toEqual( [ '2 230 Kč', '3', '4', '3' ] );
		expect( c.textContent ).toContain( 'MRR 1 200 Kč' );
		expect( c.textContent ).toContain( '2 waiting, 1 failed' );
	} );

	it( 'says when there is nothing to compare', async () => {
		const c = await show(
			<Tiles
				tiles={ { ...TILES, total: { value: '0 Kč', change: null } } }
			/>
		);
		expect( c.textContent ).toContain( 'No previous period to compare' );
	} );

	it( 'shows the change with an arrow and a sign, not only a color', async () => {
		const up = await show( <Tiles tiles={ TILES } /> );
		const badge = up.querySelector( '.dcz-tile__note .dcz-badge' );
		expect( badge.className ).toContain( 'dcz-badge--success' );
		expect(
			badge.querySelector( 'svg[aria-hidden="true"]' )
		).not.toBeNull();
		expect( badge.textContent ).toMatch( /^[+]12[.,]5/ );
		expect( up.textContent ).toContain( 'against the previous period' );

		const down = await show(
			<Tiles
				tiles={ { ...TILES, total: { value: '1 Kč', change: -4 } } }
			/>
		);
		expect(
			down.querySelector( '.dcz-tile__note .dcz-badge' ).className
		).toContain( 'dcz-badge--error' );

		const flat = await show(
			<Tiles
				tiles={ { ...TILES, total: { value: '1 Kč', change: 0 } } }
			/>
		);
		const neutral = flat.querySelector( '.dcz-tile__note .dcz-badge' );
		expect( neutral.className ).toContain( 'dcz-badge--neutral' );
		expect( neutral.querySelector( 'svg' ) ).toBeNull();
	} );
} );

describe( 'LineChart', () => {
	const series = {
		unit: 'day',
		points: [
			{
				key: '2026-12-01',
				label: '1. 12.',
				sum: 10000,
				count: 1,
				amount: '100 Kč',
			},
			{
				key: '2026-12-02',
				label: '2. 12.',
				sum: 0,
				count: 0,
				amount: '0 Kč',
			},
			{
				key: '2026-12-03',
				label: '3. 12.',
				sum: 50000,
				count: 2,
				amount: '500 Kč',
			},
		],
	};

	it( 'reads values with the keyboard through a live region', async () => {
		const c = await show( <LineChart series={ series } /> );
		const svg = c.querySelector( 'svg[role="img"]' );
		expect( svg.getAttribute( 'tabindex' ) ).toBe( '0' );
		expect( svg.getAttribute( 'aria-label' ) ).toContain(
			'Collected by day'
		);
		await act( async () => {
			svg.dispatchEvent(
				new window.KeyboardEvent( 'keydown', {
					key: 'End',
					bubbles: true,
				} )
			);
		} );
		expect( c.querySelector( '[aria-live="polite"]' ).textContent ).toBe(
			'3. 12.: 500 Kč, 2 donations'
		);
	} );

	it( 'switches to a table with every point', async () => {
		const c = await show( <LineChart series={ series } /> );
		const toggle = c.querySelector( 'button[aria-pressed]' );
		await act( async () => toggle.click() );
		expect( toggle.getAttribute( 'aria-pressed' ) ).toBe( 'true' );
		expect( c.querySelectorAll( 'tbody tr' ) ).toHaveLength( 3 );
		expect( c.querySelector( 'svg[role="img"]' ) ).toBeNull();
	} );
} );

describe( 'LatestTable', () => {
	it( 'links only safe detail URLs and shows a message when empty', async () => {
		const row = {
			id: 1,
			date: '2. 3. 2027 9:00',
			donor: '<b>Eva</b>',
			campaign: '',
			amount: '1 000 Kč',
			status: 'paid',
			status_label: 'Paid',
			method: '',
			url: 'javascript:alert(1)',
		};
		const c = await show(
			<LatestTable
				rows={ [ row ] }
				allUrl="https://example.org/wp-admin/admin.php?page=donate-cz-donations"
			/>
		);
		expect( c.querySelector( 'tbody a' ) ).toBeNull();
		expect( c.querySelector( 'b' ) ).toBeNull();
		expect( c.textContent ).toContain( '<b>Eva</b>' );
		const empty = await show( <LatestTable rows={ [] } allUrl="" /> );
		expect( empty.textContent ).toContain( 'No donations yet.' );
	} );

	it( 'draws decorative initials from the donor name', async () => {
		expect( initials( 'Eva Nová' ) ).toBe( 'EN' );
		expect( initials( '  jan  karel  svoboda ' ) ).toBe( 'JS' );
		expect( initials( 'Šárka' ) ).toBe( 'Š' );
		expect( initials( '' ) ).toBe( '?' );
		expect( initials( null ) ).toBe( '?' );
		const c = await show(
			<LatestTable
				rows={ [
					{
						id: 2,
						date: '1. 1. 2027',
						donor: 'Eva Nová',
						campaign: '',
						amount: '1 Kč',
						status: 'paid',
						status_label: 'Paid',
						method: '',
						url: '',
					},
				] }
				allUrl=""
			/>
		);
		const avatar = c.querySelector( '.dcz-avatar' );
		expect( avatar.getAttribute( 'aria-hidden' ) ).toBe( 'true' );
		expect( avatar.textContent ).toBe( 'EN' );
	} );
} );
