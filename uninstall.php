<?php
/**
 * Removes what the plugin stored: the roles chosen on the settings screen and
 * the transient that holds what was read from the theme's files.
 *
 * @package TakumiTemplateTree
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( is_multisite() ) {
	// Every site of the network has its own.
	$tktemplatetree_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $tktemplatetree_sites as $tktemplatetree_site ) {
		switch_to_blog( $tktemplatetree_site );
		delete_option( 'tktemplatetree_roles' );
		delete_transient( 'tktemplatetree_scans' );
		restore_current_blog();
	}
} else {
	delete_option( 'tktemplatetree_roles' );
	delete_transient( 'tktemplatetree_scans' );
}
