/**
 * Settings, E-mails: three tabs (sender and look, donors, administrators),
 * a drop-down that shows one e-mail editor, clickable tags, preview and
 * test per e-mail, and the chosen e-mail kept after saving.
 */
import { expect, test } from '@playwright/test';
import { admin, expectAccessible, watchErrors } from './helpers.mjs';

test( 'E-mails: three tabs and one editor chosen from a drop-down', async ( {
	page,
} ) => {
	const errors = watchErrors( page );
	await page.goto( admin( 'emails' ) );
	await expect( page.getByRole( 'tab' ) ).toHaveText( [
		'Sender and look',
		'E-mails to donors',
		'E-mails to administrators',
	] );
	await expect( page.getByLabel( 'Sender name' ) ).toBeVisible();

	await page.getByRole( 'tab', { name: 'E-mails to donors' } ).click();
	const pick = page.getByLabel( 'E-mail to edit' ).first();
	await expect( page.locator( '.dcz-email:visible' ) ).toHaveCount( 1 );
	await pick.selectOption( 'donor_receipt' );
	const editor = page.locator( '[data-dcz-email="donor_receipt"]' );
	await expect( editor ).toBeVisible();
	await expect( page.locator( '.dcz-email:visible' ) ).toHaveCount( 1 );
	await expect( editor ).toContainText( 'Default text' );
	await expectAccessible( page, [ '#wpbody-content .wrap' ] );

	// A tag goes where the cursor is.
	const subject = editor.getByLabel( 'Subject' );
	await subject.fill( 'Potvrzení ' );
	const body = editor.getByLabel( 'Text', { exact: true } );
	await body.fill( 'Dobrý den, ' );
	await editor
		.getByRole( 'button', { name: '{receipt_number}', exact: true } )
		.click();
	await expect( body ).toHaveValue( 'Dobrý den, {receipt_number}' );
	await expect(
		page.getByRole( 'tab', { name: 'E-mails to donors' } )
	).toHaveClass( /dcz-intabs__tab--dirty/ );

	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
	// Same tab and e-mail after saving.
	await expect(
		page.getByRole( 'tab', { name: 'E-mails to donors' } )
	).toHaveAttribute( 'aria-selected', 'true' );
	await expect( editor ).toBeVisible();
	await expect( editor ).toContainText( 'Custom text' );
	await expect( editor.getByLabel( 'Text', { exact: true } ) ).toHaveValue(
		'Dobrý den, {receipt_number}'
	);

	// Preview of this e-mail in a new tab, with sample data.
	const [ preview ] = await Promise.all( [
		page.waitForEvent( 'popup' ),
		editor.getByRole( 'button', { name: 'Preview' } ).click(),
	] );
	await expect( preview.locator( 'body' ) ).toContainText( 'Dobrý den,' );
	expect( preview.url() ).toContain( 'template=donor_receipt' );
	await preview.close();

	// Back to the default text.
	await editor
		.getByRole( 'button', { name: 'Restore the default text' } )
		.click();
	await expect( editor.getByLabel( 'Subject' ) ).toHaveValue( '' );
	await expect( editor.getByLabel( 'Text', { exact: true } ) ).toHaveValue(
		''
	);
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
	await expect( editor ).toContainText( 'Default text' );

	// Administrators: their own drop-down and the recipients field.
	await page
		.getByRole( 'tab', { name: 'E-mails to administrators' } )
		.click();
	await expect(
		page.getByLabel( 'Administrator notifications to' )
	).toBeVisible();
	await page
		.locator( '#dcz-email-pick-admin' )
		.selectOption( 'admin_security_alert' );
	await expect(
		page.locator( '[data-dcz-email="admin_security_alert"]' )
	).toContainText( 'Always sent' );
	await expectAccessible( page, [ '#wpbody-content .wrap' ] );
	expect( errors ).toEqual( [] );
} );
