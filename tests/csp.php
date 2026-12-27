<?php
/**
 * The script policy's pure parts: what gets recorded, how a URL becomes a
 * source, and how the header is built and checked.
 *
 * This is not the test that the policy protects anything. Whether injected
 * markup can borrow an approval, and whether WordPress's own scripts pass in a
 * browser, is proved on real WordPress by tests/integration/csp-lab/ (probes in
 * docs/review/probes/437-script-policy.md). The stubs here stand in for
 * WordPress 6.9, where core prints the inline text as it is.
 *
 * Run: php tests/csp.php
 *
 * @package keel
 */

// phpcs:disable WordPress.WP.AlternativeFunctions.parse_url_parse_url, WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Stubs, and the CSP hash format.

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'WEEK_IN_SECONDS', 604800 );

$GLOBALS['keel_directives'] = null;

function apply_filters( $hook, $value ) {
	return null === $GLOBALS['keel_directives'] ? $value : ( $GLOBALS['keel_directives'] )( $value );
}
function wp_parse_url( $url ) {
	return parse_url( $url );
}
function home_url( $path = '' ) {
	return 'https://site.example' . $path;
}
function is_wp_version_compatible( $version ) {
	return version_compare( '6.9', $version, '>=' );
}

require dirname( __DIR__ ) . '/includes/csp.php';

$fail = 0;
function keel_assert( $cond, $msg ) {
	global $fail;
	if ( ! $cond ) {
		++$fail;
		fwrite( STDERR, "Assertion failed: {$msg}\n" );
	}
}
function keel_hash( $text ) {
	return "'sha256-" . base64_encode( hash( 'sha256', $text, true ) ) . "'";
}

// Nothing is approved before WordPress prints anything.
keel_assert( array() === keel_defaults_csp_approved(), 'Nothing is approved at the start of a request.' );

// The filters hand back the attributes untouched: nothing is added to the page.
$attrs = array( 'id' => 'a-js' );
keel_assert( $attrs === keel_defaults_csp_record_inline( $attrs, "\nok()\r\n" ), 'Recording an inline script leaves its attributes alone.' );
keel_assert( array( 'src' => 'https://cdn.example.com/a.js' ) === keel_defaults_csp_record_script( array( 'src' => 'https://cdn.example.com/a.js' ) ), 'Recording a script file leaves its attributes alone.' );

$approved = keel_defaults_csp_approved();
keel_assert( in_array( keel_hash( "\nok()\n" ), $approved, true ), 'An inline script is approved by the hash of its text, line endings as a browser reads them.' );
keel_assert( in_array( 'https://cdn.example.com/a.js', $approved, true ), 'A file on another host is approved by its exact address.' );
keel_assert( ! in_array( 'https://cdn.example.com', $approved, true ), 'The other host as a whole is not approved.' );

// Data blocks never run, so they get no hash.
$before = count( keel_defaults_csp_approved() );
keel_defaults_csp_record_inline( array( 'type' => 'application/json' ), '{"a":1}' );
keel_defaults_csp_record_inline( array( 'type' => 'Application/LD+JSON ' ), '{"b":2}' );
keel_defaults_csp_record_inline( array( 'type' => 'text/template' ), '<p>x</p>' );
keel_assert( count( keel_defaults_csp_approved() ) === $before, 'JSON, JSON-LD and template blocks get no approval.' );

// Scripts that do run, whatever the spelling of their type.
foreach ( array( 'module', 'text/javascript', 'speculationrules', ' TEXT/JavaScript ' ) as $i => $type ) {
	keel_defaults_csp_record_inline( array( 'type' => $type ), "run{$i}()" );
	keel_assert( in_array( keel_hash( "run{$i}()" ), keel_defaults_csp_approved(), true ), "A script of type '{$type}' is approved." );
}

// An import map's modules on other hosts are approved file by file.
$map = '{"imports":{"x":"https://mods.example.com/x.js","y":"/wp-includes/y.js"},"scopes":{"/s/":{"z":"https://mods.example.com/z.js"}}}';
keel_defaults_csp_record_inline( array( 'type' => 'importmap' ), $map );
$approved = keel_defaults_csp_approved();
keel_assert( in_array( keel_hash( $map ), $approved, true ), 'The import map itself is approved.' );
keel_assert( in_array( 'https://mods.example.com/x.js', $approved, true ) && in_array( 'https://mods.example.com/z.js', $approved, true ), 'Each module on another host that the import map names is approved.' );

// How a URL becomes a source.
$cases = array(
	'https://Stats.Example.com/a.js?x=1'          => 'https://stats.example.com/a.js',
	'//cdn.example.com:8443/b.js'                 => 'cdn.example.com:8443/b.js',
	'https://cdn.example.com/a b;c,d\'e.js'       => 'https://cdn.example.com/a%20b%3Bc%2Cd%27e.js',
	'https://cdn.example.com/dir/'                => '',
	'https://cdn.example.com'                     => '',
	'/local.js'                                   => '',
	'https://site.example/wp-includes/x.js'       => '',
	'https://site.example:443/x.js'               => '',
	'http://site.example/x.js'                    => 'http://site.example/x.js',
	'javascript:alert(1)'                         => '',
	'data:text/javascript,alert(1)'               => '',
	'https://cdn.example.com/a.js&amp;b'          => 'https://cdn.example.com/a.js&b',
	"https://evil.example.com\n; script-src *"    => '',
);
foreach ( $cases as $src => $want ) {
	$got = keel_defaults_csp_url_source( $src );
	keel_assert( $want === $got, 'Source for ' . json_encode( $src ) . " is '{$want}' (got '{$got}')." );
}

// The policy.
$policy = keel_defaults_csp_policy( array( keel_hash( 'a' ), 'https://cdn.example.com/a.js' ), 'report' );
keel_assert( 0 === strpos( $policy, "script-src 'self' 'report-sample'" ), 'script-src starts with this site.' );
keel_assert( false !== strpos( $policy, "object-src 'none'" ) && false !== strpos( $policy, "base-uri 'self'" ), 'Plugins and the base URL are locked.' );
keel_assert( false === strpos( $policy, 'unsafe-inline' ) && false === strpos( $policy, "'unsafe-eval'" ), 'Inline scripts and eval are never allowed wholesale.' );

$GLOBALS['keel_directives'] = function ( $d ) {
	$d['script-src'][]    = 'https://ok.example.com/w.js';
	$d['script-src'][]    = "https://a.example.com; script-src 'unsafe-inline'";
	$d['script-src'][]    = "https://b.example.com\n";
	$d['script-src'][]    = "https://c.example.com\0";
	$d['script-src'][]    = 'https://d.example.com,https://e.example.com';
	$d['bad directive']   = array( 'x' );
	$d["img-src\n"]       = array( 'x' );
	$d[7]                 = array( 'x' );
	return $d;
};
$policy                     = keel_defaults_csp_policy( array(), 'report' );
$GLOBALS['keel_directives'] = null;
keel_assert( false !== strpos( $policy, 'https://ok.example.com/w.js' ), 'The filter can add a source.' );
keel_assert( false === strpos( $policy, 'unsafe-inline' ) && false === strpos( $policy, "\n" ) && false === strpos( $policy, "\0" ) && false === strpos( $policy, ',' ), 'A source with a space, comma, semicolon or control byte is dropped.' );
keel_assert( false === strpos( $policy, 'bad' ) && false === strpos( $policy, 'img-src' ) && false === strpos( $policy, '7 x' ), 'A malformed directive name is dropped.' );

// Other policies.
keel_assert( keel_defaults_csp_script_policy_present( array( "content-security-policy-report-only: default-src 'self'" ) ), 'Another policy with default-src governs scripts.' );
keel_assert( keel_defaults_csp_script_policy_present( array( "Content-Security-Policy: frame-ancestors 'self'; Script-Src 'none'" ) ), 'A script-src after another directive is found, in any case.' );
keel_assert( keel_defaults_csp_script_policy_present( array( "Content-Security-Policy: frame-ancestors 'self', script-src-elem 'none'" ) ), 'A second policy in one header line is read too.' );
keel_assert( ! keel_defaults_csp_script_policy_present( array( "Content-Security-Policy: frame-ancestors 'self'" ) ), "Core's frame-ancestors policy doesn't count as a script policy." );
keel_assert( ! keel_defaults_csp_script_policy_present( array( 'X-Script-Src: script-src x' ) ), 'Only policy headers count.' );

// Only HTML runs scripts.
keel_assert( keel_defaults_csp_is_html( array() ), "With no Content-Type, PHP's text/html default applies." );
keel_assert( keel_defaults_csp_is_html( array( 'Content-Type: text/html; charset=UTF-8' ) ), 'An HTML page gets a policy.' );
keel_assert( ! keel_defaults_csp_is_html( array( 'content-type: application/json' ) ), 'A JSON answer gets none.' );

// Printed text on 6.9 is the filter's text as it is.
keel_assert( "\nx()\n" === keel_defaults_csp_printed_text( array(), "\nx()\n" ), 'Before 7.0 the hashed text is the text core prints.' );

if ( $fail ) {
	fwrite( STDERR, "csp: {$fail} assertions failed\n" );
	exit( 1 );
}
echo "csp: all assertions passed\n";
