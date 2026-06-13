/**
 * Clustova LLMs.txt & Markdown Generator - Admin Scripts
 *
 * Handles: copy to clipboard, live regenerate via REST, download triggers.
 *
 * @package Clustova LLMs.txt & Markdown Generator
 */

/* global jQuery, clstAdmin */

( function( $ ) {
	'use strict';

	$( function() {
		// Regenerate button (fetches fresh from REST and updates preview).
		$( '.clst-regenerate-btn' ).on( 'click', function( e ) {
			e.preventDefault();
			var $btn = $( this );
			var mode = $btn.data( 'mode' ) || 'standard';
			var $pre = $( '#clst-preview-' + mode );

			$btn.prop( 'disabled', true ).text( clstAdmin.strings.regenerating );

			$.ajax( {
				url: clstAdmin.restUrl + 'llms/regenerate',
				method: 'POST',
				beforeSend: function( xhr ) {
					xhr.setRequestHeader( 'X-WP-Nonce', clstAdmin.nonce );
				}
			} ).done( function() {
				// Re-fetch the preview content.
				$.ajax( {
					url: clstAdmin.restUrl + 'llms/preview?mode=' + mode,
					method: 'GET',
					beforeSend: function( xhr ) {
						xhr.setRequestHeader( 'X-WP-Nonce', clstAdmin.nonce );
					}
				} ).done( function( resp ) {
					if ( $pre.length && resp.content ) {
						$pre.text( resp.content );
					}
					$btn.text( 'Regenerate Cache' ).prop( 'disabled', false );
				} );
			} ).fail( function() {
				$btn.text( clstAdmin.strings.error ).prop( 'disabled', false );
			} );
		} );

		// Copy button for any [data-target].
		$( '.clst-copy-btn' ).on( 'click', function( e ) {
			e.preventDefault();
			var targetId = $( this ).data( 'target' );
			var $target = $( '#' + targetId );
			if ( ! $target.length ) {
				return;
			}

			var text = $target.text();

			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( text ).then( function() {
					var orig = $( e.currentTarget ).text();
					$( e.currentTarget ).text( clstAdmin.strings.copied );
					setTimeout( function() {
						$( e.currentTarget ).text( orig );
					}, 1400 );
				} );
			} else {
				// Fallback for older browsers.
				var $temp = $( '<textarea>' );
				$( 'body' ).append( $temp );
				$temp.val( text ).select();
				document.execCommand( 'copy' );
				$temp.remove();
				var orig = $( e.currentTarget ).text();
				$( e.currentTarget ).text( clstAdmin.strings.copied );
				setTimeout( function() {
					$( e.currentTarget ).text( orig );
				}, 1400 );
			}
		} );

		// Simple tab persistence (optional enhancement).
		$( '.nav-tab' ).on( 'click', function() {
			// The links already navigate; this is for future SPA if wanted.
		} );
	} );
}( jQuery ) );
