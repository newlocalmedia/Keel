<?php
/**
 * Lab scripts run `wp plugin` and `wp theme` commands in the CLI context.
 *
 * WP-CLI 3.0 changed the default `--context` from `cli` to `auto`. Under `auto`,
 * `wp plugin ...` and `wp theme ...` run as a logged-in administrator with
 * wp-admin loaded: `admin_init` fires, core checks WordPress.org for core,
 * plugin, and theme updates, and extra cron events are scheduled. Every other
 * command still runs in the `cli` context.
 *
 * The labs' evidence was recorded in the `cli` context, and the update probes
 * measure exactly the state an admin-context activation fills in: the offer
 * cache and its `last_checked` age. So each lab pins `--context=cli`, either on
 * the call or in the wrapper it goes through. This scan fails when a new call
 * leaves it out.
 *
 * Run: php tests/wp-cli-context-pin.php
 *
 * @package keel
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- a standalone source scan, outside WordPress.

$fail = 0;
$root = dirname( __DIR__ );

/**
 * Assert helper.
 *
 * @param bool   $cond Condition.
 * @param string $msg  Description.
 */
function keel_assert( $cond, $msg ) {
	global $fail;
	if ( ! $cond ) {
		++$fail;
		fwrite( STDERR, "Assertion failed: {$msg}\n" );
	}
}

// Wrappers that carry the pin for every command sent through them.
$wrappers = array(
	'tests/integration/hibp-budget-setup.sh'        => '/^wp_lab\(\) \{ wp .*--context=cli/m',
	'tests/integration/login-answers-lab/env.sh'    => '/^WP=".*--context=cli"/m',
	'tests/integration/login-answers-lab/probes.py' => "/^WPCLI = \[.*'--context=cli'\]/m",
);

foreach ( $wrappers as $file => $pattern ) {
	$source = (string) file_get_contents( $root . '/' . $file );
	keel_assert( 1 === preg_match( $pattern, $source ), "{$file} pins --context=cli in its WP-CLI wrapper." );
}

// Direct calls: a line that runs `wp` and names a plugin or theme subcommand.
$files = array_merge(
	(array) glob( $root . '/tests/integration/*.sh' ),
	(array) glob( $root . '/.github/workflows/*.yml' )
);

$verbs   = 'activate|deactivate|install|uninstall|update|delete|toggle|auto-updates';
$checked = 0;

foreach ( $files as $path ) {
	$lines = (array) file( $path );
	foreach ( $lines as $index => $line ) {
		if ( 1 === preg_match( '/^\s*#/', $line ) ) {
			continue;
		}
		if ( 1 !== preg_match( '/(^|[\s;&|(])wp\s[^#\n]*\b(plugin|theme)\s+(' . $verbs . ')\b/', $line ) ) {
			continue;
		}
		++$checked;
		keel_assert(
			false !== strpos( $line, '--context=cli' ),
			sprintf( '%s:%d runs a plugin or theme command without --context=cli.', substr( $path, strlen( $root ) + 1 ), $index + 1 )
		);
	}
}

keel_assert( $checked >= 10, "The scan found {$checked} direct plugin or theme calls; it expects at least 10, so its pattern may have stopped matching." );

if ( $fail > 0 ) {
	fwrite( STDERR, "wp-cli context pin: {$fail} failed\n" );
	exit( 1 );
}

fwrite( STDOUT, "wp-cli context pin: OK ({$checked} direct calls, " . count( $wrappers ) . " wrappers)\n" );
