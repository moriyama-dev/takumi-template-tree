/**
 * Draw the banner and the icon for the WordPress.org plugin page.
 *
 *   node bin/wporg-assets.mjs
 *
 * writes the four PNG files to docs/wporg/. They belong in the assets/ folder
 * at the top of the plugin's Subversion repository, not in the plugin itself,
 * so bin/build.sh leaves them out.
 *
 * The mark is a file with three branches: a file that was loaded, the one you
 * were looking for, and one that was not loaded this time (dashed, as in the
 * panel). The lettering is Bricolage Grotesque, fetched from Google Fonts.
 */
import { mkdir } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const OUT = path.join( path.dirname( fileURLToPath( import.meta.url ) ), '..', 'docs', 'wporg' );

const NAVY = '#10293d';
const SLATE = '#42607a';
const MIST = '#a8bece';
const PALE = '#eaf1f5';
const GREEN = '#0fb08b';

// The dashed box, dash by dash: stroke-dasharray would break the corners at
// odd places. The side the branch meets is closed.
const outline = [
	'M66 133H61a6 6 0 0 0-6 6V149a6 6 0 0 0 6 6H66',
	'M138 133H143a6 6 0 0 1 6 6V140.5 M149 147.5V149a6 6 0 0 1-6 6H138',
	...[ 73.5, 95, 116.5 ].map( ( x ) => `M${ x } 133h14 M${ x } 155h14` ),
].join( ' ' );

/**
 * The mark, in a box 152 wide and 160 high.
 *
 * @param {string} line   Colour of the root file and the branches.
 * @param {string} loaded Colour of the loaded file.
 * @param {string} absent Colour of the dashed outline.
 */
function mark( line, loaded, absent ) {
	return `
		<path d="M20 28V136a8 8 0 0 0 8 8H52 M20 64H56 M20 104H56" fill="none" stroke="${ line }" stroke-width="12"/>
		<rect x="0" y="0" width="112" height="36" rx="10" fill="${ line }"/>
		<rect x="52" y="50" width="100" height="28" rx="8" fill="${ loaded }"/>
		<rect x="52" y="90" width="100" height="28" rx="8" fill="${ GREEN }"/>
		<path d="${ outline }" fill="none" stroke="${ absent }" stroke-width="6"/>`;
}

const dashes = Array.from( { length: 9 }, ( unused, i ) =>
	`<rect x="${ 100 + i * 74 }" y="290" width="60" height="8" rx="4" fill="${ i === 2 ? GREEN : MIST }"/>`
).join( '' );

const banner = `
	<rect width="1544" height="500" fill="#fff"/>
	<rect x="1010" width="534" height="500" fill="${ PALE }"/>
	<text x="100" y="229" font-family="Bricolage Grotesque" font-weight="700" font-size="76" fill="${ NAVY }">Takumi Template Tree</text>
	${ dashes }
	<g transform="translate(1129 94) scale(1.95)">${ mark( NAVY, MIST, SLATE ) }</g>`;

const icon = `
	<rect width="256" height="256" fill="${ NAVY }"/>
	<g transform="translate(52 48)">${ mark( '#fff', SLATE, MIST ) }</g>`;

const files = [
	{ name: 'banner-1544x500.png', art: banner, box: [ 1544, 500 ], size: [ 1544, 500 ] },
	{ name: 'banner-772x250.png', art: banner, box: [ 1544, 500 ], size: [ 772, 250 ] },
	{ name: 'icon-256x256.png', art: icon, box: [ 256, 256 ], size: [ 256, 256 ] },
	{ name: 'icon-128x128.png', art: icon, box: [ 256, 256 ], size: [ 128, 128 ] },
];

await mkdir( OUT, { recursive: true } );
const browser = await chromium.launch();
try {
	const page = await browser.newPage();
	for ( const { name, art, box, size } of files ) {
		await page.setViewportSize( { width: size[ 0 ], height: size[ 1 ] } );
		await page.setContent( `<!doctype html>
			<link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:wght@700&display=block" rel="stylesheet">
			<style>body{margin:0}svg{display:block}</style>
			<svg xmlns="http://www.w3.org/2000/svg" width="${ size[ 0 ] }" height="${ size[ 1 ] }" viewBox="0 0 ${ box.join( ' ' ) }">${ art }</svg>` );

		// Without the font the banner would come out in a fallback face.
		const ready = await page.evaluate( async () => ( await document.fonts.load( '700 76px "Bricolage Grotesque"' ) ).length );
		if ( ! ready ) {
			throw new Error( 'Bricolage Grotesque did not load.' );
		}
		await page.screenshot( { path: path.join( OUT, name ) } );
		console.log( `docs/wporg/${ name }` );
	}
} finally {
	await browser.close();
}
