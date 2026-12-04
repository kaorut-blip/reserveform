#!/usr/bin/env node
/**
 * Builds the ZIP file to install the plugin (no dependencies; Node 18+ and git).
 *
 *   node bin/build-zip.mjs          Writes dist/simple-event-booking-<version>.zip from the last commit.
 *   node bin/build-zip.mjs --check  Only checks what the ZIP would contain (used by CI).
 *
 * Never zip the working folder itself: it holds build/ (test copies of WordPress) and vendor/
 * (development tools). The ZIP has the committed files only (git archive), without the paths marked
 * export-ignore in .gitattributes (tests, development settings, documents).
 */

import { execFileSync } from 'node:child_process';
import { mkdirSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = join( dirname( fileURLToPath( import.meta.url ) ), '..' );
const SLUG = 'simple-event-booking';
const MAX_BYTES = 5 * 1024 * 1024;

// Files the plugin cannot work without.
const REQUIRED = [
	`${ SLUG }.php`,
	'uninstall.php',
	'includes/seb-find-conflicts.php',
	'includes/class-seb-data-registry.php',
	`languages/${ SLUG }-ja.mo`,
];

// Paths that must not be in the ZIP.
const FORBIDDEN = [ 'build/', 'vendor/', 'node_modules/', 'dist/', 'tests/', 'bin/', 'docs/', '.github/', '.gemini/', '.git', 'composer.', 'phpcs.xml', 'phpunit.xml', 'AGENTS.md', 'CLAUDE.md', 'GEMINI.md', 'README.md', '.env' ];

const git = ( args, options = {} ) => execFileSync( 'git', args, { cwd: ROOT, maxBuffer: 256 * 1024 * 1024, ...options } );

/**
 * Names and sizes of the files in a tar archive (as git archive writes it).
 *
 * @param {Buffer} tar Archive.
 * @return {{name: string, size: number}[]}
 */
function tarFiles( tar ) {
	const files = [];
	let longName = '';
	for ( let offset = 0; offset + 512 <= tar.length; ) {
		const header = tar.subarray( offset, offset + 512 );
		if ( header.every( ( byte ) => 0 === byte ) ) {
			break;
		}
		const text = ( start, length ) => header.subarray( start, start + length ).toString( 'utf8' ).replace( /\0.*$/s, '' );
		const size = parseInt( text( 124, 12 ).trim() || '0', 8 );
		const type = text( 156, 1 );
		const body = tar.subarray( offset + 512, offset + 512 + size );
		offset += 512 + Math.ceil( size / 512 ) * 512;

		if ( 'x' === type ) {
			// PAX header: a long path is given as "<length> path=<path>\n".
			const match = /\d+ path=([^\n]*)\n/.exec( body.toString( 'utf8' ) );
			longName = match ? match[ 1 ] : '';
			continue;
		}
		if ( 'g' === type ) {
			continue;
		}
		const prefix = text( 345, 155 );
		const name = longName || ( prefix ? `${ prefix }/${ text( 0, 100 ) }` : text( 0, 100 ) );
		longName = '';
		if ( '0' === type || '' === type ) {
			files.push( { name, size } );
		}
	}

	return files;
}

const check = process.argv.includes( '--check' );
const files = tarFiles( git( [ 'archive', '--format=tar', 'HEAD' ] ) );
const names = files.map( ( file ) => file.name );
const bytes = files.reduce( ( sum, file ) => sum + file.size, 0 );
const problems = [];

for ( const name of REQUIRED ) {
	if ( ! names.includes( name ) ) {
		problems.push( `missing: ${ name }` );
	}
}
for ( const name of names ) {
	if ( FORBIDDEN.some( ( path ) => name.startsWith( path ) ) ) {
		problems.push( `must not be included: ${ name }` );
	}
}
if ( bytes > MAX_BYTES ) {
	problems.push( `too large: ${ bytes } bytes (limit ${ MAX_BYTES })` );
}

if ( problems.length > 0 ) {
	console.error( problems.join( '\n' ) );
	console.error( 'Fix .gitattributes (export-ignore) or commit the missing files.' );
	process.exit( 1 );
}

console.log( `${ files.length } files, ${ ( bytes / 1024 ).toFixed( 0 ) } KB before compression.` );
if ( check ) {
	process.exit( 0 );
}

if ( '' !== git( [ 'status', '--porcelain' ], { encoding: 'utf8' } ).trim() ) {
	console.warn( 'Note: there are uncommitted changes. The ZIP has the last commit only.' );
}
const header = git( [ 'show', `HEAD:${ SLUG }.php` ], { encoding: 'utf8' } );
const version = ( /^\s*\*\s*Version:\s*(\S+)/m.exec( header ) || [] )[ 1 ] || 'dev';
const output = join( 'dist', `${ SLUG }-${ version }.zip` );
mkdirSync( join( ROOT, 'dist' ), { recursive: true } );
git( [ 'archive', '--format=zip', `--prefix=${ SLUG }/`, '-o', output, 'HEAD' ] );
console.log( `Wrote ${ output }` );
