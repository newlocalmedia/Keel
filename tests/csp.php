<?php
/**
 * The script policy approves only scripts WordPress printed, never injected ones.
 *
 * Hashing whatever is in the page would pass a naive test and protect nothing,
 * so the forged and unmarked scripts here are the assertions that matter.
 *
 * Run: php tests/csp.php
 *
 * @package keel
 */

// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedScript, WordPress.WP.AlternativeFunctions.parse_url_parse_url, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Sample markup, a stub, and the CSP hash format.

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['keel_directives'] = null;

function apply_filters( $hook, $value ) {
	return null === $GLOBALS['keel_directives'] ? $value : ( $GLOBALS['keel_directives'] )( $value );
}
function wp_parse_url( $url ) {
	return parse_url( $url );
}

/**
 * Just enough of core's tag processor for script tags.
 */
class WP_HTML_Tag_Processor {
	private $html;
	private $at = 0;
	private $tag;
	public function __construct( $html ) {
		$this->html = $html;
	}
	public function next_tag( $name ) {
		if ( ! preg_match( '~<script\b([^>]*)>(.*?)</script>~s', $this->html, $m, PREG_OFFSET_CAPTURE, $this->at ) ) {
			return false;
		}
		$this->tag = array( $m[1][0], $m[1][1], $m[2][0] );
		$this->at  = $m[1][1];
		return true;
	}
	public function get_attribute( $name ) {
		return preg_match( '~\s' . preg_quote( $name, '~' ) . '(?:="([^"]*)")?(?=\s|$)~', $this->tag[0], $m ) ? ( $m[1] ?? true ) : null;
	}
	public function remove_attribute( $name ) {
		$new        = preg_replace( '~\s' . preg_quote( $name, '~' ) . '(="[^"]*")?~', '', $this->tag[0] );
		$this->html = substr_replace( $this->html, $new, $this->tag[1], strlen( $this->tag[0] ) );
		$this->tag  = array( $new, $this->tag[1], $this->tag[2] );
	}
	public function get_modifiable_text() {
		return $this->tag[2];
	}
	public function get_updated_html() {
		return $this->html;
	}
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

$t    = str_repeat( 'a', 32 );
$html = '<script id="ok" data-keel-csp="' . $t . "\">\r\nok()\r\n</script>"
	. '<script>injected()</script>'
	. '<script data-keel-csp="guess">forged()</script>'
	. '<script data-keel-csp>bare()</script>'
	. '<script src="https://Stats.example.com/a.js?x=1" data-keel-csp="' . $t . '"></script>'
	. '<script src="//cdn.example.com:8443/b.js" data-keel-csp="' . $t . '"></script>'
	. '<script src="/local.js" data-keel-csp="' . $t . '"></script>'
	. '<script src="https://evil.example.com/x.js"></script>';

list( $out, $sources ) = keel_defaults_csp_collect( $html, $t );

keel_assert(
	array( keel_hash( "\nok()\n" ), 'https://stats.example.com', 'cdn.example.com:8443' ) === $sources,
	'Only marked scripts are approved, with line endings as a browser hashes them (got: ' . implode( ' ', $sources ) . ').'
);
keel_assert( false === strpos( $out, 'data-keel-csp' ), 'Every mark is removed, forged ones included.' );
keel_assert( false === strpos( $out, $t ), 'The token never reaches the visitor.' );
keel_assert( 7 === substr_count( str_replace( 'id="ok"', '', $out ), '<script' ) - 1, 'No script is lost.' );

$policy = keel_defaults_csp_policy( $sources, 'report' );
keel_assert( 0 === strpos( $policy, "script-src 'self' 'report-sample' 'sha256-" ), 'script-src starts with this site.' );
keel_assert( false !== strpos( $policy, "; object-src 'none'; base-uri 'self'" ), 'Plugins and the base URL are locked.' );
keel_assert( false === strpos( $policy, 'unsafe-inline' ), 'Inline scripts are never allowed wholesale.' );

$GLOBALS['keel_directives'] = function ( $d ) {
	$d['script-src'][]  = 'https://ok.example.com';
	$d['script-src'][]  = "https://a.example.com; script-src 'unsafe-inline'";
	$d['script-src'][]  = "https://b.example.com\n";
	$d['bad directive'] = array( 'x' );
	return $d;
};
$policy                     = keel_defaults_csp_policy( array(), 'enforce' );
keel_assert( false !== strpos( $policy, 'https://ok.example.com' ), 'The filter can add a host.' );
keel_assert( false === strpos( $policy, 'unsafe-inline' ) && false === strpos( $policy, "\n" ) && false === strpos( $policy, 'bad' ), 'A malformed source or directive is dropped.' );

keel_assert( keel_defaults_csp_header_present( array( 'content-security-policy: x' ), 'Content-Security-Policy' ), 'An existing policy is found in any case.' );
keel_assert( ! keel_defaults_csp_header_present( array( 'Content-Security-Policy-Report-Only: x' ), 'Content-Security-Policy' ), 'A report-only policy is not mistaken for an enforced one.' );
keel_assert( keel_defaults_csp_token() === keel_defaults_csp_token() && 32 === strlen( keel_defaults_csp_token() ), 'One token per request.' );

if ( $fail ) {
	fwrite( STDERR, "csp: {$fail} assertions failed\n" );
	exit( 1 );
}
echo "csp: all assertions passed\n";
