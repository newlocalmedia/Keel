<?php
/**
 * Jetpack's random-redirect compat callback is not named as a rival (#433).
 *
 * On WordPress 7.2+, Jetpack 16.5 always loads
 * modules/theme-tools/random-redirect-core-compat.php, which adds
 * jetpack_random_redirect_core_compat() to wp_enable_random_content_redirect.
 * It returns `$enabled && …`, so handed Keel's false it can only return false.
 * Site Health named Jetpack for it anyway.
 *
 * The first fix (#456) read the function's file from disk to compare its code.
 * Where a host disables file() or is_readable() that was a fatal Error on
 * wp-admin screens, so #457 took it out. This file pins the replacement:
 *
 * - Not reported: that one callback, on that one hook, loaded from that one
 *   Jetpack file. Whatever priority it sits at, and if Jetpack is symlinked.
 * - Still reported: another Jetpack callback on the hook, a rival plugin beside
 *   it, the same function name declared by another plugin (even at the same
 *   relative path) or in another Jetpack file, and the callback on a different
 *   policy hook.
 * - Detection never calls the callback and reads nothing from disk, so every
 *   case passes again with file(), is_readable() and file_get_contents()
 *   disabled.
 * - If Jetpack ever changes the body to turn redirects back on, the divergence
 *   check still sees the wrong value.
 *
 * A function can be declared once per process, and where it is declared is the
 * thing under test, so each placement runs as its own child process.
 *
 * Run: php tests/jetpack-random-compat.php
 *
 * @package keel
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors, WordPress.PHP.DiscouragedPHPFunctions.system_calls_passthru, WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec, Universal.Files.SeparateFunctionsFromOO.Mixed

$keel_scenario = isset( $argv[1] ) ? (string) $argv[1] : '';

/*
 * --- PARENT: run every placement, normally and with the filesystem calls #456
 * relied on disabled. ---
 */
if ( '' === $keel_scenario ) {
	$scenarios = array( 'jetpack', 'jetpack-symlinked', 'other-plugin', 'other-plugin-same-path', 'other-jetpack-file' );
	$modes     = array(
		'normal'   => '',
		'disabled' => '-d disable_functions=file,is_readable,file_get_contents',
	);
	$failed    = 0;

	foreach ( $modes as $mode => $ini ) {
		foreach ( $scenarios as $scenario ) {
			$output = array();
			$status = 0;
			exec(
				escapeshellarg( PHP_BINARY ) . ' ' . $ini . ' ' . escapeshellarg( __FILE__ ) . ' ' . escapeshellarg( $scenario ) . ' 2>&1',
				$output,
				$status
			);
			if ( 0 !== $status ) {
				++$failed;
				fwrite( STDERR, "jetpack random compat [{$mode}] {$scenario}: FAILED (exit {$status})\n  " . implode( "\n  ", $output ) . "\n" );
			}
		}
	}

	if ( $failed ) {
		exit( 1 );
	}

	fwrite( STDOUT, 'jetpack random compat: OK (' . count( $scenarios ) . " placements, with and without file/is_readable/file_get_contents)\n" );
	exit( 0 );
}

/*
 * --- CHILD: one placement of jetpack_random_redirect_core_compat(). ---
 */
$GLOBALS['keel_options']       = array();
$GLOBALS['keel_transients']    = array();
$GLOBALS['keel_foreign_calls'] = array();
$GLOBALS['wp_filter']          = array();

function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function register_activation_hook( ...$args ) {}
function register_deactivation_hook( ...$args ) {}
function __( $s, $d = null ) { return $s; }
function _n( $single, $plural, $number, $d = null ) { return 1 === (int) $number ? $single : $plural; }
function esc_html( $s ) { return $s; }
function esc_html__( $s, $d = null ) { return $s; }
function esc_html_e( $s, $d = null ) { echo $s; }
function esc_attr( $s ) { return $s; }
function esc_attr_e( $s, $d = null ) { echo $s; }
function wp_json_encode( $v, $f = 0 ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
	return json_encode( $v, $f );
}
function get_transient( $k ) {
	return isset( $GLOBALS['keel_transients'][ $k ] ) ? $GLOBALS['keel_transients'][ $k ] : false; }
function set_transient( $k, $v, $t = 0 ) {
	$GLOBALS['keel_transients'][ $k ] = $v;
	return true; }
function delete_transient( $k ) {
	unset( $GLOBALS['keel_transients'][ $k ] );
	return true; }
function wp_normalize_path( $path ) { return str_replace( '\\', '/', (string) $path ); }
function trailingslashit( $path ) { return rtrim( (string) $path, '/\\' ) . '/'; }
function is_multisite() { return false; }
function is_customize_preview() { return false; }
function get_option( $key, $default = false ) {
	return array_key_exists( $key, $GLOBALS['keel_options'] ) ? $GLOBALS['keel_options'][ $key ] : $default;
}
// WordPress 7.2's function, so Keel treats disable_random_redirects as supported.
function wp_is_random_content_redirect_enabled() { return true; }

/** Minimal WP_Hook-compatible registry; running it would call the callbacks. */
class Keel_Test_Jetpack_Hook {
	public $callbacks = array();
	public function __construct( array $callbacks ) { $this->callbacks = $callbacks; }
	public function apply_filters( $value, $args ) {
		foreach ( $this->callbacks as $callbacks ) {
			foreach ( $callbacks as $registered ) {
				$args[0] = $value;
				$value   = call_user_func_array( $registered['function'], array_slice( $args, 0, 1 ) );
			}
		}
		return $value;
	}
}

function apply_filters( $hook, $value, ...$args ) {
	if ( isset( $GLOBALS['wp_filter'][ $hook ] ) && method_exists( $GLOBALS['wp_filter'][ $hook ], 'apply_filters' ) ) {
		return $GLOBALS['wp_filter'][ $hook ]->apply_filters( $value, array_merge( array( $value ), $args ) );
	}
	return $value;
}

function keel_assert( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "Assertion failed: {$message}\n" );
		exit( 1 );
	}
}

define( 'ABSPATH', __DIR__ . '/' );
defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );
defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );

$fixture = sys_get_temp_dir() . '/keel-jetpack-compat-' . getmypid();
$plugins = $fixture . '/plugins';
@mkdir( $plugins, 0777, true );

register_shutdown_function(
	static function () use ( $fixture ) {
		// Remove the symlink first so the walk never follows it.
		if ( is_link( $fixture . '/plugins/jetpack' ) ) {
			unlink( $fixture . '/plugins/jetpack' );
		}
		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $fixture, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			$item->isDir() && ! $item->isLink() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}
		@rmdir( $fixture );
	}
);

$keel_write = static function ( $path, $code ) {
	@mkdir( dirname( $path ), 0777, true );
	file_put_contents( $path, "<?php\n" . $code );
};

// Jetpack 16.5's function, word for word, plus a counter: detection must never run it.
$compat_body = "function jetpack_random_redirect_core_compat( \$enabled ) {\n"
	. "\t\$GLOBALS['keel_foreign_calls'][] = 'jetpack_random_redirect_core_compat';\n"
	. "\t/** This filter is documented in modules/theme-tools/random-redirect.php */\n"
	. "\treturn \$enabled && apply_filters( 'jetpack_random_redirect_enabled', true );\n"
	. "}\n";
$compat_path = 'modules/theme-tools/random-redirect-core-compat.php';

// Jetpack is always active, with one other callback of its own.
$jetpack_root = $plugins . '/jetpack';
if ( 'jetpack-symlinked' === $keel_scenario ) {
	// Hosts such as WordPress.com Atomic serve Jetpack from a shared,
	// versioned directory through a symlink in wp-content/plugins.
	$jetpack_root = $fixture . '/shared/jetpack/16.5';
	@mkdir( $jetpack_root, 0777, true );
	symlink( $jetpack_root, $plugins . '/jetpack' );
}
$keel_write( $jetpack_root . '/jetpack.php', "function jetpack_test_other_random_callback( \$enabled ) { \$GLOBALS['keel_foreign_calls'][] = 'other'; return true; }\n" );
$keel_write( $plugins . '/rival-plugin/plugin.php', "function keel_test_rival_random_on( \$enabled ) { \$GLOBALS['keel_foreign_calls'][] = 'rival'; return true; }\n" );

$active = array( 'jetpack/jetpack.php', 'rival-plugin/plugin.php' );

// Where the function under test is declared, and who should be named for it.
switch ( $keel_scenario ) {
	case 'jetpack':
	case 'jetpack-symlinked':
		$compat_file = $jetpack_root . '/' . $compat_path;
		$compat_slug = null;
		break;
	case 'other-plugin':
		$compat_file = $plugins . '/copycat/copycat.php';
		$compat_slug = 'copycat';
		$active[]    = 'copycat/copycat.php';
		break;
	case 'other-plugin-same-path':
		// Same relative path as Jetpack's file, in a plugin that isn't Jetpack.
		$compat_file = $plugins . '/not-jetpack/' . $compat_path;
		$compat_slug = 'not-jetpack';
		$active[]    = 'not-jetpack/not-jetpack.php';
		$keel_write( $plugins . '/not-jetpack/not-jetpack.php', '' );
		break;
	case 'other-jetpack-file':
		$compat_file = $jetpack_root . '/modules/theme-tools/random-redirect.php';
		$compat_slug = 'jetpack';
		break;
	default:
		fwrite( STDERR, "Unknown scenario {$keel_scenario}\n" );
		exit( 2 );
}

$keel_write( $compat_file, $compat_body );
require $plugins . '/jetpack/jetpack.php';
require $plugins . '/rival-plugin/plugin.php';
require $compat_file;

define( 'WP_PLUGIN_DIR', $plugins );
$GLOBALS['keel_options']['active_plugins'] = $active;

require dirname( __DIR__ ) . '/keel.php';

$random_hook = 'wp_enable_random_content_redirect';

// Keel's side, recorded the way its wrapper records it.
keel_defaults_registered_policy_hooks( $random_hook, 'keel_defaults_return_false', 10, 1, 'disable_random_redirects' );
keel_defaults_registered_policy_hooks( 'comments_open', 'keel_defaults_return_false', 20, 1, 'disable_comments' );

/**
 * Report on one hook holding the given priority => callbacks.
 *
 * @return array{0: array, 1: array, 2: bool} Structural, unconfirmed, unattributed.
 */
function keel_test_overlap( $hook, array $by_priority ) {
	$callbacks = array();
	foreach ( $by_priority as $priority => $functions ) {
		foreach ( (array) $functions as $function ) {
			$callbacks[ $priority ][] = array(
				'function'      => $function,
				'accepted_args' => 1,
			);
		}
	}
	$GLOBALS['wp_filter'] = array( $hook => new Keel_Test_Jetpack_Hook( $callbacks ) );
	$report               = keel_defaults_policy_overlap_report( true );

	return array(
		isset( $report['structural'][ $hook ] ) ? $report['structural'][ $hook ] : array(),
		isset( $report['unconfirmed'][ $hook ] ) ? $report['unconfirmed'][ $hook ] : array(),
		in_array( $hook, keel_defaults_unattributed_hooks(), true ),
	);
}

$keel_and_compat = keel_test_overlap(
	$random_hook,
	array( 10 => array( 'keel_defaults_return_false', 'jetpack_random_redirect_core_compat' ) )
);

if ( null !== $compat_slug ) {
	/*
	 * The same function name from anywhere but Jetpack's compat file is somebody
	 * else's code. It may return true; it is reported like any rival.
	 */
	keel_assert(
		array( array( $compat_slug ), array(), false ) === $keel_and_compat,
		"jetpack_random_redirect_core_compat declared in {$keel_scenario} is still reported, as {$compat_slug}. Got " . wp_json_encode( $keel_and_compat )
	);
	keel_assert( array() === $GLOBALS['keel_foreign_calls'], 'Detection invokes no foreign callback.' );
	fwrite( STDOUT, "ok {$keel_scenario}\n" );
	exit( 0 );
}

/*
 * --- Jetpack's own file: the #433 case. ---
 */
keel_assert(
	array( array(), array(), false ) === $keel_and_compat,
	'Jetpack\'s compat callback beside Keel is not reported, and not counted as unattributed either. Got ' . wp_json_encode( $keel_and_compat )
);
keel_assert(
	! isset( keel_defaults_competing_plugins( true )[ $random_hook ] ),
	'The notice API names nobody for the random-redirect hook.'
);

// Order cannot matter to `$enabled && …`, so priority must not either.
keel_assert(
	array( array(), array(), false ) === keel_test_overlap(
		$random_hook,
		array(
			5           => 'jetpack_random_redirect_core_compat',
			10          => 'keel_defaults_return_false',
			PHP_INT_MAX => 'jetpack_random_redirect_core_compat',
		)
	),
	'Jetpack\'s compat callback is not reported before or after Keel.'
);

// Site Health has nothing to send anybody to.
$GLOBALS['wp_filter'] = array(
	$random_hook => new Keel_Test_Jetpack_Hook(
		array(
			10 => array(
				array( 'function' => 'keel_defaults_return_false' ),
				array( 'function' => 'jetpack_random_redirect_core_compat' ),
			),
		)
	),
);
keel_defaults_policy_overlap_report( true );
$health = keel_defaults_site_health_conflicts();
keel_assert( 'good' === $health['status'], 'Site Health passes when Jetpack\'s compat callback is the only other one. Got ' . $health['status'] );

keel_assert(
	array( array( 'jetpack' ), array(), false ) === keel_test_overlap(
		$random_hook,
		array( 10 => array( 'keel_defaults_return_false', 'jetpack_random_redirect_core_compat', 'jetpack_test_other_random_callback' ) )
	),
	'Another Jetpack callback on the same hook is still reported.'
);
keel_assert(
	array( array( 'rival-plugin' ), array(), false ) === keel_test_overlap(
		$random_hook,
		array( 10 => array( 'keel_defaults_return_false', 'jetpack_random_redirect_core_compat', 'keel_test_rival_random_on' ) )
	),
	'Skipping Jetpack\'s compat callback does not hide a rival beside it.'
);
keel_assert(
	array( array( 'jetpack' ), array(), false ) === keel_test_overlap(
		'comments_open',
		array(
			10 => 'jetpack_random_redirect_core_compat',
			20 => 'keel_defaults_return_false',
		)
	),
	'The same callback on a different policy hook is still reported.'
);
keel_assert( array() === $GLOBALS['keel_foreign_calls'], 'Detection invokes no foreign callback, Jetpack\'s included.' );

/*
 * The skip trusts the name and file, not the body. If Jetpack ever turns
 * redirects back on from this function, the observer at the end of the chain
 * sees true where Keel asked for false, and Keel says the setting is not
 * taking effect.
 */
keel_assert( false === keel_defaults_policy_expectations()[ $random_hook ], 'Keel expects random redirects off by default on WordPress 7.2+.' );
keel_defaults_observe_policy_result( $random_hook, true );
keel_assert( isset( keel_defaults_policy_divergences()[ $random_hook ] ), 'A random-redirect value that ends up true is reported as not taking effect.' );

fwrite( STDOUT, "ok {$keel_scenario}\n" );
