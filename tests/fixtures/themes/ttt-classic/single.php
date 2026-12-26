<?php
get_header();

while ( have_posts() ) :
	the_post();
	get_template_part( 'template-parts/content', 'single' );
	include __DIR__ . '/partials/share.php';

	if ( comments_open() || get_comments_number() ) {
		comments_template();
	}
endwhile;

get_search_form();
get_template_part( 'template-parts/does-not-exist' );

if ( is_user_logged_in() && isset( $_GET['ttt'] ) ) {
	require get_template_directory() . '/partials/debug.php';
}

get_footer( 'wide' );
