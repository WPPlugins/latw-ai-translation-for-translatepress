/**
 * String Translation screen: the "select all" checkboxes.
 *
 * The header and footer boxes toggle every row; a row's own "All Languages"
 * box toggles that row's target languages, skipping the ones already
 * translated (those render disabled).
 */
( function ( $ ) {
	$( document ).on( 'change', '#latwaitt-strings-select-all, #latwaitt-strings-select-all-foot', function () {
		var checked = $( this ).prop( 'checked' );
		$( '.latwaitt-string-cb, #latwaitt-strings-select-all, #latwaitt-strings-select-all-foot' ).prop( 'checked', checked );
	} );

	$( document ).on( 'change', '.latwaitt-string-select-all-langs', function () {
		var sid = $( this ).data( 'string-id' );
		var checked = $( this ).prop( 'checked' );
		$( '.latwaitt-target-lang-cb[data-string-id="' + sid + '"]' ).not( ':disabled' ).prop( 'checked', checked );
	} );
} )( jQuery );
