<?php
/**
 * Lightweight regression test for the comment teardown.
 *
 * The interesting case is the one that motivated this: core's REST comments
 * controller declares `'type' => array( 'default' => 'comment' )`, so every
 * GET /wp/v2/comments arrives asking for type `comment`. Any implementation
 * that waves `comment`-typed queries through therefore leaves the API exposure
 * open — which is exactly what the upstream implementation this is adapted from
 * does. Notes (type `note`) must keep working regardless.
 *
 * Run: php tests/comments.php
 *
 * @package keel
 */

$GLOBALS['keel_filters'] = array();
$GLOBALS['keel_options'] = array();

function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function register_activation_hook( ...$args ) {}
function register_deactivation_hook( ...$args ) {}
function __( $s, $d = null ) { return $s; }
function esc_html( $s ) { return $s; }
function esc_html__( $s, $d = null ) { return $s; }
function esc_html_e( $s, $d = null ) { echo $s; }
function esc_attr( $s ) { return $s; }
function esc_attr_e( $s, $d = null ) { echo $s; }

/*
 * wp_is_rest_endpoint(), the core function (6.5+). Not wp_is_rest_request():
 * WordPress defines no such function, and the guard was written against it
 * behind function_exists(), so on every real site it silently never fired.
 */
function wp_is_rest_endpoint() { return ! empty( $GLOBALS['keel_is_rest'] ); }
function apply_filters( $hook, $value ) {
	return array_key_exists( $hook, $GLOBALS['keel_filters'] ) ? $GLOBALS['keel_filters'][ $hook ] : $value;
}
function get_option( $key, $default = false ) {
	return array_key_exists( $key, $GLOBALS['keel_options'] ) ? $GLOBALS['keel_options'][ $key ] : $default;
}
define( 'ABSPATH', __DIR__ . '/' );

require __DIR__ . '/stubs/wp-error.php';

require dirname( __DIR__ ) . '/keel.php';

function keel_assert( $cond, $msg ) {
	if ( ! $cond ) {
		fwrite( STDERR, "Assertion failed: {$msg}\n" );
		exit( 1 );
	}
}

/**
 * Stand-in for WP_Comment_Query: only query_vars is consulted.
 *
 * @param array $vars Query vars.
 * @return object
 */
function keel_comment_query( $vars ) {
	$query             = new stdClass();
	$query->query_vars = $vars;
	return $query;
}

// --- allowed types ---
keel_assert( array( 'note' ) === keel_defaults_allowed_comment_types(), 'Notes are allowed through by default.' );
$GLOBALS['keel_filters']['keel_allowed_comment_types'] = array( 'note', 'workflow' );
keel_assert( in_array( 'workflow', keel_defaults_allowed_comment_types(), true ), 'The allowed-type list is filterable.' );
unset( $GLOBALS['keel_filters']['keel_allowed_comment_types'] );

// --- the REST case: type=comment must NOT be waved through ---
$rest_like = keel_comment_query( array( 'type' => 'comment' ) );
keel_assert(
	array() === keel_defaults_empty_comment_queries( null, $rest_like ),
	'A type=comment query is answered empty — this is every GET /wp/v2/comments, since core defaults the type param to "comment".'
);

// --- a plain query, no type at all ---
// It runs, with every visitor type excluded, so the other types an untyped
// query returns (WooCommerce reads a customer's order notes this way) still
// come back. Each excluded type is written out rather than read from the code.
$untyped_query = keel_comment_query( array() );
keel_assert( null === keel_defaults_empty_comment_queries( null, $untyped_query ), 'An untyped comment query runs, narrowed rather than emptied.' );
foreach ( array( 'comment', 'pingback', 'trackback', 'review' ) as $keel_hidden_type ) {
	keel_assert( in_array( $keel_hidden_type, (array) ( $untyped_query->query_vars['type__not_in'] ?? array() ), true ), "An untyped query excludes {$keel_hidden_type}." );
}
foreach ( array( 'note', 'reaction', 'order_note' ) as $keel_kept_type ) {
	keel_assert( ! in_array( $keel_kept_type, (array) $untyped_query->query_vars['type__not_in'], true ), "An untyped query does not exclude {$keel_kept_type}." );
}

$all_query = keel_comment_query( array( 'type' => 'all' ) );
keel_assert( null === keel_defaults_empty_comment_queries( null, $all_query ), 'A type=all query runs, narrowed.' );
keel_assert( in_array( 'comment', (array) ( $all_query->query_vars['type__not_in'] ?? array() ), true ) && in_array( 'pingback', (array) $all_query->query_vars['type__not_in'], true ) && in_array( 'trackback', (array) $all_query->query_vars['type__not_in'], true ), 'A type=all query excludes comments, pingbacks and trackbacks.' );

$own_not_in = keel_comment_query( array( 'type__not_in' => array( 'note' ) ) );
keel_defaults_empty_comment_queries( null, $own_not_in );
keel_assert( in_array( 'note', (array) $own_not_in->query_vars['type__not_in'], true ) && in_array( 'comment', (array) $own_not_in->query_vars['type__not_in'], true ), "An untyped query keeps the caller's own type__not_in and adds the visitor types." );

foreach ( array( 'pings', 'pingback', 'trackback', 'comments', 'review' ) as $keel_hidden_type ) {
	keel_assert( array() === keel_defaults_empty_comment_queries( null, keel_comment_query( array( 'type' => $keel_hidden_type ) ) ), "A type={$keel_hidden_type} query is answered empty." );
}

// --- notes keep working ---
$note_query = keel_comment_query( array( 'type' => 'note' ) );
keel_assert( null === keel_defaults_empty_comment_queries( null, $note_query ), 'A note query runs normally (WordPress 6.9 Notes).' );

$note_in = keel_comment_query( array( 'type__in' => array( 'note' ) ) );
keel_assert( null === keel_defaults_empty_comment_queries( null, $note_in ), 'type__in is honoured as well as type.' );

$mixed = keel_comment_query( array( 'type__in' => array( 'comment', 'note' ) ) );
keel_assert( null === keel_defaults_empty_comment_queries( null, $mixed ), 'A query asking for notes among other types still runs.' );
keel_assert( array( 'note' ) === array_values( (array) $mixed->query_vars['type__in'] ), 'A mixed query runs for its notes only: the comment type is taken out of it.' );

$mixed_type = keel_comment_query( array( 'type' => array( 'pingback', 'reaction' ) ) );
keel_assert( null === keel_defaults_empty_comment_queries( null, $mixed_type ), 'A mixed type array runs.' );
keel_assert( array( 'reaction' ) === array_values( (array) $mixed_type->query_vars['type'] ), 'A mixed type array runs for its reactions only.' );

// --- count queries expect a number ---
$count = keel_comment_query( array( 'count' => true ) );
keel_assert( null === keel_defaults_empty_comment_queries( null, $count ), 'An untyped count query runs, narrowed like the list.' );
keel_assert( in_array( 'comment', (array) ( $count->query_vars['type__not_in'] ?? array() ), true ), 'An untyped count query excludes comments.' );

$typed_count = keel_comment_query(
	array(
		'type'  => 'comment',
		'count' => true,
	)
);
keel_assert( 0 === keel_defaults_empty_comment_queries( null, $typed_count ), 'A type=comment count query is answered with 0.' );

// --- an unusable query object fails closed ---
keel_assert( array() === keel_defaults_empty_comment_queries( null, null ), 'A query object without query vars is answered empty rather than let through.' );

// --- block removal ---
keel_assert( false === keel_defaults_remove_comment_blocks( false ), 'A prior deny-all (false) is preserved, not expanded.' );
keel_assert( array() === keel_defaults_remove_comment_blocks( array() ), 'An empty allowlist is a deliberate deny-all and stays empty.' );

$allowed = keel_defaults_remove_comment_blocks( array( 'core/paragraph', 'core/comments', 'core/latest-comments', 'core/image' ) );
keel_assert( array( 'core/paragraph', 'core/image' ) === array_values( $allowed ), 'Comment blocks are removed from an explicit allowlist; everything else survives.' );

$GLOBALS['keel_filters']['keel_comment_blocks'] = array( 'core/image' );
$custom = keel_defaults_remove_comment_blocks( array( 'core/paragraph', 'core/image' ) );
keel_assert( array( 'core/paragraph' ) === array_values( $custom ), 'The disallowed-block list is filterable.' );
unset( $GLOBALS['keel_filters']['keel_comment_blocks'] );

// true expands from the registry; with no registry available the value passes through.
keel_assert( true === keel_defaults_remove_comment_blocks( true ), 'Without a block registry the value is left alone rather than emptied.' );

/*
 * --- the zero comment count keeps core's string type ---
 *
 * core's get_comments_number() normally returns $post->comment_count, which
 * comes off the database as a *string*. Its own docblock says string|int, and
 * most consumers cast — but not all of them.
 *
 * wp-includes/blocks/comments-title.php does:
 *
 *     $comments_count = get_comments_number();
 *     if ( '0' === $comments_count ) { return; }
 *
 * a strict comparison. Returning int 0 there is not equal to '0', so the block
 * did not take its early return and rendered a comments title on a post Keel
 * had just reported as having no comments. Measured on WordPress 7.1 with a
 * block theme, which is the default.
 *
 * '0' is falsy and casts to 0, so every other core consumer — the (int) casts
 * and the truthiness checks — is unaffected.
 */
keel_assert( '0' === keel_defaults_return_zero(), 'The comment count is the string "0", the type core returns and compares against.' );
keel_assert( 0 === (int) keel_defaults_return_zero(), 'It still casts to int 0 for the consumers that cast.' );
keel_assert( ! keel_defaults_return_zero(), 'And it is still falsy, for the consumers that test truthiness.' );

/*
 * --- the REST single-comment route ---
 *
 * GET /wp/v2/comments/123 reads through get_comment(), not a comment query, so
 * keel_defaults_hide_rest_comment() guards it. It asked wp_is_rest_request(),
 * a function WordPress does not define, behind function_exists(): the check was
 * always false and the route kept serving comments with comments off. Measured
 * on WordPress 7.1 before this change: filter registered, disable_comments on,
 * and the route still answered 200. The registration test in route-coverage.php
 * could not see it, because the filter was registered; it just never did anything.
 */
$rest_comment               = new stdClass();
$rest_comment->comment_type = 'comment';
$untyped                    = new stdClass();
$untyped->comment_type      = '';
$rest_note                  = new stdClass();
$rest_note->comment_type    = 'note';

$GLOBALS['keel_is_rest'] = true;
keel_assert( null === keel_defaults_hide_rest_comment( $rest_comment ), 'A comment read over REST is hidden, so the route answers 404.' );
keel_assert( null === keel_defaults_hide_rest_comment( $untyped ), 'An untyped comment is a comment, and is hidden too.' );
keel_assert( keel_defaults_hide_rest_comment( $rest_note ) === $rest_note, 'A Note is still readable over REST.' );
keel_assert( null === keel_defaults_hide_rest_comment( null ), 'A missing comment passes through untouched.' );

$GLOBALS['keel_is_rest'] = false;
keel_assert( keel_defaults_hide_rest_comment( $rest_comment ) === $rest_comment, 'Outside REST the comment is returned, so admin and notification paths still see it.' );

$keel_content_source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/content.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local source file.
keel_assert( false === strpos( $keel_content_source, 'wp_is_rest_request' ), 'The REST guard does not depend on wp_is_rest_request(), which WordPress does not define.' );

/*
 * --- the write path, when another plugin reopens comments_open ---
 *
 * Measured 2026-10-24: with a fixture answering comments_open with
 * __return_true after Keel, the form stayed hidden but a POST to
 * wp-comments-post.php stored the comment. pre_comment_approved is where every
 * core comment path asks last, so the refusal lives there.
 */
$GLOBALS['keel_is_rest'] = true;
$rest_refused            = keel_defaults_refuse_closed_comment( 1, array( 'comment_type' => 'comment' ) );
keel_assert( array( 'status' => 403 ) === $rest_refused->get_error_data(), 'Over REST the status is data[status], or the server answers 500 instead of 403.' );
$GLOBALS['keel_is_rest'] = false;

$refused = keel_defaults_refuse_closed_comment( 1, array( 'comment_type' => 'comment' ) );
keel_assert( $refused instanceof WP_Error, 'A comment submitted while comments are off is refused, whatever comments_open answered.' );
keel_assert( 'comment_closed' === $refused->code && 403 === $refused->get_error_data(), 'The refusal uses core\'s comment_closed code and a 403, so the form handler and REST answer as for a closed post.' );
keel_assert( keel_defaults_refuse_closed_comment( 1, array( 'comment_type' => '' ) ) instanceof WP_Error, 'An untyped submission is a comment, and is refused too.' );
keel_assert( keel_defaults_refuse_closed_comment( 1, array( 'comment_type' => 'pingback' ) ) instanceof WP_Error, 'A pingback is refused: the same setting closes pings_open.' );
keel_assert( 1 === keel_defaults_refuse_closed_comment( 1, array( 'comment_type' => 'note' ) ), 'A Note keeps its approval, so block-editor Notes still work.' );
keel_assert( keel_defaults_refuse_closed_comment( 0, 'not an array' ) instanceof WP_Error, 'Malformed comment data is treated as a comment, not waved through.' );

echo "comments tests passed.\n";
