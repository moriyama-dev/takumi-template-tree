<?php
/**
 * Content for the pictures on the plugin's WordPress.org page: a made-up
 * coffee shop. Run by "bin/dev-site.sh shots"; safe to run again.
 */

defined( 'ABSPATH' ) || exit;

update_option( 'blogname', 'Riverside Coffee' );
update_option( 'blogdescription', '' );
foreach ( array( 'hello-world' => 'post', 'sample-page' => 'page' ) as $riverside_slug => $riverside_type ) {
	$riverside_found = get_page_by_path( $riverside_slug, OBJECT, $riverside_type );
	if ( $riverside_found ) {
		wp_delete_post( $riverside_found->ID, true );
	}
}

wp_insert_term( 'Coffee', 'category' );
$riverside_coffee = get_term_by( 'slug', 'coffee', 'category' )->term_id;

$riverside_entries = array(
	array( 'page', 'Menu', 'Espresso, filter, and whatever came out of the oven this morning.' ),
	array( 'page', 'Visit us', 'Come in for a cup, or take a bag of beans home with you.' ),
	array( 'post', 'Meet our new baker', 'There are cardamom buns now. They tend to be gone by ten.' ),
	array( 'post', 'Three ways to brew at home', 'A paper filter, a moka pot, and a jar in the fridge overnight.' ),
	array( 'post', 'A new grinder', 'It is quieter than the old one, and so are we.' ),
	array( 'post', 'How we roast the house blend', 'Twelve minutes, two beans, and one of us standing next to the drum the whole time.' ),
);
foreach ( $riverside_entries as $riverside_i => $riverside_entry ) {
	list( $riverside_type, $riverside_title, $riverside_text ) = $riverside_entry;
	if ( get_page_by_path( sanitize_title( $riverside_title ), OBJECT, $riverside_type ) ) {
		continue;
	}
	wp_insert_post(
		array(
			'post_type'      => $riverside_type,
			'post_title'     => $riverside_title,
			'post_content'   => "<!-- wp:paragraph -->\n<p>{$riverside_text}</p>\n<!-- /wp:paragraph -->",
			'post_status'    => 'publish',
			'post_author'    => 1,
			'post_date'      => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS * ( 10 - $riverside_i ) ),
			'post_category'  => 'post' === $riverside_type ? array( $riverside_coffee ) : array(),
			'comment_status' => 'closed',
		)
	);
}

// The block theme's footer, as if somebody had edited it in the Site Editor.
if ( ! get_posts( array( 'post_type' => 'wp_template_part', 'name' => 'footer', 'post_status' => 'publish' ) ) ) {
	$riverside_part = wp_insert_post(
		array(
			'post_type'    => 'wp_template_part',
			'post_name'    => 'footer',
			'post_title'   => 'Footer',
			'post_content' => '<!-- wp:paragraph {"align":"center"} --><p class="has-text-align-center">Riverside Coffee. Open every day from seven.</p><!-- /wp:paragraph -->',
			'post_status'  => 'publish',
		)
	);
	wp_set_object_terms( $riverside_part, 'twentytwentyfive', 'wp_theme' );
	wp_set_object_terms( $riverside_part, 'footer', 'wp_template_part_area' );
}
