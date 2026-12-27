<?php
defined( 'ABSPATH' ) || exit;

$related = new WP_Query(
	array(
		'posts_per_page' => 3,
		'post__not_in'   => array( get_the_ID() ),
	)
);

while ( $related->have_posts() ) {
	$related->the_post();
	get_template_part( 'template-parts/card' );
}
wp_reset_postdata();
