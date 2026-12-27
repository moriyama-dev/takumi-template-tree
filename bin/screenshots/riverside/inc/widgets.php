<?php
/**
 * The widget area for opening hours.
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'widgets_init',
	function () {
		register_sidebar(
			array(
				'name' => 'Opening hours',
				'id'   => 'hours',
			)
		);
	},
	20
);
