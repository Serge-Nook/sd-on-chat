/**
 * SD-ON Chat themes: applies theme classes and runs canvas backgrounds
 * for the animated themes (Matrix, Space, Fireflies). Aurora and Neon are CSS-only.
 *
 * @package SDONChat
 */
( function () {
	'use strict';

	var C = window.WPSC;
	var CANVAS = { matrix: matrix, space: space, fireflies: fireflies };

	function Theme( root ) {
		this.root = root;
		this.name = '';
		this.animate = false;
		this.canvas = null;
		this.stop = null;
		this.visible = true;
		var self = this;
		if ( window.IntersectionObserver ) {
			new IntersectionObserver( function ( entries ) {
				self.visible = entries[ 0 ].isIntersecting;
			} ).observe( root );
		}
		if ( window.matchMedia ) {
			var mq = window.matchMedia( '(prefers-reduced-motion: reduce)' );
			var onChange = function () {
				if ( self.refresh ) {
					self.refresh();
				} else {
					self.set( self.name, self.wanted );
				}
			};
			if ( mq.addEventListener ) {
				mq.addEventListener( 'change', onChange );
			}
		}
	}

	Theme.prototype.set = function ( name, animate ) {
		var root = this.root;
		this.wanted = animate;
		animate = !! animate && ! ( C.cfg.settings && C.cfg.settings.disable_animations );
		( C.cfg.settings.themes || [] ).forEach( function ( n ) {
			root.classList.remove( 'wpsc-theme-' + n );
		} );
		root.classList.add( 'wpsc-theme-' + name );
		root.classList.toggle( 'wpsc-animated', animate );
		root.classList.toggle( 'wpsc-still', ! animate );
		if ( this.stop ) {
			this.stop();
			this.stop = null;
		}
		this.name = name;
		this.animate = animate;
		var host = root.querySelector( '.wpsc-bg' );
		if ( ! host ) {
			return;
		}
		host.textContent = '';
		if ( CANVAS[ name ] ) {
			var canvas = document.createElement( 'canvas' );
			canvas.setAttribute( 'aria-hidden', 'true' );
			host.appendChild( canvas );
			this.stop = run( this, canvas, CANVAS[ name ], animate );
		}
	};

	function run( theme, canvas, scene, animate ) {
		var ctx = canvas.getContext( '2d' );
		var dpr = Math.min( 2, window.devicePixelRatio || 1 );
		var state = null;
		var raf = 0;
		var w = 0;
		var h = 0;
		var last = 0;
		var stopped = false;

		function resize() {
			var r = canvas.parentNode ? canvas.parentNode.getBoundingClientRect() : { width: 300, height: 300 };
			w = Math.max( 1, Math.round( r.width ) );
			h = Math.max( 1, Math.round( r.height ) );
			canvas.width = w * dpr;
			canvas.height = h * dpr;
			canvas.style.width = w + 'px';
			canvas.style.height = h + 'px';
			ctx.setTransform( dpr, 0, 0, dpr, 0, 0 );
			state = scene.init( w, h );
			scene.draw( ctx, state, w, h, 0 );
		}
		var ro = window.ResizeObserver ? new ResizeObserver( resize ) : null;
		if ( ro ) {
			ro.observe( canvas.parentNode );
		}
		resize();

		function frame( ts ) {
			if ( stopped ) {
				return;
			}
			raf = window.requestAnimationFrame( frame );
			if ( ! last ) {
				last = ts;
				return;
			}
			var dt = Math.min( 100, ts - last );
			if ( ! theme.visible || document.hidden || dt < ( scene.fps ? 1000 / scene.fps : 0 ) ) {
				if ( ! theme.visible || document.hidden ) {
					last = ts;
				}
				return;
			}
			last = ts;
			scene.draw( ctx, state, w, h, dt );
		}
		if ( animate ) {
			raf = window.requestAnimationFrame( frame );
		}
		return function () {
			stopped = true;
			window.cancelAnimationFrame( raf );
			if ( ro ) {
				ro.disconnect();
			}
		};
	}

	function matrix() {}
	matrix.fps = 20;
	matrix.init = function ( w, h ) {
		var size = 14;
		var cols = Math.ceil( w / size );
		var drops = [];
		for ( var i = 0; i < cols; i++ ) {
			drops.push( Math.random() * h / size );
		}
		return { size: size, drops: drops, chars: 'アイウエオカキクケコサシスセソタチツテトナニヌネノ0123456789SDON' };
	};
	matrix.draw = function ( ctx, s, w, h, dt ) {
		if ( ! dt ) {
			ctx.fillStyle = '#020a02';
			ctx.fillRect( 0, 0, w, h );
			for ( var k = 0; k < 4; k++ ) {
				matrix.step( ctx, s, w, h );
			}
			return;
		}
		matrix.step( ctx, s, w, h );
	};
	matrix.step = function ( ctx, s, w, h ) {
		ctx.fillStyle = 'rgba(2,10,2,0.12)';
		ctx.fillRect( 0, 0, w, h );
		ctx.font = s.size + 'px monospace';
		for ( var i = 0; i < s.drops.length; i++ ) {
			var ch = s.chars.charAt( Math.floor( Math.random() * s.chars.length ) );
			var y = s.drops[ i ] * s.size;
			ctx.fillStyle = Math.random() > 0.97 ? '#d6ffd6' : 'rgba(34,197,94,0.55)';
			ctx.fillText( ch, i * s.size, y );
			if ( y > h && Math.random() > 0.975 ) {
				s.drops[ i ] = 0;
			}
			s.drops[ i ] += 1;
		}
	};

	function space() {}
	space.fps = 40;
	space.init = function ( w, h ) {
		var stars = [];
		var n = Math.min( 260, Math.round( w * h / 2200 ) );
		for ( var i = 0; i < n; i++ ) {
			stars.push( { x: Math.random() * w, y: Math.random() * h, z: Math.random() * 0.9 + 0.1, p: Math.random() * Math.PI * 2 } );
		}
		return { stars: stars, shooting: null };
	};
	space.draw = function ( ctx, s, w, h, dt ) {
		ctx.clearRect( 0, 0, w, h );
		var g = ctx.createRadialGradient( w * 0.7, h * 0.2, 0, w * 0.7, h * 0.2, Math.max( w, h ) );
		g.addColorStop( 0, 'rgba(76,29,149,0.35)' );
		g.addColorStop( 1, 'rgba(0,0,0,0)' );
		ctx.fillStyle = g;
		ctx.fillRect( 0, 0, w, h );
		for ( var i = 0; i < s.stars.length; i++ ) {
			var st = s.stars[ i ];
			st.p += dt * 0.002;
			st.x -= st.z * dt * 0.01;
			if ( st.x < 0 ) {
				st.x = w;
				st.y = Math.random() * h;
			}
			ctx.globalAlpha = 0.35 + 0.65 * st.z * ( 0.6 + 0.4 * Math.sin( st.p ) );
			ctx.fillStyle = '#fff';
			ctx.beginPath();
			ctx.arc( st.x, st.y, st.z * 1.3, 0, Math.PI * 2 );
			ctx.fill();
		}
		ctx.globalAlpha = 1;
		if ( dt && ! s.shooting && Math.random() < 0.004 ) {
			s.shooting = { x: Math.random() * w, y: Math.random() * h * 0.4, l: 0 };
		}
		if ( s.shooting ) {
			var sh = s.shooting;
			sh.l += dt;
			var len = 80;
			var x = sh.x + sh.l * 0.5;
			var y = sh.y + sh.l * 0.25;
			var lg = ctx.createLinearGradient( x, y, x - len, y - len / 2 );
			lg.addColorStop( 0, 'rgba(255,255,255,0.9)' );
			lg.addColorStop( 1, 'rgba(255,255,255,0)' );
			ctx.strokeStyle = lg;
			ctx.lineWidth = 1.5;
			ctx.beginPath();
			ctx.moveTo( x, y );
			ctx.lineTo( x - len, y - len / 2 );
			ctx.stroke();
			if ( sh.l > 900 ) {
				s.shooting = null;
			}
		}
	};

	function fireflies() {}
	fireflies.fps = 40;
	fireflies.init = function ( w, h ) {
		var flies = [];
		var n = Math.min( 45, Math.round( w * h / 9000 ) + 8 );
		for ( var i = 0; i < n; i++ ) {
			flies.push( { x: Math.random() * w, y: Math.random() * h, a: Math.random() * Math.PI * 2, v: 0.01 + Math.random() * 0.02, p: Math.random() * Math.PI * 2, r: 1.5 + Math.random() * 2 } );
		}
		return { flies: flies };
	};
	fireflies.draw = function ( ctx, s, w, h, dt ) {
		ctx.clearRect( 0, 0, w, h );
		for ( var i = 0; i < s.flies.length; i++ ) {
			var f = s.flies[ i ];
			f.a += ( Math.random() - 0.5 ) * 0.2;
			f.x += Math.cos( f.a ) * f.v * dt;
			f.y += Math.sin( f.a ) * f.v * dt;
			f.p += dt * 0.003;
			if ( f.x < -10 ) {
				f.x = w + 10;
			} else if ( f.x > w + 10 ) {
				f.x = -10;
			}
			if ( f.y < -10 ) {
				f.y = h + 10;
			} else if ( f.y > h + 10 ) {
				f.y = -10;
			}
			var glow = 0.35 + 0.65 * Math.max( 0, Math.sin( f.p ) );
			var g = ctx.createRadialGradient( f.x, f.y, 0, f.x, f.y, f.r * 6 );
			g.addColorStop( 0, 'rgba(253,230,138,' + ( 0.9 * glow ) + ')' );
			g.addColorStop( 0.3, 'rgba(250,204,21,' + ( 0.35 * glow ) + ')' );
			g.addColorStop( 1, 'rgba(250,204,21,0)' );
			ctx.fillStyle = g;
			ctx.beginPath();
			ctx.arc( f.x, f.y, f.r * 6, 0, Math.PI * 2 );
			ctx.fill();
		}
	};

	C.Theme = Theme;
}() );
