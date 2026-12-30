<?php
/**
 * Create this run's fixtures for the comment-edit-actions probes, as JSON.
 *
 * Run with `wp eval-file fixtures.php <marker>`. Makes one hidden comment per
 * probe request (content "ea-<marker>-<key>"), a pending one for `mac`, a Note
 * on a draft, and resets comment 1 to an approved hidden comment with content
 * "c1-<marker>". Then signs in `admin` and prints its cookie and nonces.
 *
 * @package keel-defaults
 */

// phpcs:disable -- lab script, never shipped.

global $wpdb;
$marker = $args[0] ?? ( 'M' . substr( md5( uniqid( '', true ) ), 0, 8 ) );
$admin  = get_user_by( 'login', 'admin' );
wp_set_current_user( $admin->ID );

$post  = wp_insert_post( array( 'post_title' => "Post $marker", 'post_status' => 'publish', 'post_content' => 'x', 'comment_status' => 'open' ) );
$draft = wp_insert_post( array( 'post_title' => "Draft $marker", 'post_status' => 'draft', 'post_content' => 'x' ) );

$put = static function ( $content, $approved, $type = 'comment', $on = null ) use ( $wpdb, $post ) {
	$wpdb->insert( $wpdb->comments, array( 'comment_post_ID' => $on ?? $post, 'comment_content' => $content, 'comment_author' => 'Visitor', 'comment_author_email' => 'v@example.com', 'comment_approved' => $approved, 'comment_type' => $type, 'comment_date' => current_time( 'mysql' ), 'comment_date_gmt' => current_time( 'mysql', 1 ) ) );
	return (int) $wpdb->insert_id;
};

$t = array();
foreach ( array( 'p1q' => '1', 'p1b' => '1', 'p2t' => '1', 'p2s' => '1', 'p3cdc' => '1', 'p3mac' => '0', 'p6c' => '1' ) as $k => $st ) {
	$t[ $k ] = $put( "ea-$marker-$k", $st );
}
$note = $put( "note-$marker", '0', 'note', $draft );
$wpdb->update( $wpdb->comments, array( 'user_id' => $admin->ID, 'comment_author' => 'admin', 'comment_author_email' => 'admin@example.com' ), array( 'comment_ID' => $note ) );

// Comment 1: where absint() of an array lands.
$wpdb->delete( $wpdb->commentmeta, array( 'comment_id' => 1 ) );
$wpdb->replace( $wpdb->comments, array( 'comment_ID' => 1, 'comment_post_ID' => $post, 'comment_content' => "c1-$marker", 'comment_author' => 'Visitor', 'comment_author_email' => 'v@example.com', 'comment_approved' => '1', 'comment_type' => 'comment', 'comment_parent' => 0, 'user_id' => 0, 'comment_date' => current_time( 'mysql' ), 'comment_date_gmt' => current_time( 'mysql', 1 ) ) );
clean_comment_cache( array_merge( array( 1, $note ), array_values( $t ) ) );

$exp   = time() + 3600;
$token = WP_Session_Tokens::get_instance( $admin->ID )->create( $exp );
$li    = wp_generate_auth_cookie( $admin->ID, $exp, 'logged_in', $token );
$au    = wp_generate_auth_cookie( $admin->ID, $exp, 'auth', $token );
$_COOKIE[ LOGGED_IN_COOKIE ] = $li;
$nonces = array();
foreach ( array_merge( array( 1, $note ), array_values( $t ) ) as $id ) {
	foreach ( array( 'delete-comment_', 'approve-comment_', 'update-comment_' ) as $a ) {
		$nonces[ $a . $id ] = wp_create_nonce( $a . $id );
	}
}

echo wp_json_encode(
	array(
		'marker'  => $marker,
		'wp'      => get_bloginfo( 'version' ),
		'post'    => $post,
		'draft'   => $draft,
		'note'    => $note,
		'targets' => $t,
		'cookie'  => LOGGED_IN_COOKIE . '=' . $li . '; ' . AUTH_COOKIE . '=' . $au,
		'nonces'  => $nonces,
	)
) . "\n";
