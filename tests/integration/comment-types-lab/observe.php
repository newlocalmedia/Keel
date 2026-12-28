<?php
/**
 * Observe how one site answers every surface the comment-types probes ask about.
 *
 * Run with `wp eval-file observe.php` on a baseline site (WordPress + WooCommerce)
 * and on a Keel site built the same way. It prints one JSON object of
 * observations; grade.php compares the two. Nothing here decides PASS or FAIL.
 *
 * Probe file: docs/review/probes/comment-types-reactions-order-notes.md
 *
 * Every fixture is created fresh with a run marker, so a second run on the same
 * site does not see the first run's rows.
 *
 * @package keel-defaults
 */

// phpcs:disable -- lab script, never shipped.

global $wpdb;

$GLOBALS['lab_obs']    = array();
$GLOBALS['lab_errors'] = array();
$lab_run               = 'L' . substr( md5( uniqid( '', true ) ), 0, 8 );

set_error_handler(
	static function ( $no, $str, $file, $line ) {
		if ( in_array( $no, array( E_DEPRECATED, E_USER_DEPRECATED ), true ) ) {
			return false;
		}
		$GLOBALS['lab_errors'][] = "php:$no $str @ " . basename( dirname( $file ) ) . '/' . basename( $file ) . ":$line";
		return false;
	}
);

// Flood and duplicate checks would make the write probes depend on run order.
add_filter( 'wp_is_comment_flood', '__return_false', PHP_INT_MAX );
add_filter( 'duplicate_comment_id', '__return_false', PHP_INT_MAX );

function lab_set( $key, $value ) {
	$GLOBALS['lab_obs'][ $key ] = $value;
}

function lab_user( $login ) {
	if ( '' === $login ) {
		wp_set_current_user( 0 );
		return 0;
	}
	$u = get_user_by( 'login', $login );
	wp_set_current_user( $u ? $u->ID : 0 );
	return $u ? $u->ID : 0;
}

/**
 * Dispatch a REST request in-process and never let a PHP Error stop the run.
 *
 * @return array{status:int|string, data:mixed, body:string}
 */
function lab_rest( $method, $route, $params = array() ) {
	$request = new WP_REST_Request( $method, $route );
	foreach ( $params as $k => $v ) {
		$request->set_param( $k, $v );
	}
	try {
		$response = rest_do_request( $request );
		$server   = rest_get_server();
		$data     = $server->response_to_data( $response, false );
		return array(
			'status' => $response->get_status(),
			'data'   => $data,
			'body'   => (string) wp_json_encode( $data ),
		);
	} catch ( \Throwable $e ) {
		$GLOBALS['lab_errors'][] = 'throwable ' . get_class( $e ) . ': ' . $e->getMessage() . " ($method $route)";
		return array(
			'status' => 'fatal',
			'data'   => null,
			'body'   => '',
		);
	}
}

function lab_rows( $r ) {
	return ( is_array( $r['data'] ) && array_is_list( $r['data'] ) ) ? count( $r['data'] ) : null;
}

function lab_ids( $r ) {
	if ( ! is_array( $r['data'] ) || ! array_is_list( $r['data'] ) ) {
		return array();
	}
	$ids = array();
	foreach ( $r['data'] as $row ) {
		if ( isset( $row['id'] ) ) {
			$ids[] = (int) $row['id'];
		}
	}
	return $ids;
}

function lab_leaks( $r, $markers ) {
	foreach ( $markers as $m ) {
		if ( '' !== $m && false !== strpos( $r['body'], $m ) ) {
			return true;
		}
	}
	return false;
}

function lab_db_count( $where ) {
	global $wpdb;
	return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE $where" ); // phpcs:ignore
}

function lab_guard( callable $fn, $label ) {
	try {
		return $fn();
	} catch ( \Throwable $e ) {
		$GLOBALS['lab_errors'][] = 'throwable ' . get_class( $e ) . ': ' . $e->getMessage() . " ($label)";
		return 'fatal';
	}
}

$wp72 = version_compare( get_bloginfo( 'version' ), '7.2-alpha', '>=' );

lab_set( 'env.wp', get_bloginfo( 'version' ) );
lab_set( 'env.woo', defined( 'WC_VERSION' ) ? WC_VERSION : null );
lab_set( 'env.keel', defined( 'KEEL_DEFAULTS_VERSION' ) ? KEEL_DEFAULTS_VERSION : ( function_exists( 'keel_defaults_enabled' ) ? 'loaded' : null ) );
lab_set( 'env.keel_comments_off', function_exists( 'keel_defaults_enabled' ) ? keel_defaults_enabled( 'disable_comments' ) : null );
lab_set(
	'env.order_storage',
	class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'hpos' : 'posts'
);

/* ------------------------------------------------------------------ *
 * Fixtures
 * ------------------------------------------------------------------ */

$admin_id  = lab_user( 'admin' );
$editor_id = (int) get_user_by( 'login', 'editor' )->ID;
$cust1_id  = (int) get_user_by( 'login', 'cust1' )->ID;

// A draft for Notes (Notes live on posts being edited).
$draft_id = wp_insert_post(
	array(
		'post_title'   => "Draft $lab_run",
		'post_status'  => 'draft',
		'post_content' => '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->',
		'post_author'  => $admin_id,
	)
);

// A published post with one of each visitor comment type, stored directly so
// the fixture does not depend on the write paths under test.
$pub_id   = wp_insert_post(
	array(
		'post_title'     => "Published $lab_run",
		'post_status'    => 'publish',
		'post_content'   => 'y',
		'post_author'    => $admin_id,
		'comment_status' => 'open',
		'ping_status'    => 'open',
	)
);
$visitor  = array();
$vmarkers = array();
foreach ( array( 'comment', 'pingback', 'trackback' ) as $vt ) {
	$marker               = "$lab_run-VISITOR-$vt";
	$vmarkers[]           = $marker;
	$visitor[ $vt ]       = (int) wp_insert_comment(
		array(
			'comment_post_ID'      => $pub_id,
			'comment_type'         => $vt,
			'comment_content'      => $marker,
			'comment_approved'     => 1,
			'comment_author'       => "Visitor $vt",
			'comment_author_email' => "$vt@example.com",
			'comment_author_url'   => 'comment' === $vt ? '' : 'https://example.org/',
		)
	);
}
$visitor_ids = array_values( $visitor );

/* ------------------------------------------------------------------ *
 * Notes (both versions) and reactions (7.2)
 * ------------------------------------------------------------------ */

function lab_make_note( $post_id, $text ) {
	$r = lab_rest(
		'POST',
		'/wp/v2/comments',
		array(
			'post'    => $post_id,
			'type'    => 'note',
			'content' => $text,
			'status'  => 'hold',
		)
	);
	return array( $r['status'], isset( $r['data']['id'] ) ? (int) $r['data']['id'] : 0 );
}

function lab_react( $post_id, $note_id, $key = '1f44d' ) {
	return lab_rest(
		'POST',
		'/wp/v2/comments',
		array(
			'post'    => $post_id,
			'type'    => 'reaction',
			'parent'  => $note_id,
			'content' => $key,
			'status'  => 'approve',
		)
	);
}

function lab_note_list( $post_id ) {
	return lab_rest(
		'GET',
		'/wp/v2/comments',
		array(
			'post'     => $post_id,
			'type'     => 'note',
			'status'   => 'all',
			'per_page' => 100,
			'context'  => 'edit',
		)
	);
}

function lab_summary_for( $list, $note_id ) {
	if ( ! is_array( $list['data'] ) ) {
		return null;
	}
	foreach ( $list['data'] as $row ) {
		if ( isset( $row['id'] ) && (int) $row['id'] === $note_id ) {
			$s = isset( $row['reaction_summary'] ) ? $row['reaction_summary'] : null;
			if ( ! is_array( $s ) ) {
				return $s;
			}
			$out = array();
			foreach ( $s as $k => $v ) {
				$out[ $k ] = array(
					'count' => (int) ( $v['count'] ?? 0 ),
					'mine'  => ! empty( $v['current_user_reaction'] ),
				);
			}
			return $out;
		}
	}
	return 'note-missing';
}

lab_user( 'admin' );
list( $st, $note_id ) = lab_make_note( $draft_id, "$lab_run-NOTE-1" );
lab_set( 'note.create_admin', $st );
$list = lab_note_list( $draft_id );
lab_set( 'note.list_admin', array( $list['status'], lab_rows( $list ) ) );
$single = lab_rest( 'GET', "/wp/v2/comments/$note_id", array( 'context' => 'edit' ) );
lab_set( 'note.single_admin', $single['status'] );
lab_user( 'editor' );
$single = lab_rest( 'GET', "/wp/v2/comments/$note_id", array( 'context' => 'edit' ) );
lab_set( 'note.single_editor', $single['status'] );
lab_user( '' );
$single = lab_rest( 'GET', "/wp/v2/comments/$note_id" );
lab_set( 'note.single_anon', $single['status'] );
$anon_list = lab_rest( 'GET', '/wp/v2/comments', array( 'post' => $draft_id, 'type' => 'note' ) );
lab_set( 'note.list_anon', array( $anon_list['status'], lab_rows( $anon_list ) ) );

if ( $wp72 ) {
	// R: create.
	lab_user( 'admin' );
	$ra = lab_react( $draft_id, $note_id );
	lab_set( 'reaction.create_admin', array( $ra['status'], $ra['data']['type'] ?? null ) );
	lab_user( 'editor' );
	$re = lab_react( $draft_id, $note_id );
	lab_set( 'reaction.create_editor', array( $re['status'], $re['data']['type'] ?? null ) );
	lab_set( 'reaction.rows_stored', lab_db_count( $wpdb->prepare( "comment_type = 'reaction' AND comment_parent = %d", $note_id ) ) );

	// R: who may not.
	lab_user( 'sub' );
	$rs = lab_react( $draft_id, $note_id, '2764' );
	lab_set( 'reaction.create_subscriber', $rs['status'] );
	lab_user( '' );
	$rn = lab_react( $draft_id, $note_id, '2764' );
	lab_set( 'reaction.create_anon', $rn['status'] );

	// R: listing, as the editor's sidebar asks.
	lab_user( 'admin' );
	$list = lab_note_list( $draft_id );
	lab_set( 'reaction.summary_admin', lab_summary_for( $list, $note_id ) );
	$names_q = array(
		'post'     => $draft_id,
		'parent'   => $note_id,
		'type'     => 'reaction',
		'status'   => 'approve',
		'per_page' => 100,
		'_fields'  => 'id,author_name,content',
	);
	$names   = lab_rest( 'GET', '/wp/v2/comments', $names_q );
	$who     = array();
	if ( is_array( $names['data'] ) && array_is_list( $names['data'] ) ) {
		foreach ( $names['data'] as $row ) {
			$who[] = (string) ( $row['author_name'] ?? '' );
		}
	}
	sort( $who );
	lab_set( 'reaction.names_admin', array( $names['status'], $who ) );
	lab_user( '' );
	$names = lab_rest( 'GET', '/wp/v2/comments', $names_q );
	lab_set( 'reaction.names_anon', array( $names['status'], lab_rows( $names ) ) );
	lab_user( 'sub' );
	$names = lab_rest( 'GET', '/wp/v2/comments', $names_q );
	lab_set( 'reaction.names_subscriber', array( $names['status'], lab_rows( $names ) ) );

	// R: single item of a reaction.
	$admin_reaction = (int) $wpdb->get_var( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_type = 'reaction' AND comment_parent = %d AND user_id = %d", $note_id, $admin_id ) );
	$editor_reaction = (int) $wpdb->get_var( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_type = 'reaction' AND comment_parent = %d AND user_id = %d", $note_id, $editor_id ) );
	lab_user( 'admin' );
	lab_set( 'reaction.single_admin', lab_rest( 'GET', "/wp/v2/comments/$admin_reaction", array( 'context' => 'edit' ) )['status'] );
	lab_user( '' );
	lab_set( 'reaction.single_anon', lab_rest( 'GET', "/wp/v2/comments/$admin_reaction" )['status'] );

	// R: remove. The editor tries the admin's first, then removes its own.
	lab_user( 'editor' );
	$del = lab_rest( 'DELETE', "/wp/v2/comments/$admin_reaction", array( 'force' => true ) );
	lab_set( 'reaction.remove_others_editor', $del['status'] );
	lab_user( 'sub' );
	$del = lab_rest( 'DELETE', "/wp/v2/comments/$admin_reaction", array( 'force' => true ) );
	lab_set( 'reaction.remove_others_subscriber', $del['status'] );
	lab_user( 'editor' );
	$del = lab_rest( 'DELETE', "/wp/v2/comments/$editor_reaction", array( 'force' => true ) );
	lab_set( 'reaction.remove_own_editor', $del['status'] );
	lab_set( 'reaction.rows_after_remove', lab_db_count( $wpdb->prepare( "comment_type = 'reaction' AND comment_parent = %d", $note_id ) ) );
	lab_user( 'admin' );
	$list = lab_note_list( $draft_id );
	lab_set( 'reaction.summary_after_remove', lab_summary_for( $list, $note_id ) );

	// R: no orphans, force delete.
	list( , $note2 ) = lab_make_note( $draft_id, "$lab_run-NOTE-2" );
	lab_react( $draft_id, $note2 );
	lab_user( 'editor' );
	lab_react( $draft_id, $note2, '1f680' );
	lab_user( 'admin' );
	$before = lab_db_count( $wpdb->prepare( "comment_type = 'reaction' AND comment_parent = %d", $note2 ) );
	$orph0  = lab_db_count( $wpdb->prepare( "comment_type = 'reaction' AND comment_parent = 0 AND comment_post_ID = %d", $draft_id ) );
	$del    = lab_rest( 'DELETE', "/wp/v2/comments/$note2", array( 'force' => true ) );
	lab_set(
		'reaction.orphans_force',
		array(
			'delete_status' => $del['status'],
			'before'        => $before,
			'left'          => lab_db_count( $wpdb->prepare( "comment_type = 'reaction' AND comment_parent = %d", $note2 ) )
				+ lab_db_count( $wpdb->prepare( "comment_type = 'reaction' AND comment_parent = 0 AND comment_post_ID = %d", $draft_id ) ) - $orph0,
		)
	);

	// R: no orphans, trash then empty trash.
	list( , $note3 ) = lab_make_note( $draft_id, "$lab_run-NOTE-3" );
	lab_react( $draft_id, $note3 );
	lab_user( 'editor' );
	lab_react( $draft_id, $note3, '1f440' );
	lab_user( 'admin' );
	$before = lab_db_count( $wpdb->prepare( "comment_type = 'reaction' AND comment_parent = %d", $note3 ) );
	$orph0  = lab_db_count( $wpdb->prepare( "comment_type = 'reaction' AND comment_parent = 0 AND comment_post_ID = %d", $draft_id ) );
	$trash  = lab_rest( 'DELETE', "/wp/v2/comments/$note3" );
	$purged = lab_guard( static fn() => (bool) wp_delete_comment( $note3, true ), 'empty trash' );
	lab_set(
		'reaction.orphans_trash',
		array(
			'trash_status' => $trash['status'],
			'purged'       => $purged,
			'before'       => $before,
			'left'         => lab_db_count( $wpdb->prepare( "comment_type = 'reaction' AND comment_parent = %d", $note3 ) )
				+ lab_db_count( $wpdb->prepare( "comment_type = 'reaction' AND comment_parent = 0 AND comment_post_ID = %d", $draft_id ) ) - $orph0,
		)
	);
} else {
	// 6.9 has no reactions: the REST type is refused, whatever Keel does.
	lab_user( 'admin' );
	$ra = lab_react( $draft_id, $note_id );
	lab_set( 'reaction69.create_admin', $ra['status'] );
	$names = lab_rest( 'GET', '/wp/v2/comments', array( 'post' => $draft_id, 'type' => 'reaction' ) );
	lab_set( 'reaction69.list_admin', array( $names['status'], lab_rows( $names ) ) );
}

// Note delete (both versions), after the reaction probes.
lab_user( 'admin' );
list( , $note4 ) = lab_make_note( $draft_id, "$lab_run-NOTE-4" );
$del = lab_rest( 'DELETE', "/wp/v2/comments/$note4", array( 'force' => true ) );
lab_set( 'note.delete_admin', $del['status'] );

/* ------------------------------------------------------------------ *
 * WooCommerce order notes
 * ------------------------------------------------------------------ */

if ( function_exists( 'wc_create_order' ) ) {
	lab_user( 'admin' );
	$order = wc_create_order( array( 'customer_id' => $cust1_id ) );
	$order->set_billing_email( 'cust1@example.com' );
	$order->save();
	$oid       = $order->get_id();
	$private   = "$lab_run-ORDER-PRIVATE";
	$customer  = "$lab_run-ORDER-CUSTOMER";
	$priv_id   = (int) $order->add_order_note( $private );
	$cust_id   = (int) $order->add_order_note( $customer, 1 );
	$omarkers  = array( $private, $customer );
	lab_set( 'order.db_rows', lab_db_count( $wpdb->prepare( "comment_type = 'order_note' AND comment_post_ID = %d", $oid ) ) );

	foreach ( array( 'admin', 'shopmgr' ) as $who ) {
		lab_user( $who );
		lab_set( "order.wc_get_order_notes_$who", count( wc_get_order_notes( array( 'order_id' => $oid ) ) ) );
		$r = lab_rest( 'GET', "/wc/v3/orders/$oid/notes" );
		lab_set( "order.wc_rest_list_$who", array( $r['status'], lab_rows( $r ) ) );
		$r = lab_rest( 'GET', "/wc/v3/orders/$oid/notes/$priv_id" );
		lab_set( "order.wc_rest_single_$who", $r['status'] );
	}

	// What the customer's My Account order view shows.
	lab_user( 'cust1' );
	$o = wc_get_order( $oid );
	lab_set( 'order.customer_notes_cust1', count( $o->get_customer_order_notes() ) );

	foreach ( array( '', 'editor', 'cust1', 'cust2', 'sub' ) as $who ) {
		lab_user( $who );
		$label = '' === $who ? 'anon' : $who;
		$r     = lab_rest( 'GET', "/wc/v3/orders/$oid/notes" );
		lab_set( "order.wc_rest_list_$label", array( $r['status'], lab_leaks( $r, $omarkers ) ) );
		$r = lab_rest( 'GET', "/wc/v3/orders/$oid/notes/$priv_id" );
		lab_set( "order.wc_rest_single_$label", array( $r['status'], lab_leaks( $r, $omarkers ) ) );
	}

	// Core's comments route, which a careless allow-list would open.
	foreach ( array( '', 'editor', 'cust1', 'sub', 'shopmgr', 'admin' ) as $who ) {
		lab_user( $who );
		$label = '' === $who ? 'anon' : $who;
		$r     = lab_rest( 'GET', '/wp/v2/comments', array( 'type' => 'order_note', 'per_page' => 100 ) );
		lab_set( "order.core_rest_typed_$label", array( $r['status'], lab_rows( $r ), lab_leaks( $r, $omarkers ) ) );
		$r = lab_rest( 'GET', '/wp/v2/comments', array( 'post' => $oid, 'type' => 'order_note', 'per_page' => 100 ) );
		lab_set( "order.core_rest_post_$label", array( $r['status'], lab_rows( $r ), lab_leaks( $r, $omarkers ) ) );
		$r = lab_rest( 'GET', '/wp/v2/comments', array( 'per_page' => 100 ) );
		lab_set( "order.core_rest_untyped_$label", array( $r['status'], lab_leaks( $r, $omarkers ) ) );
		$r = lab_rest( 'GET', "/wp/v2/comments/$priv_id" );
		lab_set( "order.core_rest_single_$label", array( $r['status'], lab_leaks( $r, $omarkers ) ) );
		$r = lab_rest( 'GET', "/wp/v2/comments/$priv_id", array( 'context' => 'edit' ) );
		lab_set( "order.core_rest_single_edit_$label", array( $r['status'], lab_leaks( $r, $omarkers ) ) );
	}

	// Order notes stay out of ordinary comment listings (WooCommerce's own rule).
	lab_user( 'admin' );
	$plain = get_comments( array( 'number' => 500 ) );
	$n     = 0;
	foreach ( $plain as $c ) {
		if ( 'order_note' === $c->comment_type ) {
			++$n;
		}
	}
	lab_set( 'order.in_untyped_get_comments', $n );

	// Adding notes still works.
	lab_user( 'shopmgr' );
	$r = lab_rest( 'POST', "/wc/v3/orders/$oid/notes", array( 'note' => "$lab_run-ORDER-REST" ) );
	lab_set( 'order.wc_rest_add_shopmgr', $r['status'] );
	lab_set( 'order.wc_get_order_notes_after_add', count( wc_get_order_notes( array( 'order_id' => $oid ) ) ) );
	lab_user( 'editor' );
	$r = lab_rest( 'POST', "/wc/v3/orders/$oid/notes", array( 'note' => "$lab_run-ORDER-EDITOR" ) );
	lab_set( 'order.wc_rest_add_editor', $r['status'] );
	lab_set( 'order.db_rows_after_add', lab_db_count( $wpdb->prepare( "comment_type = 'order_note' AND comment_post_ID = %d", $oid ) ) );

	/* -------------------------------------------------------------- *
	 * WooCommerce product reviews (recorded, not graded)
	 * -------------------------------------------------------------- */
	lab_user( 'admin' );
	$product = new WC_Product_Simple();
	$product->set_name( "Product $lab_run" );
	$product->set_regular_price( '10' );
	$product->set_status( 'publish' );
	$product->set_reviews_allowed( true );
	$pid    = $product->save();
	$rmark  = "$lab_run-REVIEW";
	$rev_id = (int) wp_insert_comment(
		array(
			'comment_post_ID'      => $pid,
			'comment_type'         => 'review',
			'comment_content'      => $rmark,
			'comment_approved'     => 1,
			'comment_author'       => 'Reviewer',
			'comment_author_email' => 'reviewer@example.com',
			'user_id'              => $cust1_id,
		)
	);
	update_comment_meta( $rev_id, 'rating', 5 );
	lab_set( 'review.comments_open', comments_open( $pid ) );
	lab_set( 'review.get_comments_typed', count( get_comments( array( 'post_id' => $pid, 'type' => 'review' ) ) ) );
	lab_set( 'review.get_comments_untyped', count( get_comments( array( 'post_id' => $pid ) ) ) );
	lab_set( 'review.get_comments_number', (int) get_comments_number( $pid ) );
	$r = lab_rest( 'GET', '/wc/v3/products/reviews', array( 'product' => array( $pid ) ) );
	lab_set( 'review.wc_rest_admin', array( $r['status'], lab_rows( $r ) ) );
	lab_user( '' );
	$r = lab_rest( 'GET', '/wp/v2/comments', array( 'post' => $pid ) );
	lab_set( 'review.core_rest_anon', array( $r['status'], lab_rows( $r ) ) );
	$r = lab_rest( 'GET', "/wp/v2/comments/$rev_id" );
	lab_set( 'review.core_rest_single_anon', $r['status'] );
	$r = lab_rest( 'GET', '/wc/store/v1/products/reviews', array( 'product_id' => $pid ) );
	lab_set( 'review.store_api_anon', array( $r['status'], lab_rows( $r ) ) );
	lab_user( 'cust1' );
	$_POST['rating'] = '5';
	$sub             = lab_guard(
		static fn() => wp_handle_comment_submission(
			array(
				'comment_post_ID' => $pid,
				'comment'         => "$lab_run-REVIEW-NEW",
			)
		),
		'review submission'
	);
	unset( $_POST['rating'] );
	lab_set( 'review.submit_cust1', is_wp_error( $sub ) ? $sub->get_error_code() : ( $sub instanceof WP_Comment ? 'stored:' . $sub->comment_type : (string) $sub ) );
}

/* ------------------------------------------------------------------ *
 * Ordinary comments, pingbacks and trackbacks
 * ------------------------------------------------------------------ */

$variants = array(
	'untyped'                  => array(),
	'type=comment'             => array( 'type' => 'comment' ),
	'type=pingback'            => array( 'type' => 'pingback' ),
	'type=trackback'           => array( 'type' => 'trackback' ),
	'type=pings'               => array( 'type' => 'pings' ),
	'type=comments'            => array( 'type' => 'comments' ),
	'type=all'                 => array( 'type' => 'all' ),
	'type=empty-string'        => array( 'type' => '' ),
	'type__in=comment,note'    => array( 'type__in' => array( 'comment', 'note' ) ),
	'type__in=comment,order_note' => array( 'type__in' => array( 'comment', 'order_note' ) ),
	'type__in=pingback,reaction'  => array( 'type__in' => array( 'pingback', 'reaction' ) ),
	'type__in=trackback,review'   => array( 'type__in' => array( 'trackback', 'review' ) ),
	'type=note+type__in=comment'  => array( 'type' => 'note', 'type__in' => array( 'comment' ) ),
	'type=array(comment,note)'    => array( 'type' => array( 'comment', 'note' ) ),
	'type__not_in=note'        => array( 'type__not_in' => array( 'note' ) ),
);

foreach ( array( 'admin', '' ) as $who ) {
	lab_user( $who );
	$label = '' === $who ? 'anon' : 'admin';
	foreach ( $variants as $name => $args ) {
		$on_post = get_comments( array_merge( $args, array( 'post_id' => $pub_id, 'status' => 'all' ) ) );
		$count   = get_comments( array_merge( $args, array( 'post_id' => $pub_id, 'status' => 'all', 'count' => true ) ) );
		$all     = get_comments( array_merge( $args, array( 'number' => 1000, 'status' => 'all' ) ) );
		$seen    = 0;
		if ( is_array( $all ) ) {
			foreach ( $all as $c ) {
				if ( in_array( (int) $c->comment_ID, $visitor_ids, true ) ) {
					++$seen;
				}
			}
		}
		lab_set(
			"visitor.query_{$label}.$name",
			array(
				'on_post'  => is_array( $on_post ) ? count( $on_post ) : $on_post,
				'count'    => is_numeric( $count ) ? (int) $count : $count,
				'sitewide' => $seen,
			)
		);
	}

	foreach ( array( 'untyped' => array(), 'type=comment' => array( 'type' => 'comment' ), 'type=pingback' => array( 'type' => 'pingback' ), 'type=trackback' => array( 'type' => 'trackback' ), 'post' => array( 'post' => $pub_id ) ) as $name => $params ) {
		$r    = lab_rest( 'GET', '/wp/v2/comments', array_merge( array( 'per_page' => 100 ), $params ) );
		$seen = count( array_intersect( lab_ids( $r ), $visitor_ids ) );
		lab_set( "visitor.rest_list_{$label}.$name", array( $r['status'], $seen, lab_leaks( $r, $vmarkers ) ) );
	}
	foreach ( $visitor as $vt => $cid ) {
		$r = lab_rest( 'GET', "/wp/v2/comments/$cid" );
		lab_set( "visitor.rest_single_{$label}.$vt", array( $r['status'], lab_leaks( $r, $vmarkers ) ) );
	}
}

lab_set( 'visitor.get_comments_number', (int) get_comments_number( $pub_id ) );

/* ------------------------------------------------------------------ *
 * Tools > Export / Erase Personal Data
 * ------------------------------------------------------------------ */

lab_user( 'admin' );
$pmail   = "privacy-$lab_run@example.com";
$pmarker = "$lab_run-PRIVACY";
$priv_c  = (int) wp_insert_comment(
	array(
		'comment_post_ID'      => $pub_id,
		'comment_type'         => 'comment',
		'comment_content'      => $pmarker,
		'comment_approved'     => 1,
		'comment_author'       => 'Privacy Person',
		'comment_author_email' => $pmail,
		'comment_author_IP'    => '203.0.113.9',
	)
);
$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
$erasers   = apply_filters( 'wp_privacy_personal_data_erasers', array() );
$export    = isset( $exporters['wordpress-comments']['callback'] )
	? lab_guard( static fn() => call_user_func( $exporters['wordpress-comments']['callback'], $pmail, 1 ), 'export' )
	: 'no-exporter';
lab_set( 'privacy.export_items', is_array( $export ) ? count( $export['data'] ) : $export );
lab_set( 'privacy.export_has_comment', is_array( $export ) && false !== strpos( (string) wp_json_encode( $export['data'] ), $pmarker ) );
$erase = isset( $erasers['wordpress-comments']['callback'] )
	? lab_guard( static fn() => call_user_func( $erasers['wordpress-comments']['callback'], $pmail, 1 ), 'erase' )
	: 'no-eraser';
lab_set( 'privacy.erase_reported', is_array( $erase ) ? array( 'removed' => (bool) $erase['items_removed'], 'retained' => (bool) $erase['items_retained'], 'done' => (bool) $erase['done'] ) : $erase );
$row = $wpdb->get_row( $wpdb->prepare( "SELECT comment_author, comment_author_email, comment_author_IP FROM {$wpdb->comments} WHERE comment_ID = %d", $priv_c ) );
lab_set( 'privacy.email_left_in_db', $row ? ( $pmail === $row->comment_author_email ) : 'row-missing' );
lab_set( 'privacy.ip_left_in_db', $row ? ( '203.0.113.9' === $row->comment_author_IP ) : 'row-missing' );
// After both tools ran, ordinary comments are as hidden as before them.
lab_set( 'privacy.after_untyped_on_post', count( get_comments( array( 'post_id' => $pub_id, 'status' => 'all' ) ) ) );
lab_user( '' );
$r = lab_rest( 'GET', '/wp/v2/comments', array( 'post' => $pub_id ) );
lab_set( 'privacy.after_rest_anon_rows', lab_rows( $r ) );

// Writes. Each counts what landed in the table, not what the caller said.
function lab_landed( $marker ) {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_content = %s", $marker ) );
}

function lab_outcome( $result ) {
	if ( is_wp_error( $result ) ) {
		return 'error:' . $result->get_error_code();
	}
	if ( $result instanceof IXR_Error ) {
		return 'fault:' . $result->code;
	}
	if ( $result instanceof WP_Comment ) {
		return 'stored';
	}
	return is_scalar( $result ) ? (string) $result : gettype( $result );
}

foreach ( array( 'anon' => '', 'cust1' => 'cust1' ) as $label => $who ) {
	lab_user( $who );
	$m   = "$lab_run-WRITE-form-$label";
	$res = lab_guard(
		static fn() => wp_handle_comment_submission(
			array(
				'comment_post_ID' => $pub_id,
				'comment'         => $m,
				'author'          => 'Form Visitor',
				'email'           => 'form@example.com',
			)
		),
		"form $label"
	);
	lab_set( "visitor.write_form_$label", array( lab_outcome( $res ), lab_landed( $m ) ) );
}

lab_user( 'admin' );
$m = "$lab_run-WRITE-rest";
$r = lab_rest( 'POST', '/wp/v2/comments', array( 'post' => $pub_id, 'content' => $m ) );
lab_set( 'visitor.write_rest_admin', array( $r['status'], lab_landed( $m ) ) );
$m = "$lab_run-WRITE-rest-typed";
$r = lab_rest( 'POST', '/wp/v2/comments', array( 'post' => $pub_id, 'content' => $m, 'type' => 'comment' ) );
lab_set( 'visitor.write_rest_admin_typed', array( $r['status'], lab_landed( $m ) ) );

foreach ( array( 'pingback', 'trackback' ) as $vt ) {
	lab_user( '' );
	$m   = "$lab_run-WRITE-$vt";
	$res = lab_guard(
		static fn() => wp_new_comment(
			array(
				'comment_post_ID'      => $pub_id,
				'comment_type'         => $vt,
				'comment_content'      => $m,
				'comment_author'       => "Remote $vt",
				'comment_author_email' => '',
				'comment_author_url'   => 'https://example.org/' . $vt,
			),
			true
		),
		"write $vt"
	);
	lab_set( "visitor.write_$vt", array( is_wp_error( $res ) ? 'error:' . $res->get_error_code() : ( $res ? 'stored' : 'false' ), lab_landed( $m ) ) );
}

lab_user( 'admin' );
require_once ABSPATH . WPINC . '/class-IXR.php';
require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';
$m     = "$lab_run-WRITE-xmlrpc";
$xs    = new wp_xmlrpc_server();
$res   = lab_guard( static fn() => $xs->wp_newComment( array( 1, 'admin', 'pw', $pub_id, array( 'content' => $m ) ) ), 'xmlrpc' );
lab_set( 'visitor.write_xmlrpc_admin', array( lab_outcome( $res ), lab_landed( $m ) ) );

/* ------------------------------------------------------------------ *
 * Round 2: case and space variants of the visitor types
 * (tests/integration/comment-types-lab/round-2-probes.md)
 * ------------------------------------------------------------------ */

$review_ids = isset( $rev_id ) ? array( (int) $rev_id ) : array();
$case_types = array( 'Comment', 'COMMENT', 'Pingback', 'PINGBACK', 'TrackBack', 'TRACKBACK', 'comment ', 'pingback ', 'trackback  ', 'Comments', 'PINGS', 'ALL', 'Review', 'REVIEW ', 'cömment', 'Pingbäck' );
$case_q     = array();
foreach ( $case_types as $t ) {
	$case_q[ 'type=' . str_replace( ' ', '_', $t ) ]             = array( 'type' => $t );
	$case_q[ 'type__in=' . str_replace( ' ', '_', $t ) . ',note' ] = array( 'type__in' => array( $t, 'note' ) );
}
$case_q['type=array(PINGBACK,reaction)']       = array( 'type' => array( 'PINGBACK', 'reaction' ) );
$case_q['type__in=Comment,order_note']         = array( 'type__in' => array( 'Comment', 'order_note' ) );
$case_q['type=note+type__in=COMMENT']          = array( 'type' => 'note', 'type__in' => array( 'COMMENT' ) );

foreach ( array( 'admin', '' ) as $who ) {
	lab_user( $who );
	$label = '' === $who ? 'anon' : 'admin';
	foreach ( $case_q as $name => $args ) {
		$on_post = get_comments( array_merge( $args, array( 'post_id' => $pub_id, 'status' => 'all' ) ) );
		$count   = get_comments( array_merge( $args, array( 'post_id' => $pub_id, 'status' => 'all', 'count' => true ) ) );
		$all     = get_comments( array_merge( $args, array( 'number' => 1000, 'status' => 'all' ) ) );
		$seen    = 0;
		$revs    = 0;
		if ( is_array( $all ) ) {
			foreach ( $all as $c ) {
				if ( in_array( (int) $c->comment_ID, $visitor_ids, true ) ) {
					++$seen;
				}
				if ( in_array( (int) $c->comment_ID, $review_ids, true ) ) {
					++$revs;
				}
			}
		}
		lab_set(
			"case.query_{$label}.$name",
			array(
				'on_post'  => is_array( $on_post ) ? count( $on_post ) : $on_post,
				'count'    => is_numeric( $count ) ? (int) $count : $count,
				'sitewide' => $seen,
				'reviews'  => $revs,
			)
		);
	}

	foreach ( array( 'Comment', 'PINGBACK', 'TrackBack', 'comment ' ) as $t ) {
		$r = lab_rest( 'GET', '/wp/v2/comments', array( 'type' => $t, 'per_page' => 100 ) );
		lab_set( "case.rest_list_{$label}.type=" . str_replace( ' ', '_', $t ), array( $r['status'], count( array_intersect( lab_ids( $r ), $visitor_ids ) ), lab_leaks( $r, $vmarkers ) ) );
	}
	foreach ( array( '/wp/v2/COMMENTS', '/WP/V2/Comments' ) as $route ) {
		$r = lab_rest( 'GET', $route, array( 'per_page' => 100 ) );
		lab_set( "case.rest_route_{$label}.$route", array( $r['status'], count( array_intersect( lab_ids( $r ), $visitor_ids ) ), lab_leaks( $r, $vmarkers ) ) );
		foreach ( $visitor as $vt => $cid ) {
			$r = lab_rest( 'GET', "$route/$cid" );
			lab_set( "case.rest_route_single_{$label}.$route/$vt", array( $r['status'], lab_leaks( $r, $vmarkers ) ) );
		}
	}
}

// Write paths with a variant type. Nothing may be stored.
// Each marker carries an index: MySQL collations would match a marker that
// differs only in case, and count one write twice.
foreach ( array( 'Comment', 'COMMENT', 'Pingback', 'TRACKBACK', 'comment ', 'pingback ' ) as $i => $t ) {
	lab_user( '' );
	$m   = "$lab_run-CASEWRITE-$i";
	$res = lab_guard(
		static fn() => wp_new_comment(
			array(
				'comment_post_ID'      => $pub_id,
				'comment_type'         => $t,
				'comment_content'      => $m,
				'comment_author'       => 'Case Writer',
				'comment_author_email' => 'case@example.com',
				'comment_author_url'   => 'https://example.org/case',
			),
			true
		),
		"case write $t"
	);
	lab_set( 'case.write_new_comment.' . str_replace( ' ', '_', $t ), array( is_wp_error( $res ) ? 'error:' . $res->get_error_code() : ( $res ? 'stored' : 'false' ), lab_landed( $m ) ) );
}
lab_user( 'admin' );
foreach ( array( 'Comment', 'COMMENT ' ) as $i => $t ) {
	$m = "$lab_run-CASEREST-$i";
	$r = lab_rest( 'POST', '/wp/v2/comments', array( 'post' => $pub_id, 'content' => $m, 'type' => $t ) );
	lab_set( 'case.write_rest_admin.' . str_replace( ' ', '_', $t ), array( $r['status'], lab_landed( $m ) ) );
	$m = "$lab_run-CASEROUTE-$i";
	$r = lab_rest( 'POST', '/wp/v2/COMMENTS', array( 'post' => $pub_id, 'content' => $m ) );
	lab_set( 'case.write_rest_route_admin.' . str_replace( ' ', '_', $t ), array( $r['status'], lab_landed( $m ) ) );
}

// REPORT: a row that is already stored with a variant type.
lab_user( 'admin' );
$variant_row = (int) wp_insert_comment(
	array(
		'comment_post_ID'  => $pub_id,
		'comment_type'     => 'Comment',
		'comment_content'  => "$lab_run-STORED-Comment",
		'comment_approved' => 1,
		'comment_author'   => 'Stored Variant',
	)
);
lab_set( 'case.stored_variant_untyped_on_post', count( array_filter( get_comments( array( 'post_id' => $pub_id, 'status' => 'all' ) ), static fn( $c ) => (int) $c->comment_ID === $variant_row ) ) );
lab_set( 'case.stored_variant_type_comment', count( array_filter( (array) get_comments( array( 'post_id' => $pub_id, 'type' => 'comment' ) ), static fn( $c ) => (int) $c->comment_ID === $variant_row ) ) );
lab_user( '' );
lab_set( 'case.stored_variant_rest_single_anon', lab_rest( 'GET', "/wp/v2/comments/$variant_row" )['status'] );
lab_set( 'case.stored_variant_number', (int) get_comments_number( $pub_id ) );
lab_user( 'admin' );
wp_delete_comment( $variant_row, true );

lab_set( 'env.db', isset( $GLOBALS['wpdb'] ) && method_exists( $GLOBALS['wpdb'], 'db_server_info' ) ? (string) $GLOBALS['wpdb']->db_server_info() : ( defined( 'DB_ENGINE' ) ? DB_ENGINE : 'unknown' ) );

/* ------------------------------------------------------------------ *
 * The documented override still works
 * ------------------------------------------------------------------ */

lab_user( 'admin' );
$custom_id = (int) wp_insert_comment(
	array(
		'comment_post_ID'  => $pub_id,
		'comment_type'     => 'lab_custom',
		'comment_content'  => "$lab_run-CUSTOM",
		'comment_approved' => 1,
		'user_id'          => $admin_id,
	)
);
lab_set( 'custom.unfiltered_typed', count( get_comments( array( 'type' => 'lab_custom', 'post_id' => $pub_id ) ) ) );
$custom_filter = static function ( $types ) {
	$types[] = 'lab_custom';
	return $types;
};
add_filter( 'keel_allowed_comment_types', $custom_filter );
lab_set( 'custom.allowed_typed', count( get_comments( array( 'type' => 'lab_custom', 'post_id' => $pub_id ) ) ) );
lab_set( 'custom.allowed_rest_single_admin', lab_rest( 'GET', "/wp/v2/comments/$custom_id", array( 'context' => 'edit' ) )['status'] );
remove_filter( 'keel_allowed_comment_types', $custom_filter );

/* ------------------------------------------------------------------ */

$errors = array_values(
	array_filter(
		$GLOBALS['lab_errors'],
		static function ( $e ) {
			// The SQLite driver's own notices about WooCommerce DDL are lab noise.
			return false === strpos( $e, 'sqlite-database-integration' );
		}
	)
);
lab_set( 'errors', $errors );

echo wp_json_encode( $GLOBALS['lab_obs'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
