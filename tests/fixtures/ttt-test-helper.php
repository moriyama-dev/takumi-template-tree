<?php
/**
 * Test helper for Takumi Template Tree. Installed as a must-use plugin on
 * the development site only; it is not part of the plugin.
 *
 * It stands in for a plugin that ships templates of its own, such as
 * WooCommerce: one that includes a file between two actions instead of
 * calling load_template(), and one that replaces the main template.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Include a template the way wc_get_template() does.
 *
 * @param string $name File name below this helper's templates folder.
 */
function ttt_fixture_template( $name ) {
	$located = __DIR__ . '/ttt-test-templates/' . $name;

	// Like any plugin, it loads code of its own along the way. None of it is a template.
	require_once __DIR__ . '/ttt-test-templates/class-ttt-fixture-thing.php';
	require_once __DIR__ . '/ttt-test-templates/fixture-functions.php';
	$labels = include __DIR__ . '/ttt-test-templates/fixture-data.php';

	do_action( 'woocommerce_before_template_part', $name, '', $located, array() );
	include $located;
	do_action( 'woocommerce_after_template_part', $name, '', $located, array() );
}

add_filter(
	'template_include',
	function ( $template ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['ttt_plugin_template'] ) ) {
			return __DIR__ . '/ttt-test-templates/full-page.php';
		}
		return $template;
	}
);

// phpcs:disable WordPress.Security.NonceVerification.Recommended
if ( isset( $_GET['ttt_no_bar'] ) ) {
	// A site whose front end has no toolbar.
	add_filter( 'show_admin_bar', '__return_false' );
}

if ( isset( $_GET['ttt_rtl'] ) ) {
	// A right-to-left language, without having to install one.
	add_action(
		'wp',
		function () {
			$GLOBALS['wp_locale']->text_direction = 'rtl';
		}
	);
}

if ( isset( $_GET['ttt_capability'] ) ) {
	// Code that decides who sees the tree, whatever the settings screen says.
	add_filter(
		'tktemplatetree_capability',
		function () {
			return sanitize_key( $_GET['ttt_capability'] );
		}
	);
}

if ( isset( $_GET['ttt_budget'] ) ) {
	// How long reading the theme's source may take, in milliseconds.
	add_filter(
		'tktemplatetree_scan_budget',
		function () {
			return (float) $_GET['ttt_budget'];
		}
	);
}

if ( isset( $_GET['ttt_cache'] ) ) {
	// Keep what is read between page views (1), or read every file again (0), whatever the theme's size.
	add_filter( 'tktemplatetree_cache', '0' === $_GET['ttt_cache'] ? '__return_false' : '__return_true' );
}
// phpcs:enable
