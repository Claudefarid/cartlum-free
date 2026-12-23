/**
 * The product edit screen: the video picked from the media library, and the pre-order's date or days shown by its mode.
 */
jQuery( function ( $ ) {
	'use strict';
	var frame;
	$( document ).on( 'click', '.cartlum-video-pick', function ( e ) {
		e.preventDefault();
		if ( ! frame ) {
			frame = wp.media( { title: ( window.cartlumProductMedia || {} ).title || '', library: { type: 'video' }, multiple: false } );
			frame.on( 'select', function () {
				var file = frame.state().get( 'selection' ).first().toJSON();
				$( '#cartlum_video' ).val( ( file.url || '' ).replace( /^http:/, 'https:' ) ).trigger( 'change' );
			} );
		}
		frame.open();
	} );
	function mode() {
		var m = $( '#cartlum_preorder' ).val();
		$( '.cartlum_preorder_from_field' ).toggle( 'date' === m );
		$( '.cartlum_preorder_days_field' ).toggle( 'days' === m );
	}
	$( document ).on( 'change', '#cartlum_preorder', mode );
	mode();
} );
