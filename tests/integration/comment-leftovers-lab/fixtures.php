<?php
/**
 * Create this run's fixtures and print what run.sh needs, as JSON.
 *
 * Run with `wp eval-file fixtures.php <marker>`. Makes a published post with one
 * approved comment, a draft post with one Note, and (with WooCommerce) a product
 * with one approved review, all carrying the marker. Then signs in `admin` and
 * `editor` with real session tokens and prints their cookies and the nonces the
 * admin screens ask for, made under those tokens.
 *
 * @package keel-defaults
 */

// phpcs:disable -- lab script, never shipped.

$marker = $args[0] ?? ( 'M' . substr( md5( uniqid( '', true ) ), 0, 8 ) );
$admin  = get_user_by( 'login', 'admin' );
$editor = get_user_by( 'login', 'editor' );

wp_set_current_user( $admin->ID );
$post = wp_insert_post( array( 'post_title' => "Post $marker", 'post_status' => 'publish', 'post_content' => 'x', 'comment_status' => 'open' ) );
$draft = wp_insert_post( array( 'post_title' => "Draft $marker", 'post_status' => 'draft', 'post_content' => 'x' ) );

$comment = wp_insert_comment( array( 'comment_post_ID' => $post, 'comment_content' => "comment-$marker", 'comment_author' => 'Visitor', 'comment_author_email' => 'v@example.com', 'comment_approved' => 1, 'comment_type' => 'comment' ) );
$note    = wp_insert_comment( array( 'comment_post_ID' => $draft, 'comment_content' => "note-$marker", 'comment_type' => 'note', 'user_id' => $admin->ID, 'comment_author' => 'admin', 'comment_approved' => 0 ) );

$product = 0;
$review  = 0;
if ( function_exists( 'wc_get_product' ) ) {
	$product = wp_insert_post( array( 'post_title' => "Product $marker", 'post_status' => 'publish', 'post_type' => 'product', 'comment_status' => 'open' ) );
	$review  = wp_insert_comment( array( 'comment_post_ID' => $product, 'comment_content' => "review-$marker", 'comment_author' => 'Buyer', 'comment_author_email' => 'b@example.com', 'comment_approved' => 1, 'comment_type' => 'review' ) );
	update_comment_meta( $review, 'rating', 5 );
}

function lab_login( $user, $nonce_actions ) {
	$exp   = time() + 3600;
	$token = WP_Session_Tokens::get_instance( $user->ID )->create( $exp );
	$li    = wp_generate_auth_cookie( $user->ID, $exp, 'logged_in', $token );
	$au    = wp_generate_auth_cookie( $user->ID, $exp, 'auth', $token );
	wp_set_current_user( $user->ID );
	$_COOKIE[ LOGGED_IN_COOKIE ] = $li;
	$nonces = array();
	foreach ( $nonce_actions as $a ) {
		$nonces[ $a ] = wp_create_nonce( $a );
	}
	return array( 'cookie' => LOGGED_IN_COOKIE . '=' . $li . '; ' . AUTH_COOKIE . '=' . $au, 'nonces' => $nonces );
}

$actions = array( 'replyto-comment', "update-comment_$comment", "update-comment_$note", "update-comment_$review", "approve-comment_$comment", "delete-comment_$comment" );

echo wp_json_encode(
	array(
		'marker'  => $marker,
		'wp'      => get_bloginfo( 'version' ),
		'post'    => $post,
		'draft'   => $draft,
		'comment' => (int) $comment,
		'note'    => (int) $note,
		'product' => (int) $product,
		'review'  => (int) $review,
		'admin'   => lab_login( $admin, $actions ),
		'editor'  => lab_login( $editor, $actions ),
	)
) . "\n";
