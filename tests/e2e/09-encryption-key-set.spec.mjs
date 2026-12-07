/**
 * DCZ_ENCRYPTION_KEY defined in wp-config.php: no generator, only the note
 * that the key is set and what changing it means. Runs only when
 * DCZ_E2E_KEY_SET is set; CI defines the constant on the test site first.
 */
import { expect, test } from '@playwright/test';
import { admin } from './helpers.mjs';

test.skip(
	! process.env.DCZ_E2E_KEY_SET,
	'Only on a site with DCZ_ENCRYPTION_KEY (DCZ_E2E_KEY_SET).'
);

test( 'System status shows that the key is set and offers no generator', async ( {
	page,
} ) => {
	await page.goto( admin( 'tools' ) );
	const row = page
		.getByRole( 'row' )
		.filter( { hasText: 'Secret encryption' } );
	await expect( row ).toContainText(
		'An additional key is set in wp-config.php.'
	);
	await expect(
		page.getByRole( 'button', { name: 'Generate key' } )
	).toHaveCount( 0 );
	await expect( page.locator( '#dcz-keygen' ) ).toHaveCount( 0 );
	await expect( page.locator( '#dcz-key-line' ) ).toHaveCount( 0 );
	await expect(
		page.getByText( 'DCZ_ENCRYPTION_KEY is set in wp-config.php.' )
	).toBeVisible();
	await expect(
		page.getByText( 'entering the saved gateway secrets again' )
	).toBeVisible();
} );

test( 'Settings, Security shows that the key is set and links to no generator', async ( {
	page,
} ) => {
	await page.goto( admin( 'protection' ) );
	await expect(
		page.getByText( 'DCZ_ENCRYPTION_KEY is set in wp-config.php.' )
	).toBeVisible();
	await expect(
		page.getByText( 'entering the saved gateway secrets again' )
	).toBeVisible();
	await expect(
		page.getByRole( 'link', { name: 'Generate a key in System status' } )
	).toHaveCount( 0 );
} );
