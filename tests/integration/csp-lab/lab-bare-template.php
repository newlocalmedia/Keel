<?php
/**
 * Lab template: a big page with no wp_head() or wp_footer(), so WordPress prints no script.
 *
 * @package keel
 */

// phpcs:ignoreFile -- Lab fixture.
echo "<!doctype html>\n<html><head><meta charset=\"utf-8\"><title>bare</title></head><body>\n";
echo keel_csp_lab_big_html( min( (int) keel_csp_lab_param( 'big' ), 50000 ) );
echo "</body></html>\n";
