/**
 * Dashboard screen.
 *
 * Copies the WP-CLI command shown in the cron-health card to the clipboard.
 */
( function () {
	var i18n = ( window.latwaittAdmin && latwaittAdmin.i18n ) || {};

	document.querySelectorAll( '.latwaitt-copy-btn' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			var code = btn.parentNode.querySelector( '.latwaitt-copy-target' );
			if ( ! code ) {
				return;
			}
			var text = code.textContent;
			var done = function () {
				var orig = btn.textContent;
				btn.textContent = i18n.copied || 'Copied!';
				setTimeout( function () {
					btn.textContent = orig;
				}, 1500 );
			};

			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( text ).then( done, function () {} );
			} else {
				var r = document.createRange();
				r.selectNode( code );
				window.getSelection().removeAllRanges();
				window.getSelection().addRange( r );
				try {
					document.execCommand( 'copy' );
					done();
				} catch ( e ) {}
				window.getSelection().removeAllRanges();
			}
		} );
	} );
} )();
