/**
 * SD-ON Chat application: shared polling store and chat views (corner widget / inline block).
 *
 * @package SDONChat
 */
( function () {
	'use strict';

	var C = window.WPSC;
	if ( ! C || ! C.cfg.rest ) {
		return;
	}
	var el = C.el;
	var t = C.t;
	var cfg = C.cfg;
	var ST = cfg.settings || {};

	/* ------------------------------------------------------------------ Store */

	var Store = {
		me: cfg.me || {},
		prefs: ( cfg.me && cfg.me.prefs ) || {},
		convs: {},
		msgs: {},
		since: 0,
		ban: cfg.me ? cfg.me.ban : null,
		views: [],
		timer: 0,
		failures: 0,
		polling: false,
		started: false,
		unread: 0,

		on: function ( type, fn ) {
			C.bus.addEventListener( 'wpsc:' + type, function ( e ) {
				fn( e.detail );
			} );
		},
		emit: function ( type, detail ) {
			C.bus.dispatchEvent( new CustomEvent( 'wpsc:' + type, { detail: detail } ) );
		},

		start: function () {
			if ( this.started ) {
				return;
			}
			this.started = true;
			var self = this;
			document.addEventListener( 'visibilitychange', function () {
				if ( ! document.hidden ) {
					self.poll( true );
				}
			} );
			window.addEventListener( 'online', function () {
				self.poll( true );
			} );
			this.lastActive = Date.now();
			[ 'pointerdown', 'keydown', 'wheel', 'touchstart' ].forEach( function ( ev ) {
				window.addEventListener( ev, function () {
					var idle = Date.now() - self.lastActive > 300000;
					self.lastActive = Date.now();
					if ( idle ) {
						self.poll( true );
					}
				}, { passive: true, capture: true } );
			} );
			this.poll( true );
		},

		schedule: function () {
			var self = this;
			clearTimeout( this.timer );
			var base = ST.poll * 1000;
			if ( Date.now() - this.lastActive > 300000 ) {
				base = Math.max( base, 30000 );
			}
			if ( document.hidden ) {
				base = Math.max( base, 20000 );
			} else if ( ! this.openIds().length && ! this.views.some( function ( v ) {
				return v.isOpen();
			} ) ) {
				base = Math.max( base, 15000 );
			}
			var delay = this.failures ? Math.min( 60000, base * Math.pow( 2, this.failures ) ) : base;
			this.timer = setTimeout( function () {
				self.poll();
			}, delay );
		},

		openIds: function () {
			var ids = [];
			this.views.forEach( function ( v ) {
				if ( v.cid && v.isOpen() && ids.indexOf( v.cid ) < 0 ) {
					ids.push( v.cid );
				}
			} );
			return ids.slice( 0, 3 );
		},

		lastId: function ( cid ) {
			var list = this.msgs[ cid ];
			for ( var i = list ? list.length - 1 : -1; i >= 0; i-- ) {
				if ( list[ i ].id > 0 ) {
					return list[ i ].id;
				}
			}
			return 0;
		},

		poll: function ( now ) {
			var self = this;
			if ( this.polling ) {
				if ( now ) {
					this.again = true;
				}
				return;
			}
			clearTimeout( this.timer );
			this.polling = true;
			var open = this.openIds().filter( function ( cid ) {
				return self.msgs[ cid ];
			} ).map( function ( cid ) {
				var last = self.lastId( cid );
				return cid + ':' + last + ':' + last;
			} );
			C.api( 'GET', 'poll', { since: this.since, open: open.join( ',' ) } ).then( function ( data ) {
				self.failures = 0;
				self.apply( data );
				self.emit( 'online', true );
			} ).catch( function ( e ) {
				self.failures = Math.min( 5, self.failures + 1 );
				if ( e.status === 401 || e.status === 403 ) {
					self.failures = 5;
				}
				self.emit( 'online', false );
			} ).then( function () {
				self.polling = false;
				if ( self.again ) {
					self.again = false;
					self.poll();
				} else {
					self.schedule();
				}
			} );
		},

		apply: function ( data ) {
			var self = this;
			var first = ! this.since;
			var notify = [];
			( data.conversations || [] ).forEach( function ( c ) {
				var old = self.convs[ c.id ];
				if ( ! first && c.last && c.last.sender_id !== self.me.id && c.unread > 0 && ( ! old || ! old.last || old.last.id < c.last.id ) ) {
					notify.push( c );
				}
				self.convs[ c.id ] = c;
			} );
			if ( data.conversation_ids ) {
				Object.keys( this.convs ).forEach( function ( id ) {
					if ( data.conversation_ids.indexOf( +id ) < 0 ) {
						delete self.convs[ id ];
						delete self.msgs[ id ];
					}
				} );
			}
			this.since = data.now;
			this.unread = data.unread_total || 0;
			this.setBan( data.ban );
			Object.keys( data.open || {} ).forEach( function ( cid ) {
				var o = data.open[ cid ];
				self.merge( +cid, o.messages.concat( o.changed || [] ) );
				self.emit( 'meta', { cid: +cid, typing: o.typing, read_upto: o.read_upto } );
			} );
			this.emit( 'convs' );
			this.badge();
			notify.forEach( function ( c ) {
				self.notify( c );
			} );
		},

		setBan: function ( ban ) {
			var had = JSON.stringify( this.ban || null );
			this.ban = ban || null;
			if ( had !== JSON.stringify( this.ban ) ) {
				this.emit( 'ban', this.ban );
			}
		},

		merge: function ( cid, list ) {
			if ( ! list || ! list.length ) {
				return;
			}
			var arr = this.msgs[ cid ] || ( this.msgs[ cid ] = [] );
			var changed = [];
			list.forEach( function ( m ) {
				var idx = -1;
				for ( var i = arr.length - 1; i >= 0; i-- ) {
					if ( arr[ i ].id === m.id || ( m.tmp && arr[ i ].tmp === m.tmp ) ) {
						idx = i;
						break;
					}
				}
				if ( idx > -1 ) {
					arr[ idx ] = m;
				} else {
					arr.push( m );
				}
				changed.push( m );
			} );
			arr.sort( function ( a, b ) {
				return ( a.id > 0 ? a.id : 1e15 + ( a.tmp || 0 ) ) - ( b.id > 0 ? b.id : 1e15 + ( b.tmp || 0 ) );
			} );
			this.emit( 'messages', { cid: cid, list: changed } );
		},

		history: function ( cid, before ) {
			var self = this;
			return C.api( 'GET', 'conversations/' + cid + '/messages', { before: before || 0 } ).then( function ( r ) {
				var arr = self.msgs[ cid ] || ( self.msgs[ cid ] = [] );
				var have = {};
				arr.forEach( function ( m ) {
					have[ m.id ] = true;
				} );
				r.messages.forEach( function ( m ) {
					if ( ! have[ m.id ] ) {
						arr.push( m );
					}
				} );
				arr.sort( function ( a, b ) {
					return ( a.id > 0 ? a.id : 1e15 ) - ( b.id > 0 ? b.id : 1e15 );
				} );
				return r;
			} );
		},

		read: function ( cid ) {
			var self = this;
			var c = this.convs[ cid ];
			var last = this.lastId( cid );
			if ( ! c || ! last || ( c.last_read_id >= last && ! c.unread ) || this.reading === cid + ':' + last ) {
				return;
			}
			this.reading = cid + ':' + last;
			C.api( 'POST', 'conversations/' + cid + '/read', { message_id: last } ).then( function ( r ) {
				if ( self.convs[ cid ] ) {
					self.convs[ cid ].unread = 0;
					self.convs[ cid ].last_read_id = r.last_read_id;
				}
				self.unread = r.unread_total;
				self.emit( 'convs' );
				self.badge();
			} ).catch( function () {} ).then( function () {
				self.reading = '';
			} );
		},

		savePrefs: function ( data ) {
			var self = this;
			Object.keys( data ).forEach( function ( k ) {
				self.prefs[ k ] = data[ k ];
			} );
			this.emit( 'prefs', this.prefs );
			return C.api( 'POST', 'me', data ).then( function ( me ) {
				self.me = me;
				self.prefs = me.prefs;
				return me;
			} );
		},

		badge: function () {
			var n = this.unread;
			document.querySelectorAll( '#wpadminbar .wpsitechat-ab-dot' ).forEach( function ( dot ) {
				dot.textContent = n ? String( n > 99 ? '99+' : n ) : '';
				dot.classList.toggle( 'is-active', n > 0 );
			} );
			if ( this.baseTitle === undefined ) {
				this.baseTitle = document.title.replace( /^\(\d+\+?\)\s/, '' );
			}
			document.title = ( n ? '(' + ( n > 99 ? '99+' : n ) + ') ' : '' ) + this.baseTitle;
			this.emit( 'badge', n );
		},

		notify: function ( c ) {
			var visible = ! document.hidden && this.views.some( function ( v ) {
				return v.isOpen() && v.cid === c.id;
			} );
			if ( visible ) {
				return;
			}
			if ( this.prefs.sound && ( c.type !== 'global' || ! document.hidden ) ) {
				var now = Date.now();
				if ( ! this.lastBeep || now - this.lastBeep > 2500 ) {
					this.lastBeep = now;
					C.beep();
				}
			}
			if ( this.prefs.notifications && document.hidden && window.Notification && Notification.permission === 'granted' && c.type !== 'global' ) {
				try {
					var n = new Notification( c.title, { body: ( c.type === 'group' ? c.last.sender_name + ': ' : '' ) + ( c.last.text || t( 'new_message' ) ), icon: c.avatar || undefined, tag: 'wpsitechat-' + c.id } );
					var self = this;
					n.onclick = function () {
						window.focus();
						self.emit( 'focus-conv', c.id );
						n.close();
					};
				} catch ( e ) {}
			}
		},

		sorted: function () {
			var self = this;
			return Object.keys( this.convs ).map( function ( id ) {
				return self.convs[ id ];
			} ).sort( function ( a, b ) {
				if ( a.pinned !== b.pinned ) {
					return a.pinned ? -1 : 1;
				}
				var x = a.last ? a.last.created_at : a.updated_at;
				var y = b.last ? b.last.created_at : b.updated_at;
				return x < y ? 1 : x > y ? -1 : b.id - a.id;
			} );
		},

		isBlocked: function ( uid ) {
			return ( this.me.blocked || [] ).indexOf( uid ) > -1;
		}
	};

	/* ------------------------------------------------------------------ View */

	function btn( iconName, label, onclick, cls ) {
		return el( 'button', { type: 'button', class: 'wpsc-btn wpsc-icon-btn' + ( cls ? ' ' + cls : '' ), title: label, 'aria-label': label, onclick: onclick }, C.icon( iconName ) );
	}

	function motion() {
		if ( ST.disable_animations ) {
			return false;
		}
		var a = Store.prefs.animations;
		return a === true || ( a !== false && ! C.reducedMotion() );
	}

	function excerpt( m ) {
		if ( m.sticker ) {
			return t( 'sticker' );
		}
		var text = ( m.body || '' ).replace( /\s+/g, ' ' ).trim();
		if ( ! text && m.file ) {
			text = t( 'file' ) + ': ' + m.file.name;
		}
		return Array.from( text ).length > 140 ? Array.from( text ).slice( 0, 139 ).join( '' ) + '…' : text;
	}

	function avatar( url, alt, online ) {
		var wrap = el( 'span', { class: 'wpsc-avatar' }, el( 'img', { src: url || '', alt: alt || '', loading: 'lazy', width: 40, height: 40 } ) );
		if ( online ) {
			wrap.appendChild( el( 'span', { class: 'wpsc-online', title: t( 'online' ) } ) );
		}
		return wrap;
	}

	function View( root ) {
		this.root = root;
		this.mode = root.getAttribute( 'data-mode' ) || 'inline';
		this.forcedTheme = root.getAttribute( 'data-theme-force' ) || '';
		this.startChat = parseInt( root.getAttribute( 'data-chat' ) || '0', 10 );
		this.cid = 0;
		this.opened = this.mode !== 'widget';
		this.hasMore = {};
		this.editing = null;
		this.build();
		this.theme = new C.Theme( this.root );
		this.theme.refresh = this.applyTheme.bind( this );
		this.applyTheme();
		Store.views.push( this );
		this.bind();
		if ( this.mode === 'widget' && sessionStorage.getItem( 'wpsc-widget-open' ) === '1' ) {
			this.toggle( true );
		}
		if ( this.mode === 'widget' && /(^|#)wpsitechat$/.test( location.hash ) ) {
			this.toggle( true );
		}
	}

	View.prototype.isOpen = function () {
		return this.opened && ! document.hidden;
	};

	View.prototype.build = function () {
		var self = this;
		var root = this.root;
		root.classList.add( 'wpsc-pos-' + ST.position );
		root.style.setProperty( '--wpsc-launcher', ST.color );
		root.style.setProperty( '--wpsc-offset-b', ( ST.offset_bottom >= 0 ? ST.offset_bottom : 20 ) + 'px' );
		root.style.setProperty( '--wpsc-offset-x', ( ST.offset_side >= 0 ? ST.offset_side : 20 ) + 'px' );
		this.fsBtns = [];
		var fsBtn = function () {
			var b = btn( 'expand', t( 'fullscreen' ), function () {
				self.toggleFullscreen();
			}, 'wpsc-fs-btn' );
			self.fsBtns.push( b );
			return b;
		};
		if ( this.mode === 'widget' ) {
			this.badgeEl = el( 'span', { class: 'wpsc-badge', 'aria-hidden': 'true' } );
			this.launcher = el( 'button', { type: 'button', class: 'wpsc-launcher', 'aria-label': t( 'open_chat' ), 'aria-expanded': 'false', onclick: function () {
				self.toggle();
			} }, [ C.icon( 'chat', 28 ), this.badgeEl ] );
			root.appendChild( this.launcher );
		}
		this.panel = el( 'div', { class: 'wpsc-panel', role: this.mode === 'widget' ? 'dialog' : 'region', 'aria-label': 'SD-ON Chat' } );
		this.panel.appendChild( el( 'div', { class: 'wpsc-bg', 'aria-hidden': 'true' } ) );
		var shell = el( 'div', { class: 'wpsc-shell' } );

		// Sidebar.
		this.search = el( 'input', { type: 'search', class: 'wpsc-search', placeholder: t( 'search' ), 'aria-label': t( 'search' ) } );
		this.list = el( 'ul', { class: 'wpsc-list', role: 'list' } );
		this.people = el( 'div', { class: 'wpsc-people', hidden: true } );
		var head = el( 'div', { class: 'wpsc-side-head' }, [
			el( 'strong', { class: 'wpsc-side-title', text: t( 'chats' ) } ),
			btn( 'group', t( 'new_group' ), function () {
				self.groupDialog();
			} ),
			btn( 'settings', t( 'settings' ), function () {
				self.settingsDialog();
			} ),
			fsBtn(),
			this.mode === 'widget' ? btn( 'close', t( 'close' ), function () {
				self.toggle( false );
			}, 'wpsc-close' ) : null
		] );
		this.sidebar = el( 'aside', { class: 'wpsc-sidebar' }, [ head, el( 'div', { class: 'wpsc-search-wrap' }, [ C.icon( 'search', 16 ), this.search ] ), this.list, this.people ] );

		// Main.
		this.hAvatar = el( 'span', { class: 'wpsc-head-avatar' } );
		this.hTitle = el( 'strong', { class: 'wpsc-head-title' } );
		this.hSub = el( 'span', { class: 'wpsc-head-sub' } );
		this.mainHead = el( 'div', { class: 'wpsc-main-head' }, [
			btn( 'back', t( 'back' ), function () {
				self.closeConv();
			}, 'wpsc-back' ),
			el( 'button', { type: 'button', class: 'wpsc-head-info', onclick: function () {
				self.infoDialog();
			} }, [ this.hAvatar, el( 'span', { class: 'wpsc-head-text' }, [ this.hTitle, this.hSub ] ) ] ),
			btn( 'search', t( 'search_msgs' ), function () {
				self.searchDialog();
			} ),
			fsBtn(),
			btn( 'more', t( 'chat_info' ), function () {
				self.infoDialog();
			} ),
			this.mode === 'widget' ? btn( 'close', t( 'close' ), function () {
				self.toggle( false );
			}, 'wpsc-close' ) : null
		] );
		this.pinText = el( 'span', { class: 'wpsc-pin-text' } );
		this.pinClose = btn( 'close', t( 'unpin_msg' ), function () {
			self.pin( 0 );
		} );
		this.pinBar = el( 'div', { class: 'wpsc-pinbar', hidden: true }, [ el( 'button', { type: 'button', class: 'wpsc-pin-open', onclick: function () {
			var pc = Store.convs[ self.cid ];
			if ( pc && pc.pin ) {
				self.findAndJump( pc.pin.id );
			}
		} }, [ C.icon( 'pin', 16 ), this.pinText ] ), this.pinClose ] );
		this.banBar = el( 'div', { class: 'wpsc-ban', role: 'status', hidden: true } );
		this.offline = el( 'div', { class: 'wpsc-offline', role: 'status', hidden: true, text: t( 'offline_error' ) } );
		this.sentinel = el( 'div', { class: 'wpsc-sentinel' } );
		this.feed = el( 'div', { class: 'wpsc-feed' } );
		this.scroller = el( 'div', { class: 'wpsc-messages', role: 'log', 'aria-live': 'polite', tabindex: '0' }, [ this.sentinel, this.feed ] );
		this.typingEl = el( 'div', { class: 'wpsc-typing', 'aria-live': 'polite' } );
		this.downBtn = el( 'button', { type: 'button', class: 'wpsc-down', hidden: true, 'aria-label': t( 'unread' ), onclick: function () {
			self.scrollBottom( true );
		} }, C.icon( 'back', 18 ) );
		this.composer = this.buildComposer();
		this.mentionSetup();
		this.empty = el( 'div', { class: 'wpsc-empty' }, [ C.icon( 'chat', 56 ), el( 'p', { text: t( 'chats' ) } ) ] );
		this.main = el( 'section', { class: 'wpsc-main' }, [ this.mainHead, this.pinBar, this.banBar, this.offline, this.scroller, this.downBtn, this.typingEl, this.composer, this.empty ] );

		shell.appendChild( this.sidebar );
		shell.appendChild( this.main );
		this.panel.appendChild( shell );
		this.overlay = el( 'div', { class: 'wpsc-overlay', hidden: true } );
		this.toast = el( 'div', { class: 'wpsc-toast', role: 'alert', hidden: true } );
		this.panel.appendChild( this.overlay );
		this.panel.appendChild( this.toast );
		root.appendChild( this.panel );
		root.classList.add( 'wpsc-no-conv' );
	};

	View.prototype.buildComposer = function () {
		var self = this;
		this.input = el( 'textarea', { class: 'wpsc-input', rows: '1', placeholder: t( 'write' ), 'aria-label': t( 'write' ) } );
		this.file = el( 'input', { type: 'file', hidden: true, accept: ( ST.file_types || [] ).map( function ( x ) {
			return '.' + x;
		} ).join( ',' ) } );
		this.editBar = el( 'div', { class: 'wpsc-editbar', hidden: true }, [ el( 'span', { text: t( 'editing' ) } ), btn( 'close', t( 'cancel' ), function () {
			self.stopEdit();
		} ) ] );
		this.replyText = el( 'span', { class: 'wpsc-replybar-text' } );
		this.replyBar = el( 'div', { class: 'wpsc-replybar', hidden: true }, [ C.icon( 'reply', 16 ), this.replyText, btn( 'close', t( 'cancel' ), function () {
			self.stopReply();
		} ) ] );
		this.uploadBar = el( 'div', { class: 'wpsc-uploadbar', hidden: true } );
		this.popover = el( 'div', { class: 'wpsc-popover', hidden: true } );
		var fmt = ST.format_buttons ? el( 'div', { class: 'wpsc-format' }, [
			el( 'button', { type: 'button', class: 'wpsc-btn wpsc-fmt', title: t( 'bold' ) + ' (Ctrl+B)', 'aria-label': t( 'bold' ), html: '<b>B</b>', onclick: function () {
				self.wrap( '**' );
			} } ),
			el( 'button', { type: 'button', class: 'wpsc-btn wpsc-fmt', title: t( 'italic' ) + ' (Ctrl+I)', 'aria-label': t( 'italic' ), html: '<i>I</i>', onclick: function () {
				self.wrap( '*' );
			} } ),
			el( 'button', { type: 'button', class: 'wpsc-btn wpsc-fmt', title: t( 'underline' ) + ' (Ctrl+U)', 'aria-label': t( 'underline' ), html: '<u>U</u>', onclick: function () {
				self.wrap( '__' );
			} } )
		] ) : null;
		this.sendBtn = el( 'button', { type: 'button', class: 'wpsc-btn wpsc-send', title: t( 'send' ), 'aria-label': t( 'send' ), onclick: function () {
			self.submit();
		} }, C.icon( 'send' ) );
		var tools = el( 'div', { class: 'wpsc-tools' }, [
			fmt,
			btn( 'emoji', t( 'emoji' ), function ( e ) {
				self.togglePicker( 'emoji', e.currentTarget );
			}, 'wpsc-emoji-btn' ),
			ST.stickers ? btn( 'sticker', t( 'stickers' ), function ( e ) {
				self.togglePicker( 'sticker', e.currentTarget );
			}, 'wpsc-sticker-open' ) : null,
			ST.max_file_mb > 0 ? btn( 'attach', t( 'attach' ), function () {
				self.file.click();
			} ) : null
		] );
		return el( 'div', { class: 'wpsc-composer' }, [ this.popover, this.editBar, this.replyBar, this.uploadBar, tools, el( 'div', { class: 'wpsc-input-row' }, [ this.input, this.sendBtn ] ), this.file ] );
	};

	View.prototype.bind = function () {
		var self = this;
		Store.on( 'convs', function () {
			self.renderList();
			self.renderHead();
		} );
		Store.on( 'messages', function ( d ) {
			if ( d.cid === self.cid ) {
				self.renderMessages( d.list );
			}
		} );
		Store.on( 'meta', function ( d ) {
			if ( d.cid === self.cid ) {
				self.readUpto = d.read_upto;
				self.setTyping( d.typing );
				self.renderStatuses();
			}
		} );
		Store.on( 'ban', function () {
			self.renderBan();
		} );
		Store.on( 'badge', function ( n ) {
			if ( self.badgeEl ) {
				self.badgeEl.textContent = n ? ( n > 99 ? '99+' : String( n ) ) : '';
				self.badgeEl.classList.toggle( 'is-active', n > 0 );
			}
		} );
		Store.on( 'online', function ( ok ) {
			self.offline.hidden = ok;
		} );
		Store.on( 'prefs', function () {
			self.applyTheme();
		} );
		Store.on( 'focus-conv', function ( cid ) {
			if ( self.mode === 'widget' || ! document.querySelector( '.wpsc-mode-widget' ) ) {
				self.toggle( true );
				self.openConv( cid );
			}
		} );

		var searchTimer = 0;
		this.search.addEventListener( 'input', function () {
			clearTimeout( searchTimer );
			self.renderList();
			var q = self.search.value.trim();
			if ( q.length < 2 ) {
				self.people.hidden = true;
				return;
			}
			searchTimer = setTimeout( function () {
				C.api( 'GET', 'users', { search: q } ).then( function ( users ) {
					self.renderPeople( users );
				} ).catch( function () {} );
			}, 300 );
		} );

		this.input.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'Enter' && ! e.shiftKey && ! e.isComposing ) {
				e.preventDefault();
				self.submit();
			} else if ( e.key === 'Escape' && self.editing ) {
				self.stopEdit();
			} else if ( ( e.ctrlKey || e.metaKey ) && ! e.altKey ) {
				var k = e.key.toLowerCase();
				var map = { b: '**', i: '*', u: '__' };
				if ( map[ k ] ) {
					e.preventDefault();
					self.wrap( map[ k ] );
				}
			} else if ( e.key === 'ArrowUp' && ! self.input.value ) {
				var mine = ( Store.msgs[ self.cid ] || [] ).filter( function ( m ) {
					return m.sender.id === Store.me.id && self.canEdit( m );
				} ).pop();
				if ( mine ) {
					e.preventDefault();
					self.startEdit( mine );
				}
			}
		} );
		var lastTyping = 0;
		this.input.addEventListener( 'input', function () {
			self.autosize();
			var now = Date.now();
			if ( self.cid && self.input.value && now - lastTyping > 3000 && ! self.editing ) {
				lastTyping = now;
				C.api( 'POST', 'conversations/' + self.cid + '/typing' ).catch( function () {} );
			}
		} );
		this.input.addEventListener( 'paste', function ( e ) {
			var items = e.clipboardData && e.clipboardData.files;
			if ( items && items.length && ST.max_file_mb > 0 ) {
				e.preventDefault();
				self.sendFile( items[ 0 ] );
			}
		} );
		this.main.addEventListener( 'dragover', function ( e ) {
			if ( ST.max_file_mb > 0 && self.cid ) {
				e.preventDefault();
				self.main.classList.add( 'is-drop' );
			}
		} );
		this.main.addEventListener( 'dragleave', function () {
			self.main.classList.remove( 'is-drop' );
		} );
		this.main.addEventListener( 'drop', function ( e ) {
			self.main.classList.remove( 'is-drop' );
			if ( e.dataTransfer && e.dataTransfer.files.length && self.cid ) {
				e.preventDefault();
				self.sendFile( e.dataTransfer.files[ 0 ] );
			}
		} );
		this.file.addEventListener( 'change', function () {
			if ( self.file.files[ 0 ] ) {
				self.sendFile( self.file.files[ 0 ] );
			}
			self.file.value = '';
		} );

		this.scroller.addEventListener( 'scroll', function () {
			var near = self.nearBottom();
			self.downBtn.hidden = near;
			if ( near ) {
				Store.read( self.cid );
			}
		}, { passive: true } );
		if ( window.IntersectionObserver ) {
			new IntersectionObserver( function ( entries ) {
				if ( entries[ 0 ].isIntersecting ) {
					self.loadOlder();
				}
			}, { root: this.scroller, rootMargin: '200px 0px 0px 0px' } ).observe( this.sentinel );
		}
		this.feed.addEventListener( 'click', function ( e ) {
			var quote = e.target.closest( '.wpsc-quote' );
			if ( quote ) {
				self.jumpTo( parseInt( quote.getAttribute( 'data-reply' ), 10 ) );
				return;
			}
			var rep = e.target.closest( '.wpsc-msg-reply' );
			if ( rep ) {
				var rm = self.findMsg( rep.closest( '.wpsc-msg' ) );
				if ( rm ) {
					self.startReply( rm );
				}
				return;
			}
			var more = e.target.closest( '.wpsc-msg-more' );
			if ( more ) {
				self.messageMenu( more.closest( '.wpsc-msg' ), more );
				return;
			}
			var hidden = e.target.closest( '.wpsc-hidden-msg' );
			if ( hidden ) {
				hidden.classList.remove( 'wpsc-hidden-msg' );
			}
		} );
		this.feed.addEventListener( 'contextmenu', function ( e ) {
			var msg = e.target.closest( '.wpsc-msg' );
			if ( msg && ! e.target.closest( 'a' ) && ! window.getSelection().toString() ) {
				e.preventDefault();
				self.messageMenu( msg, msg.querySelector( '.wpsc-msg-more' ) || msg );
			}
		} );
		document.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'Escape' ) {
				if ( ! self.overlay.hidden ) {
					self.closeDialog();
				} else if ( ! self.popover.hidden ) {
					self.popover.hidden = true;
				} else if ( self.replyTo && self.panel.contains( document.activeElement ) ) {
					self.stopReply();
				} else if ( self.root.classList.contains( 'wpsc-fs' ) && ! document.fullscreenElement ) {
					self.toggleFullscreen( false );
				} else if ( self.mode === 'widget' && self.opened && self.panel.contains( document.activeElement ) ) {
					self.toggle( false );
					self.launcher.focus();
				}
			}
		} );
		var onFs = function () {
			var fsEl = document.fullscreenElement || document.webkitFullscreenElement;
			if ( fsEl === self.panel ) {
				self.fsApi = true;
			} else if ( self.fsApi ) {
				self.fsApi = false;
				if ( self.root.classList.contains( 'wpsc-fs' ) ) {
					self.toggleFullscreen( false );
				}
			}
		};
		document.addEventListener( 'fullscreenchange', onFs );
		document.addEventListener( 'webkitfullscreenchange', onFs );
		document.addEventListener( 'click', function ( e ) {
			if ( ! self.popover.hidden && ! self.popover.contains( e.target ) && ! e.target.closest( '.wpsc-emoji-btn,.wpsc-sticker-open' ) ) {
				self.popover.hidden = true;
			}
			if ( self.menu && ! self.menu.contains( e.target ) && ! e.target.closest( '.wpsc-msg-more' ) ) {
				self.closeMenu();
			}
		} );
		var mq = window.matchMedia ? window.matchMedia( '(max-width: 640px)' ) : null;
		var compact = function () {
			var w = self.panel.getBoundingClientRect().width;
			self.root.classList.toggle( 'wpsc-compact', w > 0 && w < 640 );
		};
		if ( window.ResizeObserver ) {
			new ResizeObserver( compact ).observe( this.panel );
		} else if ( mq && mq.addEventListener ) {
			mq.addEventListener( 'change', compact );
		}
		compact();
		setInterval( function () {
			self.renderBan();
		}, 1000 );
	};

	View.prototype.applyTheme = function () {
		var theme = this.forcedTheme || ( ST.lock_theme ? ST.default_theme : Store.prefs.theme ) || ST.default_theme || 'light';
		this.theme.set( theme, motion() && ( ST.animated || [] ).indexOf( theme ) > -1 );
		this.root.setAttribute( 'data-theme', theme );
	};

	View.prototype.toggle = function ( open ) {
		if ( this.mode !== 'widget' ) {
			return;
		}
		this.opened = open === undefined ? ! this.opened : !! open;
		this.root.classList.toggle( 'is-open', this.opened );
		this.launcher.setAttribute( 'aria-expanded', this.opened ? 'true' : 'false' );
		sessionStorage.setItem( 'wpsc-widget-open', this.opened ? '1' : '0' );
		if ( ! this.opened && this.root.classList.contains( 'wpsc-fs' ) ) {
			this.toggleFullscreen( false );
		}
		document.documentElement.classList.toggle( 'wpsc-widget-open', this.opened );
		if ( this.opened ) {
			this.theme.set( this.theme.name, this.theme.wanted );
			if ( ! this.cid && ! this.root.classList.contains( 'wpsc-compact' ) ) {
				var first = Store.sorted()[ 0 ];
				if ( first ) {
					this.openConv( first.id );
				}
			}
			Store.poll( true );
			var self = this;
			setTimeout( function () {
				( self.cid ? self.input : self.search ).focus( { preventScroll: true } );
				if ( self.cid ) {
					self.scrollBottom();
					Store.read( self.cid );
				}
			}, 50 );
		}
	};

	View.prototype.renderList = function () {
		var self = this;
		var q = this.search.value.trim().toLowerCase();
		var items = Store.sorted().filter( function ( c ) {
			return ! q || String( c.title ).toLowerCase().indexOf( q ) > -1;
		} );
		this.list.textContent = '';
		if ( ! items.length ) {
			this.list.appendChild( el( 'li', { class: 'wpsc-list-empty', text: q ? t( 'nothing_found' ) : t( 'no_chats' ) } ) );
		}
		items.forEach( function ( c ) {
			var last = '';
			if ( c.last ) {
				last = c.last.deleted ? t( 'deleted' ) : c.last.text;
				if ( c.type !== 'direct' && c.last.type !== 'system' && c.last.sender_name ) {
					last = ( c.last.sender_id === Store.me.id ? t( 'you' ) : c.last.sender_name ) + ': ' + last;
				}
			}
			var li = el( 'li', { class: 'wpsc-conv' + ( c.id === self.cid ? ' is-active' : '' ) + ( c.unread ? ' has-unread' : '' ) + ( c.pinned ? ' is-pinned' : '' ) }, el( 'button', { type: 'button', 'data-cid': c.id, onclick: function () {
				self.openConv( c.id );
			} }, [
				avatar( c.avatar, '', c.peer && c.peer.online ),
				el( 'span', { class: 'wpsc-conv-body' }, [
					el( 'span', { class: 'wpsc-conv-top' }, [
						c.pinned ? el( 'span', { class: 'wpsc-pin', title: 'SD-ON' }, C.icon( 'pin', 14 ) ) : null,
						el( 'span', { class: 'wpsc-conv-title', text: c.title } ),
						el( 'span', { class: 'wpsc-conv-time', text: c.last ? C.shortDate( c.last.created_at ) : '' } )
					] ),
					el( 'span', { class: 'wpsc-conv-bottom' }, [
						el( 'span', { class: 'wpsc-conv-last', text: last } ),
						c.unread ? el( 'span', { class: 'wpsc-count', 'aria-label': t( 'unread' ) + ': ' + c.unread, text: c.unread > 99 ? '99+' : String( c.unread ) } ) : null
					] )
				] )
			] ) );
			self.list.appendChild( li );
		} );
		if ( ! this.cid && this.startChat && Store.convs[ this.startChat ] ) {
			this.openConv( this.startChat );
			this.startChat = 0;
		} else if ( ! this.cid && this.mode === 'inline' && ! this.root.classList.contains( 'wpsc-compact' ) && items.length && ! q && ! this.autoOpened ) {
			this.autoOpened = true;
			this.openConv( items[ 0 ].id );
		}
	};

	View.prototype.renderPeople = function ( users ) {
		var self = this;
		this.people.textContent = '';
		this.people.hidden = false;
		this.people.appendChild( el( 'div', { class: 'wpsc-people-title', text: t( 'people' ) } ) );
		if ( ! users.length ) {
			this.people.appendChild( el( 'div', { class: 'wpsc-list-empty', text: t( 'nothing_found' ) } ) );
		}
		users.forEach( function ( u ) {
			self.people.appendChild( el( 'button', { type: 'button', class: 'wpsc-person', onclick: function () {
				self.openDirect( u.id );
			} }, [ avatar( u.avatar, '', u.online ), el( 'span', { class: 'wpsc-person-name', text: u.name } ) ] ) );
		} );
	};

	View.prototype.openDirect = function ( uid ) {
		var self = this;
		C.api( 'POST', 'conversations', { type: 'direct', user_id: uid } ).then( function ( c ) {
			Store.convs[ c.id ] = c;
			self.search.value = '';
			self.people.hidden = true;
			self.closeDialog();
			Store.emit( 'convs' );
			self.openConv( c.id );
		} ).catch( function ( e ) {
			self.showToast( e.message );
		} );
	};

	View.prototype.openConv = function ( cid ) {
		var self = this;
		var c = Store.convs[ cid ];
		if ( ! c ) {
			return;
		}
		if ( this.editing ) {
			this.stopEdit();
		}
		this.stopReply();
		this.cid = cid;
		this.readUpto = 0;
		this.unreadFrom = c.unread ? c.last_read_id : 0;
		this.unreadNode = null;
		C.disposeStickers( this.feed );
		this.feed.textContent = '';
		this.nodes = {};
		this.root.classList.remove( 'wpsc-no-conv' );
		this.root.classList.add( 'wpsc-has-conv' );
		this.popover.hidden = true;
		this.setTyping( [] );
		this.renderHead();
		this.renderBan();
		this.renderList();
		if ( Store.msgs[ cid ] && Store.msgs[ cid ].length ) {
			this.renderMessages();
			this.scrollToUnread();
		} else {
			this.feed.appendChild( el( 'div', { class: 'wpsc-loading', text: t( 'load_more' ) } ) );
			this.loading = true;
			Store.history( cid, 0 ).then( function ( r ) {
				self.loading = false;
				if ( self.cid !== cid ) {
					return;
				}
				self.hasMore[ cid ] = r.has_more;
				self.readUpto = r.read_upto;
				self.setTyping( r.typing );
				self.feed.textContent = '';
				self.nodes = {};
				self.renderMessages();
				self.scrollToUnread();
			} ).catch( function ( e ) {
				self.loading = false;
				self.feed.textContent = '';
				self.feed.appendChild( el( 'div', { class: 'wpsc-loading', text: e.message } ) );
			} );
		}
		Store.poll( true );
		if ( ! this.root.classList.contains( 'wpsc-compact' ) || this.mode === 'inline' ) {
			setTimeout( function () {
				self.input.focus( { preventScroll: true } );
			}, 30 );
		}
	};

	View.prototype.closeConv = function () {
		this.cid = 0;
		this.root.classList.add( 'wpsc-no-conv' );
		this.root.classList.remove( 'wpsc-has-conv' );
		this.renderList();
		this.search.focus( { preventScroll: true } );
	};

	View.prototype.renderHead = function () {
		var c = Store.convs[ this.cid ];
		if ( ! c ) {
			if ( this.cid ) {
				this.closeConv();
			}
			return;
		}
		this.hAvatar.textContent = '';
		this.hAvatar.appendChild( avatar( c.avatar, '', c.peer && c.peer.online ) );
		this.hTitle.textContent = c.title;
		this.setTyping( this.typingNames );
		var blocked = c.type === 'direct' && c.peer && Store.isBlocked( c.peer.id );
		this.composer.classList.toggle( 'is-blocked-peer', !! blocked );
		this.pinBar.hidden = ! c.pin;
		this.pinClose.hidden = ! c.can_pin;
		this.pinText.textContent = c.pin ? ( c.pin.deleted ? t( 'deleted' ) : c.pin.name + ': ' + c.pin.text ) : '';
	};

	View.prototype.react = function ( m, emoji ) {
		var self = this;
		var cid = this.cid;
		C.api( 'POST', 'messages/' + m.id + '/reactions', { emoji: emoji } ).then( function ( r ) {
			Store.merge( cid, [ r ] );
		} ).catch( function ( e ) {
			self.showToast( e.message );
		} );
	};

	View.prototype.pin = function ( id ) {
		var self = this;
		var cid = this.cid;
		C.api( 'POST', 'conversations/' + cid + '/pin', { message_id: id } ).then( function ( c ) {
			if ( c ) {
				Store.convs[ cid ] = c;
				Store.emit( 'convs' );
				self.renderHead();
			}
		} ).catch( function ( e ) {
			self.showToast( e.message );
		} );
	};

	View.prototype.findAndJump = function ( id, tries ) {
		var self = this;
		tries = tries || 0;
		if ( ( this.nodes && this.nodes[ 'i' + id ] ) || tries > 40 || ! this.hasMore[ this.cid ] ) {
			this.jumpTo( id );
			return;
		}
		this.loadOlder();
		setTimeout( function () {
			self.findAndJump( id, tries + 1 );
		}, 350 );
	};

	View.prototype.searchDialog = function () {
		var self = this;
		var cid = this.cid;
		var timer = 0;
		var input = el( 'input', { type: 'search', class: 'wpsc-field', placeholder: t( 'search_msgs' ), 'aria-label': t( 'search_msgs' ) } );
		var results = el( 'div', { class: 'wpsc-search-results' } );
		input.addEventListener( 'input', function () {
			clearTimeout( timer );
			timer = setTimeout( function () {
				var q = input.value.trim();
				if ( q.length < 2 ) {
					results.textContent = '';
					return;
				}
				C.api( 'GET', 'conversations/' + cid + '/search', { q: q } ).then( function ( list ) {
					results.textContent = list.length ? '' : t( 'no_results' );
					list.forEach( function ( m ) {
						results.appendChild( el( 'button', { type: 'button', class: 'wpsc-search-item', onclick: function () {
							self.closeDialog();
							self.findAndJump( m.id );
						} }, [ el( 'span', { class: 'wpsc-search-meta', text: m.sender.name + ' · ' + new Date( m.created_at ).toLocaleString( cfg.locale ) } ), el( 'span', { class: 'wpsc-search-text', text: m.body || ( m.file ? m.file.name : '' ) } ) ] ) );
					} );
				} ).catch( function ( e ) {
					results.textContent = e.message;
				} );
			}, 300 );
		} );
		this.dialog( t( 'search_msgs' ), [ input, results ] );
		setTimeout( function () {
			input.focus();
		}, 50 );
	};

	View.prototype.mentionSetup = function () {
		var self = this;
		var box = el( 'div', { class: 'wpsc-mentions', role: 'listbox', hidden: true } );
		var cache = {};
		var state = null;
		var hide = function () {
			box.hidden = true;
			state = null;
		};
		var pick = function ( u ) {
			var v = self.input.value;
			var pos = self.input.selectionStart;
			var before = v.slice( 0, state.start ) + '@' + u.name + ' ';
			self.input.value = before + v.slice( pos );
			self.input.setSelectionRange( before.length, before.length );
			hide();
			self.input.focus();
		};
		var show = function ( list ) {
			box.textContent = '';
			state.list = list.slice( 0, 6 );
			state.list.forEach( function ( u, i ) {
				box.appendChild( el( 'button', { type: 'button', role: 'option', class: 'wpsc-mention' + ( i === 0 ? ' is-active' : '' ), onmousedown: function ( e ) {
					e.preventDefault();
					pick( u );
				} }, [ avatar( u.avatar ), el( 'span', { text: u.name } ) ] ) );
			} );
			box.hidden = ! state.list.length;
		};
		this.input.addEventListener( 'input', function () {
			var pos = self.input.selectionStart;
			var mm = /(^|\s)@([^\s@]{0,20}(?: [^\s@]{0,20})?)$/u.exec( self.input.value.slice( 0, pos ) );
			var cid = self.cid;
			if ( ! mm || ! cid ) {
				hide();
				return;
			}
			state = { start: pos - mm[ 2 ].length - 1, q: mm[ 2 ].toLowerCase(), list: [] };
			var go = function ( users ) {
				if ( ! state ) {
					return;
				}
				show( users.filter( function ( u ) {
					return u.id !== Store.me.id && u.name.toLowerCase().indexOf( state.q ) === 0;
				} ) );
			};
			if ( cache[ cid ] ) {
				go( cache[ cid ] );
			} else {
				C.api( 'GET', 'conversations/' + cid + '/participants' ).then( function ( users ) {
					cache[ cid ] = Array.isArray( users ) ? users : ( users && users.members ) || [];
					go( cache[ cid ] );
				} ).catch( hide );
			}
		} );
		this.input.addEventListener( 'blur', function () {
			setTimeout( hide, 150 );
		} );
		this.composer.addEventListener( 'keydown', function ( e ) {
			if ( ! state || box.hidden || ! state.list.length ) {
				return;
			}
			if ( e.key === 'Enter' || e.key === 'Tab' ) {
				e.preventDefault();
				e.stopPropagation();
				pick( state.list[ 0 ] );
			} else if ( e.key === 'Escape' ) {
				e.stopPropagation();
				hide();
			}
		}, true );
		this.composer.insertBefore( box, this.composer.firstChild );
	};

	View.prototype.setTyping = function ( names ) {
		this.typingNames = names || [];
		var c = Store.convs[ this.cid ];
		var direct = c && c.type === 'direct';
		this.typingEl.textContent = this.typingNames.length && ! direct ? t( 'typing_names', this.typingNames.slice( 0, 3 ).join( ', ' ) ) : '';
		this.typingEl.classList.toggle( 'is-active', this.typingNames.length > 0 && ! direct );
		if ( c ) {
			this.hSub.textContent = direct && this.typingNames.length ? t( 'typing' ) : direct ? ( c.peer && c.peer.online ? t( 'online' ) : t( 'offline' ) ) : t( 'members_n', c.members );
			this.hSub.classList.toggle( 'is-typing', direct && this.typingNames.length > 0 );
		}
	};

	View.prototype.renderBan = function () {
		var ban = Store.ban;
		if ( ban && ! ban.forever && ban.until_ts && ban.until_ts * 1000 <= Date.now() ) {
			Store.setBan( null );
			Store.poll( true );
			ban = null;
		}
		this.banBar.hidden = ! ban;
		this.composer.classList.toggle( 'is-banned', !! ban );
		this.input.disabled = !! ban;
		this.sendBtn.disabled = !! ban;
		if ( ban ) {
			var text = ban.forever ? t( 'banned_forever' ) : t( 'banned_left', C.duration( ban.until_ts - Date.now() / 1000 ) );
			this.banBar.textContent = '';
			this.banBar.appendChild( C.icon( 'lock', 16 ) );
			this.banBar.appendChild( el( 'span', { text: text + ( ban.reason ? ' — ' + ban.reason : '' ) } ) );
		}
	};

	/* ------------------------------------------------------------------ Messages */

	View.prototype.sig = function ( m ) {
		return [ m.id, m.tmp || 0, m.edited ? 1 : 0, m.deleted ? 1 : 0, m.failed ? 1 : 0, m.body.length, m.preview ? 1 : 0, m.reply ? ( m.reply.deleted ? 'd' : '' ) + m.reply.text : '', JSON.stringify( m.reactions || [] ) ].join( ':' );
	};

	View.prototype.renderMessages = function () {
		var self = this;
		var list = Store.msgs[ this.cid ] || [];
		var c = Store.convs[ this.cid ] || {};
		var stick = this.nearBottom() || this.feed.childNodes.length < 2;
		var nodes = this.nodes || ( this.nodes = {} );
		var fresh = {};
		var frag = document.createDocumentFragment();
		var lastDay = '';
		var prev = null;
		var placed = false;
		if ( ! this.hasMore[ this.cid ] && list.length && ! this.loading ) {
			frag.appendChild( el( 'div', { class: 'wpsc-start', text: t( 'start' ) } ) );
		}
		list.forEach( function ( m ) {
			var dayKey = new Date( m.created_at ).toDateString();
			if ( dayKey !== lastDay ) {
				lastDay = dayKey;
				frag.appendChild( el( 'div', { class: 'wpsc-day' }, el( 'span', { text: C.day( m.created_at ) } ) ) );
				prev = null;
			}
			if ( self.unreadFrom && ! placed && m.id > self.unreadFrom && m.sender.id !== Store.me.id ) {
				placed = true;
				self.unreadNode = self.unreadNode || el( 'div', { class: 'wpsc-unread-line' }, el( 'span', { text: t( 'unread' ) } ) );
				frag.appendChild( self.unreadNode );
			}
			var cont = prev && prev.type !== 'system' && m.type !== 'system' && prev.sender.id === m.sender.id && ( new Date( m.created_at ) - new Date( prev.created_at ) ) < 300000;
			var key = m.id > 0 ? 'i' + m.id : 't' + m.tmp;
			var sig = self.sig( m ) + ( cont ? ':c' : '' );
			var node = nodes[ key ];
			if ( ! node || node._sig !== sig ) {
				node = self.msgNode( m, c, cont );
				node._sig = sig;
			}
			fresh[ key ] = node;
			frag.appendChild( node );
			prev = m;
		} );
		if ( ! placed ) {
			this.unreadNode = null;
		}
		Object.keys( nodes ).forEach( function ( k ) {
			if ( fresh[ k ] !== nodes[ k ] ) {
				C.disposeStickers( nodes[ k ] );
			}
		} );
		this.nodes = fresh;
		var before = this.scroller.scrollHeight - this.scroller.scrollTop;
		this.feed.textContent = '';
		this.feed.appendChild( frag );
		this.renderStatuses();
		if ( this.keepFromBottom ) {
			this.scroller.scrollTop = this.scroller.scrollHeight - before;
			this.keepFromBottom = false;
		} else if ( stick ) {
			this.scrollBottom();
		} else {
			this.downBtn.hidden = false;
		}
		if ( this.isOpen() && this.nearBottom() ) {
			Store.read( this.cid );
		}
	};

	View.prototype.systemText = function ( m ) {
		var ev = m.event || {};
		var actor = m.sender.id === Store.me.id ? t( 'you' ) : m.sender.name;
		var key = 'ev_' + ev.action;
		return S_has( key ) ? t( key, actor, ev.target_name || '', ev.text || '' ) : ev.text || '';
	};

	function S_has( key ) {
		return Object.prototype.hasOwnProperty.call( cfg.i18n || {}, key );
	}

	View.prototype.msgNode = function ( m, c, cont ) {
		if ( m.type === 'system' ) {
			return el( 'div', { class: 'wpsc-system', 'data-id': m.id }, el( 'span', { text: this.systemText( m ) } ) );
		}
		var mine = m.sender.id === Store.me.id;
		var cls = 'wpsc-msg' + ( mine ? ' is-mine' : '' ) + ( cont ? ' is-cont' : '' ) + ( m.deleted ? ' is-deleted' : '' ) + ( m.pending ? ' is-pending' : '' ) + ( m.failed ? ' is-failed' : '' );
		var emo = ! m.deleted && ! m.file && ! m.sticker ? C.emojiOnly( m.body ) : 0;
		if ( emo ) {
			cls += ' is-emoji is-emoji-' + emo;
		}
		if ( m.sticker ) {
			cls += ' is-sticker';
		}
		if ( ! mine && Store.isBlocked( m.sender.id ) ) {
			cls += ' wpsc-hidden-msg';
		}
		var node = el( 'div', { class: cls, 'data-id': m.id > 0 ? m.id : '', 'data-tmp': m.tmp || '' } );
		if ( ! mine && c.type !== 'direct' ) {
			node.appendChild( cont ? el( 'span', { class: 'wpsc-avatar-gap' } ) : avatar( m.sender.avatar, '', false ) );
		}
		var bubble = el( 'div', { class: 'wpsc-bubble' } );
		if ( ! mine && c.type !== 'direct' && ! cont ) {
			bubble.appendChild( el( 'div', { class: 'wpsc-msg-name' }, [ m.sender.name, m.sender.mod ? el( 'span', { class: 'wpsc-mod-badge', text: t( 'moderator' ) } ) : null ] ) );
		}
		if ( ! mine && Store.isBlocked( m.sender.id ) ) {
			bubble.appendChild( el( 'div', { class: 'wpsc-blocked-note', text: t( 'hidden_message' ) } ) );
		}
		if ( m.deleted ) {
			bubble.appendChild( el( 'div', { class: 'wpsc-msg-text wpsc-deleted-text', text: t( 'deleted' ) } ) );
		} else {
			if ( m.reply ) {
				bubble.appendChild( el( 'button', { type: 'button', class: 'wpsc-quote', 'data-reply': m.reply.id, title: t( 'reply' ) }, [ el( 'strong', { text: m.reply.name } ), el( 'span', { text: m.reply.text } ) ] ) );
			}
			if ( m.sticker ) {
				var st = el( 'div' );
				C.renderSticker( st, m.sticker, motion() );
				bubble.appendChild( st );
			}
			if ( m.file ) {
				bubble.appendChild( this.fileNode( m.file ) );
			}
			if ( m.body ) {
				bubble.appendChild( el( 'div', { class: 'wpsc-msg-text', html: C.render( m.body ).replace( /(^|[\s>(])@([\p{L}\p{N}][\p{L}\p{N}._-]*)/gu, '$1<span class="wpsc-at">@$2</span>' ) } ) );
			}
			if ( m.preview ) {
				bubble.appendChild( this.previewNode( m.preview ) );
			}
			if ( m.mentions && m.mentions.indexOf( Store.me.id ) > -1 ) {
				node.classList.add( 'is-mention' );
			}
			if ( m.reactions && m.reactions.length ) {
				var self = this;
				bubble.appendChild( el( 'div', { class: 'wpsc-reacts' }, m.reactions.map( function ( r ) {
					return el( 'button', { type: 'button', class: 'wpsc-react' + ( r.me ? ' is-mine' : '' ), 'aria-pressed': r.me ? 'true' : 'false', onclick: function ( e ) {
						e.stopPropagation();
						self.react( m, r.e );
					} }, [ r.e, el( 'span', { text: String( r.n ) } ) ] );
				} ) ) );
			}
		}
		var meta = el( 'span', { class: 'wpsc-meta' }, [
			m.edited && ! m.deleted ? el( 'span', { class: 'wpsc-edited', text: t( 'edited' ) } ) : null,
			el( 'time', { datetime: m.created_at, title: new Date( m.created_at ).toLocaleString( cfg.locale ), text: C.time( m.created_at ) } ),
			mine ? el( 'span', { class: 'wpsc-status' } ) : null
		] );
		bubble.appendChild( meta );
		node.appendChild( bubble );
		if ( m.id > 0 ) {
			if ( ! m.deleted ) {
				node.appendChild( el( 'button', { type: 'button', class: 'wpsc-msg-reply', 'aria-label': t( 'reply' ), title: t( 'reply' ) }, C.icon( 'reply', 16 ) ) );
			}
			node.appendChild( el( 'button', { type: 'button', class: 'wpsc-msg-more', 'aria-label': t( 'chat_info' ), title: '…' }, C.icon( 'more', 16 ) ) );
		}
		return node;
	};

	View.prototype.fileNode = function ( f ) {
		if ( f.is_image ) {
			var ratio = f.width && f.height ? f.width / f.height : 0;
			var self = this;
			return el( 'a', { class: 'wpsc-image', href: f.url, target: '_blank', rel: 'noopener noreferrer', onclick: function ( e ) {
				if ( e.ctrlKey || e.metaKey || e.shiftKey || e.button > 0 ) {
					return;
				}
				e.preventDefault();
				self.openLightbox( f );
			} }, el( 'img', { src: f.thumb || f.url, alt: f.name, loading: 'lazy', width: f.width || null, height: f.height || null, style: ratio ? { 'aspect-ratio': String( ratio ) } : null } ) );
		}
		return el( 'a', { class: 'wpsc-file', href: f.url, target: '_blank', rel: 'noopener noreferrer', download: f.name }, [ C.icon( 'file', 28 ), el( 'span', { class: 'wpsc-file-info' }, [ el( 'span', { class: 'wpsc-file-name', text: f.name } ), el( 'span', { class: 'wpsc-file-size', text: C.size( f.size ) } ) ] ) ] );
	};

	View.prototype.previewNode = function ( p ) {
		var host = '';
		try {
			host = new URL( p.url ).hostname;
		} catch ( e ) {
			return null;
		}
		if ( ! /^https?:/i.test( p.url ) ) {
			return null;
		}
		var safeImg = p.image && /^https?:\/\//i.test( p.image ) ? p.image : '';
		return el( 'a', { class: 'wpsc-preview', href: p.url, target: '_blank', rel: 'noopener noreferrer' + ( ST.nofollow ? ' nofollow ugc' : '' ) }, [
			safeImg ? el( 'img', { src: safeImg, alt: '', loading: 'lazy', referrerpolicy: 'no-referrer', onerror: function ( e ) {
				e.target.remove();
			} } ) : null,
			el( 'span', { class: 'wpsc-preview-body' }, [
				el( 'span', { class: 'wpsc-preview-site', text: p.site_name || host } ),
				p.title ? el( 'span', { class: 'wpsc-preview-title', text: p.title } ) : null,
				p.description ? el( 'span', { class: 'wpsc-preview-desc', text: p.description } ) : null
			] )
		] );
	};

	View.prototype.renderStatuses = function () {
		var upto = this.readUpto || 0;
		var list = Store.msgs[ this.cid ] || [];
		var self = this;
		list.forEach( function ( m ) {
			if ( m.sender.id !== Store.me.id || m.type === 'system' ) {
				return;
			}
			var node = self.nodes[ m.id > 0 ? 'i' + m.id : 't' + m.tmp ];
			var s = node && node.querySelector( '.wpsc-status' );
			if ( ! s ) {
				return;
			}
			var state = m.failed ? 'failed' : m.pending ? 'pending' : m.id <= upto ? 'read' : 'sent';
			if ( s.getAttribute( 'data-s' ) === state ) {
				return;
			}
			s.setAttribute( 'data-s', state );
			s.textContent = '';
			s.title = state === 'read' ? t( 'read' ) : state === 'sent' ? t( 'sent' ) : state === 'failed' ? t( 'error' ) : t( 'uploading' );
			s.appendChild( state === 'pending' ? el( 'span', { class: 'wpsc-clock' } ) : state === 'failed' ? el( 'span', { text: '!' } ) : C.icon( state === 'read' ? 'checks' : 'check', 14 ) );
		} );
	};

	View.prototype.nearBottom = function () {
		var s = this.scroller;
		return s.scrollHeight - s.scrollTop - s.clientHeight < 80;
	};

	View.prototype.scrollBottom = function ( smooth ) {
		var s = this.scroller;
		if ( smooth && s.scrollTo && ! C.reducedMotion() ) {
			s.scrollTo( { top: s.scrollHeight, behavior: 'smooth' } );
		} else {
			s.scrollTop = s.scrollHeight;
		}
		this.downBtn.hidden = true;
	};

	View.prototype.scrollToUnread = function () {
		if ( this.unreadNode && this.unreadNode.parentNode ) {
			this.scroller.scrollTop = this.unreadNode.offsetTop - 40;
		} else {
			this.scrollBottom();
		}
		if ( this.isOpen() && this.nearBottom() ) {
			Store.read( this.cid );
		}
	};

	View.prototype.loadOlder = function () {
		var self = this;
		var cid = this.cid;
		var list = Store.msgs[ cid ];
		if ( ! cid || this.loading || ! list || ! list.length || ! this.hasMore[ cid ] ) {
			return;
		}
		var oldest = list.filter( function ( m ) {
			return m.id > 0;
		} )[ 0 ];
		if ( ! oldest ) {
			return;
		}
		this.loading = true;
		this.sentinel.textContent = t( 'load_more' );
		Store.history( cid, oldest.id ).then( function ( r ) {
			self.hasMore[ cid ] = r.has_more;
			self.loading = false;
			self.sentinel.textContent = '';
			if ( self.cid === cid ) {
				self.keepFromBottom = true;
				self.renderMessages();
			}
		} ).catch( function () {
			self.loading = false;
			self.sentinel.textContent = '';
		} );
	};

	/* ------------------------------------------------------------------ Composer */

	View.prototype.autosize = function () {
		var i = this.input;
		i.style.height = 'auto';
		i.style.height = Math.min( 160, i.scrollHeight ) + 'px';
	};

	View.prototype.wrap = function ( mark ) {
		var i = this.input;
		var a = i.selectionStart;
		var b = i.selectionEnd;
		var v = i.value;
		var sel = v.slice( a, b );
		if ( sel && v.slice( a - mark.length, a ) === mark && v.slice( b, b + mark.length ) === mark ) {
			i.value = v.slice( 0, a - mark.length ) + sel + v.slice( b + mark.length );
			i.setSelectionRange( a - mark.length, b - mark.length );
		} else {
			i.value = v.slice( 0, a ) + mark + sel + mark + v.slice( b );
			i.setSelectionRange( a + mark.length, b + mark.length );
		}
		i.focus();
		this.autosize();
	};

	View.prototype.insert = function ( text ) {
		var i = this.input;
		var a = i.selectionStart === undefined ? i.value.length : i.selectionStart;
		var b = i.selectionEnd === undefined ? a : i.selectionEnd;
		i.value = i.value.slice( 0, a ) + text + i.value.slice( b );
		i.setSelectionRange( a + text.length, a + text.length );
		i.focus();
		this.autosize();
	};

	View.prototype.submit = function () {
		var body = this.input.value.replace( /\s+$/, '' );
		if ( ! this.cid || Store.ban ) {
			return;
		}
		if ( ! body.trim() ) {
			return;
		}
		if ( ST.max_length > 0 && Array.from( body ).length > ST.max_length ) {
			this.showToast( t( 'too_long', ST.max_length ) );
			return;
		}
		if ( this.editing ) {
			this.saveEdit( body );
			return;
		}
		this.input.value = '';
		this.autosize();
		this.send( { body: body } );
	};

	View.prototype.send = function ( data, local ) {
		var self = this;
		var cid = this.cid;
		var tmp = Date.now() + Math.random();
		var reply = null;
		if ( this.replyTo && +this.replyTo.conversation_id === +cid ) {
			data.reply_to = this.replyTo.id;
			reply = { id: this.replyTo.id, name: this.replyTo.sender.name, text: excerpt( this.replyTo ), deleted: false };
		}
		this.stopReply();
		var draft = {
			id: 0,
			tmp: tmp,
			conversation_id: cid,
			sender: { id: Store.me.id, name: Store.me.name, avatar: Store.me.avatar },
			type: data.sticker ? 'sticker' : data.file_id ? 'file' : 'text',
			body: data.body || '',
			file: local && local.file || null,
			sticker: data.sticker ? { id: data.sticker, url: cfg.assets + 'stickers/' + data.sticker + '.json' } : null,
			preview: null,
			reply: reply,
			created_at: new Date().toISOString(),
			edited: false,
			deleted: false,
			pending: true
		};
		Store.merge( cid, [ draft ] );
		this.scrollBottom();
		data.conversation_id = cid;
		C.api( 'POST', 'messages', data ).then( function ( m ) {
			var arr = Store.msgs[ cid ] || [];
			for ( var i = arr.length - 1; i >= 0; i-- ) {
				if ( arr[ i ].tmp === tmp ) {
					arr.splice( i, 1 );
				}
			}
			Store.merge( cid, [ m ] );
			Store.poll( true );
		} ).catch( function ( e ) {
			draft.pending = false;
			draft.failed = true;
			Store.merge( cid, [ draft ] );
			if ( e.data && e.data.ban ) {
				Store.setBan( e.data.ban );
			}
			if ( e.code === 'wpsitechat_banned' ) {
				Store.poll( true );
			}
			self.showToast( e.message );
			if ( draft.body && ! self.input.value ) {
				self.input.value = draft.body;
				self.autosize();
			}
			setTimeout( function () {
				var list = Store.msgs[ cid ] || [];
				Store.msgs[ cid ] = list.filter( function ( m ) {
					return m.tmp !== tmp;
				} );
				if ( self.cid === cid ) {
					self.renderMessages();
				}
			}, 4000 );
		} );
	};

	View.prototype.validFile = function ( file ) {
		var ext = ( file.name.split( '.' ).pop() || '' ).toLowerCase();
		if ( ST.max_file_mb > 0 && file.size > ST.max_file_mb * 1048576 ) {
			this.showToast( t( 'file_too_big', ST.max_file_mb ) );
			return false;
		}
		if ( ( ST.file_types || [] ).length && ST.file_types.indexOf( ext ) < 0 ) {
			this.showToast( t( 'file_type' ) );
			return false;
		}
		return true;
	};

	View.prototype.sendFile = function ( file ) {
		var self = this;
		var cid = this.cid;
		if ( ! cid || Store.ban || ! this.validFile( file ) ) {
			return;
		}
		if ( ! this.editing && ST.max_length > 0 && Array.from( this.input.value.trim() ).length > ST.max_length ) {
			this.showToast( t( 'too_long', ST.max_length ) );
			return;
		}
		var bar = el( 'span', { class: 'wpsc-progress' }, el( 'span' ) );
		this.uploadBar.textContent = '';
		this.uploadBar.appendChild( el( 'span', { class: 'wpsc-upload-name', text: t( 'uploading' ) + ' ' + file.name } ) );
		this.uploadBar.appendChild( bar );
		this.uploadBar.hidden = false;
		C.upload( file, cid, function ( p ) {
			bar.firstChild.style.width = Math.round( p * 100 ) + '%';
		} ).then( function ( f ) {
			self.uploadBar.hidden = true;
			var body = self.input.value.trim();
			if ( self.editing ) {
				body = '';
			} else {
				self.input.value = '';
				self.autosize();
			}
			if ( self.cid === cid ) {
				self.send( { file_id: f.id, body: body }, { file: f } );
			}
		} ).catch( function ( e ) {
			self.uploadBar.hidden = true;
			self.showToast( e.message );
		} );
	};

	View.prototype.canEdit = function ( m ) {
		return m.id > 0 && ! m.deleted && m.type === 'text' && m.sender.id === Store.me.id && ( ! ST.edit_minutes || Date.now() - new Date( m.created_at ) < ST.edit_minutes * 60000 );
	};

	View.prototype.startReply = function ( m ) {
		if ( ! m || m.id <= 0 || m.deleted || Store.ban ) {
			return;
		}
		if ( this.editing ) {
			this.stopEdit();
		}
		this.replyTo = m;
		this.replyText.textContent = '';
		this.replyText.appendChild( el( 'strong', { text: t( 'replying_to', m.sender.name ) } ) );
		this.replyText.appendChild( el( 'span', { text: excerpt( m ) } ) );
		this.replyBar.hidden = false;
		this.input.focus();
	};

	View.prototype.stopReply = function () {
		this.replyTo = null;
		if ( this.replyBar ) {
			this.replyBar.hidden = true;
		}
	};

	View.prototype.jumpTo = function ( id ) {
		var node = this.nodes && this.nodes[ 'i' + id ];
		if ( ! node ) {
			this.showToast( t( 'reply_missing' ) );
			return;
		}
		var sr = this.scroller.getBoundingClientRect();
		var nr = node.getBoundingClientRect();
		this.scroller.scrollTop += nr.top - sr.top - ( sr.height - nr.height ) / 2;
		node.classList.remove( 'is-flash' );
		void node.offsetWidth;
		node.classList.add( 'is-flash' );
		setTimeout( function () {
			node.classList.remove( 'is-flash' );
		}, 1600 );
	};

	View.prototype.toggleFullscreen = function ( on ) {
		on = on === undefined ? ! this.root.classList.contains( 'wpsc-fs' ) : !! on;
		this.root.classList.toggle( 'wpsc-fs', on );
		document.documentElement.classList.toggle( 'wpsc-fs-open', on );
		this.fsBtns.forEach( function ( b ) {
			var label = t( on ? 'exit_fullscreen' : 'fullscreen' );
			b.textContent = '';
			b.appendChild( C.icon( on ? 'collapse' : 'expand' ) );
			b.setAttribute( 'aria-label', label );
			b.title = label;
		} );
		var fsEl = document.fullscreenElement || document.webkitFullscreenElement;
		var panel = this.panel;
		if ( on && ! fsEl ) {
			var req = panel.requestFullscreen || panel.webkitRequestFullscreen;
			if ( req ) {
				try {
					var pr = req.call( panel );
					if ( pr && pr.catch ) {
						pr.catch( function () {} );
					}
				} catch ( err ) {}
			}
		} else if ( ! on && fsEl === panel ) {
			var exit = document.exitFullscreen || document.webkitExitFullscreen;
			if ( exit ) {
				var px = exit.call( document );
				if ( px && px.catch ) {
					px.catch( function () {} );
				}
			}
		}
		this.scrollBottom();
	};

	View.prototype.startEdit = function ( m ) {
		this.stopReply();
		this.editing = m;
		this.editBar.hidden = false;
		this.composer.classList.add( 'is-editing' );
		this.input.value = m.body;
		this.autosize();
		this.input.focus();
		this.input.setSelectionRange( this.input.value.length, this.input.value.length );
	};

	View.prototype.stopEdit = function () {
		this.editing = null;
		this.editBar.hidden = true;
		this.composer.classList.remove( 'is-editing' );
		this.input.value = '';
		this.autosize();
	};

	View.prototype.saveEdit = function ( body ) {
		var self = this;
		var m = this.editing;
		var cid = this.cid;
		this.stopEdit();
		if ( body === m.body ) {
			return;
		}
		C.api( 'POST', 'messages/' + m.id, { body: body } ).then( function ( r ) {
			Store.merge( cid, [ r ] );
		} ).catch( function ( e ) {
			self.showToast( e.message );
			if ( self.cid === cid && ! self.editing && ! self.input.value ) {
				self.startEdit( m );
				self.input.value = body;
				self.autosize();
			}
		} );
	};

	View.prototype.togglePicker = function ( kind, anchor ) {
		var self = this;
		if ( ! this.popover.hidden && this.pickerKind === kind ) {
			this.popover.hidden = true;
			return;
		}
		this.pickerKind = kind;
		this.popover.textContent = '';
		if ( kind === 'emoji' ) {
			if ( ! this.emojiPicker ) {
				var saveTimer = 0;
				this.emojiPicker = new C.EmojiPicker( {
					recent: Store.prefs.recent_emoji || [],
					onPick: function ( e ) {
						self.insert( e );
					},
					onRecent: function ( list ) {
						Store.prefs.recent_emoji = list;
						clearTimeout( saveTimer );
						saveTimer = setTimeout( function () {
							C.api( 'POST', 'me', { recent_emoji: list } ).catch( function () {} );
						}, 1500 );
					}
				} );
			} else {
				this.emojiPicker.recent = Store.prefs.recent_emoji || this.emojiPicker.recent;
				this.emojiPicker.search.value = '';
				this.emojiPicker.draw();
			}
			this.popover.appendChild( this.emojiPicker.node );
			this.popover.hidden = false;
			this.emojiPicker.search.focus( { preventScroll: true } );
		} else {
			if ( ! this.stickerPicker ) {
				this.stickerPicker = new C.StickerPicker( {
					animate: motion(),
					onPick: function ( id ) {
						self.popover.hidden = true;
						if ( ! Store.ban && self.cid ) {
							self.send( { sticker: id } );
						}
					}
				} );
			}
			this.popover.appendChild( this.stickerPicker.node );
			this.popover.hidden = false;
		}
		anchor.setAttribute( 'aria-expanded', 'true' );
	};

	/* ------------------------------------------------------------------ Menus & dialogs */

	View.prototype.findMsg = function ( node ) {
		var id = parseInt( node.getAttribute( 'data-id' ) || '0', 10 );
		return ( Store.msgs[ this.cid ] || [] ).filter( function ( m ) {
			return m.id === id;
		} )[ 0 ];
	};

	View.prototype.messageMenu = function ( node, anchor ) {
		var self = this;
		var m = node && this.findMsg( node );
		if ( ! m ) {
			return;
		}
		this.closeMenu();
		var mine = m.sender.id === Store.me.id;
		var c = Store.convs[ this.cid ] || {};
		var items = [];
		if ( ! m.deleted && m.type !== 'system' && ! Store.ban ) {
			items.push( [ t( 'reply' ), function () {
				self.startReply( m );
			} ] );
		}
		if ( ! m.deleted && m.body ) {
			items.push( [ t( 'copy' ), function () {
				if ( navigator.clipboard ) {
					navigator.clipboard.writeText( m.body ).catch( function () {} );
				}
			} ] );
		}
		if ( this.canEdit( m ) && ! Store.ban ) {
			items.push( [ t( 'edit' ), function () {
				self.startEdit( m );
			} ] );
		}
		if ( ! m.deleted && ( mine || Store.me.is_moderator ) ) {
			items.push( [ t( 'delete' ), function () {
				if ( window.confirm( t( 'confirm_delete' ) ) ) {
					C.api( 'DELETE', 'messages/' + m.id ).then( function ( r ) {
						Store.merge( self.cid, [ r ] );
					} ).catch( function ( e ) {
						self.showToast( e.message );
					} );
				}
			}, 'danger' ] );
		}
		if ( ! mine && ! m.deleted ) {
			items.push( [ t( 'report' ), function () {
				self.reportDialog( m );
			} ] );
		}
		if ( ! mine && m.sender.id ) {
			if ( c.type !== 'direct' ) {
				items.push( [ t( 'write_direct' ), function () {
					self.openDirect( m.sender.id );
				} ] );
			}
			var blocked = Store.isBlocked( m.sender.id );
			items.push( [ blocked ? t( 'unblock_user' ) : t( 'block_user' ), function () {
				self.toggleBlock( m.sender.id );
			} ] );
		}
		if ( ! mine && Store.me.is_moderator && m.sender.id && ! m.sender.mod ) {
			items.push( [ t( 'mute' ) + ' …', function () {
				self.muteDialog( m.sender );
			}, 'danger' ] );
			items.push( [ t( 'reset_nick' ), function () {
				self.resetProfile( m.sender, 'nick' );
			}, 'danger' ] );
			items.push( [ t( 'reset_avatar' ), function () {
				self.resetProfile( m.sender, 'avatar' );
			}, 'danger' ] );
		}
		if ( ! m.deleted && m.type !== 'system' && m.id > 0 && c.can_pin ) {
			var pinned = c.pin && c.pin.id === m.id;
			items.push( [ t( pinned ? 'unpin_msg' : 'pin_msg' ), function () {
				self.pin( pinned ? 0 : m.id );
			} ] );
		}
		if ( ! items.length && ( m.deleted || m.type === 'system' || m.id <= 0 || Store.ban ) ) {
			return;
		}
		var menu = el( 'div', { class: 'wpsc-menu', role: 'menu' } );
		if ( ! m.deleted && m.type !== 'system' && m.id > 0 && ! Store.ban ) {
			menu.appendChild( el( 'div', { class: 'wpsc-react-pick', role: 'group', 'aria-label': t( 'react' ) }, [ '👍', '❤️', '😂', '😮', '😢', '🔥' ].map( function ( e ) {
				return el( 'button', { type: 'button', class: 'wpsc-react-opt', text: e, onclick: function ( ev ) {
					ev.stopPropagation();
					self.closeMenu();
					self.react( m, e );
				} } );
			} ) ) );
		}
		items.forEach( function ( it ) {
			menu.appendChild( el( 'button', { type: 'button', role: 'menuitem', class: 'wpsc-menu-item' + ( it[ 2 ] ? ' is-' + it[ 2 ] : '' ), text: it[ 0 ], onclick: function ( e ) {
				e.stopPropagation();
				self.closeMenu();
				it[ 1 ]();
			} } ) );
		} );
		this.panel.appendChild( menu );
		var pr = this.panel.getBoundingClientRect();
		var ar = anchor.getBoundingClientRect();
		var mw = menu.offsetWidth;
		var mh = menu.offsetHeight;
		var left = Math.min( pr.width - mw - 8, Math.max( 8, ar.left - pr.left - ( mine ? mw - ar.width : 0 ) ) );
		var top = ar.bottom - pr.top + 4;
		if ( top + mh > pr.height - 8 ) {
			top = Math.max( 8, ar.top - pr.top - mh - 4 );
		}
		menu.style.left = left + 'px';
		menu.style.top = top + 'px';
		this.menu = menu;
		setTimeout( function () {
			var first = menu.querySelector( 'button' );
			if ( first ) {
				first.focus();
			}
		}, 0 );
	};

	View.prototype.closeMenu = function () {
		if ( this.menu ) {
			this.menu.remove();
			this.menu = null;
		}
	};

	View.prototype.dialog = function ( title, body, actions ) {
		var self = this;
		this.closeMenu();
		this.overlay.textContent = '';
		var box = el( 'div', { class: 'wpsc-dialog', role: 'dialog', 'aria-modal': 'true', 'aria-label': title } );
		box.appendChild( el( 'div', { class: 'wpsc-dialog-head' }, [ el( 'strong', { text: title } ), btn( 'close', t( 'close' ), function () {
			self.closeDialog();
		} ) ] ) );
		var content = el( 'div', { class: 'wpsc-dialog-body' }, body );
		box.appendChild( content );
		if ( actions && actions.length ) {
			box.appendChild( el( 'div', { class: 'wpsc-dialog-actions' }, actions ) );
		}
		this.overlay.appendChild( box );
		this.overlay.hidden = false;
		this.overlay.onclick = function ( e ) {
			if ( e.target === self.overlay ) {
				self.closeDialog();
			}
		};
		this.lastFocus = document.activeElement;
		setTimeout( function () {
			var f = box.querySelector( 'input:not([type=hidden]),select,textarea,.wpsc-dialog-body button' );
			( f || box.querySelector( 'button' ) ).focus();
		}, 0 );
		return content;
	};

	View.prototype.closeDialog = function () {
		this.overlay.hidden = true;
		this.overlay.textContent = '';
		if ( this.lastFocus && this.lastFocus.focus && this.panel.contains( this.lastFocus ) ) {
			this.lastFocus.focus( { preventScroll: true } );
		}
	};

	View.prototype.showToast = function ( text ) {
		var self = this;
		this.toast.textContent = text;
		this.toast.hidden = false;
		clearTimeout( this.toastTimer );
		this.toastTimer = setTimeout( function () {
			self.toast.hidden = true;
		}, 4500 );
	};

	function button( label, onclick, cls ) {
		return el( 'button', { type: 'button', class: 'wpsc-button' + ( cls ? ' ' + cls : '' ), text: label, onclick: onclick } );
	}

	View.prototype.toggleBlock = function ( uid ) {
		var self = this;
		var blocked = Store.isBlocked( uid );
		if ( ! blocked && ! window.confirm( t( 'confirm_block' ) ) ) {
			return;
		}
		( blocked ? C.api( 'DELETE', 'blocks/' + uid ) : C.api( 'POST', 'blocks', { user_id: uid } ) ).then( function () {
			return C.api( 'GET', 'me' );
		} ).then( function ( me ) {
			Store.me = me;
			Store.since = 0;
			Store.convs = {};
			Store.poll( true );
			self.nodes = {};
			self.renderMessages();
			self.renderHead();
		} ).catch( function ( e ) {
			self.showToast( e.message );
		} );
	};

	View.prototype.muteDialog = function ( user ) {
		var self = this;
		var reason = el( 'input', { type: 'text', class: 'wpsc-field', maxlength: '200', placeholder: t( 'mute_reason' ) } );
		var mk = function ( d, label ) {
			return button( label, function () {
				C.api( 'POST', 'bans', { user_id: user.id, duration: d, reason: reason.value } ).then( function () {
					self.closeDialog();
					self.showToast( t( 'muted_done' ) );
				} ).catch( function ( e ) {
					self.showToast( e.message );
				} );
			}, 'is-danger' );
		};
		this.dialog( t( 'mute' ) + ': ' + user.name, [ el( 'label', { class: 'wpsc-label', text: t( 'mute_reason' ) } ), reason ], [ mk( '10min', t( 'mute_10' ) ), mk( '60min', t( 'mute_60' ) ), mk( 'forever', t( 'mute_forever' ) ) ] );
	};

	View.prototype.reportDialog = function ( m ) {
		var self = this;
		var other = el( 'textarea', { class: 'wpsc-field', rows: '2', maxlength: '500', placeholder: t( 'other_reason' ) } );
		var name = 'wpsc-r-' + Date.now();
		var opts = ( t( 'reasons' ) || [] ).map( function ( r, i ) {
			return el( 'label', { class: 'wpsc-radio' }, [ el( 'input', { type: 'radio', name: name, value: r, checked: i === 0 } ), ' ' + r ] );
		} );
		this.dialog( t( 'report' ), [ el( 'p', { text: t( 'report_reason' ) } ) ].concat( opts ).concat( [ other ] ), [
			button( t( 'cancel' ), function () {
				self.closeDialog();
			} ),
			button( t( 'report' ), function () {
				var checked = self.overlay.querySelector( 'input[name="' + name + '"]:checked' );
				var reason = other.value.trim() || ( checked ? checked.value : '' );
				C.api( 'POST', 'messages/' + m.id + '/report', { reason: reason } ).then( function () {
					self.closeDialog();
					self.showToast( t( 'report_sent' ) );
				} ).catch( function ( e ) {
					self.showToast( e.message );
				} );
			}, 'is-primary' )
		] );
	};

	View.prototype.settingsDialog = function () {
		var self = this;
		var p = Store.prefs;
		var names = t( 'themes' );
		var parts = [];
		var pr = Store.me && Store.me.profile;
		if ( pr && ( pr.nick || pr.avatar ) ) {
			parts.push( this.profileBox() );
		}
		if ( ! ST.lock_theme ) {
			var grid = el( 'div', { class: 'wpsc-theme-grid', role: 'radiogroup', 'aria-label': t( 'theme' ) } );
			( ST.themes || [] ).forEach( function ( th ) {
				grid.appendChild( el( 'button', { type: 'button', role: 'radio', 'aria-checked': p.theme === th ? 'true' : 'false', class: 'wpsc-theme-swatch wpsc-swatch-' + th + ( p.theme === th ? ' is-active' : '' ), onclick: function () {
					Store.savePrefs( { theme: th } ).catch( function ( e ) {
						self.showToast( e.message );
					} );
					grid.querySelectorAll( 'button' ).forEach( function ( b ) {
						b.classList.toggle( 'is-active', b === this );
						b.setAttribute( 'aria-checked', b === this ? 'true' : 'false' );
					}, this );
				} }, [ el( 'span', { class: 'wpsc-swatch-preview' } ), el( 'span', { class: 'wpsc-swatch-name', text: names[ th ] + ( ( ST.animated || [] ).indexOf( th ) > -1 ? ' ✦' : '' ) } ) ] ) );
			} );
			parts.push( el( 'div', { class: 'wpsc-label', text: t( 'theme' ) } ), grid );
		}
		var toggle = function ( key, label, onOn ) {
			var input = el( 'input', { type: 'checkbox', checked: key === 'animations' ? motion() : !! p[ key ] } );
			input.addEventListener( 'change', function () {
				var v = input.checked;
				var go = function () {
					var data = {};
					data[ key ] = v;
					Store.savePrefs( data ).catch( function ( e ) {
						self.showToast( e.message );
					} );
				};
				if ( v && onOn ) {
					onOn( function ( ok ) {
						if ( ok ) {
							go();
						} else {
							input.checked = false;
						}
					} );
				} else {
					go();
				}
			} );
			return el( 'label', { class: 'wpsc-switch' }, [ input, el( 'span', { text: label } ) ] );
		};
		parts.push( toggle( 'sound', t( 'sound' ), function ( done ) {
			C.beep();
			done( true );
		} ) );
		if ( ! ST.disable_animations ) {
			parts.push( toggle( 'animations', t( 'animations' ) ) );
		}
		if ( window.Notification ) {
			parts.push( toggle( 'notifications', t( 'browser_notify' ), function ( done ) {
				if ( Notification.permission === 'granted' ) {
					done( true );
				} else if ( Notification.permission === 'denied' ) {
					done( false );
				} else {
					Notification.requestPermission().then( function ( r ) {
						done( r === 'granted' );
					} );
				}
			} ) );
		}
		parts.push( toggle( 'email', t( 'email_notify' ) ) );
		var blockedBox = el( 'div', { class: 'wpsc-blocked-list', text: '…' } );
		parts.push( el( 'div', { class: 'wpsc-label', text: t( 'blocked_users' ) } ), blockedBox );
		if ( C.cfg.app && C.cfg.logout ) {
			parts.push( button( t( 'logout' ), function () {
				window.location.href = C.cfg.logout;
			} ) );
		}
		this.dialog( t( 'settings' ), parts );
		C.api( 'GET', 'blocks' ).then( function ( users ) {
			blockedBox.textContent = users.length ? '' : t( 'no_blocked' );
			users.forEach( function ( u ) {
				blockedBox.appendChild( el( 'div', { class: 'wpsc-member' }, [ avatar( u.avatar ), el( 'span', { class: 'wpsc-member-name', text: u.name } ), button( t( 'unblock_user' ), function () {
					self.closeDialog();
					self.toggleBlock( u.id );
				} ) ] ) );
			} );
		} ).catch( function () {
			blockedBox.textContent = '';
		} );
	};

	View.prototype.profileBox = function () {
		var self = this;
		var box = el( 'div', { class: 'wpsc-profile' } );
		var when = function ( ts ) {
			return t( 'next_change', new Date( ts * 1000 ).toLocaleString() );
		};
		var fail = function ( e ) {
			self.showToast( e.message );
		};
		var done = function ( me ) {
			Store.me = me;
			Store.emit( 'convs' );
			draw();
		};
		var draw = function () {
			var pr = Store.me.profile;
			box.textContent = '';
			box.appendChild( el( 'div', { class: 'wpsc-label', text: t( 'profile' ) } ) );
			if ( pr.avatar ) {
				var input = el( 'input', { type: 'file', accept: 'image/png,image/jpeg,image/gif,image/webp', hidden: true } );
				input.addEventListener( 'change', function () {
					if ( input.files[ 0 ] ) {
						C.upload( input.files[ 0 ], 0, null, 'me/avatar' ).then( done ).catch( fail );
					}
				} );
				var change = button( t( 'change_avatar' ), function () {
					input.click();
				} );
				change.disabled = !! pr.next_avatar;
				var row = [ el( 'img', { class: 'wpsc-group-avatar', src: Store.me.avatar, alt: '' } ), input, change ];
				if ( pr.custom_avatar ) {
					row.push( button( t( 'remove_avatar' ), function () {
						C.api( 'DELETE', 'me/avatar' ).then( done ).catch( fail );
					} ) );
				}
				box.appendChild( el( 'div', { class: 'wpsc-avatar-input' }, row ) );
				if ( pr.next_avatar ) {
					box.appendChild( el( 'div', { class: 'wpsc-muted', text: when( pr.next_avatar ) } ) );
				}
			}
			if ( pr.nick ) {
				var nick = el( 'input', { type: 'text', class: 'wpsc-field', maxlength: '32', minlength: '2', value: Store.me.name, 'aria-label': t( 'nickname' ), disabled: !! pr.next_nick } );
				var save = button( t( 'save' ), function () {
					C.api( 'POST', 'me', { name: nick.value } ).then( function ( me ) {
						done( me );
						self.showToast( t( 'saved' ) );
					} ).catch( fail );
				}, 'is-primary' );
				save.disabled = !! pr.next_nick;
				box.appendChild( el( 'label', { class: 'wpsc-label', text: t( 'nickname' ) } ) );
				box.appendChild( el( 'div', { class: 'wpsc-profile-nick' }, [ nick, save ] ) );
				if ( pr.next_nick ) {
					box.appendChild( el( 'div', { class: 'wpsc-muted', text: when( pr.next_nick ) } ) );
				}
			}
		};
		draw();
		return box;
	};

	View.prototype.resetProfile = function ( user, what ) {
		var self = this;
		if ( ! window.confirm( t( what === 'nick' ? 'reset_nick' : 'reset_avatar' ) + ': ' + user.name + '?' ) ) {
			return;
		}
		C.api( 'POST', 'users/' + user.id + '/reset', { what: what } ).then( function () {
			self.showToast( t( 'saved' ) );
		} ).catch( function ( e ) {
			self.showToast( e.message );
		} );
	};

	View.prototype.userPicker = function ( selected, exclude ) {
		var box = el( 'div', { class: 'wpsc-user-picker' } );
		var input = el( 'input', { type: 'search', class: 'wpsc-field', placeholder: t( 'search' ) } );
		var chips = el( 'div', { class: 'wpsc-chips' } );
		var results = el( 'div', { class: 'wpsc-user-results' } );
		var timer = 0;
		var drawChips = function () {
			chips.textContent = '';
			Object.keys( selected ).forEach( function ( id ) {
				chips.appendChild( el( 'button', { type: 'button', class: 'wpsc-chip', title: t( 'remove' ), onclick: function () {
					delete selected[ id ];
					drawChips();
					run();
				} }, [ selected[ id ].name, ' ×' ] ) );
			} );
		};
		var run = function () {
			C.api( 'GET', 'users', { search: input.value.trim() } ).then( function ( users ) {
				results.textContent = '';
				users.filter( function ( u ) {
					return ( exclude || [] ).indexOf( u.id ) < 0;
				} ).forEach( function ( u ) {
					var cb = el( 'input', { type: 'checkbox', checked: !! selected[ u.id ] } );
					cb.addEventListener( 'change', function () {
						if ( cb.checked ) {
							selected[ u.id ] = u;
						} else {
							delete selected[ u.id ];
						}
						drawChips();
					} );
					results.appendChild( el( 'label', { class: 'wpsc-member' }, [ cb, avatar( u.avatar, '', u.online ), el( 'span', { class: 'wpsc-member-name', text: u.name } ) ] ) );
				} );
				if ( ! results.childNodes.length ) {
					results.textContent = t( 'nothing_found' );
				}
			} ).catch( function () {} );
		};
		input.addEventListener( 'input', function () {
			clearTimeout( timer );
			timer = setTimeout( run, 300 );
		} );
		run();
		box.appendChild( input );
		box.appendChild( chips );
		box.appendChild( results );
		return box;
	};

	View.prototype.avatarInput = function ( state ) {
		var self = this;
		var img = el( 'img', { alt: '', class: 'wpsc-group-avatar', hidden: true } );
		var input = el( 'input', { type: 'file', accept: 'image/png,image/jpeg,image/gif,image/webp', hidden: true } );
		input.addEventListener( 'change', function () {
			var f = input.files[ 0 ];
			if ( ! f || ! self.validFile( f ) ) {
				return;
			}
			C.upload( f, 0 ).then( function ( r ) {
				state.avatar_file = r.id;
				img.src = r.url;
				img.hidden = false;
			} ).catch( function ( e ) {
				self.showToast( e.message );
			} );
		} );
		return el( 'div', { class: 'wpsc-avatar-input' }, [ img, input, button( t( 'group_avatar' ), function () {
			input.click();
		} ) ] );
	};

	View.prototype.groupDialog = function () {
		var self = this;
		var title = el( 'input', { type: 'text', class: 'wpsc-field', maxlength: '100', placeholder: t( 'group_name' ) } );
		var selected = {};
		var state = {};
		this.dialog( t( 'new_group' ), [ el( 'label', { class: 'wpsc-label', text: t( 'group_name' ) } ), title, this.avatarInput( state ), el( 'div', { class: 'wpsc-label', text: t( 'add_members' ) } ), this.userPicker( selected ) ], [
			button( t( 'cancel' ), function () {
				self.closeDialog();
			} ),
			button( t( 'create' ), function () {
				C.api( 'POST', 'conversations', { type: 'group', title: title.value, members: Object.keys( selected ).map( Number ), avatar_file: state.avatar_file || 0 } ).then( function ( c ) {
					Store.convs[ c.id ] = c;
					self.closeDialog();
					Store.emit( 'convs' );
					self.openConv( c.id );
				} ).catch( function ( e ) {
					self.showToast( e.message );
				} );
			}, 'is-primary' )
		] );
	};

	View.prototype.infoDialog = function () {
		var self = this;
		var cid = this.cid;
		var c = Store.convs[ cid ];
		if ( ! c ) {
			return;
		}
		var body = this.dialog( c.title, [ el( 'div', { class: 'wpsc-loading', text: '…' } ) ] );
		C.api( 'GET', 'conversations/' + cid ).then( function ( info ) {
			body.textContent = '';
			body.appendChild( el( 'div', { class: 'wpsc-info-head' }, [ avatar( info.avatar ), el( 'div', {}, [ el( 'strong', { text: info.title } ), el( 'div', { class: 'wpsc-muted', text: info.type === 'direct' ? ( info.peer && info.peer.online ? t( 'online' ) : t( 'offline' ) ) : t( 'members_n', info.members ) } ) ] ) ] ) );
			if ( info.type === 'global' ) {
				body.appendChild( el( 'p', { class: 'wpsc-muted', text: t( 'global_hint' ) } ) );
				return;
			}
			if ( info.type === 'direct' ) {
				var blocked = info.peer && Store.isBlocked( info.peer.id );
				body.appendChild( button( blocked ? t( 'unblock_user' ) : t( 'block_user' ), function () {
					self.closeDialog();
					self.toggleBlock( info.peer.id );
				}, blocked ? '' : 'is-danger' ) );
				return;
			}
			if ( info.manage ) {
				var title = el( 'input', { type: 'text', class: 'wpsc-field', maxlength: '100', value: info.title } );
				var state = {};
				body.appendChild( el( 'div', { class: 'wpsc-row' }, [ title, button( t( 'save' ), function () {
					var data = { title: title.value };
					if ( state.avatar_file ) {
						data.avatar_file = state.avatar_file;
					}
					C.api( 'POST', 'conversations/' + cid, data ).then( function ( r ) {
						Store.convs[ cid ] = r;
						Store.emit( 'convs' );
						self.closeDialog();
					} ).catch( function ( e ) {
						self.showToast( e.message );
					} );
				}, 'is-primary' ) ] ) );
				body.appendChild( self.avatarInput( state ) );
			}
			body.appendChild( el( 'div', { class: 'wpsc-label', text: t( 'members' ) } ) );
			var ids = [];
			( info.members_list || [] ).forEach( function ( u ) {
				ids.push( u.id );
				body.appendChild( el( 'div', { class: 'wpsc-member' }, [
					avatar( u.avatar, '', u.online ),
					el( 'span', { class: 'wpsc-member-name', text: u.name } ),
					u.role === 'admin' ? el( 'span', { class: 'wpsc-role', text: t( 'admin' ) } ) : null,
					info.manage && u.id !== Store.me.id ? button( t( 'remove' ), function () {
						C.api( 'DELETE', 'conversations/' + cid + '/participants/' + u.id ).then( function () {
							self.infoDialog();
						} ).catch( function ( e ) {
							self.showToast( e.message );
						} );
					} ) : null
				] ) );
			} );
			if ( info.manage ) {
				var selected = {};
				body.appendChild( el( 'div', { class: 'wpsc-label', text: t( 'add_members' ) } ) );
				body.appendChild( self.userPicker( selected, ids ) );
				body.appendChild( button( t( 'add_members' ), function () {
					var list = Object.keys( selected ).map( Number );
					if ( ! list.length ) {
						return;
					}
					C.api( 'POST', 'conversations/' + cid + '/participants', { user_ids: list } ).then( function () {
						self.infoDialog();
						Store.poll( true );
					} ).catch( function ( e ) {
						self.showToast( e.message );
					} );
				}, 'is-primary' ) );
			}
			var actions = el( 'div', { class: 'wpsc-dialog-actions' } );
			actions.appendChild( button( t( 'leave' ), function () {
				if ( window.confirm( t( 'confirm_leave' ) ) ) {
					C.api( 'DELETE', 'conversations/' + cid + '/participants/' + Store.me.id ).then( function () {
						delete Store.convs[ cid ];
						self.closeDialog();
						self.closeConv();
						Store.emit( 'convs' );
					} ).catch( function ( e ) {
						self.showToast( e.message );
					} );
				}
			}, 'is-danger' ) );
			if ( info.owner === Store.me.id || Store.me.is_admin ) {
				actions.appendChild( button( t( 'delete_chat' ), function () {
					if ( window.confirm( t( 'confirm_delete_chat' ) ) ) {
						C.api( 'DELETE', 'conversations/' + cid ).then( function () {
							delete Store.convs[ cid ];
							self.closeDialog();
							self.closeConv();
							Store.emit( 'convs' );
						} ).catch( function ( e ) {
							self.showToast( e.message );
						} );
					}
				}, 'is-danger' ) );
			}
			body.appendChild( actions );
		} ).catch( function ( e ) {
			body.textContent = e.message;
		} );
	};

	/* ------------------------------------------------------------------ Boot */

	View.prototype.openLightbox = function ( file ) {
		var self = this;
		var list = ( Store.msgs[ this.cid ] || [] ).filter( function ( m ) {
			return m.file && m.file.is_image && ! m.deleted;
		} ).map( function ( m ) {
			return m.file;
		} );
		var idx = list.findIndex( function ( f ) {
			return f.id === file.id;
		} );
		if ( idx < 0 ) {
			list = [ file ];
			idx = 0;
		}
		this.closeLightbox();
		var z = { s: 1, x: 0, y: 0 };
		var img = el( 'img', { class: 'wpsc-lb-img', alt: '', draggable: 'false' } );
		var stage = el( 'div', { class: 'wpsc-lb-stage' }, img );
		var count = el( 'span', { class: 'wpsc-lb-count' } );
		var name = el( 'span', { class: 'wpsc-lb-name' } );
		var dl = el( 'a', { class: 'wpsc-lb-btn', title: t( 'download' ), 'aria-label': t( 'download' ) }, C.icon( 'download', 20 ) );
		var prev = el( 'button', { type: 'button', class: 'wpsc-lb-nav wpsc-lb-prev', 'aria-label': t( 'prev' ), onclick: function ( e ) {
			e.stopPropagation();
			show( idx - 1 );
		} }, '‹' );
		var next = el( 'button', { type: 'button', class: 'wpsc-lb-nav wpsc-lb-next', 'aria-label': t( 'next' ), onclick: function ( e ) {
			e.stopPropagation();
			show( idx + 1 );
		} }, '›' );
		var box = el( 'div', { class: 'wpsc-lightbox', role: 'dialog', 'aria-modal': 'true', 'aria-label': t( 'image' ), tabindex: '-1' }, [
			el( 'div', { class: 'wpsc-lb-bar' }, [ count, name, dl, el( 'button', { type: 'button', class: 'wpsc-lb-btn', 'aria-label': t( 'close' ), title: t( 'close' ), onclick: function () {
				self.closeLightbox();
			} }, C.icon( 'close', 20 ) ) ] ),
			stage, prev, next
		] );
		function apply() {
			img.style.transform = 'translate(' + z.x + 'px,' + z.y + 'px) scale(' + z.s + ')';
			box.classList.toggle( 'is-zoomed', z.s > 1 );
		}
		function zoom( s, cx, cy ) {
			var r = stage.getBoundingClientRect();
			var ox = ( cx === undefined ? r.width / 2 : cx - r.left ) - r.width / 2;
			var oy = ( cy === undefined ? r.height / 2 : cy - r.top ) - r.height / 2;
			s = Math.max( 1, Math.min( 6, s ) );
			z.x = s === 1 ? 0 : ox - ( ox - z.x ) * s / z.s;
			z.y = s === 1 ? 0 : oy - ( oy - z.y ) * s / z.s;
			z.s = s;
			apply();
		}
		function show( i ) {
			if ( i < 0 || i >= list.length ) {
				return;
			}
			idx = i;
			var f = list[ i ];
			z.s = 1;
			z.x = 0;
			z.y = 0;
			apply();
			box.classList.add( 'is-loading' );
			img.src = f.thumb || f.url;
			var full = new Image();
			full.onload = function () {
				if ( list[ idx ] === f ) {
					img.src = f.url;
					box.classList.remove( 'is-loading' );
				}
			};
			full.src = f.url;
			count.textContent = list.length > 1 ? ( i + 1 ) + ' / ' + list.length : '';
			name.textContent = f.name;
			dl.href = f.url;
			dl.setAttribute( 'download', f.name );
			prev.hidden = i === 0;
			next.hidden = i === list.length - 1;
		}
		var pts = {};
		var pinch = null;
		var start = null;
		stage.addEventListener( 'wheel', function ( e ) {
			e.preventDefault();
			zoom( z.s * ( e.deltaY < 0 ? 1.2 : 1 / 1.2 ), e.clientX, e.clientY );
		}, { passive: false } );
		stage.addEventListener( 'dblclick', function ( e ) {
			zoom( z.s > 1 ? 1 : 2.5, e.clientX, e.clientY );
		} );
		stage.addEventListener( 'pointerdown', function ( e ) {
			stage.setPointerCapture( e.pointerId );
			pts[ e.pointerId ] = { x: e.clientX, y: e.clientY };
			var ids = Object.keys( pts );
			if ( ids.length === 2 ) {
				var a = pts[ ids[ 0 ] ];
				var b = pts[ ids[ 1 ] ];
				pinch = { d: Math.hypot( a.x - b.x, a.y - b.y ), s: z.s };
				start = null;
			} else {
				start = { x: e.clientX, y: e.clientY, zx: z.x, zy: z.y, t: Date.now() };
			}
		} );
		stage.addEventListener( 'pointermove', function ( e ) {
			if ( ! pts[ e.pointerId ] ) {
				return;
			}
			pts[ e.pointerId ] = { x: e.clientX, y: e.clientY };
			var ids = Object.keys( pts );
			if ( pinch && ids.length === 2 ) {
				var a = pts[ ids[ 0 ] ];
				var b = pts[ ids[ 1 ] ];
				zoom( pinch.s * Math.hypot( a.x - b.x, a.y - b.y ) / pinch.d, ( a.x + b.x ) / 2, ( a.y + b.y ) / 2 );
			} else if ( start && z.s > 1 ) {
				z.x = start.zx + e.clientX - start.x;
				z.y = start.zy + e.clientY - start.y;
				apply();
			}
		} );
		function inImage( e ) {
			var r = img.getBoundingClientRect();
			return e.clientX >= r.left && e.clientX <= r.right && e.clientY >= r.top && e.clientY <= r.bottom;
		}
		function up( e ) {
			if ( start && z.s === 1 && ! pinch ) {
				var dx = e.clientX - start.x;
				var dy = e.clientY - start.y;
				if ( Math.abs( dx ) > 60 && Math.abs( dx ) > Math.abs( dy ) ) {
					show( idx + ( dx < 0 ? 1 : -1 ) );
				} else if ( dy > 100 && Math.abs( dy ) > Math.abs( dx ) ) {
					self.closeLightbox();
				} else if ( Math.abs( dx ) < 6 && Math.abs( dy ) < 6 && Date.now() - start.t < 400 && ! inImage( e ) ) {
					self.closeLightbox();
				}
			}
			delete pts[ e.pointerId ];
			if ( Object.keys( pts ).length < 2 ) {
				pinch = null;
			}
			start = null;
		}
		stage.addEventListener( 'pointerup', up );
		stage.addEventListener( 'pointercancel', up );
		this.lbKeys = function ( e ) {
			if ( e.key === 'Escape' ) {
				e.stopImmediatePropagation();
				self.closeLightbox();
			} else if ( e.key === 'ArrowLeft' ) {
				show( idx - 1 );
			} else if ( e.key === 'ArrowRight' ) {
				show( idx + 1 );
			}
		};
		document.addEventListener( 'keydown', this.lbKeys, true );
		this.lightbox = box;
		this.lbFocus = document.activeElement;
		( document.fullscreenElement || document.webkitFullscreenElement || this.root ).appendChild( box );
		show( idx );
		box.focus();
	};

	View.prototype.closeLightbox = function () {
		if ( ! this.lightbox ) {
			return false;
		}
		document.removeEventListener( 'keydown', this.lbKeys, true );
		this.lightbox.remove();
		this.lightbox = null;
		if ( this.lbFocus && this.lbFocus.focus ) {
			this.lbFocus.focus();
		}
		return true;
	};

	View.prototype.handleBack = function () {
		if ( this.closeLightbox() ) {
			return true;
		}
		if ( ! this.overlay.hidden ) {
			this.closeDialog();
		} else if ( this.menu ) {
			this.closeMenu();
		} else if ( ! this.popover.hidden ) {
			this.popover.hidden = true;
		} else if ( this.editing ) {
			this.stopEdit();
		} else if ( this.replyTo ) {
			this.stopReply();
		} else if ( this.root.classList.contains( 'wpsc-compact' ) && this.root.classList.contains( 'wpsc-has-conv' ) ) {
			this.closeConv();
		} else {
			return false;
		}
		return true;
	};

	window.WPSiteChatBack = function () {
		var r = document.querySelector( '.wpsc-mode-app' ) || document.querySelector( '.wpsc-root[data-mode]' );
		return !! ( r && r._wpsc && r._wpsc.handleBack() );
	};

	function boot() {
		var roots = document.querySelectorAll( '.wpsc-root[data-mode]' );
		if ( ! roots.length ) {
			return;
		}
		Array.prototype.forEach.call( roots, function ( r ) {
			if ( ! r._wpsc ) {
				r._wpsc = new View( r );
			}
		} );
		Store.badge();
		Store.start();
		if ( C.cfg.open ) {
			var tries = 0;
			var wait = setInterval( function () {
				var v = roots[ 0 ]._wpsc;
				if ( Store.convs[ C.cfg.open ] && v ) {
					clearInterval( wait );
					v.openConv( C.cfg.open );
				} else if ( ++tries > 50 ) {
					clearInterval( wait );
				}
			}, 200 );
		}
	}

	window.WPSiteChatShare = function ( kind, text ) {
		var r = document.querySelector( '.wpsc-mode-app' ) || document.querySelector( '.wpsc-root[data-mode]' );
		var v = r && r._wpsc;
		if ( ! v ) {
			return false;
		}
		if ( ! Object.keys( Store.convs ).length ) {
			var tries = ( arguments[ 2 ] || 0 ) + 1;
			if ( tries < 40 ) {
				setTimeout( function () {
					window.WPSiteChatShare( kind, text, tries );
				}, 300 );
			}
			return true;
		}
		var list = el( 'div', { class: 'wpsc-share-list' } );
		Object.keys( Store.convs ).map( function ( id ) {
			return Store.convs[ id ];
		} ).sort( function ( a, b ) {
			return ( b.last ? b.last.id : 0 ) - ( a.last ? a.last.id : 0 );
		} ).forEach( function ( c ) {
			list.appendChild( el( 'button', { type: 'button', class: 'wpsc-member wpsc-share-item', onclick: function () {
				v.closeDialog();
				v.openConv( c.id );
				if ( kind === 'file' ) {
					var accept = v.file.getAttribute( 'accept' ) || '';
					v.file.setAttribute( 'accept', 'image/*,.sdonshare' );
					v.file.click();
					setTimeout( function () {
						v.file.setAttribute( 'accept', accept );
					}, 0 );
				}
				if ( text ) {
					v.input.value = text;
					v.input.focus();
				}
			} }, [ avatar( c.avatar ), el( 'span', { class: 'wpsc-member-name', text: c.title } ) ] ) );
		} );
		v.dialog( t( 'share_to' ), [ list ] );
		return true;
	};

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
}() );
