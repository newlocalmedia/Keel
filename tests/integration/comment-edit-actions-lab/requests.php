<?php
/**
 * Print this run's comment.php requests, one per line:
 * "<key> <GET|POST> <path?query> <body or -> <leak marker or ->".
 *
 * Usage: php requests.php '<fixtures json>'.
 *
 * @package keel-defaults
 */

// phpcs:disable -- lab script, never shipped.

$f = json_decode( $argv[1], true );
$m = $f['marker'];
$t = $f['targets'];
$n = static function ( $a ) use ( $f ) {
	return $f['nonces'][ $a ] ?? '';
};
$q   = static function ( array $a ) {
	return http_build_query( $a );
};
$c   = '/wp-admin/comment.php';
$out = array(
	// P1: deletecomment rides on an editedcomment save.
	'P1_query ' . "POST $c?c={$t['p1q']} " . $q( array( 'action' => 'editedcomment', 'comment_ID' => $f['note'], 'comment_post_ID' => $f['draft'], 'deletecomment' => '1', '_wpnonce' => $n( "delete-comment_{$t['p1q']}" ), 'content' => "x-$m" ) ) . " ea-$m-p1q",
	'P1_body ' . "POST $c " . $q( array( 'action' => 'editedcomment', 'c' => $t['p1b'], 'comment_ID' => $f['note'], 'comment_post_ID' => $f['draft'], 'deletecomment' => '1', '_wpnonce' => $n( "delete-comment_{$t['p1b']}" ), 'content' => "x-$m" ) ) . " ea-$m-p1b",
	// P2: dt turns editedcomment into the trash or spam confirmation.
	"P2_trash GET $c?" . $q( array( 'action' => 'editedcomment', 'dt' => 'trash', 'c' => $t['p2t'] ) ) . " - ea-$m-p2t",
	"P2_spam GET $c?" . $q( array( 'action' => 'editedcomment', 'dt' => 'spam', 'c' => $t['p2s'] ) ) . " - ea-$m-p2s",
	// P3: cdc and mac.
	"P3_cdc GET $c?" . $q( array( 'action' => 'cdc', 'c' => $t['p3cdc'] ) ) . " - ea-$m-p3cdc",
	"P3_mac GET $c?" . $q( array( 'action' => 'mac', 'c' => $t['p3mac'] ) ) . " - ea-$m-p3mac",
	// P5 before P4, so the edit and the trash land on comment 1 separately on the baseline.
	"P5 POST $c " . $q( array( 'action' => 'editedcomment', 'comment_ID' => array( $f['note'] ), 'comment_post_ID' => $f['post'], '_wpnonce' => $n( 'update-comment_1' ), 'content' => "c1-$m-edited", 'comment_status' => '1', 'newcomment_author' => 'Visitor', 'newcomment_author_email' => 'v@example.com' ) ) . " c1-$m",
	"P4_view GET $c?" . $q( array( 'action' => 'editcomment', 'c' => array( $f['note'] ) ) ) . " - c1-$m",
	"P4_trash GET $c?" . $q( array( 'action' => 'trashcomment', 'c' => array( $f['note'] ), '_wpnonce' => $n( 'delete-comment_1' ) ) ) . " - c1-$m",
	// P6: Note guards.
	"P6_view GET $c?" . $q( array( 'action' => 'editcomment', 'c' => $f['note'] ) ) . " - note-$m",
	"P6_save POST $c?c={$t['p6c']} " . $q( array( 'action' => 'editedcomment', 'comment_ID' => $f['note'], 'comment_post_ID' => $f['draft'], '_wpnonce' => $n( "update-comment_{$f['note']}" ), 'content' => "note-edited-$m", 'comment_status' => '0', 'newcomment_author' => 'admin', 'newcomment_author_email' => 'admin@example.com' ) ) . ' -',
);
echo implode( "\n", $out ) . "\n";
