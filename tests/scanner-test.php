<?php
/**
 * Tests for the source reader. Runs on plain PHP, without WordPress:
 *
 *     php tests/scanner-test.php
 *
 * bin/dev-site.sh unit runs it in a container for each PHP version at hand.
 *
 * @package TakumiTemplateTree
 */

// phpcs:disable -- A command-line test script, not part of the plugin.

define( 'ABSPATH', '/wp/' );

require __DIR__ . '/../includes/class-tktemplatetree-paths.php';
require __DIR__ . '/../includes/class-tktemplatetree-scanner.php';

$passed = 0;
$failed = 0;

function expect( $what, $actual, $wanted ) {
	global $passed, $failed;
	if ( $actual === $wanted ) {
		++$passed;
		return;
	}
	++$failed;
	echo '  FAIL  ' . $what . "\n        got:    " . json_encode( $actual, JSON_UNESCAPED_SLASHES ) . "\n        wanted: " . json_encode( $wanted, JSON_UNESCAPED_SLASHES ) . "\n";
}

$work = sys_get_temp_dir() . '/ttt-scan-' . getmypid();
mkdir( $work . '/theme/inc', 0700, true );
$dir = $work . '/theme/inc';

$scanner = new TKTemplateTree_Scanner(
	array(
		'child'   => '/wp/wp-content/themes/child',
		'parent'  => '/wp/wp-content/themes/parent',
		'abspath' => '/wp/',
		'content' => '/wp/wp-content',
		'plugins' => '/wp/wp-content/plugins',
	)
);

/**
 * Scan a piece of PHP and return what was found, with wildcards shown as "*".
 */
function scan( $code ) {
	global $scanner, $dir;
	$file = $dir . '/subject.php';
	file_put_contents( $file, $code );
	$refs = $scanner->scan( $file );
	foreach ( $refs as &$ref ) {
		$ref['path']  = str_replace( array( TKTemplateTree_Scanner::WILD, $dir ), array( '*', 'DIR' ), $ref['path'] );
		$ref['cands'] = str_replace( TKTemplateTree_Scanner::WILD, '*', $ref['cands'] );
	}
	return $refs;
}

/** One field of every finding. */
function col( array $refs, $key ) {
	return array_map(
		function ( $ref ) use ( $key ) {
			return $ref[ $key ];
		},
		$refs
	);
}

// ---------------------------------------------------------------- includes

$refs = scan( <<<'PHP'
<?php
include 'a.php';
require_once __DIR__ . '/b.php';
require dirname( __FILE__ ) . '/c.php';
include_once( 'sub/d.php' );
require get_template_directory() . '/inc/e.php';
require get_stylesheet_directory() . '/inc/f.php';
require TEMPLATEPATH . '/g.php';
require STYLESHEETPATH . "/h.php";
require get_parent_theme_file_path( 'inc/i.php' );
require trailingslashit( get_template_directory() ) . 'inc/j.php';
require dirname( __DIR__ ) . '/k.php';
require dirname( __FILE__, 2 ) . '/l.php';
require ABSPATH . WPINC . '/m.php';
require ( __DIR__ . '/n.php' );
require __DIR__ . '/../o.php';
require plugin_dir_path( __FILE__ ) . 'p.php';
require WP_PLUGIN_DIR . '/x/q.php';
PHP
);
expect( 'includes: every statement is found', count( $refs ), 17 );
expect(
	'includes: paths',
	col( $refs, 'path' ),
	array(
		'DIR/a.php',
		'DIR/b.php',
		'DIR/c.php',
		'DIR/sub/d.php',
		'/wp/wp-content/themes/parent/inc/e.php',
		'/wp/wp-content/themes/child/inc/f.php',
		'/wp/wp-content/themes/parent/g.php',
		'/wp/wp-content/themes/child/h.php',
		'/wp/wp-content/themes/parent/inc/i.php',
		'/wp/wp-content/themes/parent/inc/j.php',
		dirname( $dir ) . '/k.php',
		dirname( $dir ) . '/l.php',
		'/wp/wp-includes/m.php',
		'DIR/n.php',
		dirname( $dir ) . '/o.php',
		'DIR/p.php',
		'/wp/wp-content/plugins/x/q.php',
	)
);
expect( 'includes: lines', col( $refs, 'line' ), range( 2, 18 ) );
expect( 'includes: once', array_keys( array_filter( col( $refs, 'once' ) ) ), array( 1, 3 ) );
expect( 'includes: keyword', array_slice( col( $refs, 'fn' ), 0, 4 ), array( 'include', 'require_once', 'require', 'include_once' ) );
expect( 'includes: the statement as written', $refs[1]['call'], "require_once __DIR__ . '/b.php'" );
expect( 'includes: all at the top level', array_unique( col( $refs, 'scope' ) ), array( '' ) );

$refs = scan( <<<'PHP'
<?php
require get_theme_file_path( '/inc/a.php' );
require locate_template( 'inc/b.php' );
include locate_template( array( 'c-special.php', 'c.php' ) );
include( get_theme_file_path() . '/inc/d.php' );
PHP
);
expect( 'includes by name: mode', col( $refs, 'mode' ), array( 'locate', 'locate', 'locate', 'path' ) );
expect( 'includes by name: candidates', col( $refs, 'cands' ), array( array( 'inc/a.php' ), array( 'inc/b.php' ), array( 'c-special.php', 'c.php' ), array() ) );
expect( 'includes by name: no-argument get_theme_file_path() is the child theme folder', $refs[3]['path'], '/wp/wp-content/themes/child/inc/d.php' );

$refs = scan( <<<'PHP'
<?php
include $file;
include get_option( 'x' );
include __DIR__ . '/tpl-' . $name . '.php';
include "{$dir}/inc/foo.php";
include __DIR__ . "/x-{$a}-y.php";
include __DIR__ . '/' . ( $wide ? 'wide' : 'narrow' ) . '.php';
include $base . DIRECTORY_SEPARATOR . 'z.php';
PHP
);
expect( 'dynamic includes: the ones nothing is known about are left out', count( $refs ), 5 );
expect(
	'dynamic includes: unknown parts become wildcards',
	col( $refs, 'path' ),
	array( 'DIR/tpl-*.php', '*/inc/foo.php', 'DIR/x-*-y.php', 'DIR/*.php', '*/z.php' )
);

$refs = scan( <<<'PHP'
<?php
$ok = include 'a.php';
if ( ! include 'b.php' ) { echo 1; }
foo( include 'c.php', 2 );
return require __DIR__ . '/d.php';
PHP
);
expect( 'includes inside expressions', col( $refs, 'path' ), array( 'DIR/a.php', 'DIR/b.php', 'DIR/c.php', 'DIR/d.php' ) );

// ------------------------------------------------------------------- calls

$refs = scan( <<<'PHP'
<?php
get_template_part( 'parts/content' );
get_template_part( 'parts/content', 'single' );
get_template_part( 'parts/content', get_post_type() );
get_template_part( 'parts/content', null, array( 'a' => 1 ) );
get_template_part( 'parts/' . $kind . '/row', 'x' );
get_template_part( $slug );
get_header();
get_header( 'shop' );
get_footer( $which );
get_sidebar( 'left' );
get_search_form();
comments_template();
comments_template( '/custom-comments.php', true );
\get_footer();
PHP
);
expect( 'calls: the one with an unknown slug is left out', count( $refs ), 13 );
expect(
	'calls: candidates in the order WordPress tries them',
	col( $refs, 'cands' ),
	array(
		array( 'parts/content.php' ),
		array( 'parts/content-single.php', 'parts/content.php' ),
		array( 'parts/content-*.php', 'parts/content.php' ),
		array( 'parts/content.php' ),
		array( 'parts/*/row-x.php', 'parts/*/row.php' ),
		array( 'header.php' ),
		array( 'header-shop.php', 'header.php' ),
		array( 'footer-*.php', 'footer.php' ),
		array( 'sidebar-left.php', 'sidebar.php' ),
		array( 'searchform.php' ),
		array( 'comments.php' ),
		array( 'custom-comments.php' ),
		array( 'footer.php' ),
	)
);
expect( 'calls: function names', array_values( array_unique( col( $refs, 'fn' ) ) ), array( 'get_template_part', 'get_header', 'get_footer', 'get_sidebar', 'get_search_form', 'comments_template' ) );
expect( 'calls: the optional ones', array_keys( array_filter( col( $refs, 'optional' ) ) ), array( 9, 10, 11 ) );
expect( 'calls: the call as written', $refs[2]['call'], "get_template_part( 'parts/content', get_post_type() )" );

$refs = scan( <<<'PHP'
<?php
locate_template( 'a.php' );
locate_template( array( 'b-1.php', 'b.php' ), true );
locate_template( [ 'c-1.php', 'c.php' ], true, false );
load_template( __DIR__ . '/d.php', false );
load_template( locate_template( 'e.php' ) );
load_template( $found );
PHP
);
expect( 'locate/load: found', count( $refs ), 5 );
expect( 'locate/load: without "true" it only finds', col( $refs, 'weak' ), array( true, false, false, false, false ) );
expect( 'locate/load: once', col( $refs, 'once' ), array( true, true, false, false, true ) );
expect( 'locate/load: candidates', col( $refs, 'cands' ), array( array( 'a.php' ), array( 'b-1.php', 'b.php' ), array( 'c-1.php', 'c.php' ), array(), array( 'e.php' ) ) );
expect( 'locate/load: path', $refs[3]['path'], 'DIR/d.php' );

$refs = scan( <<<'PHP'
<?php
$theme->get_header();
Theme::get_footer();
function get_sidebar() {}
Theme\get_header();
$x = new get_header();
$theme?->get_footer();
$a = 'get_header';
// get_header();
/* include 'no.php'; */
echo "include 'no.php'";
PHP
);
expect( 'not calls: methods, declarations, other namespaces, comments and strings', count( $refs ), 0 );

// -------------------------------------------------------------- conditions

$refs = scan( <<<'PHP'
<?php
get_header();
if ( is_active_sidebar( 'a' ) ) {
	get_sidebar();
}
if ( $a ) {
	get_template_part( 'one' );
} elseif ( $b ) {
	get_template_part( 'two' );
} else {
	get_template_part( 'three' );
}
get_footer();
PHP
);
expect(
	'braces: conditions',
	col( $refs, 'cond' ),
	array( '', "if ( is_active_sidebar( 'a' ) )", 'if ( $a )', 'elseif ( $b )', 'elseif ( $b )', '' )
);
expect( 'braces: else', col( $refs, 'else' ), array( false, false, false, false, true, false ) );

$refs = scan( <<<'PHP'
<?php get_header(); ?>
<?php if ( have_posts() ) : ?>
	<?php while ( have_posts() ) : the_post(); ?>
		<div><?php get_template_part( 'content', get_post_type() ); ?></div>
	<?php endwhile; ?>
	<?php get_template_part( 'pager' ); ?>
<?php elseif ( is_search() ) : ?>
	<?php get_template_part( 'no-results' ); ?>
<?php else : ?>
	<?php get_template_part( 'none' ); ?>
<?php endif; ?>
<?php get_footer(); ?>
PHP
);
expect(
	'if: … endif: conditions',
	col( $refs, 'cond' ),
	array( '', 'while ( have_posts() )', 'if ( have_posts() )', 'elseif ( is_search() )', 'elseif ( is_search() )', '' )
);
expect( 'if: … endif: else', col( $refs, 'else' ), array( false, false, false, false, true, false ) );
expect( 'if: … endif: loop', col( $refs, 'loop' ), array( false, true, false, false, false, false ) );

$refs = scan( <<<'PHP'
<?php
if ( $a ) get_template_part( 'one' );
get_template_part( 'two' );
if ( $b )
	get_template_part( 'three' );
else
	get_template_part( 'four' );
get_template_part( 'five' );
for ( $i = 0; $i < 3; $i++ ) get_template_part( 'six', $i );
if ( $c ) foreach ( $d as $e ) { get_template_part( 'seven' ); }
get_template_part( 'eight' );
if ( $f ) echo "x{$g}y", get_template_part( 'nine' );
PHP
);
expect(
	'no braces: a condition covers one statement',
	col( $refs, 'cond' ),
	array( 'if ( $a )', '', 'if ( $b )', 'if ( $b )', '', 'for ( $i = 0; $i < 3; $i++ )', 'foreach ( $d as $e )', '', 'if ( $f )' )
);
expect( 'no braces: else', array_keys( array_filter( col( $refs, 'else' ) ) ), array( 3 ) );
expect( 'no braces: loop', array_keys( array_filter( col( $refs, 'loop' ) ) ), array( 5, 6 ) );

$refs = scan( <<<'PHP'
<?php
if ( $outer ) {
	while ( $x ) {
		if ( $inner ) {
			get_template_part( 'a' );
		}
		get_template_part( 'b' );
	}
	do {
		get_template_part( 'c' );
	} while ( $y );
	switch ( $z ) {
		case 1:
			get_template_part( 'd' );
			break;
	}
}
get_template_part( 'e' );
PHP
);
expect( 'nested: the nearest condition wins', col( $refs, 'cond' ), array( 'if ( $inner )', 'while ( $x )', 'do', 'switch ( $z )', '' ) );
expect( 'nested: loop', col( $refs, 'loop' ), array( true, true, true, false, false ) );

$refs = scan( <<<'PHP'
<?php
function theme_setup() {
	require __DIR__ . '/a.php';
	if ( is_admin() ) {
		require __DIR__ . '/b.php';
	}
}
add_action( 'init', function () use ( $x ) {
	require __DIR__ . '/c.php';
} );
if ( ! function_exists( 'theme_tag' ) ) {
	function theme_tag() {
		get_template_part( 'd' );
	}
}
class Theme_Loader {
	const X = self::class;
	public function load() {
		require __DIR__ . '/e.php';
	}
	abstract function nothing();
}
require __DIR__ . '/f.php';
$fn = fn( $v ) => $v;
require __DIR__ . '/g.php';
PHP
);
expect( 'functions: what a statement is inside of', col( $refs, 'scope' ), array( 'theme_setup()', 'theme_setup()', 'function () {…}', 'theme_tag()', 'load()', '', '' ) );
expect( 'functions: conditions outside a function do not apply inside it', col( $refs, 'cond' ), array( '', 'if ( is_admin() )', '', '', '', '', '' ) );

$refs = scan( <<<'PHP'
<?php
$text = "a {$b['c']} d ${e} f";
$more = <<<EOT
  {$g->h} and {$i[0]}
EOT;
if ( $j ) {
	$k = "{$l}";
	get_template_part( 'a' );
}
get_template_part( 'b' );
PHP
);
expect( 'strings: braces inside them do not confuse the block tracking', col( $refs, 'cond' ), array( 'if ( $j )', '' ) );

$refs = scan( <<<'PHP'
<?php if ( $a ) : ?>
	<p>text</p>
<?php endif ?>
<?php get_template_part( 'after' ) ?>
<?php if ( $b ) get_template_part( 'inline' ) ?>
<?php get_template_part( 'last' );
PHP
);
expect( 'closing tags end statements', col( $refs, 'cond' ), array( '', 'if ( $b )', '' ) );

// ------------------------------------------------------------------- edges

expect( 'a file that loads nothing', scan( "<?php\necho 'hello';\nfunction a() { return 1; }\n" ), array() );
expect( 'a file with no PHP in it', scan( '<p>include this</p>' ), array() );
expect( 'a file that is not there', $scanner->scan( $dir . '/nope.php' ), array() );
expect( 'broken PHP does not stop the reader', is_array( scan( "<?php\nif ( \$a ) {\n get_header(\n" ) ), true );
expect( 'unbalanced braces do not stop the reader', col( scan( "<?php\n}}}\nget_header();\n" ), 'fn' ), array( 'get_header' ) );

file_put_contents( $dir . '/big.php', "<?php\nget_header();\n// " . str_repeat( 'x', TKTemplateTree_Scanner::MAX_BYTES ) . "\n" );
expect( 'a file over the size limit is not read', $scanner->scan( $dir . '/big.php' ), array() );

$long = scan( "<?php\nget_template_part( 'a', array( '" . str_repeat( 'y', 300 ) . "' ) );\n" );
expect( 'a long statement is shortened', strlen( $long[0]['call'] ) <= 160, true );

if ( PHP_VERSION_ID >= 80000 ) {
	$refs = scan( <<<'PHP'
<?php
#[Attribute]
class Marked {}
#[Route( '/a', methods: [ 'GET' ] )]
function handler() {
	require __DIR__ . '/a.php';
}
$r = match ( $x ) { 1 => 'a', default => 'b' };
enum Suit { case Hearts; }
if ( $c ) {
	require __DIR__ . '/b.php';
}
PHP
	);
	expect( 'PHP 8 syntax: attributes, match and enum', array( col( $refs, 'scope' ), col( $refs, 'cond' ) ), array( array( 'handler()', '' ), array( '', 'if ( $c )' ) ) );
}

// ------------------------------------------------------------ the quick look

// A file is only split into tokens when a quick look says it may load
// something. That look must let every way of writing a statement through,
// and must not change what is found: a second statement in the file, which
// always gets the file read, adds exactly one finding. (A statement whose
// path is not known at all is not reported, alone or not.)
$forms = array(
	"include 'a.php';",
	'include"a.php";',
	'include$file;',
	"include('a.php');",
	"include ( 'a.php' );",
	"require_once __DIR__ . '/a.php';",
	"require ABSPATH . 'a.php';",
	"require MY_THEME_DIR.'/a.php';",
	"require My\\Theme\\DIR . '/a.php';",
	"require \\My\\Theme\\DIR . '/a.php';",
	"require self::DIR . '/a.php';",
	"require dirname(__FILE__) . '/a.php';",
	"require\n\tget_template_directory() . '/a.php';",
	'include $files[0];',
	'return include MY_FILE;',
	'$x = array( include MY_FILE );',
	'foo( include MY_FILE, 1 );',
	'$x = $list[ include MY_FILE ];',
	"if ( \$x ) : include MY_FILE ?>\n<?php endif;",
	"get_template_part( 'a' );",
	"GET_HEADER();",
	"\\get_footer();",
	"get_sidebar\n( 'a' );",
	"locate_template( array( 'a.php' ), true );",
);
foreach ( $forms as $form ) {
	$alone = count( scan( "<?php\n" . $form ) );
	$both  = count( scan( "<?php\n" . $form . "\ninclude 'second.php';" ) );
	expect( 'quick look: lets through: ' . $form, preg_match( TKTemplateTree_Scanner::HINT, "<?php\n" . $form ), 1 );
	expect( 'quick look: the same is found when it is the only statement: ' . $form, $alone, $both - 1 );
}

$prose = array(
	'// Include the files below.',
	'/* These require a newer PHP. */',
	'$text = "Please include your order number";',
	'$includes = array(); $required = true; $x = $a->include; includes();',
	'* @param string $path Path to require once the theme is set up.',
);
foreach ( $prose as $line ) {
	expect( 'quick look: not taken for a statement: ' . $line, preg_match( TKTemplateTree_Scanner::HINT, "<?php\n" . $line ), 0 );
}

// --------------------------------------------------------- code or template

/**
 * Whether a piece of PHP is taken for a template.
 */
function template( $source ) {
	global $dir;
	file_put_contents( $dir . '/kind.php', $source );
	return TKTemplateTree_Scanner::is_template( $dir . '/kind.php' );
}

expect( 'template: markup with PHP in it', template( "<div class=\"notice\">\n<?php echo esc_html( \$text ); ?>\n</div>\n" ), true );
expect( 'template: PHP first, then markup', template( "<?php\n/**\n * The template for a thing.\n */\n\ndefined( 'ABSPATH' ) || exit;\n\nglobal \$product;\n?>\n<p class=\"price\"><?php echo 1; ?></p>\n" ), true );
expect( 'template: nothing but an echo', template( "<?php\necho '<p>' . esc_html( \$text ) . '</p>';\n" ), true );
expect( 'template: a short echo tag', template( "<?= \$title ?>\n" ), true );
expect( 'template: printf() and the like', template( "<?php\nprintf( '<p>%s</p>', esc_html( \$text ) );\n" ), true );
expect( 'template: a closure and ::class are not declarations', template( "<?php\n\$run = function () { return Thing::class; };\n\$other = new class {};\necho \$run();\n" ), true );
expect( 'template: "use function" declares nothing', template( "<?php\nuse function Vendor\\render;\nuse Vendor\\Thing;\necho render( 'thing' );\n" ), true );
expect( 'template: an early return does not matter', template( "<?php\nif ( empty( \$items ) ) {\n\treturn;\n}\n?>\n<ul></ul>\n" ), true );

expect( 'code: a class', template( "<?php\n/**\n * Thing.\n */\n\ndefined( 'ABSPATH' ) || exit;\n\nclass Thing {\n\tpublic function show() { echo 'x'; }\n}\n" ), false );
expect( 'code: a class behind class_exists()', template( "<?php\nif ( ! class_exists( 'Thing' ) ) {\n\tfinal class Thing extends Base {}\n}\n" ), false );
expect( 'code: an abstract class in a namespace', template( "<?php\ndeclare( strict_types=1 );\n\nnamespace Vendor\\Package;\n\nuse Other\\Thing;\n\nabstract class Base {}\n" ), false );
expect( 'code: an interface', template( "<?php\ninterface Thing { public function run(); }\n" ), false );
expect( 'code: a trait', template( "<?php\ntrait Thing {}\n" ), false );
expect( 'code: functions', template( "<?php\nif ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\n\nfunction thing_run() {\n\techo 1;\n}\n" ), false );
expect( 'code: a function behind function_exists()', template( "<?php\nif ( ! function_exists( 'thing_run' ) ) :\n\tfunction &thing_run() {}\nendif;\n" ), false );
expect( 'code: a method called printf is not printing', template( "<?php\n\$log->printf( 'x' );\nLog::printf( 'y' );\n" ), false );
expect( 'data: a file that returns an array', template( "<?php\n/**\n * Data.\n */\n\ndefined( 'ABSPATH' ) || exit;\n\nreturn array( 'a' => 1 );\n" ), false );
expect( 'data: settings built up and returned', template( "<?php\n\$settings = array( 'a' => __( 'A', 'x' ) );\n\$settings['b'] = 2;\nreturn apply_filters( 'x_settings', \$settings );\n" ), false );
expect( 'neither: nothing but calls is not taken for a template', template( "<?php\nget_header();\ndo_action( 'thing' );\nget_footer();\n" ), false );
if ( PHP_VERSION_ID >= 80100 ) {
	expect( 'code: an enum', template( "<?php\nenum Suit: string { case Hearts = 'h'; }\n" ), false );
}
expect( 'a missing file is not a template', TKTemplateTree_Scanner::is_template( $dir . '/nope.php' ), false );
expect( 'nor is an empty one', template( '' ), false );

$refs = scan( "<?php\n/**\n * Includes the required files. See includes/ and requirements.\n */\n\$included = 'required';\n" );
expect( 'words like "includes/" and "required" do not send a file to the tokenizer', $refs, array() );

expect( 'tidy: plain path', TKTemplateTree_Paths::tidy( '/a/b/c.php' ), '/a/b/c.php' );
expect( 'tidy: dots and doubled slashes', TKTemplateTree_Paths::tidy( '/a/./b//c/../d.php' ), '/a/b/d.php' );
expect( 'tidy: drive letter', TKTemplateTree_Paths::tidy( 'C:/a/b/../c.php' ), 'C:/a/c.php' );

// ---------------------------------------------------------------- clean up

array_map( 'unlink', glob( $dir . '/*' ) );
rmdir( $dir );
rmdir( dirname( $dir ) );
rmdir( $work );

echo '  ' . ( $failed ? 'FAIL' : 'ok  ' ) . '  source reader on PHP ' . PHP_VERSION . ': passed ' . $passed . ', failed ' . $failed . "\n";
exit( $failed ? 1 : 0 );
