/**
 * Tools, System status: the format of DCZ_ENCRYPTION_KEY and the key
 * generator in the browser while the constant is missing (the test site has
 * none; 09-encryption-key-set.spec.mjs covers a site with the constant).
 */
import { expect, test } from '@playwright/test';
import { admin, expectAccessible, watchErrors } from './helpers.mjs';

const LINE = /^define\( 'DCZ_ENCRYPTION_KEY', '[0-9a-f]{64}' \);$/;

const KEY_SET = !! process.env.DCZ_E2E_KEY_SET;

test( 'System status generates the key in the browser, sends and keeps nothing', async ( {
	page,
	context,
} ) => {
	test.skip( KEY_SET, 'The constant is defined on this run.' );
	await context.grantPermissions( [ 'clipboard-read', 'clipboard-write' ] );
	const errors = watchErrors( page );
	await page.goto( admin( 'tools' ) );
	const row = page
		.getByRole( 'row' )
		.filter( { hasText: 'Secret encryption' } );
	await expect( row ).toContainText( '64 hexadecimal characters' );

	const field = page.getByRole( 'textbox', {
		name: 'Line for wp-config.php',
	} );
	await expect( field ).toBeHidden();
	const insecure = page.getByText( 'This page is not loaded over HTTPS.' );
	if ( page.url().startsWith( 'https:' ) ) {
		await expect( insecure ).toBeHidden();
	} else {
		await expect( insecure ).toBeVisible();
	}

	const requests = [];
	page.on( 'request', ( request ) =>
		requests.push( {
			text: request.url() + ' ' + ( request.postData() || '' ),
			// WordPress may still fetch a static file late (wp-emoji).
			asset:
				request.method() === 'GET' &&
				[ 'script', 'stylesheet', 'image', 'font' ].includes(
					request.resourceType()
				),
		} )
	);

	// Keyboard: the button in the row, then the focus is on the new line.
	const generate = row.getByRole( 'button', { name: 'Generate key' } );
	await generate.focus();
	await page.keyboard.press( 'Enter' );
	await expect( field ).toBeFocused();
	await expect( field ).toHaveValue( LINE );
	await expect( field ).toHaveAttribute( 'readonly', '' );
	await expect( page.getByRole( 'status' ) ).toHaveText(
		/A new key was generated\./
	);
	const first = await field.inputValue();

	await page.getByRole( 'button', { name: 'Generate another key' } ).click();
	await expect( field ).toHaveValue( LINE );
	expect( await field.inputValue() ).not.toBe( first );
	const second = await field.inputValue();

	await page.getByRole( 'button', { name: 'Copy', exact: true } ).click();
	await expect( page.getByRole( 'status' ) ).toHaveText( 'Copied' );
	expect( await page.evaluate( () => navigator.clipboard.readText() ) ).toBe(
		second
	);

	await expectAccessible( page, [ '#wpbody-content .wrap' ] );
	const key = /'([0-9a-f]{64})'/.exec( second )[ 1 ];
	const firstKey = /'([0-9a-f]{64})'/.exec( first )[ 1 ];
	// Only the WordPress Heartbeat (every 60 s) and static files may load
	// meanwhile, never with a key.
	for ( const request of requests ) {
		if ( ! request.asset ) {
			expect( request.text ).toMatch(
				/admin-ajax\.php .*action=heartbeat/
			);
		}
		expect( request.text ).not.toContain( key );
		expect( request.text ).not.toContain( firstKey );
	}
	const stored = await page.evaluate(
		() =>
			JSON.stringify( { ...window.localStorage } ) +
			JSON.stringify( { ...window.sessionStorage } ) +
			document.cookie
	);
	expect( stored ).not.toContain( key );

	// Gone after leaving the page, also when it comes back from the cache.
	await page.goto( admin( 'settings' ) );
	await page.goBack();
	const line = page.locator( '#dcz-key-line' );
	await expect( line ).toHaveValue( '' );
	await expect( line ).toBeHidden();
	expect( errors ).toEqual( [] );
} );

test( 'Settings, Security links to the generator while the key is missing', async ( {
	page,
} ) => {
	test.skip( KEY_SET, 'The constant is defined on this run.' );
	await page.goto( admin( 'protection' ) );
	await expect(
		page.getByText( 'DCZ_ENCRYPTION_KEY is not set' )
	).toBeVisible();
	await page
		.getByRole( 'link', { name: 'Generate a key in System status' } )
		.click();
	await expect( page ).toHaveURL( /page=donate-cz-tools#dcz-keygen$/ );
	await expect(
		page.getByRole( 'button', { name: 'Generate key' } )
	).toBeVisible();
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
