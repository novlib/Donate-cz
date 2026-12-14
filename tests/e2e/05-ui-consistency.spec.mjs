/**
 * One header and one name everywhere: the campaign status follows the post
 * status, the first menu item is called Dashboard, and the test mode badge
 * sits in the top-right corner of the plugin header on every plugin screen.
 * Runs after 02/03, which leave one paid 1 000 Kč test donation.
 */
import { expect, test } from '@playwright/test';
import { admin, expectAccessible, watchErrors } from './helpers.mjs';

const CAMPAIGNS = '/wp-admin/edit.php?post_type=dcz_campaign';

const SCREENS = [
	[ 'Dashboard', admin( '' ) ],
	[ 'Donations', admin( 'donations' ) ],
	[ 'Donations', admin( 'subscriptions' ) ],
	[ 'Donors', admin( 'donors' ) ],
	// Fio – Bank transfer lives under Settings → Payments (OPEN-QUESTIONS 181).
	[ 'Settings', admin( 'bank' ) ],
	// Pages without a menu item must still open (no "not allowed" screen).
	[ 'Settings', admin( 'addons' ) ],
	[ 'Settings', admin( 'receipt-template' ) ],
	[ 'Receipts', admin( 'receipts' ) ],
	[ 'Reports', admin( 'reports' ) ],
	[ 'Settings', admin( 'settings' ) ],
	[ 'Settings', admin( 'gateways' ) ],
	[ 'Tools', admin( 'tools' ) ],
	[ 'Campaigns', CAMPAIGNS ],
	[ 'Campaigns', '/wp-admin/post-new.php?post_type=dcz_campaign' ],
	[ 'Campaigns', '/wp-admin/post.php?post=CAMPAIGN&action=edit' ],
];

test( 'Campaigns: the status column shows the post status, totals are wired', async ( {
	page,
} ) => {
	const errors = watchErrors( page );
	await page.goto( CAMPAIGNS );
	const row = page
		.getByRole( 'row' )
		.filter( { hasText: 'Nová střecha klubovny' } );
	await expect( row.locator( 'td.column-dcz_status' ) ).toHaveText(
		'Published'
	);
	await expect( row.locator( 'td.column-dcz_fundraising' ) ).toHaveText(
		'Accepting donations'
	);
	await expect( row.locator( 'td.column-dcz_raised' ) ).toContainText(
		'1 000'
	);
	await expect( row.locator( 'td.column-dcz_donations' ) ).toHaveText( '1' );
	await expect( page.locator( 'thead th#dcz_status' ) ).toHaveText(
		'Status'
	);
	await expect( page.locator( 'thead th#dcz_fundraising' ) ).toHaveText(
		'Fundraising'
	);

	// Quick Edit and the list agree.
	await row.hover();
	await row.getByRole( 'button', { name: /quick edit/i } ).click();
	await expect(
		page.locator( 'tr.inline-editor select[name="_status"]' )
	).toHaveValue( 'publish' );
	await page.keyboard.press( 'Escape' );
	expect( errors ).toEqual( [] );
} );

test( 'The first menu item is called Dashboard, in the sidebar and the header', async ( {
	page,
} ) => {
	await page.goto( admin( 'donations' ) );
	const sidebar = page.locator( '#toplevel_page_donate-cz .wp-submenu' );
	await expect(
		sidebar.getByRole( 'link', { name: 'Dashboard', exact: true } )
	).toHaveAttribute( 'href', /page=donate-cz$/ );
	await expect( sidebar ).not.toContainText( 'Overview' );
	// Dashboard first, above Campaigns, and the default screen of the menu.
	await expect(
		sidebar.locator( 'li:not(.wp-submenu-head) a' ).first()
	).toHaveText( 'Dashboard' );
	await expect(
		sidebar.locator( 'li:not(.wp-submenu-head) a' ).nth( 1 )
	).toHaveText( 'Campaigns' );
	await expect(
		page.locator( '#toplevel_page_donate-cz > a.menu-top' )
	).toHaveAttribute( 'href', /page=donate-cz$/ );
	await expect(
		page
			.getByRole( 'navigation', { name: 'Donate CZ sections' } )
			.getByRole( 'link' )
			.first()
	).toHaveText( 'Dashboard' );
	await page.goto( admin( '' ) );
	await expect( page ).toHaveTitle( /^Dashboard/ );
} );

for ( const [ tab, path ] of SCREENS ) {
	test( `Test mode badge top-right on ${ path }`, async ( { page } ) => {
		const errors = watchErrors( page );
		if ( path.includes( 'CAMPAIGN' ) ) {
			await page.goto( CAMPAIGNS );
			const href = await page
				.getByRole( 'link', {
					name: 'Nová střecha klubovny',
					exact: true,
				} )
				.first()
				.getAttribute( 'href' );
			await page.goto( href );
		} else {
			await page.goto( path );
		}
		if ( path.includes( 'post' ) && ! path.includes( 'edit.php' ) ) {
			// Close the block editor's welcome guide (a modal over everything).
			await page.locator( '.edit-post-layout' ).waitFor();
			await page.keyboard.press( 'Escape' );
			await expect( page.getByRole( 'dialog' ) ).toHaveCount( 0 );
		}
		const top = page.locator( '.dcz-shell__top' );
		const badge = top.locator( '.dcz-shell__mode' );
		await expect( badge ).toHaveText( 'Test mode' );
		await expect( badge ).toHaveAttribute(
			'href',
			/page=donate-cz-settings#organization$/
		);
		await expect( page.locator( '.dcz-shell__mode' ) ).toHaveCount( 1 );
		// The same look everywhere (older screens also load admin.css).
		await expect( badge ).toHaveCSS( 'display', 'flex' ); // A grid item: inline-flex computes to flex.;
		await expect( badge ).toHaveCSS(
			'background-color',
			'rgb(255, 244, 224)'
		);
		await expect( badge ).toHaveCSS( 'color', 'rgb(138, 75, 0)' );
		await expect(
			top.getByRole( 'link', { name: tab, exact: true } )
		).toHaveAttribute( 'aria-current', 'page' );
		await expect( top.locator( '[aria-current="page"]' ) ).toHaveCount( 1 );

		// Right edge of the header, on the row of the tabs.
		const box = await badge.boundingBox();
		const bar = await top.boundingBox();
		const tabs = await top.locator( '.dcz-tabs' ).boundingBox();
		expect( bar.x + bar.width - ( box.x + box.width ) ).toBeLessThan( 40 );
		expect(
			Math.abs( box.y + box.height / 2 - ( tabs.y + tabs.height / 2 ) )
		).toBeLessThan( 6 );
		// Not covered by anything (the block editor is a fixed layer).
		const onTop = await badge.evaluate( ( el ) => {
			const r = el.getBoundingClientRect();
			const hit = document.elementFromPoint(
				r.x + r.width / 2,
				r.y + r.height / 2
			);
			return el.contains( hit );
		} );
		expect( onTop ).toBe( true );
		await expectAccessible( page, [ '.dcz-shell' ] );
		expect( errors ).toEqual( [] );
	} );
}

test( 'Narrow screen: the badge wraps under the tabs', async ( { page } ) => {
	await page.setViewportSize( { width: 600, height: 900 } );
	await page.goto( admin( 'donations' ) );
	const top = page.locator( '.dcz-shell__top' );
	const badge = await top.locator( '.dcz-shell__mode' ).boundingBox();
	const tabs = await top.locator( '.dcz-tabs' ).boundingBox();
	expect( badge.y ).toBeGreaterThanOrEqual( tabs.y + tabs.height );
} );

test( 'The badge opens the payment mode setting', async ( { page } ) => {
	await page.goto( admin( 'reports' ) );
	await page.locator( '.dcz-shell__mode' ).click();
	await expect( page ).toHaveURL( /page=donate-cz-settings#organization$/ );
	await expect( page.getByLabel( 'Payment mode' ).first() ).toBeVisible();
} );
