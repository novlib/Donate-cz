/**
 * Shared helpers of the end-to-end tests.
 */
import AxeBuilder from '@axe-core/playwright';
import { expect } from '@playwright/test';

/**
 * Synthetic donor of 02-donation.spec.mjs.
 */
export const DONOR = {
	first: 'Eva',
	last: 'Testovací',
	email: 'e2e-donor@example.org',
};

/**
 * Admin URL of a plugin screen.
 *
 * @param {string} page    Page slug without the prefix ('' = dashboard).
 * @param {string} [query] Extra query string.
 * @return {string} Path.
 */
export const admin = ( page, query = '' ) =>
	`/wp-admin/admin.php?page=donate-cz${ page ? '-' + page : '' }${
		query ? '&' + query : ''
	}`;

/**
 * Collects PHP notices and JavaScript errors of a page.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {string[]} Errors (filled while the test runs).
 */
export function watchErrors( page ) {
	const errors = [];
	page.on( 'pageerror', ( error ) => errors.push( error.message ) );
	page.on( 'console', ( message ) => {
		if ( message.type() === 'error' ) {
			errors.push( message.text() );
		}
	} );
	return errors;
}

/**
 * Asserts that the plugin's own markup has no serious accessibility issues
 * (axe-core, WCAG 2.1 A and AA). WordPress core markup around it is not
 * the plugin's to fix, so only the plugin's containers are checked.
 *
 * @param {import('@playwright/test').Page} page      Page.
 * @param {string[]}                        selectors Containers to check.
 */
export async function expectAccessible( page, selectors ) {
	let builder = new AxeBuilder( { page } ).withTags( [
		'wcag2a',
		'wcag2aa',
		'wcag21a',
		'wcag21aa',
	] );
	selectors.forEach( ( selector ) => {
		builder = builder.include( selector );
	} );
	const { violations } = await builder.analyze();
	const serious = violations
		.filter( ( v ) => [ 'serious', 'critical' ].includes( v.impact ) )
		.map(
			( v ) =>
				`${ v.id }: ${ v.help } (${ v.nodes
					.map( ( n ) => n.target.join( ' ' ) )
					.slice( 0, 3 )
					.join( ', ' ) })`
		);
	expect( serious, serious.join( '\n' ) ).toEqual( [] );
}
