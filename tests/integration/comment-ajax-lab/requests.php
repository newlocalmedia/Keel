<?php
/**
 * Print the admin-ajax requests for one run, one per line: "<key> <role> <body>".
 *
 * Usage: php requests.php '<fixtures json>'. Every target gets the request
 * for its action; nonces come from the signed-in role that sends it.
 *
 * @package keel-defaults
 */

// phpcs:disable -- lab script, never shipped.

$f = json_decode( $argv[1], true );
$m = $f['marker'];
$q = static function ( $role, array $body ) use ( $f ) {
	return http_build_query( $body );
};
$n = static function ( $role, $action ) use ( $f ) {
	return $f[ $role ]['nonces'][ $action ] ?? '';
};
$out = array();
foreach ( $f['targets'] as $g => $set ) {
	foreach ( $set as $a => $t ) {
		$id   = $t['id'];
		$role = 'approve_reply_ed' === $a ? 'editor' : 'admin';
		switch ( $a ) {
			case 'quickedit':
				$body = array( 'action' => 'edit-comment', 'comment_ID' => $id, 'comment_post_ID' => $t['post'], 'content' => "$g-$m-edited", '_ajax_nonce-replyto-comment' => $n( $role, 'replyto-comment' ) );
				break;
			case 'dim_approve':
			case 'dim_unapprove':
				$body = array( 'action' => 'dim-comment', 'id' => $id, 'new' => 'dim_approve' === $a ? 'approved' : 'unapproved', '_ajax_nonce' => $n( $role, "approve-comment_$id" ) );
				break;
			case 'trash':
			case 'spam':
			case 'untrash':
			case 'unspam':
			case 'delete':
				$body = array( 'action' => 'delete-comment', 'id' => $id, $a => '1', '_ajax_nonce' => $n( $role, "delete-comment_$id" ) );
				break;
			case 'approve_reply':
			case 'approve_reply_ed':
			case 'reply':
				$body = array( 'action' => 'replyto-comment', 'comment_ID' => $id, 'comment_post_ID' => $t['post'], 'content' => "answer-$g-$m-$a", '_ajax_nonce-replyto-comment' => $n( $role, 'replyto-comment' ) );
				if ( 'reply' !== $a ) {
					$body['approve_parent'] = '1';
				}
				break;
		}
		$out[] = "$g.$a $role " . http_build_query( $body );
	}
}
$out[] = 'get_comments admin ' . http_build_query( array( 'action' => 'get-comments', 'p' => $f['post'], '_ajax_nonce' => $n( 'admin', 'get-comments' ) ) );
if ( $f['order'] ) {
	$out[] = 'woo_add admin ' . http_build_query( array( 'action' => 'woocommerce_add_order_note', 'post_id' => $f['order'], 'note' => "added-$m", 'note_type' => '', 'security' => $n( 'admin', 'add-order-note' ) ) );
	$out[] = 'woo_delete admin ' . http_build_query( array( 'action' => 'woocommerce_delete_order_note', 'note_id' => $f['woo_note'], 'security' => $n( 'admin', 'delete-order-note' ) ) );
}
// comment-ajax-moderation-review.md
$x     = $f['extra'];
$out[] = 'extra.crosspost admin ' . http_build_query( array( 'action' => 'replyto-comment', 'comment_ID' => $x['crosspost']['id'], 'comment_post_ID' => $x['crosspost']['reply_post'], 'approve_parent' => '1', 'content' => "answer-extra-$m-crosspost", '_ajax_nonce-replyto-comment' => $n( 'admin', 'replyto-comment' ) ) );
if ( $f['order'] ) {
	$out[] = 'extra.woodel admin ' . http_build_query( array( 'action' => 'woocommerce_delete_order_note', 'note_id' => $x['woodel']['id'], 'security' => $n( 'admin', 'delete-order-note' ) ) );
	$out[] = 'get_comments_allowed admin ' . http_build_query( array( 'action' => 'get-comments', 'p' => $f['product'], '_ajax_nonce' => $n( 'admin', 'get-comments' ) ) );
}
echo implode( "\n", $out ) . "\n";
