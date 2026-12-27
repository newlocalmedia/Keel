<?php
/**
 * Script policy: an opt-in Content-Security-Policy for the public site.
 *
 * Pages are often served from a cache, so a nonce would be the same for every
 * visitor. Inline scripts are approved by hash instead. The hash is only worth
 * something if an injected script doesn't get one, so Keel never hashes whatever
 * it finds in the page. It marks each script as WordPress prints it, with a token
 * made for that request, and approves only the scripts carrying the mark.
 *
 * @package Keel
 */

defined( 'ABSPATH' ) || exit;

/**
 * The attribute that marks a script printed through WordPress's own functions.
 */
const KEEL_CSP_MARK = 'data-keel-csp';

/**
 * This request's marker value. Unguessable, so content can't forge it.
 *
 * @return string
 */
function keel_defaults_csp_token() {
	static $token = null;

	if ( null === $token ) {
		$token = bin2hex( random_bytes( 16 ) );
	}

	return $token;
}

/**
 * Start marking scripts, only once a front-end page is about to be buffered.
 *
 * Nothing is marked anywhere else, because nothing there would remove the mark.
 *
 * @return void
 */
function keel_defaults_csp_start() {
	if ( is_customize_preview() ) {
		return;
	}

	add_filter( 'wp_script_attributes', 'keel_defaults_csp_mark_script', PHP_INT_MAX );
	add_filter( 'wp_inline_script_attributes', 'keel_defaults_csp_mark_script', PHP_INT_MAX );
}

/**
 * Mark one script tag.
 *
 * @param array $attributes Script tag attributes.
 * @return array
 */
function keel_defaults_csp_mark_script( $attributes ) {
	$attributes[ KEEL_CSP_MARK ] = keel_defaults_csp_token();
	return $attributes;
}

/**
 * Send the policy for a finished page, and take the marks back out.
 *
 * @param string $html Finished page.
 * @return string
 */
function keel_defaults_csp_finish( $html ) {
	if ( is_customize_preview() ) {
		return $html;
	}

	list( $html, $sources ) = keel_defaults_csp_collect( $html, keel_defaults_csp_token() );

	$mode = keel_defaults_get( 'script_policy' );
	$name = 'enforce' === $mode ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only';

	// Browsers apply every policy they receive, so a second one can only break
	// what the first allows. Leave a policy that is already there alone.
	if ( headers_sent() || keel_defaults_csp_header_present( headers_list(), $name ) ) {
		return $html;
	}

	$policy = keel_defaults_csp_policy( $sources, $mode );
	if ( '' !== $policy ) {
		header( $name . ': ' . $policy );
	}

	return $html;
}

/**
 * Read the approved sources from marked scripts, and remove every mark.
 *
 * @param string $html  Page HTML.
 * @param string $token This request's marker value.
 * @return array{0: string, 1: string[]} Cleaned HTML, and the approved sources.
 */
function keel_defaults_csp_collect( $html, $token ) {
	$sources = array();
	$tags    = new WP_HTML_Tag_Processor( $html );

	while ( $tags->next_tag( 'SCRIPT' ) ) {
		$mark = $tags->get_attribute( KEEL_CSP_MARK );
		if ( null === $mark ) {
			continue;
		}
		$tags->remove_attribute( KEEL_CSP_MARK );

		if ( ! is_string( $mark ) || ! hash_equals( $token, $mark ) ) {
			continue;
		}

		$src = $tags->get_attribute( 'src' );
		if ( is_string( $src ) ) {
			$sources[] = keel_defaults_csp_origin( $src );
			continue;
		}

		// Browsers hash the text after normalizing line endings.
		$text      = str_replace( array( "\r\n", "\r" ), "\n", $tags->get_modifiable_text() );
		$sources[] = "'sha256-" . base64_encode( hash( 'sha256', $text, true ) ) . "'"; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The CSP hash format.
	}

	return array( $tags->get_updated_html(), array_values( array_unique( array_filter( $sources ) ) ) );
}

/**
 * The origin of a script URL, or '' for one on this site or without a host.
 *
 * @param string $src Script URL.
 * @return string
 */
function keel_defaults_csp_origin( $src ) {
	$parts = wp_parse_url( $src );
	if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
		return ''; // Relative, so 'self' covers it.
	}

	$scheme = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) . '://' : '';
	$port   = isset( $parts['port'] ) ? ':' . $parts['port'] : '';

	return $scheme . strtolower( $parts['host'] ) . $port;
}

/**
 * Build the policy value.
 *
 * It covers scripts, plugins and the base URL, and nothing else. Styles, images,
 * frames and connections stay unrestricted.
 *
 * @param string[] $sources Approved script sources.
 * @param string   $mode    `report` or `enforce`.
 * @return string
 */
function keel_defaults_csp_policy( $sources, $mode ) {
	$directives = array(
		'script-src' => array_merge( array( "'self'", "'report-sample'" ), $sources ),
		'object-src' => array( "'none'" ),
		'base-uri'   => array( "'self'" ),
	);

	/**
	 * Filters the script policy before it is sent.
	 *
	 * @param array  $directives Directive name => list of sources.
	 * @param string $mode       `report` or `enforce`.
	 */
	$directives = apply_filters( 'keel_csp_directives', $directives, $mode );
	$parts      = array();

	foreach ( (array) $directives as $directive => $values ) {
		if ( ! preg_match( '/^[a-z-]+$/', (string) $directive ) ) {
			continue;
		}

		// A space, comma or semicolon inside one value would start another.
		$values  = array_filter(
			(array) $values,
			function ( $value ) {
				return is_string( $value ) && preg_match( '/^[^\s,;]+$/D', $value );
			}
		);
		$parts[] = trim( $directive . ' ' . implode( ' ', array_unique( $values ) ) );
	}

	return implode( '; ', $parts );
}

/**
 * Whether a response header has already been set, whatever its letter case.
 *
 * @param string[] $headers Header lines, as from headers_list().
 * @param string   $name    Header name.
 * @return bool
 */
function keel_defaults_csp_header_present( $headers, $name ) {
	foreach ( $headers as $header ) {
		if ( 0 === stripos( $header, $name . ':' ) ) {
			return true;
		}
	}

	return false;
}
