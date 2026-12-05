// Unit and component tests of the administration app (wp-scripts test-unit-js).
import { defineConfig } from 'vitest/config';

export default defineConfig( {
	oxc: {
		include: /\.[jt]sx?$/,
		exclude: [],
		lang: 'jsx',
		jsx: { runtime: 'automatic' },
	},
	test: {
		environment: 'jsdom',
		include: [ 'tests/js/**/*.test.js' ],
		globals: false,
	},
} );
