<?php
/**
 * Create this run's fixtures and print what run.sh needs, as JSON.
 *
 * Run with `wp eval-file fixtures.php <marker>`. Every fixture text carries the
 * marker. Makes:
 * - a published post with the main hidden comment, one hidden comment per
 *   single and bulk action, one already in the trash and one in spam, and three
 *   comments stored with odd types (`Comment`, ` comment `, `cömment`);
 * - a draft post with one Note (by `admin`);
 * - with WooCommerce, a product with one approved review;
 * - the Recent Comments widget `recent-comments-2` placed in `lab-sidebar`
 *   (registered by the lab mu-plugin run.sh installs).
 * Then signs in `admin` and `editor` with real session tokens and prints their
 * cookies and the nonces the screens ask for, made under those tokens.
 *
 * @package keel-defaults
 */

// phpcs:disable -- lab script, never shipped.

global $wpdb;
$marker = $args[0] ?? ( 'M' . substr( md5( uniqid( '', true ) ), 0, 8 ) );
$admin  = get_user_by( 'login', 'admin' );
$editor = get_user_by( 'login', 'editor' );

wp_set_current_user( $admin->ID );
$post  = wp_insert_post( array( 'post_title' => "Post $marker", 'post_status' => 'publish', 'post_content' => 'x', 'comment_status' => 'open' ) );
$draft = wp_insert_post( array( 'post_title' => "Draft $marker", 'post_status' => 'draft', 'post_content' => 'x' ) );

$hidden = static function ( $tag, $approved = 1 ) use ( $post, $marker ) {
	return (int) wp_insert_comment( array( 'comment_post_ID' => $post, 'comment_content' => "comment-$marker-$tag", 'comment_author' => 'Visitor', 'comment_author_email' => 'v@example.com', 'comment_approved' => $approved, 'comment_type' => 'comment' ) );
};

$comment = $hidden( 'main' );
$note    = (int) wp_insert_comment( array( 'comment_post_ID' => $draft, 'comment_content' => "note-$marker", 'comment_type' => 'note', 'user_id' => $admin->ID, 'comment_author' => 'admin', 'comment_approved' => 0 ) );
// P15 and P16 get their own targets, so P3 and P5 keep theirs.
$p15     = $hidden( 'p15' );
$note2   = (int) wp_insert_comment( array( 'comment_post_ID' => $draft, 'comment_content' => "note2-$marker", 'comment_type' => 'note', 'user_id' => $admin->ID, 'comment_author' => 'admin', 'comment_approved' => 0 ) );

// One target per action, so each is graded on its own.
$single = array(
	'unapprove' => $hidden( 'p4u' ),
	'spam'      => $hidden( 'p4s' ),
	'trash'     => $hidden( 'p4t' ),
);
$bulk = array();
foreach ( array( 'typed', 'untyped' ) as $variant ) {
	foreach ( array( 'unapprove', 'approve', 'spam', 'trash', 'delete' ) as $a ) {
		$bulk[ $variant ][ $a ] = $hidden( "p12$variant$a", 'approve' === $a ? 0 : 1 );
	}
}
$in_trash = $hidden( 'p13trash', 'trash' );
$in_spam  = $hidden( 'p13spam', 'spam' );
// Comments dated in the past, so Empty Trash/Spam's "older than the page" test selects them.
$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->comments} SET comment_date_gmt = %s, comment_date = %s WHERE comment_ID IN (%d, %d)", gmdate( 'Y-m-d H:i:s', time() - 3600 ), gmdate( 'Y-m-d H:i:s', time() - 3600 ), $in_trash, $in_spam ) );

$odd = array();
foreach ( array( 'upper' => 'Comment', 'padded' => ' comment ', 'accent' => 'cömment' ) as $tag => $type ) {
	$id = $hidden( "odd$tag" );
	$wpdb->update( $wpdb->comments, array( 'comment_type' => $type ), array( 'comment_ID' => $id ) );
	$odd[ $tag ] = $id;
}
clean_comment_cache( array_values( $odd ) );

$product = 0;
$review  = 0;
if ( function_exists( 'wc_get_product' ) ) {
	$product = wp_insert_post( array( 'post_title' => "Product $marker", 'post_status' => 'publish', 'post_type' => 'product', 'comment_status' => 'open' ) );
	$review  = (int) wp_insert_comment( array( 'comment_post_ID' => $product, 'comment_content' => "review-$marker", 'comment_author' => 'Buyer', 'comment_author_email' => 'b@example.com', 'comment_approved' => 1, 'comment_type' => 'review' ) );
	update_comment_meta( $review, 'rating', 5 );
}

// Widget placement for P17.
update_option( 'widget_recent-comments', array( 2 => array( 'title' => 'Recent Comments', 'number' => 5 ), '_multiwidget' => 1 ) );
$sw                  = get_option( 'sidebars_widgets', array() );
$sw                  = is_array( $sw ) ? $sw : array();
$sw['lab-sidebar']   = array( 'recent-comments-2' );
$sw['wp_inactive_widgets'] = array_values( array_diff( (array) ( $sw['wp_inactive_widgets'] ?? array() ), array( 'recent-comments-2' ) ) );
$sw['array_version'] = 3;
update_option( 'sidebars_widgets', $sw );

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

$actions = array( 'replyto-comment', 'bulk-comments', 'wp_rest', "update-comment_$comment", "update-comment_$note", "update-comment_$review", "update-comment_$p15", "update-comment_$note2" );
foreach ( $single as $a => $id ) {
	$actions[] = ( 'unapprove' === $a ? 'approve-comment_' : 'delete-comment_' ) . $id;
}

echo wp_json_encode(
	array(
		'marker'   => $marker,
		'wp'       => get_bloginfo( 'version' ),
		'post'     => $post,
		'draft'    => $draft,
		'comment'  => $comment,
		'note'     => $note,
		'p15'      => $p15,
		'note2'    => $note2,
		'single'   => $single,
		'bulk'     => $bulk,
		'in_trash' => $in_trash,
		'in_spam'  => $in_spam,
		'odd'      => $odd,
		'product'  => (int) $product,
		'review'   => $review,
		'later'    => gmdate( 'Y-m-d H:i:s', time() + 600 ),
		'admin'    => lab_login( $admin, $actions ),
		'editor'   => lab_login( $editor, $actions ),
	)
) . "\n";
