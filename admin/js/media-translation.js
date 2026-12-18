/**
 * Media screen: selection, "Select all matching images", queueing through
 * the bulk translate window (admin.js), and the read-only preview of one image.
 *
 * Translate Selected sends the ticked images with the union of the languages
 * ticked in their rows. With "select all that match" the request carries the
 * screen's filters instead of ids and the server lists the images again; the
 * server also resolves the images' texts to TranslatePress originals and
 * sends each distinct text once, so nothing here counts or de-duplicates.
 */
( function ( $ ) {
	'use strict';

	var $matching = $( '#latwaitt-media-select-matching' );
	var preview   = { xhr: null, opener: null };

	function shared( key, fallback ) {
		return ( window.latwaittAdmin && latwaittAdmin.i18n && latwaittAdmin.i18n[ key ] ) || fallback;
	}

	// The shared "The request failed: …" message (admin.js), with a
	// fallback for when admin.js did not load.
	function requestError( xhr, statusText, err ) {
		if ( typeof window.latwaittRequestError === 'function' ) {
			return window.latwaittRequestError( xhr, statusText, err );
		}
		return shared( 'requestFailed', 'The request failed: %s' ).replace( '%s', err || statusText || 'error' );
	}

	function own( key, fallback ) {
		return ( window.latwaittMedia && latwaittMedia.i18n && latwaittMedia.i18n[ key ] ) || fallback;
	}

	function esc( text ) {
		return String( text == null ? '' : text )
			.replace( /&/g, '&amp;' ).replace( /</g, '&lt;' ).replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' ).replace( /'/g, '&#39;' );
	}

	// A translation comes from TranslatePress, which stores the HTML it found
	// on the page ("&" as "&amp;"): decoded before it is escaped for display.
	// A detached <textarea> decodes entities and keeps markup as literal text.
	function decodeEntities( text ) {
		var t = document.createElement( 'textarea' );
		t.innerHTML = String( text == null ? '' : text );
		return t.value;
	}

	function showNotice( message, type ) {
		var $notice = $( '<div class="notice is-dismissible latwaitt-media-notice"><p></p></div>' ).addClass( 'notice-' + ( type || 'info' ) );
		$notice.find( 'p' ).text( message );
		$( '.latwaitt-media-notice' ).remove();
		var $end = $( '.wrap .wp-header-end' ).first();
		if ( $end.length ) {
			$end.after( $notice );
		} else {
			$( '.wrap' ).first().prepend( $notice );
		}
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
		var $rows = $( '.latwaitt-media-cb' );
		var allTicked = $rows.length > 0 && $rows.length === $rows.filter( ':checked' ).length;

		$( '#latwaitt-media-select-all, #latwaitt-media-select-all-foot' ).prop( 'checked', allTicked );

		if ( ! $matching.length ) {
			return;
		}
		if ( ! allTicked ) {
			setSelectAll( false );
		}
		$matching.toggle( allTicked );
	}

	$( document ).on( 'change', '#latwaitt-media-select-all, #latwaitt-media-select-all-foot', function () {
		$( '.latwaitt-media-cb' ).prop( 'checked', $( this ).prop( 'checked' ) );
		refreshMatchingBar();
	} );

	$( document ).on( 'change', '.latwaitt-media-cb', refreshMatchingBar );

	$( document ).on( 'click', '#latwaitt-media-select-matching-btn', function () {
		setSelectAll( true );
	} );

	$( document ).on( 'click', '#latwaitt-media-select-matching-clear', function () {
		$( '.latwaitt-media-cb' ).prop( 'checked', false );
		refreshMatchingBar();
	} );

	// Translate, from the bulk actions: checks the selection, then asks what
	// to translate in the window, which is the confirmation.
	$( document ).on( 'latwaitt:bulk-translate', function ( e, info ) {
		if ( ! info || info.screen !== 'media' ) {
			return;
		}

		var $btn = info.$button;
		var $status = $( '#latwaitt-media-status' );
		var selectAll = $matching.length > 0 && $matching.attr( 'data-selected-all' ) === '1';

		var ids = $( '.latwaitt-media-cb:checked' ).map( function () {
			return parseInt( $( this ).val(), 10 );
		} ).get();

		if ( ! ids.length ) {
			showNotice( own( 'selectImages', 'Select at least one image to translate.' ), 'warning' );
			return;
		}

		// Languages: those ticked in the selected rows (on this page, with
		// "select all that match").
		var langSet = {};
		$( '.latwaitt-media-lang-cb:checked' ).not( ':disabled' ).each( function () {
			if ( ids.indexOf( parseInt( $( this ).attr( 'data-attachment-id' ), 10 ) ) !== -1 ) {
				langSet[ $( this ).val() ] = true;
			}
		} );
		var langs = Object.keys( langSet );

		if ( ! langs.length ) {
			showNotice( shared( 'selectLanguage', 'Select at least one language to translate.' ), 'warning' );
			return;
		}

		var count = selectAll ? ( parseInt( $matching.attr( 'data-total' ), 10 ) || ids.length ) : ids.length;

		if ( typeof window.latwaittOpenTranslateModal !== 'function' ) {
			return;
		}

		window.latwaittOpenTranslateModal( { count: count, langs: langs, $opener: $btn, onConfirm: function ( mode ) {
			var data = {
				action: 'latwaitt_queue_media_translations',
				_wpnonce: latwaittAdmin.nonce,
				target_langs: langs,
				force_full: mode !== '' ? 1 : 0,
				again_scope: mode
			};

			if ( selectAll ) {
				data.select_all = 1;
				data.filters = JSON.parse( $matching.attr( 'data-filters' ) || '{}' );
			} else {
				data.attachment_ids = ids;
			}

			$btn.prop( 'disabled', true );
			$status.text( shared( 'queueing', 'Queueing…' ) );

			$.ajax( {
				url: latwaittAdmin.ajax_url,
				type: 'POST',
				data: data
			} ).done( function ( res ) {
				if ( res && res.success && res.data ) {
					// admin.js shows this message once the screen has reloaded.
					try {
						window.sessionStorage.setItem( 'latwaittNotice', res.data.message || '' );
					} catch ( err ) {}
					window.location.reload();
					return;
				}
				showNotice( ( res && res.data && res.data.message ) || shared( 'queueFailed', 'The translation could not be queued.' ), 'error' );
				$btn.prop( 'disabled', false );
				$status.text( '' );
			} ).fail( function ( xhr, statusText, err ) {
				showNotice( requestError( xhr, statusText, err ), 'error' );
				$btn.prop( 'disabled', false );
				$status.text( '' );
			} );
		} } );
	} );

	/* ---------------------------------------------------------------
	 * Preview: one image's texts and their translations. Read-only.
	 * ------------------------------------------------------------- */

	function ensureModal() {
		var $m = $( '#latwaitt-media-preview-modal' );
		if ( $m.length ) {
			return $m;
		}

		$m = $(
			'<div id="latwaitt-media-preview-modal" class="latwaitt-modal latwaitt-preview" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="latwaitt-media-preview-title">' +
				'<div class="latwaitt-modal-overlay"></div>' +
				'<div class="latwaitt-modal-content" style="max-width:1100px;">' +
					'<div class="latwaitt-modal-header">' +
						'<h2 id="latwaitt-media-preview-title"></h2>' +
						'<button type="button" class="latwaitt-modal-close" aria-label="' + esc( shared( 'close', 'Close' ) ) + '">×</button>' +
					'</div>' +
					'<div class="latwaitt-modal-body">' +
						'<div class="latwaitt-preview-table"></div>' +
						'<p class="latwaitt-preview-readonly">' + esc( shared( 'previewReadOnly', 'Read-only. Nothing is sent or changed here; to correct a translation, use TranslatePress’s translation editor.' ) ) + '</p>' +
					'</div>' +
				'</div>' +
			'</div>'
		).appendTo( 'body' );

		$m.find( '.latwaitt-modal-overlay, .latwaitt-modal-close' ).on( 'click', closePreview );
		$( document ).on( 'keydown', function ( e ) {
			if ( e.key === 'Escape' && $m.is( ':visible' ) ) {
				closePreview();
			}
		} );

		return $m;
	}

	function closePreview() {
		if ( preview.xhr ) {
			preview.xhr.abort();
		}
		$( '#latwaitt-media-preview-modal' ).fadeOut( 150 );
		if ( preview.opener ) {
			$( preview.opener ).trigger( 'focus' );
		}
	}

	function statusLabel( status ) {
		var keys = {
			missing: [ 'statusMissing', 'Not translated' ],
			machine: [ 'statusMachine', 'Translated automatically' ],
			latw: [ 'statusLatw', 'Translated with LATW' ],
			manual: [ 'statusManual', 'Translated by hand' ]
		};
		var k = keys[ status ] || keys.missing;
		return shared( k[ 0 ], k[ 1 ] );
	}

	function fieldLabel( field ) {
		var keys = {
			title: [ 'fieldTitle', 'Title' ],
			alt: [ 'fieldAlt', 'Alt text' ],
			caption: [ 'fieldCaption', 'Caption' ],
			description: [ 'fieldDesc', 'Description' ]
		};
		var k = keys[ field ] || [ '', field ];
		return own( k[ 0 ], k[ 1 ] );
	}

	function renderPreview( data ) {
		var head = '<th>' + esc( own( 'colField', 'Text of the image' ) ) + '</th>' +
			'<th>' + esc( own( 'colText', 'Text' ) ) + '</th>' +
			'<th>' + esc( own( 'colCollected', 'TranslatePress' ) ) + '</th>';

		$.each( data.langs, function ( _i, l ) {
			head += '<th>' + esc( l.label ) + '</th>';
		} );

		var rows = '';
		$.each( data.fields, function ( _i, f ) {
			var text;
			var collected;

			if ( f.text === '' ) {
				text = '<span class="latwaitt-preview-none">' + esc( own( 'empty', 'Empty' ) ) + '</span>';
				collected = '<span class="latwaitt-preview-none">—</span>';
			} else if ( f.file_name ) {
				text = '<div class="latwaitt-preview-text">' + esc( f.text ) + '</div>';
				collected = '<span class="latwaitt-preview-none">' + esc( own( 'fileName', 'A file name, not translated' ) ) + '</span>';
			} else {
				text = '<div class="latwaitt-preview-text">' + esc( f.text ) + '</div>';
				collected = f.collected
					? '<span class="latwaitt-preview-send is-send">' + esc( own( 'collected', 'Collected' ) ) + '</span>'
					: '<span class="latwaitt-preview-send">' + esc( own( 'notCollected', 'Not collected' ) ) + '</span>';
			}

			var cells = '';
			$.each( data.langs, function ( _j, l ) {
				if ( ! f.collected ) {
					cells += '<td><span class="latwaitt-preview-none">—</span></td>';
					return;
				}
				var t = f.translations[ l.code ] || { translation: '', status: 'missing' };
				cells += '<td>' +
					'<span class="latwaitt-preview-status is-' + esc( t.status ) + '">' + esc( statusLabel( t.status ) ) + '</span>' +
					( t.translation !== '' ? '<div class="latwaitt-preview-text">' + esc( decodeEntities( t.translation ) ) + '</div>' : '' ) +
					'</td>';
			} );

			rows += '<tr><td><strong>' + esc( fieldLabel( f.field ) ) + '</strong></td><td>' + text + '</td><td>' + collected + '</td>' + cells + '</tr>';
		} );

		$( '#latwaitt-media-preview-modal .latwaitt-preview-table' ).html(
			'<table class="wp-list-table widefat fixed striped"><thead><tr>' + head + '</tr></thead><tbody>' + rows + '</tbody></table>'
		);
	}

	$( document ).on( 'click', '.latwaitt-media-preview', function ( e ) {
		e.preventDefault();

		var $btn = $( this );
		var id = parseInt( $btn.attr( 'data-attachment-id' ), 10 ) || 0;
		if ( ! id ) {
			return;
		}

		preview.opener = this;

		var $m = ensureModal();
		$( '#latwaitt-media-preview-title' ).text( own( 'previewTitle', 'Texts of “%s”' ).replace( '%s', $.trim( $btn.closest( 'tr' ).find( '.row-title' ).first().text() ) ) );
		$m.find( '.latwaitt-preview-table' ).html( '<p>' + esc( shared( 'loading', 'Loading…' ) ) + '</p>' );
		$m.fadeIn( 150 );
		$m.find( '.latwaitt-modal-close' ).trigger( 'focus' );

		if ( preview.xhr ) {
			preview.xhr.abort();
		}

		preview.xhr = $.ajax( {
			url: latwaittAdmin.ajax_url,
			type: 'POST',
			data: { action: 'latwaitt_preview_media', _wpnonce: latwaittAdmin.nonce, attachment_id: id }
		} ).done( function ( res ) {
			if ( ! res || ! res.success || ! res.data ) {
				$m.find( '.latwaitt-preview-table' ).html( '<p class="latwaitt-text-error">' + esc( res && res.data && res.data.message ? res.data.message : shared( 'error', 'Error' ) ) + '</p>' );
				return;
			}
			$( '#latwaitt-media-preview-title' ).text( own( 'previewTitle', 'Texts of “%s”' ).replace( '%s', res.data.title ) );
			renderPreview( res.data );
		} ).fail( function ( xhr, statusText, err ) {
			if ( statusText === 'abort' ) {
				return;
			}
			$m.find( '.latwaitt-preview-table' ).html( '<p class="latwaitt-text-error">' + esc( requestError( xhr, statusText, err ) ) + '</p>' );
		} );
	} );
} )( jQuery );
