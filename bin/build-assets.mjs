/**
 * Minifies the front-end assets with esbuild (OPEN-QUESTIONS 125).
 *
 *   node bin/build-assets.mjs          writes assets/{js,css}/*.min.{js,css}
 *   node bin/build-assets.mjs --check  fails if a committed .min file is stale
 *
 * Each file is transformed on its own (no bundling): the sources are plain
 * scripts using the WordPress globals. The minified files are committed,
 * the plugin loads them unless SCRIPT_DEBUG is on.
 *
 * @package DonateCZ
 */

import { transform } from 'esbuild';
import { readdir, readFile, writeFile } from 'node:fs/promises';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join( dirname( fileURLToPath( import.meta.url ) ), '..' );
const check = process.argv.includes( '--check' );
const banner = '/*! Donate CZ | GPL-2.0-or-later | source: %s */';
const targets = {
	js: { loader: 'js', target: [ 'es2019' ] },
	css: { loader: 'css', target: [ 'chrome100', 'firefox100', 'safari15' ] },
};

let stale = 0;
for ( const [ dir, options ] of Object.entries( targets ) ) {
	const folder = join( root, 'assets', dir );
	const files = ( await readdir( folder ) )
		.filter( ( name ) => name.endsWith( '.' + dir ) && ! name.endsWith( '.min.' + dir ) )
		.sort();
	for ( const name of files ) {
		const source = ( await readFile( join( folder, name ), 'utf8' ) ).replace( /\r\n/g, '\n' );
		const result = await transform( source, {
			...options,
			minify: true,
			legalComments: 'none',
			charset: 'utf8',
			banner: banner.replace( '%s', name ),
		} );
		const output = result.code.endsWith( '\n' ) ? result.code : result.code + '\n';
		const target = join( folder, name.replace( new RegExp( '\\.' + dir + '$' ), '.min.' + dir ) );
		if ( check ) {
			let current = '';
			try {
				current = ( await readFile( target, 'utf8' ) ).replace( /\r\n/g, '\n' );
			} catch {
				current = '';
			}
			if ( current !== output ) {
				stale++;
				console.error( `Stale or missing: assets/${ dir }/${ name } -> run "npm run build".` );
			}
		} else {
			await writeFile( target, output );
			console.log( `assets/${ dir }/${ name } -> ${ output.length } B` );
		}
	}
}
if ( stale > 0 ) {
	process.exit( 1 );
}
