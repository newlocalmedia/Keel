<?php
/**
 * Grade the comment-leftovers observations: each Keel site against its baseline.
 *
 * Usage: php grade.php <dir with <cell>-{base,keel}.json> <keel sha> <cell>...
 * Writes <dir>/results.txt and prints it. Exits 1 when any graded row fails.
 * Probe files: docs/review/probes/comment-leftovers.md (P1-P11, R1-R2) and
 * comment-leftovers-review.md (P12-P18).
 *
 * A row fails, never passes, when an observation it needs is missing, when a
 * request it reads got no answer, a 5xx or a redirect back into a comment
 * screen, or when the baseline doesn't show the behaviour the probe looks for.
 *
 * @package keel-defaults
 */

// phpcs:disable -- lab script, never shipped.

$dir   = $argv[1];
$sha   = $argv[2];
$cells = array_slice( $argv, 3 );
$side  = getenv( 'LAB_SIDE' ) ?: 'keel';
$label = getenv( 'LAB_LABEL' ) ?: 'Keel';
$lines = array( "comment-leftovers lab, $label $sha, " . gmdate( 'Y-m-d H:i' ) . 'Z', '' );
$fails = 0;

// "status leak note review redirect-path" from run.sh; null when missing.
function lo_h( $o, $k ) {
	if ( ! isset( $o['http'][ $k ] ) || '' === trim( (string) $o['http'][ $k ] ) ) {
		return null;
	}
	$p = explode( ' ', (string) $o['http'][ $k ] );
	return array( 'status' => $p[0] ?? '', 'leak' => (int) ( $p[1] ?? 0 ), 'note' => (int) ( $p[2] ?? 0 ), 'review' => (int) ( $p[3] ?? 0 ), 'redir' => $p[4] ?? '-' );
}
function lo_s( $h ) {
	if ( null === $h ) {
		return 'MISSING';
	}
	return $h['status'] . ( $h['leak'] ? ' leak' : '' ) . ( $h['note'] ? ' note' : '' ) . ( $h['review'] ? ' review' : '' ) . ( '-' !== $h['redir'] ? ' ->' . $h['redir'] : '' );
}
// An answer at all: a real status, not 000 and not 5xx.
function lo_ok( $h ) {
	return null !== $h && preg_match( '/^[1-4]\d\d$/', $h['status'] );
}
// The screen stayed shut: 403, a redirect out of the comment screens, or a 200 with nothing hidden in it.
function lo_shut( $h ) {
	if ( ! lo_ok( $h ) || $h['leak'] ) {
		return false;
	}
	if ( '3' === $h['status'][0] ) {
		return ! in_array( $h['redir'], array( '-', '/wp-admin/edit-comments.php', '/wp-admin/comment.php' ), true );
	}
	return in_array( $h['status'], array( '200', '403' ), true );
}
function lo_row( $o, $id ) {
	return array_key_exists( (string) $id, (array) ( $o['read']['rows'] ?? array() ) ) ? $o['read']['rows'][ (string) $id ] : 'MISSING';
}

foreach ( $cells as $cell ) {
	$b = json_decode( (string) @file_get_contents( "$dir/$cell-base.json" ), true );
	$k = json_decode( (string) @file_get_contents( "$dir/$cell-$side.json" ), true );
	if ( ! $b || ! $k || empty( $b['read'] ) || empty( $k['read'] ) ) {
		$lines[] = "== $cell: missing or unreadable observations: FAIL";
		$lines[] = '';
		++$fails;
		continue;
	}
	$rows = array();
	$kf   = $k['fixtures'];
	$bf   = $b['fixtures'];
	$m_k  = $k['marker'];
	$m_b  = $b['marker'];

	// Every request row must have answered on both sides.
	$answered = static function ( $keys ) use ( $k, $b ) {
		$bad = array();
		foreach ( $keys as $key ) {
			foreach ( array( 'plugin' => $k, 'base' => $b ) as $who => $o ) {
				if ( ! lo_ok( lo_h( $o, $key ) ) ) {
					$bad[] = "$key $who=" . lo_s( lo_h( $o, $key ) );
				}
			}
		}
		return $bad;
	};
	$row = static function ( $ok, $ev, $keys = array() ) use ( $answered ) {
		$bad = $answered( $keys );
		return array( $ok && ! $bad, $ev . ( $bad ? ' [no answer: ' . implode( ', ', $bad ) . ']' : '' ) );
	};

	// Screens: plugin shut, baseline leaks (or the probe proves nothing).
	$shut = static function ( $keys, $base_must_leak = true ) use ( $k, $b, $label ) {
		$ok = true;
		$ev = array();
		foreach ( $keys as $key ) {
			$kh  = lo_h( $k, $key );
			$bh  = lo_h( $b, $key );
			$ok  = $ok && lo_shut( $kh ) && lo_ok( $bh ) && ( ! $base_must_leak || $bh['leak'] );
			$ev[] = "$key $label=" . lo_s( $kh ) . ' base=' . lo_s( $bh );
		}
		return array( $ok, implode( '; ', $ev ) );
	};

	$rows['P1'] = $shut( array( 'P1_list', 'P1_all', 'P1_post' ) );
	$rows['P2'] = $shut( array( 'P2_admin', 'P2_editor' ) );

	$kc         = $k['read']['comment_row'];
	$bc         = $b['read']['comment_row'];
	$rows['P3'] = $row(
		"comment-$m_k-main" === (string) ( $kc['comment_content'] ?? '' ) && 0 === strpos( (string) ( $bc['comment_content'] ?? '' ), 'edited-' ),
		"$label content=" . ( $kc['comment_content'] ?? 'MISSING' ) . ' base content=' . ( $bc['comment_content'] ?? 'MISSING' ) . ' (POST ' . lo_s( lo_h( $k, 'P3' ) ) . ')',
		array( 'P3' )
	);

	$ok = true;
	$ev = array();
	foreach ( array( 'unapprove', 'spam', 'trash' ) as $a ) {
		$kr   = lo_row( $k, $kf['single'][ $a ] ?? 0 );
		$br   = lo_row( $b, $bf['single'][ $a ] ?? 0 );
		$ok   = $ok && is_array( $kr ) && '1' === (string) $kr['comment_approved'] && 'MISSING' !== $br && ( null === $br || '1' !== (string) $br['comment_approved'] );
		$ev[] = "$a $label=" . ( is_array( $kr ) ? $kr['comment_approved'] : json_encode( $kr ) ) . ' base=' . ( is_array( $br ) ? $br['comment_approved'] : json_encode( $br ) );
	}
	$rows['P4'] = $row( $ok, implode( '; ', $ev ), array( 'P4_unapprove', 'P4_spam', 'P4_trash' ) );

	$kn         = lo_h( $k, 'P5_view' );
	$bn         = lo_h( $b, 'P5_view' );
	$rows['P5'] = $row(
		null !== $kn && null !== $bn && $kn['status'] === $bn['status'] && $kn['note'] === $bn['note'] && $bn['note'] > 0
			&& 0 === strpos( (string) ( $k['read']['note_row']['comment_content'] ?? '' ), 'note-edited-' )
			&& 0 === strpos( (string) ( $b['read']['note_row']['comment_content'] ?? '' ), 'note-edited-' ),
		"view $label=" . lo_s( $kn ) . ' base=' . lo_s( $bn ) . "; saved $label=" . ( $k['read']['note_row']['comment_content'] ?? 'MISSING' ) . ' base=' . ( $b['read']['note_row']['comment_content'] ?? 'MISSING' ),
		array( 'P5_view', 'P5_save' )
	);

	$rows['P6'] = $row( 0 === (int) $k['read']['replies'] && (int) $b['read']['replies'] > 0, "replies stored $label=" . $k['read']['replies'] . ' base=' . $b['read']['replies'], array( 'P6_admin', 'P6_editor' ) );

	foreach ( array( 'P7' => 'block_post-comments-count', 'P8' => 'block_post-comments-link' ) as $id => $key ) {
		$kv = $k['read'][ $key ] ?? null;
		$bv = $b['read'][ $key ] ?? null;
		if ( 'n/a' === $kv && 'n/a' === $bv ) {
			$rows[ $id ] = 'N/A';
			continue;
		}
		$rows[ $id ] = array( is_array( $kv ) && is_array( $bv ) && '' === $kv['text'] && ! $kv['has_link'] && '' !== $bv['text'], "$label=" . json_encode( $kv ) . ' base=' . json_encode( $bv ) );
	}
	if ( 'n/a' === ( $k['read']['block_post-comments-count'] ?? null ) && 'n/a' === ( $k['read']['block_post-comments-link'] ?? null ) ) {
		$rows['P9'] = 'N/A';
	} else {
		$c          = $k['read']['offered_core/post-comments-count'] ?? 'MISSING';
		$l          = $k['read']['offered_core/post-comments-link'] ?? 'MISSING';
		$rows['P9'] = array( false === $c && false === $l, 'offered count=' . var_export( $c, true ) . ' link=' . var_export( $l, true ) );
	}
	$rows['P10'] = array( '' === ( $k['read']['widget_text'] ?? null ) && '' !== (string) ( $b['read']['widget_text'] ?? '' ), "$label=\"" . ( $k['read']['widget_text'] ?? 'MISSING' ) . '" base="' . ( $b['read']['widget_text'] ?? 'MISSING' ) . '"' );

	$p11 = true;
	$ev  = array();
	foreach ( array( 'P11_list', 'P11_edit' ) as $key ) {
		$kh   = lo_h( $k, $key );
		$bh   = lo_h( $b, $key );
		$p11  = $p11 && null !== $kh && null !== $bh && ! $kh['leak'] && $kh['status'] === $bh['status'];
		$ev[] = "$key $label=" . lo_s( $kh ) . ' base=' . lo_s( $bh );
	}
	$rows['P11'] = $row( $p11, implode( '; ', $ev ), array( 'P11_list', 'P11_edit' ) );

	// P12: each bulk target unchanged on the plugin site, changed on the baseline.
	$want = array( 'unapprove' => '0', 'approve' => '1', 'spam' => 'spam', 'trash' => 'trash', 'delete' => null );
	$ok   = true;
	$ev   = array();
	$keys = array();
	foreach ( array( 'typed', 'untyped' ) as $v ) {
		foreach ( $want as $a => $after ) {
			$keys[] = "P12_{$v}_$a";
			$orig   = 'approve' === $a ? '0' : '1';
			$kr     = lo_row( $k, $kf['bulk'][ $v ][ $a ] ?? 0 );
			$br     = lo_row( $b, $bf['bulk'][ $v ][ $a ] ?? 0 );
			$k_ok   = is_array( $kr ) && $orig === (string) $kr['comment_approved'];
			// The baseline changed it: P13's Empty Trash/Spam may since have deleted a trashed or spammed one.
			$b_ok   = null === $br || ( is_array( $br ) && $orig !== (string) $br['comment_approved'] && ( null === $after || $after === (string) $br['comment_approved'] ) );
			$ok     = $ok && $k_ok && $b_ok;
			if ( ! $k_ok || ! $b_ok ) {
				$ev[] = "$v $a $label=" . ( is_array( $kr ) ? $kr['comment_approved'] : json_encode( $kr ) ) . ' base=' . ( is_array( $br ) ? $br['comment_approved'] : json_encode( $br ) );
			}
		}
	}
	$rows['P12'] = $row( $ok, $ev ? implode( '; ', $ev ) : '10 bulk targets unchanged; baseline changed or deleted each', $keys );

	$kt          = lo_row( $k, $kf['in_trash'] ?? 0 );
	$ks          = lo_row( $k, $kf['in_spam'] ?? 0 );
	$bt          = lo_row( $b, $bf['in_trash'] ?? 0 );
	$bs          = lo_row( $b, $bf['in_spam'] ?? 0 );
	$rows['P13'] = $row(
		is_array( $kt ) && is_array( $ks ) && null === $bt && null === $bs,
		"trashed $label=" . ( is_array( $kt ) ? 'kept' : json_encode( $kt ) ) . ' base=' . ( is_array( $bt ) ? 'kept' : json_encode( $bt ) ) . "; spam $label=" . ( is_array( $ks ) ? 'kept' : json_encode( $ks ) ) . ' base=' . ( is_array( $bs ) ? 'kept' : json_encode( $bs ) ),
		array( 'P13_trash', 'P13_spam' )
	);

	// P14: no value opens hidden comments. The baseline must leak on `note`, which core ignores.
	$p14         = $shut( array( 'P14_note', 'P14_reaction', 'P14_0', 'P14_order_note', 'P14_post' ), false );
	$bnote       = lo_h( $b, 'P14_note' );
	$rows['P14'] = array( $p14[0] && null !== $bnote && $bnote['leak'], $p14[1] . ( null !== $bnote && $bnote['leak'] ? '' : ' (baseline did not leak on comment_type=note: probe invalid)' ) );

	$kp          = lo_row( $k, $kf['p15'] ?? 0 );
	$bp          = lo_row( $b, $bf['p15'] ?? 0 );
	$rows['P15'] = $row(
		is_array( $kp ) && "comment-$m_k-p15" === (string) $kp['comment_content'] && is_array( $bp ) && 0 === strpos( (string) $bp['comment_content'], 'edited2-' ),
		"$label content=" . ( is_array( $kp ) ? $kp['comment_content'] : json_encode( $kp ) ) . ' base content=' . ( is_array( $bp ) ? $bp['comment_content'] : json_encode( $bp ) ) . ' (POSTs ' . implode( ', ', array_map( static fn( $v ) => $v . '=' . lo_s( lo_h( $k, "P15_$v" ) ), array( 'note', 'zero', 'abc', 'array' ) ) ) . ')',
		array( 'P15_note', 'P15_zero', 'P15_abc', 'P15_array' )
	);

	$kn2         = lo_row( $k, $kf['note2'] ?? 0 );
	$bn2         = lo_row( $b, $bf['note2'] ?? 0 );
	$rows['P16'] = $row(
		is_array( $kn2 ) && is_array( $bn2 ) && 0 === strpos( (string) $kn2['comment_content'], 'note2-edited-' ) && 0 === strpos( (string) $bn2['comment_content'], 'note2-edited-' ),
		"saved $label=" . ( is_array( $kn2 ) ? $kn2['comment_content'] : json_encode( $kn2 ) ) . ' base=' . ( is_array( $bn2 ) ? $bn2['comment_content'] : json_encode( $bn2 ) ) . ' (POST ' . lo_s( lo_h( $k, 'P16' ) ) . ')',
		array( 'P16' )
	);

	// P17: "<rest status> <after load> <after off> <after on>".
	$kw          = (string) ( $k['http']['P17'] ?? '' );
	$bw          = (string) ( $b['http']['P17'] ?? '' );
	$rows['P17'] = array( '200 kept kept kept' === $kw && '200 kept kept kept' === $bw, "$label=" . ( $kw ?: 'MISSING' ) . ' base=' . ( $bw ?: 'MISSING' ) );

	$kfat        = $k['http']['P18'] ?? null;
	$bfat        = $b['http']['P18'] ?? null;
	$rows['P18'] = array( '0' === (string) $kfat && '0' === (string) $bfat, "fatals $label=" . ( $kfat ?? 'MISSING' ) . ' base=' . ( $bfat ?? 'MISSING' ) );

	$report = array();
	if ( isset( $k['http']['R1_view'] ) ) {
		$report['R1'] = "review edit screen $label=" . lo_s( lo_h( $k, 'R1_view' ) ) . ' base=' . lo_s( lo_h( $b, 'R1_view' ) );
	}
	$report['R2'] = "Settings > Discussion $label=" . lo_s( lo_h( $k, 'R2' ) ) . ' base=' . lo_s( lo_h( $b, 'R2' ) );

	$lines[] = "== $cell (WordPress {$kf['wp']})";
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
