/**
 * SD-ON Chat core: config, i18n, REST client, DOM helpers, safe formatting.
 *
 * @package SDONChat
 */
( function () {
	'use strict';

	var cfg = window.WPSiteChatConfig || {};
	var S = cfg.i18n || {};

	function t( key ) {
		var s = Object.prototype.hasOwnProperty.call( S, key ) ? S[ key ] : key;
		var args = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		if ( typeof s !== 'string' ) {
			return s;
		}
		return s.replace( /%(\d+\$)?[sd]/g, function ( m, pos ) {
			var v = pos ? args[ parseInt( pos, 10 ) - 1 ] : args[ i++ ];
			return v === undefined ? '' : String( v );
		} );
	}

	function api( method, path, data, opts ) {
		opts = opts || {};
		var url = cfg.rest + path.replace( /^\//, '' );
		var init = {
			method: method,
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': cfg.nonce, Accept: 'application/json' }
		};
		if ( data instanceof FormData ) {
			init.body = data;
		} else if ( data && method === 'GET' ) {
			var q = new URLSearchParams();
			Object.keys( data ).forEach( function ( k ) {
				if ( data[ k ] !== undefined && data[ k ] !== null && data[ k ] !== '' ) {
					q.append( k, data[ k ] );
				}
			} );
			url += ( url.indexOf( '?' ) > -1 ? '&' : '?' ) + q.toString();
		} else if ( data ) {
			init.headers[ 'Content-Type' ] = 'application/json';
			init.body = JSON.stringify( data );
		}
		if ( opts.signal ) {
			init.signal = opts.signal;
		}
		return fetch( url, init ).then( function ( res ) {
			var nonce = res.headers.get( 'X-WP-Nonce' );
			if ( nonce ) {
				cfg.nonce = nonce;
			}
			return res.text().then( function ( text ) {
				var json = null;
				try {
					json = text ? JSON.parse( text ) : null;
				} catch ( e ) {
					json = null;
				}
				if ( ! res.ok ) {
					var err = new Error( json && json.message ? json.message : t( 'error' ) );
					err.status = res.status;
					err.code = json && json.code;
					err.data = json && json.data;
					throw err;
				}
				return json;
			} );
		} );
	}

	function upload( file, conversationId, onProgress, path ) {
		return new Promise( function ( resolve, reject ) {
			var xhr = new XMLHttpRequest();
			var fd = new FormData();
			fd.append( 'file', file );
			if ( conversationId ) {
				fd.append( 'conversation_id', conversationId );
			}
			xhr.open( 'POST', cfg.rest + ( path || 'files' ) );
			xhr.setRequestHeader( 'X-WP-Nonce', cfg.nonce );
			xhr.withCredentials = true;
			if ( onProgress && xhr.upload ) {
				xhr.upload.onprogress = function ( e ) {
					if ( e.lengthComputable ) {
						onProgress( e.loaded / e.total );
					}
				};
			}
			xhr.onload = function () {
				var json = null;
				try {
					json = JSON.parse( xhr.responseText );
				} catch ( e ) {
					json = null;
				}
				if ( xhr.status >= 200 && xhr.status < 300 && json ) {
					resolve( json );
				} else {
					var err = new Error( json && json.message ? json.message : t( 'error' ) );
					err.status = xhr.status;
					reject( err );
				}
			};
			xhr.onerror = function () {
				reject( new Error( t( 'offline_error' ) ) );
			};
			xhr.send( fd );
		} );
	}

	/**
	 * Element factory: el('div', {class: 'x', onclick: fn}, [children]).
	 */
	function el( tag, attrs, children ) {
		var node = document.createElement( tag );
		attrs = attrs || {};
		Object.keys( attrs ).forEach( function ( k ) {
			var v = attrs[ k ];
			if ( v === null || v === undefined || v === false ) {
				return;
			}
			if ( k === 'class' ) {
				node.className = v;
			} else if ( k === 'text' ) {
				node.textContent = v;
			} else if ( k === 'html' ) {
				node.innerHTML = v;
			} else if ( k.indexOf( 'on' ) === 0 && typeof v === 'function' ) {
				node.addEventListener( k.slice( 2 ), v );
			} else if ( k === 'style' && typeof v === 'object' ) {
				Object.keys( v ).forEach( function ( p ) {
					node.style.setProperty( p, v[ p ] );
				} );
			} else {
				node.setAttribute( k, v === true ? '' : v );
			}
		} );
		( Array.isArray( children ) ? children : children === undefined ? [] : [ children ] ).forEach( function ( c ) {
			if ( c === null || c === undefined || c === false ) {
				return;
			}
			node.appendChild( typeof c === 'string' || typeof c === 'number' ? document.createTextNode( String( c ) ) : c );
		} );
		return node;
	}

	var ICONS = {
		expand: 'M4 4h6v2H6v4H4zm10 0h6v6h-2V6h-4zM4 14h2v4h4v2H4zm14 0h2v6h-6v-2h4z',
		collapse: 'M8 4h2v6H4V8h4zm6 0h2v4h4v2h-6zM4 14h6v6H8v-4H4zm10 0h6v2h-4v4h-2z',
		reply: 'M10 9V5l-7 7 7 7v-4.1c5 0 8.5 1.6 11 5.1-1-5-4-10-11-11z',
		chat: 'M4 4h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H8l-4 4V6a2 2 0 0 1 2-2z',
		download: 'M11 4h2v8.2l3.3-3.3 1.4 1.4L12 16l-5.7-5.7 1.4-1.4 3.3 3.3V4zM5 18h14v2H5z',
		close: 'M6.4 5 12 10.6 17.6 5 19 6.4 13.4 12l5.6 5.6-1.4 1.4-5.6-5.6L6.4 19 5 17.6 10.6 12 5 6.4z',
		back: 'M15.4 5.4 14 4l-8 8 8 8 1.4-1.4L8.8 12z',
		send: 'M3 20.5v-6l8-2.5-8-2.5v-6L22 12z',
		attach: 'M16.5 6v11.5a4 4 0 0 1-8 0V5a2.5 2.5 0 0 1 5 0v10.5a1 1 0 0 1-2 0V6H10v9.5a2.5 2.5 0 0 0 5 0V5a4 4 0 0 0-8 0v12.5a5.5 5.5 0 0 0 11 0V6z',
		emoji: 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm-3.5 6a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3zm7 0a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3zM12 17.5c-2.3 0-4.3-1.4-5.1-3.5h10.2c-.8 2.1-2.8 3.5-5.1 3.5z',
		sticker: 'M5 3h10l6 6v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2zm9 1.5V10h5.5zM8.5 11a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3zm-.3 5c.9 1.3 2.3 2 3.8 2s2.9-.7 3.8-2z',
		more: 'M12 7a2 2 0 1 1 0-4 2 2 0 0 1 0 4zm0 7a2 2 0 1 1 0-4 2 2 0 0 1 0 4zm0 7a2 2 0 1 1 0-4 2 2 0 0 1 0 4z',
		settings: 'M19.4 13a7.5 7.5 0 0 0 0-2l2.1-1.6-2-3.5-2.5 1a7.4 7.4 0 0 0-1.7-1L15 3.3h-4l-.4 2.6a7.4 7.4 0 0 0-1.7 1l-2.5-1-2 3.5L6.6 11a7.5 7.5 0 0 0 0 2l-2.1 1.6 2 3.5 2.5-1c.5.4 1.1.7 1.7 1l.4 2.6h4l.4-2.6c.6-.3 1.2-.6 1.7-1l2.5 1 2-3.5zM13 15.5a3.5 3.5 0 1 1 0-7 3.5 3.5 0 0 1 0 7z',
		group: 'M16 11a3 3 0 1 0 0-6 3 3 0 0 0 0 6zm-8 0a3 3 0 1 0 0-6 3 3 0 0 0 0 6zm0 2c-2.3 0-7 1.2-7 3.5V19h14v-2.5C15 14.2 10.3 13 8 13zm8 0h-1c1.2.9 2 2 2 3.5V19h6v-2.5c0-2.3-4.7-3.5-7-3.5z',
		check: 'M9 16.2 4.8 12l-1.4 1.4L9 19 21 7l-1.4-1.4z',
		checks: 'M18 7l-1.4-1.4-6.3 6.3 1.4 1.4zm4.2-1.4L11.7 16.2 7.5 12l-1.4 1.4 5.6 5.6 12-12zM.4 13.4 6 19l1.4-1.4L1.8 12z',
		file: 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zm-1 7V3.5L18.5 9z',
		lock: 'M18 8h-1V6A5 5 0 0 0 7 6v2H6a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V10a2 2 0 0 0-2-2zM9 6a3 3 0 0 1 6 0v2H9z',
		search: 'M15.5 14h-.8l-.3-.3a6.5 6.5 0 1 0-.7.7l.3.3v.8l5 5 1.5-1.5zm-6 0a4.5 4.5 0 1 1 0-9 4.5 4.5 0 0 1 0 9z',
		pin: 'M16 9V4h1V2H7v2h1v5l-2 2v2h5.2v7h1.6v-7H18v-2z',
		plus: 'M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6z'
	};

	function icon( name, size ) {
		var ns = 'http://www.w3.org/2000/svg';
		var svg = document.createElementNS( ns, 'svg' );
		var path = document.createElementNS( ns, 'path' );
		svg.setAttribute( 'viewBox', '0 0 24 24' );
		svg.setAttribute( 'width', size || 20 );
		svg.setAttribute( 'height', size || 20 );
		svg.setAttribute( 'aria-hidden', 'true' );
		svg.setAttribute( 'focusable', 'false' );
		path.setAttribute( 'fill', 'currentColor' );
		path.setAttribute( 'd', ICONS[ name ] || '' );
		svg.appendChild( path );
		return svg;
	}

	function esc( s ) {
		return String( s ).replace( /[&<>"']/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
		} );
	}

	var URL_RE = /\b(?:https?:\/\/|www\.)[^\s<>"'`]+/gi;
	var TRAIL_RE = /[.,!?;:)\]}»"']+$/;

	function inlineMarkdown( text ) {
		var codes = [];
		var html = esc( text ).replace( /`([^`\n]+)`/g, function ( m, c ) {
			codes.push( '<code>' + c + '</code>' );
			return '\u0000' + ( codes.length - 1 ) + '\u0000';
		} );
		html = html
			.replace( /\*\*(?=\S)([\s\S]*?\S)\*\*/g, '<strong>$1</strong>' )
			.replace( /__(?=\S)([\s\S]*?\S)__/g, '<u>$1</u>' )
			.replace( /~~(?=\S)([\s\S]*?\S)~~/g, '<del>$1</del>' )
			.replace( /(^|[^*\w])\*(?=\S)([^*\n]*?\S)\*(?![*\w])/g, '$1<em>$2</em>' )
			.replace( /(^|[^_\w])_(?=\S)([^_\n]*?\S)_(?![_\w])/g, '$1<em>$2</em>' );
		return html.replace( /\u0000(\d+)\u0000/g, function ( m, i ) {
			return codes[ +i ];
		} );
	}

	/**
	 * Markdown subset + linkify → sanitized HTML.
	 */
	function render( text ) {
		text = String( text || '' );
		var out = '';
		var last = 0;
		text.replace( URL_RE, function ( m, offset ) {
			var url = m;
			var trail = '';
			var tm = url.match( TRAIL_RE );
			if ( tm ) {
				var cut = tm[ 0 ];
				if ( cut.charAt( 0 ) === ')' && url.indexOf( '(' ) > -1 ) {
					cut = cut.slice( 1 );
				}
				if ( cut ) {
					url = url.slice( 0, -cut.length );
					trail = cut;
				}
			}
			out += inlineMarkdown( text.slice( last, offset ) );
			var href = /^www\./i.test( url ) ? 'https://' + url : url;
			var label = url.length > 60 ? url.slice( 0, 57 ) + '…' : url;
			out += '<a href="' + esc( href ) + '">' + esc( label ) + '</a>';
			out += inlineMarkdown( trail );
			last = offset + m.length;
			return m;
		} );
		out += inlineMarkdown( text.slice( last ) );
		out = out.replace( /\r?\n/g, '<br>' );
		return sanitize( out );
	}

	var purifyReady = false;
	function sanitize( html ) {
		var P = window.DOMPurify;
		if ( ! P ) {
			return esc( html.replace( /<[^>]+>/g, '' ) );
		}
		if ( ! purifyReady ) {
			P.addHook( 'afterSanitizeAttributes', function ( node ) {
				if ( node.tagName === 'A' ) {
					var href = node.getAttribute( 'href' ) || '';
					if ( ! /^https?:\/\//i.test( href ) ) {
						node.removeAttribute( 'href' );
					}
					node.setAttribute( 'target', '_blank' );
					node.setAttribute( 'rel', 'noopener noreferrer' + ( cfg.settings && cfg.settings.nofollow ? ' nofollow ugc' : '' ) );
				}
			} );
			purifyReady = true;
		}
		return P.sanitize( html, {
			ALLOWED_TAGS: [ 'strong', 'em', 'u', 'del', 'code', 'a', 'br' ],
			ALLOWED_ATTR: [ 'href', 'target', 'rel' ],
			ALLOW_DATA_ATTR: false
		} );
	}

	var EMOJI_ONLY = /^(?:\p{Extended_Pictographic}|\p{Emoji_Component}|\u200d|\ufe0f|\s)+$/u;
	function emojiOnly( text ) {
		text = String( text || '' ).trim();
		if ( ! text || text.length > 24 || /[0-9#*]/.test( text ) ) {
			return 0;
		}
		try {
			if ( ! EMOJI_ONLY.test( text ) ) {
				return 0;
			}
		} catch ( e ) {
			return 0;
		}
		var n = window.Intl && Intl.Segmenter ? Array.from( new Intl.Segmenter().segment( text.replace( /\s/g, '' ) ) ).length : Array.from( text.replace( /\s/g, '' ) ).length;
		return n <= 3 ? n : 0;
	}

	function firstUrl( text ) {
		var m = String( text || '' ).match( URL_RE );
		return m ? m[ 0 ].replace( TRAIL_RE, '' ) : '';
	}

	var locale = cfg.locale || 'en';
	function d( iso ) {
		return iso ? new Date( iso ) : new Date();
	}
	function time( iso ) {
		return d( iso ).toLocaleTimeString( locale, { hour: '2-digit', minute: '2-digit' } );
	}
	function day( iso ) {
		var x = d( iso );
		var now = new Date();
		var y = new Date( now.getTime() - 86400000 );
		if ( x.toDateString() === now.toDateString() ) {
			return t( 'today' );
		}
		if ( x.toDateString() === y.toDateString() ) {
			return t( 'yesterday' );
		}
		return x.toLocaleDateString( locale, { day: 'numeric', month: 'long', year: x.getFullYear() === now.getFullYear() ? undefined : 'numeric' } );
	}
	function shortDate( iso ) {
		var x = d( iso );
		var now = new Date();
		if ( x.toDateString() === now.toDateString() ) {
			return time( iso );
		}
		if ( now - x < 6 * 86400000 ) {
			return x.toLocaleDateString( locale, { weekday: 'short' } );
		}
		return x.toLocaleDateString( locale, { day: 'numeric', month: 'short' } );
	}
	function duration( sec ) {
		sec = Math.max( 0, Math.floor( sec ) );
		var h = Math.floor( sec / 3600 );
		var m = Math.floor( ( sec % 3600 ) / 60 );
		var s = sec % 60;
		return ( h ? h + ':' + ( m < 10 ? '0' : '' ) : '' ) + m + ':' + ( s < 10 ? '0' : '' ) + s;
	}
	function size( bytes ) {
		if ( bytes < 1024 ) {
			return bytes + ' B';
		}
		if ( bytes < 1048576 ) {
			return ( bytes / 1024 ).toFixed( 0 ) + ' KB';
		}
		return ( bytes / 1048576 ).toFixed( 1 ) + ' MB';
	}

	var audioCtx = null;
	function beep() {
		try {
			var AC = window.AudioContext || window.webkitAudioContext;
			if ( ! AC ) {
				return;
			}
			audioCtx = audioCtx || new AC();
			var now = audioCtx.currentTime;
			[ 880, 1320 ].forEach( function ( f, i ) {
				var o = audioCtx.createOscillator();
				var g = audioCtx.createGain();
				o.type = 'sine';
				o.frequency.value = f;
				g.gain.setValueAtTime( 0.0001, now + i * 0.12 );
				g.gain.exponentialRampToValueAtTime( 0.15, now + i * 0.12 + 0.02 );
				g.gain.exponentialRampToValueAtTime( 0.0001, now + i * 0.12 + 0.2 );
				o.connect( g );
				g.connect( audioCtx.destination );
				o.start( now + i * 0.12 );
				o.stop( now + i * 0.12 + 0.22 );
			} );
		} catch ( e ) {}
	}

	var scripts = {};
	function loadScript( src ) {
		if ( ! scripts[ src ] ) {
			scripts[ src ] = new Promise( function ( resolve, reject ) {
				var s = document.createElement( 'script' );
				s.src = src;
				s.async = true;
				s.onload = resolve;
				s.onerror = reject;
				document.head.appendChild( s );
			} );
		}
		return scripts[ src ];
	}

	var json = {};
	function loadJSON( url ) {
		if ( ! json[ url ] ) {
			json[ url ] = fetch( url, { credentials: 'same-origin' } ).then( function ( r ) {
				if ( ! r.ok ) {
					throw new Error( r.status );
				}
				return r.json();
			} );
		}
		return json[ url ];
	}

	function reducedMotion() {
		return !! ( window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches );
	}

	window.WPSC = {
		cfg: cfg,
		t: t,
		api: api,
		upload: upload,
		el: el,
		icon: icon,
		esc: esc,
		render: render,
		sanitize: sanitize,
		emojiOnly: emojiOnly,
		firstUrl: firstUrl,
		time: time,
		day: day,
		shortDate: shortDate,
		duration: duration,
		size: size,
		beep: beep,
		loadScript: loadScript,
		loadJSON: loadJSON,
		reducedMotion: reducedMotion,
		bus: document.createElement( 'span' )
	};
}() );
