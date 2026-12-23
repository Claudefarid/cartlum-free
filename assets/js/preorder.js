/**
 * The pre-order line's dates, worked out again in the visitor's browser: a page cache may keep an old copy of the
 * product page, and "probable delivery" must count from today. A pre-order whose date has come hides its line.
 */
( function () {
	'use strict';
	function day( s ) {
		var p = s.split( '-' );
		return new Date( Date.UTC( +p[ 0 ], +p[ 1 ] - 1, +p[ 2 ] ) );
	}
	function plus( d, n ) {
		var x = new Date( d.getTime() );
		x.setUTCDate( x.getUTCDate() + n );
		return x;
	}
	function range( a, b, lang ) {
		var f = new Intl.DateTimeFormat( lang, { day: 'numeric', month: 'short', timeZone: 'UTC' } );
		if ( a.getTime() === b.getTime() ) {
			return f.format( a );
		}
		if ( a.getUTCMonth() === b.getUTCMonth() ) {
			return new Intl.DateTimeFormat( lang, { day: 'numeric', timeZone: 'UTC' } ).format( a ) + '–' + f.format( b );
		}
		return f.format( a ) + ' – ' + f.format( b );
	}
	var now = new Date();
	var today = new Date( Date.UTC( now.getFullYear(), now.getMonth(), now.getDate() ) );
	var lang = document.documentElement.lang || 'en';
	if ( /^en/i.test( lang ) ) {
		lang = 'en-GB'; // "28–30 Dec", the same as the page itself.
	}
	Array.prototype.forEach.call( document.querySelectorAll( '.cartlum-preorder[data-text]' ), function ( el ) {
		try {
			var from = el.getAttribute( 'data-from' );
			var days = parseInt( el.getAttribute( 'data-days' ), 10 );
			var ship;
			if ( from ) {
				ship = day( from );
				if ( ship.getTime() <= today.getTime() ) {
					el.hidden = true;
					return;
				}
			} else if ( days > 0 ) {
				ship = plus( today, days );
			} else {
				return;
			}
			var a = plus( ship, parseInt( el.getAttribute( 'data-in' ), 10 ) || 0 );
			var b = plus( ship, parseInt( el.getAttribute( 'data-out' ), 10 ) || 0 );
			el.textContent = el.getAttribute( 'data-text' ).replace( '%s', range( a, b, lang ) );
		} catch ( e ) {}
	} );
}() );
