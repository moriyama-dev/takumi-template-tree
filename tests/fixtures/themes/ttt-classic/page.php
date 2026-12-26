<?php
get_header( 'slim' );

while ( have_posts() ) {
	the_post();
	get_template_part( 'template-parts/content', 'page' );
}

locate_template( array( 'partials/cta-special.php', 'partials/cta.php' ), true, false );

$ttt_extra = locate_template( 'partials/extra.php' );
if ( $ttt_extra ) {
	load_template( $ttt_extra, false );
}

get_footer();
