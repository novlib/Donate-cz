/**
 * The administration after the donation of 02-donation.spec.mjs: lists
 * (React over REST), the PHP detail and the dashboard.
 */
import { expect, test } from '@playwright/test';
import { DONOR, admin, expectAccessible, watchErrors } from './helpers.mjs';

const SCOPE = [ '.dcz-shell', '#dcz-admin-app' ];

test( 'Donations: search, sort and filters live in the address', async ( {
	page,
} ) => {
	const errors = watchErrors( page );
	await page.goto( admin( 'donations' ) );
	const table = page.getByRole( 'table', { name: 'Donations' } );
	const row = table.getByRole( 'row' ).filter( { hasText: DONOR.email } );
	await expect( row ).toHaveCount( 1 );
	await expect( row ).toContainText( `${ DONOR.first } ${ DONOR.last }` );
	await expect( row ).toContainText( 'Awaiting transfer' );
	await expect( row ).toContainText( 'Test' );

	await page
		.getByRole( 'searchbox', { name: 'Search donations' } )
		.fill( 'nobody-e2e' );
	await page.getByRole( 'button', { name: 'Search' } ).click();
	await expect( page ).toHaveURL( /[?&]s=nobody-e2e/ );
	await expect( table ).toContainText( 'No donations found.' );

	await page
		.getByRole( 'searchbox', { name: 'Search donations' } )
		.fill( 'e2e-donor' );
	await page.keyboard.press( 'Enter' );
	await expect( row ).toHaveCount( 1 );

	await table.getByRole( 'button', { name: 'Amount' } ).click();
	await expect( page ).toHaveURL( /orderby=amount&order=desc/ );
	await expect(
		table.getByRole( 'columnheader', { name: 'Amount' } )
	).toHaveAttribute( 'aria-sort', 'descending' );

	// The address restores the list (bookmarks, back button).
	await page.reload();
	await expect(
		page.getByRole( 'searchbox', { name: 'Search donations' } )
	).toHaveValue( 'e2e-donor' );
	await expect( row ).toHaveCount( 1 );

	await expect(
		page.getByRole( 'button', { name: 'Export CSV' } )
	).toBeVisible();
	await expectAccessible( page, SCOPE );
	expect( errors ).toEqual( [] );
} );

test( 'Donation detail stays a PHP screen: mark the transfer as paid', async ( {
	page,
} ) => {
	await page.goto( admin( 'donations', 's=e2e-donor' ) );
	const row = page.getByRole( 'row' ).filter( { hasText: DONOR.email } );
	await row.getByRole( 'link' ).first().click();
	await expect( page ).toHaveURL( /[?&]donation=\d+/ );
	await expect( page.locator( '#dcz-admin-app' ) ).toHaveCount( 0 );

	await page
		.getByLabel( /I confirm that .* arrived in the bank account/ )
		.check();
	await page.getByRole( 'button', { name: 'Mark as paid' } ).click();
	await expect(
		page.getByText( 'The donation is marked as paid.' )
	).toBeVisible();
	await expectAccessible( page, [ '.dcz-shell', '#wpbody-content .wrap' ] );

	await page.goto( admin( 'donations', 'status=paid' ) );
	await expect(
		page.getByRole( 'row' ).filter( { hasText: DONOR.email } )
	).toContainText( 'Paid' );
} );

test( 'Donors and monthly donations', async ( { page } ) => {
	await page.goto( admin( 'donors' ) );
	const donor = page.getByRole( 'row' ).filter( { hasText: DONOR.email } );
	await expect( donor ).toHaveCount( 1 );
	await expectAccessible( page, SCOPE );
	await donor
		.getByRole( 'link', { name: `${ DONOR.first } ${ DONOR.last }` } )
		.click();
	await expect( page ).toHaveURL( /[?&]donor=[0-9a-f-]{36}/ );

	await page.goto( admin( 'subscriptions' ) );
	await expect(
		page.getByRole( 'table', { name: 'Monthly donations' } )
	).toContainText( 'No monthly donations found.' );
	const all = page
		.getByRole( 'group', { name: 'Status' } )
		.getByRole( 'button', { name: 'All' } );
	await expect( all ).toHaveAttribute( 'aria-pressed', 'true' );
	await expectAccessible( page, SCOPE );
} );

test( 'Dashboard shows the paid test donation', async ( { page } ) => {
	const errors = watchErrors( page );
	await page.goto( admin( '' ) );
	await expect(
		page.getByRole( 'navigation', { name: 'Donate CZ sections' } )
	).toBeVisible();
	await expect(
		page.getByText( 'Test mode', { exact: true } ).first()
	).toBeVisible();
	await expect( page.getByText( 'Total collected' ) ).toBeVisible();
	await expect( page.locator( '#dcz-admin-app' ) ).toContainText( '1 000' );
	await expectAccessible( page, SCOPE );
	expect( errors ).toEqual( [] );
} );
