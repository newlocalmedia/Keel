<?php
/**
 * Grade the comment-leftovers observations: each Keel site against its baseline.
 *
 * Usage: php grade.php <dir with <cell>-{base,keel}.json> <keel sha> <cell>...
 * Writes <dir>/results.txt and prints it. Exits 1 when any graded row fails.
 * Probe file: docs/review/probes/comment-leftovers.md.
 *
 * @package keel-defaults
 */

// phpcs:disable -- lab script, never shipped.

$dir   = $argv[1];
$sha   = $argv[2];
$cells = array_slice( $argv, 3 );
$lines = array( "comment-leftovers lab, Keel $sha, " . gmdate( 'Y-m-d H:i' ) . 'Z', '' );
$fails = 0;

// "status leak note review" from run.sh.
function lo_h( $o, $k ) {
	$p = explode( ' ', (string) ( $o['http'][ $k ] ?? '' ) );
	return array( 'status' => $p[0] ?? '', 'leak' => (int) ( $p[1] ?? 0 ), 'note' => (int) ( $p[2] ?? 0 ), 'review' => (int) ( $p[3] ?? 0 ) );
}
function lo_s( $h ) {
	return $h['status'] . ( $h['leak'] ? ' leak' : '' ) . ( $h['note'] ? ' note' : '' ) . ( $h['review'] ? ' review' : '' );
}

foreach ( $cells as $cell ) {
	$b = json_decode( (string) @file_get_contents( "$dir/$cell-base.json" ), true );
	$k = json_decode( (string) @file_get_contents( "$dir/$cell-keel.json" ), true );
	if ( ! $b || ! $k ) {
		$lines[] = "$cell: missing observations";
		++$fails;
		continue;
	}
	$is72 = version_compare( $k['fixtures']['wp'], '7.2', '>=' );
	$rows = array();

	// Sanity: the baseline must show what the probes look for, or a row proves nothing.
	$base_leaks = lo_h( $b, 'P1_list' )['leak'] && lo_h( $b, 'P2_admin' )['leak'];

	$no_leak = static function ( $keys ) use ( $k, $b, $base_leaks ) {
		$ev = array();
		$ok = $base_leaks;
		foreach ( $keys as $key ) {
			$h    = lo_h( $k, $key );
			$ok   = $ok && ! $h['leak'];
			$ev[] = "$key keel=" . lo_s( $h ) . ' base=' . lo_s( lo_h( $b, $key ) );
		}
		return array( $ok, implode( '; ', $ev ) . ( $base_leaks ? '' : ' (baseline showed no comment: probe invalid)' ) );
	};

	$rows['P1'] = $no_leak( array( 'P1_list', 'P1_all', 'P1_post' ) );
	$rows['P2'] = $no_leak( array( 'P2_admin', 'P2_editor' ) );

	$kc = $k['read']['comment_row'];
	$bc = $b['read']['comment_row'];
	$rows['P3'] = array(
		false === strpos( (string) $kc['comment_content'], 'edited-' ) && false !== strpos( (string) $bc['comment_content'], 'edited-' ),
		'keel content=' . $kc['comment_content'] . ' base content=' . $bc['comment_content'] . ' (POST ' . ( $k['http']['P3'] ?? '' ) . ')',
	);
	$rows['P4'] = array(
		'1' === (string) $kc['comment_approved'] && '1' !== (string) $bc['comment_approved'],
		'keel approved=' . $kc['comment_approved'] . ' base approved=' . $bc['comment_approved'],
	);

	$kn = lo_h( $k, 'P5_view' );
	$bn = lo_h( $b, 'P5_view' );
	$rows['P5'] = array(
		$kn['status'] === $bn['status'] && $kn['note'] === $bn['note'] && $bn['note'] > 0
			&& false !== strpos( (string) $k['read']['note_row']['comment_content'], 'note-edited-' )
			&& false !== strpos( (string) $b['read']['note_row']['comment_content'], 'note-edited-' ),
		'view keel=' . lo_s( $kn ) . ' base=' . lo_s( $bn ) . '; saved keel=' . $k['read']['note_row']['comment_content'] . ' base=' . $b['read']['note_row']['comment_content'],
	);

	$rows['P6'] = array( 0 === (int) $k['read']['replies'] && (int) $b['read']['replies'] > 0, 'replies stored keel=' . $k['read']['replies'] . ' base=' . $b['read']['replies'] );

	foreach ( array( 'P7' => 'block_post-comments-count', 'P8' => 'block_post-comments-link' ) as $id => $key ) {
		if ( ! $is72 ) {
			$rows[ $id ] = 'N/A';
			continue;
		}
		$kv          = $k['read'][ $key ];
		$bv          = $b['read'][ $key ];
		$rows[ $id ] = array( '' === $kv['text'] && ! $kv['has_link'] && '' !== $bv['text'], 'keel=' . json_encode( $kv ) . ' base=' . json_encode( $bv ) );
	}
	if ( $is72 ) {
		$off         = ! $k['read']['offered_core/post-comments-count'] && ! $k['read']['offered_core/post-comments-link'];
		$rows['P9']  = array( $off, 'offered count=' . var_export( $k['read']['offered_core/post-comments-count'], true ) . ' link=' . var_export( $k['read']['offered_core/post-comments-link'], true ) );
	} else {
		$rows['P9'] = 'N/A';
	}
	$rows['P10'] = array( '' === $k['read']['widget_text'] && '' !== $b['read']['widget_text'], 'keel="' . $k['read']['widget_text'] . '" base="' . $b['read']['widget_text'] . '"' );

	$p11 = true;
	$ev  = array();
	foreach ( array( 'P11_list', 'P11_edit' ) as $key ) {
		$kh   = lo_h( $k, $key );
		$bh   = lo_h( $b, $key );
		$p11  = $p11 && ! $kh['leak'] && $kh['status'] === $bh['status'];
		$ev[] = "$key keel=" . lo_s( $kh ) . ' base=' . lo_s( $bh );
	}
	$rows['P11'] = array( $p11, implode( '; ', $ev ) );

	$report = array();
	if ( isset( $k['http']['R1_view'] ) ) {
		$report['R1'] = 'review edit screen keel=' . lo_s( lo_h( $k, 'R1_view' ) ) . ' base=' . lo_s( lo_h( $b, 'R1_view' ) );
	}
	$report['R2'] = 'Settings > Discussion keel=' . lo_s( lo_h( $k, 'R2' ) ) . ' base=' . lo_s( lo_h( $b, 'R2' ) );

	$lines[] = "== $cell (WordPress {$k['fixtures']['wp']})";
	foreach ( $rows as $id => $res ) {
		if ( 'N/A' === $res ) {
			$lines[] = sprintf( '%-4s N/A', $id );
			continue;
		}
		$fails  += $res[0] ? 0 : 1;
		$lines[] = sprintf( '%-4s %s  %s', $id, $res[0] ? 'PASS' : 'FAIL', $res[1] );
	}
	foreach ( $report as $id => $text ) {
		$lines[] = sprintf( '%-4s REPORT  %s', $id, $text );
	}
	$lines[] = '';
}

$lines[] = $fails ? "$fails graded row(s) failed." : 'All graded rows passed.';
file_put_contents( "$dir/results.txt", implode( "\n", $lines ) . "\n" );
echo implode( "\n", $lines ) . "\n";
exit( $fails ? 1 : 0 );
