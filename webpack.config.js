/**
 * Build of the administration app (M11, OPEN-QUESTIONS 145 and 146).
 *
 * WordPress 6.4 provides React 18, wp-i18n and wp-api-fetch, but not the
 * react-jsx-runtime script (added in 6.6), so the JSX runtime is bundled:
 * src/admin/jsx-runtime.js, which creates elements with WordPress's own
 * React instead of a copy of React's runtime (Plugin Check
 * inlined_react_jsx_runtime).
 * Output goes to assets/app/ (not committed; built in CI and in the ZIP).
 */
const path = require( 'path' );
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const DependencyExtractionWebpackPlugin = require( '@wordpress/dependency-extraction-webpack-plugin' );

const BUNDLED = [ 'react/jsx-runtime', 'react/jsx-dev-runtime' ];

/**
 * Every PHP file of the plugin starts with the ABSPATH guard and every
 * folder has an index.php (CLAUDE.md, Plugin Check).
 */
class GuardPhpFilesPlugin {
	apply( compiler ) {
		const { Compilation, sources } = compiler.webpack;
		compiler.hooks.thisCompilation.tap(
			'GuardPhpFiles',
			( compilation ) => {
				compilation.hooks.processAssets.tap(
					{
						name: 'GuardPhpFiles',
						stage: Compilation.PROCESS_ASSETS_STAGE_REPORT,
					},
					( assets ) => {
						for ( const name of Object.keys( assets ) ) {
							if ( name.endsWith( '.asset.php' ) ) {
								const code = assets[ name ].source().toString();
								compilation.updateAsset(
									name,
									new sources.RawSource(
										code.replace(
											/^<\?php\s*/,
											"<?php\ndefined( 'ABSPATH' ) || exit;\n"
										)
									)
								);
							}
						}
						compilation.emitAsset(
							'index.php',
							new sources.RawSource(
								'<?php\n// Silence is golden.\n'
							)
						);
					}
				);
			}
		);
	}
}

module.exports = {
	...defaultConfig,
	entry: {
		admin: path.resolve( __dirname, 'src/admin/index.js' ),
	},
	resolve: {
		...defaultConfig.resolve,
		alias: {
			...( defaultConfig.resolve?.alias || {} ),
			'react/jsx-runtime$': path.resolve(
				__dirname,
				'src/admin/jsx-runtime.js'
			),
			'react/jsx-dev-runtime$': path.resolve(
				__dirname,
				'src/admin/jsx-runtime.js'
			),
		},
	},
	output: {
		...defaultConfig.output,
		path: path.resolve( __dirname, 'assets/app' ),
		clean: true,
	},
	plugins: [
		...defaultConfig.plugins.filter(
			( plugin ) =>
				! ( plugin instanceof DependencyExtractionWebpackPlugin ) &&
				plugin.constructor.name !== 'CopyPlugin'
		),
		new DependencyExtractionWebpackPlugin( {
			requestToExternal( request ) {
				return BUNDLED.includes( request ) ? false : undefined;
			},
		} ),
		new GuardPhpFilesPlugin(),
	],
};
