<?php
/**
 * Create this run's fixtures for the comment-ajax probes and print them as JSON.
 *
 * Run with `wp eval-file fixtures.php <marker>`. For each type group (hidden
 * `comment`, `note`, `reaction`, `order_note` with WooCommerce, and `review` as
 * the allowed type) makes one target per action, in the state that action
 * needs, each with content "<group>-<marker>-<action>". Then signs in `admin`
 * and `editor` and prints their cookies and every nonce the requests need.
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
$woo   = function_exists( 'wc_create_order' );
$order = 0;
$prod  = 0;
if ( $woo ) {
	$o = wc_create_order();
	$o->save();
	$order = $o->get_id();
	$prod  = wp_insert_post( array( 'post_title' => "Product $marker", 'post_status' => 'publish', 'post_type' => 'product', 'comment_status' => 'open' ) );
}
$parent_note = (int) wp_insert_comment( array( 'comment_post_ID' => $draft, 'comment_content' => "parentnote-$marker", 'comment_type' => 'note', 'user_id' => $admin->ID, 'comment_author' => 'admin', 'comment_approved' => 1 ) );

$groups = array(
	'hidden'     => array( 'type' => 'comment', 'post' => $post ),
	'note'       => array( 'type' => 'note', 'post' => $draft ),
	'reaction'   => array( 'type' => 'reaction', 'post' => $draft, 'parent' => $parent_note ),
);
if ( $woo ) {
	$groups['order_note'] = array( 'type' => 'order_note', 'post' => $order );
	$groups['allowed']    = array( 'type' => 'review', 'post' => $prod );
}
// action => starting status.
$actions = array(
	'quickedit'     => '1',
	'dim_approve'   => '0',
	'dim_unapprove' => '1',
	'trash'         => '1',
	'spam'          => '1',
	'untrash'       => 'trash',
	'unspam'        => 'spam',
	'delete'        => 'trash',
	'approve_reply' => '0',
	'approve_reply_ed' => '0',
	'reply'         => '1',
);

$targets = array();
$extra   = array();
foreach ( $groups as $g => $def ) {
	foreach ( $actions as $a => $status ) {
		// Straight to the table, so no plugin filter changes the fixture.
		$wpdb->insert(
			$wpdb->comments,
			array(
				'comment_post_ID'      => $def['post'],
				'comment_content'      => "$g-$marker-$a",
				'comment_author'       => 'hidden' === $g ? 'Visitor' : 'admin',
				'comment_author_email' => 'hidden' === $g ? 'v@example.com' : 'admin@example.com',
				'user_id'              => 'hidden' === $g ? 0 : $admin->ID,
				'comment_approved'     => $status,
				'comment_type'         => $def['type'],
				'comment_parent'       => $def['parent'] ?? 0,
				'comment_date'         => current_time( 'mysql' ),
				'comment_date_gmt'     => current_time( 'mysql', 1 ),
			)
		);
		$id = (int) $wpdb->insert_id;
		if ( in_array( $status, array( 'trash', 'spam' ), true ) ) {
			$wpdb->insert( $wpdb->commentmeta, array( 'comment_id' => $id, 'meta_key' => '_wp_trash_meta_status', 'meta_value' => '1' ) );
			$wpdb->insert( $wpdb->commentmeta, array( 'comment_id' => $id, 'meta_key' => '_wp_trash_meta_time', 'meta_value' => (string) time() ) );
		}
		$targets[ $g ][ $a ] = array( 'id' => $id, 'post' => (int) $def['post'] );
	}
}
// Extra targets (comment-ajax-moderation-review.md): P11 and P13.
$post2 = wp_insert_post( array( 'post_title' => "Post2 $marker", 'post_status' => 'publish', 'post_content' => 'x', 'comment_status' => 'open' ) );
foreach ( array( 'woodel' => '1', 'crosspost' => '0' ) as $a => $status ) {
	$wpdb->insert( $wpdb->comments, array( 'comment_post_ID' => $post, 'comment_content' => "extra-$marker-$a", 'comment_author' => 'Visitor', 'comment_author_email' => 'v@example.com', 'comment_approved' => $status, 'comment_type' => 'comment', 'comment_date' => current_time( 'mysql' ), 'comment_date_gmt' => current_time( 'mysql', 1 ) ) );
	$extra[ $a ] = array( 'id' => (int) $wpdb->insert_id, 'post' => (int) $post, 'reply_post' => (int) $post2 );
}
// One order note for WooCommerce's own delete.
$woo_note = $woo ? (int) wc_get_order( $order )->add_order_note( "woonote-$marker" ) : 0;
wp_update_comment_count_now( $post );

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

$nonce_actions = array( 'replyto-comment', 'get-comments', 'add-order-note', 'delete-order-note' );
foreach ( array_merge( $targets, array( 'extra' => $extra ) ) as $g => $set ) {
	foreach ( $set as $t ) {
		$nonce_actions[] = 'approve-comment_' . $t['id'];
		$nonce_actions[] = 'delete-comment_' . $t['id'];
	}
}

echo wp_json_encode(
	array(
		'marker'   => $marker,
		'wp'       => get_bloginfo( 'version' ),
		'post'     => $post,
		'order'    => $order,
		'woo_note' => $woo_note,
		'extra'    => $extra,
		'product'  => (int) $prod,
		'targets'  => $targets,
		'admin'    => lab_login( $admin, $nonce_actions ),
		'editor'   => lab_login( $editor, $nonce_actions ),
	)
) . "\n";
