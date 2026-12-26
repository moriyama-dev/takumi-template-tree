<?php
/**
 * Reads a PHP file's source and lists the files it can load.
 *
 * @package TakumiTemplateTree
 */

defined( 'ABSPATH' ) || exit;

/**
 * Finds include/require statements and template-loading calls in a file.
 *
 * The file is only read and split into tokens; it is never run. That is
 * enough to answer two questions the running page cannot: which file an
 * include came from, and which files a template would load under a
 * condition that was false this time.
 *
 * Paths are worked out from what can be known without running anything:
 * string literals, __DIR__, and a handful of WordPress functions whose
 * result is fixed for the active theme. Whatever depends on a variable is
 * kept as a wildcard, so "content-{$type}.php" still matches the file that
 * was actually loaded.
 *
 * This class uses no WordPress function, so it can be tested on its own.
 */
final class TKTemplateTree_Scanner {

	/**
	 * Files larger than this are not read.
	 */
	const MAX_BYTES = 262144;

	/**
	 * How much of a file is_template() looks at.
	 */
	const HEAD_BYTES = 16384;

	/**
	 * Stands for a part of a path that is only known at run time.
	 */
	const WILD = "\0";

	/**
	 * What a file must contain for it to be worth splitting into tokens.
	 *
	 * An include keyword counts when a value follows it: a string, a
	 * variable, a parenthesis, or a name that goes on as a call, a constant
	 * in an expression or a class member. "Include the files below" in a
	 * comment does not.
	 */
	const HINT = '/\b(?:include|require)(?:_once)?(?:\s*[\'"$(\\\\]|\s+[a-z_][\w\\\\]*\s*(?:[(.;,)\[\]]|::|\?>))|\b(?:get_template_part|get_header|get_footer|get_sidebar|get_search_form|comments_template|locate_template|load_template)\s*\(/i';

	/**
	 * The shortest and the longest a name in $loaders can be as written,
	 * a leading backslash included.
	 */
	const NAME_MIN = 10;
	const NAME_MAX = 18;

	/**
	 * Functions that load a template by name.
	 *
	 * @var array<string,bool>
	 */
	private static $loaders = array(
		'get_template_part' => true,
		'get_header'        => true,
		'get_footer'        => true,
		'get_sidebar'       => true,
		'get_search_form'   => true,
		'comments_template' => true,
		'locate_template'   => true,
		'load_template'     => true,
	);

	/**
	 * Functions that print, besides echo and print.
	 *
	 * @var array<string,bool>
	 */
	private static $printers = array(
		'printf'      => true,
		'vprintf'     => true,
		'_e'          => true,
		'_ex'         => true,
		'esc_html_e'  => true,
		'esc_attr_e'  => true,
		'the_title'   => true,
		'the_content' => true,
		'the_excerpt' => true,
	);

	/**
	 * Folders an expression can refer to: child, parent, abspath, content, plugins.
	 *
	 * @var array<string,string>
	 */
	private $dirs;

	/**
	 * Tokens of the file being read: [ id or character, text, line ].
	 *
	 * @var array<int,array>
	 */
	private $t = array();

	/**
	 * Number of tokens.
	 *
	 * @var int
	 */
	private $n = 0;

	/**
	 * The file being read.
	 *
	 * @var string
	 */
	private $file = '';

	/**
	 * Its folder.
	 *
	 * @var string
	 */
	private $dir = '';

	/**
	 * Token ID of a fully qualified name (PHP 8), or -1.
	 *
	 * @var int
	 */
	private $t_fq;

	/**
	 * Token ID of "#[" (PHP 8), or -1.
	 *
	 * @var int
	 */
	private $t_attribute;

	/**
	 * Token ID of "?->" (PHP 8), or -1.
	 *
	 * @var int
	 */
	private $t_nullsafe;

	/**
	 * Token ID of "enum" (PHP 8.1), or -1.
	 *
	 * @var int
	 */
	private $t_enum;

	/**
	 * The tokens the walk does something with: token ID or character => true.
	 *
	 * Everything else - most of any file - is passed over with one lookup.
	 *
	 * @var array<int|string,bool>
	 */
	private $watch = array();

	/**
	 * Set the folders expressions are resolved against.
	 *
	 * @param array<string,string> $dirs Keys: child, parent, abspath, content, plugins. No trailing slashes, except abspath.
	 */
	public function __construct( array $dirs ) {
		$this->dirs = $dirs + array(
			'child'   => '',
			'parent'  => '',
			'abspath' => '',
			'content' => '',
			'plugins' => '',
		);

		$this->t_fq        = defined( 'T_NAME_FULLY_QUALIFIED' ) ? constant( 'T_NAME_FULLY_QUALIFIED' ) : -1;
		$this->t_attribute = defined( 'T_ATTRIBUTE' ) ? constant( 'T_ATTRIBUTE' ) : -1;
		$this->t_nullsafe  = defined( 'T_NULLSAFE_OBJECT_OPERATOR' ) ? constant( 'T_NULLSAFE_OBJECT_OPERATOR' ) : -1;
		$this->t_enum      = defined( 'T_ENUM' ) ? constant( 'T_ENUM' ) : -1;

		$this->watch = array_fill_keys(
			array(
				'(',
				')',
				'[',
				']',
				'{',
				'}',
				';',
				':',
				T_CURLY_OPEN,
				T_DOLLAR_OPEN_CURLY_BRACES,
				T_CLOSE_TAG,
				T_IF,
				T_ELSEIF,
				T_ELSE,
				T_WHILE,
				T_DO,
				T_FOR,
				T_FOREACH,
				T_SWITCH,
				T_ENDIF,
				T_ENDWHILE,
				T_ENDFOR,
				T_ENDFOREACH,
				T_ENDSWITCH,
				T_FUNCTION,
				T_CLASS,
				T_INTERFACE,
				T_TRAIT,
				T_INCLUDE,
				T_INCLUDE_ONCE,
				T_REQUIRE,
				T_REQUIRE_ONCE,
				T_STRING,
				$this->t_fq,
				$this->t_attribute,
				$this->t_enum,
			),
			true
		);
	}

	/**
	 * Whether files can be read at all on this server.
	 *
	 * @return bool
	 */
	public static function available() {
		return function_exists( 'token_get_all' );
	}

	/**
	 * List what a file can load.
	 *
	 * @param string $file Path to a PHP file.
	 * @return array[] One entry per include statement or loading call:
	 *                 line, fn, call, mode ('locate' or 'path'), cands,
	 *                 path, once, weak, optional, cond, else, loop, scope.
	 */
	public function scan( $file ) {
		if ( ! self::available() || ! is_file( $file ) || ! is_readable( $file ) ) {
			return array();
		}

		$size = filesize( $file );
		if ( false === $size || $size > self::MAX_BYTES ) {
			return array();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file of the active theme, read to look at its source.
		$source = file_get_contents( $file );
		if ( false === $source ) {
			return array();
		}

		// Most files load nothing. Splitting them into tokens would be wasted work.
		if ( ! preg_match( self::HINT, $source ) ) {
			return array();
		}

		try {
			$this->tokenize( $source );
			$this->file = str_replace( '\\', '/', $file );
			$this->dir  = dirname( $this->file );
			$refs       = $this->walk();
		} catch ( Throwable $e ) {
			$refs = array();
		}

		$this->t = array();
		$this->n = 0;

		return $refs;
	}

	/**
	 * Whether a file looks like a template: something that prints part of a page.
	 *
	 * A plugin loads many files while a page is rendered: classes, function
	 * libraries, settings. They are how the plugin works, not how the page
	 * is put together. A template is told from them by what comes first in
	 * it: markup or an echo, rather than the declaration of a class, a
	 * function or a namespace. A file with neither is not taken for one.
	 *
	 * Only the start of the file is looked at.
	 *
	 * @param string $file Path to a PHP file.
	 * @return bool
	 */
	public static function is_template( $file ) {
		if ( ! self::available() || ! is_file( $file ) || ! is_readable( $file ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file that PHP has already included, read to tell a template from code.
		$head = file_get_contents( $file, false, null, 0, self::HEAD_BYTES );
		if ( false === $head || '' === $head ) {
			return false;
		}
		if ( strlen( $head ) === self::HEAD_BYTES ) {
			// Stop at a line break, so that no word is cut in two.
			$cut = strrpos( $head, "\n" );
			if ( false !== $cut ) {
				$head = substr( $head, 0, $cut );
			}
		}

		try {
			$tokens = token_get_all( $head );
		} catch ( Throwable $e ) {
			return false;
		}

		$t_enum = defined( 'T_ENUM' ) ? constant( 'T_ENUM' ) : -1;
		$prev   = 0;   // The last token that was not white space or a comment.
		$count  = count( $tokens );

		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			if ( ! is_array( $token ) ) {
				$prev = $token;
				continue;
			}

			$id = $token[0];
			if ( T_WHITESPACE === $id || T_COMMENT === $id || T_DOC_COMMENT === $id ) {
				continue;
			}

			switch ( $id ) {
				case T_INLINE_HTML:
					if ( '' !== trim( $token[1], " \t\r\n\xEF\xBB\xBF" ) ) {
						return true;
					}
					continue 2;

				case T_OPEN_TAG_WITH_ECHO:
				case T_ECHO:
				case T_PRINT:
					return true;

				case T_STRING:
					if ( isset( self::$printers[ strtolower( $token[1] ) ] ) && T_OBJECT_OPERATOR !== $prev && T_DOUBLE_COLON !== $prev && T_FUNCTION !== $prev ) {
						return true;
					}
					break;

				case T_INTERFACE:
				case T_TRAIT:
				case $t_enum:
					return false;

				case T_CLASS:
					if ( T_DOUBLE_COLON !== $prev && T_NEW !== $prev ) {
						return false;
					}
					break;

				case T_NAMESPACE:
				case T_FUNCTION:
					if ( T_USE === $prev ) {
						break;   // "use function …" brings a name in; it declares nothing.
					}
					for ( $k = $i + 1; $k < $count; $k++ ) {
						$next = $tokens[ $k ];
						if ( is_array( $next ) && ( T_WHITESPACE === $next[0] || T_COMMENT === $next[0] || T_DOC_COMMENT === $next[0] ) ) {
							continue;
						}
						if ( '&' === $next || ( is_array( $next ) && '&' === $next[1] ) ) {
							continue;   // function &name()
						}
						if ( is_array( $next ) && T_NS_SEPARATOR !== $next[0] && T_STATIC !== $next[0] && T_VARIABLE !== $next[0] ) {
							return false;   // A name follows: a declaration.
						}
						break;
					}
					break;
			}

			$prev = $id;
		}

		return false;
	}

	/**
	 * Split the source into tokens of one shape.
	 *
	 * @param string $source PHP source.
	 */
	private function tokenize( $source ) {
		$out = array();
		foreach ( token_get_all( $source ) as $token ) {
			// A single character comes as a string. Its line is never asked for.
			$out[] = is_array( $token ) ? $token : array( $token, $token );
		}
		$this->t = $out;
		$this->n = count( $out );
	}

	/**
	 * Go through the tokens once.
	 *
	 * Keeps a stack of the blocks the current position is inside (if, loop,
	 * function and so on), so that every finding can say under which
	 * condition it runs.
	 *
	 * @return array[]
	 */
	private function walk() {
		$t          = $this->t;
		$n          = $this->n;
		$refs       = array();
		$stack      = array();
		$defer      = array();   // Token index => block to open when the walk gets there.
		$paren      = 0;
		$pending    = null;      // A function or class whose body has not opened yet: [ label, paren depth, type ].
		$last_if    = '';
		$skip_calls = -1;
		$watch      = $this->watch;

		for ( $i = 0; $i < $n; $i++ ) {
			$id = $t[ $i ][0];
			if ( ! isset( $watch[ $id ] ) ) {
				continue;
			}
			if ( T_STRING === $id ) {
				// Nearly every name in a file ends here: it is too short or too long to be a loading function.
				$length = strlen( $t[ $i ][1] );
				if ( $length < self::NAME_MIN || $length > self::NAME_MAX ) {
					continue;
				}
			}

			if ( ! is_int( $id ) ) {
				if ( '(' === $id || '[' === $id ) {
					++$paren;
				} elseif ( ')' === $id || ']' === $id ) {
					--$paren;
					if ( isset( $defer[ $i ] ) ) {
						// A condition without braces: its body is the next statement.
						$stack[] = $defer[ $i ];
					}
				} elseif ( '{' === $id ) {
					if ( isset( $defer[ $i ] ) ) {
						$stack[] = $defer[ $i ];
					} elseif ( null !== $pending && $paren === $pending[1] ) {
						$stack[] = self::block( $pending[2], 'brace', $pending[0], $paren );
						$pending = null;
					} else {
						$stack[] = self::block( 'other', 'brace', '', $paren );
					}
				} elseif ( '}' === $id ) {
					self::end_statements( $stack, null, $last_if );
					$closed = array_pop( $stack );
					if ( $closed && 'if' === $closed['type'] ) {
						$last_if = $closed['cond'];
					}
					// "if ( $a ) foreach ( $b as $c ) { … }": the outer statement ends with the block.
					if ( $closed && in_array( $closed['type'], array( 'if', 'loop', 'switch' ), true ) ) {
						self::end_statements( $stack, $paren, $last_if );
					}
				} elseif ( ';' === $id ) {
					if ( null !== $pending && $paren === $pending[1] ) {
						$pending = null;   // A declaration without a body.
					}
					self::end_statements( $stack, $paren, $last_if );
				} elseif ( ':' === $id && isset( $defer[ $i ] ) ) {
					$stack[] = $defer[ $i ];
				}
				continue;
			}

			switch ( $id ) {
				case T_CURLY_OPEN:
				case T_DOLLAR_OPEN_CURLY_BRACES:
					// "{$var}" inside a string closes with a plain "}".
					$stack[] = self::block( 'other', 'brace', '', $paren );
					break;

				case T_CLOSE_TAG:
					// A closing PHP tag ends a statement the way ";" does.
					self::end_statements( $stack, $paren, $last_if );
					break;

				case T_IF:
				case T_ELSEIF:
				case T_WHILE:
				case T_FOR:
				case T_FOREACH:
				case T_SWITCH:
					$open = $this->next( $i + 1 );
					if ( $open >= $n || '(' !== $t[ $open ][0] ) {
						break;
					}
					$close = $this->match( $open );
					if ( $close < 0 ) {
						break;
					}
					// The condition's text is only put together if something is found under it.
					$cond  = array( $i, $close );
					$after = $this->next( $close + 1 );
					$tok   = $after < $n ? $t[ $after ][0] : '';
					$type  = ( T_IF === $id || T_ELSEIF === $id ) ? 'if' : ( T_SWITCH === $id ? 'switch' : 'loop' );

					if ( T_ELSEIF === $id && ':' === $tok && $stack ) {
						$top = count( $stack ) - 1;
						if ( 'alt' === $stack[ $top ]['style'] ) {
							// "elseif ( … ):" carries on the same if … endif.
							$stack[ $top ]['cond'] = $cond;
							$stack[ $top ]['else'] = false;
							break;
						}
					}

					if ( '{' === $tok ) {
						$defer[ $after ] = self::block( $type, 'brace', $cond, $paren );
					} elseif ( ':' === $tok ) {
						$defer[ $after ] = self::block( $type, 'alt', $cond, $paren );
					} else {
						$defer[ $close ] = self::block( $type, 'stmt', $cond, $paren );
					}
					break;

				case T_ELSE:
					$after = $this->next( $i + 1 );
					$tok   = $after < $n ? $t[ $after ][0] : '';
					if ( T_IF === $tok ) {
						break;   // "else if": the if that follows takes over.
					}
					if ( ':' === $tok ) {
						if ( $stack && 'alt' === $stack[ count( $stack ) - 1 ]['style'] ) {
							$stack[ count( $stack ) - 1 ]['else'] = true;
						}
						break;
					}
					$block         = self::block( 'if', '{' === $tok ? 'brace' : 'stmt', $last_if, $paren );
					$block['else'] = true;
					if ( '{' === $tok ) {
						$defer[ $after ] = $block;
					} else {
						$stack[] = $block;
					}
					break;

				case T_DO:
					$after = $this->next( $i + 1 );
					if ( $after < $n && '{' === $t[ $after ][0] ) {
						$defer[ $after ] = self::block( 'loop', 'brace', 'do', $paren );
					}
					break;

				case T_ENDIF:
				case T_ENDWHILE:
				case T_ENDFOR:
				case T_ENDFOREACH:
				case T_ENDSWITCH:
					while ( $stack ) {
						$closed = array_pop( $stack );
						if ( 'alt' === $closed['style'] ) {
							if ( 'if' === $closed['type'] ) {
								$last_if = $closed['cond'];
							}
							break;
						}
					}
					break;

				case T_FUNCTION:
					$k = $this->next( $i + 1 );
					if ( $k < $n && '&' === $t[ $k ][1] ) {
						$k = $this->next( $k + 1 );
					}
					$label   = ( $k < $n && T_STRING === $t[ $k ][0] ) ? $t[ $k ][1] . '()' : 'function () {…}';
					$pending = array( $label, $paren, 'function' );
					break;

				case T_CLASS:
				case T_INTERFACE:
				case T_TRAIT:
					$prev = $this->prev( $i - 1 );
					if ( $prev >= 0 && T_DOUBLE_COLON === $t[ $prev ][0] ) {
						break;   // Foo::class
					}
					$pending = array( '', $paren, 'class' );
					break;

				case T_INCLUDE:
				case T_INCLUDE_ONCE:
				case T_REQUIRE:
				case T_REQUIRE_ONCE:
					$end = $this->expression_end( $i + 1 );
					$ref = $this->include_ref( $i, $end, T_INCLUDE_ONCE === $id || T_REQUIRE_ONCE === $id );
					if ( $ref ) {
						$refs[] = $ref + $this->context( $stack );
					}
					$skip_calls = max( $skip_calls, $end );
					break;

				case T_STRING:
				case $this->t_fq:
					if ( $i <= $skip_calls ) {
						break;   // Part of an include expression that is already recorded.
					}
					$name = strtolower( ltrim( $t[ $i ][1], '\\' ) );
					if ( ! isset( self::$loaders[ $name ] ) ) {
						break;
					}
					$open = $this->next( $i + 1 );
					if ( $open >= $n || '(' !== $t[ $open ][0] || ! $this->is_plain_call( $i ) ) {
						break;
					}
					$close = $this->match( $open );
					if ( $close < 0 ) {
						break;
					}
					$ref = $this->call_ref( $name, $i, $open, $close );
					if ( $ref ) {
						$refs[] = $ref + $this->context( $stack );
						if ( 'load_template' === $name ) {
							// load_template( locate_template( … ) ) is one load, not two.
							$skip_calls = max( $skip_calls, $close );
						}
					}
					break;

				case $this->t_attribute:
					++$paren;   // "#[" closes with a plain "]".
					break;

				case $this->t_enum:
					$pending = array( '', $paren, 'class' );
					break;
			}
		}

		return $refs;
	}

	/**
	 * A block the walk is inside.
	 *
	 * @param string $type  if, loop, switch, function, class or other.
	 * @param string $style brace, alt ("if: … endif") or stmt (no braces).
	 * @param string|int[] $cond The condition's source or, until it is needed, the first and
	 *                           last token of it; for a function, its name.
	 * @param int    $paren Parenthesis depth where it started.
	 * @return array
	 */
	private static function block( $type, $style, $cond, $paren ) {
		return array(
			'type'  => $type,
			'style' => $style,
			'cond'  => $cond,
			'paren' => $paren,
			'else'  => false,
		);
	}

	/**
	 * Close conditions without braces whose single statement just ended.
	 *
	 * @param array    $stack   The block stack.
	 * @param int|null $paren   Only close those opened at this depth; null closes all on top.
	 * @param string   $last_if Receives the condition of the last if closed.
	 */
	private static function end_statements( array &$stack, $paren, &$last_if ) {
		while ( $stack ) {
			$top = $stack[ count( $stack ) - 1 ];
			if ( 'stmt' !== $top['style'] || ( null !== $paren && $top['paren'] !== $paren ) ) {
				return;
			}
			array_pop( $stack );
			if ( 'if' === $top['type'] && ! $top['else'] ) {
				$last_if = $top['cond'];
			}
		}
	}

	/**
	 * Under what a position in the file runs.
	 *
	 * @param array $stack The block stack at that position.
	 * @return array{cond:string,else:bool,loop:bool,scope:string}
	 */
	private function context( array $stack ) {
		$out = array(
			'cond'  => '',
			'else'  => false,
			'loop'  => false,
			'scope' => '',
		);

		for ( $j = count( $stack ) - 1; $j >= 0; $j-- ) {
			$block = $stack[ $j ];
			if ( 'function' === $block['type'] ) {
				// Conditions around a function do not decide when its body runs.
				$out['scope'] = $block['cond'];
				break;
			}
			if ( 'class' === $block['type'] ) {
				break;
			}
			if ( 'loop' === $block['type'] ) {
				$out['loop'] = true;
			}
			if ( '' === $out['cond'] && in_array( $block['type'], array( 'if', 'switch', 'loop' ), true ) ) {
				$out['cond'] = is_array( $block['cond'] ) ? $this->text( $block['cond'][0], $block['cond'][1] ) : $block['cond'];
				$out['else'] = $block['else'];
			}
		}
		return $out;
	}

	/**
	 * Describe an include or require statement.
	 *
	 * @param int  $i    Index of the keyword.
	 * @param int  $end  Index of the last token of its expression.
	 * @param bool $once Whether it is include_once or require_once.
	 * @return array|null
	 */
	private function include_ref( $i, $end, $once ) {
		if ( $end <= $i ) {
			return null;
		}
		$value = $this->value( $i + 1, $end );

		$ref = array(
			'line'     => $this->t[ $i ][2],
			'fn'       => strtolower( $this->t[ $i ][1] ),
			'call'     => $this->text( $i, $end ),
			'mode'     => 'path',
			'cands'    => array(),
			'path'     => '',
			'once'     => $once,
			'weak'     => false,
			'optional' => false,
		);

		if ( null !== $value['locate'] && '' === str_replace( self::WILD, '', $value['s'] ) ) {
			$ref['mode']  = 'locate';
			$ref['cands'] = self::names( $value['locate'] );
			return $ref['cands'] ? $ref : null;
		}

		$ref['path'] = $this->as_path( $value['s'] );
		return '' === $ref['path'] ? null : $ref;
	}

	/**
	 * Describe a call to one of the template-loading functions.
	 *
	 * @param string $name  Function name, lower case.
	 * @param int    $i     Index of the name.
	 * @param int    $open  Index of "(".
	 * @param int    $close Index of ")".
	 * @return array|null
	 */
	private function call_ref( $name, $i, $open, $close ) {
		$args = $this->arguments( $open, $close );

		$ref = array(
			'line'     => $this->t[ $i ][2],
			'fn'       => $name,
			'call'     => $this->text( $i, $close ),
			'mode'     => 'locate',
			'cands'    => array(),
			'path'     => '',
			'once'     => false,
			'weak'     => false,
			'optional' => false,
		);

		switch ( $name ) {
			case 'get_template_part':
				if ( ! isset( $args[0] ) ) {
					return null;
				}
				$slug = $this->value( $args[0][0], $args[0][1] )['s'];
				if ( '' === str_replace( self::WILD, '', $slug ) ) {
					return null;   // Nothing is known about it.
				}
				$part = isset( $args[1] ) ? $this->value( $args[1][0], $args[1][1] )['s'] : '';
				if ( '' !== $part ) {
					$ref['cands'][] = $slug . '-' . $part . '.php';
				}
				$ref['cands'][] = $slug . '.php';
				break;

			case 'get_header':
			case 'get_footer':
			case 'get_sidebar':
				$kind = substr( $name, 4 );
				$part = isset( $args[0] ) ? $this->value( $args[0][0], $args[0][1] )['s'] : '';
				if ( '' !== $part ) {
					$ref['cands'][] = $kind . '-' . $part . '.php';
				}
				$ref['cands'][] = $kind . '.php';
				break;

			case 'get_search_form':
				// Without the file WordPress prints its own form, so its absence is not a mistake.
				$ref['cands'][]  = 'searchform.php';
				$ref['optional'] = true;
				break;

			case 'comments_template':
				$file = isset( $args[0] ) ? $this->value( $args[0][0], $args[0][1] )['s'] : '/comments.php';
				if ( '' === str_replace( self::WILD, '', $file ) ) {
					return null;
				}
				$ref['cands'][]  = $file;
				$ref['optional'] = true;
				break;

			case 'locate_template':
				if ( ! isset( $args[0] ) ) {
					return null;
				}
				$ref['cands'] = $this->name_list( $args[0][0], $args[0][1] );
				// Without "true" it only finds the file; what loads it is elsewhere.
				$ref['weak'] = ! isset( $args[1] ) || 'true' !== strtolower( trim( $this->text( $args[1][0], $args[1][1] ) ) );
				$ref['once'] = ! isset( $args[2] ) || 'false' !== strtolower( trim( $this->text( $args[2][0], $args[2][1] ) ) );
				break;

			case 'load_template':
				if ( ! isset( $args[0] ) ) {
					return null;
				}
				$value       = $this->value( $args[0][0], $args[0][1] );
				$ref['once'] = ! isset( $args[1] ) || 'false' !== strtolower( trim( $this->text( $args[1][0], $args[1][1] ) ) );
				if ( null !== $value['locate'] && '' === str_replace( self::WILD, '', $value['s'] ) ) {
					$ref['cands'] = $value['locate'];
					break;
				}
				$ref['mode'] = 'path';
				$ref['path'] = $this->as_path( $value['s'] );
				return '' === $ref['path'] ? null : $ref;
		}

		$ref['cands'] = self::names( $ref['cands'] );
		return $ref['cands'] ? $ref : null;
	}

	/**
	 * Clean up template names and drop the ones nothing is known about.
	 *
	 * @param string[] $names Names below the theme folder.
	 * @return string[]
	 */
	private static function names( array $names ) {
		$out = array();
		foreach ( $names as $name ) {
			$name = ltrim( str_replace( '\\', '/', (string) $name ), '/' );
			if ( '' !== str_replace( array( self::WILD, '.php', '-' ), '', $name ) ) {
				$out[] = $name;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Turn an evaluated expression into a file path, if it can be one.
	 *
	 * @param string $s Evaluated expression; may contain wildcards.
	 * @return string '' when nothing useful is known.
	 */
	private function as_path( $s ) {
		if ( '' === str_replace( self::WILD, '', $s ) ) {
			return '';
		}
		$s = str_replace( '\\', '/', $s );

		if ( self::WILD !== $s[0] && ! preg_match( '#^(?:[A-Za-z]:)?/#', $s ) ) {
			// A relative path: PHP looks next to the including file.
			$s = $this->dir . '/' . $s;
		}
		return TKTemplateTree_Paths::tidy( $s );
	}

	/**
	 * Work out what an expression evaluates to, as far as that is fixed.
	 *
	 * @param int $from First token.
	 * @param int $to   Last token.
	 * @return array{s:string,locate:?array} The string, with wildcards for
	 *                                       unknown parts, and the template
	 *                                       names when the expression asks
	 *                                       WordPress to find a template.
	 */
	private function value( $from, $to ) {
		$s      = '';
		$locate = null;
		$i      = $from;

		while ( $i <= $to ) {
			$id   = $this->t[ $i ][0];
			$text = $this->t[ $i ][1];

			if ( T_WHITESPACE === $id || T_COMMENT === $id || T_DOC_COMMENT === $id || '.' === $id ) {
				++$i;
				continue;
			}

			if ( T_CONSTANT_ENCAPSED_STRING === $id ) {
				$s .= self::unquote( $text );
				++$i;
				continue;
			}

			if ( T_DIR === $id ) {
				$s .= $this->dir;
				++$i;
				continue;
			}

			if ( T_FILE === $id ) {
				$s .= $this->file;
				++$i;
				continue;
			}

			if ( T_LNUMBER === $id ) {
				$s .= $text;
				++$i;
				continue;
			}

			if ( '"' === $id ) {
				// A string with variables in it: keep the fixed pieces.
				$j = $i + 1;
				while ( $j <= $to && '"' !== $this->t[ $j ][0] ) {
					$s .= T_ENCAPSED_AND_WHITESPACE === $this->t[ $j ][0] ? stripcslashes( $this->t[ $j ][1] ) : self::WILD;
					++$j;
				}
				$i = $j + 1;
				continue;
			}

			if ( '(' === $id ) {
				$close = $this->match( $i );
				if ( $close < 0 || $close > $to ) {
					$s .= self::WILD;
					break;
				}
				$inner = $this->value( $i + 1, $close - 1 );
				$s    .= $inner['s'];
				if ( null !== $inner['locate'] ) {
					$locate = $inner['locate'];
				}
				$i = $close + 1;
				continue;
			}

			if ( T_STRING === $id || $this->t_fq === $id ) {
				$open = $this->next( $i + 1 );
				if ( $open <= $to && '(' === $this->t[ $open ][0] ) {
					$close = $this->match( $open );
					if ( $close < 0 || $close > $to ) {
						$s .= self::WILD;
						break;
					}
					$result = $this->call_value( strtolower( ltrim( $text, '\\' ) ), $this->arguments( $open, $close ) );
					$s     .= $result['s'];
					if ( null !== $result['locate'] ) {
						$locate = $result['locate'];
					}
					$i = $close + 1;
					continue;
				}

				$s .= $this->constant_value( ltrim( $text, '\\' ) );
				++$i;
				continue;
			}

			// A variable or an operator: not knowable without running the code.
			$s .= self::WILD;
			$i  = $this->term_end( $i, $to ) + 1;
		}

		return array(
			's'      => preg_replace( '/\x00+/', self::WILD, $s ),
			'locate' => $locate,
		);
	}

	/**
	 * What a function call evaluates to inside a path.
	 *
	 * @param string $name Function name, lower case.
	 * @param array  $args Token ranges of its arguments.
	 * @return array{s:string,locate:?array}
	 */
	private function call_value( $name, array $args ) {
		$first = isset( $args[0] ) ? $this->value( $args[0][0], $args[0][1] )['s'] : null;
		$known = null !== $first && '' !== $first && false === strpos( $first, self::WILD );
		$out   = array(
			's'      => self::WILD,
			'locate' => null,
		);

		switch ( $name ) {
			case 'dirname':
				$levels = 1;
				if ( isset( $args[1] ) ) {
					$given  = $this->value( $args[1][0], $args[1][1] )['s'];
					$levels = ctype_digit( $given ) ? (int) $given : 0;
				}
				if ( $known && $levels > 0 ) {
					$out['s'] = dirname( str_replace( '\\', '/', $first ), $levels );
				}
				break;

			case 'get_template_directory':
				$out['s'] = $this->dirs['parent'];
				break;

			case 'get_stylesheet_directory':
				$out['s'] = $this->dirs['child'];
				break;

			case 'get_parent_theme_file_path':
				$out['s'] = $this->dirs['parent'] . ( null === $first ? '' : '/' . ltrim( $first, '/' ) );
				break;

			case 'get_theme_file_path':
				if ( null === $first ) {
					$out['s'] = $this->dirs['child'];
				} else {
					// Child theme first, then the parent: the same search locate_template() does.
					$out['s']      = '';
					$out['locate'] = array( $first );
				}
				break;

			case 'locate_template':
				$out['s']      = '';
				$out['locate'] = isset( $args[0] ) ? $this->name_list( $args[0][0], $args[0][1] ) : array();
				break;

			case 'plugin_dir_path':
				if ( $known ) {
					$out['s'] = rtrim( dirname( str_replace( '\\', '/', $first ) ), '/' ) . '/';
				}
				break;

			case 'trailingslashit':
				if ( null !== $first ) {
					$out['s'] = rtrim( $first, '/\\' ) . '/';
				}
				break;

			case 'untrailingslashit':
				if ( null !== $first ) {
					$out['s'] = rtrim( $first, '/\\' );
				}
				break;

			case 'wp_normalize_path':
			case 'realpath':
				if ( null !== $first ) {
					$out['s'] = $first;
				}
				break;
		}

		return $out;
	}

	/**
	 * What a constant evaluates to inside a path.
	 *
	 * @param string $name Constant name as written.
	 * @return string
	 */
	private function constant_value( $name ) {
		switch ( $name ) {
			case 'TEMPLATEPATH':
				return $this->dirs['parent'];
			case 'STYLESHEETPATH':
				return $this->dirs['child'];
			case 'ABSPATH':
				return $this->dirs['abspath'];
			case 'WP_CONTENT_DIR':
				return $this->dirs['content'];
			case 'WP_PLUGIN_DIR':
				return $this->dirs['plugins'];
			case 'WPINC':
				return 'wp-includes';
			case 'DIRECTORY_SEPARATOR':
				return '/';
		}
		if ( in_array( strtolower( $name ), array( 'true', 'false', 'null' ), true ) ) {
			return '';
		}
		return self::WILD;
	}

	/**
	 * Template names given as a string or as an array of strings.
	 *
	 * @param int $from First token of the argument.
	 * @param int $to   Last token of the argument.
	 * @return string[]
	 */
	private function name_list( $from, $to ) {
		$first = $this->next( $from );
		if ( $first > $to ) {
			return array();
		}

		$open = -1;
		if ( '[' === $this->t[ $first ][0] ) {
			$open = $first;
		} elseif ( T_ARRAY === $this->t[ $first ][0] ) {
			$open = $this->next( $first + 1 );
		}

		if ( $open >= 0 && $open <= $to ) {
			$close = $this->match( $open );
			if ( $close < 0 || $close > $to ) {
				return array();
			}
			$out = array();
			foreach ( $this->arguments( $open, $close ) as $item ) {
				$out[] = $this->value( $item[0], $item[1] )['s'];
			}
			return $out;
		}

		$value = $this->value( $from, $to );
		return null !== $value['locate'] ? $value['locate'] : array( $value['s'] );
	}

	/**
	 * Split the tokens between two brackets at the top-level commas.
	 *
	 * @param int $open  Index of the opening bracket.
	 * @param int $close Index of the closing bracket.
	 * @return array<int,array{0:int,1:int}> First and last token of each item.
	 */
	private function arguments( $open, $close ) {
		$out   = array();
		$depth = 0;
		$from  = $open + 1;

		for ( $i = $open + 1; $i < $close; $i++ ) {
			$id = $this->t[ $i ][0];
			if ( '(' === $id || '[' === $id || '{' === $id || T_CURLY_OPEN === $id || T_DOLLAR_OPEN_CURLY_BRACES === $id || $this->t_attribute === $id ) {
				++$depth;
			} elseif ( ')' === $id || ']' === $id || '}' === $id ) {
				--$depth;
			} elseif ( ',' === $id && 0 === $depth ) {
				$out[] = array( $from, $i - 1 );
				$from  = $i + 1;
			}
		}
		if ( $this->next( $from ) < $close ) {
			$out[] = array( $from, $close - 1 );
		}
		return $out;
	}

	/**
	 * Find where the expression after include/require ends.
	 *
	 * @param int $from First token after the keyword.
	 * @return int Index of the expression's last token.
	 */
	private function expression_end( $from ) {
		$depth = 0;
		for ( $i = $from; $i < $this->n; $i++ ) {
			$id = $this->t[ $i ][0];
			if ( '(' === $id || '[' === $id || '{' === $id || T_CURLY_OPEN === $id || T_DOLLAR_OPEN_CURLY_BRACES === $id ) {
				++$depth;
			} elseif ( ')' === $id || ']' === $id || '}' === $id ) {
				if ( 0 === $depth ) {
					return $i - 1;
				}
				--$depth;
			} elseif ( 0 === $depth && ( ';' === $id || ',' === $id || T_CLOSE_TAG === $id ) ) {
				return $i - 1;
			}
		}
		return $this->n - 1;
	}

	/**
	 * Find where one operand of a "." ends.
	 *
	 * @param int $from First token of the operand.
	 * @param int $to   Last token of the whole expression.
	 * @return int
	 */
	private function term_end( $from, $to ) {
		$depth = 0;
		for ( $i = $from; $i <= $to; $i++ ) {
			$id = $this->t[ $i ][0];
			if ( '(' === $id || '[' === $id || '{' === $id || T_CURLY_OPEN === $id || T_DOLLAR_OPEN_CURLY_BRACES === $id ) {
				++$depth;
			} elseif ( ')' === $id || ']' === $id || '}' === $id ) {
				--$depth;
			} elseif ( '.' === $id && 0 === $depth && $i > $from ) {
				return $i - 1;
			}
		}
		return $to;
	}

	/**
	 * Find the bracket that closes the one at $open.
	 *
	 * @param int $open Index of "(" or "[".
	 * @return int Index of its partner, or -1.
	 */
	private function match( $open ) {
		$depth = 0;
		for ( $i = $open; $i < $this->n; $i++ ) {
			$id = $this->t[ $i ][0];
			if ( '(' === $id || '[' === $id || $this->t_attribute === $id ) {
				++$depth;
			} elseif ( ')' === $id || ']' === $id ) {
				--$depth;
				if ( 0 === $depth ) {
					return $i;
				}
			}
		}
		return -1;
	}

	/**
	 * Index of the next token that is not white space or a comment.
	 *
	 * @param int $i Where to start looking.
	 * @return int The index, or the token count when there is none.
	 */
	private function next( $i ) {
		while ( $i < $this->n ) {
			$id = $this->t[ $i ][0];
			if ( T_WHITESPACE !== $id && T_COMMENT !== $id && T_DOC_COMMENT !== $id ) {
				return $i;
			}
			++$i;
		}
		return $this->n;
	}

	/**
	 * Index of the previous token that is not white space or a comment.
	 *
	 * @param int $i Where to start looking.
	 * @return int The index, or -1 when there is none.
	 */
	private function prev( $i ) {
		while ( $i >= 0 ) {
			$id = $this->t[ $i ][0];
			if ( T_WHITESPACE !== $id && T_COMMENT !== $id && T_DOC_COMMENT !== $id ) {
				return $i;
			}
			--$i;
		}
		return -1;
	}

	/**
	 * Whether the name at $i is a call to a global function.
	 *
	 * Rules out methods, declarations and functions in another namespace.
	 *
	 * @param int $i Index of the name.
	 * @return bool
	 */
	private function is_plain_call( $i ) {
		$prev = $this->prev( $i - 1 );
		if ( $prev < 0 ) {
			return true;
		}
		$id = $this->t[ $prev ][0];

		if ( T_OBJECT_OPERATOR === $id || T_DOUBLE_COLON === $id || T_FUNCTION === $id || T_NEW === $id || $this->t_nullsafe === $id ) {
			return false;
		}
		if ( T_NS_SEPARATOR === $id ) {
			// "\get_header()" is the global function; "Theme\get_header()" is not.
			$before = $this->prev( $prev - 1 );
			return $before < 0 || T_STRING !== $this->t[ $before ][0];
		}
		return true;
	}

	/**
	 * The source between two tokens, on one line.
	 *
	 * @param int $from First token.
	 * @param int $to   Last token.
	 * @return string
	 */
	private function text( $from, $to ) {
		$out = '';
		for ( $i = $from; $i <= $to && $i < $this->n; $i++ ) {
			$id = $this->t[ $i ][0];
			if ( T_COMMENT === $id || T_DOC_COMMENT === $id ) {
				continue;
			}
			$out .= $this->t[ $i ][1];
		}
		$out = trim( preg_replace( '/\s+/', ' ', $out ) );

		if ( strlen( $out ) > 160 ) {
			$out = substr( $out, 0, 157 ) . '...';
		}
		return $out;
	}

	/**
	 * The value of a quoted string without variables.
	 *
	 * @param string $text The token, quotes included.
	 * @return string
	 */
	private static function unquote( $text ) {
		$body = substr( $text, 1, -1 );
		if ( "'" === $text[0] ) {
			return str_replace( array( "\\'", '\\\\' ), array( "'", '\\' ), $body );
		}
		return stripcslashes( $body );
	}
}
