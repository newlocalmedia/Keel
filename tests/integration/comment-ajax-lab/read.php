<?php
/**
 * Print, as JSON, each target's stored state, read with plain SQL.
 *
 * Usage: wp eval-file read.php '<fixtures json>'. A gone row reads as null.
 * Also counts replies and WooCommerce-added order notes by marker text.
 *
 * @package keel-defaults
 */

// phpcs:disable -- lab script, never shipped.

global $wpdb;
$f   = json_decode( $args[0], true );
$m   = $f['marker'];
$out = array( 'rows' => array(), 'replies' => array() );
foreach ( array_merge( $f['targets'], array( 'extra' => $f['extra'] ?? array() ) ) as $g => $set ) {
	foreach ( $set as $a => $t ) {
		$out['rows']["$g.$a"]    = $wpdb->get_row( $wpdb->prepare( "SELECT comment_approved, comment_content FROM {$wpdb->comments} WHERE comment_ID = %d", $t['id'] ), ARRAY_A );
		$out['replies']["$g.$a"] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_content = %s", "answer-$g-$m-$a" ) );
	}
}
$out['woo_added']   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_content = %s", "added-$m" ) );
$out['woo_deleted'] = $f['woo_note'] ? null === $wpdb->get_var( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_ID = %d", $f['woo_note'] ) ) : null;
echo wp_json_encode( $out ) . "\n";
