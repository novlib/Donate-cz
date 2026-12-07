/**
 * Screenshots for the documentation (docs/screens), taken only when
 * DCZ_E2E_SCREENSHOTS names the output folder. CI takes them after the
 * other tests, with the administrator's language set to Czech, so the
 * pictures show the synthetic data of these tests only.
 */
import { expect, test } from '@playwright/test';
import { join } from 'node:path';
import { admin } from './helpers.mjs';

const OUT = process.env.DCZ_E2E_SCREENSHOTS || '';

test.skip( ! OUT, 'Screenshots only when DCZ_E2E_SCREENSHOTS is set.' );

const SCREENS = [
	[ 'dashboard', admin( '' ) ],
	[ 'donations', admin( 'donations' ) ],
	[ 'subscriptions', admin( 'subscriptions' ) ],
	[ 'donors', admin( 'donors' ) ],
	[ 'campaigns', '/wp-admin/edit.php?post_type=dcz_campaign' ],
	[ 'campaign-new', '/wp-admin/post-new.php?post_type=dcz_campaign' ],
	[ 'settings-general', admin( 'settings' ) ],
	[ 'settings-payments-stripe', admin( 'gateways' ) + '#gateway-stripe' ],
	[ 'settings-emails', admin( 'emails' ) + '#donor' ],
	[ 'settings-security', admin( 'protection' ) ],
	[ 'tools', admin( 'tools' ) ],
];

for ( const [ name, path ] of SCREENS ) {
	test( `screenshot ${ name }`, async ( { page } ) => {
		await page.goto( path );
		await expect( page.locator( '.dcz-shell' ) ).toBeVisible();
		// Wait until the app has loaded its data (no busy table or loading text).
		await expect( page.locator( '[aria-busy="true"]' ) ).toHaveCount( 0 );
		if ( 'campaign-new' === name ) {
			// The block editor's welcome guide would cover the screen.
			await page.locator( '.edit-post-layout' ).waitFor();
			await page.keyboard.press( 'Escape' );
			await expect( page.getByRole( 'dialog' ) ).toHaveCount( 0 );
		}
		if ( 'dashboard' === name ) {
			await expect( page.locator( '.dcz-tile' ).first() ).toBeVisible();
		}
		await page.screenshot( { path: join( OUT, `${ name }.png` ) } );
	} );
}

test( 'screenshot tools-encryption-key', async ( { page } ) => {
	await page.goto( admin( 'tools' ) );
	await page.locator( '#dcz-keygen-button' ).click();
	const field = page.locator( '#dcz-key-line' );
	await expect( field ).toBeFocused();
	await page
		.locator( '#dcz-keygen-button' )
		.evaluate( ( el ) => el.closest( 'tr' ).scrollIntoView() );
	// A key in the documentation would invite copying it to every site; the
	// rows below show paths of the machine that took the picture.
	await page.screenshot( {
		path: join( OUT, 'tools-encryption-key.png' ),
		mask: [ field, page.locator( 'tr:has(#dcz-keygen-button) ~ tr td' ) ],
		maskColor: '#e5e7eb',
	} );
} );

test.describe( 'donation form', () => {
	test.use( { storageState: { cookies: [], origins: [] } } );
	test( 'screenshot donation-form', async ( { page } ) => {
		await page.goto( process.env.DCZ_E2E_FORM_PATH || '/e2e-darovat/' );
		const form = page.locator( '[data-dcz-form]' );
		await expect( form ).toBeVisible();
		await form.screenshot( { path: join( OUT, 'donation-form.png' ) } );
	} );
} );
