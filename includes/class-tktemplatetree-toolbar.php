<?php
/**
 * The toolbar item and the data handed to the panel.
 *
 * @package TakumiTemplateTree
 */

defined( 'ABSPATH' ) || exit;

/**
 * Puts the template's name in the toolbar and prints the tree for the panel.
 *
 * The toolbar item is plain HTML from the server, so the template's name is
 * there even where scripts do not run. The tree itself is printed once, as
 * JSON, at the very end of the page; the panel's script draws it.
 */
final class TKTemplateTree_Toolbar {

	/**
	 * Hook the three places this class has something to do.
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'node' ), 90 );
		add_action( 'wp_footer', array( __CLASS__, 'payload' ), PHP_INT_MAX );
	}

	/**
	 * Load the panel's script and the few rules the toolbar item needs.
	 */
	public static function assets() {
		wp_enqueue_script(
			'tktemplatetree-panel',
			plugins_url( 'assets/js/panel.js', TKTEMPLATETREE_PLUGIN_FILE ),
			array(),
			TKTEMPLATETREE_VERSION,
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);

		if ( is_admin_bar_showing() ) {
			wp_add_inline_style(
				'admin-bar',
				'#wpadminbar #wp-admin-bar-tktemplatetree>.ab-item{cursor:pointer}' .
				'#wpadminbar #wp-admin-bar-tktemplatetree>.ab-item .ab-icon:before{content:"\f325";top:3px}' .
				'#wpadminbar #wp-admin-bar-tktemplatetree .tktemplatetree-file{font-family:Consolas,Monaco,monospace}' .
				'#wpadminbar #wp-admin-bar-tktemplatetree.tktemplatetree-open>.ab-item{background:#2c3338;color:#72aee6}' .
				'@media screen and (max-width:782px){' .
				'#wpadminbar li#wp-admin-bar-tktemplatetree{display:block}' .
				'#wpadminbar #wp-admin-bar-tktemplatetree>.ab-item .ab-label{display:none}' .
				'#wpadminbar #wp-admin-bar-tktemplatetree>.ab-item .ab-icon:before{top:0}' .
				'}'
			);
		}
	}

	/**
	 * Add the toolbar item.
	 *
	 * @param WP_Admin_Bar $wp_admin_bar The toolbar.
	 */
	public static function node( $wp_admin_bar ) {
		$summary = self::summary();

		$wp_admin_bar->add_node(
			array(
				'id'    => 'tktemplatetree',
				'title' => '<span class="ab-icon" aria-hidden="true"></span><span class="ab-label tktemplatetree-file">' . esc_html( $summary['label'] ) . '</span>',
				'href'  => '#tktemplatetree',
				'meta'  => array(
					'title' => __( 'Show the template tree', 'takumi-template-tree' ),
				),
			)
		);

		$wp_admin_bar->add_node(
			array(
				'parent' => 'tktemplatetree',
				'id'     => 'tktemplatetree-template',
				/* translators: %s: path of a template file, for example themes/my-theme/single.php */
				'title'  => sprintf( esc_html__( 'Template: %s', 'takumi-template-tree' ), '<span class="tktemplatetree-file">' . esc_html( $summary['path'] ) . '</span>' ),
			)
		);

		$wp_admin_bar->add_node(
			array(
				'parent' => 'tktemplatetree',
				'id'     => 'tktemplatetree-theme',
				/* translators: %s: name of the active theme */
				'title'  => esc_html( sprintf( __( 'Theme: %s', 'takumi-template-tree' ), $summary['theme'] ) ),
			)
		);

		$wp_admin_bar->add_node(
			array(
				'parent' => 'tktemplatetree',
				'id'     => 'tktemplatetree-open',
				'title'  => esc_html__( 'Show the template tree', 'takumi-template-tree' ),
				'href'   => '#tktemplatetree',
			)
		);

		if ( current_user_can( 'manage_options' ) ) {
			$wp_admin_bar->add_node(
				array(
					'parent' => 'tktemplatetree',
					'id'     => 'tktemplatetree-settings',
					'title'  => esc_html__( 'Choose who can see this', 'takumi-template-tree' ),
					'href'   => tktemplatetree_settings_url(),
				)
			);
		}
	}

	/**
	 * The few facts the toolbar item shows.
	 *
	 * @return array{label:string,path:string,theme:string}
	 */
	private static function summary() {
		require_once TKTEMPLATETREE_PLUGIN_DIR . 'includes/class-tktemplatetree-paths.php';

		$paths    = new TKTemplateTree_Paths();
		$template = TKTemplateTree_Tracer::template();
		$label    = __( 'No template', 'takumi-template-tree' );
		$path     = $label;

		if ( '' !== $template ) {
			$file  = $paths->canon( $template );
			$block = isset( $GLOBALS['_wp_current_template_id'] ) ? $GLOBALS['_wp_current_template_id'] : '';

			if ( is_string( $block ) && false !== strpos( $block, '//' ) && $paths->canon( ABSPATH . WPINC . '/template-canvas.php' ) === $file ) {
				// A block theme: the template is a block template, not the PHP file that frames it.
				list( $theme, $slug ) = explode( '//', $block, 2 );
				$label                = $slug;
				$path                 = $theme . ' / ' . $slug;
			} else {
				list( $base, $below ) = $paths->classify( $file );
				$label                = basename( $file );
				$roots                = array(
					'theme'  => $paths->below_content( $paths->child ),
					'child'  => $paths->below_content( $paths->child ),
					'parent' => $paths->below_content( $paths->parent ),
					'plugin' => $paths->below_content( $paths->plugins ),
					'mu'     => $paths->below_content( $paths->mu_plugins ),
				);
				$path                 = isset( $roots[ $base ] ) ? $roots[ $base ] . '/' . $below : $below;
			}
		}

		$theme  = wp_get_theme();
		$parent = $theme->parent();
		$name   = $theme->get( 'Name' );
		if ( $parent ) {
			/* translators: 1: name of the active (child) theme, 2: name of its parent theme */
			$name = sprintf( __( '%1$s (child of %2$s)', 'takumi-template-tree' ), $name, $parent->get( 'Name' ) );
		}

		return array(
			'label' => $label,
			'path'  => $path,
			'theme' => $name,
		);
	}

	/**
	 * Print the tree for the panel's script, at the very end of the page.
	 */
	public static function payload() {
		try {
			require_once TKTEMPLATETREE_PLUGIN_DIR . 'includes/class-tktemplatetree-builder.php';
			$builder = new TKTemplateTree_Builder();
			$data    = $builder->build();
		} catch ( Throwable $e ) {
			// A tool for looking at the page must never be what breaks it.
			$data = array(
				'version' => TKTEMPLATETREE_VERSION,
				'error'   => true,
			);
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// What went wrong, for the person debugging the site. File name and line only, no folder.
				$data['detail'] = get_class( $e ) . ': ' . $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ')';
			}
		}

		require_once TKTEMPLATETREE_PLUGIN_DIR . 'includes/class-tktemplatetree-feedback.php';

		$summary          = self::summary();
		$data['label']    = $summary['label'];
		$data['themeTag'] = $summary['theme'];
		$data['css']      = add_query_arg( 'ver', TKTEMPLATETREE_VERSION, plugins_url( 'assets/css/panel.css', TKTEMPLATETREE_PLUGIN_FILE ) );
		$data['links']    = TKTemplateTree_Feedback::urls();
		$data['rtl']      = is_rtl();
		$data['i18n']     = self::strings();

		/* translators: %s: name of the active theme */
		$data['i18n']['theme'] = sprintf( __( 'Theme: %s', 'takumi-template-tree' ), $summary['theme'] );

		$json = wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $json ) {
			return;
		}

		wp_print_inline_script_tag(
			$json,
			array(
				'type' => 'application/json',
				'id'   => 'tktemplatetree-data',
			)
		);
	}

	/**
	 * Every piece of text the panel shows.
	 *
	 * @return array<string,string|array<string,string>>
	 */
	private static function strings() {
		return array(
			'title'       => __( 'Template tree', 'takumi-template-tree' ),
			'show'        => __( 'Show the template tree', 'takumi-template-tree' ),
			'close'       => __( 'Close', 'takumi-template-tree' ),
			'resize'      => __( 'Resize the panel', 'takumi-template-tree' ),
			'viewMap'     => __( 'Map', 'takumi-template-tree' ),
			'viewFolders' => __( 'Folders', 'takumi-template-tree' ),
			'views'       => __( 'View', 'takumi-template-tree' ),
			'showSkipped' => __( 'Not loaded', 'takumi-template-tree' ),
			'showPlugins' => __( 'Plugin files', 'takumi-template-tree' ),
			'showSetup'   => __( 'Theme setup', 'takumi-template-tree' ),
			'filter'      => __( 'Filter by file name', 'takumi-template-tree' ),
			'noMatch'     => __( 'No file matches the filter.', 'takumi-template-tree' ),
			/* translators: %d: number of files */
			'filesLoaded' => __( 'Files loaded: %d', 'takumi-template-tree' ),
			/* translators: %d: number of files */
			'filesNot'    => __( 'Not loaded: %d', 'takumi-template-tree' ),
			'looked'      => __( 'WordPress looked for', 'takumi-template-tree' ),
			'chosen'      => __( 'chosen', 'takumi-template-tree' ),
			'replaced'    => __( 'None of these was used: a plugin or the theme supplied its own template.', 'takumi-template-tree' ),
			'pageIs'      => __( 'This page', 'takumi-template-tree' ),
			'setupTitle'  => __( 'Theme setup', 'takumi-template-tree' ),
			'setupHelp'   => __( 'Loaded before the template: functions.php and the files it brings in.', 'takumi-template-tree' ),
			'expand'      => __( 'Expand', 'takumi-template-tree' ),
			'collapse'    => __( 'Collapse', 'takumi-template-tree' ),
			'pick'        => __( 'Select a file to see how it was loaded.', 'takumi-template-tree' ),
			'path'        => __( 'Path', 'takumi-template-tree' ),
			'copy'        => __( 'Copy', 'takumi-template-tree' ),
			'copied'      => __( 'Copied', 'takumi-template-tree' ),
			'belongs'     => __( 'Belongs to', 'takumi-template-tree' ),
			'loadedBy'    => __( 'Loaded by', 'takumi-template-tree' ),
			'referredBy'  => __( 'Referred to by', 'takumi-template-tree' ),
			'foundIn'     => __( 'Call found in', 'takumi-template-tree' ),
			/* translators: %d: line number in a file */
			'line'        => __( 'line %d', 'takumi-template-tree' ),
			'with'        => __( 'Loaded with', 'takumi-template-tree' ),
			'written'     => __( 'Written as', 'takumi-template-tree' ),
			'when'        => __( 'Condition', 'takumi-template-tree' ),
			'elseOf'      => __( 'else branch of', 'takumi-template-tree' ),
			'inLoop'      => __( 'Inside a loop', 'takumi-template-tree' ),
			/* translators: %s: name of a PHP function, for example my_theme_setup() */
			'inFunction'  => __( 'Inside %s', 'takumi-template-tree' ),
			'status'      => __( 'Status', 'takumi-template-tree' ),
			'loadedOnce'  => __( 'Loaded', 'takumi-template-tree' ),
			/* translators: %d: number of times a file was loaded */
			'loadedTimes' => __( 'Loaded %d times', 'takumi-template-tree' ),
			'notLoaded'   => __( 'Not loaded on this page', 'takumi-template-tree' ),
			'notFound'    => __( 'File not found', 'takumi-template-tree' ),
			'nothing'     => __( 'Nothing was found for this call', 'takumi-template-tree' ),
			'dynamic'     => __( 'The part shown as * is decided while the page is built.', 'takumi-template-tree' ),
			'inferred'    => __( 'Placed here because it was included while this file was running. The source does not show which line did it.', 'takumi-template-tree' ),
			'edit'        => __( 'Edit in the Site Editor', 'takumi-template-tree' ),
			'editPattern' => __( 'Edit this pattern', 'takumi-template-tree' ),
			'fromDb'      => __( 'Edited in the Site Editor. The copy in the database is used.', 'takumi-template-tree' ),
			'replaces'    => __( 'Replaces', 'takumi-template-tree' ),
			/* translators: %d: number of places a file was loaded from */
			'places'      => __( 'Loaded from %d places', 'takumi-template-tree' ),
			'noTemplate'  => __( 'WordPress did not load a template for this page.', 'takumi-template-tree' ),
			'failed'      => __( 'The tree could not be built for this page.', 'takumi-template-tree' ),
			'report'      => __( 'Report a problem', 'takumi-template-tree' ),
			'request'     => __( 'Send a request', 'takumi-template-tree' ),
			/* translators: %s: a number of milliseconds, for example 1.8 */
			'builtIn'     => __( 'Built in %s ms', 'takumi-template-tree' ),
			'partial'     => __( 'Some details left out', 'takumi-template-tree' ),
			'partialHelp' => __( 'Every loaded file is in the tree. Reading the theme\'s source was stopped to keep the page fast, so some line numbers, conditions and files that were not loaded are missing.', 'takumi-template-tree' ),
			'partialMore' => __( 'What was read is kept. Load the page again to read the rest.', 'takumi-template-tree' ),
			'legend'      => __( 'Legend', 'takumi-template-tree' ),
			'legendCond'  => __( 'Behind a condition', 'takumi-template-tree' ),
			'legendLoop'  => __( 'Loaded more than once', 'takumi-template-tree' ),
			'showInMap'   => __( 'Show in the map', 'takumi-template-tree' ),
			'expandAll'   => __( 'Expand all', 'takumi-template-tree' ),
			'collapseAll' => __( 'Collapse all', 'takumi-template-tree' ),
			'details'     => __( 'Details', 'takumi-template-tree' ),
			'back'        => __( 'Back to the tree', 'takumi-template-tree' ),
			/* translators: %d: number of files inside a collapsed part of the tree */
			'hidden'      => __( 'Expand (%d inside)', 'takumi-template-tree' ),
			'kinds'       => array(
				'template'       => __( 'Template', 'takumi-template-tree' ),
				'header'         => __( 'Header', 'takumi-template-tree' ),
				'footer'         => __( 'Footer', 'takumi-template-tree' ),
				'sidebar'        => __( 'Sidebar', 'takumi-template-tree' ),
				'part'           => __( 'Template part', 'takumi-template-tree' ),
				'comments'       => __( 'Comments template', 'takumi-template-tree' ),
				'searchform'     => __( 'Search form', 'takumi-template-tree' ),
				'include'        => __( 'Included file', 'takumi-template-tree' ),
				'functions'      => __( 'Theme functions', 'takumi-template-tree' ),
				'block-template' => __( 'Block template', 'takumi-template-tree' ),
				'block-part'     => __( 'Block template part', 'takumi-template-tree' ),
				'pattern'        => __( 'Pattern', 'takumi-template-tree' ),
				'synced'         => __( 'Synced pattern', 'takumi-template-tree' ),
			),
			'bases'       => array(
				'theme'   => __( 'Theme', 'takumi-template-tree' ),
				'child'   => __( 'Child theme', 'takumi-template-tree' ),
				'parent'  => __( 'Parent theme', 'takumi-template-tree' ),
				'plugin'  => __( 'Plugin', 'takumi-template-tree' ),
				'mu'      => __( 'Must-use plugin', 'takumi-template-tree' ),
				'core'    => __( 'WordPress', 'takumi-template-tree' ),
				'db'      => __( 'Database', 'takumi-template-tree' ),
				'content' => __( 'wp-content', 'takumi-template-tree' ),
				'other'   => __( 'Outside WordPress', 'takumi-template-tree' ),
				'none'    => __( 'Registered in code', 'takumi-template-tree' ),
			),
		);
	}
}
