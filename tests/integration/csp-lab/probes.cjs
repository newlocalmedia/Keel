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
const fs = require( 'fs' );
const http = require( 'http' );
const path = require( 'path' );
const { chromium } = require( 'playwright' );

const LAB = process.env.LAB || '/tmp/keel-csp-lab';
const WPCLI = ( process.env.WP || 'wp' ).split( ' ' );
const OUT = process.argv[ 2 ] || path.join( LAB, 'results' );
const KEEL_ROOT = path.resolve( __dirname, '../../..' );
const CELLS = ( process.env.CELLS || 'w68:6.8:8068 w69:6.9:8069 w72:7.2:8072' )
	.split( /\s+/ )
	.filter( Boolean )
	.map( ( c ) => {
		const [ name, version, port ] = c.split( ':' );
		return { name, version, base: `http://127.0.0.1:${ port }`, dir: path.join( LAB, name ) };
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
		record( 'P9', n, ok ? 'PASS' : 'FAIL', { onWrapped, offWrapped, refusedWhileOn: refused, reportedInReportOnly: reported, enforceDialog: E ? E.jsonp.dialog : 'NOT RUN', offNormal } );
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
			grade = 'REPORT'; // No header: whether the overflow was signalled is Dan's call on the signal.
		}
		record( 'P16', n, grade, { status: r.status, headerLineBytes: bytes, reports: own.length, ranMany: v.flags.LAB_MANY } );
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

	setMode( cell, '' );
	await ctx.close();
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
}

( async () => {
	fs.mkdirSync( OUT, { recursive: true } );
	const browser = await chromium.launch();
	const head = execFileSync( 'git', [ '-C', KEEL_ROOT, 'rev-parse', '--short', 'HEAD' ], { encoding: 'utf8' } ).trim();
	console.log( `Keel ${ head }; cells: ${ CELLS.map( ( c ) => c.name ).join( ', ' ) }` );
	for ( const cell of CELLS ) {
		try {
			await runCell( browser, cell );
		} catch ( e ) {
			record( 'ERR', cell.name, 'FAIL', { error: String( e ).slice( 0, 400 ) } );
		}
	}
	docsProbe();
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
