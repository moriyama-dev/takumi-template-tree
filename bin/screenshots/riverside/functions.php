<?php
/**
 * Riverside: theme setup.
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/inc/widgets.php';

add_action(
	'wp_enqueue_scripts',
	function () {
		wp_enqueue_style( 'riverside', get_stylesheet_uri(), array( 'twenty-twenty-one-style' ), '1.0' );
	},
	20
);
