<?php
/**
 * Records what WordPress loads while it builds the page.
 *
 * @package TakumiTemplateTree
 */

defined( 'ABSPATH' ) || exit;

/**
 * Listens to WordPress's own loading hooks and writes down what happened.
 *
 * Nothing is worked out here. Every callback appends one small entry to a
 * list and returns; TKTemplateTree_Builder turns the list into a tree once
 * the page is finished. Each entry also carries how many files PHP had
 * included at that moment, which is what later lets a plain include be
 * placed under the template that was running when it happened.
 */
final class TKTemplateTree_Tracer {

	/**
	 * What happened, in order. Index 0 of each entry is its type:
	 *
	 *   T  the main template was chosen          [ T, file, count ]
	 *   P  a template part was asked for         [ P, kind, count, candidates, slug, name ]
	 *   B  a template file is about to be loaded [ B, file, count, loader ]
	 *   E  that template file finished           [ E, file, count ]
	 *   b  a block that brings in a template     [ b, block name, count, attributes ]
	 *   e  that block finished                   [ e, block name, count ]
	 *   i  where a template part block came from [ i, source, id, post ID or path ]
	 *
	 * @var array<int,array>
	 */
	public static $events = array();

	/**
	 * Template names WordPress looked for, per query type, in order.
	 *
	 * @var array<int,array{0:string,1:string[]}>
	 */
	public static $hierarchy = array();

	/**
	 * Files WordPress requires itself, without load_template(): path => how.
	 *
	 * @var array<string,string>
	 */
	public static $roles = array();

	/**
	 * Nanoseconds spent in the callbacks below.
	 *
	 * @var int
	 */
	public static $spent = 0;

	/**
	 * Blocks that pull in a template part, a pattern or a synced pattern.
	 *
	 * @var array<string,bool>
	 */
	private static $blocks = array(
		'core/template-part' => true,
		'core/pattern'       => true,
		'core/block'         => true,
	);

	/**
	 * Whether start() has run.
	 *
	 * @var bool
	 */
	private static $started = false;

	/**
	 * Hook everything up. Called once, from template_redirect.
	 */
	public static function start() {
		if ( self::$started ) {
			return;
		}
		self::$started = true;

		add_filter( 'template_include', array( __CLASS__, 'on_template' ), PHP_INT_MAX );

		$types = array( 'index', '404', 'archive', 'author', 'category', 'tag', 'taxonomy', 'date', 'embed', 'home', 'frontpage', 'privacypolicy', 'page', 'paged', 'search', 'single', 'singular', 'attachment' );
		foreach ( $types as $type ) {
			add_filter( $type . '_template_hierarchy', array( __CLASS__, 'on_hierarchy' ), PHP_INT_MAX );
		}

		// As close to the require as possible on both sides.
		add_action( 'wp_before_load_template', array( __CLASS__, 'on_before_load' ), PHP_INT_MAX, 1 );
		add_action( 'wp_after_load_template', array( __CLASS__, 'on_after_load' ), -PHP_INT_MAX, 1 );

		add_action( 'get_template_part', array( __CLASS__, 'on_template_part' ), PHP_INT_MAX, 3 );
		add_action( 'get_header', array( __CLASS__, 'on_get_header' ), PHP_INT_MAX, 1 );
		add_action( 'get_footer', array( __CLASS__, 'on_get_footer' ), PHP_INT_MAX, 1 );
		add_action( 'get_sidebar', array( __CLASS__, 'on_get_sidebar' ), PHP_INT_MAX, 1 );
		add_filter( 'comments_template', array( __CLASS__, 'on_comments_template' ), PHP_INT_MAX );

		add_filter( 'render_block_data', array( __CLASS__, 'on_block_begin' ), PHP_INT_MAX );
		add_filter( 'render_block', array( __CLASS__, 'on_block_end' ), -PHP_INT_MAX, 2 );
		add_action( 'render_block_core_template_part_post', array( __CLASS__, 'on_part_post' ), 10, 3 );
		add_action( 'render_block_core_template_part_file', array( __CLASS__, 'on_part_file' ), 10, 3 );
		add_action( 'render_block_core_template_part_none', array( __CLASS__, 'on_part_none' ), 10, 1 );

		/**
		 * Filters the pairs of actions that other plugins fire around a
		 * template file they include themselves.
		 *
		 * WooCommerce, for one, does not use load_template(); it fires an
		 * action, includes the file, and fires another. Naming the pair here
		 * puts those files in the tree at the right place.
		 *
		 * @param array[] $pairs Each: 'before' and 'after' (action names),
		 *                       'arg' (position of the file path among the
		 *                       action's arguments, from 0) and 'label'
		 *                       (shown as how the file was loaded).
		 */
		$pairs = apply_filters(
			'tktemplatetree_loader_hooks',
			array(
				array(
					'before' => 'woocommerce_before_template_part',
					'after'  => 'woocommerce_after_template_part',
					'arg'    => 2,
					'label'  => 'wc_get_template()',
				),
			)
		);

		foreach ( (array) $pairs as $pair ) {
			if ( ! is_array( $pair ) || empty( $pair['before'] ) || empty( $pair['after'] ) ) {
				continue;
			}
			$arg   = isset( $pair['arg'] ) ? max( 0, (int) $pair['arg'] ) : 0;
			$label = isset( $pair['label'] ) ? (string) $pair['label'] : '';

			add_action(
				(string) $pair['before'],
				static function () use ( $arg, $label ) {
					$args = func_get_args();
					if ( isset( $args[ $arg ] ) && is_string( $args[ $arg ] ) ) {
						self::$events[] = array( 'B', $args[ $arg ], count( get_included_files() ), $label );
					}
				},
				PHP_INT_MAX,
				$arg + 1
			);
			add_action(
				(string) $pair['after'],
				static function () use ( $arg ) {
					$args = func_get_args();
					if ( isset( $args[ $arg ] ) && is_string( $args[ $arg ] ) ) {
						self::$events[] = array( 'E', $args[ $arg ], count( get_included_files() ) );
					}
				},
				-PHP_INT_MAX,
				$arg + 1
			);
		}
	}

	/**
	 * The template file WordPress settled on, or '' before it has.
	 *
	 * @return string
	 */
	public static function template() {
		foreach ( self::$events as $event ) {
			if ( 'T' === $event[0] ) {
				return $event[1];
			}
		}
		return '';
	}

	/**
	 * The template WordPress is about to include.
	 *
	 * @param string $template Path to the template.
	 * @return string Unchanged.
	 */
	public static function on_template( $template ) {
		self::$events[] = array( 'T', is_string( $template ) ? $template : '', count( get_included_files() ) );
		return $template;
	}

	/**
	 * The file names WordPress will look for, for one query type.
	 *
	 * @param string[] $templates Candidate file names, most specific first.
	 * @return string[] Unchanged.
	 */
	public static function on_hierarchy( $templates ) {
		// The filter is "{$type}_template_hierarchy".
		self::$hierarchy[] = array( substr( current_filter(), 0, -19 ), is_array( $templates ) ? $templates : array() );
		return $templates;
	}

	/**
	 * A template file is about to be loaded by load_template().
	 *
	 * @param string $file Path to the file.
	 */
	public static function on_before_load( $file ) {
		$t              = hrtime( true );
		self::$events[] = array( 'B', (string) $file, count( get_included_files() ), '' );
		self::$spent   += hrtime( true ) - $t;
	}

	/**
	 * load_template() has finished with a file.
	 *
	 * @param string $file Path to the file.
	 */
	public static function on_after_load( $file ) {
		$t              = hrtime( true );
		self::$events[] = array( 'E', (string) $file, count( get_included_files() ) );
		self::$spent   += hrtime( true ) - $t;
	}

	/**
	 * A template called get_template_part().
	 *
	 * @param string      $slug      Slug of the part.
	 * @param string|null $name      Name of the specialised part, if any.
	 * @param string[]    $templates File names WordPress will look for.
	 */
	public static function on_template_part( $slug, $name = null, $templates = array() ) {
		self::$events[] = array( 'P', 'part', count( get_included_files() ), is_array( $templates ) ? $templates : array(), (string) $slug, is_string( $name ) ? $name : '' );
	}

	/**
	 * A template called get_header().
	 *
	 * @param string|null $name Name of the specialised header, if any.
	 */
	public static function on_get_header( $name = null ) {
		self::asked_for( 'header', $name );
	}

	/**
	 * A template called get_footer().
	 *
	 * @param string|null $name Name of the specialised footer, if any.
	 */
	public static function on_get_footer( $name = null ) {
		self::asked_for( 'footer', $name );
	}

	/**
	 * A template called get_sidebar().
	 *
	 * @param string|null $name Name of the specialised sidebar, if any.
	 */
	public static function on_get_sidebar( $name = null ) {
		self::asked_for( 'sidebar', $name );
	}

	/**
	 * Record a get_header(), get_footer() or get_sidebar() call.
	 *
	 * @param string      $kind header, footer or sidebar.
	 * @param string|null $name Name passed to the function.
	 */
	private static function asked_for( $kind, $name ) {
		$name      = is_string( $name ) ? $name : '';
		$templates = array();
		if ( '' !== $name ) {
			$templates[] = $kind . '-' . $name . '.php';
		}
		$templates[] = $kind . '.php';

		self::$events[] = array( 'P', $kind, count( get_included_files() ), $templates, $kind, $name );
	}

	/**
	 * The file comments_template() is about to require.
	 *
	 * @param string $file Path to the comments template.
	 * @return string Unchanged.
	 */
	public static function on_comments_template( $file ) {
		if ( is_string( $file ) && '' !== $file ) {
			self::$roles[ $file ] = 'comments';
		}
		return $file;
	}

	/**
	 * A block is about to be rendered.
	 *
	 * Runs for every block on the page, so it does as little as it can for
	 * the ones that are not of interest.
	 *
	 * @param array $block The parsed block.
	 * @return array Unchanged.
	 */
	public static function on_block_begin( $block ) {
		if ( isset( $block['blockName'], self::$blocks[ $block['blockName'] ] ) ) {
			$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
			$keep  = array();
			foreach ( array( 'slug', 'theme', 'area', 'ref' ) as $key ) {
				if ( isset( $attrs[ $key ] ) && is_scalar( $attrs[ $key ] ) ) {
					$keep[ $key ] = $attrs[ $key ];
				}
			}
			self::$events[] = array( 'b', $block['blockName'], count( get_included_files() ), $keep );
		}
		return $block;
	}

	/**
	 * A block has been rendered.
	 *
	 * @param string $content The block's HTML.
	 * @param array  $block   The parsed block.
	 * @return string Unchanged.
	 */
	public static function on_block_end( $content, $block = array() ) {
		if ( isset( $block['blockName'], self::$blocks[ $block['blockName'] ] ) ) {
			self::$events[] = array( 'e', $block['blockName'], count( get_included_files() ) );
		}
		return $content;
	}

	/**
	 * A template part block is using a copy edited in the Site Editor.
	 *
	 * @param string  $id    Template part ID, "theme//slug".
	 * @param array   $attrs Block attributes.
	 * @param WP_Post $post  The wp_template_part post.
	 */
	public static function on_part_post( $id, $attrs = array(), $post = null ) {
		self::$events[] = array( 'i', 'post', (string) $id, $post instanceof WP_Post ? $post->ID : 0 );
	}

	/**
	 * A template part block is using the theme's file.
	 *
	 * @param string $id    Template part ID, "theme//slug".
	 * @param array  $attrs Block attributes.
	 * @param string $path  Path to the file.
	 */
	public static function on_part_file( $id, $attrs = array(), $path = '' ) {
		self::$events[] = array( 'i', 'file', (string) $id, (string) $path );
	}

	/**
	 * A template part block found nothing to show.
	 *
	 * @param string $id Template part ID, "theme//slug".
	 */
	public static function on_part_none( $id ) {
		self::$events[] = array( 'i', 'none', (string) $id, '' );
	}
}
