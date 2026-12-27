<?php
/**
 * Script policy: an opt-in Content-Security-Policy-Report-Only header for the
 * public site.
 *
 * Pages are often served from a cache, so a nonce would be the same for every
 * visitor. Inline scripts are approved by hash instead, and scripts from other
 * hosts by their exact URL.
 *
 * Approvals are recorded at the moment WordPress prints a script, from the
 * script text and `src` that WordPress itself hands to the
 * `wp_inline_script_attributes` and `wp_script_attributes` filters. The finished
 * page is never read to decide what to approve, and nothing is added to the
 * page. Injected markup has nothing to borrow: a tag that merges with one of
 * WordPress's own tags keeps the injected `src` or text, which was never
 * recorded. A script changed after WordPress printed it (a minifier, or a
 * `script_loader_tag` filter that moves it to another host) stops matching, and
 * the report shows it.
 *
 * This release only reports. Nothing is blocked.
 *
 * @package Keel
 */

defined( 'ABSPATH' ) || exit;

/**
 * Largest header line Keel sends, name included. Many proxies and servers
 * refuse a response whose headers pass 8 KB, so a bigger policy is not sent.
 */
const KEEL_CSP_MAX_HEADER_BYTES = 8192;

/**
 * Option that remembers the last page whose policy was too large to send.
 */
const KEEL_CSP_OVERFLOW_OPTION = 'keel_csp_overflow';

/**
 * Hook into the page buffer, unless this is a Customizer preview.
 *
 * Runs at `wp_before_include_template`, just before core decides whether to
 * buffer the page (priority 1000). Registering the buffer filter is itself what
 * asks core to buffer, so a preview never registers it.
 *
 * @return void
 */
function keel_defaults_csp_register() {
	if ( is_customize_preview() ) {
		return;
	}

	add_action( 'wp_template_enhancement_output_buffer_started', 'keel_defaults_csp_start' );
	add_filter( 'wp_template_enhancement_output_buffer', 'keel_defaults_csp_finish', PHP_INT_MAX );
}

/**
 * Start recording the scripts WordPress prints, once the page is buffered.
 *
 * @return void
 */
function keel_defaults_csp_start() {
	add_filter( 'wp_script_attributes', 'keel_defaults_csp_record_script', PHP_INT_MAX );
	add_filter( 'wp_inline_script_attributes', 'keel_defaults_csp_record_inline', PHP_INT_MAX, 2 );
}

/**
 * The approvals recorded for this request, in the order they were recorded.
 *
 * @param string|null $source A source to add, or null to only read.
 * @return string[]
 */
function keel_defaults_csp_approved( $source = null ) {
	static $sources = array();

	if ( is_string( $source ) && '' !== $source ) {
		$sources[ $source ] = true;
	}

	return array_keys( $sources );
}

/**
 * Record a script file WordPress prints. The attributes are returned unchanged.
 *
 * @param array $attributes Script tag attributes.
 * @return array
 */
function keel_defaults_csp_record_script( $attributes ) {
	if ( is_array( $attributes ) && isset( $attributes['src'] ) && is_string( $attributes['src'] ) ) {
		keel_defaults_csp_approved( keel_defaults_csp_url_source( $attributes['src'] ) );
	}

	return $attributes;
}

/**
 * Record an inline script WordPress prints. The attributes are returned unchanged.
 *
 * Data blocks (JSON, JSON-LD, templates) never run, so they get no hash and
 * cost the header nothing. An import map's own text is hashed, and each module
 * URL it names is approved, because the browser loads those as scripts.
 *
 * @param array  $attributes Script tag attributes.
 * @param string $data       Script text, as core will print it.
 * @return array
 */
function keel_defaults_csp_record_inline( $attributes, $data = '' ) {
	if ( ! is_array( $attributes ) || ! is_string( $data ) ) {
		return $attributes;
	}

	$type = isset( $attributes['type'] ) && is_string( $attributes['type'] ) ? strtolower( trim( $attributes['type'] ) ) : '';
	if ( ! keel_defaults_csp_runs( $type ) ) {
		return $attributes;
	}

	$text = keel_defaults_csp_printed_text( $attributes, $data );
	if ( null === $text ) {
		return $attributes;
	}

	// Browsers hash the text after the HTML parser has normalized line endings.
	$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
	keel_defaults_csp_approved( "'sha256-" . base64_encode( hash( 'sha256', $text, true ) ) . "'" ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The CSP hash format.

	if ( 'importmap' === $type ) {
		foreach ( keel_defaults_csp_import_map_urls( $data ) as $url ) {
			keel_defaults_csp_approved( keel_defaults_csp_url_source( $url ) );
		}
	}

	return $attributes;
}

/**
 * Whether a script element with this `type` runs, per the HTML standard.
 *
 * @param string $type Lowercased, trimmed `type` attribute ('' when absent).
 * @return bool
 */
function keel_defaults_csp_runs( $type ) {
	$runs = array(
		'',
		'module',
		'importmap',
		'speculationrules',
		'application/ecmascript',
		'application/javascript',
		'application/x-ecmascript',
		'application/x-javascript',
		'text/ecmascript',
		'text/javascript',
		'text/javascript1.0',
		'text/javascript1.1',
		'text/javascript1.2',
		'text/javascript1.3',
		'text/javascript1.4',
		'text/javascript1.5',
		'text/jscript',
		'text/livescript',
		'text/x-ecmascript',
		'text/x-javascript',
	);

	return in_array( $type, $runs, true );
}

/**
 * The text a browser will read from the inline script core prints.
 *
 * WordPress 6.9 prints `$data` as it is. From 7.0, core sets it as the text of a
 * tag processor, which can escape it, so the same is done here, as the
 * `wp_inline_script_attributes` documentation in 7.0 describes.
 *
 * @param array  $attributes Final script tag attributes.
 * @param string $data       Script text passed to the filter.
 * @return string|null Null when core would print nothing.
 */
function keel_defaults_csp_printed_text( $attributes, $data ) {
	if ( ! is_wp_version_compatible( '7.0' ) ) {
		return $data;
	}

	$processor = new WP_HTML_Tag_Processor( '<script></script>' );
	$processor->next_tag();
	foreach ( $attributes as $name => $value ) {
		if ( null !== $processor->get_attribute( (string) $name ) ) {
			continue;
		}
		$processor->set_attribute( (string) $name, $value ?? true );
	}

	if ( ! $processor->set_modifiable_text( $data ) ) {
		return null;
	}

	return $processor->get_modifiable_text();
}

/**
 * Every module URL an import map names.
 *
 * @param string $json Import map text.
 * @return string[]
 */
function keel_defaults_csp_import_map_urls( $json ) {
	$map = json_decode( $json, true );
	if ( ! is_array( $map ) ) {
		return array();
	}

	$urls = array();
	if ( isset( $map['imports'] ) && is_array( $map['imports'] ) ) {
		$urls = array_merge( $urls, array_values( $map['imports'] ) );
	}
	if ( isset( $map['scopes'] ) && is_array( $map['scopes'] ) ) {
		foreach ( $map['scopes'] as $scope ) {
			if ( is_array( $scope ) ) {
				$urls = array_merge( $urls, array_values( $scope ) );
			}
		}
	}

	return array_filter( $urls, 'is_string' );
}

/**
 * The policy source for a script URL: the exact file on another host.
 *
 * A source with a path matches that one file, so approving one script on a host
 * doesn't approve everything else on it. Returns '' for this site's own URLs
 * ('self' covers them), relative URLs, and anything that can't be written as one
 * exact file.
 *
 * @param string $src Script URL as WordPress passed it.
 * @return string
 */
function keel_defaults_csp_url_source( $src ) {
	$src   = html_entity_decode( $src, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$parts = wp_parse_url( trim( $src ) );
	if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
		return '';
	}

	$scheme = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : '';
	$host   = strtolower( $parts['host'] );
	$port   = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
	$path   = isset( $parts['path'] ) ? $parts['path'] : '';

	if ( ! in_array( $scheme, array( '', 'http', 'https' ), true ) || ! preg_match( '/^(?:[a-z0-9.-]+|\[[0-9a-f:.]+\])$/D', $host ) ) {
		return '';
	}

	// A path ending in "/" would approve a whole folder.
	if ( '' === $path || '/' === substr( $path, -1 ) ) {
		return '';
	}

	if ( keel_defaults_csp_is_home_origin( $scheme, $host, $port ) ) {
		return '';
	}

	// Commas, semicolons, spaces and quotes would end the source early.
	$path = preg_replace_callback(
		'~[^A-Za-z0-9\-._\~!$&+=:@/%]~',
		function ( $m ) {
			return rawurlencode( $m[0] );
		},
		$path
	);

	return ( '' === $scheme ? '' : $scheme . '://' ) . $host . ( $port ? ':' . $port : '' ) . $path;
}

/**
 * Whether a script URL's origin is the site's own, which 'self' already allows.
 *
 * @param string $scheme Lowercased scheme, or '' for a scheme-relative URL.
 * @param string $host   Lowercased host.
 * @param int    $port   Port, or 0 when none is given.
 * @return bool
 */
function keel_defaults_csp_is_home_origin( $scheme, $host, $port ) {
	$home = wp_parse_url( home_url( '/' ) );
	if ( ! is_array( $home ) || empty( $home['host'] ) || empty( $home['scheme'] ) ) {
		return false;
	}

	$home_scheme = strtolower( $home['scheme'] );
	$home_port   = isset( $home['port'] ) ? (int) $home['port'] : ( 'https' === $home_scheme ? 443 : 80 );
	$scheme      = '' === $scheme ? $home_scheme : $scheme;
	$port        = $port ? $port : ( 'https' === $scheme ? 443 : 80 );

	return $scheme === $home_scheme && strtolower( $home['host'] ) === $host && $port === $home_port;
}

/**
 * Send the report policy for a finished page. The page itself is not changed.
 *
 * @param string $html Finished page.
 * @return string
 */
function keel_defaults_csp_finish( $html ) {
	if ( is_customize_preview() || headers_sent() ) {
		return $html;
	}

	$headers = headers_list();

	// Hashes are of UTF-8 text, and only an HTML page runs scripts.
	if ( 'UTF-8' !== strtoupper( (string) get_option( 'blog_charset' ) ) || ! keel_defaults_csp_is_html( $headers ) ) {
		return $html;
	}

	// Browsers apply every policy they receive, so a second script policy can
	// only break what the first allows. A policy about frames or other things
	// is no reason to stand back.
	if ( keel_defaults_csp_script_policy_present( $headers ) ) {
		return $html;
	}

	$name   = 'Content-Security-Policy-Report-Only';
	$policy = keel_defaults_csp_policy( keel_defaults_csp_approved(), 'report' );
	if ( '' === $policy ) {
		return $html;
	}

	$line = $name . ': ' . $policy;
	if ( strlen( $line ) > KEEL_CSP_MAX_HEADER_BYTES ) {
		keel_defaults_csp_note_overflow( strlen( $line ) );
		return $html;
	}

	// Don't replace another plugin's header of the same name.
	header( $line, false );

	return $html;
}

/**
 * Build the policy value.
 *
 * It covers scripts, workers, plugins and the base URL, and nothing else.
 * Styles, images, frames and connections stay unrestricted.
 *
 * 'wasm-unsafe-eval' lets the Interactivity API router (enhanced Query
 * pagination) compile its WebAssembly, and `blob:` workers let the emoji loader
 * test fonts off the main thread. Only a script that is already running can use
 * either, so neither lets injected markup run.
 *
 * @param string[] $sources Approved script sources.
 * @param string   $mode    `report`, the only mode this release sends.
 * @return string
 */
function keel_defaults_csp_policy( $sources, $mode ) {
	$directives = array(
		'script-src' => array_merge( array( "'self'", "'report-sample'", "'wasm-unsafe-eval'" ), $sources ),
		'worker-src' => array( "'self'", 'blob:' ),
		'object-src' => array( "'none'" ),
		'base-uri'   => array( "'self'" ),
	);

	/**
	 * Filters the script policy before it is sent.
	 *
	 * @param array  $directives Directive name => list of sources.
	 * @param string $mode       `report`.
	 */
	$directives = apply_filters( 'keel_csp_directives', $directives, $mode );
	$parts      = array();

	foreach ( (array) $directives as $directive => $values ) {
		if ( ! is_string( $directive ) || ! preg_match( '/^[a-z-]+$/D', $directive ) ) {
			continue;
		}

		// A space, comma, semicolon or control byte inside one value would start
		// another, or break the header.
		$values  = array_filter(
			(array) $values,
			function ( $value ) {
				return is_string( $value ) && preg_match( '/^[\x21-\x2b\x2d-\x3a\x3c-\x7e]+$/D', $value );
			}
		);
		$parts[] = trim( $directive . ' ' . implode( ' ', array_unique( $values ) ) );
	}

	return implode( '; ', $parts );
}

/**
 * Whether the response is HTML, going by the Content-Type already set.
 *
 * @param string[] $headers Header lines, as from headers_list().
 * @return bool
 */
function keel_defaults_csp_is_html( $headers ) {
	foreach ( $headers as $header ) {
		if ( 0 === stripos( $header, 'content-type:' ) ) {
			return false !== stripos( $header, 'text/html' );
		}
	}

	return true; // PHP's default is text/html.
}

/**
 * Whether a policy already sent governs scripts.
 *
 * A policy with `script-src`, `script-src-elem` or `default-src` (either header)
 * already decides which scripts run. One with only `frame-ancestors`, like the
 * one core sends on the login page, does not.
 *
 * @param string[] $headers Header lines, as from headers_list().
 * @return bool
 */
function keel_defaults_csp_script_policy_present( $headers ) {
	foreach ( $headers as $header ) {
		if ( ! preg_match( '/^content-security-policy(?:-report-only)?:(.*)$/is', $header, $m ) ) {
			continue;
		}
		foreach ( preg_split( '/[;,]/', $m[1] ) as $directive ) {
			$directive = strtolower( strtok( trim( $directive ), " \t" ) );
			if ( in_array( $directive, array( 'script-src', 'script-src-elem', 'default-src' ), true ) ) {
				return true;
			}
		}
	}

	return false;
}

/**
 * Remember that a page's policy was too large to send, for Site Health.
 *
 * Written at most once an hour, so a busy site doesn't write on every view.
 * Only the size and the time are kept, never the address.
 *
 * @param int $bytes Header line size.
 * @return void
 */
function keel_defaults_csp_note_overflow( $bytes ) {
	$last = get_option( KEEL_CSP_OVERFLOW_OPTION );
	if ( is_array( $last ) && isset( $last['time'] ) && time() - (int) $last['time'] < HOUR_IN_SECONDS ) {
		return;
	}

	update_option(
		KEEL_CSP_OVERFLOW_OPTION,
		array(
			'time'  => time(),
			'bytes' => (int) $bytes,
		),
		false
	);
}

/**
 * Register the Site Health check for policies too large to send.
 *
 * @param array $tests Site Health tests.
 * @return array
 */
function keel_defaults_csp_register_test( $tests ) {
	if ( is_array( $tests ) ) {
		$tests['direct']['keel_script_policy'] = array(
			'label' => __( 'Script Policy size', 'keel-defaults' ),
			'test'  => 'keel_defaults_csp_health',
		);
	}
	return $tests;
}

/**
 * Site Health: has any page had a policy too large to send this past week?
 *
 * @return array Site Health result.
 */
function keel_defaults_csp_health() {
	$last   = get_option( KEEL_CSP_OVERFLOW_OPTION );
	$recent = is_array( $last ) && isset( $last['time'] ) && time() - (int) $last['time'] < WEEK_IN_SECONDS;

	$result = array(
		'label'       => __( 'Script Policy is sent on public pages', 'keel-defaults' ),
		'status'      => 'good',
		'badge'       => array(
			'label' => __( 'Security', 'keel-defaults' ),
			'color' => 'blue',
		),
		'description' => '<p>' . __( 'No recent page’s script policy was too large to send.', 'keel-defaults' ) . '</p>',
		'actions'     => '',
		'test'        => 'keel_script_policy',
	);

	if ( $recent ) {
		$result['status']      = 'recommended';
		$result['label']       = __( 'Some pages were sent without a script policy', 'keel-defaults' );
		$result['description'] = '<p>' . sprintf(
			/* translators: 1: header size in bytes, 2: size limit in bytes, 3: date and time. */
			esc_html__( 'A page printed so many inline scripts that its policy came to %1$s bytes, over the %2$s-byte limit, so Keel sent no policy for it. Last seen %3$s. Pages with many separate inline scripts, such as several Archives dropdowns, cause this.', 'keel-defaults' ),
			esc_html( number_format_i18n( (int) $last['bytes'] ) ),
			esc_html( number_format_i18n( KEEL_CSP_MAX_HEADER_BYTES ) ),
			esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $last['time'] ) )
		) . '</p>';
	}

	return $result;
}
