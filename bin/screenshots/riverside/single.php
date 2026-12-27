<?php
/**
 * A post.
 */

defined( 'ABSPATH' ) || exit;

get_header();

while ( have_posts() ) {
	the_post();
	get_template_part( 'template-parts/entry' );

	if ( has_category( 'coffee' ) ) {
		include __DIR__ . '/template-parts/related.php';
	}

	if ( comments_open() ) {
		comments_template();
	}
}

get_footer();
