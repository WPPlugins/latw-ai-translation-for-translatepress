/**
 * String Translation screen: selection and the "what to translate" choice.
 *
 * The header and footer boxes toggle every row; a row's own "All Languages"
 * box toggles that row's target languages, skipping the ones with a job in
 * flight (those render disabled).
 *
 * Once every row of the page is ticked and the filters match more strings
 * than the page shows, a bar offers to select all of them. The choice lives
 * on that bar as data-selected-all, which admin.js reads when it queues:
 * the request then carries the filters instead of ids.
 *
 * Choosing a Translate Again mode ticks the languages that are already
 * translated too — replacing those is the point of it; going back to
 * "missing translations only" restores the screen's own defaults.
 */
( function ( $ ) {
	var $matching = $( '#latwaitt-strings-select-matching' );

	function setSelectAll( selected ) {
		if ( ! $matching.length ) {
			return;
		}
		$matching.attr( 'data-selected-all', selected ? '1' : '0' );
		$matching.find( '.latwaitt-select-matching-page' ).toggle( ! selected );
		$matching.find( '.latwaitt-select-matching-all' ).toggle( selected );
	}

	function refreshMatchingBar() {
		if ( ! $matching.length ) {
			return;
		}
		var $rows = $( '.latwaitt-string-cb' );
		var allTicked = $rows.length > 0 && $rows.length === $rows.filter( ':checked' ).length;

		if ( ! allTicked ) {
			setSelectAll( false );
		}
		$matching.toggle( allTicked );
	}

	$( document ).on( 'change', '#latwaitt-strings-select-all, #latwaitt-strings-select-all-foot', function () {
		var checked = $( this ).prop( 'checked' );
		$( '.latwaitt-string-cb, #latwaitt-strings-select-all, #latwaitt-strings-select-all-foot' ).prop( 'checked', checked );
		refreshMatchingBar();
	} );

	$( document ).on( 'change', '.latwaitt-string-cb', function () {
		var $rows = $( '.latwaitt-string-cb' );
		var allTicked = $rows.length === $rows.filter( ':checked' ).length;
		$( '#latwaitt-strings-select-all, #latwaitt-strings-select-all-foot' ).prop( 'checked', allTicked );
		refreshMatchingBar();
	} );

	$( document ).on( 'click', '#latwaitt-strings-select-matching-btn', function () {
		setSelectAll( true );
	} );

	$( document ).on( 'click', '#latwaitt-strings-select-matching-clear', function () {
		$( '.latwaitt-string-cb, #latwaitt-strings-select-all, #latwaitt-strings-select-all-foot' ).prop( 'checked', false );
		refreshMatchingBar();
	} );

	$( document ).on( 'change', '.latwaitt-string-select-all-langs', function () {
		var sid = $( this ).data( 'string-id' );
		var checked = $( this ).prop( 'checked' );
		$( '.latwaitt-target-lang-cb[data-string-id="' + sid + '"]' ).not( ':disabled' ).prop( 'checked', checked );
	} );

	$( document ).on( 'change', '#latwaitt-strings-mode', function () {
		var again = $( this ).val() !== '';

		$( '.latwaitt-target-lang-cb' ).not( ':disabled' ).each( function () {
			$( this ).prop( 'checked', again || $( this ).attr( 'data-state' ) !== 'translated' );
		} );

		$( '.latwaitt-string-select-all-langs' ).not( ':disabled' ).each( function () {
			var sid = $( this ).data( 'string-id' );
			var $langs = $( '.latwaitt-target-lang-cb[data-string-id="' + sid + '"]' ).not( ':disabled' );
			$( this ).prop( 'checked', $langs.length > 0 && $langs.length === $langs.filter( ':checked' ).length );
		} );
	} );
} )( jQuery );
