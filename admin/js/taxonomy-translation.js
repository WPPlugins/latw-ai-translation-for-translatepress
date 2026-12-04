/**
 * Taxonomy Translation screen: selection, hierarchical parent → child
 * selection, "Select all matching terms", Translate Again modes and queueing.
 */
( function ( $ ) {
	'use strict';

	var BATCH_SIZE = 10;
	var $panel     = $( '.latwaitt-translations-panel[data-taxonomy]' );
	var taxonomy   = $panel.length ? String( $panel.data( 'taxonomy' ) || '' ) : '';
	var $matching  = $( '#latwaitt-terms-select-matching' );

	function i18n( key, fallback ) {
		return ( window.latwaittAdmin && latwaittAdmin.i18n && latwaittAdmin.i18n[ key ] ) || fallback;
	}

	function showNotice( message, type ) {
		var cls = 'notice notice-' + ( type || 'info' ) + ' is-dismissible latwaitt-tax-notice';
		$( '.latwaitt-tax-notice' ).remove();
		var $notice = $( '<div class="' + cls + '"><p></p></div>' );
		$notice.find( 'p' ).text( message );
		var $end = $( '.wrap .wp-header-end' ).first();
		if ( $end.length ) {
			$end.after( $notice );
		} else {
			$( '.wrap' ).first().prepend( $notice );
		}
	}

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
		var $rows = $( '.latwaitt-term-cb' );
		var allTicked = $rows.length > 0 && $rows.length === $rows.filter( ':checked' ).length;
		if ( ! allTicked ) {
			setSelectAll( false );
		}
		$matching.toggle( allTicked );
	}

	function syncSelectAllBoxes() {
		var $rows = $( '.latwaitt-term-cb' );
		var allTicked = $rows.length > 0 && $rows.length === $rows.filter( ':checked' ).length;
		$( '#latwaitt-terms-select-all, #latwaitt-terms-select-all-foot' ).prop( 'checked', allTicked );
		refreshMatchingBar();
	}

	function confirmDialog( message, onOk ) {
		if ( typeof window.latwaittConfirm === 'function' ) {
			window.latwaittConfirm( message ).then( function ( ok ) {
				if ( ok ) {
					onOk();
				}
			} );
			return;
		}
		onOk();
	}

	function queueTermsBatched( termIds, targetLangs, againScope, $btn, $status ) {
		var forceFull = againScope !== '' ? 1 : 0;
		var total = termIds.length;
		var queued = 0;
		var upToDate = 0;
		var errors = [];
		var offset = 0;
		var origText = $btn.html();

		$btn.prop( 'disabled', true );
		if ( $status && $status.length ) {
			$status.text( i18n( 'queueing', 'Queueing…' ) );
		}

		function nextBatch() {
			if ( offset >= total ) {
				$btn.prop( 'disabled', false ).html( origText );
				if ( $status && $status.length ) {
					$status.text( '' );
				}

				if ( queued > 0 ) {
					var msg = i18n( 'batchQueued', '%1$d translation(s) added to the queue. %2$d had nothing to replace and were skipped.' )
						.replace( '%1$d', queued )
						.replace( '%2$d', upToDate );
					if ( upToDate === 0 ) {
						msg = i18n( 'termsQueued', '%d translation(s) added to the queue.' ).replace( '%d', queued );
					}
					if ( errors.length ) {
						msg += ' (' + errors.slice( 0, 3 ).join( '; ' ) + ')';
					}
					showNotice( msg, 'success' );
					window.setTimeout( function () {
						window.location.reload();
					}, 900 );
				} else if ( upToDate > 0 ) {
					showNotice( errors.length ? errors.join( '; ' ) : i18n( 'termsUpToDate', 'Nothing left to translate in the selected languages.' ), 'info' );
				} else {
					showNotice( errors.length ? errors.join( '; ' ) : i18n( 'queueFailed', 'The translation could not be queued.' ), 'error' );
				}
				return;
			}

			var slice = termIds.slice( offset, offset + BATCH_SIZE );
			offset += slice.length;

			if ( total > BATCH_SIZE && $status && $status.length ) {
				$status.text(
					i18n( 'queueingProgress', 'Queueing %1$d of %2$d…' )
						.replace( '%1$d', Math.min( offset, total ) )
						.replace( '%2$d', total )
				);
			}

			$.ajax( {
				url: latwaittAdmin.ajax_url,
				type: 'POST',
				data: {
					action: 'latwaitt_queue_term_translations',
					_wpnonce: latwaittAdmin.nonce,
					taxonomy: taxonomy,
					term_ids: slice,
					target_languages: targetLangs,
					force_full: forceFull,
					again_scope: againScope
				}
			} ).done( function ( res ) {
				if ( res && res.success && res.data ) {
					queued += Number( res.data.queued_count || 0 );
					upToDate += Number( res.data.up_to_date_count || 0 );
					if ( total <= BATCH_SIZE && res.data.message && queued === 0 && upToDate > 0 ) {
						errors.push( res.data.message );
					}
					if ( Array.isArray( res.data.errors ) && res.data.errors.length ) {
						errors = errors.concat( res.data.errors );
					}
				} else {
					var errMsg = ( res && res.data && res.data.message ) ? res.data.message : i18n( 'queueFailed', 'The translation could not be queued.' );
					errors.push( errMsg );
				}
				nextBatch();
			} ).fail( function ( xhr, statusText ) {
				errors.push( i18n( 'requestFailed', 'The request failed: %s' ).replace( '%s', statusText || 'error' ) );
				nextBatch();
			} );
		}

		nextBatch();
	}

	// Select-all table header / footer.
	$( document ).on( 'change', '#latwaitt-terms-select-all, #latwaitt-terms-select-all-foot', function () {
		var checked = $( this ).prop( 'checked' );
		$( '.latwaitt-term-cb, #latwaitt-terms-select-all, #latwaitt-terms-select-all-foot' ).prop( 'checked', checked );
		refreshMatchingBar();
	} );

	// Single row checkbox (+ optional cascade to visible descendants).
	$( document ).on( 'change', '.latwaitt-term-cb', function () {
		var $cb = $( this );
		if ( $( '#latwaitt-tax-include-children' ).prop( 'checked' ) ) {
			var tid = String( $cb.val() );
			var checked = $cb.prop( 'checked' );
			$( '#latwaitt-terms-table tbody tr' ).each( function () {
				var ancestors = String( $( this ).attr( 'data-ancestors' ) || '' ).split( ',' );
				if ( ancestors.indexOf( tid ) !== -1 ) {
					$( this ).find( '.latwaitt-term-cb' ).prop( 'checked', checked );
				}
			} );
		}
		syncSelectAllBoxes();
	} );

	$( document ).on( 'click', '#latwaitt-terms-select-matching-btn', function () {
		setSelectAll( true );
	} );

	$( document ).on( 'click', '#latwaitt-terms-select-matching-clear', function () {
		$( '.latwaitt-term-cb, #latwaitt-terms-select-all, #latwaitt-terms-select-all-foot' ).prop( 'checked', false );
		refreshMatchingBar();
	} );

	// Per-row "All Languages" toggle.
	$( document ).on( 'change', '.latwaitt-term-select-all-langs', function () {
		var tid = $( this ).data( 'term-id' );
		var checked = $( this ).prop( 'checked' );
		$( '.latwaitt-term-lang-cb[data-term-id="' + tid + '"]' ).not( ':disabled' ).prop( 'checked', checked );
	} );

	// Keep row's "All Languages" box in sync with individual language checkboxes.
	$( document ).on( 'change', '.latwaitt-term-lang-cb', function () {
		var tid = $( this ).data( 'term-id' );
		var $langs = $( '.latwaitt-term-lang-cb[data-term-id="' + tid + '"]' ).not( ':disabled' );
		var allChecked = $langs.length > 0 && $langs.length === $langs.filter( ':checked' ).length;
		$( '.latwaitt-term-select-all-langs[data-term-id="' + tid + '"]' ).prop( 'checked', allChecked );
	} );

	// Mode selector: Translate Again ticks already-translated languages too.
	$( document ).on( 'change', '#latwaitt-tax-mode', function () {
		var again = $( this ).val() !== '';

		$( '.latwaitt-term-lang-cb' ).not( ':disabled' ).each( function () {
			$( this ).prop( 'checked', again || $( this ).attr( 'data-state' ) !== 'translated' );
		} );

		$( '.latwaitt-term-select-all-langs' ).not( ':disabled' ).each( function () {
			var tid = $( this ).data( 'term-id' );
			var $langs = $( '.latwaitt-term-lang-cb[data-term-id="' + tid + '"]' ).not( ':disabled' );
			$( this ).prop( 'checked', $langs.length > 0 && $langs.length === $langs.filter( ':checked' ).length );
		} );
	} );

	// Single-row Translate button.
	$( document ).on( 'click', '.latwaitt-translate-term-btn', function () {
		var $btn = $( this );
		var tid = parseInt( $btn.data( 'term-id' ), 10 );
		var langs = [];

		$( '.latwaitt-term-lang-cb[data-term-id="' + tid + '"]:checked' ).not( ':disabled' ).each( function () {
			langs.push( $( this ).val() );
		} );

		if ( ! langs.length ) {
			showNotice( i18n( 'selectLanguage', 'Select at least one language to translate.' ), 'warning' );
			return;
		}

		var mode = String( $( '#latwaitt-tax-mode' ).val() || '' );
		var $status = $( '#latwaitt-tax-status' );

		if ( mode !== '' ) {
			var key = mode === 'all' ? 'termsAgainConfirm' : ( mode === 'keep_latw' ? 'termsAgainConfirmKeepLatw' : 'termsAgainConfirmMachine' );
			confirmDialog( i18n( key, 'Translate %d term(s) again?' ).replace( '%d', 1 ), function () {
				queueTermsBatched( [ tid ], langs, mode, $btn, $status );
			} );
			return;
		}

		queueTermsBatched( [ tid ], langs, '', $btn, $status );
	} );

	// Bulk "Translate Selected" button.
	$( document ).on( 'click', '#latwaitt-translate-terms-btn', function () {
		var $btn = $( this );
		var $status = $( '#latwaitt-tax-status' );
		var mode = String( $( '#latwaitt-tax-mode' ).val() || '' );
		var selectAllMatching = $matching.length && $matching.attr( 'data-selected-all' ) === '1';

		if ( selectAllMatching ) {
			// Gather ticked target languages from the visible page rows.
			var langSet = {};
			$( '.latwaitt-term-lang-cb:checked' ).not( ':disabled' ).each( function () {
				langSet[ $( this ).val() ] = true;
			} );
			var targetLangs = Object.keys( langSet );
			if ( ! targetLangs.length ) {
				showNotice( i18n( 'selectLanguage', 'Select at least one language to translate.' ), 'warning' );
				return;
			}

			var filters = $matching.data( 'filters' ) || {};
			var total = parseInt( $matching.data( 'total' ), 10 ) || 0;
			var confirmKey = mode === 'all'
				? 'termsAgainConfirm'
				: ( mode === 'keep_latw' ? 'termsAgainConfirmKeepLatw' : ( mode === 'machine' ? 'termsAgainConfirmMachine' : 'termsQueueConfirm' ) );

			confirmDialog( i18n( confirmKey, 'Queue %d term(s) for translation?' ).replace( '%d', total ), function () {
				$btn.prop( 'disabled', true );
				$status.text( i18n( 'loading', 'Loading…' ) );

				$.ajax( {
					url: latwaittAdmin.ajax_url,
					type: 'POST',
					data: {
						action: 'latwaitt_get_matching_term_ids',
						_wpnonce: latwaittAdmin.nonce,
						taxonomy: filters.taxonomy || taxonomy,
						status_filter: filters.status_filter || '',
						s: filters.s || ''
					}
				} ).done( function ( res ) {
					if ( res && res.success && res.data && Array.isArray( res.data.ids ) && res.data.ids.length ) {
						queueTermsBatched( res.data.ids, targetLangs, mode, $btn, $status );
					} else {
						$btn.prop( 'disabled', false );
						$status.text( '' );
						showNotice( ( res && res.data && res.data.message ) || i18n( 'loadFailed', 'The terms could not be loaded.' ), 'error' );
					}
				} ).fail( function ( xhr, statusText ) {
					$btn.prop( 'disabled', false );
					$status.text( '' );
					showNotice( i18n( 'requestFailed', 'The request failed: %s' ).replace( '%s', statusText || 'error' ), 'error' );
				} );
			} );
			return;
		}

		// Standard selection: per-row chosen languages grouped by language set.
		var byLang = {};
		var termCount = 0;

		$( '.latwaitt-term-cb:checked' ).each( function () {
			var tid = parseInt( $( this ).val(), 10 );
			var rowLangs = [];
			$( '.latwaitt-term-lang-cb[data-term-id="' + tid + '"]:checked' ).not( ':disabled' ).each( function () {
				rowLangs.push( $( this ).val() );
			} );
			if ( rowLangs.length ) {
				termCount++;
				rowLangs.forEach( function ( lc ) {
					if ( ! byLang[ lc ] ) {
						byLang[ lc ] = [];
					}
					byLang[ lc ].push( tid );
				} );
			}
		} );

		if ( termCount === 0 ) {
			var anyRow = $( '.latwaitt-term-cb:checked' ).length > 0;
			showNotice(
				anyRow
					? i18n( 'selectLanguage', 'Select at least one language to translate.' )
					: i18n( 'selectTerms', 'Select at least one term to translate.' ),
				'warning'
			);
			return;
		}

		var confirmKey2 = mode === 'all'
			? 'termsAgainConfirm'
			: ( mode === 'keep_latw' ? 'termsAgainConfirmKeepLatw' : ( mode === 'machine' ? 'termsAgainConfirmMachine' : 'termsQueueConfirm' ) );

		confirmDialog( i18n( confirmKey2, 'Queue %d term(s) for translation?' ).replace( '%d', termCount ), function () {
			// If every selected term shares the exact same language set, send in one batched flow.
			var langKeys = Object.keys( byLang );
			var allSame = true;
			var firstIds = byLang[ langKeys[ 0 ] ];
			for ( var i = 1; i < langKeys.length; i++ ) {
				if ( byLang[ langKeys[ i ] ].length !== firstIds.length ) {
					allSame = false;
					break;
				}
			}

			if ( allSame ) {
				queueTermsBatched( firstIds, langKeys, mode, $btn, $status );
				return;
			}

			// Otherwise dispatch language by language sequentially.
			var idx = 0;
			var totalQueued = 0;
			var totalSkipped = 0;
			var allErrors = [];
			var origHtml = $btn.html();
			$btn.prop( 'disabled', true );
			$status.text( i18n( 'queueing', 'Queueing…' ) );

			function nextLang() {
				if ( idx >= langKeys.length ) {
					$btn.prop( 'disabled', false ).html( origHtml );
					$status.text( '' );
					if ( totalQueued > 0 ) {
						showNotice( i18n( 'termsQueued', '%d translation(s) added to the queue.' ).replace( '%d', totalQueued ), 'success' );
						window.setTimeout( function () { window.location.reload(); }, 900 );
					} else if ( totalSkipped > 0 ) {
						showNotice( i18n( 'termsUpToDate', 'Nothing left to translate in the selected languages.' ), 'info' );
					} else {
						showNotice( allErrors.length ? allErrors.join( '; ' ) : i18n( 'queueFailed', 'The translation could not be queued.' ), 'error' );
					}
					return;
				}
				var lc = langKeys[ idx++ ];
				$.ajax( {
					url: latwaittAdmin.ajax_url,
					type: 'POST',
					data: {
						action: 'latwaitt_queue_term_translations',
						_wpnonce: latwaittAdmin.nonce,
						taxonomy: taxonomy,
						term_ids: byLang[ lc ],
						target_languages: [ lc ],
						force_full: mode !== '' ? 1 : 0,
						again_scope: mode
					}
				} ).done( function ( res ) {
					if ( res && res.success && res.data ) {
						totalQueued += Number( res.data.queued_count || 0 );
						totalSkipped += Number( res.data.up_to_date_count || 0 );
						if ( Array.isArray( res.data.errors ) ) {
							allErrors = allErrors.concat( res.data.errors );
						}
					} else if ( res && res.data && res.data.message ) {
						allErrors.push( res.data.message );
					}
					nextLang();
				} ).fail( function ( xhr, statusText ) {
					allErrors.push( i18n( 'requestFailed', 'The request failed: %s' ).replace( '%s', statusText || 'error' ) );
					nextLang();
				} );
			}

			nextLang();
		} );
	} );
} )( jQuery );
