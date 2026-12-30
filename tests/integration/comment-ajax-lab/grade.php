<?php
/**
 * Grade the comment-ajax observations against the baseline.
 *
 * Usage: php grade.php <dir> <sha> <cell>...  (LAB_SIDE names the plugin side, default keel)
 * Reads <cell>-base.json, <cell>-<side>.json (comments off) and
 * <cell>-<side>-on.json (comments turned on). Writes <dir>/results.txt.
 * Probe files: docs/review/probes/comment-ajax-moderation.md (P1-P10, R1-R2)
 * and comment-ajax-moderation-review.md (P11-P13).
 *
 * A row fails, never passes, when an observation it needs is missing, a
 * request got no answer or a 5xx, or the baseline doesn't show the change the
 * probe looks for.
 *
 * @package keel-defaults
 */

// phpcs:disable -- lab script, never shipped.

$dir   = $argv[1];
$sha   = $argv[2];
$cells = array_slice( $argv, 3 );
$side  = getenv( 'LAB_SIDE' ) ?: 'keel';
$label = getenv( 'LAB_LABEL' ) ?: 'Keel';
$lines = array( "comment-ajax lab, $label $sha, " . gmdate( 'Y-m-d H:i' ) . 'Z', '' );
$fails = 0;

const AJ_ACTIONS = array( 'quickedit', 'dim_approve', 'dim_unapprove', 'trash', 'spam', 'untrash', 'unspam', 'delete' );
const AJ_START   = array( 'woodel' => '1', 'crosspost' => '0', 'quickedit' => '1', 'dim_approve' => '0', 'dim_unapprove' => '1', 'trash' => '1', 'spam' => '1', 'untrash' => 'trash', 'unspam' => 'spam', 'delete' => 'trash', 'approve_reply' => '0', 'approve_reply_ed' => '0', 'reply' => '1' );

// "gone", "<status> orig", "<status> edited", or "MISSING".
function aj_state( $o, $key ) {
	if ( ! is_array( $o['read']['rows'] ?? null ) || ! array_key_exists( $key, $o['read']['rows'] ) ) {
		return 'MISSING';
	}
	$r = $o['read']['rows'][ $key ];
	if ( null === $r ) {
		return 'gone';
	}
	list( $g, $a ) = explode( '.', $key );
	$m = $o['fixtures']['marker'];
	$c = (string) $r['comment_content'];
	return $r['comment_approved'] . ( "$g-$m-$a" === $c ? ' orig' : ( "$g-$m-edited" === $c ? ' edited' : ' other' ) );
}
function aj_unchanged( $o, $key ) {
	list( , $a ) = explode( '.', $key );
	return AJ_START[ $a ] . ' orig' === aj_state( $o, $key );
}
function aj_changed( $o, $key ) {
	$s = aj_state( $o, $key );
	return 'MISSING' !== $s && ! aj_unchanged( $o, $key );
}
function aj_ok( $o, $key ) {
	$h = $o['http'][ $key ] ?? null;
	return is_array( $h ) && preg_match( '/^[1-4]\d\d$/', (string) $h['status'] );
}
function aj_replies( $o, $key ) {
	return $o['read']['replies'][ $key ] ?? 'MISSING';
}

foreach ( $cells as $cell ) {
	$b = json_decode( (string) @file_get_contents( "$dir/$cell-base.json" ), true );
	$k = json_decode( (string) @file_get_contents( "$dir/$cell-$side.json" ), true );
	$n = json_decode( (string) @file_get_contents( "$dir/$cell-$side-on.json" ), true );
	if ( ! $b || ! $k || ! $n || empty( $b['read'] ) || empty( $k['read'] ) || empty( $n['read'] ) ) {
		$lines[] = "== $cell: missing or unreadable observations: FAIL";
		$lines[] = '';
		++$fails;
		continue;
	}
	$rows = array();
	$need = static function ( $keys, ...$os ) {
		$bad = array();
		foreach ( $os as $i => $o ) {
			foreach ( $keys as $key ) {
				if ( ! aj_ok( $o, $key ) ) {
					$bad[] = $key;
				}
			}
		}
		return $bad ? ' [no answer: ' . implode( ', ', array_unique( $bad ) ) . ']' : '';
	};
	$grade = static function ( $ok, $ev, $bad ) {
		return array( $ok && '' === $bad, $ev . $bad );
	};

	// P1
	$ok = true;
	$ev = array();
	foreach ( array( 'hidden.approve_reply' => 'admin', 'hidden.approve_reply_ed' => 'editor' ) as $key => $who ) {
		$ok   = $ok && aj_unchanged( $k, $key ) && 0 === aj_replies( $k, $key ) && '1 orig' === aj_state( $b, $key ) && 1 === aj_replies( $b, $key );
		$ev[] = "$who $label=" . aj_state( $k, $key ) . ' replies ' . json_encode( aj_replies( $k, $key ) ) . ' base=' . aj_state( $b, $key ) . ' replies ' . json_encode( aj_replies( $b, $key ) );
	}
	$rows['P1'] = $grade( $ok, implode( '; ', $ev ), $need( array( 'hidden.approve_reply', 'hidden.approve_reply_ed' ), $k, $b ) );

	$rows['P2'] = $grade( 0 === aj_replies( $k, 'hidden.reply' ) && 1 === aj_replies( $b, 'hidden.reply' ), "replies $label=" . json_encode( aj_replies( $k, 'hidden.reply' ) ) . ' base=' . json_encode( aj_replies( $b, 'hidden.reply' ) ), $need( array( 'hidden.reply' ), $k, $b ) );
	$rows['P3'] = $grade( aj_unchanged( $k, 'hidden.quickedit' ) && '1 edited' === aj_state( $b, 'hidden.quickedit' ), "$label=" . aj_state( $k, 'hidden.quickedit' ) . ' base=' . aj_state( $b, 'hidden.quickedit' ), $need( array( 'hidden.quickedit' ), $k, $b ) );

	foreach ( array( 'P4' => array( 'dim_approve', 'dim_unapprove' ), 'P5' => array( 'trash', 'spam', 'untrash', 'unspam', 'delete' ) ) as $id => $acts ) {
		$ok   = true;
		$ev   = array();
		$keys = array();
		foreach ( $acts as $a ) {
			$key    = "hidden.$a";
			$keys[] = $key;
			$ok     = $ok && aj_unchanged( $k, $key ) && aj_changed( $b, $key );
			$ev[]   = "$a $label=" . aj_state( $k, $key ) . ' base=' . aj_state( $b, $key );
		}
		$rows[ $id ] = $grade( $ok, implode( '; ', $ev ), $need( $keys, $k, $b ) );
	}

	$leak = static function ( $o ) {
		return false !== strpos( (string) ( $o['http']['get_comments']['body'] ?? '' ), 'hidden-' . $o['fixtures']['marker'] . '-' );
	};
	$rows['P6'] = $grade( ! $leak( $k ) && $leak( $b ), "$label " . ( $leak( $k ) ? 'leaks' : 'clean' ) . ', base ' . ( $leak( $b ) ? 'leaks' : 'clean (probe invalid)' ), $need( array( 'get_comments' ), $k, $b ) );

	// P7: non-hidden groups match the baseline.
	$ok   = true;
	$ev   = array();
	$keys = array();
	$groups = array_diff( array_keys( (array) $b['fixtures']['targets'] ), array( 'hidden' ) );
	foreach ( $groups as $g ) {
		foreach ( AJ_ACTIONS as $a ) {
			$key    = "$g.$a";
			$keys[] = $key;
			$same   = aj_state( $k, $key ) === aj_state( $b, $key ) && 'MISSING' !== aj_state( $b, $key );
			$ok     = $ok && $same;
			if ( ! $same ) {
				$ev[] = "$key $label=" . aj_state( $k, $key ) . ' base=' . aj_state( $b, $key );
			}
		}
	}
	$rows['P7'] = $grade( $ok, $ev ? implode( '; ', $ev ) : count( $keys ) . ' outcomes match the baseline (' . implode( ', ', $groups ) . ')', $need( $keys, $k, $b ) );

	if ( ! empty( $b['fixtures']['order'] ) ) {
		$kw         = array( $k['read']['woo_added'] ?? 'MISSING', $k['read']['woo_deleted'] ?? 'MISSING' );
		$bw         = array( $b['read']['woo_added'] ?? 'MISSING', $b['read']['woo_deleted'] ?? 'MISSING' );
		$rows['P8'] = $grade( array( 1, true ) === $kw && array( 1, true ) === $bw, "added/deleted $label=" . json_encode( $kw ) . ' base=' . json_encode( $bw ), $need( array( 'woo_add', 'woo_delete' ), $k, $b ) );
	} else {
		$rows['P8'] = 'N/A';
	}

	// P9: comments on, everything matches the baseline.
	$ok   = true;
	$ev   = array();
	$keys = array();
	foreach ( array_keys( (array) $b['fixtures']['targets'] ) as $g ) {
		foreach ( array_keys( AJ_START ) as $a ) {
			if ( in_array( $a, array( 'woodel', 'crosspost' ), true ) ) {
				continue; // Extra targets, graded in P11 to P13.
			}
			$key    = "$g.$a";
			$keys[] = $key;
			$same   = aj_state( $n, $key ) === aj_state( $b, $key ) && aj_replies( $n, $key ) === aj_replies( $b, $key ) && 'MISSING' !== aj_state( $b, $key );
			$ok     = $ok && $same;
			if ( ! $same ) {
				$ev[] = "$key on=" . aj_state( $n, $key ) . '/' . json_encode( aj_replies( $n, $key ) ) . ' base=' . aj_state( $b, $key ) . '/' . json_encode( aj_replies( $b, $key ) );
			}
		}
	}
	$keys[] = 'get_comments';
	$ok     = $ok && $leak( $n ) === $leak( $b );
	if ( ! empty( $b['fixtures']['order'] ) ) {
		$ok     = $ok && ( $n['read']['woo_added'] ?? null ) === ( $b['read']['woo_added'] ?? 0 ) && ( $n['read']['woo_deleted'] ?? null ) === ( $b['read']['woo_deleted'] ?? 0 );
		$keys[] = 'woo_add';
		$keys[] = 'woo_delete';
	}
	$rows['P9'] = $grade( $ok, $ev ? implode( '; ', $ev ) : count( $keys ) . ' outcomes match the baseline with comments on', $need( $keys, $n, $b ) );

	$rows['P10'] = array( 0 === ( $k['fatals'] ?? null ) && 0 === ( $n['fatals'] ?? null ) && 0 === ( $b['fatals'] ?? null ), 'fatals off=' . json_encode( $k['fatals'] ?? null ) . ' on=' . json_encode( $n['fatals'] ?? null ) . ' base=' . json_encode( $b['fatals'] ?? null ) );

	// P11-P13 (comment-ajax-moderation-review.md).
	if ( ! empty( $b['fixtures']['order'] ) ) {
		$rows['P11'] = $grade( aj_unchanged( $k, 'extra.woodel' ) && 'gone' === aj_state( $b, 'extra.woodel' ), "$label=" . aj_state( $k, 'extra.woodel' ) . ' base=' . aj_state( $b, 'extra.woodel' ), $need( array( 'extra.woodel' ), $k, $b ) );
		$lists       = static function ( $o ) {
			return false !== strpos( (string) ( $o['http']['get_comments_allowed']['body'] ?? '' ), 'allowed-' . $o['fixtures']['marker'] . '-' );
		};
		$rows['P12'] = $grade( $lists( $k ) && $lists( $b ), "$label " . ( $lists( $k ) ? 'lists' : 'does not list' ) . ' the allowed reviews, base ' . ( $lists( $b ) ? 'lists' : 'does not list (probe invalid)' ), $need( array( 'get_comments_allowed' ), $k, $b ) );
	} else {
		$rows['P11'] = 'N/A';
		$rows['P12'] = 'N/A';
	}
	$rows['P13'] = $grade(
		aj_unchanged( $k, 'extra.crosspost' ) && 0 === aj_replies( $k, 'extra.crosspost' ) && aj_state( $n, 'extra.crosspost' ) === aj_state( $b, 'extra.crosspost' ) && aj_replies( $n, 'extra.crosspost' ) === aj_replies( $b, 'extra.crosspost' ),
		"$label=" . aj_state( $k, 'extra.crosspost' ) . '/' . json_encode( aj_replies( $k, 'extra.crosspost' ) ) . ' on=' . aj_state( $n, 'extra.crosspost' ) . '/' . json_encode( aj_replies( $n, 'extra.crosspost' ) ) . ' base=' . aj_state( $b, 'extra.crosspost' ) . '/' . json_encode( aj_replies( $b, 'extra.crosspost' ) ),
		$need( array( 'extra.crosspost' ), $k, $n, $b )
	);
	if ( ! empty( $b['fixtures']['order'] ) ) {
		$same_on     = aj_state( $n, 'extra.woodel' ) === aj_state( $b, 'extra.woodel' );
		$rows['P9'][0] = $rows['P9'][0] && $same_on;
		$rows['P9'][1] .= $same_on ? '' : '; extra.woodel on=' . aj_state( $n, 'extra.woodel' ) . ' base=' . aj_state( $b, 'extra.woodel' );
	}

	$r1 = array();
	foreach ( array_merge( array( 'approve_reply', 'approve_reply_ed', 'reply', 'quickedit' ), array_slice( AJ_ACTIONS, 1 ) ) as $a ) {
		$h    = $k['http']["hidden.$a"] ?? array();
		$r1[] = "$a " . ( $h['status'] ?? '?' ) . ' ' . json_encode( mb_substr( trim( strip_tags( (string) ( $h['body'] ?? '' ) ) ), 0, 40 ) );
	}
	$r2 = array();
	foreach ( $groups as $g ) {
		$r2[] = "$g $label=" . json_encode( aj_replies( $k, "$g.reply" ) ) . ' base=' . json_encode( aj_replies( $b, "$g.reply" ) );
	}

	$lines[] = "== $cell (WordPress {$b['fixtures']['wp']})";
	foreach ( $rows as $id => $res ) {
		if ( 'N/A' === $res ) {
			$lines[] = sprintf( '%-4s N/A', $id );
			continue;
		}
		$fails  += $res[0] ? 0 : 1;
		$lines[] = sprintf( '%-4s %s  %s', $id, $res[0] ? 'PASS' : 'FAIL', $res[1] );
	}
	$lines[] = 'R1   REPORT  ' . implode( '; ', $r1 );
	$lines[] = 'R2   REPORT  replies stored: ' . implode( '; ', $r2 );
	$lines[] = '';
}

$lines[] = $fails ? "$fails graded row(s) failed." : 'All graded rows passed.';
file_put_contents( "$dir/results.txt", implode( "\n", $lines ) . "\n" );
echo implode( "\n", $lines ) . "\n";
exit( $fails ? 1 : 0 );
