/**
 * Logs the administrator in once and stores the cookies for all tests.
 */
import { chromium } from '@playwright/test';
import { mkdir } from 'node:fs/promises';

/**
 * @param {import('@playwright/test').FullConfig} config Configuration.
 */
export default async function globalSetup( config ) {
	const { baseURL, storageState } = config.projects[ 0 ].use;
	const user = process.env.DCZ_E2E_USER;
	const password = process.env.DCZ_E2E_PASSWORD;
	if ( ! user || ! password ) {
		throw new Error( 'Set DCZ_E2E_USER and DCZ_E2E_PASSWORD.' );
	}
	await mkdir( 'playwright/.auth', { recursive: true } );
	const browser = await chromium.launch();
	const page = await browser.newPage( { baseURL } );
	await page.goto( '/wp-login.php' );
	await page.fill( '#user_login', user );
	await page.fill( '#user_pass', password );
	await Promise.all( [
		page.waitForURL( /wp-admin/ ),
		page.click( '#wp-submit' ),
	] );
	await page.context().storageState( { path: storageState } );
	await browser.close();
}
