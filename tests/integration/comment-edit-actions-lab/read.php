<?php
/**
 * Print each target's stored state as JSON, read with plain SQL (null = gone).
 *
 * Usage: wp eval-file read.php '<fixtures json>'.
 *
 * @package keel-defaults
 */

// phpcs:disable -- lab script, never shipped.

global $wpdb;
$f   = json_decode( $args[0], true );
$ids = array_merge( $f['targets'], array( 'note' => $f['note'], 'c1' => 1 ) );
$out = array();
foreach ( $ids as $k => $id ) {
	$out[ $k ] = $wpdb->get_row( $wpdb->prepare( "SELECT comment_approved, comment_content FROM {$wpdb->comments} WHERE comment_ID = %d", $id ), ARRAY_A );
}
echo wp_json_encode( $out ) . "\n";
