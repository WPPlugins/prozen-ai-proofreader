/**
 * Prozen AI Proofreader: block editor sidebar.
 *
 * Exports the post text for an AI chat and applies point fixes returned by the AI.
 * Nothing is sent anywhere by this plugin: the user copies and pastes manually.
 */
( function ( wp ) {
	'use strict';

	const { registerPlugin } = wp.plugins;
	const { createElement: el, useState, useRef } = wp.element;
	const { Button, TextareaControl, PanelBody } = wp.components;
	const { select, dispatch } = wp.data;
	const { __, sprintf } = wp.i18n;
	const richText = wp.richText;
	const apiFetch = wp.apiFetch;
	const PluginSidebar = ( wp.editor && wp.editor.PluginSidebar ) || ( wp.editPost && wp.editPost.PluginSidebar );

	if ( ! PluginSidebar ) {
		return;
	}

	/* ===================== Settings ===================== */

	// Maximum length of a fragment in a fix. Longer means rewriting, not correcting.
	const MAX_FIX_LEN = 120;

	const ALLOWED_TYPES = [ 'spelling', 'grammar', 'punctuation', 'obvious_style' ];

	// Blocks that are never touched.
	const SKIP_BLOCKS = [ 'core/code', 'core/html', 'core/shortcode', 'core/preformatted', 'core/freeform', 'core/missing', 'core/block', 'core/template-part' ];

	// Blocks without text: not reported as "not checked".
	const IGNORE_SILENT = [ 'core/separator', 'core/spacer', 'core/more', 'core/nextpage', 'core/page-list', 'core/latest-posts', 'core/archives', 'core/categories', 'core/tag-cloud', 'core/search', 'core/calendar', 'core/rss', 'core/social-links', 'core/audio', 'core/file', 'core/post-title', 'core/post-content' ];

	const config = window.prozenAipConfig || {};
	const extraValue = typeof config.extra === 'string' ? config.extra : '';
	const apiReady = !! config.apiReady;
	const chunkChars = config.chunkChars > 0 ? config.chunkChars : 2000;
	const settingsUrl = typeof config.settingsUrl === 'string' ? config.settingsUrl : '';
	const protectedWords = Array.isArray( config.protectedWords ) ? config.protectedWords : [];

	/* ===================== Utilities ===================== */

	function hash( s, len ) {
		let h = 0x811c9dc5;
		for ( let i = 0; i < s.length; i++ ) {
			h ^= s.charCodeAt( i );
			h = Math.imul( h, 0x01000193 );
		}
		return ( '00000000' + ( h >>> 0 ).toString( 16 ) ).slice( -( len || 4 ) );
	}

	function toStr( v ) {
		if ( v === null || v === undefined ) {
			return '';
		}
		if ( typeof v === 'string' ) {
			return v;
		}
		if ( typeof v.toHTMLString === 'function' ) {
			return v.toHTMLString();
		}
		return String( v );
	}

	// Which kind of target a reference belongs to.
	function refKind( ref ) {
		const s = String( ref || '' );
		if ( 0 === s.indexOf( 'title-' ) ) {
			return 'title';
		}
		if ( 0 === s.indexOf( 'excerpt-' ) ) {
			return 'excerpt';
		}
		return 'block';
	}

	// Normalization for comparison. String length does NOT change, so indexes match the original.
	const NORM = { '\u0451': '\u0435', '\u0401': '\u0415', '\u00a0': ' ', '\u202f': ' ', '\u00AB': '"', '\u00BB': '"', '\u201C': '"', '\u201D': '"', '\u201E': '"', '\u2018': "'", '\u2019': "'", '\u2013': '-', '\u2014': '-', '\u2212': '-', '\u2026': '.' };
	const NORM_RE = new RegExp( '[' + Object.keys( NORM ).join( '' ) + ']', 'g' );
	const norm = ( s ) => s.replace( NORM_RE, ( m ) => NORM[ m ] );

	// AI sometimes escapes characters as HTML entities: try that variant too.
	const hasEnt = ( x ) => /&(lt|gt|amp|quot|#39);/.test( x || '' );
	const dec = ( x ) => ( x || '' ).replace( /&lt;/g, '<' ).replace( /&gt;/g, '>' ).replace( /&quot;/g, '"' ).replace( /&#39;/g, "'" ).replace( /&amp;/g, '&' );

	// Protected words (settings): fixes that touch them are discarded silently.
	const WORD_CH = /[\p{L}\p{N}_]/u;
	const lower = ( s ) => {
		const l = s.toLowerCase();
		return l.length === s.length ? l : s;
	};

	function protectedRanges( text ) {
		const ranges = [];
		if ( ! protectedWords.length ) {
			return ranges;
		}
		const T = lower( norm( text ) );
		protectedWords.forEach( ( w ) => {
			const W = lower( norm( String( w ).trim() ) );
			if ( ! W ) {
				return;
			}
			let i = T.indexOf( W );
			while ( i !== -1 ) {
				const before = i > 0 ? T[ i - 1 ] : '';
				const after = i + W.length < T.length ? T[ i + W.length ] : '';
				if ( ! ( before && WORD_CH.test( before ) ) && ! ( after && WORD_CH.test( after ) ) ) {
					ranges.push( [ i, i + W.length ] );
				}
				i = T.indexOf( W, i + 1 );
			}
		} );
		return ranges;
	}

	// len = 0 means an insertion at pos (allowed next to a protected word, not inside it).
	function touchesProtected( text, pos, len ) {
		return protectedRanges( text ).some( ( r ) => ( len > 0 ? pos < r[ 1 ] && pos + len > r[ 0 ] : pos > r[ 0 ] && pos < r[ 1 ] ) );
	}

	// Line format: "acme/pricing-table: title, description".
	function parseExtra( str ) {
		const map = {};
		str.split( '\n' ).forEach( ( line ) => {
			const i = line.indexOf( ':' );
			if ( i < 1 ) {
				return;
			}
			const name = line.slice( 0, i ).trim();
			const attrs = line.slice( i + 1 ).split( ',' ).map( ( s ) => s.trim() ).filter( Boolean );
			if ( name && attrs.length ) {
				map[ name ] = attrs;
			}
		} );
		return map;
	}

	function notice( type, msg ) {
		dispatch( 'core/notices' ).createNotice( type, msg, { type: 'snackbar', isDismissible: true } );
	}

	async function copyText( text ) {
		try {
			await navigator.clipboard.writeText( text );
			return true;
		} catch ( e ) {
			const ta = document.createElement( 'textarea' );
			ta.value = text;
			ta.style.position = 'fixed';
			ta.style.opacity = '0';
			document.body.appendChild( ta );
			ta.select();
			let ok = false;
			try {
				ok = document.execCommand( 'copy' );
			} catch ( e2 ) {
				ok = false;
			}
			document.body.removeChild( ta );
			return ok;
		}
	}

	/* ===================== Collecting text from blocks ===================== */

	// Which block attributes are text (by the block schema).
	function textAttrs( blockName ) {
		const type = wp.blocks.getBlockType( blockName );
		const out = [];
		if ( ! type || ! type.attributes ) {
			return out;
		}
		Object.keys( type.attributes ).forEach( ( k ) => {
			const a = type.attributes[ k ];
			if ( a.multiline ) {
				return; // Old lists (values) and similar: skipped.
			}
			if ( a.type === 'rich-text' || a.source === 'rich-text' || a.source === 'html' ) {
				out.push( { key: k, mode: 'rich' } );
			} else if ( a.source === 'text' ) {
				out.push( { key: k, mode: 'plain' } );
			}
		} );
		return out;
	}

	function collect() {
		const extra = parseExtra( extraValue );
		const targets = [];
		const fields = { title: false, excerpt: false };
		const skipped = {};
		const addSkip = ( name, why ) => {
			skipped[ name ] = skipped[ name ] || { why: why, n: 0 };
			skipped[ name ].n++;
		};

		// The post title and excerpt are post attributes, not blocks, but they are checked
		// in the same way and appear in the export with their own labels.
		const editor = select( 'core/editor' );
		const addField = ( kind, name, raw, mode ) => {
			raw = toStr( raw );
			const text = mode === 'rich' ? richText.create( { html: raw } ).text : raw;
			if ( ! text.trim() ) {
				return;
			}
			fields[ kind ] = true;
			targets.push( { kind: kind, clientId: null, name: name, key: null, mode: mode, raw: raw, text: text } );
		};
		if ( editor ) {
			addField( 'title', 'core/post-title', editor.getEditedPostAttribute( 'title' ), 'rich' );
			addField( 'excerpt', 'core/post-excerpt', editor.getEditedPostAttribute( 'excerpt' ), 'plain' );
		}

		function walk( blocks ) {
			blocks.forEach( ( b ) => {
				if ( SKIP_BLOCKS.indexOf( b.name ) !== -1 ) {
					addSkip( b.name, __( 'excluded', 'prozen-ai-proofreader' ) );
				} else {
					const attrs = textAttrs( b.name );
					( extra[ b.name ] || [] ).forEach( ( k ) => {
						if ( ! attrs.some( ( a ) => a.key === k ) ) {
							attrs.push( { key: k, mode: 'auto' } );
						}
					} );
					attrs.forEach( ( a ) => {
						const raw = toStr( b.attributes[ a.key ] );
						if ( ! raw.trim() ) {
							return;
						}
						let mode = a.mode;
						if ( mode === 'auto' ) {
							mode = /[<&]/.test( raw ) ? 'rich' : 'plain';
						}
						const text = mode === 'rich' ? richText.create( { html: raw } ).text : raw;
						if ( ! text.trim() ) {
							return;
						}
						targets.push( { kind: 'block', clientId: b.clientId, name: b.name, key: a.key, mode: mode, raw: raw, text: text } );
					} );
					const hasInner = b.innerBlocks && b.innerBlocks.length;
					if ( ! attrs.length && ! hasInner && IGNORE_SILENT.indexOf( b.name ) === -1 ) {
						addSkip( b.name, __( 'no text attributes', 'prozen-ai-proofreader' ) );
					}
				}
				if ( b.innerBlocks && b.innerBlocks.length ) {
					walk( b.innerBlocks );
				}
			} );
		}
		walk( select( 'core/block-editor' ).getBlocks() );

		let blockNo = 0;
		targets.forEach( ( t ) => {
			if ( 'block' === t.kind ) {
				blockNo++;
				t.ref = 'b' + blockNo + '-' + hash( t.raw );
			} else {
				t.ref = t.kind + '-' + hash( t.raw );
			}
		} );
		const docId = hash( targets.map( ( t ) => t.raw ).join( '\u0001' ), 8 );
		const chars = targets.reduce( ( n, t ) => n + t.text.length, 0 );
		return { targets: targets, skipped: skipped, docId: docId, chars: chars, fields: fields };
	}

	function buildExport( c ) {
		const body = c.targets.map( ( t ) => '[[' + t.ref + ']]\n' + t.text ).join( '\n\n' );
		const prompt = String( config.manualPrompt || '' ).split( '{{DOC_ID}}' ).join( c.docId );
		return prompt + '\n\n=== ARTICLE ===\n\n' + body + '\n\n=== END OF ARTICLE ===';
	}

	/* ===================== Parsing and validating fixes ===================== */

	// Main format: \u27E6FIX ref=... type=...\u27E7 \u27E6CTX\u27E7... \u27E6OLD\u27E7... \u27E6NEW\u27E7... \u27E6END\u27E7
	// Each block is parsed independently: a damaged block does not affect the others.
	function parseDelimited( s ) {
		const docM = s.match( /\u27E6DOC\u27E7\s*([^\s\u27E6]+)/ );
		const fixes = [];
		const broken = [];
		s.split( /(?=\u27E6FIX)/ ).filter( ( c ) => c.indexOf( '\u27E6FIX' ) === 0 ).forEach( ( chunk ) => {
			const endI = chunk.indexOf( '\u27E6END\u27E7' );
			const raw = ( endI >= 0 ? chunk.slice( 0, endI ) : chunk ).replace( /`{3}\s*$/, '' ).trim();
			const head = raw.match( /^\u27E6FIX\s*([^\u27E7]*)\u27E7/ );
			if ( ! head ) {
				broken.push( raw );
				return;
			}
			const clean = ( x ) => ( x ? x.replace( /["'\[\]]/g, '' ) : x );
			const ref = clean( ( head[ 1 ].match( /ref\s*=\s*([^\s\u27E7]+)/ ) || [] )[ 1 ] );
			const type = clean( ( head[ 1 ].match( /type\s*=\s*([^\s\u27E7]+)/ ) || [] )[ 1 ] );
			const body = raw.slice( head[ 0 ].length );
			const fields = {};
			const re = /\u27E6(CTX|OLD|NEW)\u27E7([\s\S]*?)(?=\u27E6(?:CTX|OLD|NEW)\u27E7|$)/g;
			let m;
			while ( ( m = re.exec( body ) ) ) {
				fields[ m[ 1 ] ] = m[ 2 ].trim();
			}
			if ( ! ref || fields.OLD === undefined || fields.NEW === undefined ) {
				broken.push( raw );
				return;
			}
			fixes.push( { ref: ref, type: type, context: fields.CTX || '', original: fields.OLD, replacement: fields.NEW } );
		} );
		return { doc_id: docM ? docM[ 1 ] : '', fixes: fixes, broken: broken };
	}

	// The format is detected automatically; JSON is the fallback.
	function parseResponse( s ) {
		if ( s.indexOf( '\u27E6FIX' ) !== -1 || s.indexOf( '\u27E6DOC\u27E7' ) !== -1 ) {
			return parseDelimited( s );
		}
		return parseJSON( s );
	}

	function parseJSON( s ) {
		s = s.trim();
		const a = s.indexOf( '{' );
		const b = s.lastIndexOf( '}' );
		if ( a < 0 || b < a ) {
			throw new Error( __( 'Neither the \u27E6FIX\u27E7 format nor JSON was found in the text.', 'prozen-ai-proofreader' ) );
		}
		const body = s.slice( a, b + 1 );
		try {
			return JSON.parse( body );
		} catch ( e ) {
			// Fallback: parse fixes one by one; valid ones are kept, damaged ones are listed separately.
			const m = body.match( /"fixes"\s*:\s*\[/ );
			if ( ! m ) {
				throw e;
			}
			const docM = body.match( /"doc_id"\s*:\s*"([^"]*)"/ );
			const fixes = [];
			const broken = [];
			splitObjects( body.slice( m.index + m[ 0 ].length ) ).forEach( ( o ) => {
				try {
					fixes.push( JSON.parse( o ) );
				} catch ( e2 ) {
					broken.push( o );
				}
			} );
			if ( ! fixes.length && ! broken.length ) {
				throw e;
			}
			return { doc_id: docM ? docM[ 1 ] : '', fixes: fixes, broken: broken };
		}
	}

	// Splits the array text into top-level {...} objects, respecting strings and escapes.
	function splitObjects( str ) {
		const out = [];
		let depth = 0;
		let inStr = false;
		let esc = false;
		let start = -1;
		for ( let i = 0; i < str.length; i++ ) {
			const ch = str[ i ];
			if ( inStr ) {
				if ( esc ) {
					esc = false;
				} else if ( ch === '\\' ) {
					esc = true;
				} else if ( ch === '"' ) {
					inStr = false;
				}
				continue;
			}
			if ( ch === '"' ) {
				inStr = true;
				continue;
			}
			if ( ch === '{' ) {
				if ( depth === 0 ) {
					start = i;
				}
				depth++;
			} else if ( ch === '}' ) {
				depth--;
				if ( depth === 0 && start >= 0 ) {
					out.push( str.slice( start, i + 1 ) );
					start = -1;
				}
				if ( depth < 0 ) {
					break;
				}
			} else if ( ch === ']' && depth === 0 ) {
				break;
			}
		}
		return out;
	}

	// Find the position of "original" in the block text (using the context).
	function locate( t, fix ) {
		const T = norm( t.text );
		const O = norm( fix.original );
		const C = fix.context ? norm( fix.context ) : '';
		let pos = -1;
		let warn = '';
	if ( C && C.indexOf( O ) !== -1 ) {
		const ci = T.indexOf( C );
		if ( ci !== -1 && T.indexOf( C, ci + 1 ) === -1 ) {
			const k1 = C.indexOf( O );
			const k2 = C.indexOf( O, k1 + 1 );
			if ( k2 === -1 ) {
				pos = ci + k1;
			} else {
				// Fragment appears multiple times in context (e.g. duplicate word).
				const between = C.slice( k1 + O.length, k2 );
				const isAdjacent = /^\s*$/.test( between );
				if ( isAdjacent || ! fix.replacement ) {
					pos = ci + k2;
					if ( ! isAdjacent ) {
						warn = __( 'repeated text, context mismatch', 'prozen-ai-proofreader' );
					}
				} else {
					return { err: __( 'ambiguous match in context', 'prozen-ai-proofreader' ) };
				}
			}
		}
	}
	if ( pos < 0 ) {
		const i1 = T.indexOf( O );
		if ( i1 === -1 ) {
			return { err: __( 'original text not found', 'prozen-ai-proofreader' ), missing: true };
		}
		const i2 = T.indexOf( O, i1 + 1 );
		if ( i2 !== -1 ) {
			const between = T.slice( i1 + O.length, i2 );
			if ( /^\s*$/.test( between ) || ! fix.replacement ) {
				pos = i2;
			} else {
				return { err: __( 'repeated text, context mismatch', 'prozen-ai-proofreader' ) };
			}
		} else {
			pos = i1;
			if ( C ) {
				warn = __( 'approximate context match', 'prozen-ai-proofreader' );
			}
		}
	}
		return { pos: pos, len: O.length, warn: warn };
	}

	// Remove the common prefix/suffix: change as few characters as possible.
	function trimCommon( actual, rep ) {
		const A = norm( actual );
		const R = norm( rep );
		let p = 0;
		while ( p < A.length && p < R.length && A[ p ] === R[ p ] ) {
			p++;
		}
		let s = 0;
		while ( s < A.length - p && s < R.length - p && A[ A.length - 1 - s ] === R[ R.length - 1 - s ] ) {
			s++;
		}
		return { p: p, s: s };
	}

	// Similarity of two strings from 0 to 1 (1 minus normalized Levenshtein distance).
	function similarity( a, b ) {
		a = norm( a ).toLowerCase();
		b = norm( b ).toLowerCase();
		const n = Math.max( a.length, b.length );
		if ( ! n ) {
			return 1;
		}
		let prev = [];
		for ( let j = 0; j <= b.length; j++ ) {
			prev[ j ] = j;
		}
		for ( let i = 1; i <= a.length; i++ ) {
			const cur = [ i ];
			for ( let j = 1; j <= b.length; j++ ) {
				cur[ j ] = Math.min( prev[ j ] + 1, cur[ j - 1 ] + 1, prev[ j - 1 ] + ( a[ i - 1 ] === b[ j - 1 ] ? 0 : 1 ) );
			}
			prev = cur;
		}
		return 1 - prev[ b.length ] / n;
	}

	const sameFmt = ( a, b ) => JSON.stringify( a || null ) === JSON.stringify( b || null );

	// Can the range be replaced safely in a rich-text value, and which format is inherited.
	function rangeInfo( v, pos, len ) {
		if ( len > 0 ) {
			for ( let i = pos; i < pos + len; i++ ) {
				if ( v.text[ i ] === '\ufffc' ) {
					return { manual: __( 'embedded object inside fragment', 'prozen-ai-proofreader' ) };
				}
				if ( ! sameFmt( v.formats[ i ], v.formats[ pos ] ) ) {
					return { manual: __( 'crosses link/style boundary (apply manually)', 'prozen-ai-proofreader' ) };
				}
			}
			return { fmt: v.formats[ pos ] };
		}
		const a = pos > 0 ? v.formats[ pos - 1 ] : undefined;
		const b = pos < v.text.length ? v.formats[ pos ] : undefined;
		return { fmt: sameFmt( a, b ) ? a : undefined };
	}

	function spliceValue( v, pos, len, repl, fmt ) {
		const n = v.text.length;
		const f = [];
		const r = [];
		for ( let i = 0; i < n; i++ ) {
			f[ i ] = v.formats[ i ];
			r[ i ] = v.replacements[ i ];
		}
		const insF = [];
		const insR = [];
		for ( let i = 0; i < repl.length; i++ ) {
			insF.push( fmt );
			insR.push( undefined );
		}
		return {
			text: v.text.slice( 0, pos ) + repl + v.text.slice( pos + len ),
			formats: f.slice( 0, pos ).concat( insF, f.slice( pos + len ) ),
			replacements: r.slice( 0, pos ).concat( insR, r.slice( pos + len ) ),
		};
	}

	/* ===================== Spacing safety ===================== */

	const isSpace = ( c ) => c === ' ' || c === '\u00a0';
	const SPACE_BAD = /[ \u00a0]{2}|[ \u00a0][,.;:!?\u2026]/;

	// Clean up the replacement so that it cannot add stray spaces next to existing ones.
	function tidyReplacement( text, pos, len, actual, replacement ) {
		let r = replacement.replace( /[\t\r\n]+/g, ' ' );
		if ( ! /[ \u00a0]{2}/.test( actual ) ) {
			r = r.replace( /[ \u00a0]{2,}/g, ' ' );
		}
		const before = pos > 0 ? text[ pos - 1 ] : '';
		const after = pos + len < text.length ? text[ pos + len ] : '';
		if ( r && isSpace( r[ 0 ] ) && ! isSpace( actual[ 0 ] ) && ( pos === 0 || isSpace( before ) ) ) {
			r = r.replace( /^[ \u00a0]+/, '' );
		}
		if ( r && isSpace( r[ r.length - 1 ] ) && ! isSpace( actual[ actual.length - 1 ] ) && ( pos + len >= text.length || isSpace( after ) ) ) {
			r = r.replace( /[ \u00a0]+$/, '' );
		}
		return r;
	}

	// Deleting a fragment: also remove the neighbouring space, so no double space
	// (or a space before punctuation) is left behind.
	function tidyDeletion( text, pos, len ) {
		const before = pos > 0 ? text[ pos - 1 ] : '';
		const after = pos + len < text.length ? text[ pos + len ] : '';
		if ( isSpace( before ) && isSpace( after ) ) {
			return { pos: pos, len: len + 1 };
		}
		if ( isSpace( before ) && ( after === '' || /[,.;:!?\u2026)\]"\u00bb\u201d]/.test( after ) ) ) {
			return { pos: pos - 1, len: len + 1 };
		}
		if ( before === '' && isSpace( after ) ) {
			return { pos: pos, len: len + 1 };
		}
		return { pos: pos, len: len };
	}

	// Would the change create a double space or a space before punctuation that was not there?
	function breaksSpacing( text, pos, len, repl ) {
		const out = text.slice( 0, pos ) + repl + text.slice( pos + len );
		const from = Math.max( 0, pos - 1 );
		const created = out.slice( from, pos + repl.length + 1 );
		const existed = text.slice( from, pos + len + 1 );
		return SPACE_BAD.test( created ) && ! SPACE_BAD.test( existed );
	}

	function analyze( json, c ) {
		const byRef = {};
		c.targets.forEach( ( t ) => {
			byRef[ t.ref ] = t;
		} );
		const fixes = Array.isArray( json.fixes ) ? json.fixes : [];

		const items = fixes.map( ( f, i ) => {
			const it = { id: i, fix: f || {}, status: 'rejected', reason: '', checked: false };
			it.kind = refKind( f && f.ref );
			const fail = ( why ) => {
				it.reason = why;
				return it;
			};
			// Fixes that change nothing are not shown at all.
			const hide = () => {
				it.noop = true;
				return it;
			};

			if ( ! f || typeof f.ref !== 'string' || typeof f.original !== 'string' || typeof f.replacement !== 'string' ) {
				return fail( __( 'missing required fields', 'prozen-ai-proofreader' ) );
			}
			if ( ! f.original ) {
				return fail( __( 'original is empty', 'prozen-ai-proofreader' ) );
			}
			if ( f.original === f.replacement ) {
				return hide();
			}
			if ( f.original.length > MAX_FIX_LEN || f.replacement.length > MAX_FIX_LEN ) {
				return fail( __( 'too long (rewriting detected)', 'prozen-ai-proofreader' ) );
			}
			if ( f.type && ALLOWED_TYPES.indexOf( f.type ) === -1 ) {
				/* translators: %s: fix type name */
				return fail( sprintf( __( 'unsupported fix type: %s', 'prozen-ai-proofreader' ), f.type ) );
			}

			const t = byRef[ f.ref ];
			if ( ! t ) {
				it.kind = refKind( f.ref );
				if ( 'title' === it.kind ) {
					return fail( __( 'Title not found or modified.', 'prozen-ai-proofreader' ) );
				}
				if ( 'excerpt' === it.kind ) {
					return fail( __( 'Excerpt not found or modified.', 'prozen-ai-proofreader' ) );
				}
				/* translators: %s: block reference label */
				return fail( sprintf( __( 'block %s not found or modified', 'prozen-ai-proofreader' ), f.ref ) );
			}
			it.ref = f.ref;
			it.kind = t.kind || 'block';
			it.clientId = t.clientId;
			it.attrKey = t.key;
			it.mode = t.mode;

			let loc = locate( t, f );
			if ( loc.err && ( hasEnt( f.original ) || hasEnt( f.context ) ) ) {
				const f2 = Object.assign( {}, f, { original: dec( f.original ), context: dec( f.context ), replacement: dec( f.replacement ) } );
				const l2 = locate( t, f2 );
				if ( ! l2.err ) {
					f = f2;
					it.fix = f2;
					loc = l2;
				}
			}
			if ( loc.err ) {
				// A fragment that is not in the text at all is an invention of the model: hide it.
				return loc.missing ? hide() : fail( loc.err );
			}

			const actual = t.text.slice( loc.pos, loc.pos + loc.len );
			const replacement = tidyReplacement( t.text, loc.pos, loc.len, actual, f.replacement );
			const tr = trimCommon( actual, replacement );
			it.pos = loc.pos + tr.p;
			it.len = loc.len - tr.p - tr.s;
			it.repl = replacement.slice( tr.p, replacement.length - tr.s );
			if ( it.len === 0 && it.repl === '' ) {
				return hide();
			}
			it.cpos = it.pos;
			it.clen = it.len;
			if ( it.repl === '' ) {
				const del = tidyDeletion( t.text, it.pos, it.len );
				it.pos = del.pos;
				it.len = del.len;
			}
			if ( breaksSpacing( t.text, it.pos, it.len, it.repl ) ) {
				return fail( __( 'spacing issue', 'prozen-ai-proofreader' ) );
			}
			it.expect = t.text.slice( it.pos, it.pos + it.len );

			// What the user sees: only the changed word(s), with the real text of the post around them
			// (not the fragment and the context as sent by the model).
			let core = expandToWords( t.text, it.cpos, it.cpos + it.clen );
			if ( core[ 0 ] > it.cpos || core[ 1 ] < it.cpos + it.clen || core[ 0 ] === core[ 1 ] ) {
				core = [ it.cpos, it.cpos + it.clen ];
				it.shownOld = t.text.slice( core[ 0 ], core[ 1 ] );
				it.shownNew = it.repl;
			} else {
				it.shownOld = t.text.slice( core[ 0 ], core[ 1 ] );
				it.shownNew = t.text.slice( core[ 0 ], it.cpos ) + it.repl + t.text.slice( it.cpos + it.clen, core[ 1 ] );
			}
			const ctxFrom = Math.max( 0, core[ 0 ] - 40 );
			const ctxTo = Math.min( t.text.length, core[ 1 ] + 40 );
			let before = t.text.slice( ctxFrom, core[ 0 ] );
			let after = t.text.slice( core[ 1 ], ctxTo );
			if ( ctxFrom > 0 && /\S/.test( t.text[ ctxFrom - 1 ] ) ) {
				before = before.replace( /^\S+\s*/, '' );
			}
			if ( ctxTo < t.text.length && /\S/.test( t.text[ ctxTo ] ) ) {
				after = after.replace( /\s*\S+$/, '' );
			}
			it.ctxBefore = ( ctxFrom > 0 ? '\u2026' : '' ) + before.replace( /\s+/g, ' ' );
			it.ctxAfter = after.replace( /\s+/g, ' ' ) + ( ctxTo < t.text.length ? '\u2026' : '' );

			if ( touchesProtected( t.text, it.pos, it.len ) ) {
				return hide();
			}
			it.blockName = t.name;
			it.status = 'ok';
			it.reason = loc.warn;
			it.checked = true;

			// Risky fixes stay in the list but are NOT ticked by default.
			// A deletion inside a larger word (e.g. helllo -> hello trims to one letter)
			// is a typo correction, not a text deletion.
			const isPartialWordDel = it.repl === '' && it.clen > 0 && ( core[ 0 ] < it.cpos || core[ 1 ] > it.cpos + it.clen );
			let risk = '';
			if ( it.len > 0 && it.repl === '' && ! isPartialWordDel ) {
				risk = __( 'deletes text (review before applying)', 'prozen-ai-proofreader' );
			} else if ( it.clen > 0 && ( ! f.type || f.type === 'spelling' || f.type === 'grammar' ) && similarity( it.shownOld, it.shownNew ) < 0.6 ) {
				risk = __( 'significant change (review carefully)', 'prozen-ai-proofreader' );
			}
			if ( risk ) {
				it.reason = it.reason ? it.reason + '; ' + risk : risk;
				it.checked = false;
			}

			if ( t.mode === 'rich' ) {
				const info = rangeInfo( richText.create( { html: t.raw } ), it.pos, it.len );
				if ( info.manual ) {
					it.status = 'manual';
					/* translators: %s: reason why fix must be applied manually */
					it.reason = sprintf( __( '%s: apply manually', 'prozen-ai-proofreader' ), info.manual );
					it.checked = false;
				}
			}
			return it;
		} );

		// Overlaps inside one block.
		const groups = {};
		items.forEach( ( it ) => {
			if ( it.status === 'ok' ) {
				( groups[ it.ref ] = groups[ it.ref ] || [] ).push( it );
			}
		} );
		Object.keys( groups ).forEach( ( ref ) => {
			const list = groups[ ref ].sort( ( a, b ) => a.pos - b.pos );
			let end = -1;
			list.forEach( ( it ) => {
				if ( it.pos < end ) {
					it.status = 'rejected';
					it.checked = false;
					it.reason = __( 'overlaps another fix', 'prozen-ai-proofreader' );
				} else {
					end = it.pos + it.len;
				}
			} );
		} );
		const visible = items.filter( ( it ) => ! it.noop );
		visible.forEach( ( it, i ) => {
			it.id = i;
		} );
		return visible;
	}

	/* ===================== Applying fixes ===================== */

	// Current raw value of a target (block attribute or post field).
	function readTargetRaw( kind, clientId, key ) {
		if ( 'title' === kind || 'excerpt' === kind ) {
			const editor = select( 'core/editor' );
			return editor ? toStr( editor.getEditedPostAttribute( kind ) ) : null;
		}
		const block = select( 'core/block-editor' ).getBlock( clientId );
		return block ? toStr( block.attributes[ key ] ) : null;
	}

	function writeAttr( t, html ) {
		if ( 'title' === t.kind || 'excerpt' === t.kind ) {
			const entity = {};
			entity[ t.kind ] = html;
			dispatch( 'core/editor' ).editPost( entity );
			return true;
		}
		const cur = select( 'core/block-editor' ).getBlock( t.clientId );
		if ( ! cur ) {
			return false;
		}
		let v = html;
		const RTD = richText.RichTextData;
		if ( t.mode === 'rich' && typeof RTD === 'function' && cur.attributes[ t.key ] instanceof RTD && RTD.fromHTMLString ) {
			v = RTD.fromHTMLString( html );
		}
		const patch = {};
		patch[ t.key ] = v;
		dispatch( 'core/block-editor' ).updateBlockAttributes( t.clientId, patch );
		return true;
	}

	function applyItems( items ) {
		const c = collect();
		const byRef = {};
		c.targets.forEach( ( t ) => {
			byRef[ t.ref ] = t;
		} );
		const groups = {};
		items.forEach( ( it ) => {
			if ( it.checked && it.status === 'ok' ) {
				( groups[ it.ref ] = groups[ it.ref ] || [] ).push( it );
			}
		} );
		const byId = {};
		items.forEach( ( it ) => {
			byId[ it.id ] = it;
		} );

		const result = {};
		const undo = [];
		let done = 0;
		let failed = 0;
		const changedMsg = ( ref ) => {
			const kind = refKind( ref );
			if ( 'title' === kind ) {
				return __( 'title changed', 'prozen-ai-proofreader' );
			}
			if ( 'excerpt' === kind ) {
				return __( 'excerpt changed', 'prozen-ai-proofreader' );
			}
			return __( 'block changed', 'prozen-ai-proofreader' );
		};
		const mismatch = __( 'text does not match', 'prozen-ai-proofreader' );

		Object.keys( groups ).forEach( ( ref ) => {
			const t = byRef[ ref ];
			const list = groups[ ref ].sort( ( a, b ) => b.pos - a.pos ); // From the end, so offsets stay valid.
			if ( ! t ) {
				const changed = changedMsg( ref );
				list.forEach( ( it ) => {
					result[ it.id ] = changed;
					failed++;
				} );
				return;
			}

			const appliedIds = [];
			let next;
			if ( t.mode === 'plain' ) {
				let s = t.raw;
				list.forEach( ( it ) => {
					if ( s.slice( it.pos, it.pos + it.len ) !== it.expect ) {
						result[ it.id ] = mismatch;
						failed++;
						return;
					}
					s = s.slice( 0, it.pos ) + it.repl + s.slice( it.pos + it.len );
					result[ it.id ] = 'applied';
					appliedIds.push( it.id );
				} );
				next = s;
			} else {
				let v = richText.create( { html: t.raw } );
				list.forEach( ( it ) => {
					if ( v.text.slice( it.pos, it.pos + it.len ) !== it.expect ) {
						result[ it.id ] = mismatch;
						failed++;
						return;
					}
					const info = rangeInfo( v, it.pos, it.len );
					if ( info.manual ) {
						result[ it.id ] = info.manual;
						failed++;
						return;
					}
					v = spliceValue( v, it.pos, it.len, it.repl, info.fmt );
					result[ it.id ] = 'applied';
					appliedIds.push( it.id );
				} );
				next = richText.toHTMLString( { value: v } );
			}

			if ( ! appliedIds.length ) {
				return;
			}
			if ( writeAttr( t, next ) ) {
				appliedIds.forEach( () => {
					done++;
				} );
				undo.push( {
					kind: t.kind,
					clientId: t.clientId,
					key: t.key,
					mode: t.mode,
					before: t.raw,
					after: readTargetRaw( t.kind, t.clientId, t.key ),
					itemIds: appliedIds,
					reasons: appliedIds.map( ( id ) => ( byId[ id ] ? byId[ id ].reason : '' ) ),
				} );
			} else {
				const changed = changedMsg( ref );
				appliedIds.forEach( ( id ) => {
					result[ id ] = changed;
					failed++;
				} );
			}
		} );
		return { done: done, failed: failed, result: result, undo: undo };
	}

	/* ===================== API mode: splitting into parts ===================== */

	// Splits a long text into pieces of up to `limit` characters at sentence boundaries.
	// A sentence longer than the limit is split at word boundaries as a last resort.
	function splitText( text, limit ) {
		if ( text.length <= limit ) {
			return [ text ];
		}
		const sentences = text.match( /[\s\S]*?(?:[.!?\u2026]+["\u00BB\u201D')\]]*(?=\s|$)\s*|\n+|$)/g ) || [ text ];
		const pieces = [];
		let cur = '';
		sentences.forEach( ( sentence ) => {
			if ( ! sentence ) {
				return;
			}
			if ( cur && cur.length + sentence.length > limit ) {
				pieces.push( cur );
				cur = '';
			}
			if ( sentence.length > limit ) {
				let rest = sentence;
				while ( rest.length > limit ) {
					let cut = rest.lastIndexOf( ' ', limit );
					if ( cut < limit / 2 ) {
						cut = limit;
					}
					pieces.push( rest.slice( 0, cut ) );
					rest = rest.slice( cut );
				}
				cur = rest;
			} else {
				cur += sentence;
			}
		} );
		if ( cur ) {
			pieces.push( cur );
		}
		return pieces;
	}

	// Groups text into parts of about `limit` characters. Whole blocks stay together;
	// only a block longer than the limit is split, at sentence boundaries.
	function buildChunks( targets, limit ) {
		const items = [];
		targets.forEach( ( t ) => {
			splitText( t.text, limit ).forEach( ( part ) => {
				const text = part.trim();
				if ( text ) {
					items.push( { ref: t.ref, text: text } );
				}
			} );
		} );
		const chunks = [];
		let cur = [];
		let len = 0;
		items.forEach( ( it ) => {
			const size = it.text.length + it.ref.length + 8;
			if ( cur.length && len + size > limit ) {
				chunks.push( cur );
				cur = [];
				len = 0;
			}
			cur.push( it );
			len += size;
		} );
		if ( cur.length ) {
			chunks.push( cur );
		}
		return chunks;
	}

	// Consecutive pieces of the same block share one label.
	function chunkText( chunk ) {
		const out = [];
		let prev = null;
		chunk.forEach( ( it ) => {
			if ( prev === it.ref ) {
				out[ out.length - 1 ] += ' ' + it.text;
			} else {
				out.push( '[[' + it.ref + ']]\n' + it.text );
			}
			prev = it.ref;
		} );
		return out.join( '\n\n' );
	}

	/* ===================== Jumping to a fix in the editor ===================== */

	// Expand a range to whole words. An insertion (empty range) selects the word before it.
	function expandToWords( text, start, end ) {
		let s = start;
		let e = end;
		while ( s > 0 && WORD_CH.test( text[ s - 1 ] ) ) {
			s--;
		}
		while ( e < text.length && WORD_CH.test( text[ e ] ) ) {
			e++;
		}
		if ( s === e ) {
			let p = start;
			while ( p > 0 && /\s/.test( text[ p - 1 ] ) ) {
				p--;
			}
			let q = p;
			while ( q > 0 && WORD_CH.test( text[ q - 1 ] ) ) {
				q--;
			}
			if ( q < p ) {
				s = q;
				e = p;
			}
		}
		return [ s, e ];
	}

	// The editor canvas document (an iframe in current WordPress versions).
	function canvasDocument() {
		const frame = document.querySelector( 'iframe[name="editor-canvas"]' );
		return frame && frame.contentDocument ? frame.contentDocument : document;
	}

	// Scroll the editor canvas to a block.
	function scrollToBlock( clientId ) {
		const node = canvasDocument().getElementById( 'block-' + clientId );
		if ( node && node.scrollIntoView ) {
			node.scrollIntoView( { block: 'center', behavior: 'smooth' } );
		}
	}

	// Put the keyboard focus into the text field of a block, so the editor applies the selection.
	function focusEditable( clientId ) {
		const node = canvasDocument().getElementById( 'block-' + clientId );
		if ( ! node ) {
			return;
		}
		const target = node.isContentEditable ? node : ( node.querySelector( '[contenteditable="true"]' ) || node );
		if ( target.focus ) {
			target.focus( { preventScroll: true } );
		}
	}

	// The post title field (a rich-text h1 in current WordPress versions, a textarea in older ones).
	function findTitleField() {
		return canvasDocument().querySelector( '.wp-block-post-title, .editor-post-title__input, .editor-post-title textarea' );
	}

	// The excerpt field in the document sidebar. Prefer a visible copy: a popover may keep a hidden one in the DOM.
	function findExcerptField() {
		const list = document.querySelectorAll( '.editor-post-excerpt__textarea, #editor-post-excerpt__textarea, .editor-post-excerpt textarea, .edit-post-post-excerpt textarea' );
		for ( let i = 0; i < list.length; i++ ) {
			if ( fieldVisible( list[ i ] ) ) {
				return list[ i ];
			}
		}
		return list.length ? list[ 0 ] : null;
	}

	// Show the Excerpt panel in the document sidebar before looking for its field.
	function openExcerptPanel() {
		try {
			const sidebar = dispatch( 'core/edit-post' );
			if ( sidebar && sidebar.openGeneralSidebar ) {
				sidebar.openGeneralSidebar( 'edit-post/document' );
			}
		} catch ( e ) {
			// The sidebar API is not available; continue with the panel and field lookup.
		}

		// WordPress 6.7+ keeps panel state in the editor store, older versions in edit-post.
		const toggle = ( storeName ) => {
			try {
				const state = select( storeName );
				const actions = dispatch( storeName );
				if ( ! state || ! actions || ! state.isEditorPanelOpened || ! actions.toggleEditorPanelOpened ) {
					return false;
				}
				if ( ! state.isEditorPanelOpened( 'post-excerpt' ) ) {
					actions.toggleEditorPanelOpened( 'post-excerpt' );
				}
				return true;
			} catch ( e ) {
				return false;
			}
		};
		if ( ! toggle( 'core/editor' ) ) {
			toggle( 'core/edit-post' );
		}
	}

	// Is the field rendered and visible (a collapsed panel may keep it in the DOM)?
	function fieldVisible( el ) {
		return !! el && ( el.offsetParent !== null || el.getClientRects().length > 0 );
	}

	// Select a character range in a textarea or in a contenteditable element.
	function selectRangeInElement( el, start, end ) {
		if ( ( el.tagName === 'TEXTAREA' || el.tagName === 'INPUT' ) && typeof el.setSelectionRange === 'function' ) {
			el.setSelectionRange( start, end );
			return true;
		}
		const doc = el.ownerDocument || document;
		const walker = doc.createTreeWalker( el, 4 ); // NodeFilter.SHOW_TEXT
		let pos = 0;
		let startNode = null;
		let endNode = null;
		let startOffset = 0;
		let endOffset = 0;
		let node;
		while ( ( node = walker.nextNode() ) ) {
			const len = node.nodeValue.length;
			if ( ! startNode && start <= pos + len ) {
				startNode = node;
				startOffset = Math.max( 0, start - pos );
			}
			if ( ! endNode && end <= pos + len ) {
				endNode = node;
				endOffset = Math.max( 0, end - pos );
				break;
			}
			pos += len;
		}
		if ( ! startNode ) {
			return false;
		}
		if ( ! endNode ) {
			endNode = startNode;
			endOffset = startNode.nodeValue.length;
		}
		const range = doc.createRange();
		range.setStart( startNode, Math.min( startOffset, startNode.nodeValue.length ) );
		range.setEnd( endNode, Math.min( endOffset, endNode.nodeValue.length ) );
		const sel = doc.getSelection ? doc.getSelection() : window.getSelection();
		if ( ! sel ) {
			return false;
		}
		sel.removeAllRanges();
		sel.addRange( range );
		return true;
	}

	/* ===================== Icon ===================== */

	// Sidebar icon (source file: assets/ai-proofreader.svg). It is drawn with currentColor,
	// so it follows the button colour (pressed state, admin colour schemes). Falls back to a dashicon.
	const prozenAipIcon = ( wp.primitives && wp.primitives.SVG )
		? el( wp.primitives.SVG, { xmlns: 'http://www.w3.org/2000/svg', viewBox: '0 0 20 20', fill: 'currentColor' },
			el( wp.primitives.Path, { d: 'm4 13 5 5 9-8-1-1-8 6-4-3z' } ),
			el( wp.primitives.G, { transform: 'scale(1.09 .921)', stroke: 'currentColor', strokeLinecap: 'round', strokeLinejoin: 'bevel', strokeWidth: '.3' },
				el( wp.primitives.Path, { d: 'm8.61 10.5-0.98-2.52h-3.23l-0.969 2.52h-1.04l3.18-8.17h0.923l3.17 8.17zm-2.2-5.89q-0.0342-0.0912-0.114-0.331t-0.16-0.49q-0.0684-0.262-0.114-0.399-0.0798 0.353-0.182 0.695-0.103 0.331-0.171 0.524l-0.923 2.46h2.58z' } ),
				el( wp.primitives.Path, { d: 'm13.1 10.5h-2.94v-0.593l0.957-0.217v-6.51l-0.957-0.228v-0.593h2.94v0.593l-0.957 0.228v6.51l0.957 0.217z' } )
			)
		)
		: 'editor-spellcheck';

	/* ===================== Interface ===================== */

	const S = {
		small: { fontSize: 12, color: '#757575', margin: '4px 0' },
		row: { borderBottom: '1px solid #ddd', padding: '8px 0' },
		del: { color: '#b32d2e', textDecoration: 'line-through' },
		ins: { color: '#007017', fontWeight: 600 },
		tag: { display: 'inline-block', marginRight: 6, padding: '0 4px', borderRadius: 2, background: '#f0f0f0', color: '#50575e', fontSize: 11, fontWeight: 500, verticalAlign: '1px' },
		btnRow: { margin: '8px 0' },
		btnPair: { display: 'flex', gap: 8, margin: '8px 0' },
		btn: { flex: 1, justifyContent: 'center', textAlign: 'center', height: 'auto', minHeight: 36, whiteSpace: 'normal', lineHeight: 1.3 },
	};

	function App() {
		const [ report, setReport ] = useState( null );
		const [ responseText, setResponseText ] = useState( '' );
		const [ showManual, setShowManual ] = useState( false );
		const [ inputError, setInputError ] = useState( '' );
		const [ items, setItems ] = useState( null );
		const [ msg, setMsg ] = useState( '' );
		const [ fixesOpen, setFixesOpen ] = useState( false );
		const [ busy, setBusy ] = useState( null );
		const abortRef = useRef( null );
		const jumpToken = useRef( 0 );
		const [ activeId, setActiveId ] = useState( null );
		const [ jumpMsg, setJumpMsg ] = useState( '' );
		const [ undoState, setUndoState ] = useState( null );

		function presentReport( c ) {
			setReport( {
				n: c.targets.filter( ( t ) => 'block' === t.kind ).length,
				chars: c.chars,
				skipped: c.skipped,
				docId: c.docId,
				fields: c.fields,
			} );
		}

		async function onExport() {
			const c = collect();
			const ok = await copyText( buildExport( c ) );
			presentReport( c );
			setShowManual( true );
			setInputError( '' );
			notice(
				ok ? 'success' : 'error',
				ok ? __( 'Copied to clipboard. Paste into your AI chat.', 'prozen-ai-proofreader' ) : __( 'Could not copy to the clipboard.', 'prozen-ai-proofreader' )
			);
		}

		// Shows the list of fixes (shared by manual and API modes).
		function present( json, c, notes ) {
			setUndoState( null );
			const list = analyze( json, c );
			const msgs = notes ? notes.slice() : [];
			const broken = json.broken || [];
			if ( broken.length ) {
				const readCount = list.length;
				broken.forEach( ( raw ) => {
					list.push( { id: list.length, fix: {}, raw: raw, status: 'rejected', reason: __( 'invalid format (skipped)', 'prozen-ai-proofreader' ), checked: false } );
				} );
				/* translators: 1: number of valid fixes, 2: number of invalid skipped items */
				msgs.push( sprintf( __( 'Parsed %1$d fixes (%2$d invalid items skipped).', 'prozen-ai-proofreader' ), readCount, broken.length ) );
			}
			if ( json.doc_id && json.doc_id !== c.docId ) {
				msgs.push( __( 'Post modified after export. Fixes for changed blocks will be skipped.', 'prozen-ai-proofreader' ) );
			} else if ( ! list.length && ! msgs.length ) {
				msgs.push( __( 'No errors found.', 'prozen-ai-proofreader' ) );
			}
			setMsg( msgs.join( ' ' ) );
			setJumpMsg( '' );
			setActiveId( null );
			setItems( list );
			setFixesOpen( true );
		}

		async function onApi() {
			setUndoState( null );
			const c = collect();
			presentReport( c );
			setShowManual( false );
			setInputError( '' );
			setMsg( '' );
			setItems( null );
			const chunks = buildChunks( c.targets, chunkChars );
			if ( ! chunks.length ) {
				setMsg( __( 'There is no text to check.', 'prozen-ai-proofreader' ) );
				return;
			}
			const controller = new AbortController();
			abortRef.current = controller;
			const fixes = [];
			const broken = [];
			const notes = [];
			for ( let i = 0; i < chunks.length; i++ ) {
				if ( controller.signal.aborted ) {
					break;
				}
				setBusy( { done: i, total: chunks.length } );
				try {
					const res = await apiFetch( { path: '/prozen-aip/v1/proofread', method: 'POST', data: { text: chunkText( chunks[ i ] ) }, signal: controller.signal } );
					if ( res.debug ) {
						// eslint-disable-next-line no-console
						console.log( 'Prozen AIP: part ' + ( i + 1 ) + ' of ' + chunks.length, res.debug, res.content );
					}
					let parsed;
					try {
						parsed = parseResponse( res.content );
					} catch ( parseError ) {
						// eslint-disable-next-line no-console
						console.error( 'Prozen AIP: could not read the answer for part ' + ( i + 1 ) + '. Raw answer:', res.content );
						throw parseError;
					}
					( parsed.fixes || [] ).forEach( ( f ) => fixes.push( f ) );
					( parsed.broken || [] ).forEach( ( b ) => broken.push( b ) );
				} catch ( e ) {
					if ( controller.signal.aborted ) {
						break;
					}
					/* translators: 1: chunk number, 2: error message */
					notes.push( sprintf( __( 'Part %1$d failed: %2$s', 'prozen-ai-proofreader' ), i + 1, e && e.message ? e.message : String( e ) ) );
					if ( i + 1 < chunks.length ) {
						notes.push( __( 'Check stopped.', 'prozen-ai-proofreader' ) );
					}
					break;
				}
			}
			if ( controller.signal.aborted ) {
				notes.push( __( 'Cancelled.', 'prozen-ai-proofreader' ) );
			}
			abortRef.current = null;
			setBusy( null );
			present( { doc_id: c.docId, fixes: fixes, broken: broken }, c, notes );
		}

		function onCancel() {
			if ( abortRef.current ) {
				abortRef.current.abort();
			}
		}

		function onCheck() {
			setUndoState( null );
			setInputError( '' );
			setMsg( '' );
			try {
				present( parseResponse( responseText ), collect(), [] );
			} catch ( e ) {
				setItems( null );
				/* translators: %s: technical error message */
				setInputError( sprintf( __( 'Could not read the response: %s', 'prozen-ai-proofreader' ), e.message ) );
			}
		}

		// Current raw value of the target (block attribute or post field).
		function readTarget( it ) {
			return readTargetRaw( it.kind, it.clientId, it.attrKey );
		}

		// Focus the title field and select the word. For the excerpt, just open the
		// Excerpt panel: the sidebar shows only a few lines, so highlighting is useless.
		function jumpToField( it, raw ) {
			const token = ++jumpToken.current;

			if ( it.kind === 'excerpt' ) {
				openExcerptPanel();
				let attempt = 0;
				const reveal = () => {
					if ( token !== jumpToken.current ) {
						return;
					}
					const target = findExcerptField();
					if ( ! fieldVisible( target ) ) {
						attempt++;
						if ( attempt < 6 ) {
							window.setTimeout( reveal, 100 );
						} else {
							setJumpMsg( __( 'Could not find the excerpt field.', 'prozen-ai-proofreader' ) );
						}
						return;
					}
					if ( target.scrollIntoView ) {
						target.scrollIntoView( { block: 'center', behavior: 'smooth' } );
					}
				};
				window.setTimeout( reveal, 80 );
				return;
			}

			const text = richText.create( { html: raw } ).text;
			const cs = typeof it.cpos === 'number' ? it.cpos : it.pos;
			const cl = typeof it.clen === 'number' ? it.clen : it.len;
			const range = typeof cs === 'number' ? expandToWords( text, cs, cs + cl ) : null;

			let attempt = 0;
			const tryFocus = () => {
				if ( token !== jumpToken.current ) {
					return;
				}
				const target = findTitleField();
				if ( ! fieldVisible( target ) ) {
					attempt++;
					if ( attempt < 6 ) {
						window.setTimeout( tryFocus, 100 );
					} else {
						setJumpMsg( __( 'Could not find the title field.', 'prozen-ai-proofreader' ) );
					}
					return;
				}
				target.focus( { preventScroll: true } );
				if ( range ) {
					selectRangeInElement( target, range[ 0 ], range[ 1 ] );
				}
				if ( target.scrollIntoView ) {
					target.scrollIntoView( { block: 'center', behavior: 'smooth' } );
				}
			};
			window.setTimeout( tryFocus, 80 );
		}

		// Click on a fix: jump to the target. Blocks and the title select the word;
		// the excerpt only opens its panel.
		function jumpTo( it ) {
			const kind = it.kind || 'block';
			const raw = readTarget( it );
			if ( raw === null ) {
				setJumpMsg(
					'title' === kind
						? __( 'Title no longer exists.', 'prozen-ai-proofreader' )
						: ( 'excerpt' === kind ? __( 'Excerpt no longer exists.', 'prozen-ai-proofreader' ) : __( 'Block no longer exists.', 'prozen-ai-proofreader' ) )
				);
				return;
			}
			if ( hash( raw ) !== String( it.ref ).split( '-' )[ 1 ] ) {
				setJumpMsg(
					'title' === kind
						? __( 'Title modified. Please re-run the check.', 'prozen-ai-proofreader' )
						: ( 'excerpt' === kind ? __( 'Excerpt modified. Please re-run the check.', 'prozen-ai-proofreader' ) : __( 'Block modified. Please re-run the check.', 'prozen-ai-proofreader' ) )
				);
				return;
			}
			setJumpMsg( '' );
			setActiveId( it.id );

			if ( 'title' === kind || 'excerpt' === kind ) {
				jumpToField( it, raw );
				return;
			}

			const actions = dispatch( 'core/block-editor' );
			let range = null;
			if ( it.mode === 'rich' ) {
				const fullText = richText.create( { html: raw } ).text;
				if ( typeof it.pos === 'number' ) {
					const cs = typeof it.cpos === 'number' ? it.cpos : it.pos;
					const cl = typeof it.clen === 'number' ? it.clen : it.len;
					range = expandToWords( fullText, cs, cs + cl );
				} else if ( it.fix && it.fix.original ) {
					const normFull = norm( fullText );
					const targetStr = norm( it.fix.original ).trim();
					const foundPos = targetStr ? normFull.indexOf( targetStr ) : -1;
					if ( foundPos !== -1 ) {
						range = expandToWords( fullText, foundPos, foundPos + targetStr.length );
					}
				}
			}
			// The editor applies a new selection only when a block gets focus, so the block is
			// deselected and selected again each time. The token drops stale steps after quick clicks.
			const token = ++jumpToken.current;
			actions.clearSelectedBlock();
			window.setTimeout( () => {
				if ( token !== jumpToken.current ) {
					return;
				}
				actions.selectBlock( it.clientId );
				window.setTimeout( () => {
					if ( token !== jumpToken.current ) {
						return;
					}
					focusEditable( it.clientId );
					if ( range ) {
						actions.selectionChange( it.clientId, it.attrKey, range[ 0 ], range[ 1 ] );
					}
					scrollToBlock( it.clientId );
				}, 80 );
			}, 40 );
		}

		function toggle( id ) {
			setItems( items.map( ( it ) => ( it.id === id ? Object.assign( {}, it, { checked: ! it.checked } ) : it ) ) );
		}

		function onApply() {
			const r = applyItems( items );
			setItems( items.map( ( it ) => {
				const res = r.result[ it.id ];
				if ( ! res ) {
					return it;
				}
				if ( res === 'applied' ) {
					return Object.assign( {}, it, { status: 'applied', checked: false, reason: '' } );
				}
				return Object.assign( {}, it, { status: 'rejected', checked: false, reason: res } );
			} ) );
			if ( r.done > 0 ) {
				setUndoState( r.undo );
			}
			let applyMsg;
			if ( r.done ) {
				applyMsg = r.failed
					/* translators: 1: number of applied fixes, 2: number of failed fixes */
					? sprintf( __( 'Applied %1$d fixes (%2$d failed). Use Undo to revert.', 'prozen-ai-proofreader' ), r.done, r.failed )
					/* translators: %d: number of applied fixes */
					: sprintf( __( 'Applied %d fixes. Use Undo to revert.', 'prozen-ai-proofreader' ), r.done );
			} else if ( r.failed ) {
				/* translators: %d: number of failed fixes */
				applyMsg = sprintf( __( 'No fixes applied (%d failed).', 'prozen-ai-proofreader' ), r.failed );
			} else {
				applyMsg = __( 'No fixes applied.', 'prozen-ai-proofreader' );
			}
			notice( r.failed ? 'warning' : 'success', applyMsg );
		}

		// Restore the exact values from before the last applied batch.
		function onUndo() {
			if ( ! undoState || ! undoState.length ) {
				return;
			}
			for ( let i = 0; i < undoState.length; i++ ) {
				const e = undoState[ i ];
				const current = readTargetRaw( e.kind, e.clientId, e.key );
				if ( current === null || current !== e.after ) {
					setUndoState( null );
					notice( 'warning', __( 'Could not undo: the text changed after applying.', 'prozen-ai-proofreader' ) );
					return;
				}
			}
			const ids = {};
			const reasons = {};
			undoState.forEach( ( e ) => {
				e.itemIds.forEach( ( id, i ) => {
					ids[ id ] = true;
					reasons[ id ] = e.reasons && typeof e.reasons[ i ] === 'string' ? e.reasons[ i ] : '';
				} );
				writeAttr( { kind: e.kind, clientId: e.clientId, key: e.key, mode: e.mode }, e.before );
			} );
			setItems( items.map( ( it ) => ( ids[ it.id ] ? Object.assign( {}, it, { status: 'ok', checked: true, reason: reasons[ it.id ] || '' } ) : it ) ) );
			setUndoState( null );
			setJumpMsg( '' );
			notice( 'success', __( 'Last changes undone.', 'prozen-ai-proofreader' ) );
		}

		const selected = items ? items.filter( ( it ) => it.checked && it.status === 'ok' ).length : 0;

		function renderItem( it ) {
			const f = it.fix;
			if ( it.raw ) {
				return el( 'div', { key: it.id, style: S.row },
					el( 'div', { style: S.small }, it.raw.length > 160 ? it.raw.slice( 0, 160 ) + '\u2026' : it.raw ),
					el( 'div', { style: Object.assign( {}, S.small, { color: '#b32d2e' } ) }, it.reason )
				);
			}
			const hasReal = typeof it.shownOld === 'string';
			const shownOld = hasReal ? it.shownOld : ( f.original || '?' );
			const shownNew = hasReal ? it.shownNew : f.replacement;
			const source = it.kind === 'title'
				? __( 'Title', 'prozen-ai-proofreader' )
				: ( it.kind === 'excerpt' ? __( 'Excerpt', 'prozen-ai-proofreader' ) : '' );
			const head = el( 'div', null,
				source ? el( 'span', { style: S.tag }, source ) : null,
				el( 'span', { style: S.del }, shownOld ),
				' \u2192 ',
				shownNew ? el( 'span', { style: S.ins }, shownNew ) : el( 'em', { style: S.ins }, __( '(delete)', 'prozen-ai-proofreader' ) )
			);
			const ctx = hasReal
				? el( 'div', { style: S.small }, it.ctxBefore, el( 'strong', { style: { color: '#1e1e1e' } }, it.shownOld ), it.ctxAfter )
				: ( f.context ? el( 'div', { style: S.small }, '\u2026' + f.context + '\u2026' ) : null );
			let state = null;
			if ( it.status === 'applied' ) {
				state = el( 'div', { style: Object.assign( {}, S.small, { color: '#007017' } ) }, __( 'Applied', 'prozen-ai-proofreader' ) );
			} else if ( it.reason ) {
				state = el( 'div', { style: Object.assign( {}, S.small, { color: it.status === 'ok' ? '#996800' : '#b32d2e' } ) }, it.reason );
			}

			const canJump = !! it.ref && it.status !== 'applied';
			const active = canJump && activeId === it.id;
			const left = it.status === 'ok'
				? el( 'input', { type: 'checkbox', checked: it.checked, onChange: () => toggle( it.id ), 'aria-label': __( 'Apply this fix', 'prozen-ai-proofreader' ), style: { margin: '2px 8px 0 0', flexShrink: 0 } } )
				: el( 'span', { style: { display: 'inline-block', width: 24, flexShrink: 0 } } );
			const bodyProps = canJump
				? {
					role: 'button',
					tabIndex: 0,
					title: __( 'Show in the editor', 'prozen-ai-proofreader' ),
					onClick: () => jumpTo( it ),
					onKeyDown: ( e ) => {
						if ( e.key === 'Enter' || e.key === ' ' ) {
							e.preventDefault();
							jumpTo( it );
						}
					},
					style: { flex: 1, minWidth: 0, cursor: 'pointer' },
				}
				: { style: { flex: 1, minWidth: 0 } };
			return el( 'div', {
				key: it.id,
				style: Object.assign( {}, S.row, { display: 'flex', alignItems: 'flex-start', paddingLeft: 6, borderLeft: active ? '3px solid #2271b1' : '3px solid transparent', background: active ? '#f0f6fc' : 'transparent' } ),
			}, left, el( 'div', bodyProps, head, ctx, state ) );
		}

		const skippedNames = report ? Object.keys( report.skipped ) : [];

		return el( PluginSidebar, { name: 'prozen-aip-sidebar', title: 'Prozen AI Proofreader', icon: prozenAipIcon },
			el( PanelBody, { title: __( '1. Check text', 'prozen-ai-proofreader' ), initialOpen: true },
				el( 'div', { style: S.btnPair },
					apiReady && el( Button, { variant: 'primary', style: S.btn, onClick: onApi, disabled: !! busy }, __( 'Check via API', 'prozen-ai-proofreader' ) ),
					el( Button, { variant: 'primary', style: S.btn, onClick: onExport, disabled: !! busy }, __( 'Copy for AI chat', 'prozen-ai-proofreader' ) )
				),
				busy && el( 'div', { style: S.btnRow },
					/* translators: 1: current part number, 2: total parts count */
					el( 'div', { style: S.small }, sprintf( __( 'Checking part %1$d of %2$d\u2026', 'prozen-ai-proofreader' ), busy.done + 1, busy.total ) ),
					el( Button, { variant: 'secondary', onClick: onCancel }, __( 'Cancel', 'prozen-ai-proofreader' ) )
				),
				showManual && ! busy && el( 'div', { style: { marginTop: 10, paddingTop: 10, borderTop: '1px solid #eee' } },
					el( TextareaControl, { label: __( 'Paste AI response', 'prozen-ai-proofreader' ), value: responseText, onChange: setResponseText, rows: 5, __nextHasNoMarginBottom: true } ),
					el( 'div', { style: S.btnRow },
						el( Button, { variant: 'secondary', onClick: onCheck, disabled: ! responseText.trim() }, __( 'Review fixes', 'prozen-ai-proofreader' ) )
					),
					inputError && el( 'div', { style: Object.assign( {}, S.small, { color: '#b32d2e', marginTop: 4 } ) }, inputError )
				),
				report && el( 'div', { style: { marginTop: 8 } },
					/* translators: 1: number of text blocks, 2: total characters count */
					el( 'div', { style: S.small }, sprintf( __( 'Text blocks: %1$d (%2$d characters)', 'prozen-ai-proofreader' ), report.n, report.chars ) ),
					( report.fields && ( report.fields.title || report.fields.excerpt ) ) ? el( 'div', { style: S.small },
						/* translators: %s: comma-separated list of checked fields (title, excerpt) */
						sprintf( __( 'Also checked: %s.', 'prozen-ai-proofreader' ), [
							report.fields.title ? __( 'title', 'prozen-ai-proofreader' ) : '',
							report.fields.excerpt ? __( 'excerpt', 'prozen-ai-proofreader' ) : '',
						].filter( Boolean ).join( ', ' ) )
					) : null,
					skippedNames.length ? el( 'div', { style: S.small },
						el( 'strong', null, __( 'Not checked: ', 'prozen-ai-proofreader' ) ),
						/* translators: 1: block name, 2: count of blocks, 3: reason why skipped */
						skippedNames.map( ( n ) => sprintf( __( '%1$s \u00D7%2$d (%3$s)', 'prozen-ai-proofreader' ), n, report.skipped[ n ].n, report.skipped[ n ].why ) ).join( '; ' )
					) : el( 'div', { style: S.small }, __( 'All text blocks included.', 'prozen-ai-proofreader' ) )
				)
			),
			el( PanelBody, { title: __( '2. Suggestions', 'prozen-ai-proofreader' ), opened: fixesOpen, onToggle: () => setFixesOpen( ! fixesOpen ) },
				msg && el( 'div', { style: Object.assign( {}, S.small, { color: '#996800', marginBottom: 8 } ) }, msg ),
				jumpMsg && el( 'div', { style: Object.assign( {}, S.small, { color: '#b32d2e', marginBottom: 8 } ) }, jumpMsg ),
				! items && ! msg && el( 'div', { style: S.small }, __( 'Run a check to see suggestions.', 'prozen-ai-proofreader' ) ),
				items && items.map( renderItem ),
				items && items.length > 0 && el( 'div', { style: S.btnPair },
					/* translators: %d: number of selected fixes */
					el( Button, { variant: 'primary', onClick: onApply, disabled: ! selected || !! busy }, sprintf( __( 'Apply selected (%d)', 'prozen-ai-proofreader' ), selected ) ),
					undoState && undoState.length ? el( Button, { variant: 'secondary', onClick: onUndo, disabled: !! busy, title: __( 'Undo the last applied fixes', 'prozen-ai-proofreader' ) }, __( 'Undo', 'prozen-ai-proofreader' ) ) : null
				)
			),
			( config.version || settingsUrl ) && el( 'div', { style: Object.assign( {}, S.small, { padding: '8px 16px' } ) },
				/* translators: 1: plugin version, 2: build date/time */
				config.version ? sprintf( __( 'Version %1$s (build %2$s)', 'prozen-ai-proofreader' ), config.version, config.build || '-' ) : '',
				settingsUrl ? el( 'span', null, config.version ? ' \u00B7 ' : '', el( 'a', { href: settingsUrl }, __( 'Open settings', 'prozen-ai-proofreader' ) ) ) : null
			)
		);
	}

	registerPlugin( 'prozen-aip', { render: App } );
}( window.wp ) );
