/**
 * Tests for the panel, in a real browser (headless Chromium).
 *
 *     bin/dev-site.sh ui
 *
 * runs this against the development site. It needs the packages in
 * package.json ("npm install") and the matching Chromium
 * ("npx playwright-core install chromium").
 */

import { execFileSync } from 'node:child_process';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const URL = process.env.TTT_URL || 'http://127.0.0.1:18086';
const WP = process.env.TTT_WP || join( dirname( fileURLToPath( import.meta.url ) ), '..', 'bin', 'dev-site.sh' );
const ROOT = '#tktemplatetree-root';

let passed = 0;
let failed = 0;

function check( what, ok, detail ) {
	if ( ok ) {
		passed++;
		console.log( '  ok    ' + what );
	} else {
		failed++;
		console.log( '  FAIL  ' + what + ( undefined === detail ? '' : ' (' + JSON.stringify( detail ) + ')' ) );
	}
}

function equal( what, actual, wanted ) {
	check( what, JSON.stringify( actual ) === JSON.stringify( wanted ), { got: actual, wanted } );
}

function wp( ...args ) {
	return execFileSync( WP, [ 'wp', ...args ], { encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] } );
}

async function login( context, user, password ) {
	const page = await context.newPage();
	await page.goto( URL + '/wp-login.php' );
	await page.fill( '#user_login', user );
	await page.fill( '#user_pass', password );
	await page.click( '#wp-submit' );
	await page.waitForLoadState( 'load' );
	return page;
}

/** Names on the cards that can be seen, in the order they are drawn. */
function names( page, selector = '.card' ) {
	return page.locator( `${ ROOT } ${ selector }:visible .name` ).allTextContents();
}

function card( page, name, nth = 0 ) {
	return page.locator( `${ ROOT } .card`, { has: page.locator( '.name', { hasText: new RegExp( '^' + name.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' ) + '$' ) } ) } ).nth( nth );
}

const facts = ( page ) => page.locator( `${ ROOT } .side` ).innerText();

/** Click the toolbar item and wait until the panel is drawn. */
async function show( page ) {
	await page.locator( '#wp-admin-bar-tktemplatetree > a' ).click();
	await page.locator( `${ ROOT } .ttt` ).waitFor( { state: 'visible' } );
}

const browser = await chromium.launch();
const problems = [];

function watch( page ) {
	page.on( 'pageerror', ( error ) => problems.push( String( error ) ) );
	page.on( 'console', ( message ) => {
		if ( 'error' === message.type() ) {
			problems.push( message.text() );
		}
	} );
}

try {
	// ------------------------------------------------------------ classic
	console.log( 'Panel: opening and closing' );
	wp( 'theme', 'activate', 'ttt-classic-child' );

	const context = await browser.newContext( { viewport: { width: 1440, height: 900 }, permissions: [ 'clipboard-read', 'clipboard-write' ] } );
	const page = await login( context, 'admin', process.env.TTT_ADMIN_PASSWORD );
	watch( page );
	await page.goto( URL + '/ttt-second/' );

	const item = page.locator( '#wp-admin-bar-tktemplatetree > a' );
	const panel = page.locator( `${ ROOT } .ttt` );

	equal( 'nothing is built before the toolbar item is clicked', await page.locator( ROOT ).count(), 0 );
	equal( 'the toolbar item names the template', ( await item.innerText() ).trim(), 'single.php' );

	await show( page );
	check( 'a click opens the panel', await panel.isVisible() );
	check( '  the toolbar item is marked as open', await page.locator( '#wp-admin-bar-tktemplatetree.tktemplatetree-open' ).count() === 1 );
	equal( '  the page makes room for it', await page.evaluate( () => document.documentElement.style.marginBottom ), '360px' );
	equal( '  the address is not changed', new globalThis.URL( page.url() ).hash, '' );
	check( '  the theme\'s styles do not reach it', await panel.evaluate( ( el ) => '13px' === getComputedStyle( el ).fontSize ) );

	console.log( 'Panel: the map' );
	equal(
		'the files are drawn in the order they load',
		( await names( page ) ).slice( 0, 6 ),
		[ 'single.php', 'header.php', 'template-parts/nav.php', 'template-parts/nav-item.php', 'template-parts/content-single.php', 'partials/share.php' ]
	);
	equal( '  the template comes first and has no line into it', await page.locator( `${ ROOT } .node.is-root` ).count(), 3 );
	equal( 'a file loaded three times says so', await card( page, 'template-parts/nav-item.php' ).locator( '.count' ).innerText(), '×3' );
	equal( 'a file behind a false condition is drawn as not loaded', await page.locator( `${ ROOT } .node.is-unloaded` ).count(), 3 );
	equal( 'a file that does not exist is drawn as missing', await page.locator( `${ ROOT } .node.is-missing` ).count(), 1 );
	equal( 'conditions are marked on the line into the file', await page.locator( `${ ROOT } .gate:not(.loop)` ).count(), 3 );
	equal( '  loops are marked differently', await page.locator( `${ ROOT } .gate.loop` ).count(), 4 );
	equal( 'the strip shows what WordPress looked for', await page.locator( `${ ROOT } .trail .step` ).allTextContents(), [ 'single-post-ttt-second.php', 'single-post.php', '✓ single.php' ] );
	equal( '  and what kind of page this is', await page.locator( `${ ROOT } .trail .is` ).allTextContents(), [ 'is_single()', 'is_singular()' ] );
	equal( 'files are counted once each', await page.locator( `${ ROOT } .tally` ).innerText(), 'Files loaded: 18\nNot loaded: 4' );

	console.log( 'Panel: details of a file' );
	await card( page, 'template-parts/nav.php' ).click();
	let text = await facts( page );
	check( 'selecting a file shows its path', text.includes( 'themes/ttt-classic/template-parts/nav.php' ), text );
	check( '  which theme it belongs to', text.includes( 'Parent theme: TTT Classic' ), text );
	check( '  what loaded it, and on which line', /header\.php, line 9/.test( text ), text );
	check( '  and the call as it is written', text.includes( "get_template_part( 'template-parts/nav' )" ), text );
	equal( '  the same file elsewhere in the tree is outlined', await page.locator( `${ ROOT } .node.is-same` ).count(), 1 );

	await page.locator( `${ ROOT } .side .with-copy button` ).click();
	equal( 'the path can be copied', await page.evaluate( () => navigator.clipboard.readText() ), 'themes/ttt-classic/template-parts/nav.php' );
	equal( '  and the button says so', await page.locator( `${ ROOT } .side .with-copy button` ).innerText(), 'Copied' );

	await page.locator( `${ ROOT } .side .link` ).click();
	equal( 'the name of the loading file leads to it', await page.locator( `${ ROOT } .node.is-selected > .row .name` ).innerText(), 'header.php' );

	await card( page, 'partials/debug.php' ).click();
	text = await facts( page );
	check( 'a file that was not loaded shows the condition around it', text.includes( "if ( is_user_logged_in() && isset( $_GET['ttt'] ) )" ) && text.includes( 'Not loaded on this page' ), text );
	await card( page, 'template-parts/content-single.php' ).click();
	text = await facts( page );
	check( 'a file of the child theme says so', text.includes( 'Child theme: TTT Classic Child' ) && text.includes( 'Inside a loop' ), text );
	await card( page, 'inc/late.php' ).click();
	check( 'a file required inside a function names the function', ( await facts( page ) ).includes( 'Inside ttt_classic_late()' ) );

	console.log( 'Panel: options' );
	const before = ( await names( page ) ).length;
	await page.locator( `${ ROOT } .opts label`, { hasText: 'Not loaded' } ).click();
	equal( '"Not loaded" hides the files that were not loaded', ( await names( page ) ).length, before - 4 );
	await page.locator( `${ ROOT } .opts label`, { hasText: 'Theme setup' } ).click();
	equal( '"Theme setup" hides functions.php and what it includes', ( await names( page ) ).length, 13 );
	equal( '  and the heading above them', await page.locator( `${ ROOT } .section` ).count(), 0 );
	await page.reload();
	await panel.waitFor( { state: 'visible' } );
	equal( 'the panel is open again on the next page, with the same options', ( await names( page ) ).length, 13 );
	await page.locator( `${ ROOT } .opts label`, { hasText: 'Not loaded' } ).click();
	await page.locator( `${ ROOT } .opts label`, { hasText: 'Theme setup' } ).click();
	equal( '  and they can be switched back', ( await names( page ) ).length, before );

	console.log( 'Panel: folding and filtering' );
	await card( page, 'header.php' ).locator( 'xpath=following-sibling::button' ).click();
	check( 'folding a file hides what it loaded', ! ( await card( page, 'template-parts/nav.php', 0 ).isVisible() ) );
	equal( '  and says how many files are inside', await card( page, 'header.php' ).locator( 'xpath=following-sibling::button' ).innerText(), '+2' );
	await page.locator( `${ ROOT } .folds button`, { hasText: 'Collapse all' } ).click();
	equal( '"Collapse all" leaves each template and what it loads itself', ( await names( page ) ).length, 16 );
	check( '  and nothing deeper', ! ( await names( page ) ).includes( 'template-parts/nav.php' ) );
	await page.locator( `${ ROOT } .folds button`, { hasText: 'Expand all' } ).click();
	equal( '"Expand all" shows everything', ( await names( page ) ).length, before );

	await page.locator( `${ ROOT } .find` ).fill( 'NAV' );
	equal( 'the filter marks the files whose name matches', await page.locator( `${ ROOT } .node.is-match` ).count(), 4 );
	equal( '  and dims the rest', await page.locator( `${ ROOT } .node.is-dim` ).count(), before - 4 );
	await page.locator( `${ ROOT } .find` ).fill( 'no-such-file' );
	check( '  with a note when nothing matches', await page.locator( `${ ROOT } .stage > .empty` ).isVisible() );
	await page.locator( `${ ROOT } .find` ).fill( '' );
	equal( '  clearing it brings everything back', await page.locator( `${ ROOT } .node.is-dim` ).count(), 0 );

	console.log( 'Panel: folders' );
	await page.locator( `${ ROOT } .seg button`, { hasText: 'Folders' } ).click();
	equal( 'the folders view groups the files by where they live', await page.locator( `${ ROOT } .fgroup > .frow .fname` ).allTextContents(), [ 'themes/ttt-classic-child', 'themes/ttt-classic' ] );
	equal( '  with the folders inside each', await page.locator( `${ ROOT } .fgroup` ).nth( 1 ).locator( '.fdir .fname' ).allTextContents(), [ 'themes/ttt-classic', 'inc', 'sub', 'partials', 'template-parts' ] );
	const nav = page.locator( `${ ROOT } .ffile`, { has: page.locator( '.fname', { hasText: /^nav\.php$/ } ) } );
	equal( '  a file is listed once however often it is loaded', await nav.count(), 1 );
	await nav.click();
	text = await facts( page );
	check( 'a file loaded from two places lists both', /loaded from 2 places/i.test( text ) && text.includes( 'header.php' ) && text.includes( 'footer.php' ), text );
	await page.locator( `${ ROOT } .side .places button` ).nth( 1 ).click();
	equal( '  and each leads to its place in the map', await page.locator( `${ ROOT } .node.is-selected` ).locator( 'xpath=ancestor::li[1]' ).locator( '> .row .name' ).innerText(), 'footer.php' );
	await page.locator( `${ ROOT } .seg button`, { hasText: 'Folders' } ).click();
	await page.locator( `${ ROOT } .fgroup` ).nth( 1 ).locator( '.fdir', { hasText: 'partials' } ).click();
	check( 'a folder can be folded', ! ( await page.locator( `${ ROOT } .ffile`, { hasText: 'share.php' } ).isVisible() ) );
	await page.locator( `${ ROOT } .find` ).fill( 'does-not' );
	equal( 'the filter works on the folders too', await page.locator( `${ ROOT } .ffile .fname` ).allTextContents(), [ 'does-not-exist.php' ] );
	await page.locator( `${ ROOT } .find` ).fill( '' );
	await page.locator( `${ ROOT } .seg button`, { hasText: 'Map' } ).click();

	console.log( 'Panel: keyboard and size' );
	const focused = () => page.evaluate( ( root ) => {
		const el = document.querySelector( root ).shadowRoot.activeElement;
		const name = el ? el.querySelector( '.name' ) : null;
		return name ? name.textContent : ( el ? el.className : '' );
	}, ROOT );
	await card( page, 'single.php' ).focus();
	await page.keyboard.press( 'ArrowRight' );
	equal( 'Right arrow goes to the first file a file loads', await focused(), 'header.php' );
	await page.keyboard.press( 'ArrowDown' );
	equal( 'Down arrow goes to the next file', await focused(), 'template-parts/nav.php' );
	await page.keyboard.press( 'ArrowLeft' );
	equal( 'Left arrow goes to the file that loaded it', await focused(), 'header.php' );
	await page.keyboard.press( 'Enter' );
	equal( 'Enter selects', await page.locator( `${ ROOT } .node.is-selected > .row .name` ).innerText(), 'header.php' );

	await page.locator( `${ ROOT } .grip` ).focus();
	await page.keyboard.press( 'ArrowUp' );
	equal( 'the panel can be made taller from the keyboard', await panel.evaluate( ( el ) => el.getBoundingClientRect().height ), 384 );
	const box = await page.locator( `${ ROOT } .grip` ).boundingBox();
	await page.mouse.move( box.x + box.width / 2, box.y + 4 );
	await page.mouse.down();
	await page.mouse.move( box.x + box.width / 2, 300, { steps: 4 } );
	await page.mouse.up();
	equal( '  and by dragging its top edge', await panel.evaluate( ( el ) => el.getBoundingClientRect().height ), 600 );
	equal( '  the page follows', await page.evaluate( () => document.documentElement.style.marginBottom ), '600px' );

	await card( page, 'single.php' ).focus();
	await page.keyboard.press( 'Escape' );
	check( 'Escape closes the panel', ! ( await panel.isVisible() ) );
	equal( '  gives the page its room back', await page.evaluate( () => document.documentElement.style.marginBottom ), '' );
	check( '  and returns to the toolbar item', await page.evaluate( () => document.activeElement === document.querySelector( '#wp-admin-bar-tktemplatetree > a' ) ) );
	await page.reload();
	await page.waitForLoadState( 'load' );
	equal( 'once closed it stays closed on the next page', await page.locator( ROOT ).count(), 0 );
	await show( page );
	equal( '  and opens at the height it was left at', await panel.evaluate( ( el ) => el.getBoundingClientRect().height ), 600 );
	await page.locator( `${ ROOT } .shut` ).click();
	check( 'the close button closes it', ! ( await panel.isVisible() ) );

	// ------------------------------------------------------- other states
	console.log( 'Panel: other pages' );
	await page.goto( URL + '/?ttt_plugin_template=1' );
	await show( page );
	check( 'a template supplied by a plugin is explained', ( await page.locator( `${ ROOT } .trail` ).innerText() ).includes( 'None of these was used' ) );
	check( '  and coloured as a plugin\'s file', await page.locator( `${ ROOT } .node.is-root.base-mu` ).count() === 1 );
	await page.locator( `${ ROOT } .shut` ).click();

	await page.goto( URL + '/?ttt_no_bar=1' );
	const launch = page.locator( `${ ROOT } .launch` );
	check( 'without a toolbar a small button stands in for it', await launch.isVisible() );
	equal( '  with the template\'s name on it', ( await launch.innerText() ).trim(), 'index.php' );
	await launch.click();
	check( '  it opens the panel', await panel.isVisible() && ! ( await launch.isVisible() ) );
	await page.locator( `${ ROOT } .shut` ).click();
	check( '  and comes back when the panel is closed', await launch.isVisible() );

	await page.goto( URL + '/?ttt_rtl=1' );
	await show( page );
	equal( 'a right-to-left site gets a right-to-left panel', await panel.getAttribute( 'dir' ), 'rtl' );
	const first = await card( page, 'index.php' ).boundingBox();
	const second = await card( page, 'header.php' ).boundingBox();
	check( '  with the tree growing to the left', second.x + second.width < first.x, { first, second } );
	equal( '  and file names still left to right', await card( page, 'header.php' ).locator( '.name' ).getAttribute( 'dir' ), 'ltr' );
	await page.locator( `${ ROOT } .shut` ).click();

	await page.goto( URL + '/' );
	await show( page );
	await card( page, 'template-parts/badge.php' ).click();
	text = await facts( page );
	check( 'a file loaded from a function in another file says where the call is written', /call found in\s+themes\/ttt-classic\/inc\/template-tags\.php, line 4/i.test( text ) && text.includes( 'Inside ttt_classic_badge()' ), text );
	check( '  and still names the template it was loaded under', /loaded by\s+template-parts\/content\.php/i.test( text ), text );
	equal( 'a page whose source was read in full has no warning', await page.locator( `${ ROOT } .foot .warn` ).count(), 0 );
	await page.locator( `${ ROOT } .shut` ).click();

	await page.goto( URL + '/?ttt_budget=0' );
	await show( page );
	equal( 'when reading the source was cut short the panel says so', await page.locator( `${ ROOT } .foot .warn` ).innerText(), 'Some details left out' );
	check( '  and still draws every loaded file', ( await names( page ) ).includes( 'template-parts/badge.php' ) );
	await page.locator( `${ ROOT } .shut` ).click();

	await page.goto( URL + '/' );
	await page.evaluate( () => {
		// A theme that loads a great many files before the template.
		const el = document.getElementById( 'tktemplatetree-data' );
		const data = JSON.parse( el.textContent );
		const many = data.setup[ data.setup.length - 1 ];
		for ( let i = 0; i < 70; i++ ) {
			many.ch.push( { k: 'include', b: 'parent', p: 'inc/lib/file-' + i + '.php' } );
		}
		el.textContent = JSON.stringify( data );
	} );
	await show( page );
	check( 'a long list of files loaded before the template opens folded', ! ( await names( page ) ).includes( 'inc/setup.php' ) && ! ( await names( page ) ).includes( 'inc/lib/file-0.php' ) );
	equal( '  and says how many files are inside', await card( page, 'functions.php', 1 ).locator( 'xpath=following-sibling::button' ).innerText(), '+75' );
	check( '  the template\'s own tree stays open', ( await names( page ) ).includes( 'template-parts/nav-item.php' ) );
	await card( page, 'functions.php', 1 ).locator( 'xpath=following-sibling::button' ).click();
	check( '  one click opens the first level', ( await names( page ) ).includes( 'inc/lib/file-0.php' ) && ! ( await names( page ) ).includes( 'inc/sub/deep.php' ) );
	await page.locator( `${ ROOT } .shut` ).click();

	await page.goto( URL + '/' );
	await page.evaluate( () => {
		document.getElementById( 'tktemplatetree-data' ).textContent = JSON.stringify( { error: true, detail: 'Example: it broke (file.php:1)', links: { report: 'https://example.com/report' }, i18n: { failed: 'The tree could not be built for this page.', report: 'Report a problem' } } );
	} );
	await show( page );
	text = await panel.innerText();
	check( 'when the tree could not be built the panel says so', text.includes( 'The tree could not be built for this page.' ) && text.includes( 'Example: it broke' ), text );
	equal( '  and offers to report it', await page.locator( `${ ROOT } .foot a` ).getAttribute( 'href' ), 'https://example.com/report' );
	await page.locator( `${ ROOT } .shut` ).click();

	await page.goto( URL + '/' );
	await page.evaluate( () => {
		document.getElementById( 'tktemplatetree-data' ).textContent = '{not json';
	} );
	await show( page );
	check( 'data that cannot be read does not break the page', await panel.isVisible() );
	await page.locator( `${ ROOT } .shut` ).click();
	await context.close();

	// -------------------------------------------------------------- phone
	console.log( 'Panel: a narrow screen' );
	const phone = await browser.newContext( { viewport: { width: 390, height: 800 }, hasTouch: true } );
	const small = await login( phone, 'admin', process.env.TTT_ADMIN_PASSWORD );
	watch( small );
	await small.goto( URL + '/ttt-second/' );
	await show( small );
	const smallPanel = small.locator( `${ ROOT } .ttt` );
	check( 'the panel fits the screen', await smallPanel.evaluate( ( el ) => el.getBoundingClientRect().width <= 390 && el.scrollWidth <= 390 ) );
	check( '  the details are out of the way until a file is selected', ! ( await small.locator( `${ ROOT } .side` ).isVisible() ) );
	await card( small, 'header.php' ).click();
	check( '  then they take the place of the tree', await small.locator( `${ ROOT } .side` ).isVisible() );
	await small.locator( `${ ROOT } .side .back` ).click();
	check( '  and "Back to the tree" returns', ! ( await small.locator( `${ ROOT } .side` ).isVisible() ) && await card( small, 'header.php' ).isVisible() );
	await phone.close();

	// -------------------------------------------------------- block theme
	console.log( 'Panel: a block theme' );
	// The newest bundled block theme this WordPress has.
	const installed = wp( 'theme', 'list', '--field=name' ).split( /\s+/ );
	const blockTheme = [ 'twentytwentyfive', 'twentytwentyfour', 'twentytwentythree' ].find( ( name ) => installed.includes( name ) );
	wp( 'theme', 'activate', blockTheme );
	const blocks = await browser.newContext( { viewport: { width: 1440, height: 900 }, colorScheme: 'dark' } );
	const block = await login( blocks, 'admin', process.env.TTT_ADMIN_PASSWORD );
	watch( block );
	await block.goto( URL + '/' );
	await show( block );
	equal( 'the block template comes first', ( await names( block ) )[ 0 ], 'home.html' );
	check( '  with its template parts and patterns under it', ( await names( block ) ).includes( 'header.html' ) && ( await names( block ) ).some( ( name ) => name.startsWith( blockTheme + '/' ) ), await names( block ) );
	equal( '  the strip shows the .html names', await block.locator( `${ ROOT } .trail .step` ).allTextContents(), [ 'front-page.html', '✓ home.html' ] );
	await card( block, 'header.html' ).click();
	const edit = block.locator( `${ ROOT } .side a.act` );
	check( 'a template part links to the Site Editor', ( await edit.getAttribute( 'href' ) || '' ).includes( 'site-editor.php?postType=wp_template_part' ) );
	check( 'the panel follows a dark colour scheme', await block.locator( `${ ROOT } .ttt` ).evaluate( ( el ) => 'rgb(29, 35, 39)' === getComputedStyle( el ).backgroundColor ) );
	await blocks.close();

	// ----------------------------------------------------------- visitors
	console.log( 'Panel: who gets it' );
	const others = await browser.newContext();
	const visitor = await others.newPage();
	watch( visitor );
	await visitor.goto( URL + '/' );
	equal( 'a visitor gets no script and no panel', await visitor.locator( '#tktemplatetree-panel-js, #tktemplatetree-data, ' + ROOT ).count(), 0 );
	await others.close();

	equal( 'no errors in the browser console along the way', problems, [] );
} finally {
	await browser.close();
	try {
		wp( 'theme', 'activate', 'ttt-classic-child' );
	} catch ( e ) {
		// The site may already be gone.
	}
}

console.log( `\npassed ${ passed }, failed ${ failed }` );
process.exit( failed ? 1 : 0 );
