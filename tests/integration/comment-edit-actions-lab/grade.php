<?php
/**
 * Grade the comment-edit-actions probes (docs/review/probes/comment-edit-actions.md).
 *
 * Usage: php grade.php <out dir> <build sha> <cell>...
 * Reads <cell>-base.json, <cell>-<side>.json and <cell>-<side>-on.json, writes
 * results.txt next to them, prints it, and exits 1 on any FAIL.
 *
 * @package keel-defaults
 */

// phpcs:disable -- lab script, never shipped.

$out   = $argv[1];
$sha   = $argv[2];
$cells = array_slice( $argv, 3 );
$side  = getenv( 'LAB_SIDE' ) ?: 'keel';
$label = getenv( 'LAB_LABEL' ) ?: ucfirst( $side );

/** How a target ended up: gone, or "<status>|orig" or "<status>|changed". */
function ea_state( array $run, string $k ): string {
	$row = $run['read'][ $k ] ?? null;
	if ( null === $row ) {
		return 'gone';
	}
	$m    = $run['fixtures']['marker'];
	$orig = array( 'note' => "note-$m", 'c1' => "c1-$m" )[ $k ] ?? "ea-$m-$k";
	return $row['comment_approved'] . '|' . ( $row['comment_content'] === $orig ? 'orig' : 'changed' );
}
function ea_initial( string $k ): string {
	return ( in_array( $k, array( 'p3mac', 'note' ), true ) ? '0' : '1' ) . '|orig';
}
function ea_leak( array $run, string $key ): bool {
	return ! empty( $run['http'][ $key ]['leak'] );
}
function ea_code( array $run, string $key ): string {
	return (string) ( $run['http'][ $key ]['status'] ?? '?' );
}
/** What every request did on one run, for P7. */
function ea_signature( array $run ): array {
	$s = array();
	foreach ( array( 'p1q', 'p1b', 'p2t', 'p2s', 'p3cdc', 'p3mac', 'p6c', 'note', 'c1' ) as $k ) {
		$s[ "state:$k" ] = ea_state( $run, $k );
	}
	foreach ( array_keys( $run['http'] ) as $key ) {
		$s[ "leak:$key" ] = ea_leak( $run, $key ) ? 'leak' : 'none';
	}
	return $s;
}

$lines = array( "comment-edit-actions lab, $label build $sha", '' );
$fail  = 0;
$row   = static function ( string $id, string $cell, bool $ok, string $why ) use ( &$lines, &$fail ) {
	$lines[] = sprintf( '%-4s %-10s %s  %s', $id, $cell, $ok ? 'PASS' : 'FAIL', $why );
	$fail   += $ok ? 0 : 1;
};

foreach ( $cells as $cell ) {
	$b  = json_decode( (string) @file_get_contents( "$out/$cell-base.json" ), true );
	$p  = json_decode( (string) @file_get_contents( "$out/$cell-$side.json" ), true );
	$on = json_decode( (string) @file_get_contents( "$out/$cell-$side-on.json" ), true );
	if ( ! $b || ! $p || ! $on ) {
		$row( 'ALL', $cell, false, 'missing run output' );
		continue;
	}
	$lines[] = "== $cell (WordPress {$p['fixtures']['wp']})";

	// Each refusal row also needs the baseline to show the hole, or the probe proves nothing.
	foreach ( array( 'p1q' => 'P1_query', 'p1b' => 'P1_body' ) as $k => $key ) {
		$bs = ea_state( $b, $k );
		$ps = ea_state( $p, $k );
		$row( 'P1', $cell, ea_initial( $k ) === $ps && ea_initial( $k ) !== $bs, "$key: $label $ps, baseline $bs" );
	}
	foreach ( array( 'p2t' => 'P2_trash', 'p2s' => 'P2_spam' ) as $k => $key ) {
		$row( 'P2', $cell, ! ea_leak( $p, $key ) && ea_leak( $b, $key ) && ea_initial( $k ) === ea_state( $p, $k ), sprintf( '%s: %s %s, baseline %s', $key, $label, ea_leak( $p, $key ) ? 'leaks' : 'no leak', ea_leak( $b, $key ) ? 'leaks' : 'no leak (lab shows no hole)' ) );
	}
	foreach ( array( 'p3cdc' => 'P3_cdc', 'p3mac' => 'P3_mac' ) as $k => $key ) {
		$row( 'P3', $cell, ! ea_leak( $p, $key ) && ea_leak( $b, $key ) && ea_initial( $k ) === ea_state( $p, $k ), sprintf( '%s: %s %s %s, baseline %s', $key, $label, ea_leak( $p, $key ) ? 'leaks' : 'no leak', ea_state( $p, $k ), ea_leak( $b, $key ) ? 'leaks' : 'no leak (lab shows no hole)' ) );
	}
	// Comment 1 takes P5 (edit) then P4_trash on the baseline, so P4_trash grades its
	// status and P5 its content; P4_view must show it on the baseline.
	$bc1 = ea_state( $b, 'c1' );
	$pc1 = ea_state( $p, 'c1' );
	$row( 'P4', $cell, ! ea_leak( $p, 'P4_view' ) && ea_leak( $b, 'P4_view' ), sprintf( 'P4_view: %s %s, baseline %s', $label, ea_leak( $p, 'P4_view' ) ? 'shows comment 1' : 'hides comment 1', ea_leak( $b, 'P4_view' ) ? 'shows it' : 'hides it (lab shows no hole)' ) );
	$row( 'P4', $cell, 0 === strpos( $pc1, '1|' ) && 0 === strpos( $bc1, 'trash|' ), "P4_trash: $label comment 1 $pc1, baseline $bc1" );
	$row( 'P5', $cell, '|orig' === substr( $pc1, -5 ) && '|changed' === substr( $bc1, -8 ), "P5: $label comment 1 $pc1, baseline $bc1" );
	$row( 'P6', $cell, ea_leak( $p, 'P6_view' ) && ea_leak( $b, 'P6_view' ), sprintf( 'P6_view: %s %s, baseline %s', $label, ea_leak( $p, 'P6_view' ) ? 'shows the Note' : 'hides the Note', ea_leak( $b, 'P6_view' ) ? 'shows it' : 'hides it' ) );
	$row( 'P6', $cell, ea_state( $b, 'note' ) === ea_state( $p, 'note' ) && '0|changed' === ea_state( $p, 'note' ) && ea_initial( 'p6c' ) === ea_state( $p, 'p6c' ), sprintf( 'P6_save: %s Note %s, baseline %s; unrelated c %s', $label, ea_state( $p, 'note' ), ea_state( $b, 'note' ), ea_state( $p, 'p6c' ) ) );

	$sb   = ea_signature( $b );
	$so   = ea_signature( $on );
	$diff = array();
	foreach ( $sb as $k => $v ) {
		if ( ( $so[ $k ] ?? '?' ) !== $v ) {
			$diff[] = "$k " . ( $so[ $k ] ?? '?' ) . " (baseline $v)";
		}
	}
	$row( 'P7', $cell, ! $diff, $diff ? 'comments on differs: ' . implode( '; ', $diff ) : 'comments on matches baseline on all ' . count( $sb ) . ' outcomes' );
	$row( 'P8', $cell, 0 === $b['fatals'] + $p['fatals'] + $on['fatals'], "fatals: baseline {$b['fatals']}, $label off {$p['fatals']}, on {$on['fatals']}" );

	$codes = array();
	foreach ( array( 'P1_query', 'P1_body', 'P2_trash', 'P2_spam', 'P3_cdc', 'P3_mac', 'P4_view', 'P4_trash', 'P5' ) as $key ) {
		$codes[] = "$key " . ea_code( $p, $key ) . ' (baseline ' . ea_code( $b, $key ) . ')';
	}
	$lines[] = sprintf( '%-4s %-10s REPORT %s', 'R1', $cell, implode( ', ', $codes ) );
	$lines[] = '';
}

$lines[] = $fail ? "$fail FAIL" : 'all PASS';
$text    = implode( "\n", $lines ) . "\n";
file_put_contents( "$out/results.txt", $text );
echo $text;
exit( $fail ? 1 : 0 );
