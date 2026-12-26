<?php
/**
 * Turns file paths into one comparable form and says where a file lives.
 *
 * @package TakumiTemplateTree
 */

defined( 'ABSPATH' ) || exit;

/**
 * Path handling shared by the scanner and the builder.
 *
 * PHP reports included files with symbolic links resolved, WordPress builds
 * template paths from the theme folder as configured, and Windows mixes both
 * kinds of slash. Every path goes through canon() before it is compared, so
 * the same file always has the same name.
 */
final class TKTemplateTree_Paths {

	/**
	 * The active theme's folder.
	 *
	 * @var string
	 */
	public $child;

	/**
	 * The parent theme's folder. Same as $child when there is no child theme.
	 *
	 * @var string
	 */
	public $parent;

	/**
	 * WordPress's own folder, with a trailing slash.
	 *
	 * @var string
	 */
	public $abspath;

	/**
	 * The wp-content folder.
	 *
	 * @var string
	 */
	public $content;

	/**
	 * The plugins folder.
	 *
	 * @var string
	 */
	public $plugins;

	/**
	 * The must-use plugins folder.
	 *
	 * @var string
	 */
	public $mu_plugins;

	/**
	 * Folder prefixes as configured => the same folder as PHP reports it.
	 *
	 * @var array<string,string>
	 */
	private $aliases = array();

	/**
	 * Results of canon(), by input.
	 *
	 * @var array<string,string>
	 */
	private $cache = array();

	/**
	 * Results of locate(), by name.
	 *
	 * @var array<string,string>
	 */
	private $located = array();

	/**
	 * Read the folders once.
	 */
	public function __construct() {
		$this->child      = $this->root( get_stylesheet_directory() );
		$this->parent     = $this->root( get_template_directory() );
		$this->content    = $this->root( WP_CONTENT_DIR );
		$this->plugins    = $this->root( WP_PLUGIN_DIR );
		$this->mu_plugins = $this->root( WPMU_PLUGIN_DIR );
		$this->abspath    = rtrim( $this->root( ABSPATH ), '/' ) . '/';
	}

	/**
	 * Resolve one of the base folders and remember how it was written.
	 *
	 * @param string $dir Folder as WordPress has it.
	 * @return string Resolved folder, forward slashes, no trailing slash.
	 */
	private function root( $dir ) {
		$given = rtrim( str_replace( '\\', '/', (string) $dir ), '/' );
		$real  = realpath( $given );
		$real  = false === $real ? $given : rtrim( str_replace( '\\', '/', $real ), '/' );

		if ( $real !== $given && '' !== $given ) {
			$this->aliases[ $given . '/' ] = $real . '/';
		}
		return $real;
	}

	/**
	 * The one name a file is known by.
	 *
	 * @param string $path Any path to a file, existing or not.
	 * @return string Resolved path with forward slashes.
	 */
	public function canon( $path ) {
		$path = (string) $path;
		if ( isset( $this->cache[ $path ] ) ) {
			return $this->cache[ $path ];
		}

		$real = '' === $path ? false : realpath( $path );
		if ( false !== $real ) {
			$out = str_replace( '\\', '/', $real );
		} else {
			// A file that does not exist cannot be resolved; tidy it by hand.
			$out = self::tidy( str_replace( '\\', '/', $path ) );
			foreach ( $this->aliases as $given => $resolved ) {
				if ( 0 === strpos( $out, $given ) ) {
					$out = $resolved . substr( $out, strlen( $given ) );
					break;
				}
			}
		}

		$this->cache[ $path ] = $out;
		return $out;
	}

	/**
	 * Remove "//", "/./" and "/../" from a path without touching the disk.
	 *
	 * @param string $path Path with forward slashes.
	 * @return string
	 */
	public static function tidy( $path ) {
		if ( false === strpos( $path, '/.' ) && false === strpos( $path, '//' ) ) {
			return $path;
		}

		$lead = '';
		if ( preg_match( '#^(?:[A-Za-z]:)?/#', $path, $m ) ) {
			$lead = $m[0];
			$path = substr( $path, strlen( $lead ) );
		}

		$out = array();
		foreach ( explode( '/', $path ) as $part ) {
			if ( '' === $part || '.' === $part ) {
				continue;
			}
			if ( '..' === $part && $out && '..' !== end( $out ) ) {
				array_pop( $out );
				continue;
			}
			$out[] = $part;
		}
		return $lead . implode( '/', $out );
	}

	/**
	 * Where a file lives.
	 *
	 * @param string $file A path from canon().
	 * @return array{0:string,1:string} The base (child, parent, theme,
	 *                                  plugin, mu, core, content or other)
	 *                                  and the path below it.
	 */
	public function classify( $file ) {
		$has_child = $this->child !== $this->parent;

		if ( 0 === strpos( $file, $this->child . '/' ) ) {
			return array( $has_child ? 'child' : 'theme', substr( $file, strlen( $this->child ) + 1 ) );
		}
		if ( $has_child && 0 === strpos( $file, $this->parent . '/' ) ) {
			return array( 'parent', substr( $file, strlen( $this->parent ) + 1 ) );
		}
		if ( 0 === strpos( $file, $this->plugins . '/' ) ) {
			return array( 'plugin', substr( $file, strlen( $this->plugins ) + 1 ) );
		}
		if ( 0 === strpos( $file, $this->mu_plugins . '/' ) ) {
			return array( 'mu', substr( $file, strlen( $this->mu_plugins ) + 1 ) );
		}
		if ( 0 === strpos( $file, $this->content . '/' ) ) {
			return array( 'content', substr( $file, strlen( $this->content ) + 1 ) );
		}
		if ( 0 === strpos( $file, $this->abspath ) ) {
			return array( 'core', substr( $file, strlen( $this->abspath ) ) );
		}
		// Outside WordPress: the folder is nobody's business.
		return array( 'other', basename( $file ) );
	}

	/**
	 * Find a template the way locate_template() does.
	 *
	 * @param string $name File name below the theme folder.
	 * @return string The file's canonical path, or '' when no theme has it.
	 */
	public function locate( $name ) {
		$name = ltrim( str_replace( '\\', '/', (string) $name ), '/' );
		if ( '' === $name ) {
			return '';
		}
		if ( isset( $this->located[ $name ] ) ) {
			return $this->located[ $name ];
		}

		$tries = array( $this->child . '/' . $name );
		if ( $this->parent !== $this->child ) {
			$tries[] = $this->parent . '/' . $name;
		}
		$tries[] = $this->abspath . WPINC . '/theme-compat/' . $name;

		$found = '';
		foreach ( $tries as $try ) {
			if ( is_file( $try ) ) {
				$found = $this->canon( $try );
				break;
			}
		}

		$this->located[ $name ] = $found;
		return $found;
	}

	/**
	 * A folder's path below wp-content, for display.
	 *
	 * @param string $dir A folder from this object.
	 * @return string
	 */
	public function below_content( $dir ) {
		if ( 0 === strpos( $dir, $this->content . '/' ) ) {
			return substr( $dir, strlen( $this->content ) + 1 );
		}
		return 'themes/' . basename( $dir );
	}
}
