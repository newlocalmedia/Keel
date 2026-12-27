<?php
/**
 * The lab's other script hosts: cdn (:9998, trusted) and evil (:9999).
 * Both send CORS so a module script fails only for CSP, never for CORS.
 */
// phpcs:ignoreFile -- Lab fixture served by php -S.
header( 'Access-Control-Allow-Origin: *' );
header( 'Content-Type: text/javascript' );
$path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
$map  = array(
	'/lab/a.js'     => "window.LAB_A = 1;\n",
	'/lab/other.js' => "window.LAB_OTHER = 1;\n",
	'/lab/dep.js'   => "export const dep = 1; window.LAB_DEP = 1;\n",
	'/x.js'         => "window.PWNED = 'evil origin ran';\n",
	'/lab/first.js'     => "window.LAB_FIRST = 1;\n",
	'/lab/second.js'    => "window.LAB_SECOND = 1;\n",
	'/lab/discarded.js' => "window.LAB_DISCARDED_SRC = 1;\n",
);
if ( ! isset( $map[ $path ] ) ) {
	http_response_code( 404 );
	exit;
}
echo $map[ $path ];
