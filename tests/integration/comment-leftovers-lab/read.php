<?php
/**
 * Print, as JSON, what the database and the in-process renderers say now.
 *
 * Run with `wp eval-file read.php <post> <comment> <note> <marker> [<id>,...]`. Reads
 * with plain SQL so no plugin filter can hide a row, then renders the two
 * comment blocks (core/post-comments-count and -link, @since 6.9.0) and the classic Recent Comments widget as a signed-out visitor.
 *
 * @package keel-defaults
 */

// phpcs:disable -- lab script, never shipped.

global $wpdb;
list( $post, $comment, $note, $marker ) = array( (int) $args[0], (int) $args[1], (int) $args[2], (string) $args[3] );

$row = static function ( $id ) use ( $wpdb ) {
	return $wpdb->get_row( $wpdb->prepare( "SELECT comment_content, comment_approved FROM {$wpdb->comments} WHERE comment_ID = %d", $id ), ARRAY_A );
};

$out = array(
	'comment_row' => $row( $comment ),
	'note_row'    => $row( $note ),
	'rows'        => array(),
	'replies'     => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_content LIKE %s", '%reply-' . $wpdb->esc_like( $marker ) . '%' ) ),
);

foreach ( array_filter( array_map( 'intval', explode( ',', (string) ( $args[4] ?? '' ) ) ) ) as $id ) {
	$out['rows'][ $id ] = $row( $id ); // null when the row is gone.
}

wp_set_current_user( 0 );
$GLOBALS['post'] = get_post( $post );
setup_postdata( $GLOBALS['post'] );
$registry = WP_Block_Type_Registry::get_instance();
foreach ( array( 'post-comments-count', 'post-comments-link' ) as $b ) {
	$name = "core/$b";
	// Both blocks are @since 6.9.0 in core; only a core that lacks one is n/a.
	if ( ! $registry->is_registered( $name ) && ! file_exists( ABSPATH . WPINC . "/blocks/$b/block.json" ) ) {
		$out[ "block_$b" ] = 'n/a';
		continue;
	}
	$html                = do_blocks( "<!-- wp:$b /-->" );
	$out[ "block_$b" ]   = array( 'text' => trim( wp_strip_all_tags( $html ) ), 'has_link' => false !== strpos( $html, '#comments' ) || false !== strpos( $html, '#respond' ) );
}

wp_set_current_user( 1 );
$ctx     = new WP_Block_Editor_Context( array( 'post' => get_post( $post ) ) );
$allowed = get_allowed_block_types( $ctx );
foreach ( array( 'core/post-comments-count', 'core/post-comments-link' ) as $name ) {
	$offered = $registry->is_registered( $name ) && ( true === $allowed || ( is_array( $allowed ) && in_array( $name, $allowed, true ) ) );
	$out[ 'offered_' . $name ] = $offered;
}
wp_set_current_user( 0 );

global $wp_widget_factory;
if ( isset( $wp_widget_factory->widgets['WP_Widget_Recent_Comments'] ) ) {
	ob_start();
	the_widget( 'WP_Widget_Recent_Comments', array( 'title' => 'Recent Comments' ), array( 'before_title' => '<h2>', 'after_title' => '</h2>' ) );
	$out['widget_text'] = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( ob_get_clean() ) ) );
} else {
	$out['widget_text'] = '';
	$out['widget_unregistered'] = true;
}

echo wp_json_encode( $out ) . "\n";
