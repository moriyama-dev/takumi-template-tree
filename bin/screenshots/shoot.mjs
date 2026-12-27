/**
 * Take the screenshots for the WordPress.org plugin page.
 *
 *     bin/dev-site.sh shots
 *
 * runs this against the development site and writes screenshot-1.png to
 * screenshot-5.png to docs/wporg/. The captions are in readme.txt, under
 * "Screenshots", in the same order.
 */
import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const URL = process.env.TTT_URL;
const WP = process.env.TTT_WP;
const OUT = path.join( path.dirname( fileURLToPath( import.meta.url ) ), '..', '..', 'docs', 'wporg' );
const ROOT = '#tktemplatetree-root';

const activate = ( theme ) => execFileSync( WP, [ 'wp', 'theme', 'activate', theme ], { stdio: 'ignore' } );

const browser = await chromium.launch();

/** A signed-in browser, with the panel's size and view set beforehand. */
async function open( colorScheme, prefs, height = 800 ) {
	const context = await browser.newContext( { viewport: { width: 1280, height }, deviceScaleFactor: 2, colorScheme } );
	await context.addInitScript( ( value ) => window.localStorage.setItem( 'tktemplatetree', value ), JSON.stringify( { h: 570, ...prefs } ) );
	const page = await context.newPage();
	await page.goto( URL + '/wp-login.php' );
	await page.fill( '#user_login', 'admin' );
	await page.fill( '#user_pass', process.env.TTT_ADMIN_PASSWORD );
	await page.click( '#wp-submit' );
	await page.waitForURL( /wp-admin/ );
	return page;
}

/**
 * WordPress and the panel ask for the system's typeface, and a server has
 * none to speak of. Roboto is in their list, so let the page have it.
 */
async function shoot( page, number ) {
	await page.addStyleTag( { url: 'https://fonts.googleapis.com/css2?family=Roboto:wght@400;500;600;700&display=block' } );
	const ready = await page.evaluate( async () => {
		const faces = await Promise.all( [ 400, 600, 700 ].map( ( weight ) => document.fonts.load( weight + ' 13px Roboto' ) ) );
		return faces.every( ( face ) => face.length );
	} );
	if ( ! ready ) {
		throw new Error( 'Roboto did not load.' );
	}
	await page.mouse.move( 640, 90 );
	await page.waitForTimeout( 400 );
	await page.screenshot( { path: path.join( OUT, `screenshot-${ number }.png` ) } );
	console.log( `docs/wporg/screenshot-${ number }.png` );
}

/** Open the panel on a page and select a file in it. */
async function tree( page, address, file, row = '.card' ) {
	await page.goto( URL + address );
	await page.locator( '#wp-admin-bar-tktemplatetree > a' ).click();
	await page.locator( `${ ROOT } .ttt` ).waitFor();
	await page.locator( `${ ROOT } ${ row }`, { hasText: file } ).first().click();
}

try {
	activate( 'riverside' );
	let page = await open( 'light' );
	await tree( page, '/how-we-roast-the-house-blend/', 'card.php' );
	await shoot( page, 1 );

	await tree( page, '/visit-us/', 'hours.php' );
	await shoot( page, 2 );

	page = await open( 'light', { view: 'folders' } );
	await tree( page, '/how-we-roast-the-house-blend/', 'card.php', '.ffile' );
	await shoot( page, 3 );

	activate( 'twentytwentyfive' );
	page = await open( 'dark', { h: 550 } );
	await tree( page, '/how-we-roast-the-house-blend/', 'footer' );
	await page.evaluate( () => window.scrollTo( 0, 170 ) );
	await shoot( page, 4 );

	page = await open( 'light', {}, 720 );
	await page.goto( URL + '/wp-admin/options-general.php?page=takumi-template-tree' );
	await shoot( page, 5 );
} finally {
	await browser.close();
}
