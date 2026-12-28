<?php
/**
 * Script policy: an opt-in Content-Security-Policy-Report-Only header for the
 * public site.
 *
 * Pages are often served from a cache, so a nonce would be the same for every
 * visitor. Inline scripts are approved by hash instead, and scripts from other
 * hosts by their exact URL.
 *
 * Approvals are recorded at the moment WordPress builds a script tag, from the
 * script text and `src` that WordPress itself hands to the
 * `wp_inline_script_attributes` and `wp_script_attributes` filters. Nothing is
 * added to the page. When the page is finished, each recorded approval is kept
 * only if a script with that address or text is in it. The finished page can
 * only take approvals away, never add one, so injected markup can't approve a
 * new address or text: a tag that merges with one of WordPress's own tags keeps
 * the injected `src` or text, which was never recorded. Markup that repeats a
 * recorded script's exact address or text can keep that one approval. A tag WordPress built but
 * didn't print, or that a `script_loader_tag` filter or a minifier replaced
 * afterwards, loses its approval, and the report shows the replacement.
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
 * Largest page Keel reads to check its approvals. Reading takes about 0.1 s per
 * megabyte, so a bigger page is sent without a policy instead.
 */
const KEEL_CSP_MAX_SCAN_BYTES = 1048576;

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

	// The page's own site, fixed now, so a render that switches blogs doesn't
	// change what 'self' means or where an overflow is recorded.
	keel_defaults_csp_page_site( true );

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
 * The page's own site: its home URL and blog ID, as they were when the page
 * started.
 *
 * @param bool $capture Record the current site as the page's site.
 * @return array{home: string, blog: int, charset: string}
 */
function keel_defaults_csp_page_site( $capture = false ) {
	static $site = null;

	if ( $capture || null === $site ) {
		$site = array(
			'home'    => home_url( '/' ),
			'blog'    => function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 1,
			'charset' => function_exists( 'get_option' ) ? (string) get_option( 'blog_charset' ) : 'UTF-8',
		);
	}

	return $site;
}

/**
 * The approvals recorded for this request, in the order they were recorded.
 *
 * These are candidates. keel_defaults_csp_keep_present() drops each one whose
 * script isn't in the finished page.
 *
 * @param string|null $source A source to add, or null to only read.
 * @param string|null $import_map For a module URL named in an import map, the
 *                            import map's hash: the URL is kept only while the
 *                            import map is.
 * @return string[]
 */
function keel_defaults_csp_approved( $source = null, $import_map = null ) {
	$store = &keel_defaults_csp_store();

	if ( is_string( $source ) && '' !== $source ) {
		$store['sources'][ $source ] = true;
		if ( is_string( $import_map ) ) {
			$store['children'][ $import_map ][ $source ] = true;
		}
		return array(); // Recording; nobody reads the list here.
	}

	return array_keys( $store['sources'] );
}

/**
 * This request's recorded approvals.
 *
 * @return array{sources: array<string, bool>, children: array<string, array<string, bool>>}
 */
function &keel_defaults_csp_store() {
	static $store = array(
		'sources'  => array(),
		'children' => array(),
	);

	return $store;
}

/**
 * Record a script file WordPress prints. The attributes are returned unchanged.
 *
 * @param array $attributes Script tag attributes.
 * @return array
 */
function keel_defaults_csp_record_script( $attributes ) {
	if ( ! is_array( $attributes ) ) {
		return $attributes;
	}

	// Core prints the first of several spellings of one attribute name, and a
	// browser reads the first, so only the first `src` counts.
	foreach ( $attributes as $name => $value ) {
		if ( 'src' === strtolower( (string) $name ) ) {
			if ( is_string( $value ) ) {
				keel_defaults_csp_approved( keel_defaults_csp_url_source( $value ) );
			}
			break;
		}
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

	$type = '';
	foreach ( $attributes as $name => $value ) {
		if ( 'type' === strtolower( (string) $name ) ) {
			$type = is_string( $value ) ? strtolower( trim( $value ) ) : '';
			break;
		}
	}
	if ( ! keel_defaults_csp_runs( $type ) ) {
		return $attributes;
	}

	$text = keel_defaults_csp_printed_text( $attributes, $data );
	if ( null === $text ) {
		return $attributes;
	}

	$hash = keel_defaults_csp_hash( $text );
	keel_defaults_csp_approved( $hash );

	if ( 'importmap' === $type ) {
		foreach ( keel_defaults_csp_import_map_urls( $data ) as $url ) {
			keel_defaults_csp_approved( keel_defaults_csp_url_source( $url ), $hash );
		}
	}

	return $attributes;
}

/**
 * The policy hash of a script's text.
 *
 * @param string $text Script text as printed.
 * @return string
 */
function keel_defaults_csp_hash( $text ) {
	// Browsers hash the text after the HTML parser has normalized line endings.
	$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
	return "'sha256-" . base64_encode( hash( 'sha256', $text, true ) ) . "'"; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The CSP hash format.
}

/**
 * Keep only the recorded approvals whose script is in the finished page.
 *
 * The page is read only to take approvals away. A source that was never
 * recorded is never added, whatever the page holds. The check is of values,
 * not of where a tag came from: a tag in the page with a recorded script's
 * address or text keeps that approval, even if someone else printed it. It is
 * also a lexical scan, not the browser's document tree, so a malformed page can
 * be read differently by a browser. Scripts in <template> and <noscript> don't
 * count. A module URL from an import map is kept while an import map with that
 * text is in the page.
 *
 * @param string   $html    Finished page.
 * @param string[] $sources Recorded approvals.
 * @param array    $children Import map hash => module URL sources it named.
 * @return string[]
 */
function keel_defaults_csp_keep_present( $html, $sources, $children = array() ) {
	if ( empty( $sources ) ) {
		return array();
	}

	$seen        = array();
	$import_maps = array();
	$inert       = 0;
	$tags        = new WP_HTML_Tag_Processor( $html );

	while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
		$name = $tags->get_tag();

		// A script inside <template> never runs, and with scripting on a
		// browser reads <noscript> as plain text.
		if ( 'TEMPLATE' === $name || 'NOSCRIPT' === $name ) {
			$inert = max( 0, $inert + ( $tags->is_tag_closer() ? -1 : 1 ) );
			continue;
		}
		if ( 'SCRIPT' !== $name || $tags->is_tag_closer() || $inert > 0 ) {
			continue;
		}

		$src = $tags->get_attribute( 'src' );
		if ( null !== $src ) {
			if ( is_string( $src ) ) {
				$seen[ keel_defaults_csp_url_source( $src ) ] = true;
			}
			continue;
		}

		$type = $tags->get_attribute( 'type' );
		$type = is_string( $type ) ? strtolower( trim( $type ) ) : '';
		if ( keel_defaults_csp_runs( $type ) ) {
			$hash          = keel_defaults_csp_hash( (string) $tags->get_modifiable_text() );
			$seen[ $hash ] = true;
			if ( 'importmap' === $type ) {
				$import_maps[ $hash ] = true;
			}
		}
	}

	// A module URL stays only while a real import map with that text does.
	foreach ( $children as $import_map => $urls ) {
		if ( isset( $import_maps[ $import_map ] ) ) {
			$seen += (array) $urls;
		}
	}

	return array_values(
		array_filter(
			$sources,
			function ( $source ) use ( $seen ) {
				return isset( $seen[ $source ] );
			}
		)
	);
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

	// A browser treats an explicit default port as the same address.
	if ( ( 'https' === $scheme && 443 === $port ) || ( 'http' === $scheme && 80 === $port ) ) {
		$port = 0;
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
	$site = keel_defaults_csp_page_site();
	$home = wp_parse_url( $site['home'] );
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
	if ( ! keel_defaults_csp_is_html( $headers ) || 'UTF-8' !== keel_defaults_csp_charset( $headers ) ) {
		return $html;
	}

	// Browsers apply every policy they receive, so a second script policy can
	// only break what the first allows. A policy about frames or other things
	// is no reason to stand back.
	if ( keel_defaults_csp_script_policy_present( $headers ) ) {
		return $html;
	}

	// Reading a very large page to check approvals costs too much time. Send no
	// policy, as for a policy too large to send, and say so in Site Health.
	if ( strlen( $html ) > KEEL_CSP_MAX_SCAN_BYTES ) {
		keel_defaults_csp_note_overflow( strlen( $html ), 'page' );
		return $html;
	}

	$name    = 'Content-Security-Policy-Report-Only';
	$store   = keel_defaults_csp_store();
	$sources = keel_defaults_csp_keep_present( $html, array_keys( $store['sources'] ), $store['children'] );
	$policy  = keel_defaults_csp_policy( $sources, 'report' );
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
 * The response's character set, upper case: from the Content-Type header when
 * it names one, else the site's setting.
 *
 * @param string[] $headers Header lines, as from headers_list().
 * @return string
 */
function keel_defaults_csp_charset( $headers ) {
	foreach ( $headers as $header ) {
		if ( 0 !== stripos( $header, 'content-type:' ) ) {
			continue;
		}
		// Parameters one at a time, so a quoted value can't hide a charset.
		preg_match_all( '/;\s*([^=;\s]+)\s*=\s*("(?:[^"\\\\]|\\\\.)*"|[^;\s]*)/', substr( $header, 13 ), $params, PREG_SET_ORDER );
		foreach ( $params as $param ) {
			if ( 'charset' === strtolower( $param[1] ) ) {
				return strtoupper( trim( $param[2], '"' ) );
			}
		}
		break;
	}

	$site = keel_defaults_csp_page_site();
	return strtoupper( $site['charset'] );
}

/**
 * Whether a policy already sent governs scripts.
 *
 * A policy with `script-src`, `script-src-elem`, `script-src-attr` or
 * `default-src` (either header) already decides which scripts run. One with only `frame-ancestors`, like the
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
			if ( in_array( $directive, array( 'script-src', 'script-src-elem', 'script-src-attr', 'default-src' ), true ) ) {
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
 * @param int    $bytes Header line size, or page size.
 * @param string $kind  `header` (policy too large) or `page` (page too large to read).
 * @return void
 */
function keel_defaults_csp_note_overflow( $bytes, $kind = 'header' ) {
	$site     = keel_defaults_csp_page_site();
	$switched = is_multisite() && get_current_blog_id() !== $site['blog'];
	if ( $switched ) {
		switch_to_blog( $site['blog'] );
	}

	$last = get_option( 'keel_csp_overflow' );
	// The cache lock keeps parallel requests from all writing, where there is a
	// persistent object cache. Without one, two requests can still both write
	// the same kind of record, which is harmless.
	if ( ( ! is_array( $last ) || ! isset( $last['time'] ) || time() - (int) $last['time'] >= HOUR_IN_SECONDS )
		&& wp_cache_add( 'csp_overflow_lock', 1, 'keel', HOUR_IN_SECONDS ) ) {
		update_option(
			'keel_csp_overflow',
			array(
				'time'  => time(),
				'bytes' => (int) $bytes,
				'kind'  => 'page' === $kind ? 'page' : 'header',
			),
			false
		);
	}

	if ( $switched ) {
		restore_current_blog();
	}
}

/**
 * Forget an old overflow when the setting changes, so turning the policy off
 * and on again starts clean.
 *
 * @param mixed $old_value Settings before the save.
 * @param mixed $value     Settings after the save.
 * @return void
 */
function keel_defaults_csp_settings_changed( $old_value, $value ) {
	$before = is_array( $old_value ) && isset( $old_value['script_policy'] ) ? $old_value['script_policy'] : '';
	$after  = is_array( $value ) && isset( $value['script_policy'] ) ? $value['script_policy'] : '';
	if ( $before !== $after ) {
		keel_defaults_csp_forget_overflow();
	}
}

/**
 * Network policy decides for every site, so a change to it clears each site's
 * record the next time that site's Site Health runs (see keel_defaults_csp_health()).
 *
 * @param string $option    Option name.
 * @param mixed  $value     Network policy after the save.
 * @param mixed  $old_value Network policy before the save (none when it is first added).
 * @return void
 */
function keel_defaults_csp_network_changed( $option, $value, $old_value = null ) {
	$before = is_array( $old_value ) && array_key_exists( 'script_policy', $old_value ) ? $old_value['script_policy'] : null;
	$after  = is_array( $value ) && array_key_exists( 'script_policy', $value ) ? $value['script_policy'] : null;
	if ( $before !== $after ) {
		update_site_option( 'keel_csp_network_changed', time() );
		keel_defaults_csp_forget_overflow();
	}
}

/**
 * Forget this site's overflow record, and the lock that holds back a new one.
 *
 * @return void
 */
function keel_defaults_csp_forget_overflow() {
	delete_option( 'keel_csp_overflow' );
	wp_cache_delete( 'csp_overflow_lock', 'keel' );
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
	$last    = get_option( 'keel_csp_overflow' );
	$network = is_multisite() ? (int) get_site_option( 'keel_csp_network_changed', 0 ) : 0;
	$recent  = is_array( $last ) && isset( $last['time'] ) && time() - (int) $last['time'] < WEEK_IN_SECONDS && (int) $last['time'] >= $network;

	$result = array(
		'label'       => __( 'No recent page’s script policy was too large to send', 'keel-defaults' ),
		'status'      => 'good',
		'badge'       => array(
			'label' => __( 'Security', 'keel-defaults' ),
			'color' => 'blue',
		),
		'description' => '<p>' . __( 'Keel checks only the size of the policy and the page here. A page cache, or another plugin’s script policy, can still mean a page goes out without Keel’s policy.', 'keel-defaults' ) . '</p>',
		'actions'     => '',
		'test'        => 'keel_script_policy',
	);

	if ( $recent ) {
		$result['status'] = 'recommended';
		$result['label']  = __( 'Some pages were sent without a script policy', 'keel-defaults' );
		$when             = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $last['time'] );
		if ( isset( $last['kind'] ) && 'page' === $last['kind'] ) {
			$result['description'] = '<p>' . sprintf(
				/* translators: 1: page size in bytes, 2: size limit in bytes, 3: date and time. */
				esc_html__( 'A page came to %1$s bytes, over the %2$s-byte limit Keel reads to check its script approvals, so Keel sent no policy for it. Last seen %3$s.', 'keel-defaults' ),
				esc_html( number_format_i18n( (int) $last['bytes'] ) ),
				esc_html( number_format_i18n( KEEL_CSP_MAX_SCAN_BYTES ) ),
				esc_html( $when )
			) . '</p>';
		} else {
			$result['description'] = '<p>' . sprintf(
				/* translators: 1: header size in bytes, 2: size limit in bytes, 3: date and time. */
				esc_html__( 'A page printed so many inline scripts that its policy came to %1$s bytes, over the %2$s-byte limit, so Keel sent no policy for it. Last seen %3$s. Pages with many separate inline scripts, such as several Archives dropdowns, cause this.', 'keel-defaults' ),
				esc_html( number_format_i18n( (int) $last['bytes'] ) ),
				esc_html( number_format_i18n( KEEL_CSP_MAX_HEADER_BYTES ) ),
				esc_html( $when )
			) . '</p>';
		}
	}

	return $result;
}
