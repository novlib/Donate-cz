/**
 * A visitor gives by bank transfer (synthetic donor, test mode). The bank
 * account was saved by 01-settings.spec.mjs.
 */
import { expect, test } from '@playwright/test';
import { DONOR, expectAccessible, watchErrors } from './helpers.mjs';

// A visitor, not the administrator.
test.use( { storageState: { cookies: [], origins: [] } } );

test( 'donation by bank transfer shows the payment details', async ( {
	page,
} ) => {
	const errors = watchErrors( page );
	await page.goto( process.env.DCZ_E2E_FORM_PATH || '/e2e-darovat/' );
	const form = page.locator( '[data-dcz-form]' );
	await expect(
		form.getByText( 'Test mode: no real payments are made.' )
	).toBeVisible();
	await expectAccessible( page, [ '[data-dcz-form]' ] );

	await form.getByRole( 'radio', { name: '1 000 Kč' } ).check();
	await form.getByRole( 'button', { name: 'Continue' } ).click();

	await form.getByLabel( 'First name' ).fill( DONOR.first );
	await form.getByLabel( 'Last name' ).fill( DONOR.last );
	await form.getByLabel( 'E-mail', { exact: true } ).fill( DONOR.email );
	await form.getByRole( 'button', { name: 'Continue' } ).click();

	await form.getByRole( 'radio', { name: /Bank transfer/ } ).check();
	await form
		.getByLabel( /I agree to the processing of my personal data/ )
		.check();
	// The form refuses submissions faster than the bot timer (3 s by default).
	await page.waitForTimeout( 3500 );
	await form.getByRole( 'button', { name: /^Donate/ } ).click();

	const result = form.locator( '[data-dcz-result]' );
	await expect( result ).toContainText(
		'Thank you! Please send the donation by bank transfer'
	);
	await expect( result ).toContainText( 'Variable symbol' );
	await expect( result ).toContainText( '1000000005/2010' );
	expect( errors ).toEqual( [] );
} );
