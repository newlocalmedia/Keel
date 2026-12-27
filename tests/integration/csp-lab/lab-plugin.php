<?php
/**
 * Plugin Name: Keel Script Policy lab fixture
 * Description: Lab only. Never install on a real site: ?inj= is a deliberate HTML-injection bug.
 *
 * The fixture for docs/review/probes/437-script-policy.md. Copied into
 * wp-content/mu-plugins by setup.sh.
 *
 * @package keel
 */

// phpcs:ignoreFile -- Lab fixture: deliberately unescaped output and raw superglobals.

defined( 'ABSPATH' ) || exit;

const KEEL_CSP_LAB_CDN = 'http://127.0.0.1:9998';

/**
 * A lab query flag.
 *
 * @param string $name Parameter.
 * @return string|null
 */
function keel_csp_lab_param( $name ) {
	return isset( $_GET[ $name ] ) ? wp_unslash( $_GET[ $name ] ) : null;
}

// Buffer and preview state, read where core decides to buffer (P19).
add_action(
	'wp_before_include_template',
	function () {
		if ( headers_sent() ) {
			return;
		}
		header( 'X-Lab-Buffer: ' . ( function_exists( 'wp_should_output_buffer_template_for_enhancement' ) && wp_should_output_buffer_template_for_enhancement() ? '1' : '0' ) );
		header( 'X-Lab-Preview: ' . ( is_customize_preview() ? '1' : '0' ) );
	},
	PHP_INT_MAX
);

add_action(
	'wp_enqueue_scripts',
	function () {
		wp_enqueue_script( 'lab-cdn', KEEL_CSP_LAB_CDN . '/lab/a.js', array(), null, array( 'in_footer' => true ) );
		wp_enqueue_script( 'lab-local', plugins_url( 'lab-local.js', __FILE__ ), array(), null, array( 'in_footer' => true ) );
		wp_add_inline_script( 'lab-local', 'window.LAB_INLINE = 1;' );

		if ( function_exists( 'wp_register_script_module' ) ) {
			wp_register_script_module( 'lab-dep', KEEL_CSP_LAB_CDN . '/lab/dep.js', array(), null );
			wp_enqueue_script_module( 'lab-entry', plugins_url( 'lab-entry.js', __FILE__ ), array( 'lab-dep' ), null );
		}
	}
);

// Round 2 fixtures (round-2-probes.md), printed before the footer scripts.
add_action(
	'wp_footer',
	function () {
		if ( keel_csp_lab_param( 'discard' ) ) {
			wp_get_script_tag( array( 'src' => KEEL_CSP_LAB_CDN . '/lab/discarded.js' ) );
			wp_get_inline_script_tag( 'window.LAB_DISCARDED = 1;' );
		}
		if ( keel_csp_lab_param( 'twosrc' ) ) {
			wp_print_script_tag(
				array(
					'SRC' => KEEL_CSP_LAB_CDN . '/lab/first.js',
					'src' => KEEL_CSP_LAB_CDN . '/lab/second.js',
				)
			);
		}
		if ( keel_csp_lab_param( 'latin' ) ) {
			wp_print_inline_script_tag( 'window.LAB_LATIN = "é";' );
		}
		if ( keel_csp_lab_param( 'switchprint' ) && is_multisite() && get_site( 2 ) ) {
			switch_to_blog( 2 );
			wp_print_inline_script_tag( 'window.LAB_SWITCHED = 1;' );
			wp_get_inline_script_tag( 'window.LAB_SWITCH_DISCARD = 1;' );
			restore_current_blog();
		}
	},
	4
);

// Write log: every write to an option or site option named keel*.
foreach ( array( 'added_option', 'updated_option', 'deleted_option', 'add_site_option', 'update_site_option', 'delete_site_option' ) as $keel_csp_lab_hook ) {
	add_action(
		$keel_csp_lab_hook,
		function ( $name ) use ( $keel_csp_lab_hook ) {
			if ( is_string( $name ) && 0 === strpos( $name, 'keel' ) && isset( $_GET['labreq'] ) ) {
				file_put_contents( WP_CONTENT_DIR . '/lab-writes.log', sanitize_key( wp_unslash( $_GET['labreq'] ) ) . "\t{$keel_csp_lab_hook}\t{$name}\n", FILE_APPEND );
			}
		}
	);
}

add_action(
	'wp_footer',
	function () {
		wp_print_inline_script_tag( '{"lab":"json data block"}', array( 'type' => 'application/json', 'id' => 'lab-json' ) );
		wp_print_inline_script_tag( '{"@context":"https://schema.org","@type":"Thing","name":"lab ld"}', array( 'type' => 'application/ld+json', 'id' => 'lab-ld' ) );

		$many = (int) keel_csp_lab_param( 'many' );
		for ( $i = 0; $i < min( $many, 2000 ); $i++ ) {
			wp_print_inline_script_tag( 'window.LAB_MANY = (window.LAB_MANY || 0) + 1; /* ' . $i . ' */' );
		}
	},
	25 // After core prints the footer scripts at 20, so ?inj= sits right before a real script.
);

// The bug a script policy exists to contain: unescaped input printed after
// core's speculation rules (10) and right before the footer scripts (20).
add_action(
	'wp_footer',
	function () {
		$inj = keel_csp_lab_param( 'inj' );
		if ( null !== $inj ) {
			echo $inj;
		}
	},
	19
);

add_filter(
	'script_loader_tag',
	function ( $tag, $handle ) {
		if ( 'lab-local' === $handle && keel_csp_lab_param( 'tamperinline' ) ) {
			return str_replace( 'window.LAB_INLINE = 1;', 'window.LAB_INLINE = 2;', $tag );
		}
		if ( 'lab-cdn' !== $handle ) {
			return $tag;
		}
		if ( keel_csp_lab_param( 'droptag' ) ) {
			return '';
		}
		if ( keel_csp_lab_param( 'addattr' ) ) {
			$tag = str_replace( '<script ', '<script defer data-lab="1" ', $tag );
		}
		if ( keel_csp_lab_param( 'moveorigin' ) ) {
			$tag = str_replace( KEEL_CSP_LAB_CDN . '/lab/a.js', 'http://127.0.0.1:9999/x.js', $tag );
		}
		return $tag;
	},
	10,
	2
);

add_action(
	'send_headers',
	function () {
		$other = keel_csp_lab_param( 'othercsp' );
		if ( 'fa' === $other ) {
			header( "Content-Security-Policy: frame-ancestors 'self'" );
			header( "Content-Security-Policy-Report-Only: frame-ancestors 'self'" );
		} elseif ( 'attr' === $other ) {
			header( "Content-Security-Policy-Report-Only: script-src-attr 'none'" );
		} elseif ( 'script' === $other ) {
			header( "Content-Security-Policy-Report-Only: script-src 'none'" );
		}
	}
);

add_filter(
	'template_include',
	function ( $template ) {
		if ( 'text' === keel_csp_lab_param( 'lab' ) ) {
			return __DIR__ . '/lab-text-template.php';
		}
		return $template;
	},
	PHP_INT_MAX
);

add_action(
	'shutdown',
	function () {
		if ( 'late' === keel_csp_lab_param( 'lab' ) ) {
			wp_print_inline_script_tag( 'window.LAB_LATE = 1;' );
		}
	},
	0
);
