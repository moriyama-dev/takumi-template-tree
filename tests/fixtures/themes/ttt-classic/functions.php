<?php
// Fixture: the ways a theme's functions.php pulls in other files.

require get_template_directory() . '/inc/setup.php';
require_once __DIR__ . '/inc/template-tags.php';

if ( is_admin() ) {
	require get_template_directory() . '/inc/admin-only.php';
}

function ttt_classic_late() {
	require get_theme_file_path( 'inc/late.php' );
}
add_action( 'after_setup_theme', 'ttt_classic_late' );

add_action(
	'widgets_init',
	function () {
		register_sidebar(
			array(
				'name' => 'TTT side',
				'id'   => 'ttt-side',
			)
		);
	}
);
