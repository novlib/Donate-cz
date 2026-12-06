/**
 * Tools, System status: the format of DCZ_ENCRYPTION_KEY and a ready line
 * for wp-config.php while the constant is missing (the test site has none).
 */
import { expect, test } from '@playwright/test';
import { admin, expectAccessible, watchErrors } from './helpers.mjs';

const LINE = /^define\( 'DCZ_ENCRYPTION_KEY', '[0-9a-f]{64}' \);$/;

test( 'System status describes the key and offers a new line for wp-config.php', async ( {
	page,
} ) => {
	const errors = watchErrors( page );
	await page.goto( admin( 'tools' ) );
	await expect(
		page.getByRole( 'row' ).filter( { hasText: 'Secret encryption' } )
	).toContainText( '64 hexadecimal characters' );

	const field = page.getByRole( 'textbox', {
		name: 'Line for wp-config.php',
	} );
	await expect( field ).toHaveValue( LINE );
	await expect( field ).toHaveAttribute( 'readonly', '' );
	const first = await field.inputValue();

	await page.reload();
	await expect( field ).toHaveValue( LINE );
	expect( await field.inputValue() ).not.toBe( first );

	await expect( page.getByRole( 'button', { name: 'Copy' } ) ).toBeVisible();
	await expectAccessible( page, [ '#wpbody-content .wrap' ] );
	expect( errors ).toEqual( [] );
} );

test( 'System status names the receipts folder it found', async ( {
	page,
} ) => {
	await page.goto( admin( 'tools' ) );
	const row = page
		.getByRole( 'row' )
		.filter( { hasText: 'Receipts folder' } );
	// The e2e site has no DCZ_RECEIPTS_DIR: the uploads folder is in use.
	await expect( row ).toContainText(
		'DCZ_RECEIPTS_DIR is not set in wp-config.php (PHP does not see the constant)'
	);
	await expect( row ).toContainText(
		'wp-content/uploads/donate-cz/private/receipts'
	);
} );

test( 'System status shows the updater and a button to check now', async ( {
	page,
} ) => {
	await page.goto( admin( 'tools' ) );
	const row = page.getByRole( 'row' ).filter( { hasText: /^Updates/ } );
	await expect( row ).toHaveCount( 1 );
	// Opening the page sends no request: a fresh site has not checked yet.
	await expect( row ).toContainText( /No check recorded yet\.|Last check:/ );
	await expect( row ).toContainText( 'Signature' );
	await expect(
		page.getByRole( 'button', { name: 'Check for updates now' } )
	).toBeVisible();
} );
