<?php
/**
 * Check that grade.php fails broken observations instead of passing them.
 *
 * Usage: php grade-selftest.php <dir with <cell>-{base,<side>}.json> <cell>
 * Takes one cell's real observations, breaks them one way at a time (a 500, a
 * 000, a missing request, a missing database read, a redirect back into the
 * comment screens, a missing file), and runs grade.php on each copy. Each
 * broken copy must exit 1 with the broken row itself marked FAIL. Exits 1 if
 * any broken row passed.
 *
 * @package keel-defaults
 */

// phpcs:disable -- lab script, never shipped.

$dir  = $argv[1];
$cell = $argv[2];
$side = getenv( 'LAB_SIDE' ) ?: 'keel';
$b    = json_decode( (string) file_get_contents( "$dir/$cell-base.json" ), true );
$k    = json_decode( (string) file_get_contents( "$dir/$cell-$side.json" ), true );

// name => array( row that must turn FAIL ('cell' for the whole cell), breaker ).
$cases = array(
	'P2 answered 500'         => array( 'P2', static function ( &$k, &$b ) { $k['http']['P2_admin'] = '500 0 0 0 -'; } ),
	'P1 got no answer (000)'  => array( 'P1', static function ( &$k, &$b ) { $k['http']['P1_list'] = '000 0 0 0 -'; } ),
	'P12 request missing'     => array( 'P12', static function ( &$k, &$b ) { unset( $k['http']['P12_typed_trash'] ); } ),
	'P4 baseline request 500' => array( 'P4', static function ( &$k, &$b ) { $b['http']['P4_spam'] = '500 0 0 0 -'; } ),
	'P14 redirect to list'    => array( 'P14', static function ( &$k, &$b ) { $k['http']['P14_note'] = '302 0 0 0 /wp-admin/edit-comments.php'; } ),
	'P13 rows not read'       => array( 'P13', static function ( &$k, &$b ) { $k['read']['rows'] = array(); } ),
	'P17 missing'             => array( 'P17', static function ( &$k, &$b ) { unset( $k['http']['P17'] ); } ),
	'P18 missing'             => array( 'P18', static function ( &$k, &$b ) { unset( $k['http']['P18'] ); } ),
	'read missing'            => array( 'cell', static function ( &$k, &$b ) { unset( $k['read'] ); } ),
	'plugin file missing'     => array( 'cell', null ),
);

$bad = 0;
foreach ( $cases as $name => list( $want, $break ) ) {
	$tmp = sys_get_temp_dir() . '/lo-selftest-' . getmypid() . '-' . md5( $name );
	@mkdir( $tmp );
	$kk = $k;
	$bb = $b;
	file_put_contents( "$tmp/$cell-base.json", json_encode( $bb ) );
	if ( $break ) {
		$break( $kk, $bb );
		file_put_contents( "$tmp/$cell-base.json", json_encode( $bb ) );
		file_put_contents( "$tmp/$cell-$side.json", json_encode( $kk ) );
	}
	$out = array();
	exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/grade.php' ) . ' ' . escapeshellarg( $tmp ) . ' selftest ' . escapeshellarg( $cell ) . ' 2>&1', $out, $status );
	// The broken row itself must read FAIL, so a row failing for another reason can't hide a grader bug.
	$hit = false;
	foreach ( $out as $line ) {
		$hit = $hit || ( 'cell' === $want ? false !== strpos( $line, "== $cell: missing" ) : 0 === strpos( $line, sprintf( '%-4s FAIL', $want ) ) );
	}
	$ok = 1 === $status && $hit;
	$bad += $ok ? 0 : 1;
	echo ( $ok ? 'ok    ' : 'PASSED (grader bug) ' ) . $name . "\n";
	array_map( 'unlink', glob( "$tmp/*" ) );
	rmdir( $tmp );
}
echo $bad ? "grade self-test: $bad broken case(s) passed\n" : "grade self-test: every broken case failed, as it should\n";
exit( $bad ? 1 : 0 );
