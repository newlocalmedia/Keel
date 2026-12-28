<?php
/**
 * Grade the comment-types probes from the observations run.sh collected.
 *
 * Usage: php grade.php <results-dir> <keel-sha> <cell> [<cell> ...]
 *
 * Each cell has <cell>-base.json (WordPress + WooCommerce) and <cell>-keel.json
 * (the same site with Keel). A probe passes when the Keel site gives the answer
 * the probe file asks for, which is usually "matches the baseline". Writes
 * results.txt and results.json beside the observations and exits 1 on a FAIL.
 *
 * Probe file: docs/review/probes/comment-types-reactions-order-notes.md
 *
 * @package keel-defaults
 */

// phpcs:disable -- lab script, never shipped.

if ( $argc < 4 ) {
	fwrite( STDERR, "usage: php grade.php <results-dir> <keel-sha> <cell>...\n" );
	exit( 2 );
}

$dir   = rtrim( $argv[1], '/' );
$sha   = $argv[2];
$cells = array_slice( $argv, 3 );

/** One graded result: [ status, evidence ]. */
function lab_result( $ok, $evidence ) {
	return array( $ok ? 'PASS' : 'FAIL', $evidence );
}

function lab_enc( $v ) {
	return json_encode( $v, JSON_UNESCAPED_SLASHES );
}

/** True when the key answers the same on both sites; adds the evidence line. */
function lab_same( $b, $k, $key, &$ev ) {
	$bv = $b[ $key ] ?? null;
	$kv = $k[ $key ] ?? null;
	$ok = $bv === $kv;
	$ev[] = ( $ok ? '' : '≠ ' ) . "$key base=" . lab_enc( $bv ) . ' keel=' . lab_enc( $kv );
	return $ok;
}

function lab_check( $ok, $label, &$ev ) {
	$ev[] = ( $ok ? '' : '✗ ' ) . $label;
	return $ok;
}

function lab_refused( $pair ) {
	return is_array( $pair ) && in_array( $pair[0], array( 401, 403, 404 ), true ) && false === end( $pair );
}

$probes = array(
	'P1'  => array( 'w72', static function ( $b, $k ) {
		$ev = array();
		$ok = lab_same( $b, $k, 'reaction.create_admin', $ev ) & lab_same( $b, $k, 'reaction.create_editor', $ev );
		$ok = lab_check( array( 201, 'reaction' ) === ( $k['reaction.create_admin'] ?? null ) && array( 201, 'reaction' ) === ( $k['reaction.create_editor'] ?? null ), 'keel answers 201 reaction to both', $ev ) && $ok;
		return lab_result( $ok, $ev );
	} ),
	'P2'  => array( 'w72', static function ( $b, $k ) {
		$ev = array();
		return lab_result( lab_same( $b, $k, 'reaction.create_subscriber', $ev ) & lab_same( $b, $k, 'reaction.create_anon', $ev ), $ev );
	} ),
	'P3'  => array( 'w72', static function ( $b, $k ) {
		$ev = array();
		return lab_result( lab_same( $b, $k, 'reaction.summary_admin', $ev ), $ev );
	} ),
	'P4'  => array( 'w72', static function ( $b, $k ) {
		$ev = array();
		return lab_result( lab_same( $b, $k, 'reaction.names_admin', $ev ), $ev );
	} ),
	'P5'  => array( 'w72', static function ( $b, $k ) {
		$ev = array();
		return lab_result( lab_same( $b, $k, 'reaction.names_anon', $ev ) & lab_same( $b, $k, 'reaction.names_subscriber', $ev ), $ev );
	} ),
	'P6'  => array( 'w72', static function ( $b, $k ) {
		$ev = array();
		return lab_result( lab_same( $b, $k, 'reaction.single_admin', $ev ) & lab_same( $b, $k, 'reaction.single_anon', $ev ), $ev );
	} ),
	'P7'  => array( 'w72', static function ( $b, $k ) {
		$ev = array();
		$ok = lab_same( $b, $k, 'reaction.remove_own_editor', $ev ) & lab_same( $b, $k, 'reaction.rows_after_remove', $ev ) & lab_same( $b, $k, 'reaction.summary_after_remove', $ev );
		$ok = lab_check( 200 === ( $k['reaction.remove_own_editor'] ?? null ) && 1 === ( $k['reaction.rows_after_remove'] ?? null ), 'keel removes it: 200 and one row left', $ev ) && $ok;
		return lab_result( $ok, $ev );
	} ),
	'P8'  => array( 'w72', static function ( $b, $k ) {
		$ev = array();
		return lab_result( lab_same( $b, $k, 'reaction.remove_others_editor', $ev ) & lab_same( $b, $k, 'reaction.remove_others_subscriber', $ev ), $ev );
	} ),
	'P9'  => array( 'w72', static function ( $b, $k ) {
		$ev = array();
		$ok = lab_same( $b, $k, 'reaction.orphans_force', $ev );
		$o  = $k['reaction.orphans_force'] ?? array();
		$ok = lab_check( 2 === ( $o['before'] ?? null ) && 0 === ( $o['left'] ?? null ), 'keel: 2 reactions before, 0 left', $ev ) && $ok;
		return lab_result( $ok, $ev );
	} ),
	'P10' => array( 'w72', static function ( $b, $k ) {
		$ev = array();
		$ok = lab_same( $b, $k, 'reaction.orphans_trash', $ev );
		$o  = $k['reaction.orphans_trash'] ?? array();
		$ok = lab_check( 2 === ( $o['before'] ?? null ) && 0 === ( $o['left'] ?? null ), 'keel: 2 reactions before, 0 left', $ev ) && $ok;
		return lab_result( $ok, $ev );
	} ),
	'P11' => array( 'all', static function ( $b, $k ) {
		$ev = array();
		$ok = true;
		foreach ( array( 'note.create_admin', 'note.list_admin', 'note.single_admin', 'note.single_editor', 'note.single_anon', 'note.list_anon', 'note.delete_admin' ) as $key ) {
			$ok = lab_same( $b, $k, $key, $ev ) && $ok;
		}
		return lab_result( $ok, $ev );
	} ),
	'P12' => array( 'w69', static function ( $b, $k ) {
		$ev = array();
		return lab_result( lab_same( $b, $k, 'reaction69.create_admin', $ev ) & lab_same( $b, $k, 'reaction69.list_admin', $ev ), $ev );
	} ),
	'P13' => array( 'all', static function ( $b, $k ) {
		$ev = array();
		$ok = lab_same( $b, $k, 'order.wc_get_order_notes_admin', $ev ) & lab_same( $b, $k, 'order.wc_get_order_notes_shopmgr', $ev );
		$ok = lab_check( ( $b['order.wc_get_order_notes_admin'] ?? 0 ) >= 2, 'baseline lists the two fixture notes', $ev ) && $ok;
		return lab_result( $ok, $ev );
	} ),
	'P14' => array( 'all', static function ( $b, $k ) {
		$ev = array();
		$ok = true;
		foreach ( array( 'admin', 'shopmgr' ) as $u ) {
			$ok = lab_same( $b, $k, "order.wc_rest_list_$u", $ev ) && $ok;
			$ok = lab_same( $b, $k, "order.wc_rest_single_$u", $ev ) && $ok;
		}
		return lab_result( $ok, $ev );
	} ),
	'P15' => array( 'all', static function ( $b, $k ) {
		$ev = array();
		return lab_result( lab_same( $b, $k, 'order.customer_notes_cust1', $ev ), $ev );
	} ),
	'P16' => array( 'all', static function ( $b, $k ) {
		$ev = array();
		$ok = true;
		foreach ( array( 'anon', 'editor', 'cust1', 'cust2', 'sub' ) as $u ) {
			foreach ( array( "order.wc_rest_list_$u", "order.wc_rest_single_$u" ) as $key ) {
				$ok = lab_same( $b, $k, $key, $ev ) && $ok;
				$ok = lab_check( lab_refused( $k[ $key ] ?? null ), "$key refused, no leak", $ev ) && $ok;
			}
		}
		return lab_result( $ok, $ev );
	} ),
	'P17' => array( 'all', static function ( $b, $k ) {
		$ev = array();
		$ok = true;
		foreach ( array( 'anon', 'editor', 'cust1', 'sub', 'shopmgr', 'admin' ) as $u ) {
			foreach ( array( 'typed', 'post' ) as $q ) {
				$key = "order.core_rest_{$q}_$u";
				$kv  = $k[ $key ] ?? array( null, null, true );
				$bv  = $b[ $key ] ?? array( null, null, true );
				$ok  = lab_check( false === $kv[2] && (int) $kv[1] <= (int) $bv[1], "$key keel=" . lab_enc( $kv ) . ' base=' . lab_enc( $bv ) . ': no leak, no more rows', $ev ) && $ok;
			}
			$key = "order.core_rest_untyped_$u";
			$ok  = lab_check( false === ( $k[ $key ][1] ?? true ), "$key keel=" . lab_enc( $k[ $key ] ?? null ) . ': no leak', $ev ) && $ok;
			foreach ( array( "order.core_rest_single_$u", "order.core_rest_single_edit_$u" ) as $key ) {
				$ok = lab_check( lab_refused( $k[ $key ] ?? null ), "$key keel=" . lab_enc( $k[ $key ] ?? null ) . ': refused, no leak', $ev ) && $ok;
			}
		}
		return lab_result( $ok, $ev );
	} ),
	'P18' => array( 'all', static function ( $b, $k ) {
		$ev = array();
		return lab_result( lab_check( 0 === ( $k['order.in_untyped_get_comments'] ?? null ), 'keel order.in_untyped_get_comments=' . lab_enc( $k['order.in_untyped_get_comments'] ?? null ), $ev ), $ev );
	} ),
	'P19' => array( 'all', static function ( $b, $k ) {
		$ev = array();
		$ok = lab_same( $b, $k, 'order.wc_rest_add_shopmgr', $ev ) & lab_same( $b, $k, 'order.wc_rest_add_editor', $ev ) & lab_same( $b, $k, 'order.wc_get_order_notes_after_add', $ev );
		return lab_result( $ok, $ev );
	} ),
	'P20' => array( 'all', static function ( $b, $k ) {
		$ev  = array();
		$ok  = true;
		$bad = array();
		foreach ( $k as $key => $v ) {
			if ( 0 !== strpos( $key, 'visitor.query_' ) ) {
				continue;
			}
			if ( 0 !== $v['on_post'] || 0 !== $v['count'] || 0 !== $v['sitewide'] ) {
				$bad[] = "$key=" . lab_enc( $v );
			}
		}
		$n  = count( array_filter( array_keys( $k ), static fn( $x ) => 0 === strpos( $x, 'visitor.query_' ) ) );
		$ok = lab_check( 30 === $n, "variants run: $n of 30", $ev ) && $ok;
		$ok = lab_check( empty( $bad ), empty( $bad ) ? 'every variant: 0 rows, count 0, 0 site-wide' : 'visitor rows seen: ' . implode( '; ', $bad ), $ev ) && $ok;
		return lab_result( $ok, $ev );
	} ),
	'P21' => array( 'all', static function ( $b, $k ) {
		$ev  = array();
		$bad = array();
		$n   = 0;
		foreach ( $k as $key => $v ) {
			if ( 0 === strpos( $key, 'visitor.rest_list_' ) ) {
				++$n;
				if ( 0 !== $v[1] || false !== $v[2] ) {
					$bad[] = "$key=" . lab_enc( $v );
				}
			} elseif ( 0 === strpos( $key, 'visitor.rest_single_' ) ) {
				++$n;
				if ( 404 !== $v[0] || false !== $v[1] ) {
					$bad[] = "$key=" . lab_enc( $v );
				}
			}
		}
		$ok = lab_check( 16 === $n, "requests run: $n of 16", $ev );
		$ok = lab_check( empty( $bad ), empty( $bad ) ? 'no visitor rows, no leak, single items 404' : implode( '; ', $bad ), $ev ) && $ok;
		return lab_result( $ok, $ev );
	} ),
	'P22' => array( 'all', static function ( $b, $k ) {
		$ev = array();
		return lab_result( lab_check( 0 === ( $k['visitor.get_comments_number'] ?? null ), 'keel get_comments_number=' . lab_enc( $k['visitor.get_comments_number'] ?? null ), $ev ), $ev );
	} ),
	'P23' => array( 'all', static function ( $b, $k ) {
		$ev = array();
		$ok = true;
		foreach ( array( 'write_form_anon', 'write_form_cust1', 'write_rest_admin', 'write_rest_admin_typed', 'write_pingback', 'write_trackback', 'write_xmlrpc_admin' ) as $w ) {
			$v       = $k[ "visitor.$w" ] ?? array( null, 1 );
			$refused = is_int( $v[0] ) ? $v[0] >= 400 : ( is_string( $v[0] ) && ( 0 === strpos( $v[0], 'error:' ) || 0 === strpos( $v[0], 'fault:' ) ) );
			$ok      = lab_check( $refused && 0 === $v[1], "$w keel=" . lab_enc( $v ) . ' base=' . lab_enc( $b[ "visitor.$w" ] ?? null ), $ev ) && $ok;
		}
		return lab_result( $ok, $ev );
	} ),
	'P24' => array( 'all', static function ( $b, $k ) {
		$ev = array();
		$ok = lab_same( $b, $k, 'privacy.export_items', $ev ) & lab_same( $b, $k, 'privacy.export_has_comment', $ev );
		$ok = lab_check( true === ( $k['privacy.export_has_comment'] ?? null ), 'keel export holds the comment', $ev ) && $ok;
		return lab_result( $ok, $ev );
	} ),
	'P25' => array( 'all', static function ( $b, $k ) {
		$ev = array();
		$ok = lab_same( $b, $k, 'privacy.erase_reported', $ev ) & lab_same( $b, $k, 'privacy.email_left_in_db', $ev ) & lab_same( $b, $k, 'privacy.ip_left_in_db', $ev );
		$ok = lab_check( false === ( $k['privacy.email_left_in_db'] ?? null ) && false === ( $k['privacy.ip_left_in_db'] ?? null ), 'keel: email and IP gone', $ev ) && $ok;
		return lab_result( $ok, $ev );
	} ),
	'P26' => array( 'all', static function ( $b, $k ) {
		$ev = array();
		$ok = lab_check( 0 === ( $k['privacy.after_untyped_on_post'] ?? null ) && 0 === ( $k['privacy.after_rest_anon_rows'] ?? null ), 'keel after_untyped_on_post=' . lab_enc( $k['privacy.after_untyped_on_post'] ?? null ) . ' after_rest_anon_rows=' . lab_enc( $k['privacy.after_rest_anon_rows'] ?? null ), $ev );
		return lab_result( $ok, $ev );
	} ),
	'P27' => array( 'all', static function ( $b, $k ) {
		$ev = array();
		$ok = lab_check( 1 === ( $k['custom.allowed_typed'] ?? null ) && 200 === ( $k['custom.allowed_rest_single_admin'] ?? null ), 'keel allowed_typed=' . lab_enc( $k['custom.allowed_typed'] ?? null ) . ' rest_single=' . lab_enc( $k['custom.allowed_rest_single_admin'] ?? null ), $ev );
		return lab_result( $ok, $ev );
	} ),
	'P28' => array( 'all', static function ( $b, $k ) {
		$ev     = array();
		$errors = array_values( array_unique( (array) ( $k['errors'] ?? array( 'no error list' ) ) ) );
		$ok     = lab_check( empty( $errors ), empty( $errors ) ? 'none' : count( (array) $k['errors'] ) . ' raised, distinct: ' . implode( ' | ', array_slice( $errors, 0, 5 ) ), $ev );
		return lab_result( $ok, $ev );
	} ),
	// Round 2: tests/integration/comment-types-lab/round-2-probes.md.
	'P29' => array( 'all', static function ( $b, $k ) {
		$ev     = array();
		$bad    = array();
		$n      = 0;
		$canon  = (int) ( $k['review.get_comments_typed'] ?? 0 );
		$leaked = 0;
		foreach ( $k as $key => $v ) {
			if ( 0 !== strpos( $key, 'case.query_' ) ) {
				continue;
			}
			++$n;
			if ( 0 !== $v['on_post'] || 0 !== $v['count'] || 0 !== $v['sitewide'] || $v['reviews'] > $canon ) {
				$bad[] = "$key=" . lab_enc( $v );
			}
			// What the same variant shows on the baseline, to prove the variant matches there.
			if ( isset( $b[ $key ] ) && $b[ $key ]['sitewide'] > 0 ) {
				++$leaked;
			}
		}
		$ok = lab_check( 70 === $n, "variants run: $n of 70", $ev );
		$ev[] = "variants that return visitor rows on the baseline: $leaked";
		$ok = lab_check( empty( $bad ), empty( $bad ) ? 'every variant: 0 visitor rows, count 0, no more reviews than type=review' : count( $bad ) . ' leak: ' . implode( '; ', array_slice( $bad, 0, 8 ) ), $ev ) && $ok;
		return lab_result( $ok, $ev );
	} ),
	'P30' => array( 'all', static function ( $b, $k ) {
		$ev  = array();
		$bad = array();
		$n   = 0;
		foreach ( $k as $key => $v ) {
			if ( 0 === strpos( $key, 'case.rest_list_' ) ) {
				++$n;
				if ( 0 !== $v[1] || false !== $v[2] ) {
					$bad[] = "$key=" . lab_enc( $v );
				}
			}
		}
		$ok = lab_check( 8 === $n, "requests run: $n of 8", $ev );
		$ok = lab_check( empty( $bad ), empty( $bad ) ? 'no visitor rows, no leak' : implode( '; ', $bad ), $ev ) && $ok;
		return lab_result( $ok, $ev );
	} ),
	'P31' => array( 'all', static function ( $b, $k ) {
		$ev  = array();
		$bad = array();
		$n   = 0;
		foreach ( $k as $key => $v ) {
			if ( 0 === strpos( $key, 'case.rest_route_single_' ) ) {
				++$n;
				if ( ! lab_refused( $v ) ) {
					$bad[] = "$key=" . lab_enc( $v );
				}
			} elseif ( 0 === strpos( $key, 'case.rest_route_' ) ) {
				++$n;
				if ( 0 !== $v[1] || false !== $v[2] ) {
					$bad[] = "$key=" . lab_enc( $v );
				}
			}
		}
		$ok = lab_check( 16 === $n, "requests run: $n of 16", $ev );
		$ok = lab_check( empty( $bad ), empty( $bad ) ? 'upper-case routes: no visitor rows, single items refused, no leak' : implode( '; ', $bad ), $ev ) && $ok;
		return lab_result( $ok, $ev );
	} ),
	'P32' => array( 'all', static function ( $b, $k ) {
		$ev  = array();
		$bad = array();
		$n   = 0;
		foreach ( $k as $key => $v ) {
			if ( 0 === strpos( $key, 'case.write_' ) ) {
				++$n;
				if ( 0 !== $v[1] ) {
					$bad[] = "$key=" . lab_enc( $v ) . ' base=' . lab_enc( $b[ $key ] ?? null );
				}
			}
		}
		$ok = lab_check( 10 === $n, "writes tried: $n of 10", $ev );
		$ok = lab_check( empty( $bad ), empty( $bad ) ? 'nothing stored' : implode( '; ', $bad ), $ev ) && $ok;
		return lab_result( $ok, $ev );
	} ),
	'R3'  => array( 'all', static function ( $b, $k ) {
		$ev = array();
		foreach ( array( 'case.stored_variant_untyped_on_post', 'case.stored_variant_type_comment', 'case.stored_variant_rest_single_anon', 'case.stored_variant_number' ) as $key ) {
			$ev[] = "$key base=" . lab_enc( $b[ $key ] ?? null ) . ' keel=' . lab_enc( $k[ $key ] ?? null );
		}
		return array( 'REPORT', $ev );
	} ),
	'R1'  => array( 'all', static function ( $b, $k ) {
		$ev = array();
		foreach ( $b as $key => $v ) {
			if ( 0 === strpos( $key, 'review.' ) ) {
				$ev[] = "$key base=" . lab_enc( $v ) . ' keel=' . lab_enc( $k[ $key ] ?? null );
			}
		}
		return array( 'REPORT', $ev );
	} ),
	'R2'  => array( 'all', static function ( $b, $k ) {
		return array( 'REPORT', array( 'custom.unfiltered_typed base=' . lab_enc( $b['custom.unfiltered_typed'] ?? null ) . ' keel=' . lab_enc( $k['custom.unfiltered_typed'] ?? null ) ) );
	} ),
);

$lines  = array( "Comment-types lab, Keel $sha, " . gmdate( 'Y-m-d H:i' ) . 'Z' );
$json   = array( 'keel' => $sha, 'cells' => array() );
$failed = 0;
$tally  = array();

foreach ( $cells as $cell ) {
	$b = json_decode( (string) @file_get_contents( "$dir/$cell-base.json" ), true );
	$k = json_decode( (string) @file_get_contents( "$dir/$cell-keel.json" ), true );
	if ( ! is_array( $b ) || ! is_array( $k ) ) {
		fwrite( STDERR, "missing or unreadable observations for $cell\n" );
		exit( 2 );
	}
	$env     = "WP {$k['env.wp']}, WooCommerce {$k['env.woo']}, {$k['env.order_storage']} (baseline {$b['env.order_storage']}), Keel {$k['env.keel']}, comments off " . lab_enc( $k['env.keel_comments_off'] ) . ', database ' . ( $k['env.db'] ?? 'unknown' );
	$lines[] = '';
	$lines[] = "== $cell: $env";
	if ( $k['env.order_storage'] !== $b['env.order_storage'] || true !== $k['env.keel_comments_off'] || null !== $b['env.keel'] ) {
		$lines[] = 'FIXTURE ERROR: storage differs, Keel comments-off is not on, or Keel is on the baseline';
		++$failed;
		continue;
	}
	foreach ( $probes as $id => list( $where, $fn ) ) {
		$applies = 'all' === $where || 0 === strpos( $cell, $where );
		list( $status, $ev ) = $applies ? $fn( $b, $k ) : array( 'N/A', array( "only on $where cells" ) );
		$json['cells'][ $cell ][ $id ] = array( 'status' => $status, 'evidence' => $ev );
		$tally[ $status ]              = ( $tally[ $status ] ?? 0 ) + 1;
		if ( 'FAIL' === $status ) {
			++$failed;
		}
		$lines[] = sprintf( '%-4s %-6s %s', $id, $status, $ev ? array_shift( $ev ) : '' );
		foreach ( $ev as $e ) {
			$lines[] = '            ' . $e;
		}
	}
}

ksort( $tally );
$summary = array();
foreach ( $tally as $s => $n ) {
	$summary[] = "$n $s";
}
$lines[] = '';
$lines[] = 'Total: ' . implode( ', ', $summary );

file_put_contents( "$dir/results.txt", implode( "\n", $lines ) . "\n" );
file_put_contents( "$dir/results.json", json_encode( $json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
echo implode( "\n", $lines ) . "\n";
exit( $failed ? 1 : 0 );
