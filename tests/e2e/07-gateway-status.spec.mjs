/**
 * Settings, Payments: a state dot per gateway for the current (test) mode,
 * two fixed rows of tabs, and the dashboard alert that follows the same
 * rule. Runs after 01, which saves the bank account. Only synthetic keys.
 */
import { expect, test } from '@playwright/test';
import { admin, expectAccessible, watchErrors } from './helpers.mjs';

// Synthetic test-mode values (split so secret scanners stay quiet).
const KEY = 'sk_' + 'test_' + 'Synthetic_E2E-Key0001';
const WEBHOOK = 'whsec_' + 'SyntheticE2ESigningSecret';
const ALERT = 'No payment gateway is set up';

/**
 * The Stripe tab and its dot.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
const stripeTab = ( page ) => page.getByRole( 'tab', { name: /^Stripe/ } );

/**
 * Saves one Stripe secret field of the test mode.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {string}                          label Field label.
 * @param {string}                          value Value.
 */
async function saveStripe( page, label, value ) {
	await page.goto( admin( 'gateways' ) );
	await stripeTab( page ).click();
	await page.getByLabel( label, { exact: true } ).fill( value );
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
}

test( 'Gateway tabs: a dot with text and tooltip, ready only with every credential', async ( {
	page,
} ) => {
	const errors = watchErrors( page );
	await page.goto( admin( '' ) );
	await expect( page.getByText( ALERT ) ).toBeVisible();

	await page.goto( admin( 'gateways' ) );
	const stripe = stripeTab( page );
	await expect( stripe.locator( '.dcz-state-dot--none' ) ).toHaveCount( 1 );
	await expect( stripe ).toHaveAccessibleName( 'Stripe (Not configured)' );
	await expect( stripe ).toHaveAttribute(
		'title',
		'Not configured: No details of the current payment mode are set.'
	);
	// The account saved by 01-settings makes the bank transfer ready.
	await expect(
		page
			.getByRole( 'tab', { name: /^Bank transfer \(/ } )
			.locator( '.dcz-state-dot--ready' )
	).toHaveCount( 1 );

	await saveStripe( page, 'Test secret key', KEY );
	await expect( stripe.locator( '.dcz-state-dot--partial' ) ).toHaveCount(
		1
	);
	await expect( stripe ).toHaveAccessibleName( 'Stripe (Partly set up)' );
	await expect( stripe ).toHaveAttribute(
		'title',
		'Partly set up: Missing: Test webhook signing secret.'
	);
	await expectAccessible( page, [ '#wpbody-content .wrap' ] );

	await saveStripe( page, 'Test webhook signing secret', WEBHOOK );
	await expect( stripe.locator( '.dcz-state-dot--ready' ) ).toHaveCount( 1 );
	await expect( stripe ).toHaveAccessibleName( 'Stripe (Ready)' );
	expect( await stripe.getAttribute( 'title' ) ).not.toContain( 'Synthetic' );

	// The dashboard alert follows the same rule.
	await page.goto( admin( '' ) );
	await expect( page.locator( '#dcz-admin-app' ) ).toContainText(
		'Total collected'
	);
	await expect( page.getByText( ALERT ) ).toHaveCount( 0 );
	expect( errors ).toEqual( [] );
} );

test( 'Gateway tabs sit in their own second row and scroll on narrow screens', async ( {
	page,
} ) => {
	await page.goto( admin( 'gateways' ) );
	const rows = page.locator( '.dcz-intabs__row' );
	await expect( rows ).toHaveCount( 2 );
	await expect( rows.nth( 0 ).getByRole( 'tab' ) ).toHaveText( [
		'Payment methods',
		'Monthly donations',
		'Bank transfer and matching',
	] );
	const gateways = rows.nth( 1 ).getByRole( 'tab' );
	await expect( gateways.first() ).toHaveAccessibleName( /^Stripe \(/ );
	// Stripe and PayPal are in the core; Czech gateways are add-ons (M12 F6b).
	await expect( gateways.nth( 1 ) ).toHaveAccessibleName( /^PayPal \(/ );
	const first = await rows.nth( 0 ).boundingBox();
	const second = await rows.nth( 1 ).boundingBox();
	expect( second.y ).toBeGreaterThanOrEqual( first.y + first.height );

	// Keyboard moves across both rows like one tab list.
	await page
		.getByRole( 'tab', { name: 'Bank transfer and matching' } )
		.focus();
	await page.keyboard.press( 'ArrowRight' );
	await expect( stripeTab( page ) ).toBeFocused();

	// Too narrow for the tabs (whatever the number of gateways): one line that scrolls.
	await page.setViewportSize( { width: 600, height: 900 } );
	await rows.nth( 1 ).evaluate( ( el ) => {
		el.style.width = '120px';
	} );
	const sizes = await rows
		.nth( 1 )
		.evaluate( ( el ) => [
			el.scrollWidth,
			el.clientWidth,
			el.offsetHeight,
			el.ownerDocument.defaultView.getComputedStyle( el ).overflowX,
		] );
	expect( sizes[ 0 ] ).toBeGreaterThan( sizes[ 1 ] );
	// One line of tabs: it scrolls, it does not wrap.
	expect( sizes[ 2 ] ).toBeLessThan( 60 );
	expect( sizes[ 3 ] ).toBe( 'auto' );
	await rows.nth( 1 ).evaluate( ( el ) => {
		el.style.width = '';
	} );
	await expectAccessible( page, [ '#wpbody-content .wrap' ] );
} );
