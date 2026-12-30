<?php
/**
 * Content defaults: search privacy, comments, revisions and author discovery.
 *
 * @package Keel
 */

defined( 'ABSPATH' ) || exit;

/**
 * Apply Keel's stored revision limit.
 *
 * @param int      $number Current revision limit.
 * @param \WP_Post $post   Post being revisioned.
 * @return int
 */
function keel_defaults_revision_limit( $number, $post ) {
	unset( $number, $post );

	return (int) keel_defaults_get( 'post_revisions_limit' );
}

/**
 * Replace the author name in feeds while author archives are disabled.
 *
 * `the_author` is what RSS puts in `<dc:creator>` and Atom in `<author><name>`,
 * so a feed lists the display name of every post's author whether or not the
 * author pages exist. Redirecting `/author/x/` closes the page and leaves the
 * list; this closes the list.
 *
 * Only in feeds. Bylines on the site itself are editorial, and a plugin that
 * silently renamed them everywhere would be doing something nobody asked for.
 *
 * @param string $author Display name.
 * @return string
 */
function keel_defaults_mask_feed_author( $author ) {
	if ( ! is_feed() ) {
		return $author;
	}

	return (string) apply_filters( 'keel_feed_author_name', __( 'Site Contributor', 'keel-defaults' ) );
}

/**
 * Comment types that always keep working while comments are disabled.
 *
 * WordPress 6.9's Notes feature stores editorial notes as comments of type
 * `note`. They are not public commentary and have nothing to do with the
 * comment form, so switching comments off must not take them with it.
 *
 * Since 0.13.0 this list is an override, not the gate: Keel hides only the
 * visitor types in keel_defaults_hidden_comment_types(), and every other type
 * already passes. A type named here passes even if it is also on that list.
 *
 * Deliberately does NOT include `comment`: see keel_defaults_empty_comment_queries().
 *
 * @return string[]
 */
function keel_defaults_allowed_comment_types() {
	return array_map( 'strval', (array) apply_filters( 'keel_allowed_comment_types', array( 'note' ) ) );
}

/**
 * Comment types that "comments off" hides: the ones visitors write.
 *
 * Up to 0.12.1 Keel let only `note` through and hid every other type. That
 * took more than comments with it. WordPress 7.2 stores Note reactions as type
 * `reaction`, and with them hidden, adding a reaction over REST ended in a PHP
 * fatal (the controller links the new row through get_comment(), which Keel
 * answered with null), removing one answered 404, and deleting a Note left its
 * reactions orphaned, because core finds them with a typed comment query.
 * WooCommerce stores order notes as type `order_note`, and they vanished from
 * the order screen and /wc/v3/orders/N/notes. Measured 2026-12-28 on 7.2 with
 * WooCommerce 11.4.1.
 *
 * Those types are records other code keeps for itself, each behind its own
 * permission checks, not public commentary. So Keel now names what the
 * setting is about and leaves the rest alone: comments (`''` is how older rows
 * store a comment), pingbacks, trackbacks, and WooCommerce product reviews,
 * which visitors write and which stayed hidden before, so this change exposes
 * nothing new.
 *
 * @return string[]
 */
function keel_defaults_hidden_comment_types() {
	return array_map(
		'strval',
		(array) apply_filters( 'keel_hidden_comment_types', array( '', 'comment', 'pingback', 'trackback', 'review' ) )
	);
}

/**
 * A comment type as the database compares it, or null when Keel can't tell.
 *
 * The comment_type column compares through the table's collation, and MySQL's
 * usual ones ignore case and trailing spaces, so `type => 'Comment '` finds the
 * same rows as `comment`. Most also ignore accents and treat some characters
 * as invisible, which PHP can't reproduce. So a type is lowercased and
 * trimmed, and one that still holds anything but ASCII letters, digits, `_`
 * and `-` (every core and plugin type in practice) answers null, and the
 * callers treat it as hidden: failing closed, as Keel did for every type up
 * to 0.12.1.
 *
 * @param mixed $type A stored comment type or a query type value.
 * @return string|null
 */
function keel_defaults_normalize_comment_type( $type ) {
	$type = strtolower( trim( (string) $type ) );

	return preg_match( '/^[a-z0-9_-]*$/', $type ) ? $type : null;
}

/**
 * Whether a comment type is one that "comments off" hides.
 *
 * Takes the values a WP_Comment_Query accepts as well as stored types: `all`
 * and `comments` include comments, and `pings` is pingbacks and trackbacks.
 * Compared after keel_defaults_normalize_comment_type(), so `Comment`,
 * `comment ` and `cömment` are all hidden.
 *
 * @param string $type A stored comment type or a query type value.
 * @return bool
 */
function keel_defaults_is_hidden_comment_type( $type ) {
	$type = keel_defaults_normalize_comment_type( $type );

	if ( null === $type ) {
		return true;
	}

	$allowed = array_map( 'keel_defaults_normalize_comment_type', keel_defaults_allowed_comment_types() );

	if ( in_array( $type, $allowed, true ) ) {
		return false;
	}

	if ( in_array( $type, array( 'all', 'comments', 'pings' ), true ) ) {
		return true;
	}

	return in_array( $type, array_map( 'keel_defaults_normalize_comment_type', keel_defaults_hidden_comment_types() ), true );
}

/**
 * Short-circuit comment queries while comments are disabled.
 *
 * `comments_open` and `comments_array` only cover the theme's comment template.
 * Everything else that reads comments — `/wp/v2/comments`, a Recent Comments
 * widget, `wp_count_comments()`, a plugin's own WP_Comment_Query — goes straight
 * to the database and answers normally, so a site with comments "disabled" still
 * serves them to anyone who asks the API. This closes that by answering the
 * query itself.
 *
 * Note where this diverges from Agency Experience implementation it is
 * adapted from. AX lets any query that explicitly asks for type `comment`
 * through, on the reasoning that code deliberately asking for comments should
 * get them. But core's REST controller declares `'type' => array( 'default' =>
 * 'comment' )`, so *every* `GET /wp/v2/comments` arrives asking for exactly that
 * type — the carve-out covers the main exposure it was meant to leave closed.
 * Keel answers visitor types as empty, because that is what the toggle says.
 *
 * - A query that names no type would return comments, so it is answered empty.
 * - A query that names only other types (`note`, `reaction`, `order_note`)
 *   runs untouched, under that type's own checks.
 * - A query that names both has the visitor types taken out of `type` and
 *   `type__in`, and runs for the rest. Before 0.13.0 such a query ran whole,
 *   comments included.
 *
 * The query vars can be narrowed here because WP_Comment_Query builds its
 * cache key and its SQL from them after this filter.
 *
 * Nothing is deleted. Turn the default off and every comment is queryable again.
 * The one place stored comments must stay findable with it on is a personal
 * data request; see keel_defaults_privacy_comment_callbacks().
 *
 * @param array|int|null    $comment_data Short-circuit value, null to run the query.
 * @param \WP_Comment_Query $query     The query being run.
 * @return array|int|null
 */
function keel_defaults_empty_comment_queries( $comment_data, $query ) {
	// Core's personal data exporter or eraser is running: see
	// keel_defaults_privacy_comment_callbacks().
	if ( ! empty( $GLOBALS['keel_defaults_privacy_comment_request'] ) ) {
		return $comment_data;
	}

	// Without query vars there is no way to tell an allowed type from a
	// disallowed one, so answer empty rather than guess open.
	if ( ! is_object( $query ) || ! isset( $query->query_vars ) || ! is_array( $query->query_vars ) ) {
		return array();
	}

	// Both query vars accept a string or an array.
	$requested = array();
	$visible   = array();
	foreach ( array( 'type', 'type__in' ) as $var ) {
		$value = isset( $query->query_vars[ $var ] ) ? $query->query_vars[ $var ] : '';

		if ( '' === $value || null === $value || array() === $value ) {
			continue;
		}

		$types           = array_map( 'strval', (array) $value );
		$requested       = array_merge( $requested, $types );
		$visible[ $var ] = array_values( array_filter( $types, 'keel_defaults_is_visible_comment_type' ) );
	}

	/*
	 * No type, or only `all`: the query asks for every type core would return.
	 * Run it with the visitor types excluded, so it returns what it would
	 * without Keel, less comments. WooCommerce reads a customer's order notes
	 * this way ('type' => '' on the order). `all` stays in place, so core
	 * returns Notes and reactions for it as it would without Keel. Mixed with
	 * other types, `all` adds nothing in core's SQL and is stripped below.
	 */
	if ( array() === array_diff( array_map( 'keel_defaults_normalize_comment_type', $requested ), array( 'all' ) ) ) {
		$not_in = isset( $query->query_vars['type__not_in'] ) ? array_map( 'strval', (array) $query->query_vars['type__not_in'] ) : array();
		$hidden = array_filter( keel_defaults_hidden_comment_types(), 'keel_defaults_is_hidden_comment_type' );

		$query->query_vars['type__not_in'] = array_values( array_unique( array_merge( $not_in, array_filter( $hidden, 'strlen' ) ) ) );

		return $comment_data;
	}

	$visible_count = 0;
	foreach ( $visible as $types ) {
		$visible_count += count( $types );
	}

	if ( 0 < $visible_count ) {
		if ( $visible_count < count( $requested ) ) {
			// Mixed: keep only the types this setting does not hide.
			foreach ( $visible as $var => $types ) {
				$query->query_vars[ $var ] = $types;
			}
		}

		return $comment_data;
	}

	// A count query expects a number, not a list.
	if ( ! empty( $query->query_vars['count'] ) ) {
		return 0;
	}

	return array();
}

/**
 * Whether a comment type is one "comments off" leaves alone (an array_filter callback).
 *
 * @param string $type A comment type.
 * @return bool
 */
function keel_defaults_is_visible_comment_type( $type ) {
	return ! keel_defaults_is_hidden_comment_type( $type );
}

/**
 * Let core's personal data exporter and eraser see stored comments.
 *
 * Both of core's comment callbacks find a person's comments with an untyped
 * get_comments( array( 'author_email' => ... ) ), which
 * keel_defaults_empty_comment_queries() answers as empty. With comments off,
 * an export request then left out every comment the person had written, and
 * an erase request reported nothing to remove and left their name, email and
 * IP address in place. Turning comments off hides them from visitors; it must
 * not hide them from the site owner answering a privacy request.
 *
 * Only core's own callbacks are wrapped, and only while each one runs.
 *
 * @param array $callbacks Registered exporters or erasers, keyed by ID.
 * @return array
 */
function keel_defaults_privacy_comment_callbacks( $callbacks ) {
	if ( ! is_array( $callbacks ) || ! isset( $callbacks['wordpress-comments']['callback'] ) ) {
		return $callbacks;
	}

	$wrappers = array(
		'wp_comments_personal_data_exporter' => 'keel_defaults_export_comment_personal_data',
		'wp_comments_personal_data_eraser'   => 'keel_defaults_erase_comment_personal_data',
	);
	$callback = $callbacks['wordpress-comments']['callback'];

	if ( is_string( $callback ) && isset( $wrappers[ $callback ] ) ) {
		$callbacks['wordpress-comments']['callback'] = $wrappers[ $callback ];
	}

	return $callbacks;
}

/**
 * Run a core personal data callback with the comment query filter stood down.
 *
 * @param callable $callback      Core's exporter or eraser.
 * @param string   $email_address The requester's email address.
 * @param int      $page          Page of results.
 * @return array
 */
function keel_defaults_run_privacy_comment_callback( $callback, $email_address, $page ) {
	$GLOBALS['keel_defaults_privacy_comment_request'] = true;

	try {
		return call_user_func( $callback, $email_address, $page );
	} finally {
		unset( $GLOBALS['keel_defaults_privacy_comment_request'] );
	}
}

/**
 * Core's comment exporter, run so it can find stored comments.
 *
 * @param string $email_address The requester's email address.
 * @param int    $page          Page of results.
 * @return array
 */
function keel_defaults_export_comment_personal_data( $email_address, $page = 1 ) {
	return keel_defaults_run_privacy_comment_callback( 'wp_comments_personal_data_exporter', $email_address, $page );
}

/**
 * Core's comment eraser, run so it can find stored comments.
 *
 * @param string $email_address The requester's email address.
 * @param int    $page          Page of results.
 * @return array
 */
function keel_defaults_erase_comment_personal_data( $email_address, $page = 1 ) {
	return keel_defaults_run_privacy_comment_callback( 'wp_comments_personal_data_eraser', $email_address, $page );
}

/**
 * Hide disallowed comment types from the REST single-item route.
 *
 * The comments_pre_query filter covers WP_Comment_Query, every listing path —
 * but not this one. WP_REST_Comments_Controller::get_comment() calls core's
 * get_comment(), which goes through WP_Comment::get_instance() straight to the
 * row. No query object is built, so the filter that empties comment queries is
 * never consulted, and /wp/v2/comments/123 returned a comment on a site whose
 * comments are switched off.
 *
 * That mattered more than the usual missed hook: "disabling something means it
 * is actually disabled" is the claim this plugin leads with, and this was a
 * documented route where it was not true.
 *
 * Scoped to REST rather than filtering get_comment() globally. The admin,
 * wp_notify_postauthor(), and every other caller still get real comments; only
 * the public API is answered according to the policy. Type-aware for the same
 * reason the query filter is: only visitor types are hidden. A Note reaction or
 * an order note is left to the controller's own permission checks; before
 * 0.13.0 hiding a new reaction here made the create request end in a fatal.
 *
 * @param WP_Comment|null $comment The comment, or null.
 * @return WP_Comment|null
 */
function keel_defaults_hide_rest_comment( $comment ) {
	if ( ! is_object( $comment ) || ! isset( $comment->comment_type ) ) {
		return $comment;
	}

	/*
	 * wp_is_rest_endpoint() (core, 6.5+) covers a served REST request and an
	 * internal rest_do_request() dispatch alike. Keel supports 6.4, which lacks
	 * it, so fall back to the REST_REQUEST constant rest_api_loaded() defines.
	 *
	 * This used to ask a REST-request helper that WordPress does not define,
	 * behind function_exists(), so the guard never fired on any real site.
	 */
	$is_rest = function_exists( 'wp_is_rest_endpoint' )
		? wp_is_rest_endpoint()
		: ( defined( 'REST_REQUEST' ) && REST_REQUEST );

	if ( ! $is_rest ) {
		return $comment;
	}

	$type = '' === (string) $comment->comment_type ? 'comment' : (string) $comment->comment_type;

	if ( keel_defaults_is_hidden_comment_type( $type ) ) {
		// The controller turns an empty comment into its own 404, which is the
		// honest answer: on this site that route has nothing to return.
		return null;
	}

	/*
	 * Core's own comments route serves comments, Notes and reactions. Another
	 * plugin's private type (a WooCommerce order note) is not its to serve:
	 * that plugin answers it on its own routes, behind its own checks, and up
	 * to 0.12.1 this route refused it. Keep it refused here, and leave it
	 * readable to the plugin's own routes (/wc/v3/orders/N/notes/ID reads the
	 * note through get_comment() during REST too).
	 */
	$core_types = array_map( 'keel_defaults_normalize_comment_type', array_merge( array( 'note', 'reaction' ), keel_defaults_allowed_comment_types() ) );

	if ( keel_defaults_in_core_comments_route() && ! in_array( keel_defaults_normalize_comment_type( $type ), $core_types, true ) ) {
		return null;
	}

	return $comment;
}

/**
 * Note which REST route is running, so get_comment can tell core's comments route.
 *
 * Hooked to rest_request_before_callbacks, which fires before both the
 * permission check and the callback, so both read the comment the same way.
 * A stack, because one request can dispatch another with rest_do_request().
 *
 * @param mixed            $response Response so far, passed through.
 * @param array            $handler  Route handler.
 * @param \WP_REST_Request $request  The request.
 * @return mixed
 */
function keel_defaults_push_rest_route( $response, $handler, $request ) {
	$GLOBALS['keel_defaults_rest_routes'][] = is_object( $request ) && method_exists( $request, 'get_route' ) ? (string) $request->get_route() : '';
	return $response;
}

/**
 * Forget the route keel_defaults_push_rest_route() noted, once its callbacks are done.
 *
 * @param mixed $response Response, passed through.
 * @return mixed
 */
function keel_defaults_pop_rest_route( $response ) {
	if ( ! empty( $GLOBALS['keel_defaults_rest_routes'] ) ) {
		array_pop( $GLOBALS['keel_defaults_rest_routes'] );
	}
	return $response;
}

/**
 * Whether the innermost running REST route is core's /wp/v2/comments.
 *
 * @return bool
 */
function keel_defaults_in_core_comments_route() {
	if ( empty( $GLOBALS['keel_defaults_rest_routes'] ) ) {
		return false;
	}

	// The REST server matches routes case-insensitively, so /wp/v2/COMMENTS
	// reaches the same controller.
	$route = strtolower( (string) end( $GLOBALS['keel_defaults_rest_routes'] ) );

	return '/wp/v2/comments' === $route || 0 === strpos( $route, '/wp/v2/comments/' );
}

/**
 * Refuse a comment submitted while comments are disabled.
 *
 * `comments_open` decides whether core accepts a comment, and it is a filter
 * like any other: a plugin answering it later than Keel wins. Measured
 * 2026-10-24 with a fixture returning `__return_true` at priority 99, the form
 * stayed hidden (Keel's render_block filter) but a POST to
 * wp-comments-post.php was accepted and the comment was stored. Keel reported
 * the divergence and did not prevent it, on a site whose setting says
 * comments are off.
 *
 * `pre_comment_approved` is the last word on every path that creates a
 * comment through core: the form handler, the REST controller, XML-RPC and
 * pingbacks all pass through wp_allow_comment(). Returning a WP_Error there
 * makes each refuse it in its own way (a 403 page, a REST error, a pingback
 * fault). Types this setting does not hide, such as Notes, their reactions
 * and order notes, are let through, as everywhere else.
 *
 * Code that calls wp_insert_comment() directly is not covered and is not meant
 * to be: that is a plugin storing a row on purpose, not a visitor commenting.
 *
 * @param int|string|WP_Error $approved    The approval status so far.
 * @param array               $commentdata The comment being submitted.
 * @return int|string|WP_Error
 */
function keel_defaults_refuse_closed_comment( $approved, $commentdata ) {
	$type = is_array( $commentdata ) && isset( $commentdata['comment_type'] ) ? (string) $commentdata['comment_type'] : '';
	$type = '' === $type ? 'comment' : $type;

	if ( ! keel_defaults_is_hidden_comment_type( $type ) ) {
		return $approved;
	}

	/*
	 * Same code and status core uses for a closed post, so callers that already
	 * handle that refusal handle this one. The two callers read the status in
	 * different shapes: wp-comments-post.php casts the error data to an int,
	 * and the REST server reads data['status'] (a bare 403 there answers 500).
	 */
	$is_rest = function_exists( 'wp_is_rest_endpoint' )
		? wp_is_rest_endpoint()
		: ( defined( 'REST_REQUEST' ) && REST_REQUEST );

	return new WP_Error(
		'comment_closed',
		__( 'Comments are closed on this site.', 'keel-defaults' ),
		$is_rest ? array( 'status' => 403 ) : 403
	);
}

/**
 * Comment blocks removed from the inserter while comments are disabled.
 *
 * @return string[]
 */
function keel_defaults_comment_blocks() {
	return (array) apply_filters(
		'keel_comment_blocks',
		array(
			'core/comment-author-name',
			'core/comment-content',
			'core/comment-date',
			'core/comment-edit-link',
			'core/comment-reply-link',
			'core/comment-template',
			'core/comments',
			'core/comments-pagination',
			'core/comments-pagination-next',
			'core/comments-pagination-numbers',
			'core/comments-pagination-previous',
			'core/comments-title',
			'core/latest-comments',
			'core/post-comments',
			'core/post-comments-count',
			'core/post-comments-form',
			'core/post-comments-link',
		)
	);
}

/**
 * Stop the comment blocks rendering on the front end while comments are disabled.
 *
 * The inserter filter, keel_defaults_remove_comment_blocks(), only decides what
 * an editor can add next. A block theme ships the comment blocks inside its
 * single/post templates already, so on its own that filter leaves every post
 * printing a "Comments" heading above an empty block wrapper — the site reads as
 * broken rather than as one that deliberately has no comments.
 *
 * Returning an empty string rather than unregistering the block types keeps this
 * reversible: the blocks stay registered, the template markup is untouched, and
 * turning the default off brings the whole thing back.
 *
 * @param string $block_content Rendered block markup.
 * @param array  $block         Parsed block, including its blockName.
 * @return string
 */
function keel_defaults_suppress_comment_blocks( $block_content, $block ) {
	if ( ! isset( $block['blockName'] ) ) {
		return $block_content;
	}

	if ( in_array( $block['blockName'], keel_defaults_comment_blocks(), true ) ) {
		return '';
	}

	return $block_content;
}

/**
 * Close the Comments admin screen while comments are disabled.
 *
 * Removing the menu item only hides the link. edit-comments.php still opens
 * for anyone who types the URL, and lists every stored comment. Send it to
 * the dashboard, as Agency Experience does.
 *
 * Every request is sent away, whatever `comment_type` it names. The screen
 * runs its bulk actions before it builds the filtered list, and Empty Spam
 * and Empty Trash select rows by status alone, so a list opened for one
 * visible type could still change or delete hidden comments. Core also
 * ignores some type values (`note`, `reaction`) and lists every type for
 * them. Notes and WooCommerce order notes have screens of their own.
 *
 * @return void
 */
function keel_defaults_close_comments_screen() {
	global $pagenow;

	if ( 'edit-comments.php' !== $pagenow ) {
		return;
	}

	wp_safe_redirect( admin_url() );
	exit;
}

/**
 * Close the Edit Comment screen for the comment types "comments off" hides.
 *
 * The comment.php screen opens by URL even with the menu gone, and shows the
 * stored comment. Every single-comment action there (edit, the approve, spam, trash
 * and delete confirmations, and saving an edit) names its comment as `c` or
 * `comment_ID`, so the type check covers all of them.
 *
 * Only hidden types are refused. A Note, or another type the setting leaves
 * alone, keeps its Edit screen; refusing every type, as Turn Comments Off does,
 * breaks those links for plugins that rely on them.
 *
 * @return void
 */
function keel_defaults_close_edit_comment_screen() {
	global $pagenow;

	if ( 'comment.php' !== $pagenow ) {
		return;
	}

	/*
	 * Check the comment core will act on. Resolve the action as
	 * wp-admin/comment.php does first: a posted `deletecomment` makes it
	 * `deletecomment`, `cdc` and `mac` become `delete` and `approve`, and
	 * `dt=spam` or `dt=trash` in the query makes it `spam` or `trash`. Then
	 * saving an edit (`editedcomment`) reads only the posted `comment_ID`, and
	 * every other action reads `c`. Reading the other one would refuse a
	 * Note's save because of an unrelated ID in `c`, or let a hidden comment
	 * through.
	 *
	 * An ID that is present but not a single value (`c[]=5`) is refused:
	 * core's absint() turns any non-empty array into comment 1.
	 */
	// phpcs:disable WordPress.Security.NonceVerification -- Only reads the action and ID to decide whether to refuse; core checks the nonce for any change.
	$action = isset( $_REQUEST['action'] ) && is_scalar( $_REQUEST['action'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['action'] ) ) : '';

	if ( isset( $_POST['deletecomment'] ) ) {
		$action = 'deletecomment';
	}

	if ( 'cdc' === $action ) {
		$action = 'delete';
	} elseif ( 'mac' === $action ) {
		$action = 'approve';
	}

	$dt = isset( $_GET['dt'] ) && is_string( $_GET['dt'] ) ? wp_unslash( $_GET['dt'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared strictly with 'spam' and 'trash', as core compares it.

	if ( 'spam' === $dt || 'trash' === $dt ) {
		$action = $dt;
	}

	$field  = 'editedcomment' === $action ? 'comment_ID' : 'c';
	$source = 'editedcomment' === $action ? $_POST : $_REQUEST;
	$raw    = isset( $source[ $field ] ) ? $source[ $field ] : null;
	// phpcs:enable WordPress.Security.NonceVerification

	if ( null !== $raw && ! is_scalar( $raw ) ) {
		wp_die(
			esc_html__( 'Comments are closed on this site.', 'keel-defaults' ),
			'',
			array( 'response' => 403 )
		);
	}

	$id = null !== $raw ? absint( $raw ) : 0;

	$comment = $id ? get_comment( $id ) : null;
	$hidden  = $comment instanceof WP_Comment && keel_defaults_is_hidden_comment_type( $comment->comment_type );

	if ( ! $hidden ) {
		return;
	}

	wp_die(
		esc_html__( 'Comments are closed on this site.', 'keel-defaults' ),
		'',
		array( 'response' => 403 )
	);
}

/**
 * Refuse the admin-ajax comment actions for the types "comments off" hides.
 *
 * Closing the Comments and Edit Comment screens leaves core's admin-ajax
 * handlers, which those screens call but which answer any signed-in user
 * who has the comment's capability and nonce:
 *
 * - `replyto-comment` approves a pending parent (`approve_parent`) before
 *   the reply itself is refused, so a reply is refused when its parent or
 *   its own type is hidden;
 * - `edit-comment` (Quick Edit) changes the text, author or status;
 * - `dim-comment` and `delete-comment` approve, unapprove, spam, trash,
 *   restore or delete;
 * - WooCommerce's `woocommerce_delete_order_note` permanently deletes any
 *   comment ID it is given, whatever its type.
 *
 * `get-comments` (the post's Comments meta box) is left alone: core still
 * shows that box for a post with a stored comment count, and the comment
 * query filter already drops hidden types from it while keeping allowed ones.
 *
 * Each ID is read the way core reads it, so the comment checked is the one
 * core acts on. A reply's parent counts only when it is on the same post, as
 * core (7.2) discards a parent from another post and never approves one. A
 * Note, a reaction, an order note or another type the setting leaves alone
 * keeps working.
 *
 * @return void
 */
function keel_defaults_close_comment_ajax() {
	if ( ! wp_doing_ajax() ) {
		return;
	}

	// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Only reads the action and IDs, cast as core casts them, to decide whether to refuse; core checks the nonce for any change.
	$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? $_REQUEST['action'] : '';
	$hidden = false;

	switch ( $action ) {
		case 'delete-comment':
		case 'dim-comment':
			$hidden = keel_defaults_comment_id_is_hidden( isset( $_POST['id'] ) ? (int) $_POST['id'] : 0 );
			break;

		case 'edit-comment':
			$hidden = keel_defaults_comment_id_is_hidden( isset( $_POST['comment_ID'] ) ? (int) $_POST['comment_ID'] : 0 );
			break;

		case 'woocommerce_delete_order_note':
			$hidden = keel_defaults_comment_id_is_hidden( isset( $_POST['note_id'] ) ? (int) $_POST['note_id'] : 0 );
			break;

		case 'replyto-comment':
			$type    = isset( $_POST['comment_type'] ) ? $_POST['comment_type'] : 'comment';
			$post_id = isset( $_POST['comment_post_ID'] ) ? (int) $_POST['comment_post_ID'] : 0;
			$parent  = isset( $_POST['comment_ID'] ) ? get_comment( absint( $_POST['comment_ID'] ) ) : null;
			$hidden  = ! is_string( $type )
				|| keel_defaults_is_hidden_comment_type( $type )
				|| ( $parent instanceof WP_Comment
					&& (int) $parent->comment_post_ID === $post_id
					&& keel_defaults_is_hidden_comment_type( $parent->comment_type ) );
			break;
	}
	// phpcs:enable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput

	if ( $hidden ) {
		wp_die( -1, 403 );
	}
}

/**
 * Whether a stored comment exists and is of a type "comments off" hides.
 *
 * @param int $id Comment ID, as the caller's handler reads it.
 * @return bool
 */
function keel_defaults_comment_id_is_hidden( $id ) {
	$comment = $id > 0 ? get_comment( $id ) : null;

	return $comment instanceof WP_Comment && keel_defaults_is_hidden_comment_type( $comment->comment_type );
}

/**
 * Skip the classic Recent Comments widget while comments are disabled.
 *
 * Its query finds nothing, so it would print a heading over an empty list.
 * The widget stays registered rather than unregistered: an unregistered
 * widget's sidebar placement can be dropped when WordPress reconciles
 * sidebars (the block widget editor does this on load), so turning comments
 * back on would leave it under Inactive Widgets.
 *
 * @param array|false $instance Widget settings, or false to skip it.
 * @param WP_Widget   $widget   The widget being displayed.
 * @return array|false
 */
function keel_defaults_skip_recent_comments_widget( $instance, $widget ) {
	if ( $widget instanceof WP_Widget_Recent_Comments ) {
		return false;
	}

	return $instance;
}

/**
 * Answer comment feed requests with a 404 while comments are disabled.
 *
 * Removing the <link rel="alternate"> markup only stops the feed being
 * advertised; /comments/feed/ and <post>/feed/ keep answering 200 for anyone who
 * types the URL. Because comment queries are already short-circuited the feed
 * comes back empty, which is arguably worse than either extreme: a live,
 * crawlable endpoint that exists solely to say nothing.
 *
 * Core's set_404() clears the other query flags but deliberately restores
 * is_feed afterwards. Keel clears it explicitly so the template loader stops
 * routing to do_feed() and renders the theme's 404 instead. That ordering is why
 * this runs before the flags are read, and why is_comment_feed() has to be tested
 * first.
 *
 * redirect_canonical() has to go with it. It does not bail on a 404 — it calls
 * redirect_guess_404_permalink() and, on a query this one has just emptied,
 * answers /post-name/feed/ with a 301 to /post-name/feed/feed/. Leaving it in
 * place turns a clean 404 into a redirect to a URL that never existed.
 *
 * @return void
 */
function keel_defaults_block_comment_feeds() {
	if ( ! is_comment_feed() ) {
		return;
	}

	global $wp_query;

	if ( $wp_query instanceof WP_Query ) {
		$wp_query->set_404();
		$wp_query->is_feed = false;
	}

	remove_action( 'template_redirect', 'redirect_canonical' );

	status_header( 404 );
	if ( ! headers_sent() ) {
		header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
	}
	nocache_headers();
}

/**
 * Answer an author-feed request with a real 404 while author archives are off.
 *
 * WordPress marks `/author/{slug}/feed/` as both an author query and a feed.
 * Keel's existing `is_author()` redirect therefore already closed it with the
 * same 301 used for the HTML archive. A feed is not a useful redirect target,
 * though: it is a machine endpoint mirroring a public surface the site disabled.
 * Return 404 explicitly before the archive redirect runs.
 *
 * @return void
 */
function keel_defaults_block_author_feeds() {
	if ( ! is_author() || ! is_feed() ) {
		return;
	}

	global $wp_query;

	if ( $wp_query instanceof WP_Query ) {
		$wp_query->set_404();
		// WP_Query::set_404() preserves the feed flag; the 404 template needs it off.
		$wp_query->is_feed = false;
		keel_defaults_forget_queried_author( $wp_query );
	}

	remove_action( 'template_redirect', 'redirect_canonical' );

	status_header( 404 );
	if ( ! headers_sent() ) {
		header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
	}
	nocache_headers();
}

/**
 * Answer a disabled author archive with a plain 404.
 *
 * The name is kept from when this redirected to the home page; hooks and
 * checks refer to it. A redirect home for a page that does not exist is a soft
 * 404, so every author request now gets a real one: `/?author=N`,
 * `/author/{slug}/` and `?author_name=`, for real and unknown authors alike.
 * `is_author()` is true only for a real author, so the request's own query
 * variables are read too; otherwise an unknown author would get core's answer
 * and a real one Keel's, which tells them apart.
 *
 * Author feeds are converted to a 404 at priority 9 by
 * keel_defaults_block_author_feeds(), whose `set_404()` call clears the author
 * flag before this callback runs.
 *
 * @return void
 */
function keel_defaults_redirect_author_archive() {
	if ( ! is_author() && ! keel_defaults_is_author_request() ) {
		return;
	}

	global $wp_query;

	if ( $wp_query instanceof WP_Query ) {
		$wp_query->set_404();
		keel_defaults_forget_queried_author( $wp_query );
	}

	// Canonical guessing would otherwise redirect /?author=N to the nicename.
	remove_action( 'template_redirect', 'redirect_canonical' );

	status_header( 404 );
	nocache_headers();
}

/**
 * Answer an author archive with nothing published with a plain 404.
 *
 * Runs while author archives are public. Core gives an unknown `?author=N` a
 * 404 but an author with no published posts an empty archive with a 200, and
 * `?author=N` for that author a redirect to the nicename, so the answer told
 * real accounts from unknown ones. An unknown `/author/{slug}/` gets the same
 * 404 instead of core's list of every post. Feeds and paged URLs are included. An
 * author with published posts keeps core's archive and canonical redirect.
 *
 * @return void
 */
function keel_defaults_404_empty_author_archive() {
	global $wp_query;

	if ( ! is_author() || ! $wp_query instanceof WP_Query ) {
		return;
	}

	// An unknown /author/{slug}/ lists every post instead of no author's.
	if ( $wp_query->have_posts() && get_queried_object() instanceof WP_User ) {
		return;
	}

	$wp_query->set_404();
	// WP_Query::set_404() preserves the feed flag; the 404 template needs it off.
	$wp_query->is_feed = false;
	keel_defaults_forget_queried_author( $wp_query );

	remove_action( 'template_redirect', 'redirect_canonical' );

	status_header( 404 );
	if ( ! headers_sent() ) {
		header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
	}
	nocache_headers();
}

/**
 * Drop the queried author from a query that has just been set to 404.
 *
 * `WP_Query::set_404()` keeps the queried object. Left in place, a real
 * author's ID marks a page with the same ID as current in navigation blocks,
 * so a real author's 404 page would differ from an unknown author's.
 *
 * @param WP_Query $query The main query.
 * @return void
 */
function keel_defaults_forget_queried_author( $query ) {
	$query->queried_object    = null;
	$query->queried_object_id = null;

	// set_404() keeps the found posts too. A theme without 404.php falls back
	// to index.php, whose Loop would still list the author's posts.
	$query->posts         = array();
	$query->post          = null;
	$query->post_count    = 0;
	$query->found_posts   = 0;
	$query->max_num_pages = 0;
	$query->current_post  = -1;
	$GLOBALS['post']      = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
}

/**
 * Whether the main request asked for an author archive, existing or not.
 *
 * Reads the parsed query variables (`?author=N`, `/author/{slug}/`). Feeds are
 * left out: keel_defaults_block_author_feeds() answers them.
 *
 * @return bool
 */
function keel_defaults_is_author_request() {
	global $wp;

	if ( ! $wp instanceof WP || ! is_array( $wp->query_vars ) || ! empty( $wp->query_vars['feed'] ) ) {
		return false;
	}

	foreach ( array( 'author', 'author_name' ) as $var ) {
		if ( isset( $wp->query_vars[ $var ] ) && ( ! is_scalar( $wp->query_vars[ $var ] ) || '' !== (string) $wp->query_vars[ $var ] ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Record whether the rewrite rules being generated include the random block.
 *
 * Core builds the `/random/` rules only when rewrite rules are generated, and
 * saves them. Whether they belong there can change afterwards: this site's
 * setting, a network policy that sets or lifts it, a configuration constant,
 * another plugin answering the same filter, or a database restored from
 * elsewhere. Remembering what the saved rules were built under lets
 * keel_defaults_check_random_rules() notice every one of those on the next
 * request, on each site of a network, without watching any of them.
 *
 * Runs on `rewrite_rules_array`, which fires only while rules are generated.
 * The option is written only when the answer changes.
 *
 * @param mixed $rules Generated rewrite rules, returned unchanged.
 * @return mixed
 */
function keel_defaults_note_random_rules( $rules ) {
	$state = wp_is_random_content_redirect_enabled() ? 'on' : 'off';

	if ( get_option( 'keel_random_rules_state' ) !== $state ) {
		update_option( 'keel_random_rules_state', $state, true );
	}

	return $rules;
}

/**
 * Rebuild the saved rewrite rules when they disagree with the random setting.
 *
 * Saved while the redirects were on and kept after they were turned off, the
 * rules still match `/random/`; core then ignores the `random` variable they
 * set and renders the blog home with a 200. Saved while the redirects were off
 * and kept after they were turned back on, `/random/` is a 404. Deleting the
 * saved rules is WordPress's own soft flush: the request that parses the URL
 * rebuilds them, so this request already gets the right answer.
 *
 * Runs late on `init`, after every plugin has answered the filter. A site
 * without saved rules (plain permalinks) has nothing to rebuild, which also
 * keeps it from deleting an empty option on every request.
 *
 * @return void
 */
function keel_defaults_check_random_rules() {
	if ( ! get_option( 'rewrite_rules' ) ) {
		return;
	}

	$state = wp_is_random_content_redirect_enabled() ? 'on' : 'off';

	if ( get_option( 'keel_random_rules_state' ) !== $state ) {
		delete_option( 'rewrite_rules' );
	}
}

/**
 * Find no post for a random redirect scoped to an author.
 *
 * With nothing selected, core answers 404 for every author, real or not, so the
 * response no longer says which author slugs or IDs exist.
 *
 * @param \WP_Query $query Query being prepared.
 * @return void
 */
function keel_defaults_block_random_author( $query ) {
	if ( ! $query instanceof WP_Query || ! $query->is_author() || ! function_exists( 'wp_is_random_content_query' ) ) {
		return;
	}

	if ( wp_is_random_content_query( $query ) ) {
		$query->set( 'post__in', array( 0 ) );
	}
}

/**
 * Drop the comment blocks from the editor while comments are disabled.
 *
 * Offering a Comments block on a site with comments off produces a block that
 * renders nothing, which reads as a broken theme rather than a deliberate
 * setting.
 *
 * The two edge cases in the incoming value are the whole difficulty:
 *
 * - `false` means another filter has already disallowed every block. Expanding
 *   it to "all registered blocks minus comments" would re-enable everything that
 *   filter just turned off, so it is returned untouched.
 * - `array()` is also a deny-all — WordPress treats an empty list the same as
 *   `false` — so it must not be expanded either. The loop below returns it
 *   unchanged, which is correct by construction.
 *
 * @param bool|string[] $allowed_block_types Allowed block types, or true/false.
 * @return bool|string[]
 */
function keel_defaults_remove_comment_blocks( $allowed_block_types ) {
	if ( false === $allowed_block_types ) {
		return false;
	}

	// Expand to every registered block only when the value is not already an
	// explicit list (true, or something unexpected).
	if ( ! is_array( $allowed_block_types ) ) {
		if ( ! class_exists( 'WP_Block_Type_Registry' ) ) {
			return $allowed_block_types;
		}

		$allowed_block_types = array_keys( WP_Block_Type_Registry::get_instance()->get_all_registered() );
	}

	$disallowed = keel_defaults_comment_blocks();
	$filtered   = array();

	foreach ( $allowed_block_types as $block ) {
		if ( ! in_array( $block, $disallowed, true ) ) {
			$filtered[] = $block;
		}
	}

	return $filtered;
}

/**
 * Drop the emoji plugin from the TinyMCE plugin list.
 *
 * Core registers `wpemoji` for the classic editor separately from the front-end
 * and admin-head emoji output, so removing those actions leaves this one
 * loading. Anything that is not an array is replaced rather than filtered: the
 * filter contract is a list, and a plugin returning something else has already
 * broken it.
 *
 * @param mixed $plugins TinyMCE plugin list.
 * @return array
 */
function keel_defaults_remove_emoji_tinymce_plugin( $plugins ) {
	return is_array( $plugins ) ? array_values( array_diff( $plugins, array( 'wpemoji' ) ) ) : array();
}

/**
 * Remove author identity from oEmbed responses.
 *
 * `oembed/1.0/embed` returns `author_name` and `author_url` for every post, and
 * the URL carries the account's nicename. Redirecting `/author/` archives does
 * nothing about it, so a site that had hidden its authors was still handing out
 * login names through a route nobody thinks of as a user endpoint.
 *
 * Measured on a live install before the fix: with `disable_author_archives` on
 * and `/author/admin/` answering 301, oEmbed still returned `admin` and
 * `http://example.test/author/admin/`.
 *
 * The rest of the response — title, provider, and the embed markup — is left
 * alone, so embeds on other sites keep working.
 *
 * @param mixed $data oEmbed response data.
 * @return mixed
 */
function keel_defaults_strip_oembed_author( $data ) {
	if ( ! is_array( $data ) ) {
		return $data;
	}

	unset( $data['author_name'], $data['author_url'] );

	return $data;
}

/**
 * Drop core's users sitemap when author archives are hidden.
 *
 * `wp-sitemap-users-1.xml` lists every author's archive URL by nicename. With
 * the archives redirected those URLs go nowhere, but the sitemap is still a
 * published list of account names — an enumeration source by construction, and
 * one that search engines are explicitly invited to read.
 *
 * Removing the provider is the whole fix; the rest of the sitemap index is
 * untouched, so posts and pages stay listed.
 *
 * @param mixed  $provider Sitemap provider instance, or false.
 * @param string $name     Provider name.
 * @return mixed
 */
function keel_defaults_drop_users_sitemap( $provider, $name ) {
	return ( 'users' === $name ) ? false : $provider;
}

/**
 * Keep protected search results only when the current visitor has access.
 *
 * Core excludes passwords from anonymous searches, but its read_post capability
 * accepts any published post for a Subscriber. edit_post is the per-object
 * editorial capability; post_password_required also honors cookies and plugin
 * access filters. Never infer access from a role or the post's author ID alone.
 *
 * Inspect only protected rows matching the existing joins/where/grouping, before
 * LIMIT. Adding the allowlist to SQL keeps counts, pagination and ID-only queries
 * correct, and makes WordPress's query-cache key reflect the visible result set.
 * The extra read is limited to logged-in searches, not ordinary page requests.
 *
 * @param array     $clauses WordPress query clauses.
 * @param \WP_Query $query   Current query, including secondary search queries.
 * @return array
 */
function keel_defaults_protect_search( $clauses, $query ) {
	if ( ! $query->is_search() || $query->is_admin ) {
		return $clauses;
	}

	global $wpdb;

	$allowed = array();
	if ( is_user_logged_in() ) {
		// These are WordPress's already-built clauses, not request parameters.
		$sql = "SELECT DISTINCT {$wpdb->posts}.* FROM {$wpdb->posts} {$clauses['join']} WHERE 1=1 {$clauses['where']} AND {$wpdb->posts}.post_password <> ''";
		if ( '' !== $clauses['groupby'] ) {
			$sql .= ' GROUP BY ' . $clauses['groupby'];
		}

		// No persistent allowlist: capability/password filters can change within a request.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- trusted WP_Query clauses; dynamic access must be checked before pagination.
		$protected = $wpdb->get_results( $sql );
		if ( is_array( $protected ) ) {
			// Prime in bulk so per-object capability resolution does not fetch each post.
			update_post_cache( $protected );
			foreach ( $protected as $post ) {
				if ( current_user_can( 'edit_post', (int) $post->ID ) || ! post_password_required( $post ) ) {
					$allowed[] = (int) $post->ID;
				}
			}
		}
	}

	$condition = "{$wpdb->posts}.post_password = ''";
	if ( $allowed ) {
		// IDs come from database rows and are cast to integers above.
		$condition .= " OR {$wpdb->posts}.ID IN (" . implode( ',', $allowed ) . ')';
	}
	$clauses['where'] .= ' AND (' . $condition . ')';

	return $clauses;
}
