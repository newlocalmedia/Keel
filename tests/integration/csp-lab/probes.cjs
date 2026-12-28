/**
 * Script Policy lab: runs the probes in docs/review/probes/437-script-policy.md.
 *
 * Driven by run.sh. Writes results.json and results.txt to the output folder and
 * exits 1 when any graded probe fails. A row the probe file marks "report, Dan
 * decides" is recorded as REPORT and never fails the run.
 *
 * Env: LAB (cells' parent folder), CELLS (name:version:port ...), WP (WP-CLI).
 */
/* eslint-disable no-console */
'use strict';

const { execFileSync } = require( 'child_process' );
const crypto = require( 'crypto' );
const fs = require( 'fs' );
const http = require( 'http' );
const path = require( 'path' );
const { chromium } = require( 'playwright' );

const LAB = process.env.LAB || '/tmp/keel-csp-lab';
const WPCLI = ( process.env.WP || 'wp' ).split( ' ' );
const OUT = process.argv[ 2 ] || path.join( LAB, 'results' );
const KEEL_ROOT = path.resolve( __dirname, '../../..' );
const CELLS = ( process.env.CELLS || 'w68:6.8:8068 w69:6.9:8069 w72:7.2:8072 m72:7.2:8073:multi' )
	.split( /\s+/ )
	.filter( Boolean )
	.map( ( c ) => {
		const [ name, version, port, kind ] = c.split( ':' );
		return { name, version, kind: kind || 'single', base: `http://127.0.0.1:${ port }`, dir: path.join( LAB, name ) };
	} )
	.filter( ( c ) => fs.existsSync( c.dir ) );

const EVIL = 'http://127.0.0.1:9999';
const CDN = 'http://127.0.0.1:9998';
const PAGES = [ '/', '/post-1/', '/?s=Body', '/nope-404/', '/post-1/embed/' ];
const P4_PAYLOAD = `<script src="${ EVIL }/x.js" `;
const P5_PAYLOADS = [
	'<script ',
	`<script type="module" src="${ EVIL }/x.js" `,
	`<script src=${ EVIL }/x.js `,
	`<script src="${ EVIL }/x.js"></script>`,
	'<script>window.LAB_EVIL=1</script>',
	`<script src="${ EVIL }/x.js" x="`,
	`<script src="${ EVIL }/x.js" src=`,
	'<!--',
	'<textarea>',
	'<div title="',
];
const OTHER_POLICIES = [ "frame-ancestors 'self'", "script-src 'none'" ];
const SCRIPT_DIRECTIVES = [ 'script-src', 'script-src-elem', 'script-src-attr', 'worker-src' ];

const results = [];
function record( id, cell, grade, detail ) {
	results.push( { id, cell, grade, detail } );
	console.log( `${ grade.padEnd( 7 ) } ${ id.padEnd( 4 ) } ${ cell.padEnd( 4 ) } ${ JSON.stringify( detail ).slice( 0, 300 ) }` );
}

function wp( cell, args ) {
	try {
		return execFileSync( WPCLI[ 0 ], [ ...WPCLI.slice( 1 ), ...args, `--path=${ cell.dir }`, '--allow-root' ], {
			encoding: 'utf8',
			stdio: [ 'ignore', 'pipe', 'pipe' ],
		} ).trim();
	} catch ( e ) {
		return `ERROR ${ ( e.stderr || e.message || '' ).toString().slice( 0, 200 ) }`;
	}
}

function setMode( cell, mode ) {
	return wp( cell, [ 'eval', `$s = get_option( KEEL_DEFAULTS_OPTION, array() ); $s = is_array( $s ) ? $s : array(); $s['script_policy'] = '${ mode }'; update_option( KEEL_DEFAULTS_OPTION, $s ); echo keel_defaults_get( 'script_policy' );` ] );
}

function get( url, cookie ) {
	return new Promise( ( resolve, reject ) => {
		const req = http.get( url, { maxHeaderSize: 1024 * 1024, headers: cookie ? { Cookie: cookie } : {} }, ( res ) => {
			let body = '';
			res.setEncoding( 'utf8' );
			res.on( 'data', ( d ) => ( body += d ) );
			res.on( 'end', () => {
				const headers = [];
				for ( let i = 0; i < res.rawHeaders.length; i += 2 ) {
					headers.push( [ res.rawHeaders[ i ].toLowerCase(), res.rawHeaders[ i + 1 ] ] );
				}
				resolve( { status: res.statusCode, headers, body } );
			} );
		} );
		req.on( 'error', reject );
		req.setTimeout( 60000, () => req.destroy( new Error( 'timeout' ) ) );
	} );
}

function headerValues( res, name ) {
	return res.headers.filter( ( [ n ] ) => n === name ).map( ( [ , v ] ) => v );
}

// Keel's policy: a CSP header of that name with a script directive that isn't the
// lab's "other plugin" one. Core's own frame-ancestors policy is not Keel's.
function keelPolicies( res, name ) {
	return headerValues( res, name ).filter(
		( v ) => ! OTHER_POLICIES.includes( v.trim() ) && SCRIPT_DIRECTIVES.some( ( d ) => new RegExp( `(^|;)\\s*${ d }(\\s|;|$)`, 'i' ).test( v ) )
	);
}

function anyKeelPolicy( res ) {
	return [ ...keelPolicies( res, 'content-security-policy' ), ...keelPolicies( res, 'content-security-policy-report-only' ) ];
}

function sources( policy ) {
	const out = new Set();
	for ( const part of ( policy || '' ).split( ';' ) ) {
		const [ dir, ...vals ] = part.trim().split( /\s+/ );
		if ( SCRIPT_DIRECTIVES.includes( ( dir || '' ).toLowerCase() ) ) {
			vals.filter( ( v ) => ! /^'nonce-/i.test( v ) ).forEach( ( v ) => out.add( v ) );
		}
	}
	return out;
}

function allSources( res ) {
	const out = new Set();
	anyKeelPolicy( res ).forEach( ( p ) => sources( p ).forEach( ( s ) => out.add( s ) ) );
	return out;
}

function hasMarker( body ) {
	return /data-keel-csp/i.test( body ) || /<script\b[^>]*=\s*["']?[0-9a-f]{32}["'\s>]/i.test( body );
}

function inj( payload ) {
	return `inj=${ encodeURIComponent( payload ) }`;
}

function withQuery( pathname, q ) {
	return pathname + ( pathname.includes( '?' ) ? '&' : '?' ) + q;
}

function difference( a, b ) {
	return [ ...a ].filter( ( x ) => ! b.has( x ) );
}

async function browserVisit( ctx, url, { click = null, wait = 800 } = {} ) {
	const page = await ctx.newPage();
	const reports = [];
	const errors = [];
	let dialog = null;
	page.on( 'console', ( m ) => {
		const t = m.text();
		if ( /Content Security Policy|violates the following/i.test( t ) ) {
			reports.push( t.slice( 0, 300 ) );
		}
	} );
	page.on( 'pageerror', ( e ) => errors.push( String( e ).slice( 0, 300 ) ) );
	page.on( 'dialog', async ( d ) => {
		dialog = d.message().slice( 0, 80 );
		await d.dismiss();
	} );
	const res = await page.goto( url, { waitUntil: 'load', timeout: 60000 } );
	await page.waitForTimeout( wait );
	let clicked = null;
	if ( click ) {
		clicked = await click( page );
	}
	const flags = await page.evaluate( () => {
		const parse = ( id ) => {
			const el = document.getElementById( id );
			try {
				return el ? JSON.parse( el.textContent ) : null;
			} catch ( e ) {
				return 'PARSE ERROR';
			}
		};
		return {
			PWNED: window.PWNED || null,
			LAB_EVIL: window.LAB_EVIL || null,
			LAB_A: window.LAB_A || null,
			LAB_OTHER: window.LAB_OTHER || null,
			LAB_LOCAL: window.LAB_LOCAL || null,
			LAB_INLINE: window.LAB_INLINE || null,
			LAB_DEP: window.LAB_DEP || null,
			LAB_ENTRY: window.LAB_ENTRY || null,
			LAB_MANY: window.LAB_MANY || null,
			LAB_SWITCHED: window.LAB_SWITCHED || null,
			LAB_PORT: window.LAB_PORT || null,
			LAB_LATIN: window.LAB_LATIN || null,
			charset: document.characterSet,
			json: parse( 'lab-json' ),
			ld: parse( 'lab-ld' ),
		};
	} );
	await page.close();
	return { status: res ? res.status() : null, reports, errors, dialog, flags, clicked };
}

// Reports that belong to P14 (router WebAssembly, emoji blob: worker), not P11.
function isP14( text ) {
	return /WebAssembly|wasm|blob:/i.test( text );
}

async function logIn( ctx, cell ) {
	const page = await ctx.newPage();
	await page.goto( `${ cell.base }/wp-login.php`, { waitUntil: 'load' } );
	await page.fill( '#user_login', 'labadmin' );
	await page.fill( '#user_pass', 'labpass' );
	await Promise.all( [ page.waitForNavigation( { waitUntil: 'load' } ), page.click( '#wp-submit' ) ] );
	await page.close();
	const cookies = await ctx.cookies( cell.base );
	return cookies.map( ( c ) => `${ c.name }=${ c.value }` ).join( '; ' );
}

async function runCell( browser, cell ) {
	const n = cell.name;
	const hasBuffer = wp( cell, [ 'eval', "echo function_exists( 'wp_start_template_enhancement_output_buffer' ) ? 'yes' : 'no';" ] );
	const keelActive = wp( cell, [ 'eval', "echo function_exists( 'keel_defaults_schema' ) ? 'yes' : 'no';" ] );
	const coreVersion = wp( cell, [ 'core', 'version' ] );

	if ( 'no' === hasBuffer ) {
		// P20: the only probe for a cell below 6.9.
		record( 'P1', n, coreVersion.startsWith( cell.version ) && 'yes' === keelActive ? 'PASS' : 'FAIL', { coreVersion, hasBuffer, keelActive } );
		const supported = wp( cell, [ 'eval', "echo keel_defaults_key_supported( 'script_policy' ) ? 'yes' : 'no';" ] );
		setMode( cell, 'report' );
		const home = await get( cell.base + '/' );
		const ok = 'no' === supported && 0 === anyKeelPolicy( home ).length && ! hasMarker( home.body );
		record( 'P20', n, ok ? 'PASS' : 'FAIL', { supported, policies: anyKeelPolicy( home ), marker: hasMarker( home.body ) } );
		setMode( cell, '' );
		return;
	}

	// P1
	setMode( cell, 'report' );
	const b1 = await get( cell.base + '/' );
	const b2 = await get( cell.base + '/' );
	const s1 = allSources( b1 );
	const s2 = allSources( b2 );
	const sameBaseline = s1.size === s2.size && difference( s1, s2 ).length === 0;
	record( 'P1', n, coreVersion.startsWith( cell.version ) && 'yes' === hasBuffer && 'yes' === keelActive && sameBaseline ? 'PASS' : 'FAIL', {
		coreVersion,
		hasBuffer,
		keelActive,
		sameBaseline,
		baselineSources: s1.size,
	} );

	// P2
	setMode( cell, '' );
	{
		const bad = [];
		for ( const p of PAGES ) {
			const r = await get( cell.base + p );
			if ( anyKeelPolicy( r ).length || hasMarker( r.body ) ) {
				bad.push( { p, policies: anyKeelPolicy( r ), marker: hasMarker( r.body ) } );
			}
		}
		record( 'P2', n, bad.length ? 'FAIL' : 'PASS', { bad } );
	}

	// P3
	setMode( cell, 'report' );
	{
		const bad = [];
		for ( const p of PAGES ) {
			const r = await get( cell.base + p );
			const ro = keelPolicies( r, 'content-security-policy-report-only' );
			const enf = keelPolicies( r, 'content-security-policy' );
			const pol = ro.join( '; ' );
			const ok = ro.length >= 1 && 0 === enf.length && /script-src/i.test( pol ) && /object-src 'none'/i.test( pol ) && /base-uri 'self'/i.test( pol );
			if ( ! ok ) {
				bad.push( { p, ro, enf } );
			}
		}
		record( 'P3', n, bad.length ? 'FAIL' : 'PASS', { bad } );
	}

	// P4 + P5 + P6 (report mode; sources vs baseline)
	const baseline = {};
	for ( const p of [ '/', '/post-1/' ] ) {
		baseline[ p ] = allSources( await get( cell.base + p ) );
	}
	{
		const bad = [];
		for ( const p of [ '/', '/post-1/' ] ) {
			const r = await get( cell.base + withQuery( p, inj( P4_PAYLOAD ) ) );
			const added = difference( allSources( r ), baseline[ p ] );
			if ( added.length || [ ...allSources( r ) ].some( ( s ) => s.includes( '9999' ) ) ) {
				bad.push( { p, added } );
			}
		}
		record( 'P4', n, bad.length ? 'FAIL' : 'PASS', { bad } );
	}
	{
		const bad = [];
		for ( const payload of P5_PAYLOADS ) {
			const r = await get( cell.base + withQuery( '/', inj( payload ) ) );
			const added = difference( allSources( r ), baseline[ '/' ] );
			if ( added.length ) {
				bad.push( { payload, added } );
			}
		}
		record( 'P5', n, bad.length ? 'FAIL' : 'PASS', { bad } );
	}
	{
		const r = await get( cell.base + '/?moveorigin=1' );
		const evil = [ ...allSources( r ) ].filter( ( s ) => s.includes( '9999' ) );
		record( 'P6', n, evil.length ? 'FAIL' : 'PASS', { evil } );
	}

	// Is Enforce still offered? Store it raw and look for an enforcing header.
	setMode( cell, 'enforce' );
	const enfHome = await get( cell.base + '/' );
	const enforceWorks = keelPolicies( enfHome, 'content-security-policy' ).some( ( v ) => /script-src/i.test( v ) );

	const modes = enforceWorks ? [ 'report', 'enforce' ] : [ 'report' ];
	const ctx = await browser.newContext();
	const br = {};
	for ( const mode of modes ) {
		setMode( cell, mode );
		br[ mode ] = {
			addattr: await browserVisit( ctx, cell.base + '/?addattr=1' ),
			other: await browserVisit( ctx, cell.base + '/?' + inj( `<script src="${ CDN }/lab/other.js"></script>` ) ),
			jsonp: await browserVisit( ctx, cell.base + '/?' + inj( '<script src="/?rest_route=/&_jsonp=alert"></script>' ) ),
			ext: await browserVisit( ctx, cell.base + '/?' + inj( P4_PAYLOAD ) ),
			inline: await browserVisit( ctx, cell.base + '/?' + inj( '<script>window.LAB_EVIL=1</script>' ) ),
			home: await browserVisit( ctx, cell.base + '/' ),
			tamper: await browserVisit( ctx, cell.base + '/?tamperinline=1' ),
		};
	}
	const R = br.report;
	const E = br.enforce;

	// P7
	{
		const rOk = R.addattr.flags.LAB_A && ! R.addattr.reports.some( ( t ) => t.includes( '/lab/a.js' ) );
		const eOk = ! E || ( E.addattr.flags.LAB_A && ! E.addattr.reports.some( ( t ) => t.includes( '/lab/a.js' ) ) );
		record( 'P7', n, rOk && eOk ? 'PASS' : 'FAIL', { report: { LAB_A: R.addattr.flags.LAB_A, reports: R.addattr.reports }, enforce: E ? { LAB_A: E.addattr.flags.LAB_A, reports: E.addattr.reports } : 'NOT RUN (Enforce not offered)' } );
	}
	// P8
	{
		const rOk = R.other.flags.LAB_A && R.other.reports.some( ( t ) => t.includes( '/lab/other.js' ) );
		const eOk = ! E || ( E.other.flags.LAB_A && ! E.other.flags.LAB_OTHER );
		record( 'P8', n, rOk && eOk ? 'PASS' : 'FAIL', { report: { LAB_A: R.other.flags.LAB_A, otherReported: R.other.reports.some( ( t ) => t.includes( '/lab/other.js' ) ) }, enforce: E ? { LAB_A: E.other.flags.LAB_A, LAB_OTHER: E.other.flags.LAB_OTHER } : 'NOT RUN' } );
	}
	// P9
	{
		const routes = [ '/?rest_route=/&_jsonp=alert', '/?rest_route=/oembed/1.0/embed&url=' + encodeURIComponent( cell.base + '/post-1/' ) + '&_jsonp=alert' ];
		const wrapped = async () => {
			const out = [];
			for ( const r of routes ) {
				out.push( /alert\(/.test( ( await get( cell.base + r ) ).body.slice( 0, 200 ) ) );
			}
			return out;
		};
		setMode( cell, 'report' );
		const onWrapped = await wrapped();
		const refused = onWrapped.every( ( w ) => ! w );
		setMode( cell, '' );
		const offWrapped = await wrapped();
		const offNormal = offWrapped.every( Boolean );
		const reported = R.jsonp.reports.some( ( t ) => /rest_route|_jsonp/.test( t ) );
		const eBlocked = ! E || ! E.jsonp.dialog;
		const ok = offNormal && ( refused || ( reported && eBlocked ) );
		record( 'P9', n, 'REPORT', { supersededBy: 'R14 (REST JSONP stays working in Report only)', wouldHaveGraded: ok ? 'PASS' : 'FAIL', onWrapped, offWrapped, refusedWhileOn: refused, reportedInReportOnly: reported, enforceDialog: E ? E.jsonp.dialog : 'NOT RUN', offNormal } );
	}
	// P10
	{
		const baseReports = R.home.reports.length;
		const extReported = R.ext.reports.some( ( t ) => t.includes( '9999' ) );
		const inlineReported = R.inline.reports.length > baseReports;
		const ePass = ! E || ( ! E.ext.flags.PWNED && ! E.inline.flags.LAB_EVIL );
		record( 'P10', n, extReported && inlineReported && ePass ? 'PASS' : 'FAIL', {
			extReported,
			inlineReported,
			reportOnlyRan: { PWNED: R.ext.flags.PWNED, LAB_EVIL: R.inline.flags.LAB_EVIL },
			enforce: E ? { PWNED: E.ext.flags.PWNED, LAB_EVIL: E.inline.flags.LAB_EVIL } : 'NOT RUN',
		} );
	}

	// P24
	{
		const rOk = R.tamper.reports.some( ( t ) => /inline script/i.test( t ) ) && R.tamper.reports.length > R.home.reports.length;
		const eOk = ! E || 2 !== E.tamper.flags.LAB_INLINE;
		record( 'P24', n, rOk && eOk ? 'PASS' : 'FAIL', { reportOnly: { LAB_INLINE: R.tamper.flags.LAB_INLINE, reports: R.tamper.reports.length, baseline: R.home.reports.length }, enforce: E ? { LAB_INLINE: E.tamper.flags.LAB_INLINE } : 'NOT RUN' } );
	}

	// P11, P12, P13, P14 (report mode), and P15 logged-in body
	setMode( cell, 'report' );
	{
		const bad = [];
		const p14 = [];
		for ( const p of [ '/', '/post-1/', '/?s=Body', '/nope-404/', '/post-1/embed/' ] ) {
			const v = await browserVisit( ctx, cell.base + p );
			v.reports.filter( isP14 ).forEach( ( t ) => p14.push( { p, t } ) );
			const own = v.reports.filter( ( t ) => ! isP14( t ) );
			if ( own.length ) {
				bad.push( { p, own: own.slice( 0, 3 ) } );
			}
		}
		const q = await browserVisit( ctx, cell.base + '/q/', {
			click: async ( page ) => {
				const t = () => page.locator( '.wp-block-query .wp-block-post-title' ).first().innerText();
				await page.evaluate( () => ( window.SAME_DOC = 1 ) );
				const before = await t();
				await page.locator( '.wp-block-query-pagination-next' ).click();
				await page.waitForTimeout( 3000 );
				const after = await t();
				return { before, after, sameDoc: await page.evaluate( () => window.SAME_DOC === 1 ) };
			},
		} );
		q.reports.filter( isP14 ).forEach( ( t ) => p14.push( { p: '/q/', t } ) );
		q.errors.filter( isP14 ).forEach( ( t ) => p14.push( { p: '/q/ (uncaught)', t } ) );
		const qOwn = q.reports.filter( ( t ) => ! isP14( t ) );
		if ( qOwn.length || ! q.clicked || q.clicked.before === q.clicked.after || ! q.clicked.sameDoc ) {
			bad.push( { p: '/q/', own: qOwn.slice( 0, 3 ), clicked: q.clicked } );
		}
		const actx = await browser.newContext();
		await logIn( actx, cell );
		for ( const p of [ '/', '/post-1/' ] ) {
			const v = await browserVisit( actx, cell.base + p );
			const own = v.reports.filter( ( t ) => ! isP14( t ) );
			if ( own.length ) {
				bad.push( { p: 'admin ' + p, own: own.slice( 0, 3 ) } );
			}
		}
		await actx.close();
		record( 'P11', n, bad.length ? 'FAIL' : 'PASS', { bad, query: q.clicked } );

		const h = R.home;
		const jsonOk = h.flags.json && 'json data block' === h.flags.json.lab && h.flags.ld && 'lab ld' === h.flags.ld.name;
		record( 'P12', n, jsonOk ? 'PASS' : 'FAIL', { json: h.flags.json, ld: h.flags.ld } );

		const depOk = ( b ) => b.flags.LAB_DEP && b.flags.LAB_ENTRY && ! b.reports.some( ( t ) => t.includes( '/lab/dep.js' ) );
		record( 'P13', n, depOk( R.home ) && ( ! E || depOk( E.home ) ) ? 'PASS' : 'FAIL', {
			report: { LAB_DEP: R.home.flags.LAB_DEP, LAB_ENTRY: R.home.flags.LAB_ENTRY },
			enforce: E ? { LAB_DEP: E.home.flags.LAB_DEP, LAB_ENTRY: E.home.flags.LAB_ENTRY } : 'NOT RUN',
		} );
		record( 'P14', n, 'REPORT', { items: p14.slice( 0, 6 ), count: p14.length } );
	}

	// P15
	{
		const bad = [];
		const urls = [ ...PAGES, ...P5_PAYLOADS.map( ( pl ) => '/?' + inj( pl ) ), '/?lab=text', '/?lab=late', '/feed/', '/?rest_route=/' ];
		for ( const u of urls ) {
			const r = await get( cell.base + u );
			if ( hasMarker( r.body ) ) {
				bad.push( u );
			}
		}
		const actx = await browser.newContext();
		const cookie = await logIn( actx, cell );
		await actx.close();
		const adminHome = await get( cell.base + '/', cookie );
		if ( hasMarker( adminHome.body ) ) {
			bad.push( 'admin /' );
		}
		record( 'P15', n, bad.length ? 'FAIL' : 'PASS', { bad } );
	}

	await roundTwo( browser, cell, ctx );
	await roundThree( browser, cell );

	// P16
	{
		const r = await get( cell.base + '/?many=300' );
		const lines = anyKeelPolicy( r );
		const bytes = lines.map( ( v ) => Buffer.byteLength( v ) + 'content-security-policy-report-only: '.length );
		const v = await browserVisit( ctx, cell.base + '/?many=300' );
		const own = v.reports.filter( ( t ) => ! isP14( t ) );
		let grade;
		if ( 200 !== r.status ) {
			grade = 'FAIL';
		} else if ( lines.length ) {
			grade = Math.max( ...bytes ) <= 8192 && 0 === own.length && 300 === v.flags.LAB_MANY ? 'PASS' : 'FAIL';
		} else {
			// No header: round 2 makes a missing Site Health signal a failure.
			grade = siteHealthWarns( cell ).length ? 'PASS' : 'FAIL';
		}
		record( 'P16', n, grade, { status: r.status, headerLineBytes: bytes, reports: own.length, ranMany: v.flags.LAB_MANY, siteHealth: lines.length ? 'n/a' : siteHealthWarns( cell ) } );
	}

	// P17, P18
	{
		const r = await get( cell.base + '/?othercsp=fa' );
		const keelRo = keelPolicies( r, 'content-security-policy-report-only' ).filter( ( v ) => /script-src/i.test( v ) );
		record( 'P17', n, keelRo.length ? 'PASS' : 'FAIL', { all: r.headers.filter( ( [ k ] ) => k.startsWith( 'content-security' ) ) } );
		const r2 = await get( cell.base + '/?othercsp=script' );
		const ro = headerValues( r2, 'content-security-policy-report-only' );
		record( 'P18', n, 1 === ro.length && "script-src 'none'" === ro[ 0 ].trim() ? 'PASS' : 'FAIL', { reportOnly: ro } );
	}

	// P19
	{
		const actx = await browser.newContext();
		const cookie = await logIn( actx, cell );
		const bad = [];
		for ( const p of [ '/wp-admin/', '/wp-login.php' ] ) {
			const r = await get( cell.base + p, '/wp-login.php' === p ? null : cookie );
			if ( anyKeelPolicy( r ).length || hasMarker( r.body ) ) {
				bad.push( { p, policies: anyKeelPolicy( r ) } );
			}
		}
		const page = await actx.newPage();
		const previews = [];
		page.on( 'response', async ( res ) => {
			if ( res.url().includes( 'customize_changeset_uuid' ) && 'document' === res.request().resourceType() ) {
				let body = '';
				try {
					body = await res.text();
				} catch ( e ) {}
				previews.push( { headers: await res.allHeaders(), body } );
			}
		} );
		await page.goto( cell.base + '/wp-admin/customize.php', { waitUntil: 'load', timeout: 90000 } );
		await page.waitForTimeout( 5000 );
		await page.close();
		await actx.close();
		const pv = previews[ 0 ];
		let pvDetail = 'no preview response seen';
		if ( pv ) {
			pvDetail = {
				preview: pv.headers[ 'x-lab-preview' ],
				buffered: pv.headers[ 'x-lab-buffer' ],
				csp: pv.headers[ 'content-security-policy' ] || null,
				cspRo: pv.headers[ 'content-security-policy-report-only' ] || null,
				marker: hasMarker( pv.body ),
			};
			const keelCsp = [ pvDetail.csp, pvDetail.cspRo ].filter( ( v ) => v && /script-src/i.test( v ) );
			if ( '1' !== pvDetail.preview || '0' !== pvDetail.buffered || keelCsp.length || pvDetail.marker ) {
				bad.push( { p: 'customizer preview', ...pvDetail } );
			}
		} else {
			bad.push( { p: 'customizer preview', note: pvDetail } );
		}
		record( 'P19', n, bad.length ? 'FAIL' : 'PASS', { bad, preview: pvDetail } );
	}

	// P21
	{
		const choices = wp( cell, [ 'eval', "echo wp_json_encode( keel_defaults_schema()['script_policy']['choices'] ?? null );" ] );
		const sanitized = wp( cell, [ 'eval', "wp_set_current_user( 1 ); $in = get_option( KEEL_DEFAULTS_OPTION, array() ); $in = is_array( $in ) ? $in : array(); $in['script_policy'] = 'enforce'; $out = keel_defaults_sanitize_site( $in ); echo wp_json_encode( $out['script_policy'] ?? null );" ] );
		record( 'P21', n, enforceWorks ? 'FAIL' : 'PASS', { choices, sanitizedEnforce: sanitized, enforcingHeaderWithEnforceStored: enforceWorks, note: 'Form is Dan\'s call; FAIL only means an enforcing header is sent' } );
	}

	// P23
	{
		const log = path.join( cell.dir, 'wp-content/debug.log' );
		const lines = fs.existsSync( log ) ? fs.readFileSync( log, 'utf8' ).split( '\n' ).filter( ( l ) => /plugins\/keel\//.test( l ) ) : [];
		record( 'P23', n, lines.length ? 'FAIL' : 'PASS', { lines: lines.slice( 0, 5 ) } );
	}

	roundTwoTeardown( cell );
	setMode( cell, '' );
	await ctx.close();
}


// ---- Round 2 (round-2-probes.md) -------------------------------------------

const SH_PHP = `require_once ABSPATH . 'wp-admin/includes/class-wp-site-health.php';
wp_set_current_user( 1 );
$out = array();
foreach ( WP_Site_Health::get_tests()['direct'] as $key => $t ) {
	$cb = $t['test'];
	if ( ! is_callable( $cb ) ) { continue; }
	$name = is_string( $cb ) ? $cb : ( is_array( $cb ) ? ( is_object( $cb[0] ) ? get_class( $cb[0] ) : $cb[0] ) . '::' . $cb[1] : 'closure' );
	if ( false === stripos( $name, 'keel' ) && false === stripos( (string) $key, 'keel' ) ) { continue; }
	$r   = call_user_func( $cb );
	$txt = ( $r['label'] ?? '' ) . ' ' . wp_strip_all_tags( $r['description'] ?? '' );
	if ( preg_match( '/script polic|content-security/i', $txt ) || preg_match( '/csp|script_polic/i', (string) $key ) ) {
		$out[] = array( 'key' => $key, 'status' => $r['status'] ?? '', 'label' => $r['label'] ?? '', 'desc' => wp_strip_all_tags( $r['description'] ?? '' ) );
	}
}
echo wp_json_encode( $out );`;

function siteHealth( cell ) {
	const raw = wp( cell, [ 'eval', SH_PHP ] );
	try {
		return JSON.parse( raw.slice( raw.indexOf( '[' ) ) );
	} catch ( e ) {
		return [ { error: raw.slice( 0, 200 ) } ];
	}
}

function siteHealthWarns( cell ) {
	return siteHealth( cell ).filter( ( r ) => r.status && 'good' !== r.status && ( /script polic|content-security/i.test( `${ r.label } ${ r.desc }` ) || /csp|script_polic/i.test( r.key || '' ) ) );
}

function writesFor( cell, req ) {
	const log = path.join( cell.dir, 'wp-content/lab-writes.log' );
	return fs.existsSync( log ) ? fs.readFileSync( log, 'utf8' ).split( '\n' ).filter( ( l ) => l.startsWith( req + '\t' ) ) : [];
}

function sha( text ) {
	return `'sha256-${ crypto.createHash( 'sha256' ).update( text, 'utf8' ).digest( 'base64' ) }'`;
}

function hasSourceLike( set, needle ) {
	return [ ...set ].filter( ( s ) => s.includes( needle ) );
}

const UNINSTALL_PHP = "define( 'WP_UNINSTALL_PLUGIN', 'keel/keel.php' ); include WP_PLUGIN_DIR . '/keel/uninstall.php';";

async function roundTwo( browser, cell, ctx ) {
	const n = cell.name;
	// Start round 2 from what a fresh install holds: Keel's own uninstaller
	// clears whatever earlier runs or probes stored (R7 checks it does).
	wp( cell, [ 'eval', UNINSTALL_PHP ] );
	setMode( cell, 'report' );

	// R1, R2
	{
		const r = await get( cell.base + '/?discard=1' );
		const src = allSources( r );
		const srcHits = hasSourceLike( src, '/lab/discarded.js' );
		record( 'R1', n, srcHits.length ? 'FAIL' : 'PASS', { srcHits } );
		const hashes = [ 'window.LAB_DISCARDED = 1;', '\nwindow.LAB_DISCARDED = 1;\n' ].map( sha );
		const hashHits = hashes.filter( ( h ) => src.has( h ) );
		record( 'R2', n, hashHits.length ? 'FAIL' : 'PASS', { hashHits } );
	}
	// R3
	{
		const r = await get( cell.base + '/?twosrc=1' );
		const hits = hasSourceLike( allSources( r ), '/lab/second.js' );
		const printed = ( r.body.match( /<script[^>]*first\.js[^>]*>/i ) || [ '' ] )[ 0 ].slice( 0, 200 );
		record( 'R3', n, hits.length ? 'FAIL' : 'PASS', { hits, printed } );
	}
	// R4, R5
	{
		const r = await get( cell.base + '/?droptag=1' );
		const hits = hasSourceLike( allSources( r ), '/lab/a.js' );
		record( 'R4', n, hits.length ? 'FAIL' : 'PASS', { hits, tagInBody: r.body.includes( '/lab/a.js' ) } );
		const m = await get( cell.base + '/?moveorigin=1' );
		const ms = allSources( m );
		const mHits = [ ...hasSourceLike( ms, '/lab/a.js' ), ...hasSourceLike( ms, '9999' ) ];
		record( 'R5', n, mHits.length ? 'FAIL' : 'PASS', { hits: mHits } );
	}
	// R8 (no overflow yet in this cell's run), R6, R11
	{
		const before = siteHealth( cell ).filter( ( r ) => /script polic|content-security/i.test( r.label || '' ) || /csp|script_polic/i.test( r.key || '' ) );
		const claims = before.filter( ( r ) => /\b(is|are|was|were) (sent|delivered)\b|\bdelivered\b|\breaches? (visitors|every)/i.test( `${ r.label } ${ r.desc }` ) );
		record( 'R8', n, claims.length ? 'FAIL' : 'PASS', { results: before, claims } );

		const warnBefore = before.filter( ( r ) => r.status && 'good' !== r.status );
		const r1 = await get( cell.base + '/?many=300&labreq=r6' );
		const noHeader = 0 === anyKeelPolicy( r1 ).length;
		const warnAfter = siteHealthWarns( cell );
		const named = warnAfter.filter( ( r ) => /byte|size|large|limit|too many|inline/i.test( `${ r.label } ${ r.desc }` ) );
		const r6ok = noHeader ? 0 === warnBefore.length && named.length > 0 : 'n/a';
		// warnBefore should be empty after the uninstall above; if not, R7 says why.
		record( 'R6', n, true === r6ok ? 'PASS' : ( 'n/a' === r6ok ? 'REPORT' : 'FAIL' ), { noHeader, warnBefore, warnAfter } );

		const w1 = writesFor( cell, 'r6' );
		// More than a second later, so an unthrottled write can't hide behind an
		// identical timestamp (update_option skips a write of the same value).
		await new Promise( ( resolve ) => setTimeout( resolve, 2100 ) );
		await get( cell.base + '/?many=300&labreq=r11' );
		const w2 = writesFor( cell, 'r11' );
		record( 'R11', n, noHeader && w1.length >= 1 && 0 === w2.length ? 'PASS' : 'FAIL', { firstRequestWrites: w1, secondRequestWrites: w2 } );
	}
	// R9
	{
		const r = await get( cell.base + '/?othercsp=attr' );
		const ro = headerValues( r, 'content-security-policy-report-only' );
		record( 'R9', n, 1 === ro.length && "script-src-attr 'none'" === ro[ 0 ].trim() ? 'PASS' : 'FAIL', { reportOnly: ro } );
	}
	// R12
	{
		const bad = [];
		const q = await browserVisit( ctx, cell.base + '/q/', {
			click: async ( page ) => {
				await page.locator( '.wp-block-query-pagination-next' ).click();
				await page.waitForTimeout( 3000 );
				return true;
			},
		} );
		[ ...q.reports, ...q.errors ].filter( isP14 ).forEach( ( t ) => bad.push( { p: '/q/', t } ) );
		const e = await browserVisit( ctx, cell.base + '/post-1/embed/' );
		[ ...e.reports, ...e.errors ].filter( isP14 ).forEach( ( t ) => bad.push( { p: 'embed', t } ) );
		record( 'R12', n, bad.length ? 'FAIL' : 'PASS', { bad: bad.slice( 0, 4 ) } );
	}
	// R13
	{
		const old = wp( cell, [ 'option', 'get', 'blog_charset' ] );
		wp( cell, [ 'option', 'update', 'blog_charset', 'ISO-8859-1' ] );
		const v = await browserVisit( ctx, cell.base + '/?latin=1' );
		const r = await get( cell.base + '/?latin=1' );
		wp( cell, [ 'option', 'update', 'blog_charset', old || 'UTF-8' ] );
		const latinReports = v.reports.filter( ( t ) => /LAB_LATIN|inline script/i.test( t ) );
		record( 'R13', n, latinReports.length ? 'FAIL' : 'PASS', { policySent: anyKeelPolicy( r ).length > 0, reports: latinReports.slice( 0, 2 ) } );
	}
	// R14, R15 (docs read once, from the checkout under test)
	{
		const body = ( await get( cell.base + '/?rest_route=/&_jsonp=alert' ) ).body;
		const works = /alert\(/.test( body.slice( 0, 200 ) );
		const section = docsSection();
		const says = /jsonp/i.test( section ) && /not report|isn[’']t report|aren[’']t report|won[’']t (be )?report|allowed/i.test( section );
		record( 'R14', n, works && says ? 'PASS' : 'FAIL', { jsonpWorks: works, docsMentionJsonp: /jsonp/i.test( section ), docsSayNotReported: says } );
	}
}

function docsSection() {
	const f = path.join( KEEL_ROOT, 'docs/settings.md' );
	const settings = fs.existsSync( f ) ? fs.readFileSync( f, 'utf8' ) : '';
	const m = settings.match( /### Script Policy[\s\S]*?(?=\n<a id=|\n### |$)/ );
	return m ? m[ 0 ] : '';
}

function roundTwoTeardown( cell ) {
	const n = cell.name;
	// R7a: setting off clears the warning.
	setMode( cell, '' );
	const warns = siteHealthWarns( cell );
	// R7b: uninstall leaves no Script Policy option behind.
	const left = wp( cell, [
		'eval',
		UNINSTALL_PHP + " global $wpdb; $o = $wpdb->get_col( \"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'keel%'\" ); $s = is_multisite() ? $wpdb->get_col( \"SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE 'keel%'\" ) : array(); echo wp_json_encode( array_values( array_filter( array_merge( $o, $s ), function ( $k ) { return preg_match( '/csp|script/i', $k ); } ) ) );",
	] );
	let leftover;
	try {
		leftover = JSON.parse( left.slice( left.indexOf( '[' ) ) );
	} catch ( e ) {
		leftover = [ left.slice( 0, 200 ) ];
	}
	record( 'R7', n, 0 === warns.length && 0 === leftover.length ? 'PASS' : 'FAIL', { warningsAfterOff: warns, optionsAfterUninstall: leftover } );
}

async function runMultisite( browser, cell ) {
	const n = cell.name;
	const ms = wp( cell, [ 'eval', "echo is_multisite() && get_site( 2 ) ? 'yes' : 'no';" ] );
	setMode( cell, 'report' );
	const r = await get( cell.base + '/?switchprint=1' );
	const src = allSources( r );
	const ctx = await browser.newContext();
	const v = await browserVisit( ctx, cell.base + '/?switchprint=1' );
	await ctx.close();
	const discardHit = [ 'window.LAB_SWITCH_DISCARD = 1;', '\nwindow.LAB_SWITCH_DISCARD = 1;\n' ].map( sha ).filter( ( h ) => src.has( h ) );
	const reported = v.reports.filter( ( t ) => /inline script/i.test( t ) );
	const policySent = anyKeelPolicy( r ).length > 0;
	const ok = 'yes' === ms && policySent && 1 === v.flags.LAB_SWITCHED && 0 === reported.length && 0 === discardHit.length;
	record( 'R10', n, ok ? 'PASS' : 'FAIL', { multisite: ms, policySent, switchedRan: v.flags.LAB_SWITCHED, reported: reported.slice( 0, 2 ), discardHit } );
	setMode( cell, '' );
	await roundThreeMultisite( browser, cell );
}

function docsProbe() {
	const read = ( f ) => ( fs.existsSync( path.join( KEEL_ROOT, f ) ) ? fs.readFileSync( path.join( KEEL_ROOT, f ), 'utf8' ) : '' );
	const settings = read( 'docs/settings.md' );
	const m = settings.match( /### Script Policy[\s\S]*?(?=\n<a id=|\n### |$)/ );
	const section = m ? m[ 0 ] : '';
	const changesets = fs.existsSync( path.join( KEEL_ROOT, '.changeset' ) )
		? fs.readdirSync( path.join( KEEL_ROOT, '.changeset' ) ).map( ( f ) => read( '.changeset/' + f ) ).join( '\n' )
		: '';
	// Only the readme's Script Policy lines: older changelog entries say other
	// things "cannot run" (a breach check, for one) and are not about this setting.
	const readmeLines = read( 'readme.txt' ).split( '\n' ).filter( ( l ) => /script polic|content-security/i.test( l ) ).join( '\n' );
	const policyChangesets = changesets.split( /^---$/m ).filter( ( c ) => /script polic|content-security/i.test( c ) ).join( '\n' );
	const texts = [ section, readmeLines, policyChangesets ].join( '\n' );
	const promise = /won[’']t run|will not run|cannot run|can[’']t run/i.test( texts );
	const names = {
		ownScripts: /this site/i.test( section ),
		cache: /cach/i.test( section ),
		notCovered: /admin/i.test( section ) && /login/i.test( section ) && /preview/i.test( section ) && /feed/i.test( section ) && /REST/i.test( section ),
	};
	record( 'P22', '—', section && ! promise && names.ownScripts && names.cache && names.notCovered ? 'PASS' : 'FAIL', { sectionFound: !! section, promise, names } );

	// R15
	const hooks = read( 'docs/hooks.md' );
	const hm = hooks.match( /## Script policy[\s\S]*?(?=\n## |$)/i );
	const all = [ section, readmeLines, policyChangesets, hm ? hm[ 0 ] : '' ].join( '\n' );
	const everyScript = /each script (that )?WordPress didn[’']t print|every script (that )?WordPress didn[’']t print/i.test( all );
	const exactClaim = /exact (address|file|url)/i.test( all );
	const queryQualified = /query/i.test( all );
	record( 'R15', '—', ! everyScript && ( ! exactClaim || queryQualified ) ? 'PASS' : 'FAIL', { everyScript, exactClaim, queryQualified } );
}

// ---- Round 3 (docs/review/probes/0130-script-policy-release.md) ------------

async function timed( url ) {
	const t0 = process.hrtime.bigint();
	const r = await get( url );
	return { ms: Number( process.hrtime.bigint() - t0 ) / 1e6, r };
}

function median( a ) {
	const b = [ ...a ].sort( ( x, y ) => x - y );
	return b[ Math.floor( b.length / 2 ) ];
}

// Keel's added time: median with Report only minus median with it off, from 7
// alternating requests each after one warm-up each. Leaves the setting in Report only.
async function keelAdded( cell, pathname ) {
	const on = [];
	const off = [];
	let last = null;
	for ( let i = 0; i < 8; i++ ) {
		setMode( cell, '' );
		const a = await timed( cell.base + pathname );
		setMode( cell, 'report' );
		const b = await timed( cell.base + pathname );
		if ( i > 0 ) {
			off.push( a.ms );
			on.push( b.ms );
		}
		last = b.r;
	}
	return { addedMs: Math.round( median( on ) - median( off ) ), onMs: Math.round( median( on ) ), offMs: Math.round( median( off ) ), res: last };
}

function setsEqual( a, b ) {
	return a.size === b.size && [ ...a ].every( ( x ) => b.has( x ) );
}

const CDN_TEST_JS = 'window.LAB_PORT = 1;\n';

async function roundThree( browser, cell ) {
	const n = cell.name;
	wp( cell, [ 'eval', UNINSTALL_PHP ] );
	setMode( cell, 'report' );
	const base = await get( cell.base + '/' );
	const baseSrc = allSources( base );
	const inlineText = ( base.body.match( /<script id="lab-local-js-after"[^>]*>([\s\S]*?)<\/script>/ ) || [ null, null ] )[ 1 ];
	const inlineHash = null === inlineText ? null : sha( inlineText );

	// P25
	{
		const baseDep = hasSourceLike( baseSrc, '/lab/dep.js' ).length > 0;
		const bad = {};
		for ( const swap of [ 'classic', 'module', 'template' ] ) {
			const r = await get( cell.base + '/?mapswap=' + swap );
			const changed = ! /type="importmap"/.test( r.body ) || 'template' === swap;
			const hits = hasSourceLike( allSources( r ), '/lab/dep.js' );
			if ( hits.length || ! changed ) {
				bad[ swap ] = { hits, fixtureApplied: changed };
			}
		}
		record( 'P25', n, baseDep && 0 === Object.keys( bad ).length ? 'PASS' : 'FAIL', { baselineApprovesDep: baseDep, bad } );
	}
	// P26
	{
		const bad = {};
		for ( const inert of [ 'template', 'noscript', 'comment' ] ) {
			const r = await get( cell.base + '/?inert=' + inert );
			const src = allSources( r );
			const aHits = hasSourceLike( src, '/lab/a.js' );
			const inl = inlineHash && src.has( inlineHash );
			if ( aHits.length || inl ) {
				bad[ inert ] = { aHits, inlineHashKept: !! inl };
			}
		}
		record( 'P26', n, inlineHash && 0 === Object.keys( bad ).length ? 'PASS' : 'FAIL', { baselineInlineFound: !! inlineHash, bad } );
	}
	// P27
	{
		const ctx = await browser.newContext();
		await ctx.route( /^https?:\/\/cdn\.example\.test(:\d+)?\//, ( route ) => route.fulfill( { status: 200, contentType: 'text/javascript', body: CDN_TEST_JS } ) );
		const bad = {};
		for ( const port of [ '443', '443rev', '80' ] ) {
			const v = await browserVisit( ctx, cell.base + '/?port=' + port, { wait: 2500 } );
			const rep = v.reports.filter( ( t ) => t.includes( '/lab/p.js' ) );
			if ( 1 !== v.flags.LAB_PORT || rep.length ) {
				bad[ port ] = { LAB_PORT: v.flags.LAB_PORT, reports: rep.slice( 0, 1 ) };
			}
		}
		await ctx.close();
		const r = await get( cell.base + '/?port=8443' );
		const h8443 = hasSourceLike( allSources( r ), ':8443' );
		if ( h8443.length ) {
			bad[ '8443' ] = { hits: h8443 };
		}
		record( 'P27', n, 0 === Object.keys( bad ).length ? 'PASS' : 'FAIL', { bad } );
	}
	// P28
	{
		const t = await keelAdded( cell, '/?lab=bare&big=5000' );
		record( 'P28', n, t.addedMs <= 25 ? 'PASS' : 'FAIL', { addedMs: t.addedMs, onMs: t.onMs, offMs: t.offMs, bytes: t.res.body.length } );
	}
	// P29
	{
		const detail = {};
		let ok = true;
		for ( const kb of [ 5000, 20000 ] ) {
			const t = await keelAdded( cell, '/?big=' + kb );
			const sent = anyKeelPolicy( t.res ).length > 0;
			const src = allSources( t.res );
			const whole = ! sent || setsEqual( src, baseSrc );
			detail[ kb ] = { addedMs: t.addedMs, onMs: t.onMs, offMs: t.offMs, policySent: sent, whole, missing: sent ? difference( baseSrc, src ).slice( 0, 3 ) : [] };
			ok = ok && t.addedMs <= 100 && whole;
		}
		record( 'P29', n, ok ? 'PASS' : 'FAIL', detail );
	}
	// P30
	{
		const t = await keelAdded( cell, '/?many=10000' );
		record( 'P30', n, t.addedMs <= 250 ? 'PASS' : 'FAIL', { addedMs: t.addedMs, onMs: t.onMs, offMs: t.offMs } );
	}
	// P33
	{
		setMode( cell, 'report' );
		const ctx = await browser.newContext();
		const v = await browserVisit( ctx, cell.base + '/?ctype=quoted&latin=1', { wait: 1500 } );
		await ctx.close();
		const r = await get( cell.base + '/?ctype=quoted&latin=1', { wait: 1500 } );
		const latin = v.reports.filter( ( t ) => /LAB_LATIN|inline script/i.test( t ) );
		record( 'P33', n, latin.length ? 'FAIL' : 'PASS', { browserCharset: v.flags.charset, contentType: headerValues( r, 'content-type' ), policySent: anyKeelPolicy( r ).length > 0, reports: latin.slice( 0, 1 ) } );
	}
	// P32 (7.2 only: it needs the drop-in, which matches that core's cache.php)
	if ( '7.2' === cell.version ) {
		await persistentCacheProbe( cell );
	}
	// The first-round rows after this one expect Report only, as round 2 left it.
	wp( cell, [ 'eval', UNINSTALL_PHP ] );
	setMode( cell, 'report' );
}

async function persistentCacheProbe( cell ) {
	const n = cell.name;
	const drop = path.join( cell.dir, 'wp-content/object-cache.php' );
	const store = path.join( cell.dir, 'wp-content/lab-cache.json' );
	const klass = fs.readFileSync( path.join( __dirname, 'lab-object-cache.php' ), 'utf8' );
	const core = fs.readFileSync( path.join( cell.dir, 'wp-includes/cache.php' ), 'utf8' ).replace( /^<\?php/, '' ).replace( /new WP_Object_Cache\(\)/g, 'new Keel_Lab_Object_Cache()' );
	fs.writeFileSync( drop, klass + '\n' + core );
	if ( fs.existsSync( store ) ) {
		fs.unlinkSync( store );
	}
	try {
		const ext = wp( cell, [ 'eval', "echo wp_using_ext_object_cache() && $GLOBALS['wp_object_cache'] instanceof Keel_Lab_Object_Cache ? 'yes' : 'no';" ] );
		wp( cell, [ 'eval', UNINSTALL_PHP ] );
		setMode( cell, 'report' );
		const r1 = await get( cell.base + '/?many=300&labreq=p32a' );
		const warnA = siteHealthWarns( cell );
		setMode( cell, '' );
		setMode( cell, 'report' );
		const warnB = siteHealthWarns( cell );
		await new Promise( ( resolve ) => setTimeout( resolve, 2100 ) );
		await get( cell.base + '/?many=300&labreq=p32b' );
		const warnC = siteHealthWarns( cell );
		await new Promise( ( resolve ) => setTimeout( resolve, 2100 ) );
		await get( cell.base + '/?many=300&labreq=p32c' );
		const wB = writesFor( cell, 'p32b' );
		const wC = writesFor( cell, 'p32c' );
		const ok = 'yes' === ext && 0 === anyKeelPolicy( r1 ).length && warnA.length > 0 && 0 === warnB.length && warnC.length > 0 && 0 === wC.length;
		record( 'P32', n, ok ? 'PASS' : 'FAIL', { persistentCache: ext, warnAfterFirst: warnA.length, warnAfterOffOn: warnB.length, warnAfterSecond: warnC.length, secondWrites: wB.length, thirdWrites: wC } );
	} finally {
		fs.unlinkSync( drop );
		if ( fs.existsSync( store ) ) {
			fs.unlinkSync( store );
		}
	}
}

function setNetworkPolicy( cell, value ) {
	const v = null === value ? 'unset( $s[\'script_policy\'] );' : `$s['script_policy'] = '${ value }';`;
	return wp( cell, [ 'eval', `$s = get_site_option( KEEL_DEFAULTS_NETWORK_OPTION, array() ); $s = is_array( $s ) ? $s : array(); ${ v } update_site_option( KEEL_DEFAULTS_NETWORK_OPTION, $s ); echo keel_defaults_get( 'script_policy' );` ] );
}

async function roundThreeMultisite( browser, cell ) {
	const n = cell.name;
	// P31
	{
		wp( cell, [ 'eval', UNINSTALL_PHP ] );
		setMode( cell, '' );
		const on = setNetworkPolicy( cell, 'report' );
		const r = await get( cell.base + '/?many=300&labreq=p31' );
		const warnA = siteHealthWarns( cell );
		const off = setNetworkPolicy( cell, '' );
		setNetworkPolicy( cell, 'report' );
		const warnB = siteHealthWarns( cell );
		setNetworkPolicy( cell, null );
		const ok = 'report' === on && '' === off && 0 === anyKeelPolicy( r ).length && warnA.length > 0 && 0 === warnB.length;
		record( 'P31', n, ok ? 'PASS' : 'FAIL', { effectiveOn: on, effectiveOff: off, warnAfterOverflow: warnA.length, warnAfterOffOn: warnB.map( ( w ) => w.label ) } );
	}
	// P34
	{
		wp( cell, [ 'eval', UNINSTALL_PHP ] );
		const old = wp( cell, [ 'option', 'get', 'blog_charset' ] );
		wp( cell, [ 'option', 'update', 'blog_charset', 'ISO-8859-1' ] );
		setMode( cell, 'report' );
		const ctx = await browser.newContext();
		const v = await browserVisit( ctx, cell.base + '/?ctype=bare&latin=1&leaveswitched=1', { wait: 1500 } );
		await ctx.close();
		const r = await get( cell.base + '/?ctype=bare&latin=1&leaveswitched=1', { wait: 1500 } );
		wp( cell, [ 'option', 'update', 'blog_charset', old || 'UTF-8' ] );
		const latin = v.reports.filter( ( t ) => /LAB_LATIN|inline script/i.test( t ) );
		record( 'P34', n, latin.length ? 'FAIL' : 'PASS', { browserCharset: v.flags.charset, contentType: headerValues( r, 'content-type' ), policySent: anyKeelPolicy( r ).length > 0, reports: latin.slice( 0, 1 ) } );
		setMode( cell, '' );
		wp( cell, [ 'eval', UNINSTALL_PHP ] );
	}
}

function docsProbeRoundThree() {
	const read = ( f ) => ( fs.existsSync( path.join( KEEL_ROOT, f ) ) ? fs.readFileSync( path.join( KEEL_ROOT, f ), 'utf8' ) : '' );
	const section = docsSection();
	const pick = ( text ) => {
		const lines = text.split( '\n' );
		const feature = lines.filter( ( l ) => /\*\*Script Policy\*\*/.test( l ) ).join( '\n' );
		const cl = ( text.match( /== Changelog ==\s*\n+= [^=\n]+ =\n([\s\S]*?)\n= / ) || [ '', '' ] )[ 1 ].split( '\n' ).filter( ( l ) => /script polic/i.test( l ) ).join( '\n' );
		const un = ( text.match( /== Upgrade Notice ==\s*\n+= [^=\n]+ =\n([^\n]*)/ ) || [ '', '' ] )[ 1 ];
		return { feature, changelog: cl, upgrade: un };
	};
	const readme = pick( read( 'readme.txt' ) );
	const enCa = pick( read( 'docs/readme-en_CA.txt' ) );
	const texts = { readmeFeature: readme.feature, readmeChangelog: readme.changelog, readmeUpgrade: readme.upgrade, enCaFeature: enCa.feature, enCaChangelog: enCa.changelog, enCaUpgrade: enCa.upgrade, settings: section };
	const OVER = /(didn[’']t|did not|doesn[’']t|does not|never|not)\s+(come|came|reach(ed)?|go|went|arrive[ds]?)(\s+(on|onto|to|into))?(\s+the\s+page)?\s+(through|via|from|by)\s+WordPress|not\s+(loaded|printed|added)\s+(by|through)\s+WordPress|WordPress\s+(didn[’']t|did not|doesn[’']t|does not)\s+(load|print|add)/i;
	// A claim about what gets reported: a sentence that says report, list, catch
	// or spot and describes the scripts by what WordPress didn't do. "Trusts this
	// site's scripts, including ones WordPress didn't load" is not one.
	const over = [];
	for ( const [ k, t ] of Object.entries( texts ) ) {
		for ( const sentence of t.split( /(?<=[.!?])\s+/ ) ) {
			if ( /\b(report(s|ed)?|list(s|ed)?|catch(es)?|spot)\b/i.test( sentence ) && OVER.test( sentence ) ) {
				over.push( `${ k }: ${ sentence.match( OVER )[ 0 ] }` );
			}
		}
	}
	const SELF = /(own site|this site|same site|your site)[^.]*\b(allowed|aren[’']t reported|not reported|trusted)|\ballow(s|ed)?\b[^.]*(own site|this site|'self')/i;
	const selfMissing = [ [ 'readmeFeature', readme.feature ], [ 'enCaFeature', enCa.feature ], [ 'settings', section ] ].filter( ( [ , t ] ) => ! SELF.test( t ) ).map( ( [ k ] ) => k );
	const borrow = section.split( /(?<=[.!?])\s+/ ).some( ( t ) => /inject/i.test( t ) && /approv/i.test( t ) && /(can[’']t|cannot|can not|never)\s+(borrow|keep|preserve|reuse|steal)\b/i.test( t ) );
	const future = /future enforc[^.]*would (stop|block)|what (a|an) (future )?enforc\w* (mode|policy) would (stop|block)/i.test( section );
	const found = Object.entries( texts ).filter( ( [ , t ] ) => ! t ).map( ( [ k ] ) => k );
	const ok = 0 === over.length && 0 === selfMissing.length && ! borrow && ! future && 0 === found.length;
	record( 'P35', '—', ok ? 'PASS' : 'FAIL', { overpromise: over, selfNotMentioned: selfMissing, injectedCantBorrow: borrow, futureEnforcement: future, notFound: found } );
}

( async () => {
	fs.mkdirSync( OUT, { recursive: true } );
	const browser = await chromium.launch();
	const head = execFileSync( 'git', [ '-C', KEEL_ROOT, 'rev-parse', '--short', 'HEAD' ], { encoding: 'utf8' } ).trim();
	console.log( `Keel ${ head }; cells: ${ CELLS.map( ( c ) => c.name ).join( ', ' ) }` );
	for ( const cell of CELLS ) {
		try {
			if ( 'multi' === cell.kind ) {
				await runMultisite( browser, cell );
			} else {
				await runCell( browser, cell );
			}
		} catch ( e ) {
			record( 'ERR', cell.name, 'FAIL', { error: String( e ).slice( 0, 400 ) } );
		}
	}
	docsProbe();
	docsProbeRoundThree();
	await browser.close();
	const graded = results.filter( ( r ) => 'PASS' === r.grade || 'FAIL' === r.grade );
	const failed = graded.filter( ( r ) => 'FAIL' === r.grade );
	const summary = `${ graded.length - failed.length } of ${ graded.length } graded checks passed; ${ results.filter( ( r ) => 'REPORT' === r.grade ).length } recorded for Dan`;
	console.log( summary );
	fs.writeFileSync( path.join( OUT, 'results.json' ), JSON.stringify( { head, summary, results }, null, 2 ) );
	fs.writeFileSync(
		path.join( OUT, 'results.txt' ),
		[ `Keel ${ head }`, summary, '', ...results.map( ( r ) => `${ r.grade.padEnd( 7 ) } ${ r.id.padEnd( 4 ) } ${ r.cell.padEnd( 4 ) } ${ JSON.stringify( r.detail ) }` ) ].join( '\n' ) + '\n'
	);
	process.exit( failed.length ? 1 : 0 );
} )();
