/**
 * LATW AI Translation for TranslatePress — confirmation dialog in the plugin's own look, in place of the browser's
 * confirm() box.
 *
 * Script API (the add-on uses it too):
 *
 *     window.latwaittConfirm( message, options ) → Promise<boolean>
 *
 *     options.title   Heading (optional).
 *     options.confirm Label of the confirming button. Default: the text of options.trigger, so a
 *                     "Translate again" button is confirmed with "Translate again".
 *     options.cancel  Label of the dismissing button. Default: "Cancel".
 *     options.danger  Red confirming button, and the focus starts on the dismissing one.
 *     options.trigger Element that asked; it gets the focus back when the dialog closes.
 *
 * Markup API: `data-latwaitt-confirm="<message>"` on a link, a submit button or a form asks before the
 * link is followed or the form is sent. `data-latwaitt-confirm-button` sets the confirming label,
 * `data-latwaitt-confirm-danger="1"` makes it red.
 *
 */
( function () {
	'use strict';

	var l10n    = window.latwaittConfirmL10n || {};
	var counter = 0;
	var closeOpen = null;

	/** Visible text of the element that asked, as a button label ('' when unusable). */
	function labelOf( el ) {
		if ( ! el || ! el.nodeType ) {
			return '';
		}
		var text = 'INPUT' === el.tagName ? el.value : el.textContent;
		text = String( text || '' ).replace( /\s+/g, ' ' ).trim();
		return text.length > 0 && text.length <= 48 ? text : '';
	}

	function button( label, className ) {
		var b = document.createElement( 'button' );
		b.type = 'button';
		b.className = className;
		b.textContent = label;
		return b;
	}

	function latwaittConfirm( message, options ) {
		options = options || {};
		if ( closeOpen ) {
			closeOpen( false );
		}
		return new Promise( function ( resolve ) {
			var trigger = options.trigger || document.activeElement;
			var id      = 'latwaitt-confirm-' + ( ++counter );

			var backdrop = document.createElement( 'div' );
			backdrop.className = 'latwaitt-confirm';

			var box = document.createElement( 'div' );
			box.className = 'latwaitt-confirm-box';
			box.setAttribute( 'role', options.danger ? 'alertdialog' : 'dialog' );
			box.setAttribute( 'aria-modal', 'true' );
			box.setAttribute( 'aria-describedby', id + '-text' );

			if ( options.title ) {
				var h = document.createElement( 'h3' );
				h.id = id + '-title';
				h.textContent = options.title;
				box.setAttribute( 'aria-labelledby', h.id );
				box.appendChild( h );
			} else {
				box.setAttribute( 'aria-labelledby', id + '-text' );
			}

			var text = document.createElement( 'p' );
			text.id = id + '-text';
			text.className = 'latwaitt-confirm-text';
			text.textContent = String( message || '' );
			box.appendChild( text );

			var actions = document.createElement( 'div' );
			actions.className = 'latwaitt-confirm-actions';
			var no  = button( options.cancel || l10n.cancel || 'Cancel', 'button' );
			var yes = button(
				options.confirm || labelOf( trigger ) || l10n.ok || 'OK',
				'button button-primary' + ( options.danger ? ' latwaitt-confirm-danger' : '' )
			);
			actions.appendChild( no );
			actions.appendChild( yes );
			box.appendChild( actions );
			backdrop.appendChild( box );

			function close( result ) {
				document.removeEventListener( 'keydown', onKey, true );
				if ( backdrop.parentNode ) {
					backdrop.parentNode.removeChild( backdrop );
				}
				closeOpen = null;
				if ( trigger && 'function' === typeof trigger.focus && document.contains( trigger ) ) {
					trigger.focus();
				}
				resolve( result );
			}

			function onKey( e ) {
				if ( 'Escape' === e.key || 'Esc' === e.key ) {
					e.preventDefault();
					e.stopPropagation();
					close( false );
				} else if ( 'Tab' === e.key ) {
					// Two buttons: keep the focus inside the dialog.
					e.preventDefault();
					( document.activeElement === yes ? no : yes ).focus();
				}
			}

			no.addEventListener( 'click', function () {
				close( false );
			} );
			yes.addEventListener( 'click', function () {
				close( true );
			} );
			backdrop.addEventListener( 'click', function ( e ) {
				if ( e.target === backdrop ) {
					close( false );
				}
			} );
			document.addEventListener( 'keydown', onKey, true );

			closeOpen = close;
			document.body.appendChild( backdrop );
			( options.danger ? no : yes ).focus();
		} );
	}

	function optionsFrom( el, trigger ) {
		return {
			confirm: el.getAttribute( 'data-latwaitt-confirm-button' ) || ( trigger && trigger.getAttribute( 'data-latwaitt-confirm-button' ) ) || '',
			danger: '1' === el.getAttribute( 'data-latwaitt-confirm-danger' ),
			trigger: trigger || el
		};
	}

	// Links and submit buttons. Capture phase, so nothing else reacts to the click before the answer;
	// once confirmed, the same click is replayed and passes through.
	document.addEventListener( 'click', function ( e ) {
		var el = e.target && e.target.closest ? e.target.closest( '[data-latwaitt-confirm]' ) : null;
		if ( ! el || 'FORM' === el.tagName ) {
			return;
		}
		if ( el.latwaittConfirmed ) {
			el.latwaittConfirmed = false;
			return;
		}
		e.preventDefault();
		e.stopPropagation();
		latwaittConfirm( el.getAttribute( 'data-latwaitt-confirm' ), optionsFrom( el ) ).then( function ( ok ) {
			if ( ok ) {
				el.latwaittConfirmed = true;
				el.click();
			}
		} );
	}, true );

	// Forms that ask before they are sent, whichever button sends them.
	document.addEventListener( 'submit', function ( e ) {
		var form = e.target;
		if ( ! form || ! form.hasAttribute || ! form.hasAttribute( 'data-latwaitt-confirm' ) ) {
			return;
		}
		if ( form.latwaittConfirmed ) {
			form.latwaittConfirmed = false;
			return;
		}
		e.preventDefault();
		e.stopPropagation();
		var submitter = e.submitter || null;
		latwaittConfirm( form.getAttribute( 'data-latwaitt-confirm' ), optionsFrom( form, submitter ) ).then( function ( ok ) {
			if ( ! ok ) {
				return;
			}
			form.latwaittConfirmed = true;
			if ( 'function' === typeof form.requestSubmit ) {
				form.requestSubmit( submitter );
			} else {
				form.submit();
			}
		} );
	}, true );

	window.latwaittConfirm = latwaittConfirm;
}() );
