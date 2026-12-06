/**
 * Settings in tabs (OPEN-QUESTIONS 158, 164) and Stripe connect (159).
 */
import { expect, test } from '@playwright/test';
import { admin, expectAccessible, watchErrors } from './helpers.mjs';

// Synthetic account number (valid modulo 11, not a real account).
const ACCOUNT = '1000000005/2010';

test( 'General: tabs, unsaved marker, one save, tab kept after saving', async ( {
	page,
} ) => {
	const errors = watchErrors( page );
	await page.goto( admin( 'settings' ) );
	const tabs = page.getByRole( 'tablist', { name: 'General settings' } );
	await expect( tabs ).toBeVisible();
	await expect(
		page.getByRole( 'tab', { name: 'Organization' } )
	).toHaveAttribute( 'aria-selected', 'true' );
	await expect( page.getByRole( 'tabpanel', { name: 'Form' } ) ).toBeHidden();

	await page.getByLabel( 'Organization name' ).fill( 'Spolek Naděje' );
	await expect( page.getByText( 'You have unsaved changes.' ) ).toBeVisible();
	await expect(
		page.getByRole( 'tab', { name: /Organization.*unsaved changes/ } )
	).toBeVisible();

	await page.getByRole( 'tab', { name: 'Advanced' } ).click();
	await expect( page ).toHaveURL( /#advanced$/ );
	await expect( page.getByLabel( 'Debug logging' ) ).toBeVisible();
	await expect( page.getByLabel( 'Organization name' ) ).toBeHidden();

	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
	await expect(
		page.getByRole( 'tab', { name: 'Advanced' } )
	).toHaveAttribute( 'aria-selected', 'true' );
	await page.getByRole( 'tab', { name: 'Organization' } ).click();
	await expect( page.getByLabel( 'Organization name' ) ).toHaveValue(
		'Spolek Naděje'
	);

	await expectAccessible( page, [ '.dcz-shell', '#wpbody-content .wrap' ] );
	expect( errors ).toEqual( [] );
} );

test( 'General: keyboard moves between tabs, a refused field opens its tab', async ( {
	page,
} ) => {
	await page.goto( admin( 'settings' ) );
	await page.getByRole( 'tab', { name: 'Organization' } ).focus();
	await page.keyboard.press( 'ArrowRight' );
	await expect( page.getByRole( 'tab', { name: 'Form' } ) ).toBeFocused();
	await expect(
		page.getByRole( 'tabpanel', { name: 'Form' } )
	).toBeVisible();
	await page.keyboard.press( 'End' );
	await expect(
		page.getByRole( 'tab', { name: 'Advanced' } )
	).toHaveAttribute( 'aria-selected', 'true' );

	// The browser refuses an invalid e-mail on a hidden tab: that tab opens.
	await page.locator( '#dcz_contact_email' ).evaluate( ( input ) => {
		input.value = 'not an e-mail';
	} );
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect(
		page.getByRole( 'tab', { name: 'Organization' } )
	).toHaveAttribute( 'aria-selected', 'true' );
	await expect( page.locator( '#dcz_contact_email' ) ).toBeVisible();
} );

test( 'Payments: bank account saved from its tab, gateway tabs with status', async ( {
	page,
} ) => {
	await page.goto( admin( 'gateways' ) + '#bank' );
	await expect(
		page.getByRole( 'tab', { name: 'Bank transfer and matching' } )
	).toHaveAttribute( 'aria-selected', 'true' );
	await page.getByLabel( 'Account number' ).fill( ACCOUNT );
	await page.getByLabel( 'Bank', { exact: true } ).fill( 'Fio banka' );
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
	await expect( page.getByLabel( 'Account number' ) ).toHaveValue( ACCOUNT );

	const stripe = page.getByRole( 'tab', { name: /^Stripe/ } );
	await expect( stripe ).toContainText( 'Not configured' );
	await stripe.click();
	await expect(
		page.getByRole( 'button', { name: 'Connect to Stripe' } )
	).toBeVisible();
	await expectAccessible( page, [ '.dcz-shell', '#wpbody-content .wrap' ] );

	// Settings of another screen were not touched by this save.
	await page.goto( admin( 'settings' ) );
	await expect( page.getByLabel( 'Organization name' ) ).toHaveValue(
		'Spolek Naděje'
	);
} );

test( 'Stripe: a wrong key is refused before anything is sent to Stripe', async ( {
	page,
} ) => {
	await page.goto( admin( 'gateways' ) + '#gateway-stripe' );
	await page
		.getByLabel( 'Secret or restricted key' )
		.fill( 'pk_test_notasecretkey' );
	await expect( page.getByText( 'You have unsaved changes.' ) ).toBeHidden();
	await page.getByRole( 'button', { name: 'Connect to Stripe' } ).click();
	await expect(
		page.getByRole( 'alert' ).filter( {
			hasText: 'This is not a Stripe secret or restricted key.',
		} )
	).toBeVisible();
	await expect(
		page.getByRole( 'tab', { name: /^Stripe/ } )
	).toHaveAttribute( 'aria-selected', 'true' );
	await expect( page.getByLabel( 'Secret or restricted key' ) ).toHaveValue(
		''
	);
} );

test( 'Security and E-mails: tabs of their own, receipts on their own screen', async ( {
	page,
} ) => {
	await page.goto( admin( 'protection' ) );
	for ( const name of [
		'Protection against abuse',
		'Payment protection',
		'Privacy and data',
	] ) {
		await expect( page.getByRole( 'tab', { name } ) ).toBeVisible();
	}
	await page.getByRole( 'tab', { name: 'Privacy and data' } ).click();
	await expect(
		page.getByLabel( 'Delete all data on uninstall' )
	).toBeVisible();
	await expectAccessible( page, [ '.dcz-shell', '#wpbody-content .wrap' ] );

	await page.goto( admin( 'emails' ) );
	await expect(
		page.getByRole( 'tab', { name: 'Sender and look' } )
	).toHaveAttribute( 'aria-selected', 'true' );
	await expect( page.getByRole( 'tab' ) ).not.toHaveCount( 1 );

	await page.goto( admin( 'receipt-settings' ) );
	await expect( page.getByRole( 'tablist' ) ).toHaveCount( 0 );
	await expect(
		page.getByLabel( 'The recipient is eligible for the tax deduction' )
	).toBeVisible();
	await expect(
		page.getByRole( 'link', { name: 'Receipts', exact: true } ).last()
	).toHaveAttribute( 'aria-current', 'page' );
} );
