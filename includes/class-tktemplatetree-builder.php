<?php
/**
 * Turns what the tracer wrote down into the tree that is shown.
 *
 * @package TakumiTemplateTree
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds the template tree for the page that has just been rendered.
 *
 * Three sources are combined:
 *
 * 1. The tracer's list of events. WordPress announces every file it loads
 *    through load_template() and every block that brings in a template
 *    part or a pattern, so where those sit in the tree is certain.
 * 2. PHP's list of included files. A plain include or require announces
 *    nothing, but each event recorded how long that list was, so a file
 *    can be given to the template that was running when it appeared.
 * 3. The source of the files involved. It says which of several possible
 *    files an include statement is in, on which line, and under which
 *    condition - and which files were not loaded this time.
 */
final class TKTemplateTree_Builder {

	/**
	 * No more than this many files have their source read.
	 */
	const MAX_SCANS = 200;

	/**
	 * Reading source stops after this many milliseconds for one page.
	 *
	 * The tree itself does not depend on it: what is lost past the limit is
	 * line numbers, conditions and the files that were not loaded.
	 */
	const SCAN_MS = 15;

	/**
	 * What is read is kept between page views once a page loads this many files from the theme.
	 */
	const CACHE_FROM = 60;

	/**
	 * No more than this many pattern files per theme have their header read.
	 */
	const MAX_PATTERNS = 300;

	/**
	 * No more than this many plugin files are looked at to tell code from templates.
	 */
	const MAX_CHECKS = 150;

	/**
	 * Path helper.
	 *
	 * @var TKTemplateTree_Paths
	 */
	private $paths;

	/**
	 * Source reader.
	 *
	 * @var TKTemplateTree_Scanner
	 */
	private $scanner;

	/**
	 * What earlier page views found in the files; null when nothing is kept.
	 *
	 * @var TKTemplateTree_Cache|null
	 */
	private $cache = null;

	/**
	 * Every file PHP included, in order.
	 *
	 * @var string[]
	 */
	private $files = array();

	/**
	 * File => its position in $files.
	 *
	 * @var array<string,int>
	 */
	private $position = array();

	/**
	 * The tree's nodes, by ID.
	 *
	 * @var array<int,array>
	 */
	private $nodes = array();

	/**
	 * Node ID => IDs of its children, in order.
	 *
	 * @var array<int,int[]>
	 */
	private $children = array();

	/**
	 * File => what its source can load (from the scanner).
	 *
	 * @var array<string,array[]>
	 */
	private $refs = array();

	/**
	 * Stretches of the included-files list and the node that owned each: [ from, to, node ].
	 *
	 * @var array<int,array{0:int,1:int,2:int}>
	 */
	private $ranges = array();

	/**
	 * Owner node => the plain includes that happened while it was running.
	 *
	 * @var array<int,int[]>
	 */
	private $owned = array();

	/**
	 * Pattern slug => the theme file that defines it.
	 *
	 * @var array<string,string>
	 */
	private $pattern_files = array();

	/**
	 * Pattern slug => the theme file that declares it, for every pattern file; null until needed.
	 *
	 * @var array<string,string>|null
	 */
	private $declared = null;

	/**
	 * How many files have been read so far.
	 *
	 * @var int
	 */
	private $scans = 0;

	/**
	 * How many files were not read because an earlier page view had read them.
	 *
	 * @var int
	 */
	private $recalled = 0;

	/**
	 * Time spent reading them, in nanoseconds.
	 *
	 * @var int
	 */
	private $scan_ns = 0;

	/**
	 * Time reading may take, in nanoseconds.
	 *
	 * @var int
	 */
	private $budget;

	/**
	 * Files that were not read because time or the count ran out.
	 *
	 * @var array<string,bool>
	 */
	private $unread = array();

	/**
	 * Files outside the theme whose source is read all the same.
	 *
	 * @var array<string,bool>
	 */
	private $readable = array();

	/**
	 * How many plugin files have been looked at to tell code from templates.
	 *
	 * @var int
	 */
	private $checks = 0;

	/**
	 * Loaded file => the files whose source loads it => whether outside any function.
	 *
	 * Filled as files are read, so that "which file loads this one?" is a
	 * lookup and not a search through every file.
	 *
	 * @var array<string,array<string,bool>>
	 */
	private $loaders = array();

	/**
	 * File => the statements in it whose target is only known at run time.
	 *
	 * @var array<string,array[]>
	 */
	private $loose = array();

	/**
	 * File name => [ file, statement ] pairs for statements in $loose that
	 * can only load a file of that name.
	 *
	 * @var array<string,array[]>
	 */
	private $loose_named = array();

	/**
	 * [ file, statement ] pairs for statements in $loose that can load a file of any name.
	 *
	 * @var array[]
	 */
	private $loose_any = array();

	/**
	 * Files whose statements are in $loaders and $loose.
	 *
	 * @var array<string,bool>
	 */
	private $indexed = array();

	/**
	 * Pattern for the folders a template name is looked up in, with the slash after them.
	 *
	 * @var string
	 */
	private $theme_dirs;

	/**
	 * Whether lines of source (calls and conditions) may be shown.
	 *
	 * @var bool
	 */
	private $show_source;

	/**
	 * Set up the helpers.
	 */
	public function __construct() {
		require_once TKTEMPLATETREE_PLUGIN_DIR . 'includes/class-tktemplatetree-paths.php';
		require_once TKTEMPLATETREE_PLUGIN_DIR . 'includes/class-tktemplatetree-scanner.php';

		$this->paths   = new TKTemplateTree_Paths();
		$this->scanner = new TKTemplateTree_Scanner(
			array(
				'child'   => $this->paths->child,
				'parent'  => $this->paths->parent,
				'abspath' => $this->paths->abspath,
				'content' => $this->paths->content,
				'plugins' => $this->paths->plugins,
			)
		);

		$dirs = array();
		foreach ( array_unique( array( $this->paths->child, $this->paths->parent, $this->paths->abspath . WPINC . '/theme-compat' ) ) as $dir ) {
			$dirs[] = preg_quote( $dir, '#' );
		}
		$this->theme_dirs = '(?:' . implode( '|', $dirs ) . ')/';

		/**
		 * Filters whether pieces of the theme's source - the call that
		 * loaded a file and the condition around it - are shown.
		 *
		 * On a network, only super admins can read theme files, so only
		 * they see source by default.
		 *
		 * @param bool $show Whether to show source.
		 */
		$this->show_source = (bool) apply_filters( 'tktemplatetree_show_source', ! is_multisite() || is_super_admin() );

		/**
		 * Filters how long reading the theme's source may take for one page.
		 *
		 * @param float $ms Milliseconds. 0 turns reading off.
		 */
		$this->budget = (int) ( 1e6 * max( 0, (float) apply_filters( 'tktemplatetree_scan_budget', self::SCAN_MS ) ) );

	}

	/**
	 * Build everything the panel needs.
	 *
	 * @return array
	 */
	public function build() {
		$began = hrtime( true );

		$child = $this->paths->child . '/';
		$par   = $this->paths->parent . '/';
		$count = 0;   // Files loaded from the theme.
		foreach ( get_included_files() as $i => $file ) {
			// PHP reports these with links resolved already; only the slashes may differ.
			$file                    = '\\' === DIRECTORY_SEPARATOR ? str_replace( '\\', '/', $file ) : $file;
			$this->files[ $i ]       = $file;
			$this->position[ $file ] = $i;
			if ( 0 === strpos( $file, $child ) || 0 === strpos( $file, $par ) ) {
				++$count;
			}
		}
		$this->keep_what_is_read( $count );

		$setup = $this->add( array( 'kind' => 'group' ) );
		$root  = $this->replay( $setup );

		if ( null !== $root ) {
			if ( '' !== $this->nodes[ $root ]['file'] ) {
				// A template a plugin supplies is read like one of the theme's.
				$this->readable[ $this->nodes[ $root ]['file'] ] = true;
			}
			// The template and its parts are read first. If time for reading
			// runs out, it runs out on the files loaded before the template.
			foreach ( $this->nodes as $node ) {
				if ( '' !== $node['file'] && '' === $node['block'] ) {
					$this->index( $node['file'] );
				}
			}
			$this->place_includes( $setup, $root );
			$this->adopt_loaded_from_includes();
		}

		$this->order_children();
		$this->children[ $setup ] = $this->merge( $this->kids( $setup ) );
		if ( null !== $root ) {
			$this->children[ $root ] = $this->merge( $this->kids( $root ) );
		}

		// The template first: if time for reading source runs out, it runs out on the setup files.
		if ( null !== $root ) {
			$this->annotate( $root );
		}
		$this->annotate( $setup );
		$this->explain_from_functions();

		if ( null !== $this->cache ) {
			$this->cache->save();
		}

		$stats = array(
			'loaded'   => 0,
			'unloaded' => 0,
			'missing'  => 0,
		);
		$tree  = null === $root ? null : $this->export( $root, $stats );
		$early = array();
		foreach ( $this->kids( $setup ) as $id ) {
			$early[] = $this->export( $id, $stats );
		}

		$theme  = wp_get_theme();
		$parent = $theme->parent();

		$bases = array(
			'plugin'  => array(
				'label' => '',
				'root'  => $this->paths->below_content( $this->paths->plugins ),
			),
			'mu'      => array(
				'label' => '',
				'root'  => $this->paths->below_content( $this->paths->mu_plugins ),
			),
			'content' => array(
				'label' => '',
				'root'  => '',
			),
			'core'    => array(
				'label' => 'WordPress',
				'root'  => '',
			),
			'other'   => array(
				'label' => '',
				'root'  => '',
			),
		);
		if ( $parent ) {
			$bases['child']  = array(
				'label' => $theme->get( 'Name' ),
				'root'  => $this->paths->below_content( $this->paths->child ),
			);
			$bases['parent'] = array(
				'label' => $parent->get( 'Name' ),
				'root'  => $this->paths->below_content( $this->paths->parent ),
			);
		} else {
			$bases['theme'] = array(
				'label' => $theme->get( 'Name' ),
				'root'  => $this->paths->below_content( $this->paths->child ),
			);
		}

		return array(
			'version'   => TKTEMPLATETREE_VERSION,
			'theme'     => array(
				'name'    => $theme->get( 'Name' ),
				'version' => (string) $theme->get( 'Version' ),
				'block'   => wp_is_block_theme(),
				'parent'  => $parent ? $parent->get( 'Name' ) : '',
			),
			'bases'     => $bases,
			'tree'      => $tree,
			'setup'     => $early,
			'hierarchy' => null === $root ? array() : $this->hierarchy( $root ),
			'is'        => self::conditionals(),
			'stats'     => $stats + array(
				'ms'       => round( ( hrtime( true ) - $began ) / 1e6, 2 ),
				'traceMs'  => round( TKTemplateTree_Tracer::$spent / 1e6, 2 ),
				'events'   => count( TKTemplateTree_Tracer::$events ),
				'scans'    => $this->scans,
				'recalled' => $this->recalled,
				'scanMs'   => round( $this->scan_ns / 1e6, 2 ),
				'partial'  => (bool) $this->unread,
				'kept'     => null !== $this->cache,
				'source'   => $this->show_source && TKTemplateTree_Scanner::available(),
			),
		);
	}

	/**
	 * Decide whether what is read from the theme's files is kept between page views.
	 *
	 * Reading a small theme takes a millisecond or two. Fetching what an
	 * earlier page view found costs about as much, and storing it costs
	 * more, so nothing is kept. A theme that loads many files takes far
	 * longer to read than to look up: there it is.
	 *
	 * @param int $count How many files this page loaded from the theme.
	 */
	private function keep_what_is_read( $count ) {
		if ( $this->budget <= 0 ) {
			return;
		}

		/**
		 * Filters whether what was read from the theme's files is kept
		 * between page views, in a transient.
		 *
		 * @param bool $keep  Whether to keep it. Default: only for a theme that loads many files.
		 * @param int  $count How many files this page loaded from the theme.
		 */
		if ( ! apply_filters( 'tktemplatetree_cache', $count >= self::CACHE_FROM, $count ) ) {
			return;
		}

		require_once TKTEMPLATETREE_PLUGIN_DIR . 'includes/class-tktemplatetree-cache.php';
		$this->cache = new TKTemplateTree_Cache(
			array(
				TKTEMPLATETREE_VERSION,
				$this->paths->child,
				$this->paths->parent,
				$this->paths->abspath,
				$this->paths->content,
				$this->paths->plugins,
			)
		);
	}

	/**
	 * Add a node.
	 *
	 * @param array $data The node's fields; the rest get defaults.
	 * @return int Its ID.
	 */
	private function add( array $data ) {
		$id   = count( $this->nodes );
		$node = $data + array(
			'parent'   => -1,
			'kind'     => 'part',
			'state'    => 'loaded',
			'file'     => '',     // Canonical path, when the node is a file.
			'label'    => '',     // What to show when there is no file, or instead of it.
			'via'      => '',     // How it was loaded.
			'static'   => false,  // Whether 'via' is a line of source.
			'line'     => 0,
			'cond'     => '',
			'else'     => false,
			'loop'     => false,
			'scope'    => '',
			'n'        => 1,
			'php'      => false,  // Loaded through load_template() or a plugin's equivalent.
			'raw'      => false,  // Loaded with a plain include or require.
			'block'    => '',     // Block name, for block nodes.
			'at'       => 0,      // Length of the included-files list when it started.
			'end'      => -1,
			'inferred' => false,
			'source'   => '',     // The file the loading call is written in, when it is not the parent.
			'exists'   => true,
			'names'    => array(),
			'meta'     => array(),
		);

		$this->nodes[ $id ] = $node;
		return $id;
	}

	/**
	 * A node's children.
	 *
	 * @param int $id Node ID.
	 * @return int[]
	 */
	private function kids( $id ) {
		return isset( $this->children[ $id ] ) ? $this->children[ $id ] : array();
	}

	/**
	 * Go through the tracer's events in order and build the certain part of the tree.
	 *
	 * Also records, for every stretch of the included-files list, which
	 * node was the innermost one running while those files were included.
	 *
	 * @param int $setup ID of the node everything before the template hangs from.
	 * @return int|null ID of the main template's node; null when WordPress chose none.
	 */
	private function replay( $setup ) {
		$events = TKTemplateTree_Tracer::$events;
		$total  = count( $this->files );

		// WordPress applies template_include last; an earlier one is some plugin asking ahead.
		$chosen = -1;
		foreach ( $events as $i => $event ) {
			if ( 'T' === $event[0] ) {
				$chosen = $i;
			}
		}
		if ( $chosen < 0 || '' === $events[ $chosen ][1] ) {
			return null;
		}

		$root    = null;
		$stack   = array( $setup );
		$pending = null;
		$last    = 0;
		$ranges  = array();

		foreach ( $events as $i => $event ) {
			$type = $event[0];
			if ( 'i' === $type ) {
				$this->describe_part( $stack[ count( $stack ) - 1 ], $event );
				continue;
			}
			if ( 'T' === $type && $i !== $chosen ) {
				continue;
			}

			$count = min( $total, (int) $event[2] );
			$top   = $stack[ count( $stack ) - 1 ];
			if ( $count > $last ) {
				$ranges[] = array( $last, $count, $top );
				$last     = $count;
			}

			if ( 'B' !== $type && null !== $pending ) {
				// Whatever was asked for was not found: nothing was loaded in between.
				$this->add_missing( $pending, $top );
				$pending = null;
			}

			switch ( $type ) {
				case 'T':
					foreach ( $stack as $open ) {
						$this->nodes[ $open ]['end'] = $count;
					}
					$root                      = $this->root_node( $event[1], $count );
					$stack                     = array( $root );
					$this->nodes[ $setup ]['end'] = $count;
					break;

				case 'P':
					$pending = $event;
					break;

				case 'B':
					$call = null;
					if ( null !== $pending ) {
						if ( self::answers( $pending, $event[1] ) ) {
							$call = $pending;
						} else {
							$this->add_missing( $pending, $top );
						}
						$pending = null;
					}
					$stack[] = $this->add(
						array(
							'parent' => $top,
							'kind'   => $call ? $call[1] : 'part',
							'file'   => $this->paths->canon( $event[1] ),
							'via'    => $call ? self::call_text( $call ) : ( '' !== $event[3] ? $event[3] : 'load_template()' ),
							'php'    => true,
							'at'     => $count,
						)
					);
					break;

				case 'E':
					$file = $this->paths->canon( $event[1] );
					for ( $j = count( $stack ) - 1; $j > 0; $j-- ) {
						$node = $this->nodes[ $stack[ $j ] ];
						if ( $node['php'] && $node['file'] === $file ) {
							$this->close( $stack, $j, $count );
							break;
						}
					}
					break;

				case 'b':
					$stack[] = $this->block_node( $event[1], $event[3], $top, $count );
					break;

				case 'e':
					for ( $j = count( $stack ) - 1; $j > 0; $j-- ) {
						if ( $this->nodes[ $stack[ $j ] ]['block'] === $event[1] ) {
							$this->close( $stack, $j, $count );
							break;
						}
					}
					break;
			}
		}

		$top = $stack[ count( $stack ) - 1 ];
		if ( null !== $pending ) {
			$this->add_missing( $pending, $top );
		}
		if ( $total > $last ) {
			$ranges[] = array( $last, $total, $top );
		}
		foreach ( $stack as $open ) {
			$this->nodes[ $open ]['end'] = $total;
		}

		$this->ranges = $ranges;
		return $root;
	}

	/**
	 * Close the node at one level of the stack, and any left open above it.
	 *
	 * @param int[] $stack The open nodes.
	 * @param int   $level Stack level to close.
	 * @param int   $count Length of the included-files list now.
	 */
	private function close( array &$stack, $level, $count ) {
		for ( $k = count( $stack ) - 1; $k >= $level; $k-- ) {
			$this->nodes[ $stack[ $k ] ]['end'] = $count;
		}
		array_splice( $stack, $level );
	}

	/**
	 * Whether the file being loaded is the one a get_template_part() and the like asked for.
	 *
	 * @param array  $asked A P event.
	 * @param string $file  The file about to be loaded.
	 * @return bool
	 */
	private static function answers( array $asked, $file ) {
		$file = str_replace( '\\', '/', $file );
		foreach ( $asked[3] as $name ) {
			$tail = '/' . ltrim( str_replace( '\\', '/', (string) $name ), '/' );
			if ( substr( $file, -strlen( $tail ) ) === $tail ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The call behind a P event, written out.
	 *
	 * @param array $asked A P event.
	 * @return string
	 */
	private static function call_text( array $asked ) {
		if ( 'part' === $asked[1] ) {
			return "get_template_part( '" . $asked[4] . "'" . ( '' !== $asked[5] ? ", '" . $asked[5] . "'" : '' ) . ' )';
		}
		return 'get_' . $asked[1] . '(' . ( '' !== $asked[5] ? " '" . $asked[5] . "' " : '' ) . ')';
	}

	/**
	 * Add a node for something that was asked for and not found.
	 *
	 * @param array $asked  A P event.
	 * @param int   $parent Node that asked.
	 */
	private function add_missing( array $asked, $parent ) {
		$name = $asked[3] ? (string) reset( $asked[3] ) : '';
		if ( '' === $name ) {
			return;
		}

		$this->add(
			array(
				'parent' => $parent,
				'kind'   => $asked[1],
				'state'  => 'missing',
				'label'  => ltrim( str_replace( '\\', '/', $name ), '/' ),
				'via'    => self::call_text( $asked ),
				'at'     => (int) $asked[2],
				'exists' => false,
				'names'  => array_map( 'strval', $asked[3] ),
			)
		);
	}

	/**
	 * The node for the template WordPress chose.
	 *
	 * @param string $template Path from template_include.
	 * @param int    $count    Length of the included-files list then.
	 * @return int
	 */
	private function root_node( $template, $count ) {
		$file   = $this->paths->canon( $template );
		$canvas = $this->paths->canon( ABSPATH . WPINC . '/template-canvas.php' );
		$id     = isset( $GLOBALS['_wp_current_template_id'] ) ? $GLOBALS['_wp_current_template_id'] : '';

		if ( $file !== $canvas || ! is_string( $id ) || false === strpos( $id, '//' ) ) {
			return $this->add(
				array(
					'kind' => 'template',
					'file' => $file,
					'at'   => $count,
				)
			);
		}

		// A block theme: the canvas is only a frame, the template is a block template.
		list( , $slug ) = explode( '//', $id, 2 );

		$template = get_block_template( $id, 'wp_template' );
		$custom   = $template && 'custom' === $template->source;
		$found    = $this->block_file( 'wp_template', $slug );
		$meta     = array(
			'canvas' => $file,
			'slug'   => $slug,
		);

		if ( $template && is_string( $template->title ) && '' !== $template->title && $template->title !== $slug ) {
			$meta['title'] = $template->title;
		}
		if ( $custom ) {
			$meta['db'] = true;
		}
		if ( current_user_can( 'edit_theme_options' ) ) {
			$meta['edit'] = add_query_arg(
				array(
					'postType' => 'wp_template',
					'postId'   => $id,
					'canvas'   => 'edit',
				),
				admin_url( 'site-editor.php' )
			);
		}

		return $this->add(
			array(
				'kind'   => 'block-template',
				'file'   => $found,
				'label'  => $slug . '.html',
				'block'  => 'template',
				'at'     => $count,
				'exists' => '' !== $found || $custom || null !== $template,
				'meta'   => $meta,
			)
		);
	}

	/**
	 * Find the theme's file for a block template or template part.
	 *
	 * @param string $type wp_template or wp_template_part.
	 * @param string $slug The template's slug.
	 * @return string Canonical path, or '' when no theme has the file.
	 */
	private function block_file( $type, $slug ) {
		if ( 0 !== validate_file( $slug ) ) {
			return '';
		}

		$dirs = array( $this->paths->child );
		if ( $this->paths->parent !== $this->paths->child ) {
			$dirs[] = $this->paths->parent;
		}
		$new = 'wp_template' === $type ? 'templates' : 'parts';
		$old = 'wp_template' === $type ? 'block-templates' : 'block-template-parts';

		foreach ( $dirs as $dir ) {
			foreach ( array( $new, $old ) as $folder ) {
				$try = $dir . '/' . $folder . '/' . $slug . '.html';
				if ( is_file( $try ) ) {
					return $this->paths->canon( $try );
				}
			}
		}
		return '';
	}

	/**
	 * Add a node for a block that brings in a template part or a pattern.
	 *
	 * @param string $name   Block name.
	 * @param array  $attrs  The attributes the tracer kept.
	 * @param int    $parent Parent node.
	 * @param int    $count  Length of the included-files list now.
	 * @return int
	 */
	private function block_node( $name, array $attrs, $parent, $count ) {
		$node = array(
			'parent' => $parent,
			'block'  => $name,
			'at'     => $count,
		);
		$slug = isset( $attrs['slug'] ) ? (string) $attrs['slug'] : '';

		if ( 'core/template-part' === $name ) {
			$node['kind']  = 'block-part';
			$node['label'] = ( '' !== $slug ? $slug : '?' ) . '.html';
			$node['via']   = '<!-- wp:template-part {"slug":"' . $slug . '"} /-->';
			$node['meta']  = array( 'slug' => $slug );
			if ( isset( $attrs['area'] ) ) {
				$node['meta']['area'] = (string) $attrs['area'];
			}
		} elseif ( 'core/pattern' === $name ) {
			$node['kind']  = 'pattern';
			$node['label'] = $slug;
			$node['via']   = '<!-- wp:pattern {"slug":"' . $slug . '"} /-->';
			$node['meta']  = array( 'slug' => $slug );

			$pattern = WP_Block_Patterns_Registry::get_instance()->is_registered( $slug ) ? WP_Block_Patterns_Registry::get_instance()->get_registered( $slug ) : null;
			if ( is_array( $pattern ) ) {
				if ( ! empty( $pattern['title'] ) ) {
					$node['meta']['title'] = (string) $pattern['title'];
				}
				$node['file'] = $this->pattern_file( $slug );
			} else {
				$node['state']  = 'missing';
				$node['exists'] = false;
			}
		} else {
			// A synced pattern: a wp_block post.
			$ref           = isset( $attrs['ref'] ) ? (int) $attrs['ref'] : 0;
			$post          = $ref ? get_post( $ref ) : null;
			$node['kind']  = 'synced';
			$node['label'] = $post ? get_the_title( $post ) : '#' . $ref;
			$node['via']   = '<!-- wp:block {"ref":' . $ref . '} /-->';
			$node['meta']  = array( 'db' => true );
			if ( $post && current_user_can( 'edit_post', $post->ID ) ) {
				$node['meta']['edit'] = get_edit_post_link( $post->ID, 'raw' );
			}
			if ( ! $post ) {
				$node['state']  = 'missing';
				$node['exists'] = false;
			}
		}

		return $this->add( $node );
	}

	/**
	 * The theme file that defines a pattern, when it is where themes usually put it.
	 *
	 * WordPress drops the path from its registry once the file has been
	 * read, so it has to be found again: patterns/<name>.php, checked
	 * against the "Slug:" line in the file's header.
	 *
	 * @param string $slug Pattern slug, "theme/name".
	 * @return string Canonical path, or ''.
	 */
	private function pattern_file( $slug ) {
		if ( isset( $this->pattern_files[ $slug ] ) ) {
			return $this->pattern_files[ $slug ];
		}

		$found = '';
		$name  = substr( $slug, (int) strrpos( '/' . $slug, '/' ) );
		if ( '' !== $name && 0 === validate_file( $name ) ) {
			foreach ( array_unique( array( $this->paths->child, $this->paths->parent ) ) as $dir ) {
				$try = $dir . '/patterns/' . $name . '.php';
				if ( is_file( $try ) && self::declares_pattern( $try, $slug ) ) {
					$found = $this->paths->canon( $try );
					break;
				}
			}
		}

		$this->pattern_files[ $slug ] = $found;
		return $found;
	}

	/**
	 * The theme's pattern files by the slug each declares.
	 *
	 * A pattern's file need not be named after it, and WordPress before 6.4
	 * reads every pattern file long before a template uses one. Then the
	 * only way from a slug to its file is the header of each file. They are
	 * read once, and only for a page that needs it.
	 *
	 * @return array<string,string> Slug => canonical path.
	 */
	private function declared_patterns() {
		if ( null !== $this->declared ) {
			return $this->declared;
		}
		$this->declared = array();

		// The child theme last: its pattern replaces the parent's of the same slug.
		foreach ( array_unique( array( $this->paths->parent, $this->paths->child ) ) as $dir ) {
			$files = glob( $dir . '/patterns/*.php' );
			if ( ! is_array( $files ) ) {
				continue;
			}
			foreach ( array_slice( $files, 0, self::MAX_PATTERNS ) as $file ) {
				$header = get_file_data( $file, array( 'slug' => 'Slug' ) );
				if ( ! empty( $header['slug'] ) ) {
					$this->declared[ $header['slug'] ] = $this->paths->canon( $file );
				}
			}
		}
		return $this->declared;
	}

	/**
	 * Whether a file's header says it is a given pattern.
	 *
	 * @param string $file Path to a PHP file.
	 * @param string $slug Pattern slug.
	 * @return bool
	 */
	private static function declares_pattern( $file, $slug ) {
		$header = get_file_data( $file, array( 'slug' => 'Slug' ) );
		return isset( $header['slug'] ) && $header['slug'] === $slug;
	}

	/**
	 * Note where a template part block took its content from.
	 *
	 * @param int   $id    The innermost open node.
	 * @param array $event An i event.
	 */
	private function describe_part( $id, array $event ) {
		if ( 'core/template-part' !== $this->nodes[ $id ]['block'] ) {
			return;
		}
		$node = &$this->nodes[ $id ];

		if ( 'file' === $event[1] && '' !== $event[3] ) {
			$node['file'] = $this->paths->canon( $event[3] );
		} elseif ( 'post' === $event[1] ) {
			// Edited in the Site Editor: the copy in the database is used, not the file.
			$node['meta']['db'] = true;
			$over               = $this->block_file( 'wp_template_part', $node['meta']['slug'] );
			if ( '' !== $over ) {
				$node['meta']['over'] = $over;
			}
		} elseif ( 'none' === $event[1] ) {
			$node['state']  = 'missing';
			$node['exists'] = false;
		}

		if ( 'none' !== $event[1] && current_user_can( 'edit_theme_options' ) ) {
			$node['meta']['edit'] = add_query_arg(
				array(
					'postType' => 'wp_template_part',
					'postId'   => $event[2],
					'canvas'   => 'edit',
				),
				admin_url( 'site-editor.php' )
			);
		}
	}

	/**
	 * Give every plainly included file a place in the tree.
	 *
	 * @param int $setup ID of the node for everything before the template.
	 * @param int $root  ID of the main template's node.
	 */
	private function place_includes( $setup, $root ) {
		$own   = str_replace( '\\', '/', TKTEMPLATETREE_PLUGIN_DIR );
		$known = array();
		foreach ( $this->nodes as $node ) {
			if ( '' !== $node['file'] ) {
				$known[ $node['file'] ] = true;
			}
			if ( isset( $node['meta']['canvas'] ) ) {
				$known[ $node['meta']['canvas'] ] = true;
			}
		}

		$roles = array();
		foreach ( TKTemplateTree_Tracer::$roles as $path => $role ) {
			$roles[ $this->paths->canon( $path ) ] = $role;
		}

		$mark  = $this->nodes[ $root ]['at'];
		$child = $this->paths->child . '/';
		$par   = $this->paths->parent . '/';
		$wide  = array( $this->paths->plugins . '/', $this->paths->mu_plugins . '/' );
		$owned = array();   // Owner node => its plain includes, in order.

		foreach ( $this->ranges as $range ) {
			list( $from, $to, $owner ) = $range;

			for ( $p = $from; $p < $to; $p++ ) {
				$file = $this->files[ $p ];
				if ( isset( $known[ $file ] ) ) {
					continue;
				}

				$in_theme = 0 === strpos( $file, $child ) || 0 === strpos( $file, $par );
				if ( ! $in_theme ) {
					// Plugin files count only while the page is being rendered.
					if ( $p < $mark || ( 0 !== strpos( $file, $wide[0] ) && 0 !== strpos( $file, $wide[1] ) ) || 0 === strpos( $file, $own ) ) {
						continue;
					}
				}

				if ( 'pattern' === $this->nodes[ $owner ]['kind'] && '' === $this->nodes[ $owner ]['file'] && self::declares_pattern( $file, $this->nodes[ $owner ]['meta']['slug'] ) ) {
					// Not something the pattern includes: it is the pattern.
					$this->pattern_files[ $this->nodes[ $owner ]['meta']['slug'] ] = $file;
					$known[ $file ] = true;
					continue;
				}

				$node = array(
					'parent' => $owner,
					'kind'   => 'include',
					'file'   => $file,
					'raw'    => true,
					'at'     => $p,
				);
				if ( isset( $roles[ $file ] ) ) {
					$node['kind'] = $roles[ $file ];
					$node['via']  = 'comments_template()';
				} elseif ( $p < $mark && ( $child . 'functions.php' === $file || $par . 'functions.php' === $file ) ) {
					$node['kind'] = 'functions';
				}

				$owned[ $owner ][] = $this->add( $node );
			}
		}

		// The same pattern used twice is one file. One that is still without a
		// file is looked up among the theme's pattern files by what they declare.
		foreach ( $this->nodes as $id => $node ) {
			if ( 'pattern' !== $node['kind'] || '' !== $node['file'] ) {
				continue;
			}
			$slug = $node['meta']['slug'];
			if ( empty( $this->pattern_files[ $slug ] ) ) {
				$declared                     = $this->declared_patterns();
				$this->pattern_files[ $slug ] = isset( $declared[ $slug ] ) ? $declared[ $slug ] : '';
			}
			$this->nodes[ $id ]['file'] = $this->pattern_files[ $slug ];
		}

		if ( isset( $owned[ $setup ] ) ) {
			// What was loaded before the template goes last, for the same reason it is read last.
			$early = $owned[ $setup ];
			unset( $owned[ $setup ] );
			$owned[ $setup ] = $early;
		}

		foreach ( $owned as $owner => $ids ) {
			$placed     = array();   // Node IDs, in order.
			$at         = array();   // File => its place in $placed.
			$functions  = array();   // The last functions.php seen: [ in the child theme?, node ID ] pairs by theme.
			$owner_file = ( $this->nodes[ $owner ]['php'] || 'template' === $this->nodes[ $owner ]['kind'] ) ? $this->nodes[ $owner ]['file'] : '';

			foreach ( $ids as $id ) {
				$file   = $this->nodes[ $id ]['file'];
				$kind   = $this->nodes[ $id ]['kind'];
				$parent = null;

				if ( 'functions' !== $kind ) {
					$from = $this->loader_of( $file, $at, $owner_file );
					if ( null !== $from ) {
						$parent = $from === $owner_file && ! isset( $at[ $from ] ) ? $owner : $placed[ $at[ $from ] ];
					}
				}

				if ( null === $parent ) {
					if ( 'include' === $kind && ! $this->in_theme( $file ) && ! $this->is_template( $file ) ) {
						// A class or a library the plugin loaded along the way. It is not part of the page's structure.
						$this->nodes[ $id ]['parent'] = -1;
						$this->nodes[ $id ]['kind']   = 'code';
						continue;
					}

					$parent = $owner;
					if ( $owner === $setup && 'functions' !== $kind ) {
						// Most likely the functions.php of the same theme, else the other one.
						$mine = 0 === strpos( $file, $this->paths->child . '/' ) ? 'child' : 'parent';
						if ( isset( $functions[ $mine ] ) ) {
							$parent = $functions[ $mine ];
						} elseif ( $functions ) {
							$parent = end( $functions );
						}
					}
					$this->nodes[ $id ]['inferred'] = 'include' === $kind;
				}

				if ( 'functions' === $kind ) {
					$functions[ 0 === strpos( $file, $this->paths->child . '/' ) ? 'child' : 'parent' ] = $id;
				}

				$this->nodes[ $id ]['parent'] = $parent;
				$at[ $file ]                  = count( $placed );
				$placed[]                     = $id;
				if ( $this->in_theme( $file ) ) {
					$this->index( $file );
				}
			}

			$owned[ $owner ] = $placed;
		}

		$this->owned = $owned;
	}

	/**
	 * Whether a file is in the active theme or its parent.
	 *
	 * @param string $file Canonical path.
	 * @return bool
	 */
	private function in_theme( $file ) {
		return 0 === strpos( $file, $this->paths->child . '/' ) || 0 === strpos( $file, $this->paths->parent . '/' );
	}

	/**
	 * Whether a plugin's file is a template rather than code or data.
	 *
	 * @param string $file Canonical path.
	 * @return bool
	 */
	private function is_template( $file ) {
		if ( $this->checks >= self::MAX_CHECKS ) {
			return false;   // Hundreds of files in one page are classes being loaded, not templates.
		}
		++$this->checks;
		return TKTemplateTree_Scanner::is_template( $file );
	}

	/**
	 * Which of the files placed so far loads a file.
	 *
	 * A file whose main flow includes it is a surer parent than one that
	 * only does so inside a function, and of two equally sure ones the more
	 * recently included wins. The owner - the template that was running -
	 * comes after the files it included itself.
	 *
	 * @param string            $file       The file looking for a parent.
	 * @param array<string,int> $at         Placed files and their positions.
	 * @param string            $owner_file The owner's file, or ''.
	 * @return string|null The loading file; null when no source accounts for it.
	 */
	private function loader_of( $file, array $at, $owner_file ) {
		$best = null;
		$rank = -1;

		$consider = static function ( $from, $main ) use ( &$best, &$rank, $at, $owner_file, $file ) {
			if ( $from === $file ) {
				return;
			}
			if ( isset( $at[ $from ] ) ) {
				$place = $at[ $from ] + 1;
			} elseif ( $from === $owner_file ) {
				$place = 0;
			} else {
				return;
			}
			$score = ( $main ? 1000000 : 0 ) + $place;
			if ( $score > $rank ) {
				$rank = $score;
				$best = $from;
			}
		};

		if ( isset( $this->loaders[ $file ] ) ) {
			foreach ( $this->loaders[ $file ] as $from => $main ) {
				$consider( $from, $main );
			}
		}
		// Statements whose target varies: those that can only load a file of this name, then the rest.
		$name = substr( $file, (int) strrpos( $file, '/' ) + 1 );
		foreach ( array( isset( $this->loose_named[ $name ] ) ? $this->loose_named[ $name ] : array(), $this->loose_any ) as $pairs ) {
			foreach ( $pairs as $pair ) {
				if ( ( isset( $at[ $pair[0] ] ) || $pair[0] === $owner_file ) && $this->ref_loads( $pair[1], $file ) ) {
					$consider( $pair[0], '' === $pair[1]['scope'] );
				}
			}
		}

		return $best;
	}

	/**
	 * Read a file and note what it loads.
	 *
	 * @param string $from Canonical path.
	 */
	private function index( $from ) {
		if ( isset( $this->indexed[ $from ] ) ) {
			return;
		}
		$this->indexed[ $from ] = true;

		foreach ( $this->refs_of( $from ) as $ref ) {
			if ( $ref['wild'] ) {
				$this->loose[ $from ][] = $ref;
				if ( null === $ref['named'] ) {
					$this->loose_any[] = array( $from, $ref );
				} else {
					foreach ( $ref['named'] as $name ) {
						$this->loose_named[ $name ][] = array( $from, $ref );
					}
				}
			} elseif ( '' !== $ref['target'] && $ref['target'] !== $from ) {
				$main = '' === $ref['scope'];
				if ( $main || ! isset( $this->loaders[ $ref['target'] ][ $from ] ) ) {
					$this->loaders[ $ref['target'] ][ $from ] = $main;
				}
			}
		}
	}

	/**
	 * Move templates loaded from inside a plainly included file under that file.
	 *
	 * WordPress only knows which template was running, not which included
	 * file made the call. When the running template's source does not load
	 * the file but one of its includes does, the include is the parent.
	 */
	private function adopt_loaded_from_includes() {
		foreach ( $this->nodes as $id => $node ) {
			if ( ! $node['php'] || $node['parent'] < 0 || ! isset( $this->owned[ $node['parent'] ] ) ) {
				continue;
			}
			$parent = $this->nodes[ $node['parent'] ];
			if ( '' === $parent['file'] || $this->refers( $parent['file'], $node['file'], false ) ) {
				continue;
			}

			$candidates = $this->owned[ $node['parent'] ];
			for ( $j = count( $candidates ) - 1; $j >= 0; $j-- ) {
				$candidate = $this->nodes[ $candidates[ $j ] ];
				if ( $candidate['at'] < $node['at'] && $this->refers( $candidate['file'], $node['file'], false ) ) {
					$this->nodes[ $id ]['parent'] = $candidates[ $j ];
					break;
				}
			}
		}
	}

	/**
	 * Fill in every node's children, in the order things happened.
	 */
	private function order_children() {
		$this->children = array();
		$keys           = array();

		foreach ( $this->nodes as $id => $node ) {
			if ( $node['parent'] >= 0 ) {
				$this->children[ $node['parent'] ][] = $id;
				// A plain include at position N happened after an event that saw N files.
				$keys[ $id ] = array( $node['at'], $node['raw'] ? 1 : 0, $id );
			}
		}

		foreach ( $this->children as $parent => $ids ) {
			usort(
				$ids,
				static function ( $a, $b ) use ( $keys ) {
					return $keys[ $a ] <=> $keys[ $b ];
				}
			);
			$this->children[ $parent ] = $ids;
		}
	}

	/**
	 * Fold repeated siblings into one node with a count.
	 *
	 * A loop that loads content.php ten times becomes "content.php x10".
	 *
	 * @param int[] $ids Sibling node IDs.
	 * @return int[] The ones that remain.
	 */
	private function merge( array $ids ) {
		$out   = array();
		$first = array();

		foreach ( $ids as $id ) {
			$node = $this->nodes[ $id ];
			$key  = $node['kind'] . '|' . $node['state'] . '|' . $node['block'] . '|' . ( '' !== $node['file'] ? $node['file'] : $node['label'] );

			if ( isset( $first[ $key ] ) ) {
				$keep                       = $first[ $key ];
				$this->nodes[ $keep ]['n'] += $node['n'];
				$this->children[ $keep ]    = array_merge( $this->kids( $keep ), $this->kids( $id ) );
				continue;
			}
			$first[ $key ] = $id;
			$out[]         = $id;
		}

		foreach ( $out as $id ) {
			if ( isset( $this->children[ $id ] ) ) {
				$this->children[ $id ] = $this->merge( $this->children[ $id ] );
			}
		}
		return $out;
	}

	/**
	 * What a file's source can load, read once.
	 *
	 * @param string $file Canonical path.
	 * @return array[]
	 */
	private function refs_of( $file ) {
		if ( isset( $this->refs[ $file ] ) ) {
			return $this->refs[ $file ];
		}

		$refs = array();
		// Only theme files: they are where templates are put together, and there are few of them.
		if ( '.php' === substr( $file, -4 ) && ( $this->in_theme( $file ) || isset( $this->readable[ $file ] ) ) ) {
			$refs = $this->read( $file );
			if ( null === $refs ) {
				$this->unread[ $file ] = true;
				$refs                  = array();
			}
		}

		foreach ( $refs as $i => $ref ) {
			$refs[ $i ] = $this->prepare( $ref );
		}

		$this->refs[ $file ] = $refs;
		return $refs;
	}

	/**
	 * Work out once what a statement can load.
	 *
	 * Adds three fields. 'wild' says whether the file depends on something
	 * only known when the code runs. When it does not, 'target' is the one
	 * file. When it does, 'tests' is what to hold a loaded file against, in
	 * the order WordPress would try: [ pattern, ending, length of the ending ]
	 * for a name that varies, [ '', file, 0 ] for a fixed one, which ends the
	 * list because WordPress stops at the first file that exists. 'named'
	 * lists the file names such a statement is limited to - "inc/" . $x .
	 * "/setup.php" can only load a setup.php - and is null when the name
	 * itself varies.
	 *
	 * @param array $ref A finding from the scanner.
	 * @return array
	 */
	private function prepare( array $ref ) {
		$wild          = TKTemplateTree_Scanner::WILD;
		$ref['wild']   = false;
		$ref['target'] = '';
		$ref['tests']  = array();
		$ref['named']  = null;

		if ( 'path' === $ref['mode'] ) {
			if ( false === strpos( $ref['path'], $wild ) ) {
				$ref['target'] = $this->paths->canon( $ref['path'] );
			} else {
				$ref['wild']    = true;
				$ref['tests'][] = self::test( $ref['path'], '' );
				$ref['named']   = self::names( $ref['tests'] );
			}
			return $ref;
		}

		// By name: WordPress loads the first of the candidates that exists.
		foreach ( $ref['cands'] as $name ) {
			if ( false !== strpos( $name, $wild ) ) {
				$ref['wild']    = true;
				$ref['tests'][] = self::test( $name, $this->theme_dirs );
				continue;
			}
			$found = $this->paths->locate( $name );
			if ( '' !== $found ) {
				$ref['tests'][] = array( '', $found, 0 );
				break;
			}
		}

		if ( ! $ref['wild'] ) {
			$ref['target'] = $ref['tests'] ? $ref['tests'][0][1] : '';
			$ref['tests']  = array();
		} else {
			$ref['named'] = self::names( $ref['tests'] );
		}
		return $ref;
	}

	/**
	 * The file names a statement that varies is limited to.
	 *
	 * @param array[] $tests What prepare() made for the statement.
	 * @return string[]|null Null when the file name itself varies.
	 */
	private static function names( array $tests ) {
		$names = array();
		foreach ( $tests as $test ) {
			// The ending holds the whole file name only when it reaches back past a slash.
			$slash = strrpos( $test[1], '/' );
			if ( false === $slash ) {
				return null;
			}
			$names[ substr( $test[1], $slash + 1 ) ] = true;
		}
		return array_keys( $names );
	}

	/**
	 * What to hold a file against for a path that varies.
	 *
	 * @param string $path   Path containing the scanner's wildcard.
	 * @param string $prefix Pattern for what comes before the path; '' when the path is complete.
	 * @return array{0:string,1:string,2:int} Pattern, the fixed ending, and its length.
	 */
	private static function test( $path, $prefix ) {
		$parts = explode( TKTemplateTree_Scanner::WILD, $path );
		$tail  = end( $parts );

		foreach ( $parts as $i => $part ) {
			$parts[ $i ] = preg_quote( $part, '#' );
		}
		return array( '#^' . $prefix . implode( '.*', $parts ) . '$#', $tail, strlen( $tail ) );
	}

	/**
	 * Read one file's source, or take what an earlier page view found in it.
	 *
	 * @param string $file Canonical path.
	 * @return array[]|null Null when the file is not known and there is no time left to read it.
	 */
	private function read( $file ) {
		if ( null !== $this->cache ) {
			$found = $this->cache->get( $file );
			if ( null !== $found ) {
				++$this->recalled;
				return $found;
			}
		}

		if ( $this->scans >= self::MAX_SCANS || $this->scan_ns >= $this->budget ) {
			return null;
		}

		$began = hrtime( true );
		$refs  = $this->scanner->scan( $file );
		++$this->scans;
		$this->scan_ns += hrtime( true ) - $began;

		if ( null !== $this->cache ) {
			$this->cache->set( $file, $refs );
		}
		return $refs;
	}

	/**
	 * Whether a file's source loads another file.
	 *
	 * @param string $from      The file whose source is looked at.
	 * @param string $file      The file that was loaded.
	 * @param bool   $main_flow Only count statements outside functions.
	 * @return bool
	 */
	private function refers( $from, $file, $main_flow ) {
		if ( '' === $from || $from === $file ) {
			return false;
		}
		$this->index( $from );

		if ( isset( $this->loaders[ $file ][ $from ] ) && ( ! $main_flow || $this->loaders[ $file ][ $from ] ) ) {
			return true;
		}
		if ( isset( $this->loose[ $from ] ) ) {
			foreach ( $this->loose[ $from ] as $ref ) {
				if ( ( ! $main_flow || '' === $ref['scope'] ) && $this->ref_loads( $ref, $file ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether one statement could have loaded a file.
	 *
	 * @param array  $ref  A finding from the scanner, after prepare().
	 * @param string $file Canonical path of a loaded file.
	 * @return bool
	 */
	private function ref_loads( array $ref, $file ) {
		if ( ! $ref['wild'] ) {
			return $ref['target'] === $file;
		}
		foreach ( $ref['tests'] as $test ) {
			if ( '' === $test[0] ) {
				return $test[1] === $file;
			}
			// The ending is compared first: it rules out nearly every file without a pattern match.
			if ( ( 0 === $test[2] || substr( $file, -$test[2] ) === $test[1] ) && preg_match( $test[0], $file ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Add what the source says to a node's children, and what it did not load this time.
	 *
	 * @param int $id Node ID.
	 */
	private function annotate( $id ) {
		$node = $this->nodes[ $id ];
		$kids = $this->kids( $id );

		$readable = 'loaded' === $node['state'] && '' !== $node['file'] && '' === $node['block'];
		$refs     = $readable ? $this->refs_of( $node['file'] ) : array();

		if ( $refs ) {
			$added = array();
			$seen  = array();

			$by_file = array();   // File => the children that are that file.
			$by_name = array();   // File name => the children whose file has that name.
			$others  = array();   // Children with no file: calls that found nothing.
			foreach ( $kids as $kid ) {
				if ( '' !== $this->nodes[ $kid ]['block'] ) {
					continue;
				}
				$file = $this->nodes[ $kid ]['file'];
				if ( '' !== $file && 'missing' !== $this->nodes[ $kid ]['state'] ) {
					$by_file[ $file ][] = $kid;
					$by_name[ substr( $file, (int) strrpos( $file, '/' ) + 1 ) ][] = $kid;
				} else {
					$others[] = $kid;
				}
			}

			foreach ( $refs as $ref ) {
				// Only the children the statement can be about are held against it.
				if ( ! $ref['wild'] ) {
					$try = isset( $by_file[ $ref['target'] ] ) ? array_merge( $by_file[ $ref['target'] ], $others ) : $others;
				} elseif ( null === $ref['named'] ) {
					$try = $kids;
				} else {
					$try = $others;
					foreach ( $ref['named'] as $name ) {
						if ( isset( $by_name[ $name ] ) ) {
							$try = array_merge( $try, $by_name[ $name ] );
						}
					}
				}

				$used = false;
				foreach ( $try as $kid ) {
					if ( ! $this->ref_explains( $ref, $this->nodes[ $kid ] ) ) {
						continue;
					}
					$used = true;
					if ( 0 === $this->nodes[ $kid ]['line'] ) {
						$this->apply_ref( $kid, $ref );
					}
				}
				if ( $used || $ref['weak'] ) {
					continue;
				}

				$skipped = $this->skipped_node( $ref, $id );
				if ( null === $skipped ) {
					continue;
				}
				$key = '' !== $skipped['file'] ? $skipped['file'] : $skipped['label'];
				if ( isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;
				$added[]      = $this->add( $skipped );
			}

			if ( $added ) {
				$this->children[ $id ] = $this->by_line( $kids, $added );
			}
		}

		foreach ( $kids as $kid ) {
			$this->annotate( $kid );
		}
	}

	/**
	 * Say where the call is written for files loaded from inside a function.
	 *
	 * Many themes put a page together from functions hooked to actions: the
	 * template runs do_action(), and a function in another file calls
	 * get_template_part(). WordPress knows which template was running, but
	 * that template's source shows no such call. So the call is looked for
	 * in the functions of every file read so far. It is used only when
	 * exactly one place can have loaded the file.
	 */
	private function explain_from_functions() {
		$exact = array();   // Loaded file => [ file, statement ] pairs that load exactly it.
		$named = array();   // File name => pairs that can only load a file of that name.
		$loose = array();   // Pairs that can load a file of any name.
		foreach ( $this->refs as $file => $refs ) {
			foreach ( $refs as $ref ) {
				if ( '' === $ref['scope'] || $ref['weak'] ) {
					continue;
				}
				if ( ! $ref['wild'] ) {
					if ( '' !== $ref['target'] ) {
						$exact[ $ref['target'] ][] = array( $file, $ref );
					}
				} elseif ( null === $ref['named'] ) {
					$loose[] = array( $file, $ref );
				} else {
					foreach ( $ref['named'] as $name ) {
						$named[ $name ][] = array( $file, $ref );
					}
				}
			}
		}
		if ( ! $exact && ! $named && ! $loose ) {
			return;
		}

		foreach ( $this->nodes as $id => $node ) {
			if ( $node['parent'] < 0 || 'loaded' !== $node['state'] || 0 !== $node['line'] || '' === $node['file'] || '' !== $node['block'] || 'functions' === $node['kind'] ) {
				continue;
			}
			if ( isset( $this->unread[ $this->nodes[ $node['parent'] ]['file'] ] ) ) {
				continue;   // The parent may well hold the call: its source was not read.
			}

			$pairs = isset( $exact[ $node['file'] ] ) ? $exact[ $node['file'] ] : array();
			$name  = substr( $node['file'], (int) strrpos( $node['file'], '/' ) + 1 );
			foreach ( array( isset( $named[ $name ] ) ? $named[ $name ] : array(), $loose ) as $varying ) {
				foreach ( $varying as $pair ) {
					if ( $this->ref_loads( $pair[1], $node['file'] ) ) {
						$pairs[] = $pair;
					}
				}
			}

			$found = null;
			foreach ( $pairs as $pair ) {
				if ( $pair[0] === $node['file'] ) {
					continue;
				}
				if ( null !== $found && ( $found[0] !== $pair[0] || $found[1]['line'] !== $pair[1]['line'] ) ) {
					continue 2;   // Written in more than one place: no telling which one ran.
				}
				$found = $pair;
			}

			if ( null !== $found ) {
				$this->apply_ref( $id, $found[1] );
				if ( $found[0] !== $this->nodes[ $node['parent'] ]['file'] ) {
					$this->nodes[ $id ]['source'] = $found[0];
				}
			}
		}
	}

	/**
	 * Whether a statement in the parent's source accounts for a child node.
	 *
	 * @param array $ref  A finding from the scanner.
	 * @param array $node A child node.
	 * @return bool
	 */
	private function ref_explains( array $ref, array $node ) {
		if ( '' !== $node['block'] ) {
			return false;
		}
		if ( 'missing' === $node['state'] ) {
			return 'locate' === $ref['mode'] && (bool) array_intersect( $ref['cands'], array_map( array( __CLASS__, 'trim_name' ), $node['names'] ) );
		}
		return '' !== $node['file'] && $this->ref_loads( $ref, $node['file'] );
	}

	/**
	 * A template name without a leading slash.
	 *
	 * @param string $name Template name.
	 * @return string
	 */
	private static function trim_name( $name ) {
		return ltrim( str_replace( '\\', '/', $name ), '/' );
	}

	/**
	 * Copy what a statement says onto the node it loaded.
	 *
	 * @param int   $id  Node ID.
	 * @param array $ref A finding from the scanner.
	 */
	private function apply_ref( $id, array $ref ) {
		$node = &$this->nodes[ $id ];

		$node['line']  = (int) $ref['line'];
		$node['cond']  = $ref['cond'];
		$node['else']  = $ref['else'];
		$node['loop']  = $ref['loop'];
		$node['scope'] = $ref['scope'];

		// The line as written says more than the call rebuilt from its arguments.
		$node['via']      = $ref['call'];
		$node['static']   = true;
		$node['inferred'] = false;

		if ( 'include' === $node['kind'] ) {
			$node['kind'] = self::kind_of( $ref['fn'], 'include' );
		}
	}

	/**
	 * The kind of node a loading function produces.
	 *
	 * @param string $fn       Function or keyword.
	 * @param string $fallback Kind for a plain include.
	 * @return string
	 */
	private static function kind_of( $fn, $fallback ) {
		switch ( $fn ) {
			case 'get_header':
				return 'header';
			case 'get_footer':
				return 'footer';
			case 'get_sidebar':
				return 'sidebar';
			case 'comments_template':
				return 'comments';
			case 'get_search_form':
				return 'searchform';
			case 'get_template_part':
			case 'locate_template':
			case 'load_template':
				return 'part';
		}
		return $fallback;
	}

	/**
	 * A node for a file the source could load but did not, this time.
	 *
	 * @param array $ref    A finding from the scanner.
	 * @param int   $parent Node whose source it is in.
	 * @return array|null Node fields; null when there is nothing worth showing.
	 */
	private function skipped_node( array $ref, $parent ) {
		$wild     = TKTemplateTree_Scanner::WILD;
		$in_scope = '' !== $ref['scope'];
		$file     = '';
		$label    = '';
		$exists   = true;

		if ( 'path' === $ref['mode'] ) {
			if ( false !== strpos( $ref['path'], $wild ) ) {
				if ( $in_scope ) {
					return null;
				}
				$label = $ref['path'];
			} else {
				$file   = $this->paths->canon( $ref['path'] );
				$exists = is_file( $file );
			}
		} else {
			$first = reset( $ref['cands'] );
			if ( false !== strpos( $first, $wild ) ) {
				if ( $in_scope ) {
					return null;
				}
				$label = $first;
			} else {
				foreach ( $ref['cands'] as $name ) {
					if ( false === strpos( $name, $wild ) ) {
						$file = $this->paths->locate( $name );
						if ( '' !== $file ) {
							break;
						}
					}
				}
				if ( '' === $file ) {
					if ( $ref['optional'] ) {
						return null;
					}
					$label  = $first;
					$exists = false;
				}
			}
		}

		if ( '' !== $file ) {
			$loaded = isset( $this->position[ $file ] );
			// A plain include leaves no trace of how often it ran or from where, and
			// code inside a function may have run from anywhere. If the file was
			// loaded at all, do not claim this statement was skipped.
			if ( $loaded && ( $in_scope || in_array( $ref['fn'], array( 'include', 'include_once', 'require', 'require_once' ), true ) ) ) {
				return null;
			}
			if ( $file === $this->nodes[ $parent ]['file'] ) {
				return null;
			}
			list( $base ) = $this->paths->classify( $file );
			if ( ! in_array( $base, array( 'theme', 'child', 'parent', 'plugin', 'mu' ), true ) ) {
				return null;   // WordPress's own files are not part of the theme's structure.
			}
		} elseif ( ! $exists && $in_scope ) {
			return null;
		}

		if ( '' !== $label && false !== strpos( $label, $wild ) ) {
			// Show the part that varies as "*", below the theme folder when the path allows it.
			if ( 'path' === $ref['mode'] ) {
				list( $base, $below ) = $this->paths->classify( $label );
				if ( ! in_array( $base, array( 'theme', 'child', 'parent' ), true ) ) {
					return null;
				}
				$label = $below;
			}
			$label = str_replace( $wild, '*', $label );
		}

		return array(
			'parent' => $parent,
			'kind'   => self::kind_of( $ref['fn'], 'include' ),
			'state'  => 'unloaded',
			'file'   => $file,
			'label'  => $label,
			'via'    => $ref['call'],
			'static' => true,
			'line'   => (int) $ref['line'],
			'cond'   => $ref['cond'],
			'else'   => $ref['else'],
			'loop'   => $ref['loop'],
			'scope'  => $ref['scope'],
			'exists' => $exists,
			'n'      => 0,
		);
	}

	/**
	 * Put skipped files among a node's children where their line says.
	 *
	 * @param int[] $kids  Children in the order they were loaded.
	 * @param int[] $added Nodes for files that were not loaded.
	 * @return int[]
	 */
	private function by_line( array $kids, array $added ) {
		foreach ( $added as $id ) {
			$line = $this->nodes[ $id ]['line'];
			$at   = count( $kids );
			foreach ( $kids as $i => $kid ) {
				$other = $this->nodes[ $kid ]['line'];
				if ( $other > 0 && $other > $line ) {
					$at = $i;
					break;
				}
			}
			array_splice( $kids, $at, 0, array( $id ) );
		}
		return $kids;
	}

	/**
	 * A node and everything below it, as the panel reads it.
	 *
	 * @param int   $id    Node ID.
	 * @param array $stats Running totals.
	 * @return array
	 */
	private function export( $id, array &$stats ) {
		$node = $this->nodes[ $id ];
		$out  = array( 'k' => $node['kind'] );

		if ( '' !== $node['file'] ) {
			list( $out['b'], $out['p'] ) = $this->paths->classify( $node['file'] );
		} else {
			if ( ! empty( $node['meta']['db'] ) ) {
				$out['b'] = 'db';
			} elseif ( '' !== $node['block'] && 'template' !== $node['block'] ) {
				$out['b'] = 'none';
			} else {
				$out['b'] = $this->paths->child === $this->paths->parent ? 'theme' : 'child';
			}
		}
		if ( '' !== $node['label'] ) {
			$out['l'] = $node['label'];
		}

		if ( 'loaded' === $node['state'] ) {
			++$stats['loaded'];
		} else {
			$out['s'] = $node['state'];
			++$stats[ $node['state'] ];
		}
		if ( ! $node['exists'] ) {
			$out['x'] = 1;
		}
		if ( $node['n'] > 1 ) {
			$out['n'] = $node['n'];
		}
		if ( $node['inferred'] ) {
			$out['inf'] = 1;
		}

		if ( '' !== $node['via'] && ( $this->show_source || ! $node['static'] ) ) {
			$out['v'] = $node['via'];
		}
		if ( $node['line'] > 0 ) {
			$out['ln'] = $node['line'];
		}
		if ( '' !== $node['source'] ) {
			list( $base, $below ) = $this->paths->classify( $node['source'] );
			$out['in']            = array(
				'b' => $base,
				'p' => $below,
			);
		}
		if ( $this->show_source ) {
			if ( '' !== $node['cond'] ) {
				$out['c'] = $node['cond'];
			}
			if ( '' !== $node['scope'] ) {
				$out['sc'] = $node['scope'];
			}
		}
		if ( $node['else'] ) {
			$out['el'] = 1;
		}
		if ( $node['loop'] ) {
			$out['lp'] = 1;
		}

		foreach ( array( 'title', 'area', 'edit', 'slug' ) as $key ) {
			if ( isset( $node['meta'][ $key ] ) ) {
				$out[ $key ] = $node['meta'][ $key ];
			}
		}
		if ( ! empty( $node['meta']['db'] ) ) {
			$out['db'] = 1;
		}
		if ( isset( $node['meta']['over'] ) ) {
			list( $base, $below ) = $this->paths->classify( $node['meta']['over'] );
			$out['over']          = array(
				'b' => $base,
				'p' => $below,
			);
		}

		$kids = array();
		foreach ( $this->kids( $id ) as $kid ) {
			$kids[] = $this->export( $kid, $stats );
		}
		if ( $kids ) {
			$out['ch'] = $kids;
		}
		return $out;
	}

	/**
	 * The file names WordPress looked for, and which one it took.
	 *
	 * @param int $root ID of the main template's node.
	 * @return array[]
	 */
	private function hierarchy( $root ) {
		$node  = $this->nodes[ $root ];
		$block = 'block-template' === $node['kind'];
		$slug  = $block ? $node['meta']['slug'] : '';
		$out   = array();
		$done  = array();
		$hit   = false;

		foreach ( TKTemplateTree_Tracer::$hierarchy as $entry ) {
			list( $type, $templates ) = $entry;
			if ( isset( $done[ $type ] ) || $hit ) {
				continue;
			}
			$done[ $type ] = true;

			$names = array();
			foreach ( $templates as $name ) {
				$name = (string) $name;
				$mine = false;
				if ( ! $hit ) {
					$mine = $block
						? preg_replace( '/\.php$/', '', $name ) === $slug
						: ( '' !== $node['file'] && $this->paths->locate( $name ) === $node['file'] );
				}
				if ( $mine ) {
					$hit = true;
				}
				$names[] = array(
					'n'   => $block ? preg_replace( '/\.php$/', '.html', $name ) : $name,
					'hit' => $mine,
				);
			}
			$out[] = array(
				'type'  => $type,
				'names' => $names,
			);
		}
		return $out;
	}

	/**
	 * The conditional tags that are true for this page.
	 *
	 * @return string[]
	 */
	private static function conditionals() {
		$out = array();
		foreach ( array( 'is_front_page', 'is_home', 'is_single', 'is_page', 'is_attachment', 'is_singular', 'is_category', 'is_tag', 'is_tax', 'is_author', 'is_date', 'is_post_type_archive', 'is_archive', 'is_search', 'is_404', 'is_paged', 'is_privacy_policy' ) as $tag ) {
			if ( $tag() ) {
				$out[] = $tag;
			}
		}
		return $out;
	}
}
