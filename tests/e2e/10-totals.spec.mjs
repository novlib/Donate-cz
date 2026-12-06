/**
 * One rule for every total (OPEN-QUESTIONS 179): the paid 1 000 Kč test
 * donation of 02/03 counts the same in the donor list, the donor detail,
 * the Dashboard, Reports and the campaign list while the site is in test
 * mode, always labelled "Test", and "Include test donations" leaves it out.
 */
import { expect, test } from '@playwright/test';
import { DONOR, admin, expectAccessible, watchErrors } from './helpers.mjs';

const SCOPE = [ '.dcz-shell', '#dcz-admin-app' ];

test( 'Donor list: counted, labelled, switchable; tags, status and search work', async ( {
	page,
} ) => {
	const errors = watchErrors( page );
	await page.goto( admin( 'donors' ) );
	const toggle = page.getByRole( 'checkbox', {
		name: 'Include test donations',
	} );
	await expect( toggle ).toBeChecked();
	const row = page.getByRole( 'row' ).filter( { hasText: DONOR.email } );
	const cells = row.getByRole( 'cell' );
	// Donor, Donations, Total given, Last donation, Tags, Status.
	await expect( cells.nth( 1 ) ).toHaveText( '1' );
	await expect( cells.nth( 2 ) ).toContainText( '1 000' );
	await expect(
		cells.nth( 2 ).getByText( 'Test', { exact: true } )
	).toBeVisible();
	await expect( cells.nth( 3 ) ).not.toHaveText( '—' );
	await expect( cells.nth( 4 ) ).toHaveText( '—' );
	await expect( cells.nth( 5 ) ).toHaveText( 'Active' );
	await expectAccessible( page, SCOPE );

	await toggle.uncheck();
	await expect( page ).toHaveURL( /[?&]test=0/ );
	await expect( cells.nth( 1 ) ).toHaveText( '0' );
	await expect( cells.nth( 2 ) ).not.toContainText( '1 000' );
	await expect(
		cells.nth( 2 ).getByText( 'Test', { exact: true } )
	).toHaveCount( 0 );
	await expect( cells.nth( 3 ) ).toHaveText( '—' );
	await toggle.check();
	await expect( cells.nth( 2 ) ).toContainText( '1 000' );

	const search = page.getByRole( 'searchbox', { name: 'Search donors' } );
	await search.fill( 'e2e-donor' );
	await search.press( 'Enter' );
	await expect( page ).toHaveURL( /[?&]s=e2e-donor/ );
	await expect( row ).toHaveCount( 1 );
	await expect( cells.nth( 2 ) ).toContainText( '1 000' );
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
	await expect( page ).toHaveURL( /[?&]test=1/ );
	const value = ( label ) =>
		page.locator( 'table.dcz-detail tr' ).filter( {
			has: page.getByRole( 'rowheader', { name: label, exact: true } ),
		} );
	await expect( value( 'Lifetime value' ) ).toContainText( '1 000' );
	await expect( value( 'Paid donations' ) ).toContainText( '1' );
	await expect( value( 'Last donation' ) ).not.toContainText( '—' );
	await expect( value( 'Counted donations' ) ).toContainText(
		'test donations counted: 1'
	);
	await expect(
		page
			.getByRole( 'row' )
			.filter( { hasText: 'Paid' } )
			.getByText( 'Test', { exact: true } )
	).toBeVisible();
	await expectAccessible( page, [ '.dcz-shell', '#wpbody-content .wrap' ] );

	await page
		.getByRole( 'link', { name: 'Count live donations only' } )
		.click();
	await expect( page ).toHaveURL( /[?&]test=0/ );
	await expect( value( 'Lifetime value' ) ).toHaveText( /—/ );
	await expect( value( 'Paid donations' ) ).toContainText( '0' );
	await expect( value( 'Counted donations' ) ).toContainText(
		'Live donations only'
	);
} );

test( 'Dashboard: the same total, labelled, and the switch', async ( {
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
	await expect(
		page.getByText(
			'The figures include test donations (1 in this period).'
		)
	).toBeVisible();
	await expectAccessible( page, SCOPE );

	await page
		.getByRole( 'checkbox', { name: 'Include test donations' } )
		.uncheck();
	await expect( count ).toHaveText( '0' );
	await expect( total ).not.toContainText( '1 000' );
	await expect(
		page.getByText( /The figures include test donations/ )
	).toHaveCount( 0 );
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
	await expect(
		page.getByRole( 'checkbox', { name: 'Include test donations' } )
	).toBeChecked();
	await expect( income ).toContainText( '1 000' );
	await expect(
		page.getByText(
			'The figures include test donations (1 in this period).'
		)
	).toBeVisible();

	await page.goto( admin( 'reports', 'test=0' ) );
	await expect( income ).not.toContainText( '1 000' );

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
