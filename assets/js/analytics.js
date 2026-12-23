/**
 * Cartlum's store funnel, in the visitor's browser (so it works behind a page cache):
 * - remembers where the visitor came from in the cookie cartlum_src (a word such as "facebook", nothing
 *   about the person) for 30 days; a later visit from somewhere else replaces it, a direct visit does not;
 * - on a product page, counts one view of that product a day.
 */
( function () {
	'use strict';
	var cfg = window.cartlumStats || {};
	var name = 'cartlum_src';

	function sourceFor( value ) {
		value = String( value || '' ).toLowerCase();
		if ( ! value ) {
			return '';
		}
		var ai = cfg.ai || [];
		for ( var i = 0; i < ai.length; i++ ) {
			if ( value === ai[ i ] || value.slice( -ai[ i ].length - 1 ) === '.' + ai[ i ] ) {
				return 'ai';
			}
		}
		if ( /(chatgpt|perplexity|gemini|claude|copilot|deepseek)/.test( value ) ) {
			return 'ai';
		}
		var words = [
			[ 'instagram', /(^|[^a-z])(instagram|ig)([^a-z]|$)/ ],
			[ 'facebook', /(^|[^a-z])(facebook|fb|meta|messenger)([^a-z]|$)/ ],
			[ 'tiktok', /tiktok/ ],
			[ 'youtube', /(youtube|youtu\.be)/ ],
			[ 'google', /(^|[^a-z])google([^a-z]|$)/ ],
			[ 'whatsapp', /(whatsapp|wa\.me)/ ],
			[ 'sms', /(^|[^a-z])sms([^a-z]|$)/ ],
			[ 'email', /(e-?mail|newsletter)/ ]
		];
		for ( var j = 0; j < words.length; j++ ) {
			if ( words[ j ][ 1 ].test( value ) ) {
				return words[ j ][ 0 ];
			}
		}
		return '';
	}

	function cookie() {
		var m = document.cookie.match( /(?:^|;\s*)cartlum_src=([a-z_]+)/ );
		return m ? m[ 1 ] : '';
	}

	function remember() {
		var params = new URLSearchParams( window.location.search );
		var found = sourceFor( params.get( 'utm_source' ) );
		if ( ! found ) {
			if ( params.has( 'fbclid' ) ) {
				found = 'facebook';
			} else if ( params.has( 'ttclid' ) ) {
				found = 'tiktok';
			} else if ( params.has( 'gclid' ) || params.has( 'gbraid' ) || params.has( 'wbraid' ) ) {
				found = 'google';
			}
		}
		if ( ! found && document.referrer ) {
			var host = '';
			try {
				host = new URL( document.referrer ).hostname;
			} catch ( e ) {}
			if ( host && host !== window.location.hostname ) {
				found = sourceFor( host ) || 'other';
			}
		}
		if ( ! found ) {
			if ( cookie() ) {
				return;
			}
			found = 'direct';
		}
		var secure = 'https:' === window.location.protocol ? '; Secure' : '';
		document.cookie = name + '=' + found + '; Max-Age=' + 30 * 86400 + '; Path=/; SameSite=Lax' + secure;
	}

	function countView() {
		var id = parseInt( cfg.product, 10 );
		if ( ! id || ! cfg.url ) {
			return;
		}
		var today = new Date().toISOString().slice( 0, 10 );
		var seen = {};
		try {
			seen = JSON.parse( window.localStorage.getItem( 'cartlumSeen' ) || '{}' ) || {};
		} catch ( e ) {}
		if ( seen.day !== today ) {
			seen = { day: today, ids: [] };
		}
		if ( seen.ids.indexOf( id ) !== -1 ) {
			return;
		}
		var body = new FormData();
		body.append( 'product', String( id ) );
		var sent = false;
		if ( navigator.sendBeacon ) {
			sent = navigator.sendBeacon( cfg.url, body );
		}
		if ( ! sent && window.fetch ) {
			window.fetch( cfg.url, { method: 'POST', body: body, credentials: 'same-origin', keepalive: true } );
		}
		seen.ids.push( id );
		try {
			window.localStorage.setItem( 'cartlumSeen', JSON.stringify( seen ) );
		} catch ( e ) {}
	}

	remember();
	countView();
}() );
