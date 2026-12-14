/**
 * One rule for every total (OPEN-QUESTIONS 180): the site mode decides.
 * The site is in test mode, so the paid 1 000 Kč test donation of 02/03
 * counts the same in the donor list, the donor detail, the Dashboard,
 * Reports and the campaign list, always labelled "Test". There is no
 * switch, and "test=0" in the address changes nothing.
 */
import { expect, test } from '@playwright/test';
import { DONOR, admin, expectAccessible, watchErrors } from './helpers.mjs';

const SCOPE = [ '.dcz-shell', '#dcz-admin-app' ];
const NOTICE =
	'The site is in test mode: the figures show test donations only.';

/**
 * Cell of a table row in the column with this header. By name, not by
 * position: users who may tag donors get a selection column first (M12 F3).
 *
 * @param {import('@playwright/test').Locator} row  Table row.
 * @param {string}                             name Column header.
 * @return {Promise<import('@playwright/test').Locator>} Cell.
 */
async function column( row, name ) {
	const index = await row
		.locator( 'xpath=ancestor::table[1]' )
		.evaluate(
			( table, label ) =>
				[ ...table.tHead.rows[ 0 ].cells ].findIndex(
					( cell ) =>
						cell.textContent.replace( /[↑↓]/g, '' ).trim() === label
				),
			name
		);
	expect( index, `column "${ name }"` ).toBeGreaterThanOrEqual( 0 );
	return row.locator( ':scope > td, :scope > th' ).nth( index );
}

test( 'Donor list: counted and labelled by the site mode; search works', async ( {
	page,
} ) => {
	const errors = watchErrors( page );
	await page.goto( admin( 'donors' ) );
	await expect(
		page.getByRole( 'checkbox', { name: 'Include test donations' } )
	).toHaveCount( 0 );
	const row = page.getByRole( 'row' ).filter( { hasText: DONOR.email } );
	const total = await column( row, 'Total given' );
	await expect( await column( row, 'Donor' ) ).toContainText( DONOR.email );
	await expect( await column( row, 'Donations' ) ).toHaveText( '1' );
	await expect( total ).toContainText( '1 000' );
	await expect( total.getByText( 'Test', { exact: true } ) ).toBeVisible();
	await expect( await column( row, 'Last donation' ) ).not.toHaveText( '—' );
	await expect( await column( row, 'Tags' ) ).toHaveText( '—' );
	await expect( await column( row, 'Status' ) ).toHaveText( 'Active' );
	// The administrator may tag donors: each row has a selection checkbox.
	await expect(
		row.getByRole( 'checkbox', {
			name: `Select ${ DONOR.first } ${ DONOR.last }`,
		} )
	).toBeVisible();
	await expectAccessible( page, SCOPE );

	// The mode never comes from the request.
	await page.goto( admin( 'donors', 'test=0' ) );
	await expect( total ).toContainText( '1 000' );

	const search = page.getByRole( 'searchbox', { name: 'Search donors' } );
	await search.fill( 'e2e-donor' );
	await search.press( 'Enter' );
	await expect( page ).toHaveURL( /[?&]s=e2e-donor/ );
	await expect( row ).toHaveCount( 1 );
	await expect( total ).toContainText( '1 000' );
	await search.fill( 'nobody-at-all' );
	await search.press( 'Enter' );
	await expect( page.getByText( 'No donors found.' ) ).toBeVisible();
	expect( errors ).toEqual( [] );
} );

test( 'Donor detail shows the same numbers as the list', async ( { page } ) => {
	await page.goto( admin( 'donors', 's=e2e-donor' ) );
	await page
		.getByRole( 'row' )
		.filter( { hasText: DONOR.email } )
		.getByRole( 'link', { name: `${ DONOR.first } ${ DONOR.last }` } )
		.click();
	await expect( page ).toHaveURL( /[?&]donor=/ );
	const value = ( label ) =>
		page.locator( 'table.dcz-detail tr' ).filter( {
			has: page.getByRole( 'rowheader', { name: label, exact: true } ),
		} );
	await expect( value( 'Lifetime value' ) ).toContainText( '1 000' );
	await expect( value( 'Paid donations' ) ).toContainText( '1' );
	await expect( value( 'Last donation' ) ).not.toContainText( '—' );
	await expect( value( 'Counted donations' ) ).toContainText(
		'Test donations only, the site is in test mode'
	);
	await expect(
		page
			.getByRole( 'row' )
			.filter( { hasText: 'Paid' } )
			.getByText( 'Test', { exact: true } )
	).toBeVisible();
	await expect(
		page.getByRole( 'link', { name: 'Count live donations only' } )
	).toHaveCount( 0 );
	await expectAccessible( page, [ '.dcz-shell', '#wpbody-content .wrap' ] );
} );

test( 'Dashboard: the same total, labelled by the site mode', async ( {
	page,
} ) => {
	const errors = watchErrors( page );
	await page.goto( admin( '' ) );
	const total = page
		.locator( '.dcz-tile' )
		.filter( { hasText: 'Total collected' } )
		.locator( '.dcz-tile__value' );
	const count = page
		.locator( '.dcz-tile' )
		.filter( { hasText: 'Number of donations' } )
		.locator( '.dcz-tile__value' );
	await expect( total ).toContainText( '1 000' );
	await expect( count ).toHaveText( '1' );
	await expect( page.getByText( NOTICE ) ).toBeVisible();
	await expect(
		page.getByRole( 'checkbox', { name: 'Include test donations' } )
	).toHaveCount( 0 );
	await expectAccessible( page, SCOPE );
	expect( errors ).toEqual( [] );
} );

test( 'Reports and the campaign list: the same total, labelled', async ( {
	page,
} ) => {
	await page.goto( admin( 'reports' ) );
	const income = page
		.locator( '.dcz-kpi' )
		.filter( { hasText: 'Income' } )
		.first();
	await expect( income ).toContainText( '1 000' );
	await expect( page.getByText( NOTICE ) ).toBeVisible();

	// The mode never comes from the request.
	await page.goto( admin( 'reports', 'test=0' ) );
	await expect( income ).toContainText( '1 000' );

	await page.goto( '/wp-admin/edit.php?post_type=dcz_campaign' );
	const raised = page
		.getByRole( 'row' )
		.filter( { hasText: 'Nová střecha klubovny' } )
		.locator( 'td.column-dcz_raised' );
	await expect( raised ).toContainText( '1 000' );
	await expect( raised ).toContainText( 'includes 1 test donation' );
} );

test( 'Tools: recalculate the totals', async ( { page } ) => {
	await page.goto( admin( 'tools' ) );
	await page.getByRole( 'button', { name: 'Recalculate totals' } ).click();
	await expect(
		page.getByText(
			'The totals have been recalculated from the donations.'
		)
	).toBeVisible();
	await page.goto( admin( '' ) );
	await expect(
		page
			.locator( '.dcz-tile' )
			.filter( { hasText: 'Total collected' } )
			.locator( '.dcz-tile__value' )
	).toContainText( '1 000' );
} );
