#!/usr/bin/env node
/**
 * Translation helper for Simple Event Booking (no dependencies; Node 18+).
 *
 *   node bin/i18n.mjs            Same as "all".
 *   node bin/i18n.mjs all        pot + update + mo.
 *   node bin/i18n.mjs pot        Extract strings from PHP into languages/simple-event-booking.pot.
 *   node bin/i18n.mjs update     Merge the POT into every languages/*.po (keeps existing translations).
 *   node bin/i18n.mjs mo         Compile every languages/*.po into .mo.
 *   node bin/i18n.mjs check      Report an outdated POT/MO or untranslated strings (exit code 1 if any).
 *
 * It understands the gettext calls used in this plugin with literal string arguments:
 * __, _e, _x, _ex, _n, _nx, esc_html__, esc_html_e, esc_html_x, esc_attr__, esc_attr_e, esc_attr_x.
 * Use `wp i18n make-pot` instead if WP-CLI is available; the output is compatible.
 */

import { readFileSync, writeFileSync, readdirSync, statSync, existsSync } from 'node:fs';
import { join, relative, dirname, sep } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = join( dirname( fileURLToPath( import.meta.url ) ), '..' );
const DOMAIN = 'simple-event-booking';
const LANG_DIR = join( ROOT, 'languages' );
const POT_PATH = join( LANG_DIR, `${ DOMAIN }.pot` );
const SKIP_DIRS = new Set( [ 'vendor', 'node_modules', 'build', 'dist', 'tests', '.git', '.github', '.claude', 'languages', 'docs', 'bin' ] );

// Function name → order of the arguments we care about.
const FUNCTIONS = {
	__: [ 'msgid', 'domain' ],
	_e: [ 'msgid', 'domain' ],
	esc_html__: [ 'msgid', 'domain' ],
	esc_html_e: [ 'msgid', 'domain' ],
	esc_attr__: [ 'msgid', 'domain' ],
	esc_attr_e: [ 'msgid', 'domain' ],
	_x: [ 'msgid', 'msgctxt', 'domain' ],
	_ex: [ 'msgid', 'msgctxt', 'domain' ],
	esc_html_x: [ 'msgid', 'msgctxt', 'domain' ],
	esc_attr_x: [ 'msgid', 'msgctxt', 'domain' ],
	_n: [ 'msgid', 'msgid_plural', null, 'domain' ],
	_nx: [ 'msgid', 'msgid_plural', null, 'msgctxt', 'domain' ],
};
const CALL_RE = new RegExp( `(?<![\\w$>:])(${ Object.keys( FUNCTIONS ).join( '|' ) })\\s*\\(`, 'g' );

// ---------------------------------------------------------------------------
// Extraction.
// ---------------------------------------------------------------------------

function phpFiles( dir ) {
	const files = [];
	for ( const name of readdirSync( dir ).sort() ) {
		const path = join( dir, name );
		if ( statSync( path ).isDirectory() ) {
			if ( ! SKIP_DIRS.has( name ) ) {
				files.push( ...phpFiles( path ) );
			}
		} else if ( name.endsWith( '.php' ) ) {
			files.push( path );
		}
	}
	return files;
}

/** Splits the arguments of a call starting right after "(". Returns raw argument strings. */
function readArgs( src, start ) {
	const args = [];
	let depth = 0;
	let current = '';
	for ( let i = start; i < src.length; i++ ) {
		const ch = src[ i ];
		if ( ch === "'" || ch === '"' ) {
			let j = i + 1;
			while ( j < src.length && src[ j ] !== ch ) {
				j += src[ j ] === '\\' ? 2 : 1;
			}
			current += src.slice( i, j + 1 );
			i = j;
			continue;
		}
		if ( ch === '(' || ch === '[' ) {
			depth++;
		} else if ( ch === ')' || ch === ']' ) {
			if ( depth === 0 ) {
				args.push( current.trim() );
				return args;
			}
			depth--;
		} else if ( ch === ',' && depth === 0 ) {
			args.push( current.trim() );
			current = '';
			continue;
		}
		current += ch;
	}
	return null;
}

/** Decodes a PHP string literal, or returns null if the argument is not a single literal. */
function literal( arg ) {
	if ( /^'(?:[^'\\]|\\.)*'$/s.test( arg ) ) {
		return arg.slice( 1, -1 ).replace( /\\(['\\])/g, '$1' );
	}
	if ( /^"(?:[^"\\$]|\\.)*"$/s.test( arg ) ) {
		const map = { n: '\n', t: '\t', r: '\r', '"': '"', '\\': '\\', $: '$' };
		return arg.slice( 1, -1 ).replace( /\\(.)/g, ( m, c ) => ( c in map ? map[ c ] : m ) );
	}
	return null;
}

function translatorComment( src, pos ) {
	const before = src.slice( Math.max( 0, pos - 600 ), pos );
	const re = /\/\*\s*translators:([\s\S]*?)\*\/|\/\/\s*translators:(.*)/gi;
	let match;
	let last = null;
	while ( ( match = re.exec( before ) ) ) {
		last = { text: ( match[ 1 ] ?? match[ 2 ] ).trim(), end: match.index + match[ 0 ].length };
	}
	if ( ! last ) {
		return '';
	}
	// The comment must belong to this call: no other gettext call or statement end in between.
	const between = before.slice( last.end );
	const otherCall = new RegExp( CALL_RE.source );
	if ( between.includes( ';' ) || otherCall.test( between ) ) {
		return '';
	}
	return 'translators: ' + last.text.replace( /\s+/g, ' ' );
}

function extract() {
	const entries = new Map();
	const add = ( entry, reference, comment ) => {
		const key = ( entry.msgctxt ?? '' ) + '\u0004' + entry.msgid;
		const existing = entries.get( key ) ?? { ...entry, references: [], comments: [] };
		existing.references.push( reference );
		if ( comment && ! existing.comments.includes( comment ) ) {
			existing.comments.push( comment );
		}
		entries.set( key, existing );
	};

	// Plugin header (WordPress translates Plugin Name and Description).
	const main = readFileSync( join( ROOT, `${ DOMAIN }.php` ), 'utf8' );
	for ( const header of [ 'Plugin Name', 'Description' ] ) {
		const m = main.match( new RegExp( `^\\s*\\*\\s*${ header }:\\s*(.+)$`, 'm' ) );
		if ( m ) {
			add( { msgid: m[ 1 ].trim() }, `${ DOMAIN }.php`, `${ header } of the plugin` );
		}
	}

	for ( const file of phpFiles( ROOT ) ) {
		const src = readFileSync( file, 'utf8' );
		const ref = relative( ROOT, file ).split( sep ).join( '/' );
		CALL_RE.lastIndex = 0;
		let match;
		while ( ( match = CALL_RE.exec( src ) ) ) {
			const args = readArgs( src, match.index + match[ 0 ].length );
			if ( ! args ) {
				continue;
			}
			const entry = {};
			FUNCTIONS[ match[ 1 ] ].forEach( ( field, i ) => {
				if ( field && args[ i ] !== undefined ) {
					entry[ field ] = literal( args[ i ] );
				}
			} );
			if ( entry.domain !== DOMAIN || ! entry.msgid ) {
				continue;
			}
			delete entry.domain;
			if ( entry.msgctxt === undefined ) {
				delete entry.msgctxt;
			}
			const line = src.slice( 0, match.index ).split( '\n' ).length;
			const comment = translatorComment( src, match.index );
			CALL_RE.lastIndex = match.index + match[ 0 ].length;
			add( entry, `${ ref }:${ line }`, comment );
		}
	}

	return [ ...entries.values() ];
}

// ---------------------------------------------------------------------------
// PO reading and writing.
// ---------------------------------------------------------------------------

const quote = ( s ) => '"' + s.replace( /\\/g, '\\\\' ).replace( /"/g, '\\"' ).replace( /\t/g, '\\t' ).replace( /\n/g, '\\n' ) + '"';
const unquote = ( s ) => s.slice( 1, -1 ).replace( /\\(.)/g, ( m, c ) => ( { n: '\n', t: '\t', '"': '"', '\\': '\\' }[ c ] ?? m ) );

function parsePo( text ) {
	const entries = [];
	let entry = null;
	let field = null;
	const flush = () => {
		if ( entry && entry.msgid !== undefined ) {
			entries.push( entry );
		}
		entry = { comments: [], references: [] };
		field = null;
	};
	flush();
	for ( const raw of text.split( /\r?\n/ ) ) {
		const line = raw.trim();
		if ( line === '' ) {
			flush();
			continue;
		}
		if ( line.startsWith( '#.' ) ) {
			entry.comments.push( line.slice( 2 ).trim() );
		} else if ( line.startsWith( '#:' ) ) {
			entry.references.push( ...line.slice( 2 ).trim().split( /\s+/ ) );
		} else if ( line.startsWith( '#' ) ) {
			continue;
		} else if ( line.startsWith( '"' ) ) {
			const value = unquote( line );
			if ( Array.isArray( entry[ field.name ] ) ) {
				entry[ field.name ][ field.index ] += value;
			} else {
				entry[ field.name ] += value;
			}
		} else {
			const m = line.match( /^(msgctxt|msgid_plural|msgid|msgstr)(?:\[(\d+)\])?\s+(".*")$/ );
			if ( ! m ) {
				throw new Error( `Cannot parse PO line: ${ raw }` );
			}
			const [ , name, index, value ] = m;
			if ( index !== undefined ) {
				entry[ name ] = entry[ name ] ?? [];
				entry[ name ][ Number( index ) ] = unquote( value );
				field = { name, index: Number( index ) };
			} else {
				entry[ name ] = unquote( value );
				field = { name };
			}
		}
	}
	flush();
	return entries;
}

function writePo( header, entries ) {
	const out = [ 'msgid ""', 'msgstr ""', ...header.split( '\n' ).filter( Boolean ).map( ( h ) => quote( h + '\n' ) ), '' ];
	for ( const e of entries ) {
		e.comments.forEach( ( c ) => out.push( `#. ${ c }` ) );
		if ( e.references.length ) {
			out.push( `#: ${ e.references.join( ' ' ) }` );
		}
		if ( e.msgctxt !== undefined ) {
			out.push( `msgctxt ${ quote( e.msgctxt ) }` );
		}
		out.push( `msgid ${ quote( e.msgid ) }` );
		if ( e.msgid_plural !== undefined ) {
			out.push( `msgid_plural ${ quote( e.msgid_plural ) }` );
			const forms = Array.isArray( e.msgstr ) ? e.msgstr : [ '' ];
			forms.forEach( ( s, i ) => out.push( `msgstr[${ i }] ${ quote( s ?? '' ) }` ) );
		} else {
			out.push( `msgstr ${ quote( typeof e.msgstr === 'string' ? e.msgstr : '' ) }` );
		}
		out.push( '' );
	}
	return out.join( '\n' );
}

const keyOf = ( e ) => ( e.msgctxt ?? '' ) + '\u0004' + e.msgid;

function potHeader() {
	const version = ( readFileSync( join( ROOT, `${ DOMAIN }.php` ), 'utf8' ).match( /^\s*\*\s*Version:\s*(.+)$/m ) ?? [] )[ 1 ]?.trim() ?? '';
	return [
		`Project-Id-Version: Simple Event Booking ${ version }`,
		'MIME-Version: 1.0',
		'Content-Type: text/plain; charset=UTF-8',
		'Content-Transfer-Encoding: 8bit',
		`X-Domain: ${ DOMAIN }`,
	].join( '\n' );
}

function buildPot() {
	return writePo( potHeader(), extract().map( ( e ) => ( { ...e, msgstr: e.msgid_plural !== undefined ? [ '', '' ] : '' } ) ) );
}

function poFiles() {
	return existsSync( LANG_DIR ) ? readdirSync( LANG_DIR ).filter( ( f ) => f.endsWith( '.po' ) ).map( ( f ) => join( LANG_DIR, f ) ) : [];
}

function mergePo( poText, potEntries ) {
	const parsed = parsePo( poText );
	const header = parsed.find( ( e ) => e.msgid === '' );
	const old = new Map( parsed.filter( ( e ) => e.msgid !== '' ).map( ( e ) => [ keyOf( e ), e ] ) );
	const nplurals = Number( ( header?.msgstr ?? '' ).match( /nplurals\s*=\s*(\d+)/ )?.[ 1 ] ?? 2 );
	const merged = potEntries.map( ( e ) => {
		const previous = old.get( keyOf( e ) );
		let msgstr;
		if ( e.msgid_plural !== undefined ) {
			msgstr = Array.from( { length: nplurals }, ( _, i ) => ( Array.isArray( previous?.msgstr ) ? previous.msgstr[ i ] ?? '' : '' ) );
		} else {
			msgstr = typeof previous?.msgstr === 'string' ? previous.msgstr : '';
		}
		return { ...e, msgstr };
	} );
	return writePo( header?.msgstr ?? '', merged );
}

// ---------------------------------------------------------------------------
// MO compiling.
// ---------------------------------------------------------------------------

function compileMo( poText ) {
	const pairs = [];
	for ( const e of parsePo( poText ) ) {
		const translated = Array.isArray( e.msgstr ) ? e.msgstr.every( ( s ) => s ) : !! e.msgstr || e.msgid === '';
		if ( ! translated ) {
			continue;
		}
		let key = ( e.msgctxt !== undefined ? e.msgctxt + '\u0004' : '' ) + e.msgid;
		if ( e.msgid_plural !== undefined ) {
			key += '\u0000' + e.msgid_plural;
		}
		const value = Array.isArray( e.msgstr ) ? e.msgstr.join( '\u0000' ) : e.msgstr;
		pairs.push( [ Buffer.from( key, 'utf8' ), Buffer.from( value, 'utf8' ) ] );
	}
	pairs.sort( ( a, b ) => Buffer.compare( a[ 0 ], b[ 0 ] ) );

	const n = pairs.length;
	const origTable = 28;
	const transTable = origTable + n * 8;
	let offset = transTable + n * 8;
	const header = Buffer.alloc( 28 );
	header.writeUInt32LE( 0x950412de, 0 );
	header.writeUInt32LE( 0, 4 );
	header.writeUInt32LE( n, 8 );
	header.writeUInt32LE( origTable, 12 );
	header.writeUInt32LE( transTable, 16 );
	header.writeUInt32LE( 0, 20 );
	header.writeUInt32LE( offset, 24 );

	const tables = Buffer.alloc( n * 16 );
	const data = [];
	pairs.forEach( ( [ key ], i ) => {
		tables.writeUInt32LE( key.length, i * 8 );
		tables.writeUInt32LE( offset, i * 8 + 4 );
		data.push( key, Buffer.from( [ 0 ] ) );
		offset += key.length + 1;
	} );
	pairs.forEach( ( [ , value ], i ) => {
		tables.writeUInt32LE( value.length, n * 8 + i * 8 );
		tables.writeUInt32LE( offset, n * 8 + i * 8 + 4 );
		data.push( value, Buffer.from( [ 0 ] ) );
		offset += value.length + 1;
	} );

	return Buffer.concat( [ header, tables, ...data ] );
}

// ---------------------------------------------------------------------------
// Commands.
// ---------------------------------------------------------------------------

function cmdPot() {
	writeFileSync( POT_PATH, buildPot() );
	console.log( `Wrote ${ relative( ROOT, POT_PATH ) }` );
}

function cmdUpdate() {
	const pot = parsePo( readFileSync( POT_PATH, 'utf8' ) ).filter( ( e ) => e.msgid !== '' );
	for ( const po of poFiles() ) {
		writeFileSync( po, mergePo( readFileSync( po, 'utf8' ), pot ) );
		console.log( `Updated ${ relative( ROOT, po ) }` );
	}
}

function cmdMo() {
	for ( const po of poFiles() ) {
		const mo = po.replace( /\.po$/, '.mo' );
		writeFileSync( mo, compileMo( readFileSync( po, 'utf8' ) ) );
		console.log( `Wrote ${ relative( ROOT, mo ) }` );
	}
}

function cmdCheck() {
	const problems = [];
	const pot = buildPot();
	if ( ! existsSync( POT_PATH ) || readFileSync( POT_PATH, 'utf8' ) !== pot ) {
		problems.push( `${ relative( ROOT, POT_PATH ) } is out of date. Run: node bin/i18n.mjs` );
	}
	const potEntries = parsePo( pot ).filter( ( e ) => e.msgid !== '' );
	for ( const po of poFiles() ) {
		const text = readFileSync( po, 'utf8' );
		if ( mergePo( text, potEntries ) !== text ) {
			problems.push( `${ relative( ROOT, po ) } does not match the POT. Run: node bin/i18n.mjs` );
		}
		for ( const e of parsePo( text ) ) {
			const empty = Array.isArray( e.msgstr ) ? e.msgstr.some( ( s ) => ! s ) : e.msgid !== '' && ! e.msgstr;
			if ( empty ) {
				problems.push( `${ relative( ROOT, po ) }: untranslated "${ e.msgid }"` );
			}
		}
		const mo = po.replace( /\.po$/, '.mo' );
		if ( ! existsSync( mo ) || Buffer.compare( readFileSync( mo ), compileMo( text ) ) !== 0 ) {
			problems.push( `${ relative( ROOT, mo ) } is out of date. Run: node bin/i18n.mjs mo` );
		}
	}

	for ( const problem of problems ) {
		console.log( process.env.GITHUB_ACTIONS ? `::error title=Translations::${ problem }` : problem );
	}
	if ( problems.length ) {
		process.exitCode = 1;
	} else {
		console.log( 'Translations are up to date.' );
	}
}

const command = process.argv[ 2 ] ?? 'all';
const commands = {
	pot: cmdPot,
	update: cmdUpdate,
	mo: cmdMo,
	check: cmdCheck,
	all: () => {
		cmdPot();
		cmdUpdate();
		cmdMo();
	},
};
if ( ! commands[ command ] ) {
	console.error( `Unknown command: ${ command }` );
	process.exit( 2 );
}
commands[ command ]();
