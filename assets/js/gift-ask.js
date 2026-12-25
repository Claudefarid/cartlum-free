/**
 * Gift wish card, on product pages: opens the card maker from the button under Add to cart, the
 * pill on the product photo, or any link to #cartlum-gift-ask. The card maker and its QR code
 * library load only on the first tap. Someone who arrives from a shared card sees a note above
 * the product, and the visit is counted (it credits their order).
 */
( function () {
	'use strict';
	var D = window.cartlumGiftAsk;
	if ( ! D || ! D.product || ! document.querySelector ) {
		return;
	}
	var W = D.words;

	function post( data ) {
		try {
			var body = new FormData();
			Object.keys( data ).forEach( function ( k ) {
				body.append( k, data[ k ] );
			} );
			body.append( 'p', D.product.id );
			window.fetch( D.ajax, { method: 'POST', credentials: 'same-origin', body: body } ).catch( function () {} );
		} catch ( e ) {}
	}
	D.count = post;

	function script( src ) {
		return new Promise( function ( resolve, reject ) {
			var s = document.createElement( 'script' );
			s.src = src;
			s.async = true;
			s.onload = resolve;
			s.onerror = function () {
				s.remove();
				reject();
			};
			document.head.appendChild( s );
		} );
	}

	var busy = false;
	function open( from, btn ) {
		if ( window.cartlumGiftAskOpen ) {
			window.cartlumGiftAskOpen( from );
			return;
		}
		if ( busy ) {
			return;
		}
		busy = true;
		if ( btn ) {
			btn.setAttribute( 'aria-busy', 'true' );
		}
		var done = function () {
			busy = false;
			if ( btn ) {
				btn.removeAttribute( 'aria-busy' );
			}
		};
		( window.qrcode ? Promise.resolve() : script( D.qr ) )
			.then( function () {
				return script( D.card );
			} )
			.then( function () {
				done();
				if ( window.cartlumGiftAskOpen ) {
					window.cartlumGiftAskOpen( from );
				}
			}, done );
	}

	document.addEventListener( 'click', function ( e ) {
		var el = e.target.closest ? e.target.closest( '[data-cartlum-gift-ask], a[href$="#cartlum-gift-ask"]' ) : null;
		if ( ! el ) {
			return;
		}
		e.preventDefault();
		e.stopPropagation();
		open( el.getAttribute( 'data-cartlum-gift-ask' ) || 'link', el );
	}, true );

	var HEART = '<svg class="cartlum-gift-ask__heart" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="currentColor" d="M12 21s-7.5-4.6-10-9.3C.6 8.9 2.1 5 5.8 4.4c2.1-.3 4 .8 5 2.5h.4c1-1.7 2.9-2.8 5-2.5 3.7.6 5.2 4.5 3.8 7.3C19.5 16.4 12 21 12 21z"/></svg>';

	function ready( fn ) {
		if ( 'loading' === document.readyState ) {
			document.addEventListener( 'DOMContentLoaded', fn );
		} else {
			fn();
		}
	}

	ready( function () {
		// The note for whoever got a card.
		if ( new RegExp( '[?&]utm_source=' + D.source + '(&|$)' ).test( window.location.search ) ) {
			var sum = document.querySelector( '.summary.entry-summary' ) || document.querySelector( '.summary' ) || document.querySelector( 'form.cart' );
			if ( sum ) {
				var note = document.createElement( 'div' );
				note.className = 'cartlum-gift-ask-banner';
				var b = document.createElement( 'b' );
				b.textContent = W.bannerB;
				note.appendChild( b );
				note.appendChild( document.createElement( 'br' ) );
				note.appendChild( document.createTextNode( W.banner ) );
				if ( sum.tagName === 'FORM' ) {
					sum.parentNode.insertBefore( note, sum );
				} else {
					sum.insertBefore( note, sum.firstChild );
				}
			}
			post( { e: 'visit' } );
		}

		// The pill on the product photo.
		var gal = D.photo ? document.querySelector( '.woocommerce-product-gallery' ) : null;
		if ( gal ) {
			var pill = document.createElement( 'button' );
			pill.type = 'button';
			pill.className = 'cartlum-gift-ask__photo';
			pill.setAttribute( 'data-cartlum-gift-ask', 'photo' );
			pill.setAttribute( 'aria-label', W.button );
			pill.innerHTML = HEART + '<span></span>';
			pill.querySelector( 'span' ).textContent = W.pill;
			gal.appendChild( pill );
			var place = function () {
				var vp = gal.querySelector( '.flex-viewport' ) || gal.querySelector( '.woocommerce-product-gallery__image' );
				if ( ! vp ) {
					return;
				}
				var top = vp.offsetTop + vp.offsetHeight - pill.offsetHeight - 12;
				if ( top > 0 ) {
					pill.style.top = top + 'px';
				}
			};
			place();
			window.addEventListener( 'load', place );
			window.addEventListener( 'resize', place );
			setTimeout( place, 600 );
			setTimeout( place, 2000 );
		}
	} );
}() );
