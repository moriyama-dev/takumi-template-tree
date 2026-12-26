<?php
/**
 * Plugin Name:       Takumi Template Tree
 * Plugin URI:        https://github.com/moriyama-dev/takumi-template-tree
 * Description:       Shows which files built the page you are looking at, as a tree: the template WordPress chose, every template part, every file pulled in with include or require, and the ones that were skipped this time.
 * Version:           0.1.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            Yoshiro Moriyama (Takumi Web Services)
 * Author URI:        https://takumi.ca
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       takumi-template-tree
 * Domain Path:       /languages
 *
 * @package TakumiTemplateTree
 */

defined( 'ABSPATH' ) || exit;

define( 'TKTEMPLATETREE_VERSION', '0.1.0' );
define( 'TKTEMPLATETREE_PLUGIN_FILE', __FILE__ );
define( 'TKTEMPLATETREE_PLUGIN_DIR', __DIR__ . '/' );
define( 'TKTEMPLATETREE_ROLES_OPTION', 'tktemplatetree_roles' );

/*
 * This file is all a visitor's request ever loads. The classes that do the
 * work are read only once it is known that the person looking at the page is
 * allowed to see the tree.
 */
add_action( 'template_redirect', 'tktemplatetree_start', 0 );

if ( is_admin() ) {
	add_action( 'admin_menu', 'tktemplatetree_admin_menu' );
	add_filter( 'plugin_row_meta', 'tktemplatetree_row_meta', 10, 2 );
	add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'tktemplatetree_action_links' );
}

/**
 * The capability that lets a user see the tree while no roles have been chosen.
 *
 * @return string Capability name, or an empty string for nobody.
 */
function tktemplatetree_capability() {
	/**
	 * Filters the capability a user needs to see the template tree.
	 *
	 * Code that uses this filter has the last word: the roles chosen on the
	 * settings screen are not looked at.
	 *
	 * @param string $capability Capability name. Default 'edit_theme_options'.
	 */
	$capability = apply_filters( 'tktemplatetree_capability', 'edit_theme_options' );

	return is_string( $capability ) ? $capability : '';
}

/**
 * Whether the current user may see the tree.
 *
 * @return bool
 */
function tktemplatetree_allowed() {
	if ( ! has_filter( 'tktemplatetree_capability' ) ) {
		$roles = get_option( TKTEMPLATETREE_ROLES_OPTION );
		if ( is_array( $roles ) ) {
			// Super admins often have no role of their own on a site of the network.
			return ( is_multisite() && is_super_admin() ) || array() !== array_intersect( $roles, wp_get_current_user()->roles );
		}
	}

	$capability = tktemplatetree_capability();
	return '' !== $capability && current_user_can( $capability );
}

/**
 * Start tracing, if this page view is one the tree is shown on.
 */
function tktemplatetree_start() {
	if ( ! is_user_logged_in() ) {
		return;
	}

	if ( ! tktemplatetree_allowed() ) {
		return;
	}

	// Nothing here ends in a page with a toolbar.
	if ( is_feed() || is_robots() || is_favicon() || is_trackback() || is_embed() || is_customize_preview() ) {
		return;
	}

	/**
	 * Filters whether the template tree is collected for this page view.
	 *
	 * @param bool $enabled Whether to trace this request. Default true.
	 */
	if ( ! apply_filters( 'tktemplatetree_enabled', true ) ) {
		return;
	}

	require_once TKTEMPLATETREE_PLUGIN_DIR . 'includes/class-tktemplatetree-tracer.php';
	require_once TKTEMPLATETREE_PLUGIN_DIR . 'includes/class-tktemplatetree-toolbar.php';

	TKTemplateTree_Tracer::start();
	TKTemplateTree_Toolbar::init();
}

/**
 * Add the settings screen.
 */
function tktemplatetree_admin_menu() {
	require_once TKTEMPLATETREE_PLUGIN_DIR . 'includes/class-tktemplatetree-settings.php';
	TKTemplateTree_Settings::init();
}

/**
 * Address of the settings screen.
 *
 * @return string
 */
function tktemplatetree_settings_url() {
	return admin_url( 'options-general.php?page=takumi-template-tree' );
}

/**
 * "Settings" next to "Deactivate" on the Plugins screen.
 *
 * @param string[] $links Links already there.
 * @return string[]
 */
function tktemplatetree_action_links( $links ) {
	if ( current_user_can( 'manage_options' ) ) {
		array_unshift( $links, '<a href="' . esc_url( tktemplatetree_settings_url() ) . '">' . esc_html__( 'Settings', 'takumi-template-tree' ) . '</a>' );
	}
	return $links;
}

/**
 * Links under the plugin's row on the Plugins screen.
 *
 * @param string[] $links Links already there.
 * @param string   $file  Plugin file, relative to the plugins folder.
 * @return string[]
 */
function tktemplatetree_row_meta( $links, $file ) {
	if ( plugin_basename( TKTEMPLATETREE_PLUGIN_FILE ) !== $file ) {
		return $links;
	}

	require_once TKTEMPLATETREE_PLUGIN_DIR . 'includes/class-tktemplatetree-feedback.php';
	$urls = TKTemplateTree_Feedback::urls();

	$links[] = '<a href="' . esc_url( $urls['report'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Report a problem', 'takumi-template-tree' ) . '</a>';
	$links[] = '<a href="' . esc_url( $urls['request'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Send a request', 'takumi-template-tree' ) . '</a>';
	$links[] = '<a href="' . esc_url( $urls['repo'] ) . '" target="_blank" rel="noopener noreferrer">GitHub</a>';

	return $links;
}
