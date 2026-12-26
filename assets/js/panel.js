/**
 * Takumi Template Tree: the panel.
 *
 * The server leaves the tree in the page as JSON. This script draws it when
 * the toolbar item is clicked: nothing is parsed or built before that, unless
 * the panel was left open on the previous page.
 *
 * The panel lives in a shadow root, so the theme's styles do not reach it and
 * its own styles do not reach the page.
 */
( function () {
	'use strict';

	const source = document.getElementById( 'tktemplatetree-data' );
	if ( ! source || window.top !== window.self ) {
		return;
	}

	const STORE = 'tktemplatetree';
	const BASES = [ 'child', 'theme', 'parent', 'plugin', 'mu', 'content', 'core', 'db', 'none', 'other' ];
	const MIN_HEIGHT = 170;
	const SVG = 'http://www.w3.org/2000/svg';

	// Icons on a 16 by 16 grid: s is drawn as a line, f is filled.
	const ICONS = {
		tree: { s: 'M2.5 2h4.5v3.5H2.5z M9 6.5h4.5V10H9z M9 11.5h4.5V15H9z M4.75 5.5v7.75H9 M4.75 8.25H9' },
		template: { s: 'M3.5 1.5h6l3 3v10h-9z M9.5 1.5v3h3 M5.5 8h5 M5.5 10.5h5' },
		header: { s: 'M2.5 2.5h11v11h-11z', f: 'M2.5 2.5h11V6h-11z' },
		footer: { s: 'M2.5 2.5h11v11h-11z', f: 'M2.5 10h11v3.5h-11z' },
		sidebar: { s: 'M2.5 2.5h11v11h-11z', f: 'M9.5 2.5h4v11h-4z' },
		part: { s: 'M2.5 2.5h11v11h-11z', f: 'M5 5h6v6H5z' },
		comments: { s: 'M2.5 3h11v7.5H8l-3 3v-3H2.5z' },
		searchform: { s: 'M7 2.5a4.5 4.5 0 1 0 0 9a4.5 4.5 0 0 0 0-9z M10.3 10.3L14 14' },
		include: { s: 'M3.5 1.5h6l3 3v10h-9z M9.5 1.5v3h3 M5.5 9.5h5 M8.5 7.5l2 2l-2 2' },
		functions: { s: 'M6.5 2.5C5 2.5 5 3.5 5 5v1.5C5 7.5 4.5 8 3.5 8C4.5 8 5 8.5 5 9.5V11c0 1.5 0 2.5 1.5 2.5 M9.5 2.5C11 2.5 11 3.5 11 5v1.5c0 1 .5 1.5 1.5 1.5c-1 0-1.5.5-1.5 1.5V11c0 1.5 0 2.5-1.5 2.5' },
		'block-template': { s: 'M2.5 2.5h11v11h-11z M2.5 6h11 M7 6v7.5' },
		'block-part': { s: 'M1.5 4.5h13v7h-13z', f: 'M1.5 4.5h4v7h-4z' },
		pattern: { s: 'M2.5 2.5H7V7H2.5z M9 2.5h4.5V7H9z M2.5 9H7v4.5H2.5z M9 9h4.5v4.5H9z' },
		synced: { s: 'M3 7.5a5 5 0 0 1 8.6-3L13 6 M13 3v3h-3 M13 8.5a5 5 0 0 1-8.6 3L3 10 M3 13v-3h3' },
		folder: { s: 'M1.5 3.5H6L7.5 5h7v8h-13z' },
		caret: { s: 'M6 3.5l4.5 4.5L6 12.5' },
		close: { s: 'M4 4l8 8 M12 4l-8 8' },
	};

	let data = null;       // What the server sent, read on first use.
	let t = {};            // Its text.
	let ui = null;         // The panel's elements, made on first opening.
	let all = [];          // Every file in the tree, in the order it is drawn.
	let roots = { main: null, setup: [] };
	let selected = null;   // { node } for one place in the tree, { file } for a file seen in several.
	let filter = '';
	let pageMargin = null;

	const cards = new WeakMap();
	const shutDirs = new Set();
	const item = document.getElementById( 'wp-admin-bar-tktemplatetree' );
	const prefs = Object.assign(
		{ open: false, h: 360, view: 'map', skipped: true, plugins: true, setup: true },
		stored()
	);

	// ------------------------------------------------------------ helpers

	function stored() {
		try {
			return JSON.parse( window.localStorage.getItem( STORE ) ) || {};
		} catch ( e ) {
			return {};
		}
	}

	function save() {
		try {
			window.localStorage.setItem( STORE, JSON.stringify( prefs ) );
		} catch ( e ) {
			// Private browsing or a full store: the panel works without it.
		}
	}

	function fmt( text, value ) {
		return String( text || '' ).replace( /%[ds]/, value );
	}

	/**
	 * Make an element. Text always goes in as text, never as markup.
	 *
	 * @param {string}             tag   Element name.
	 * @param {Object|null}        attrs Attributes; "class", "text" and "on…" are special.
	 * @param {...(Node|string|null)} kids Children.
	 * @return {HTMLElement} The element.
	 */
	function h( tag, attrs, ...kids ) {
		const el = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( ( key ) => {
			const value = attrs[ key ];
			if ( null === value || undefined === value || false === value ) {
				return;
			}
			if ( 'class' === key ) {
				el.className = value;
			} else if ( 'text' === key ) {
				el.textContent = value;
			} else if ( 0 === key.indexOf( 'on' ) ) {
				el.addEventListener( key.slice( 2 ), value );
			} else {
				el.setAttribute( key, true === value ? '' : value );
			}
		} );
		kids.forEach( ( kid ) => {
			if ( null !== kid && undefined !== kid && false !== kid ) {
				el.append( kid );
			}
		} );
		return el;
	}

	function icon( name ) {
		const shape = ICONS[ name ] || ICONS.include;
		const svg = document.createElementNS( SVG, 'svg' );
		svg.setAttribute( 'viewBox', '0 0 16 16' );
		svg.setAttribute( 'aria-hidden', 'true' );
		[ 'f', 's' ].forEach( ( part ) => {
			if ( shape[ part ] ) {
				const path = document.createElementNS( SVG, 'path' );
				path.setAttribute( 'd', shape[ part ] );
				if ( 'f' === part ) {
					path.setAttribute( 'class', 'fill' );
				}
				svg.append( path );
			}
		} );
		return svg;
	}

	// -------------------------------------------------------------- model

	function read() {
		if ( data ) {
			return;
		}
		try {
			data = JSON.parse( source.textContent ) || {};
		} catch ( e ) {
			data = { error: true };
		}
		t = data.i18n || {};
		t.kinds = t.kinds || {};
		t.bases = t.bases || {};
		data.bases = data.bases || {};

		if ( data.tree ) {
			roots.main = model( data.tree, null );
		}
		( data.setup || [] ).forEach( ( raw ) => roots.setup.push( model( raw, null ) ) );

		// A very large tree opens folded past the second level. What a big
		// theme loads before the template - often hundreds of files - opens
		// folded altogether, so that it does not bury the template.
		const size = ( node ) => node.kids.reduce( ( n, kid ) => n + size( kid ), 1 );
		const fold = ( node, levels ) => {
			node.open = node.depth < levels;
			node.kids.forEach( ( kid ) => fold( kid, levels ) );
		};
		if ( roots.main && size( roots.main ) > 250 ) {
			fold( roots.main, 2 );
		}
		if ( roots.setup.reduce( ( n, root ) => n + size( root ), 0 ) > 60 ) {
			roots.setup.forEach( ( root ) => fold( root, 0 ) );
		}
	}

	function model( raw, parent ) {
		const node = {
			d: raw,
			parent,
			kids: [],
			depth: parent ? parent.depth + 1 : 0,
			name: raw.l || raw.p || '?',
			key: raw.b + ':' + ( raw.p || raw.l || '' ),
			open: true,
			el: null,
			card: null,
			sync: null,
		};
		all.push( node );
		( raw.ch || [] ).forEach( ( kid ) => node.kids.push( model( kid, node ) ) );

		const own = 'plugin' === raw.b || 'mu' === raw.b;
		node.pluginOnly = own && node.kids.every( ( kid ) => kid.pluginOnly );
		return node;
	}

	function visible( node ) {
		if ( ! node.parent ) {
			return true;
		}
		if ( node.d.s && ! prefs.skipped ) {
			return false;
		}
		return prefs.plugins || ! node.pluginOnly;
	}

	/** Every file the current options show, in the order it is drawn. */
	function shown() {
		const out = [];
		const walk = ( node ) => {
			if ( visible( node ) ) {
				out.push( node );
				node.kids.forEach( walk );
			}
		};
		if ( roots.main ) {
			walk( roots.main );
		}
		if ( prefs.setup ) {
			roots.setup.forEach( walk );
		}
		return out;
	}

	function inside( node ) {
		return node.kids.filter( visible ).reduce( ( sum, kid ) => sum + 1 + inside( kid ), 0 );
	}

	function matches( node ) {
		return '' !== filter && -1 !== node.name.toLowerCase().indexOf( filter );
	}

	function pathOf( d ) {
		if ( ! d.p ) {
			return '';
		}
		const base = data.bases[ d.b ];
		return base && base.root ? base.root + '/' + d.p : d.p;
	}

	function ownerOf( d ) {
		const base = data.bases[ d.b ] || {};
		let name = base.label || '';
		if ( ! name && ( 'plugin' === d.b || 'mu' === d.b ) && d.p && -1 !== d.p.indexOf( '/' ) ) {
			name = d.p.split( '/' )[ 0 ];
		}
		const kind = t.bases[ d.b ] || d.b;
		return name && name !== kind ? kind + ': ' + name : kind;
	}

	/** Whether the nearest thing around the call is a loop and not a condition. */
	function isLoop( d ) {
		return ! d.el && /^(?:while|for|foreach|do)\b/.test( d.c || '' );
	}

	function statusOf( d ) {
		if ( 'missing' === d.s ) {
			return t.nothing;
		}
		if ( 'unloaded' === d.s ) {
			return t.notLoaded;
		}
		return d.n > 1 ? fmt( t.loadedTimes, d.n ) : t.loadedOnce;
	}

	// ---------------------------------------------------------------- map

	function nameEl( name, tag ) {
		const cut = name.lastIndexOf( '/' );
		const el = h( tag || 'span', { class: 'name mono', dir: 'ltr' } );
		if ( cut > -1 ) {
			el.append( h( 'span', { class: 'dir', text: name.slice( 0, cut + 1 ) } ) );
		}
		el.append( h( 'span', { class: 'base', text: name.slice( cut + 1 ) } ) );
		return el;
	}

	function metaOf( d ) {
		return [
			t.kinds[ d.k ] || d.k,
			d.title,
			'missing' === d.s ? t.notFound : '',
			d.ln && ! d.in ? fmt( t.line, d.ln ) : '',
			d.lp ? '\u21bb' : '',
		].filter( Boolean ).join( ' \u00b7 ' );
	}

	function branch( node ) {
		const d = node.d;
		const kids = node.kids.filter( visible );
		const li = h( 'li', {
			class: 'node base-' + d.b +
				( d.s ? ' is-' + d.s : '' ) +
				( d.n > 1 ? ' is-many' : '' ) +
				( node.parent ? '' : ' is-root' ),
		} );

		if ( d.c && node.parent ) {
			li.append( h( 'span', { class: 'gate' + ( isLoop( d ) ? ' loop' : '' ), title: ( d.el ? t.elseOf + ' ' : '' ) + d.c } ) );
		}

		const card = h(
			'button',
			{
				class: 'card',
				type: 'button',
				title: ( pathOf( d ) || node.name ) + '\n' + statusOf( d ),
				onclick: () => select( { node } ),
			},
			icon( d.k ),
			h( 'span', { class: 'txt' }, nameEl( node.name ), h( 'span', { class: 'meta', text: metaOf( d ) } ) ),
			d.n > 1 ? h( 'span', { class: 'count', text: '\u00d7' + d.n } ) : null
		);
		const row = h( 'div', { class: 'row' }, card );

		node.el = li;
		node.card = card;
		node.sync = null;
		cards.set( card, node );
		li.append( row );

		if ( kids.length ) {
			const twist = h( 'button', { class: 'twist', type: 'button' } );
			const count = inside( node );
			node.sync = () => {
				twist.textContent = node.open ? '\u2212' : '+' + count;
				twist.title = node.open ? t.collapse : fmt( t.hidden, count );
				twist.setAttribute( 'aria-label', twist.title );
				twist.setAttribute( 'aria-expanded', String( node.open ) );
				li.classList.toggle( 'is-shut', ! node.open );
			};
			twist.addEventListener( 'click', () => {
				node.open = ! node.open;
				node.sync();
			} );
			node.sync();
			row.append( twist );
			li.append( h( 'ul', { class: 'kids' }, ...kids.map( ( kid ) => branch( kid ) ) ) );
		}
		return li;
	}

	function map() {
		const wrap = h( 'div', { class: 'map' } );

		if ( roots.main ) {
			wrap.append( h( 'ul', { class: 'kids root' }, branch( roots.main ) ) );
		} else {
			wrap.append( h( 'p', { class: 'empty', text: t.noTemplate } ) );
		}

		const setup = prefs.setup ? roots.setup.filter( visible ) : [];
		if ( setup.length ) {
			wrap.append(
				h( 'div', { class: 'section' }, h( 'b', { text: t.setupTitle } ), h( 'span', { text: t.setupHelp } ) ),
				h( 'ul', { class: 'kids root' }, ...setup.map( ( node ) => branch( node ) ) )
			);
		}
		return wrap;
	}

	function fold( open ) {
		all.forEach( ( node ) => {
			node.open = open || ! node.parent;
			if ( node.sync ) {
				node.sync();
			}
		} );
	}

	// ------------------------------------------------------------ folders

	function folders() {
		const groups = {};
		const files = {};

		shown().forEach( ( node ) => {
			const d = node.d;
			if ( '' !== filter && ! matches( node ) ) {
				return;
			}
			let file = files[ node.key ];
			if ( ! file ) {
				const path = d.p || d.l || '?';
				// A pattern or a database entry has a name, not a place on disk.
				const parts = d.p || ( 'db' !== d.b && 'none' !== d.b ) ? path.split( '/' ) : [ path ];
				file = { key: node.key, name: parts.pop(), nodes: [] };
				files[ node.key ] = file;

				let dir = groups[ d.b ] = groups[ d.b ] || { b: d.b, path: 'base:' + d.b, dirs: {}, files: [] };
				parts.forEach( ( part ) => {
					dir = dir.dirs[ part ] = dir.dirs[ part ] || { name: part, path: dir.path + '/' + part, dirs: {}, files: [] };
				} );
				dir.files.push( file );
			}
			file.nodes.push( node );
		} );

		const list = h( 'ul', { class: 'ftree' } );
		BASES.concat( Object.keys( groups ).filter( ( b ) => -1 === BASES.indexOf( b ) ) ).forEach( ( b ) => {
			if ( groups[ b ] ) {
				const group = groups[ b ];
				const base = data.bases[ b ] || {};
				list.append( dirItem( group, base.root || t.bases[ b ] || b, ownerOf( { b } ), 'fgroup base-' + b ) );
			}
		} );

		if ( ! list.children.length ) {
			return h( 'p', { class: 'empty', text: '' !== filter ? t.noMatch : t.noTemplate } );
		}
		return list;
	}

	function dirItem( dir, label, tag, cls ) {
		const kids = h( 'ul', null );
		Object.keys( dir.dirs ).sort().forEach( ( name ) => kids.append( dirItem( dir.dirs[ name ], name, '', '' ) ) );
		dir.files
			.sort( ( a, b ) => a.name.localeCompare( b.name ) )
			.forEach( ( file ) => kids.append( h( 'li', null, fileRow( file ) ) ) );

		const row = h(
			'button',
			{ class: 'frow fdir', type: 'button' },
			icon( 'caret' ),
			icon( 'folder' ),
			h( 'span', { class: 'fname mono', dir: 'ltr', text: label } ),
			tag ? h( 'span', { class: 'fkind', text: tag } ) : null
		);
		row.firstChild.setAttribute( 'class', 'caret' );

		const sync = () => {
			const open = ! shutDirs.has( dir.path );
			row.setAttribute( 'aria-expanded', String( open ) );
			kids.hidden = ! open;
		};
		row.addEventListener( 'click', () => {
			if ( ! shutDirs.delete( dir.path ) ) {
				shutDirs.add( dir.path );
			}
			sync();
		} );
		sync();

		return h( 'li', { class: cls || null }, row, kids );
	}

	function fileRow( file ) {
		const first = file.nodes[ 0 ].d;
		const loaded = file.nodes.filter( ( node ) => ! node.d.s );
		const times = loaded.reduce( ( sum, node ) => sum + ( node.d.n || 1 ), 0 );
		const state = loaded.length ? '' : ( file.nodes.some( ( node ) => 'missing' === node.d.s ) ? 'missing' : 'unloaded' );

		return h(
			'button',
			{
				class: 'frow ffile base-' + first.b + ( state ? ' is-' + state : '' ),
				type: 'button',
				'data-key': file.key,
				title: pathOf( first ) || file.name,
				onclick: () => select( 1 === file.nodes.length ? { node: file.nodes[ 0 ] } : { file: file.key } ),
			},
			icon( first.k ),
			h( 'span', { class: 'fname mono', dir: 'ltr', text: file.name } ),
			'missing' === state ? h( 'span', { class: 'chip bad', text: t.notFound } ) : null,
			'unloaded' === state ? h( 'span', { class: 'chip', text: t.showSkipped } ) : null,
			h( 'span', { class: 'fkind', text: [ t.kinds[ first.k ] || first.k, first.title ].filter( Boolean ).join( ' \u00b7 ' ) } ),
			times > 1 ? h( 'span', { class: 'count', text: '\u00d7' + times } ) : null
		);
	}

	// ---------------------------------------------------------- inspector

	function fact( list, term, ...values ) {
		list.append( h( 'dt', { text: term } ) );
		values.forEach( ( value ) => {
			if ( value ) {
				list.append( 'string' === typeof value ? h( 'dd', { text: value } ) : h( 'dd', null, value ) );
			}
		} );
	}

	function copy( text, button ) {
		const done = () => {
			button.textContent = t.copied;
			window.setTimeout( () => {
				button.textContent = t.copy;
			}, 1400 );
		};
		const fallback = () => {
			const area = h( 'textarea', { 'aria-hidden': 'true', style: 'position:fixed;top:0;left:-9999px' } );
			area.value = text;
			document.body.append( area );
			area.select();
			try {
				document.execCommand( 'copy' );
				done();
			} catch ( e ) {
				// Nothing more to try: the path is on screen to select by hand.
			}
			area.remove();
			button.focus();
		};
		if ( window.navigator.clipboard && window.isSecureContext ) {
			window.navigator.clipboard.writeText( text ).then( done, fallback );
		} else {
			fallback();
		}
	}

	function inspect() {
		const side = ui.side;
		const list = ! selected ? [] : ( selected.node ? [ selected.node ] : shown().filter( ( node ) => node.key === selected.file ) );
		const node = list[ 0 ];

		side.textContent = '';
		side.classList.toggle( 'is-idle', ! node );
		if ( ! node ) {
			side.append( h( 'p', { class: 'hint', text: t.pick } ) );
			return;
		}

		const d = node.d;
		const one = 1 === list.length;
		const facts = h( 'dl', { class: 'facts' } );
		const path = pathOf( d );

		side.append(
			h( 'button', { class: 'plain back', type: 'button', text: t.back, onclick: () => select( null ) } ),
			h(
				'div',
				{ class: 'what base-' + d.b },
				icon( d.k ),
				h( 'div', null, nameEl( node.name, 'h3' ), h( 'p', { text: [ t.kinds[ d.k ] || d.k, d.title ].filter( Boolean ).join( ' \u00b7 ' ) } ) )
			),
			facts
		);

		// Status.
		const state = h( 'div', { class: 'tags' } );
		if ( one ) {
			state.append( h( 'span', { class: 'chip' + ( d.s ? ( 'missing' === d.s ? ' bad' : '' ) : ' good' ), text: statusOf( d ) } ) );
		} else {
			const times = list.reduce( ( sum, each ) => sum + ( each.d.s ? 0 : ( each.d.n || 1 ) ), 0 );
			state.append( h( 'span', { class: 'chip' + ( times ? ' good' : '' ), text: times > 1 ? fmt( t.loadedTimes, times ) : ( times ? t.loadedOnce : t.notLoaded ) } ) );
		}
		if ( d.x && 'missing' !== d.s ) {
			state.append( h( 'span', { class: 'chip bad', text: t.notFound } ) );
		}
		fact( facts, t.status, state );

		if ( path ) {
			const button = h( 'button', { class: 'plain', type: 'button', text: t.copy } );
			button.addEventListener( 'click', () => copy( path, button ) );
			fact( facts, t.path, h( 'div', { class: 'with-copy' }, h( 'code', { dir: 'ltr', text: path } ), button ) );
		}

		fact( facts, t.belongs, ownerOf( d ) );
		if ( d.over ) {
			fact( facts, t.replaces, h( 'code', { dir: 'ltr', text: pathOf( d.over ) } ) );
		}

		if ( one ) {
			if ( node.parent ) {
				const by = h( 'div', null );
				by.append(
					h( 'button', { class: 'link mono', type: 'button', dir: 'ltr', text: node.parent.name, onclick: () => reveal( node.parent ) } ),
					d.ln && ! d.in ? ', ' + fmt( t.line, d.ln ) : ''
				);
				const tags = h( 'div', { class: 'tags' } );
				if ( d.lp ) {
					tags.append( h( 'span', { class: 'chip', text: t.inLoop } ) );
				}
				if ( d.sc ) {
					tags.append( h( 'span', { class: 'chip mono', text: fmt( t.inFunction, d.sc ) } ) );
				}
				if ( d.in ) {
					// The template that was running, and the function elsewhere that made the call.
					fact( facts, t.loadedBy, by );
					fact( facts, t.foundIn, h( 'div', null, h( 'span', { class: 'mono', dir: 'ltr', text: pathOf( d.in ) || d.in.p } ), d.ln ? ', ' + fmt( t.line, d.ln ) : '' ), tags.children.length ? tags : null );
				} else {
					fact( facts, d.s ? t.referredBy : t.loadedBy, by, tags.children.length ? tags : null );
				}
			}
			if ( d.v ) {
				fact( facts, d.ln ? t.written : t.with, h( 'code', { dir: 'ltr', text: d.v } ) );
			}
			if ( d.c ) {
				fact( facts, t.when, d.el ? t.elseOf : null, h( 'code', { dir: 'ltr', text: d.c } ) );
			}
		} else {
			const places = h( 'ul', { class: 'places' } );
			list.forEach( ( each ) => {
				places.append(
					h(
						'li',
						null,
						h(
							'button',
							{ type: 'button', title: t.showInMap, onclick: () => reveal( each ) },
							h( 'span', { class: 'where mono', dir: 'ltr', text: each.parent ? each.parent.name : each.name } ),
							each.d.n > 1 ? h( 'span', { class: 'count', text: '\u00d7' + each.d.n } ) : null,
							each.d.s ? h( 'span', { class: 'chip', text: t.showSkipped } ) : null,
							each.d.ln && ! each.d.in ? h( 'span', { class: 'ln', text: fmt( t.line, each.d.ln ) } ) : null
						)
					)
				);
			} );
			fact( facts, fmt( t.places, list.length ), places );
		}

		if ( -1 !== node.name.indexOf( '*' ) ) {
			side.append( h( 'p', { class: 'note', text: t.dynamic } ) );
		}
		if ( one && d.inf ) {
			side.append( h( 'p', { class: 'note', text: t.inferred } ) );
		}
		if ( d.db ) {
			side.append( h( 'p', { class: 'note', text: t.fromDb } ) );
		}

		if ( one && 'map' !== prefs.view ) {
			side.append( h( 'button', { class: 'plain act', type: 'button', text: t.showInMap, onclick: () => reveal( node ) } ) );
		}
		if ( d.edit ) {
			side.append(
				h( 'div', null, h( 'a', { class: 'act', href: d.edit, target: '_blank', rel: 'noopener', text: 'pattern' === d.k || 'synced' === d.k ? t.editPattern : t.edit } ) )
			);
		}
	}

	// ------------------------------------------------------------ drawing

	/** Mark what is selected and what the filter matches, without drawing anything again. */
	function paint() {
		const key = selected ? ( selected.node ? selected.node.key : selected.file ) : null;

		if ( 'map' === prefs.view ) {
			let found = 0;
			all.forEach( ( node ) => {
				if ( ! node.el ) {
					return;
				}
				const hit = matches( node );
				const chosen = !! selected && selected.node === node;
				found += hit ? 1 : 0;
				node.el.classList.toggle( 'is-selected', chosen );
				node.el.classList.toggle( 'is-same', ! chosen && null !== key && node.key === key );
				node.el.classList.toggle( 'is-match', hit );
				node.el.classList.toggle( 'is-dim', '' !== filter && ! hit );
				node.card.setAttribute( 'aria-pressed', String( chosen ) );
			} );
			ui.miss.hidden = '' === filter || found > 0;
			return;
		}

		ui.miss.hidden = true;
		ui.stage.querySelectorAll( '.ffile' ).forEach( ( row ) => {
			const chosen = null !== key && row.getAttribute( 'data-key' ) === key;
			row.classList.toggle( 'is-selected', chosen );
			row.setAttribute( 'aria-pressed', String( chosen ) );
		} );
	}

	function draw() {
		const folded = 'folders' === prefs.view;

		all.forEach( ( node ) => {
			node.el = null;
			node.card = null;
			node.sync = null;
		} );

		ui.stage.textContent = '';
		ui.stage.classList.toggle( 'is-folders', folded );
		ui.stage.append( ui.miss, folded ? folders() : map() );
		ui.views.forEach( ( button ) => button.setAttribute( 'aria-pressed', String( button.value === prefs.view ) ) );
		ui.folds.hidden = folded;
		paint();
	}

	function select( next ) {
		selected = next;
		paint();
		inspect();
	}

	/** Go to one place in the map, opening whatever is folded above it. */
	function reveal( node ) {
		for ( let up = node.parent; up; up = up.parent ) {
			up.open = true;
		}
		prefs.view = 'map';
		save();
		draw();
		select( { node } );
		if ( node.card ) {
			node.card.scrollIntoView( { block: 'nearest', inline: 'nearest' } );
			node.card.focus( { preventScroll: true } );
		}
	}

	function keys( event ) {
		if ( 'Escape' === event.key ) {
			event.preventDefault();
			close();
			return;
		}

		const card = event.target && event.target.closest ? event.target.closest( '.card' ) : null;
		const node = card ? cards.get( card ) : null;
		if ( ! node ) {
			return;
		}

		let to = null;
		if ( 'ArrowDown' === event.key || 'ArrowUp' === event.key ) {
			const list = Array.from( ui.stage.querySelectorAll( '.card' ) ).filter( ( el ) => null !== el.offsetParent );
			to = list[ list.indexOf( card ) + ( 'ArrowDown' === event.key ? 1 : -1 ) ];
		} else if ( event.key === ( data.rtl ? 'ArrowLeft' : 'ArrowRight' ) ) {
			const kid = node.kids.filter( visible )[ 0 ];
			if ( kid ) {
				if ( ! node.open ) {
					node.open = true;
					node.sync();
				}
				to = kid.card;
			}
		} else if ( event.key === ( data.rtl ? 'ArrowRight' : 'ArrowLeft' ) ) {
			to = node.parent ? node.parent.card : null;
		} else {
			return;
		}

		event.preventDefault();
		if ( to ) {
			to.focus();
			to.scrollIntoView( { block: 'nearest', inline: 'nearest' } );
		}
	}

	// -------------------------------------------------------------- frame

	function height( value ) {
		const most = Math.max( MIN_HEIGHT, window.innerHeight - 80 );
		prefs.h = Math.round( Math.min( most, Math.max( MIN_HEIGHT, value ) ) );
		ui.panel.style.setProperty( '--h', prefs.h + 'px' );
		if ( prefs.open ) {
			document.documentElement.style.marginBottom = prefs.h + 'px';
		}
	}

	function grip() {
		const el = h( 'div', {
			class: 'grip',
			role: 'separator',
			tabindex: '0',
			'aria-orientation': 'horizontal',
			'aria-label': t.resize,
			title: t.resize,
		} );
		const move = ( event ) => height( window.innerHeight - event.clientY );

		el.addEventListener( 'pointerdown', ( event ) => {
			event.preventDefault();
			el.setPointerCapture( event.pointerId );
			ui.panel.classList.add( 'is-resizing' );
			el.addEventListener( 'pointermove', move );
		} );
		[ 'pointerup', 'pointercancel' ].forEach( ( type ) => {
			el.addEventListener( type, () => {
				el.removeEventListener( 'pointermove', move );
				ui.panel.classList.remove( 'is-resizing' );
				save();
			} );
		} );
		el.addEventListener( 'keydown', ( event ) => {
			if ( 'ArrowUp' === event.key || 'ArrowDown' === event.key ) {
				event.preventDefault();
				height( prefs.h + ( 'ArrowUp' === event.key ? 24 : -24 ) );
				save();
			}
		} );
		return el;
	}

	function option( key, label ) {
		const box = h( 'input', { type: 'checkbox' } );
		box.checked = prefs[ key ];
		box.addEventListener( 'change', () => {
			prefs[ key ] = box.checked;
			save();
			draw();
			inspect();
		} );
		return h( 'label', null, box, label );
	}

	function trail() {
		const el = h( 'div', { class: 'trail' } );
		const steps = [];

		( data.hierarchy || [] ).forEach( ( entry ) => {
			let done = false;
			( entry.names || [] ).forEach( ( name ) => {
				// WordPress stops at the first file it finds.
				if ( ! done ) {
					steps.push( { name: name.n, hit: !! name.hit, type: entry.type } );
					done = !! name.hit;
				}
			} );
		} );

		if ( steps.length ) {
			el.append( h( 'span', { class: 'lead', text: t.looked } ) );
			steps.forEach( ( step, index ) => {
				if ( index ) {
					el.append( h( 'span', { class: 'arrow', 'aria-hidden': 'true', text: '\u203a' } ) );
				}
				el.append(
					h( 'span', {
						class: 'step mono' + ( step.hit ? ' hit' : '' ),
						dir: 'ltr',
						title: step.hit ? t.chosen : null,
						text: ( step.hit ? '\u2713 ' : '' ) + step.name,
					} )
				);
			} );
		}

		if ( steps.length && roots.main && ! steps.some( ( step ) => step.hit ) ) {
			el.append( h( 'span', { class: 'aside', text: t.replaced } ) );
		}

		if ( data.is && data.is.length ) {
			el.append( h( 'span', { class: 'lead push', text: t.pageIs } ) );
			data.is.forEach( ( name ) => el.append( h( 'span', { class: 'is mono', dir: 'ltr', text: name + '()' } ) ) );
		}
		return el.children.length ? el : null;
	}

	function foot() {
		const el = h( 'div', { class: 'foot' } );
		const legend = h( 'span', { class: 'legend key', role: 'group', 'aria-label': t.legend } );
		const used = {};
		const flags = {};

		all.forEach( ( node ) => {
			used[ node.d.b ] = true;
			flags.cond = flags.cond || ( !! node.d.c && ! isLoop( node.d ) );
			flags.loop = flags.loop || isLoop( node.d );
			flags.skip = flags.skip || 'unloaded' === node.d.s;
			flags.gone = flags.gone || 'missing' === node.d.s;
			flags.many = flags.many || node.d.n > 1;
		} );

		BASES.forEach( ( b ) => {
			if ( used[ b ] ) {
				legend.append( h( 'span', { class: 'key base-' + b, title: ownerOf( { b } ) }, h( 'i', null ), t.bases[ b ] || b ) );
			}
		} );
		[ [ 'cond', t.legendCond ], [ 'loop', t.inLoop ], [ 'many', t.legendLoop ], [ 'skip', t.showSkipped ], [ 'gone', t.notFound ] ].forEach( ( pair ) => {
			if ( flags[ pair[ 0 ] ] ) {
				legend.append( h( 'span', { class: 'key' }, h( 'i', { class: pair[ 0 ] } ), pair[ 1 ] ) );
			}
		} );
		legend.style.gap = '3px 14px';
		legend.style.flexWrap = 'wrap';

		el.append( legend );

		const stats = data.stats || {};
		if ( stats.partial ) {
			el.append( h( 'span', { class: 'warn', title: t.partialHelp + ( stats.kept ? ' ' + t.partialMore : '' ), text: t.partial } ) );
		}
		if ( undefined !== stats.ms ) {
			const ms = Math.round( ( stats.ms + ( stats.traceMs || 0 ) ) * 100 ) / 100;
			el.append( h( 'span', { class: 'push', text: fmt( t.builtIn, ms ) } ) );
		}
		links( el, undefined === stats.ms );
		return el;
	}

	function links( el, push ) {
		const to = data.links || {};
		[ [ 'report', t.report ], [ 'request', t.request ], [ 'repo', 'GitHub' ] ].forEach( ( pair, index ) => {
			if ( to[ pair[ 0 ] ] ) {
				el.append(
					h( 'a', {
						class: push && 0 === index ? 'push' : null,
						href: to[ pair[ 0 ] ],
						target: '_blank',
						rel: 'noopener noreferrer',
						text: pair[ 1 ],
					} )
				);
			}
		} );
	}

	function tally() {
		const files = {};
		all.forEach( ( node ) => {
			files[ node.key ] = files[ node.key ] || ! node.d.s;
		} );
		const keys = Object.keys( files );
		const loaded = keys.filter( ( key ) => files[ key ] ).length;
		const el = h( 'div', { class: 'tally' }, h( 'span', { text: fmt( t.filesLoaded, loaded ) } ) );
		if ( keys.length > loaded ) {
			el.append( h( 'span', { text: fmt( t.filesNot, keys.length - loaded ) } ) );
		}
		return el;
	}

	function host() {
		if ( ui ) {
			return;
		}
		read();

		const root = h( 'div', { id: 'tktemplatetree-root' } );
		root.style.cssText = 'all:initial;display:block;position:fixed;left:0;right:0;bottom:0;z-index:99998;';
		const shadow = root.attachShadow( { mode: 'open' } );
		const wrap = h( 'div', { hidden: true } );
		const show = () => {
			wrap.hidden = false;
		};

		ui = { root, wrap, panel: null, launch: null };

		if ( data.css ) {
			shadow.append( h( 'link', { rel: 'stylesheet', href: data.css, onload: show, onerror: show } ) );
		} else {
			show();
		}

		ui.launch = h( 'button', { class: 'launch', type: 'button', title: t.show, hidden: true, onclick: () => open( true ) }, icon( 'tree' ), data.label || t.title || '' );
		wrap.append( ui.launch );
		shadow.append( wrap );
		document.body.append( root );
	}

	function frame() {
		if ( ui.panel ) {
			return;
		}

		const panel = h( 'section', { class: 'ttt', dir: data.rtl ? 'rtl' : 'ltr', 'aria-label': t.title, hidden: true } );
		const shut = h( 'button', { class: 'plain shut', type: 'button', title: t.close, 'aria-label': t.close, onclick: close }, icon( 'close' ) );
		const title = h( 'h2', { class: 'title', title: t.theme || null }, icon( 'tree' ), t.title || 'Template tree' );

		ui.panel = panel;
		panel.addEventListener( 'keydown', keys );
		panel.append( grip() );

		if ( data.error || ( ! roots.main && ! roots.setup.length ) ) {
			const bar = h( 'div', { class: 'bar' }, title, h( 'span', { class: 'tally' } ), shut );
			const body = h( 'div', { class: 'body' }, h( 'div', { class: 'stage is-folders' }, h( 'p', { class: 'empty' }, data.error ? t.failed || 'The tree could not be built for this page.' : t.noTemplate, data.detail ? h( 'code', { text: data.detail } ) : null ) ) );
			const end = h( 'div', { class: 'foot' } );
			links( end, true );
			panel.append( bar, body, end );
			ui.wrap.append( panel );
			return;
		}

		const views = [ [ 'map', t.viewMap, 'tree' ], [ 'folders', t.viewFolders, 'folder' ] ].map( ( view ) => {
			return h(
				'button',
				{
					type: 'button',
					value: view[ 0 ],
					onclick: () => {
						prefs.view = view[ 0 ];
						save();
						draw();
						inspect();
					},
				},
				icon( view[ 2 ] ),
				view[ 1 ]
			);
		} );

		const opts = h( 'div', { class: 'opts' } );
		if ( all.some( ( node ) => node.d.s ) ) {
			opts.append( option( 'skipped', t.showSkipped ) );
		}
		if ( all.some( ( node ) => node.pluginOnly ) ) {
			opts.append( option( 'plugins', t.showPlugins ) );
		}
		if ( roots.setup.length && roots.main ) {
			opts.append( option( 'setup', t.showSetup ) );
		} else if ( ! roots.main ) {
			prefs.setup = true;
		}

		const find = h( 'input', { class: 'find', type: 'search', placeholder: t.filter, 'aria-label': t.filter } );
		find.addEventListener( 'input', () => {
			filter = find.value.trim().toLowerCase();
			if ( '' !== filter ) {
				all.forEach( ( node ) => {
					if ( matches( node ) ) {
						for ( let up = node.parent; up; up = up.parent ) {
							up.open = true;
						}
					}
				} );
			}
			draw();
		} );
		// Typing in the box must not trigger the page's own keyboard shortcuts.
		find.addEventListener( 'keydown', ( event ) => {
			if ( 'Escape' !== event.key ) {
				event.stopPropagation();
			}
		} );

		ui.views = views;
		ui.folds = h(
			'span',
			{ class: 'seg folds' },
			h( 'button', { type: 'button', text: t.expandAll, onclick: () => fold( true ) } ),
			h( 'button', { type: 'button', text: t.collapseAll, onclick: () => fold( false ) } )
		);
		ui.miss = h( 'p', { class: 'empty', text: t.noMatch, hidden: true } );
		ui.stage = h( 'div', { class: 'stage' } );
		ui.side = h( 'aside', { class: 'side is-idle', 'aria-label': t.details } );

		panel.append(
			h( 'div', { class: 'bar' }, title, h( 'span', { class: 'seg', role: 'group', 'aria-label': t.views }, ...views ), ui.folds, opts, find, tally(), shut ),
			trail(),
			h( 'div', { class: 'body' }, ui.stage, ui.side ),
			foot()
		);
		ui.wrap.append( panel );

		draw();
		inspect();
	}

	// ------------------------------------------------------- open and shut

	function mark() {
		if ( item ) {
			item.classList.toggle( 'tktemplatetree-open', prefs.open );
		}
		if ( ui && ui.launch ) {
			ui.launch.hidden = prefs.open || !! document.getElementById( 'wpadminbar' );
		}
	}

	function open( byHand ) {
		host();
		frame();
		prefs.open = true;
		save();

		ui.panel.hidden = false;
		if ( null === pageMargin ) {
			pageMargin = document.documentElement.style.marginBottom;
		}
		height( prefs.h );
		mark();

		if ( true === byHand ) {
			const first = roots.main && roots.main.card ? roots.main.card : ui.panel.querySelector( 'button' );
			if ( first ) {
				first.focus( { preventScroll: true } );
			}
		}
	}

	function close() {
		prefs.open = false;
		save();
		if ( ui && ui.panel ) {
			ui.panel.hidden = true;
		}
		if ( null !== pageMargin ) {
			document.documentElement.style.marginBottom = pageMargin;
			pageMargin = null;
		}
		mark();

		const link = item ? item.querySelector( 'a' ) : ( ui ? ui.launch : null );
		if ( link ) {
			link.focus( { preventScroll: true } );
		}
	}

	if ( item ) {
		item.addEventListener( 'click', ( event ) => {
			const link = event.target.closest ? event.target.closest( 'a[href="#tktemplatetree"]' ) : null;
			if ( link ) {
				event.preventDefault();
				if ( prefs.open ) {
					close();
				} else {
					open( true );
				}
			}
		} );
	}

	window.addEventListener( 'resize', () => {
		if ( prefs.open && ui && ui.panel ) {
			height( prefs.h );
		}
	} );

	if ( prefs.open ) {
		open( false );
	} else if ( ! document.getElementById( 'wpadminbar' ) ) {
		// No toolbar on this site's front end: a small button stands in for it.
		host();
		mark();
	}
}() );
