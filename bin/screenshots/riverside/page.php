<?php
/**
 * A page.
 */

defined( 'ABSPATH' ) || exit;

get_header();

while ( have_posts() ) {
	the_post();
	get_template_part( 'template-parts/entry' );
}

if ( is_active_sidebar( 'hours' ) ) {
	get_template_part( 'template-parts/hours' );
} else {
	get_template_part( 'template-parts/address' );
}

// There is no such file: the call does nothing, and nothing on the page says so.
get_template_part( 'template-parts/newsletter' );

get_footer();
