/**
 * Settings screen, General tab.
 *
 * Shows only the rows belonging to the selected engine, hides the
 * prompt-driven rows for the machine-translation engines and the rows of
 * translating on this server for LATW Cloud, and keeps the Processing Mode
 * select in step with what the engine can actually serve.
 *
 * Engine ids and dispatch-mode slugs come from PHP as latwaittSettings —
 * see LATWAITT_Admin::enqueue_scripts().
 */
( function () {
	var data = window.latwaittSettings || {};
	var mtProviders = data.mtProviders || [];
	var cloudProvider = data.cloudProvider || '';
	var openaiProvider = data.openaiProvider || '';
	var syncMode = data.syncMode || '';
	var backgroundMode = data.backgroundMode || '';

	var select = document.getElementById( 'latwaitt_llm_provider' );
	if ( ! select ) {
		return;
	}

	var rows = document.querySelectorAll( '.latwaitt-provider-row' );
	// Prompt-driven settings, hidden for the machine-translation engines.
	var llmRows = document.querySelectorAll( '.latwaitt-llm-row' );
	// Settings of translating on this server, hidden for LATW Cloud — its
	// model, prompt and processing are set in LATW Cloud.
	var localRows = document.querySelectorAll( '.latwaitt-local-engine-row' );
	var modeSelect = document.getElementById( 'latwaitt_processing_mode' );

	function syncModeOptions( providerChanged ) {
		if ( ! modeSelect ) {
			return;
		}

		// Options the selected engine cannot serve (e.g. Background =
		// OpenAI only) are hidden and, if currently selected, fall back
		// to Synchronous — every engine can serve that one.
		for ( var j = 0; j < modeSelect.options.length; j++ ) {
			var opt = modeSelect.options[ j ];
			var scoped = opt.getAttribute( 'data-providers' );
			var supported = ! scoped || scoped.split( ',' ).indexOf( select.value ) !== -1;
			opt.hidden = ! supported;
			opt.disabled = ! supported;
			if ( ! supported && opt.selected ) {
				modeSelect.value = syncMode;
			}
		}

		// Switching to OpenAI preselects Background — the mode only
		// OpenAI offers, and the safest one for long posts. Only on an
		// actual provider change, so a saved Batch/Synchronous choice
		// survives a page load.
		if ( providerChanged && select.value === openaiProvider ) {
			modeSelect.value = backgroundMode;
		}
	}

	function sync( providerChanged ) {
		for ( var i = 0; i < rows.length; i++ ) {
			rows[ i ].style.display = rows[ i ].dataset.provider === select.value ? '' : 'none';
		}

		var isMt = mtProviders.indexOf( select.value ) !== -1;
		var isCloud = select.value === cloudProvider;
		for ( var k = 0; k < llmRows.length; k++ ) {
			llmRows[ k ].style.display = isMt || isCloud ? 'none' : '';
		}
		for ( var l = 0; l < localRows.length; l++ ) {
			localRows[ l ].style.display = isCloud ? 'none' : '';
		}

		// The Processing row is hidden for LATW Cloud and still posted with the
		// form, so it keeps the site's own choice for the local engines.
		if ( ! isCloud ) {
			syncModeOptions( providerChanged );
		}
	}

	select.addEventListener( 'change', function () {
		sync( true );
	} );

	sync( false );
} )();
