<?php
/**
 * A comments template for the get-rendered tests. It prints the comment form and nothing else, as a theme's comments.php
 * does when it calls comment_form(). The get-rendered tests point the comments_template filter at it, because the test
 * theme's own comments.php prints nothing.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

comment_form();
