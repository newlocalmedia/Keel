<?php
// phpcs:ignoreFile -- Lab fixture: a template that answers plain text (P15).
header( 'Content-Type: text/plain; charset=utf-8' );
echo "plain text answer\n";
wp_print_inline_script_tag( 'window.LAB_TEXT = 1;' );
