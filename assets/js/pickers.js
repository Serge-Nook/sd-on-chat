/**
 * SD-ON Chat pickers: emoji panel (categories, search, frequently used) and animated stickers.
 *
 * @package SDONChat
 */
( function () {
	'use strict';

	var C = window.WPSC;
	var el = C.el;
	var t = C.t;
	var GROUPS = [ 'recent', 'smileys', 'people', 'animals', 'food', 'travel', 'activities', 'objects', 'symbols', 'flags' ];
	var GROUP_ICON = { recent: '🕘', smileys: '😀', people: '👋', animals: '🐻', food: '🍔', travel: '🚗', activities: '⚽', objects: '💡', symbols: '❤️', flags: '🏁' };

	/**
	 * Emoji picker.
	 *
	 * @param {Object} opts { onPick(emoji), recent: [], onRecent(list) }
	 */
	function EmojiPicker( opts ) {
		var self = this;
		this.opts = opts;
		this.recent = ( opts.recent || [] ).slice( 0, 24 );
		this.node = el( 'div', { class: 'wpsc-picker wpsc-emoji-picker', role: 'dialog', 'aria-label': t( 'emoji' ) } );
		this.search = el( 'input', { type: 'search', class: 'wpsc-picker-search', placeholder: t( 'emoji_search' ), 'aria-label': t( 'emoji_search' ) } );
		this.tabs = el( 'div', { class: 'wpsc-picker-tabs', role: 'tablist' } );
		this.body = el( 'div', { class: 'wpsc-picker-body' } );
		this.node.appendChild( this.search );
		this.node.appendChild( this.tabs );
		this.node.appendChild( this.body );
		this.body.textContent = '…';
		this.search.addEventListener( 'input', function () {
			self.draw();
		} );
		this.body.addEventListener( 'click', function ( e ) {
			var b = e.target.closest( 'button[data-e]' );
			if ( b ) {
				self.pick( b.getAttribute( 'data-e' ) );
			}
		} );
		C.loadJSON( C.cfg.assets + 'data/emoji.json?v=' + C.cfg.version ).then( function ( list ) {
			self.list = list;
			self.draw();
		} ).catch( function () {
			self.body.textContent = t( 'error' );
		} );
	}

	EmojiPicker.prototype.pick = function ( e ) {
		this.recent = [ e ].concat( this.recent.filter( function ( x ) {
			return x !== e;
		} ) ).slice( 0, 24 );
		if ( this.opts.onRecent ) {
			this.opts.onRecent( this.recent );
		}
		this.opts.onPick( e );
	};

	EmojiPicker.prototype.draw = function () {
		var self = this;
		if ( ! this.list ) {
			return;
		}
		var q = this.search.value.trim().toLowerCase();
		var names = t( 'emoji_groups' );
		this.body.textContent = '';
		this.tabs.textContent = '';
		if ( q ) {
			var found = this.list.filter( function ( x ) {
				return x.k.indexOf( q ) > -1 || x.e === q;
			} ).slice( 0, 160 );
			this.body.appendChild( found.length ? grid( found.map( function ( x ) {
				return x.e;
			} ), this.titles() ) : el( 'div', { class: 'wpsc-picker-empty', text: t( 'nothing_found' ) } ) );
			return;
		}
		var by = {};
		this.list.forEach( function ( x ) {
			( by[ x.c ] = by[ x.c ] || [] ).push( x.e );
		} );
		by.recent = this.recent;
		GROUPS.forEach( function ( g ) {
			if ( ! by[ g ] || ! by[ g ].length ) {
				return;
			}
			var head = el( 'div', { class: 'wpsc-picker-group', id: null, text: names[ g ] || g } );
			self.body.appendChild( head );
			self.body.appendChild( grid( by[ g ], self.titles() ) );
			self.tabs.appendChild( el( 'button', {
				type: 'button',
				class: 'wpsc-picker-tab',
				title: names[ g ] || g,
				'aria-label': names[ g ] || g,
				text: GROUP_ICON[ g ],
				onclick: function () {
					self.body.scrollTop = head.offsetTop - self.body.offsetTop;
				}
			} ) );
		} );
	};

	EmojiPicker.prototype.titles = function () {
		if ( ! this.titleMap ) {
			var m = {};
			( this.list || [] ).forEach( function ( x ) {
				m[ x.e ] = x.k.split( ' ' ).slice( 0, 3 ).join( ' ' );
			} );
			this.titleMap = m;
		}
		return this.titleMap;
	};

	function grid( list, titles ) {
		var g = el( 'div', { class: 'wpsc-emoji-grid' } );
		var frag = document.createDocumentFragment();
		list.forEach( function ( e ) {
			frag.appendChild( el( 'button', { type: 'button', class: 'wpsc-emoji', 'data-e': e, title: titles[ e ] || e, 'aria-label': titles[ e ] || e, text: e } ) );
		} );
		g.appendChild( frag );
		return g;
	}

	var lottiePromise = null;
	function lottie() {
		if ( ! lottiePromise ) {
			lottiePromise = window.lottie ? Promise.resolve( window.lottie ) : C.loadScript( C.cfg.assets + 'vendor/lottie_light.min.js?v=5.13.0' ).then( function () {
				return window.lottie;
			} );
		}
		return lottiePromise;
	}

	var observer = null;
	var players = new WeakMap();
	function watch( node ) {
		if ( ! window.IntersectionObserver ) {
			return;
		}
		if ( ! observer ) {
			observer = new IntersectionObserver( function ( entries ) {
				entries.forEach( function ( en ) {
					var p = players.get( en.target );
					if ( p ) {
						if ( en.isIntersecting && ! en.target.classList.contains( 'wpsc-no-anim' ) ) {
							p.play();
						} else {
							p.pause();
						}
					}
				} );
			} );
		}
		observer.observe( node );
	}

	/**
	 * Renders a Lottie sticker into a node (lazy-loads the player).
	 *
	 * @param {Element} node    Container.
	 * @param {Object}  sticker { id, url }
	 * @param {boolean} animate Play the animation.
	 */
	function renderSticker( node, sticker, animate ) {
		node.classList.add( 'wpsc-sticker' );
		node.setAttribute( 'role', 'img' );
		node.setAttribute( 'aria-label', t( 'sticker' ) );
		Promise.all( [ lottie(), C.loadJSON( sticker.url ) ] ).then( function ( res ) {
			if ( node._wpscDead ) {
				return;
			}
			var anim = res[ 0 ].loadAnimation( {
				container: node,
				renderer: 'svg',
				loop: true,
				autoplay: false,
				animationData: JSON.parse( JSON.stringify( res[ 1 ] ) )
			} );
			players.set( node, anim );
			if ( animate ) {
				anim.play();
				watch( node );
			} else {
				node.classList.add( 'wpsc-no-anim' );
				anim.goToAndStop( Math.floor( ( anim.totalFrames || 1 ) / 2 ), true );
			}
		} ).catch( function () {
			node.textContent = '🖼';
		} );
	}

	/**
	 * Releases Lottie players of stickers inside a node that is being discarded.
	 *
	 * @param {Element} scope Container.
	 */
	function disposeStickers( scope ) {
		if ( ! scope || ! scope.querySelectorAll ) {
			return;
		}
		Array.prototype.forEach.call( scope.querySelectorAll( '.wpsc-sticker' ), function ( n ) {
			n._wpscDead = true;
			var a = players.get( n );
			if ( a ) {
				a.destroy();
				players.delete( n );
			}
			if ( observer ) {
				observer.unobserve( n );
			}
		} );
	}

	/**
	 * Sticker picker.
	 *
	 * @param {Object} opts { onPick(id), animate }
	 */
	function StickerPicker( opts ) {
		var self = this;
		this.node = el( 'div', { class: 'wpsc-picker wpsc-sticker-picker', role: 'dialog', 'aria-label': t( 'stickers' ) } );
		this.tabs = el( 'div', { class: 'wpsc-picker-tabs' } );
		this.body = el( 'div', { class: 'wpsc-picker-body', text: '…' } );
		this.node.appendChild( this.tabs );
		this.node.appendChild( this.body );
		C.api( 'GET', 'stickers' ).then( function ( cols ) {
			self.cols = cols || [];
			self.body.textContent = self.cols.length ? '' : t( 'nothing_found' );
			self.cols.forEach( function ( col, i ) {
				var tab = el( 'button', { type: 'button', class: 'wpsc-picker-tab wpsc-sticker-tab', title: col.title, 'aria-label': col.title } );
				if ( col.items[ 0 ] ) {
					renderSticker( tab, col.items[ 0 ], false );
				}
				tab.addEventListener( 'click', function () {
					self.show( i );
				} );
				self.tabs.appendChild( tab );
			} );
			if ( self.cols.length ) {
				self.show( 0 );
			}
		} ).catch( function ( e ) {
			self.body.textContent = e.message;
		} );
		this.opts = opts;
	}

	StickerPicker.prototype.show = function ( i ) {
		var self = this;
		var col = this.cols[ i ];
		Array.prototype.forEach.call( this.tabs.children, function ( b, j ) {
			b.classList.toggle( 'is-active', i === j );
		} );
		disposeStickers( this.body );
		this.body.textContent = '';
		this.body.appendChild( el( 'div', { class: 'wpsc-picker-group', text: col.title } ) );
		var g = el( 'div', { class: 'wpsc-sticker-grid' } );
		col.items.forEach( function ( s ) {
			var b = el( 'button', { type: 'button', class: 'wpsc-sticker-btn', 'aria-label': t( 'sticker' ) } );
			var box = el( 'span' );
			b.appendChild( box );
			renderSticker( box, s, self.opts.animate );
			b.addEventListener( 'click', function () {
				self.opts.onPick( s.id );
			} );
			g.appendChild( b );
		} );
		this.body.appendChild( g );
	};

	C.EmojiPicker = EmojiPicker;
	C.StickerPicker = StickerPicker;
	C.renderSticker = renderSticker;
	C.disposeStickers = disposeStickers;
}() );
