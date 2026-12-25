/**
 * Gift wish card maker, loaded by gift-ask.js on the first tap (after vendor/qrcode.js). The
 * shopper picks a design, who they are asking and what to say; the card (1080×1440: the words,
 * the product photo and price, a QR code to the product) is drawn on a canvas on their phone and
 * shared with the product link, sent on Messenger or WhatsApp, copied or saved. Nothing is uploaded.
 */
( function () {
	'use strict';
	var D = window.cartlumGiftAsk;
	if ( ! D || ! D.product || ! document.querySelector ) {
		return;
	}
	var P = D.product;
	var W = D.words;
	var TOS = D.people.concat( [ '' ] );
	var MSGS = D.messages;
	var F = '"Hind Siliguri","Noto Sans Bengali","Kohinoor Bangla","Bangla Sangam MN",-apple-system,"Segoe UI",Roboto,"Noto Sans",sans-serif';
	var EMO = '"Apple Color Emoji","Segoe UI Emoji","Noto Color Emoji",sans-serif';
	var CW = 1080;
	var CH = 1440;
	var mobile = /Android|iPhone|iPad|iPod/i.test( navigator.userAgent );

	var THEMES = [
		{ label: W.pink, bg: [ '#FFE1EA', '#FFF0F3', '#FFF7EF' ], deco: '#FFC2D4', deco2: '#FFE0EA', spark: '#F6C76B', spark2: '#fff', shape: 'heart',
			accent: '#E8507A', onAccent: '#fff', glow: '232,80,122', head: '#3B2A2F', ink: '#3B2A2F', bubble: '#fff', bubbleInk: '#3B2A2F',
			ticket: '#fff', dash: '#FFC2D4', qrFrame: '#FFF0F4', tAccent: '#E8507A', muted: '#8A6F77', sticker: '🎀', hole: '#fff', heartC: '#E8507A' },
		{ label: W.dreamy, bg: [ '#E4DAFF', '#F1EBFF', '#FFF3FA' ], deco: '#CDBEFF', deco2: '#FFD3E9', spark: '#A98BFF', spark2: '#fff', shape: 'star',
			accent: '#7C5CE0', onAccent: '#fff', glow: '124,92,224', head: '#2F2550', ink: '#2F2550', bubble: '#fff', bubbleInk: '#2F2550',
			ticket: '#fff', dash: '#CDBEFF', qrFrame: '#F1ECFF', tAccent: '#7C5CE0', muted: '#7A6F99', sticker: '🦋', hole: '#fff', heartC: '#7C5CE0' },
		{ label: W.royal, bg: [ '#6E1432', '#80203F', '#4E0B21' ], deco: 'rgba(233,185,73,.20)', deco2: 'rgba(255,255,255,.10)', spark: '#E9B949', spark2: '#FFE6A8', shape: 'heart',
			accent: '#E9B949', onAccent: '#5A0F24', glow: '0,0,0', head: '#FFF3DF', ink: '#3B1220', bubble: '#FFF8EC', bubbleInk: '#5A0F24',
			ticket: '#FFF8EC', dash: '#E9B949', qrFrame: '#F8E7C2', tAccent: '#9B1B3E', muted: '#8A5A66', sticker: '🌹', hole: '#80203F', heartC: '#C2263F' }
	];
	var T = THEMES[ 0 ];

	var st = { to: TOS[ 0 ], msg: 0, custom: '', theme: 0 };
	var modal, cv, ctx, prev, file = null, dataUrl = '', imgP = null, timer = null, seq = 0;

	function esc( s ) {
		return String( s ).replace( /[&<>"]/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[ c ];
		} );
	}
	function chips( list, attr, label ) {
		return list.map( function ( t, i ) {
			return '<button type="button" data-' + attr + '="' + i + '">' + esc( label ? label( t ) : t ) + '</button>';
		} ).join( '' );
	}

	function build() {
		modal = document.createElement( 'div' );
		modal.className = 'clga-m';
		modal.hidden = true;
		modal.innerHTML =
			'<div class="clga-s" role="dialog" aria-modal="true" aria-label="' + esc( W.title ) + '">' +
			'<div class="clga-h"><span>' + esc( W.title ) + '</span><button type="button" class="clga-x" aria-label="' + esc( W.close ) + '">×</button></div>' +
			'<img class="clga-p" alt="' + esc( W.preview ) + '">' +
			'<div class="clga-l">' + esc( W.design ) + '</div><div class="clga-c">' + chips( THEMES, 'th', function ( t ) {
				return t.label;
			} ) + '</div>' +
			'<div class="clga-l">' + esc( W.who ) + '</div><div class="clga-c">' + chips( TOS, 'to', function ( t ) {
				return t || W.noName;
			} ) + '</div>' +
			'<div class="clga-l">' + esc( W.say ) + '</div><div class="clga-c clga-msgs">' + chips( MSGS, 'msg' ) +
			'<button type="button" data-msg="-1">' + esc( W.own ) + '</button></div>' +
			'<textarea class="clga-t" maxlength="110" placeholder="' + esc( W.typeHere ) + '" hidden></textarea>' +
			'<div class="clga-a">' +
			'<button type="button" class="clga-share" hidden>' + esc( W.share ) + '</button>' +
			( mobile ? '<button type="button" class="clga-ms">' + esc( W.msgr ) + '</button>' : '' ) +
			'<button type="button" class="clga-wa">' + esc( W.wa ) + '</button>' +
			'<button type="button" class="clga-cp">' + esc( W.copy ) + '</button>' +
			'<button type="button" class="clga-sv">' + esc( W.save ) + '</button>' +
			'</div><p class="clga-n">' + esc( W.hint ) + '</p></div>';
		document.body.appendChild( modal );
		cv = document.createElement( 'canvas' );
		cv.width = CW;
		cv.height = CH;
		ctx = cv.getContext( '2d' );
		prev = modal.querySelector( '.clga-p' );

		modal.addEventListener( 'click', function ( e ) {
			var b = e.target.closest ? e.target.closest( 'button' ) : null;
			if ( e.target === modal || ( b && b.classList.contains( 'clga-x' ) ) ) {
				close();
				return;
			}
			if ( ! b ) {
				return;
			}
			if ( b.hasAttribute( 'data-th' ) ) {
				st.theme = +b.getAttribute( 'data-th' );
				sync();
				render();
			} else if ( b.hasAttribute( 'data-to' ) ) {
				st.to = TOS[ +b.getAttribute( 'data-to' ) ];
				sync();
				render();
			} else if ( b.hasAttribute( 'data-msg' ) ) {
				st.msg = +b.getAttribute( 'data-msg' );
				sync();
				render();
				if ( -1 === st.msg ) {
					modal.querySelector( '.clga-t' ).focus();
				}
			} else if ( b.classList.contains( 'clga-share' ) ) {
				shareNative();
			} else if ( b.classList.contains( 'clga-ms' ) ) {
				sendMessenger();
			} else if ( b.classList.contains( 'clga-wa' ) ) {
				sendWhatsApp();
			} else if ( b.classList.contains( 'clga-cp' ) ) {
				copy( text() );
				toast( W.copied );
				D.count( { e: 'share', m: 'copy' } );
			} else if ( b.classList.contains( 'clga-sv' ) ) {
				save();
			}
		} );
		modal.querySelector( '.clga-t' ).addEventListener( 'input', function () {
			st.custom = this.value;
			clearTimeout( timer );
			timer = setTimeout( render, 250 );
		} );
		document.addEventListener( 'keydown', function ( e ) {
			if ( 'Escape' === e.key && modal && ! modal.hidden ) {
				close();
			}
		} );
	}

	function sync() {
		[].forEach.call( modal.querySelectorAll( '[data-to]' ), function ( b ) {
			b.classList.toggle( 'on', TOS[ +b.getAttribute( 'data-to' ) ] === st.to );
		} );
		[].forEach.call( modal.querySelectorAll( '[data-msg]' ), function ( b ) {
			b.classList.toggle( 'on', +b.getAttribute( 'data-msg' ) === st.msg );
		} );
		[].forEach.call( modal.querySelectorAll( '[data-th]' ), function ( b ) {
			b.classList.toggle( 'on', +b.getAttribute( 'data-th' ) === st.theme );
		} );
		modal.querySelector( '.clga-t' ).hidden = -1 !== st.msg;
	}

	function msg() {
		if ( -1 === st.msg ) {
			return st.custom.trim() || W.ownEmpty;
		}
		return MSGS[ st.msg ] || W.ownEmpty;
	}
	function text() {
		return ( st.to ? st.to + ', ' : '' ) + msg() + '\n\n👜 ' + P.name + ' — ' + P.price + '\n' + W.cod + '\n👉 ' + P.url;
	}

	var lastFocus = null;
	function open( from ) {
		if ( ! modal ) {
			build();
		}
		sync();
		lastFocus = document.activeElement;
		modal.hidden = false;
		document.documentElement.style.overflow = 'hidden';
		render();
		modal.querySelector( '.clga-x' ).focus();
		D.count( { e: 'open', m: from || 'button' } );
	}
	function close() {
		modal.hidden = true;
		document.documentElement.style.overflow = '';
		if ( lastFocus && lastFocus.focus ) {
			lastFocus.focus();
		}
	}

	// ---- Drawing ------------------------------------------------------------------------------
	function imgSrc() {
		var g = document.querySelector( '.woocommerce-product-gallery__image img' );
		return ( g && ( g.getAttribute( 'data-large_image' ) || g.currentSrc || g.src ) ) || P.img;
	}
	function loadImg( src ) {
		return new Promise( function ( resolve ) {
			if ( ! src ) {
				resolve( null );
				return;
			}
			var im = new Image();
			try {
				// A photo from another address (a CDN) can only go on the card when that address allows it.
				if ( new URL( src, window.location.href ).origin !== window.location.origin ) {
					im.crossOrigin = 'anonymous';
				}
			} catch ( e ) {}
			im.onload = function () {
				resolve( im );
			};
			im.onerror = function () {
				resolve( null );
			};
			im.src = src;
		} );
	}
	function rr( x, y, w, h, r ) {
		ctx.beginPath();
		ctx.moveTo( x + r, y );
		ctx.arcTo( x + w, y, x + w, y + h, r );
		ctx.arcTo( x + w, y + h, x, y + h, r );
		ctx.arcTo( x, y + h, x, y, r );
		ctx.arcTo( x, y, x + w, y, r );
		ctx.closePath();
	}
	function wrapLines( t, max, maxLines ) {
		var words = t.split( /\s+/ ), out = [], cur = '';
		words.forEach( function ( w ) {
			var test = cur ? cur + ' ' + w : w;
			if ( ! cur || ctx.measureText( test ).width <= max ) {
				cur = test;
			} else {
				out.push( cur );
				cur = w;
			}
		} );
		if ( cur ) {
			out.push( cur );
		}
		if ( out.length > maxLines ) {
			out = out.slice( 0, maxLines );
			var l = out[ maxLines - 1 ];
			while ( l.length && ctx.measureText( l + '…' ).width > max ) {
				l = l.slice( 0, -1 );
			}
			out[ maxLines - 1 ] = l + '…';
		}
		return out;
	}
	function fit( t, max ) {
		if ( ctx.measureText( t ).width <= max ) {
			return t;
		}
		while ( t.length && ctx.measureText( t + '…' ).width > max ) {
			t = t.slice( 0, -1 );
		}
		return t + '…';
	}
	function heart( x, y, s, col, rot ) {
		var c = ctx;
		c.save();
		c.translate( x, y );
		c.rotate( rot || 0 );
		c.scale( s, s );
		c.translate( 0, -0.5 );
		c.beginPath();
		c.moveTo( 0, 0.3 );
		c.bezierCurveTo( 0, 0, -0.5, 0, -0.5, 0.3 );
		c.bezierCurveTo( -0.5, 0.6, 0, 0.8, 0, 1 );
		c.bezierCurveTo( 0, 0.8, 0.5, 0.6, 0.5, 0.3 );
		c.bezierCurveTo( 0.5, 0, 0, 0, 0, 0.3 );
		c.fillStyle = col;
		c.fill();
		c.restore();
	}
	function sparkle( x, y, r, col ) {
		var c = ctx;
		c.save();
		c.translate( x, y );
		c.beginPath();
		c.moveTo( 0, -r );
		c.quadraticCurveTo( 0, 0, r, 0 );
		c.quadraticCurveTo( 0, 0, 0, r );
		c.quadraticCurveTo( 0, 0, -r, 0 );
		c.quadraticCurveTo( 0, 0, 0, -r );
		c.fillStyle = col;
		c.fill();
		c.restore();
	}
	function backdrop( w, h, hearts, sparks ) {
		var c = ctx, g = c.createLinearGradient( 0, 0, 0, h );
		g.addColorStop( 0, T.bg[ 0 ] );
		g.addColorStop( 0.55, T.bg[ 1 ] );
		g.addColorStop( 1, T.bg[ 2 ] );
		c.fillStyle = g;
		c.fillRect( 0, 0, w, h );
		hearts.forEach( function ( p ) {
			var col = p[ 3 ] ? T.deco2 : T.deco;
			if ( 'star' === T.shape ) {
				sparkle( p[ 0 ] * w, p[ 1 ] * h, p[ 2 ] * 0.42, col );
			} else {
				heart( p[ 0 ] * w, p[ 1 ] * h, p[ 2 ], col, p[ 4 ] || 0 );
			}
		} );
		sparks.forEach( function ( p ) {
			sparkle( p[ 0 ] * w, p[ 1 ] * h, p[ 2 ], p[ 3 ] ? T.spark2 : T.spark );
		} );
	}
	function pill( cx, y, txt, size ) {
		var c = ctx;
		c.font = '700 ' + size + 'px ' + F;
		var w = c.measureText( txt ).width + size * 1.4, h = size * 1.75;
		c.save();
		c.shadowColor = 'rgba(' + T.glow + ',.25)';
		c.shadowBlur = 14;
		c.shadowOffsetY = 4;
		c.fillStyle = T.accent;
		rr( cx - w / 2, y, w, h, h / 2 );
		c.fill();
		c.restore();
		c.fillStyle = T.onAccent;
		c.textAlign = 'center';
		c.fillText( txt, cx, y + h * 0.68 );
		c.textAlign = 'left';
		return y + h;
	}
	function bubble( x, y, w, lines, size, lh, tailX ) {
		var c = ctx, h = lines.length * lh + size * 1.15, i;
		c.save();
		c.shadowColor = 'rgba(' + T.glow + ',.18)';
		c.shadowBlur = 28;
		c.shadowOffsetY = 8;
		c.fillStyle = T.bubble;
		rr( x, y, w, h, 40 );
		c.fill();
		c.beginPath();
		c.moveTo( tailX - 26, y + h - 2 );
		c.quadraticCurveTo( tailX, y + h + 34, tailX + 30, y + h - 2 );
		c.fill();
		c.restore();
		c.fillStyle = T.bubbleInk;
		c.textAlign = 'center';
		c.font = '700 ' + size + 'px ' + F;
		for ( i = 0; i < lines.length; i++ ) {
			c.fillText( lines[ i ], x + w / 2, y + size * 0.6 + size * 0.78 + i * lh );
		}
		c.textAlign = 'left';
		heart( x + w - 30, y + 6, 34, T.heartC, 0.25 );
		return y + h;
	}
	function polaroid( cx, cy, s, rot, img, caption, capSize ) {
		var c = ctx, pad = Math.round( s * 0.045 ), capH = Math.round( capSize * 2.4 );
		var fw = s + pad * 2, fh = s + pad + capH;
		c.save();
		c.translate( cx, cy );
		c.rotate( rot );
		c.save();
		c.shadowColor = 'rgba(80,30,45,.20)';
		c.shadowBlur = 34;
		c.shadowOffsetY = 14;
		c.fillStyle = '#fff';
		rr( -fw / 2, -fh / 2, fw, fh, 18 );
		c.fill();
		c.restore();
		var px = -s / 2, py = -fh / 2 + pad;
		c.save();
		rr( px, py, s, s, 10 );
		c.clip();
		if ( img ) {
			var sw = img.naturalWidth, sh = img.naturalHeight, k = Math.max( s / sw, s / sh );
			c.drawImage( img, px + ( s - sw * k ) / 2, py + ( s - sh * k ) / 2, sw * k, sh * k );
		} else {
			c.fillStyle = T.qrFrame;
			c.fillRect( px, py, s, s );
		}
		c.restore();
		c.fillStyle = T.ink;
		c.textAlign = 'center';
		c.font = '600 ' + capSize + 'px ' + F;
		c.fillText( fit( caption, s - 20 ), 0, py + s + capH * 0.62 );
		c.font = Math.round( s * 0.17 ) + 'px ' + EMO;
		c.fillText( T.sticker, 0, -fh / 2 + s * 0.06 );
		c.textAlign = 'left';
		c.restore();
		return { w: fw, h: fh };
	}
	function tag( x, y, rot, price, regular, size ) {
		var c = ctx;
		c.save();
		c.translate( x, y );
		c.rotate( rot );
		c.font = '700 ' + size + 'px ' + F;
		var w = Math.max( c.measureText( price ).width, regular ? c.measureText( regular ).width * 0.55 : 0 ) + size * 1.9;
		var h = regular ? size * 2.05 : size * 1.55;
		c.save();
		c.shadowColor = 'rgba(' + T.glow + ',.35)';
		c.shadowBlur = 18;
		c.shadowOffsetY = 6;
		c.fillStyle = T.accent;
		c.beginPath();
		c.moveTo( 0, h / 2 );
		c.lineTo( size * 0.55, 0 );
		c.lineTo( w - 16, 0 );
		c.arcTo( w, 0, w, 16, 16 );
		c.lineTo( w, h - 16 );
		c.arcTo( w, h, w - 16, h, 16 );
		c.lineTo( size * 0.55, h );
		c.closePath();
		c.fill();
		c.restore();
		c.fillStyle = T.hole;
		c.beginPath();
		c.arc( size * 0.5, h / 2, size * 0.13, 0, 7 );
		c.fill();
		c.fillStyle = T.onAccent;
		c.textAlign = 'center';
		var tx = size * 0.55 + ( w - size * 0.55 ) / 2;
		c.fillText( price, tx, regular ? size * 1.08 : size * 1.12 );
		if ( regular ) {
			c.font = '600 ' + Math.round( size * 0.5 ) + 'px ' + F;
			c.globalAlpha = 0.8;
			c.fillText( regular, tx, size * 1.78 );
			var rw = c.measureText( regular ).width;
			c.fillRect( tx - rw / 2, size * 1.62, rw, 3 );
			c.globalAlpha = 1;
		}
		c.restore();
	}
	function qr( x, y, size ) {
		try {
			var q = window.qrcode( 0, 'M' ), n, cell, r, col;
			q.addData( P.url );
			q.make();
			n = q.getModuleCount();
			cell = size / n;
			ctx.fillStyle = T.ink;
			for ( r = 0; r < n; r++ ) {
				for ( col = 0; col < n; col++ ) {
					if ( q.isDark( r, col ) ) {
						ctx.fillRect( x + col * cell, y + r * cell, cell + 0.4, cell + 0.4 );
					}
				}
			}
		} catch ( e ) {}
	}

	function draw( img ) {
		var c = ctx, y;
		T = THEMES[ st.theme ] || THEMES[ 0 ];
		c.textBaseline = 'alphabetic';
		c.textAlign = 'left';
		backdrop( CW, CH,
			[ [ 0.08, 0.06, 70, 0, -0.3 ], [ 0.93, 0.13, 54, 0, 0.35 ], [ 0.05, 0.42, 44, 0, 0.2 ], [ 0.95, 0.5, 64, 0, -0.25 ],
				[ 0.09, 0.7, 56, 0, -0.15 ], [ 0.92, 0.76, 40, 0, 0.3 ], [ 0.2, 0.15, 28, 1, 0.4 ], [ 0.82, 0.3, 30, 1, -0.3 ] ],
			[ [ 0.16, 0.27, 16 ], [ 0.86, 0.04, 20 ], [ 0.9, 0.62, 14 ], [ 0.12, 0.56, 12 ], [ 0.77, 0.12, 10, 1 ] ] );

		y = pill( CW / 2, 42, W.cardPill, 34 ) + 8;
		if ( st.to ) {
			c.font = '700 76px ' + F;
			c.fillStyle = T.head;
			c.textAlign = 'center';
			c.fillText( fit( st.to + ',', 900 ), CW / 2, y + 88 );
			c.textAlign = 'left';
			y += 104;
		}
		c.font = '700 48px ' + F;
		y = bubble( 90, y + 14, 900, wrapLines( msg(), 820, 3 ), 48, 66, CW / 2 ) + 64;

		var capSize = 30, s = Math.min( 600, CH - 250 - y - 40 - Math.round( capSize * 2.4 ) - 30 );
		var cy = y + ( s + s * 0.045 + capSize * 2.4 ) / 2 + 20;
		var pol = polaroid( CW / 2, cy, s, -0.035, img, P.name, capSize );
		tag( CW / 2 + s / 2 - 95, cy - pol.h / 2 + s * 0.045 + s - 175, 0.1, P.price, P.regular, 52 );

		// The ticket at the bottom: QR code, the shop's address, the footer line.
		var ty = CH - 232;
		c.save();
		c.shadowColor = 'rgba(' + T.glow + ',.18)';
		c.shadowBlur = 26;
		c.shadowOffsetY = 6;
		c.fillStyle = T.ticket;
		rr( 60, ty, 960, 196, 36 );
		c.fill();
		c.restore();
		c.save();
		c.setLineDash( [ 12, 10 ] );
		c.lineWidth = 3;
		c.strokeStyle = T.dash;
		rr( 74, ty + 14, 932, 168, 26 );
		c.stroke();
		c.restore();
		c.fillStyle = T.qrFrame;
		rr( 96, ty + 24, 148, 148, 20 );
		c.fill();
		c.fillStyle = '#fff';
		rr( 104, ty + 32, 132, 132, 12 );
		c.fill();
		qr( 110, ty + 38, 120 );
		c.fillStyle = T.tAccent;
		c.font = '700 32px ' + F;
		c.fillText( fit( W.scan, 700 ), 276, ty + 62 );
		c.fillStyle = T.ink;
		c.font = '700 50px ' + F;
		c.fillText( fit( D.site, 700 ), 276, ty + 120 );
		c.fillStyle = T.muted;
		c.font = '600 26px ' + F;
		c.fillText( fit( W.footer, 700 ), 276, ty + 162 );
	}

	function render() {
		var my = ++seq;
		if ( ! imgP ) {
			imgP = loadImg( imgSrc() );
		}
		imgP.then( function ( img ) {
			if ( my !== seq ) {
				return;
			}
			draw( img );
			try {
				dataUrl = cv.toDataURL( 'image/jpeg', 0.9 );
			} catch ( e ) {
				// The photo locked the canvas (another address that does not allow it): a card without it.
				imgP = Promise.resolve( null );
				cv = document.createElement( 'canvas' );
				cv.width = CW;
				cv.height = CH;
				ctx = cv.getContext( '2d' );
				draw( null );
				dataUrl = cv.toDataURL( 'image/jpeg', 0.9 );
			}
			prev.src = dataUrl;
			file = null;
			cv.toBlob( function ( b ) {
				if ( my !== seq || ! b ) {
					return;
				}
				try {
					file = new File( [ b ], 'gift-wish.jpg', { type: 'image/jpeg' } );
				} catch ( e ) {
					file = null;
				}
				var canFiles = file && navigator.canShare && navigator.canShare( { files: [ file ] } );
				modal.querySelector( '.clga-share' ).hidden = ! ( canFiles || navigator.share );
			}, 'image/jpeg', 0.9 );
		} );
	}

	// ---- Sending ------------------------------------------------------------------------------
	function sendMessenger() {
		D.count( { e: 'share', m: 'messenger' } );
		copy( text() );
		window.location.href = 'fb-messenger://share/?link=' + encodeURIComponent( P.url );
		setTimeout( function () {
			if ( ! document.hidden ) {
				toast( W.noMsgr );
			}
		}, 1600 );
	}
	function sendWhatsApp() {
		D.count( { e: 'share', m: 'whatsapp' } );
		var u = 'https://wa.me/?text=' + encodeURIComponent( text() );
		if ( mobile ) {
			window.location.href = u;
		} else {
			window.open( u, '_blank', 'noopener' );
		}
	}
	function shareNative() {
		var t = text();
		copy( t );
		var data = file && navigator.canShare && navigator.canShare( { files: [ file ] } ) ? { files: [ file ], text: t } : { title: P.name, text: t };
		D.count( { e: 'share', m: 'native' } );
		navigator.share( data ).catch( function () {} );
	}
	function copy( t ) {
		function fallback() {
			var ta = document.createElement( 'textarea' );
			ta.value = t;
			ta.setAttribute( 'readonly', '' );
			ta.style.cssText = 'position:fixed;top:-1000px;opacity:0';
			document.body.appendChild( ta );
			ta.select();
			try {
				document.execCommand( 'copy' );
			} catch ( e ) {}
			document.body.removeChild( ta );
		}
		try {
			if ( navigator.clipboard && window.isSecureContext ) {
				navigator.clipboard.writeText( t ).catch( fallback );
				return;
			}
		} catch ( e ) {}
		fallback();
	}
	function save() {
		D.count( { e: 'share', m: 'save' } );
		var a = document.createElement( 'a' );
		a.href = dataUrl;
		a.download = 'gift-wish.jpg';
		document.body.appendChild( a );
		a.click();
		document.body.removeChild( a );
		toast( W.hint );
	}
	function toast( t ) {
		var el = document.createElement( 'div' );
		el.className = 'clga-toast';
		el.setAttribute( 'role', 'status' );
		el.textContent = t;
		document.body.appendChild( el );
		setTimeout( function () {
			el.classList.add( 'out' );
		}, 2200 );
		setTimeout( function () {
			el.remove();
		}, 2700 );
	}

	window.cartlumGiftAskOpen = open;
}() );
