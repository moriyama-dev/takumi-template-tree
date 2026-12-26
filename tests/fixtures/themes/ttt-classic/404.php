<?php
get_header();
?>
<main><h1>Not found</h1></main>
<?php
if ( function_exists( 'ttt_fixture_template' ) ) {
	ttt_fixture_template( 'notice.php' );
}
get_footer();
