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
	// The test-mode badge is for administrators only (spec 2.5).
	await expect( form.locator( '.dcz-test-badge' ) ).toHaveCount( 0 );
	await expect(
		form.getByRole( 'button', { name: 'Continue' } )
	).toBeVisible();
	await expectAccessible( page, [ '[data-dcz-form]' ] );

	await form.getByRole( 'radio', { name: '1 000 Kč' } ).check();
	await form.getByRole( 'button', { name: 'Continue' } ).click();

	await form.getByLabel( 'First name' ).fill( DONOR.first );
	await form.getByLabel( 'Last name' ).fill( DONOR.last );
	await form
		.getByRole( 'textbox', { name: 'E-mail', exact: true } )
		.fill( DONOR.email );
	await form.getByRole( 'button', { name: 'Continue' } ).click();

	await form.getByRole( 'radio', { name: /Bank transfer/ } ).check();
	await form
		.getByLabel( /I agree to the processing of my personal data/ )
		.check();
	// The form refuses submissions faster than the bot timer (3 s by default).
	await page.waitForTimeout( 3500 );
	await form.getByRole( 'button', { name: /^Donate/ } ).click();

	const result = form.locator( '.dcz-transfer' );
	await expect( result ).toContainText(
		'Thank you! Please send the donation by bank transfer'
	);
	await expect( result ).toContainText( 'Variable symbol' );
	await expect( result ).toContainText( '1000000005/2010' );
	await expect( result.locator( 'svg, img' ) ).toHaveCount( 1 );
	await expectAccessible( page, [ '.dcz-transfer' ] );
	expect( errors ).toEqual( [] );
} );
