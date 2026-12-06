/**
 * End-to-end tests of the administration and the donation form (M11d).
 *
 * They run against a real WordPress with the plugin installed from the
 * release ZIP (CI job "e2e"): DCZ_E2E_URL, DCZ_E2E_USER and
 * DCZ_E2E_PASSWORD point to it. The tests share one site, so they run in
 * order (file names) with one worker.
 */
import { defineConfig, devices } from '@playwright/test';

export default defineConfig( {
	testDir: 'tests/e2e',
	testMatch: '*.spec.mjs',
	fullyParallel: false,
	workers: 1,
	retries: 0,
	forbidOnly: !! process.env.CI,
	timeout: 60_000,
	// The PHP built-in server answers one request at a time.
	expect: { timeout: 15_000 },
	reporter: process.env.CI ? [ [ 'list' ], [ 'github' ] ] : 'list',
	outputDir: 'test-results',
	globalSetup: './tests/e2e/global-setup.mjs',
	use: {
		baseURL: process.env.DCZ_E2E_URL || 'http://127.0.0.1:8080',
		storageState: 'playwright/.auth/admin.json',
		locale: 'en-US',
		timezoneId: 'Europe/Prague',
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
	},
	projects: [
		{
			name: 'chromium',
			use: {
				...devices[ 'Desktop Chrome' ],
				viewport: { width: 1440, height: 900 },
			},
		},
	],
} );
