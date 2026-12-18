/**
 * Taxonomy Translation screen: selection, "Select all matching terms" and
 * queueing. What to translate, and whether subcategories come along, is
 * asked in the bulk translate window (admin.js, latwaittOpenTranslateModal).
 */
( function ( $ ) {
	'use strict';

	var $panel     = $( '.latwaitt-translations-panel[data-taxonomy]' );
	var taxonomy   = $panel.length ? String( $panel.data( 'taxonomy' ) || '' ) : '';
	var $matching  = $( '#latwaitt-terms-select-matching' );

	function i18n( key, fallback ) {
		return ( window.latwaittAdmin && latwaittAdmin.i18n && latwaittAdmin.i18n[ key ] ) || fallback;
	}

	// The shared "The request failed: …" message (admin.js), with a
	// fallback for when admin.js did not load.
	function requestError( xhr, statusText, err ) {
		if ( typeof window.latwaittRequestError === 'function' ) {
			return window.latwaittRequestError( xhr, statusText, err );
		}
		return i18n( 'requestFailed', 'The request failed: %s' ).replace( '%s', err || statusText || 'error' );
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
		// Core's common.js adds the dismiss button to notices it is told about.
		$( document ).trigger( 'wp-notice-added' );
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

	/**
	 * Show a term's languages as queued in place, as the Pages screen does,
	 * instead of reloading the screen. The self-refresh (admin.js) then
	 * replaces each pill with the server's own state, so a language that was
	 * in fact skipped goes back to what it was.
	 */
	function markQueued( termIds, langs ) {
		if ( typeof window.latwaittMarkLanguageQueued !== 'function' ) {
			return;
		}
		$.each( termIds, function ( _i, tid ) {
			$.each( langs, function ( _j, lc ) {
				var $cb = $( '.latwaitt-term-lang-cb[data-term-id="' + tid + '"][data-lang-code="' + lc + '"]' );
				if ( $cb.length && ! $cb.prop( 'disabled' ) ) {
					window.latwaittMarkLanguageQueued( $cb );
				}
			} );
		} );
	}

	/**
	 * Bring the screen up to date after something was queued, and keep it
	 * current until the jobs are done. No reload: on a host with few PHP
	 * workers a reload waits for the one a job holds.
	 */
	function followJobs() {
		if ( typeof window.latwaittStartActivityPolling === 'function' ) {
			window.latwaittStartActivityPolling( { refresh: true } );
		}
	}

	/**
	 * Queue terms for languages: one request with the whole selection. The
	 * server only records what was asked for and the cron prepares it
	 * (LATWAITT_Request_Queue), so the request is quick whatever the size and
	 * closing the tab afterwards loses nothing.
	 */
	function queueTermsBatched( termIds, targetLangs, againScope, $btn, $status, includeChildren ) {
		var origText = $btn.html();

		$btn.prop( 'disabled', true );
		if ( $status && $status.length ) {
			$status.text( i18n( 'queueing', 'Queueing…' ) );
		}

		function done() {
			$btn.prop( 'disabled', false ).html( origText );
			if ( $status && $status.length ) {
				$status.text( '' );
			}
		}

		$.ajax( {
			url: latwaittAdmin.ajax_url,
			type: 'POST',
			data: {
				action: 'latwaitt_queue_term_translations',
				_wpnonce: latwaittAdmin.nonce,
				taxonomy: taxonomy,
				term_ids: termIds.join( ',' ),
				target_languages: targetLangs,
				force_full: againScope !== '' ? 1 : 0,
				again_scope: againScope,
				include_children: includeChildren ? 1 : 0
			}
		} ).done( function ( res ) {
			done();
			if ( res && res.success && res.data ) {
				var msg = res.data.message || i18n( 'queued', 'Queued' );
				if ( Array.isArray( res.data.errors ) && res.data.errors.length ) {
					msg += ' (' + res.data.errors.slice( 0, 3 ).join( '; ' ) + ')';
				}
				showNotice( msg, 'success' );
				if ( Number( res.data.queued_count || 0 ) > 0 ) {
					markQueued( termIds, targetLangs );
				}
				followJobs();
			} else {
				showNotice( ( res && res.data && res.data.message ) ? res.data.message : i18n( 'queueFailed', 'The translation could not be queued.' ), 'error' );
			}
		} ).fail( function ( xhr, statusText, err ) {
			done();
			showNotice( requestError( xhr, statusText, err ), 'error' );
		} );
	}

	// Select-all table header / footer.
	$( document ).on( 'change', '#latwaitt-terms-select-all, #latwaitt-terms-select-all-foot', function () {
		var checked = $( this ).prop( 'checked' );
		$( '.latwaitt-term-cb, #latwaitt-terms-select-all, #latwaitt-terms-select-all-foot' ).prop( 'checked', checked );
		refreshMatchingBar();
	} );

	// Single row checkbox.
	$( document ).on( 'change', '.latwaitt-term-cb', syncSelectAllBoxes );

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

		// Missing translations only, as the Pages screen's row button. Translate
		// Again is the bulk translate window's: tick the row and use it.
		queueTermsBatched( [ tid ], langs, '', $btn, $( '#latwaitt-tax-status' ), false );
	} );

	/**
	 * The terms currently selected on the screen, for the Pro add-on's own
	 * actions (see README.md). Resolves to { ids: [...], taxonomy: '...' }.
	 *
	 * The ticked rows; or, while "Select all matching terms" is active, every
	 * term the screen's filters match, read from the server like Translate
	 * does. Subcategories are not added: "Include subcategories" belongs to the
	 * translate window and is applied by the server.
	 */
	window.latwaittSelectedTerms = function () {
		var deferred = $.Deferred();
		var selectAllMatching = $matching.length && $matching.attr( 'data-selected-all' ) === '1';

		if ( ! selectAllMatching ) {
			var ids = [];
			$( '.latwaitt-term-cb:checked' ).each( function () {
				ids.push( parseInt( $( this ).val(), 10 ) );
			} );
			deferred.resolve( { ids: ids, taxonomy: taxonomy } );
			return deferred.promise();
		}

		var filters = $matching.data( 'filters' ) || {};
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
			if ( res && res.success && res.data && Array.isArray( res.data.ids ) ) {
				deferred.resolve( { ids: res.data.ids.map( function ( id ) { return parseInt( id, 10 ); } ), taxonomy: filters.taxonomy || taxonomy } );
			} else {
				deferred.reject( ( res && res.data && res.data.message ) || i18n( 'loadFailed', 'The terms could not be loaded.' ) );
			}
		} ).fail( function ( xhr, statusText, err ) {
			deferred.reject( requestError( xhr, statusText, err ) );
		} );

		return deferred.promise();
	};

	/**
	 * Queue the selection after the translate window: one request when every
	 * selected term has the same languages ticked, otherwise one per language.
	 */
	function queueSelection( byLang, mode, includeChildren, $btn, $status ) {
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
			queueTermsBatched( firstIds, langKeys, mode, $btn, $status, includeChildren );
			return;
		}

		var idx = 0;
		var totalQueued = 0;
		var totalWaiting = 0;
		var waitingMessage = '';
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
					followJobs();
				} else if ( totalWaiting > 0 ) {
					showNotice( waitingMessage, 'info' );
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
					term_ids: byLang[ lc ].join( ',' ),
					target_languages: [ lc ],
					force_full: mode !== '' ? 1 : 0,
					again_scope: mode,
					include_children: includeChildren ? 1 : 0
				}
			} ).done( function ( res ) {
				if ( res && res.success && res.data ) {
					totalQueued += Number( res.data.queued_count || 0 );
					if ( Number( res.data.queued_count || 0 ) > 0 ) {
						markQueued( byLang[ lc ], [ lc ] );
					}
					if ( Number( res.data.already_waiting_count || 0 ) > 0 ) {
						totalWaiting += Number( res.data.already_waiting_count );
						waitingMessage = res.data.message || '';
					}
					if ( Array.isArray( res.data.errors ) ) {
						allErrors = allErrors.concat( res.data.errors );
					}
				} else if ( res && res.data && res.data.message ) {
					allErrors.push( res.data.message );
				}
				nextLang();
			} ).fail( function ( xhr, statusText, err ) {
				allErrors.push( requestError( xhr, statusText, err ) );
				nextLang();
			} );
		}

		nextLang();
	}

	/**
	 * Every term the filters match ("Select all matching terms"), then queued
	 * for the languages ticked on this page.
	 */
	function queueAllMatching( targetLangs, mode, includeChildren, $btn, $status ) {
		var filters = $matching.data( 'filters' ) || {};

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
				queueTermsBatched( res.data.ids, targetLangs, mode, $btn, $status, includeChildren );
			} else {
				$btn.prop( 'disabled', false );
				$status.text( '' );
				showNotice( ( res && res.data && res.data.message ) || i18n( 'loadFailed', 'The terms could not be loaded.' ), 'error' );
			}
		} ).fail( function ( xhr, statusText, err ) {
			$btn.prop( 'disabled', false );
			$status.text( '' );
			showNotice( requestError( xhr, statusText, err ), 'error' );
		} );
	}

	// Translate, from the bulk actions: checks the selection, then asks what
	// to translate in the window, which is the confirmation.
	$( document ).on( 'latwaitt:bulk-translate', function ( e, info ) {
		if ( ! info || info.screen !== 'taxonomy' || typeof window.latwaittOpenTranslateModal !== 'function' ) {
			return;
		}

		var $btn = info.$button;
		var $status = $( '#latwaitt-tax-status' );
		var selectAllMatching = $matching.length && $matching.attr( 'data-selected-all' ) === '1';

		if ( selectAllMatching ) {
			// Languages ticked on the visible page rows.
			var langSet = {};
			$( '.latwaitt-term-lang-cb:checked' ).not( ':disabled' ).each( function () {
				langSet[ $( this ).val() ] = true;
			} );
			var targetLangs = Object.keys( langSet );
			if ( ! targetLangs.length ) {
				showNotice( i18n( 'selectLanguage', 'Select at least one language to translate.' ), 'warning' );
				return;
			}

			window.latwaittOpenTranslateModal( {
				count: parseInt( $matching.data( 'total' ), 10 ) || 0,
				langs: targetLangs,
				$opener: $btn,
				onConfirm: function ( mode, extra ) {
					queueAllMatching( targetLangs, mode, !! ( extra && extra.includeChildren ), $btn, $status );
				}
			} );
			return;
		}

		// Standard selection: per-row chosen languages grouped by language.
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

		window.latwaittOpenTranslateModal( {
			count: termCount,
			langs: Object.keys( byLang ),
			$opener: $btn,
			onConfirm: function ( mode, extra ) {
				queueSelection( byLang, mode, !! ( extra && extra.includeChildren ), $btn, $status );
			}
		} );
	} );
} )( jQuery );
