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
