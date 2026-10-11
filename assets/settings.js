/**
 * Prozen AI Proofreader: settings page behaviour.
 */
( function () {
	'use strict';

	var data = window.prozenAipSettings || {};
	var i18n = data.i18n || {};
	var $ = function ( id ) {
		return document.getElementById( id );
	};

	// General rules: locked until the user asks to edit them.
	var general = $( 'prozen-aip-prompt-general' );
	var unlock = $( 'prozen-aip-unlock' );
	var restore = $( 'prozen-aip-restore-general' );
	if ( general && unlock ) {
		unlock.addEventListener( 'click', function () {
			if ( window.confirm( i18n.confirmUnlock ) ) {
				general.readOnly = false;
				unlock.style.display = 'none';
				general.focus();
			}
		} );
	}
	if ( general && restore ) {
		restore.addEventListener( 'click', function () {
			general.value = data.defaultGeneral || '';
			general.readOnly = true;
			if ( unlock ) {
				unlock.style.display = '';
			}
		} );
	}

	// Language rules: apply a template.
	var language = $( 'prozen-aip-prompt-language' );
	var presetSelect = $( 'prozen-aip-lang-preset' );
	var applyPreset = $( 'prozen-aip-apply-preset' );
	if ( language && presetSelect && applyPreset ) {
		applyPreset.addEventListener( 'click', function () {
			var text = data.presets && data.presets[ presetSelect.value ];
			if ( typeof text === 'string' ) {
				language.value = text;
			}
		} );
	}

	// Model: ONE text field. The list from the server only offers clickable names.
	var fetchBtn = $( 'prozen-aip-fetch-models' );
	var modelInput = $( 'prozen-aip-model' );
	var modelsBox = $( 'prozen-aip-models-list' );
	var warning = $( 'prozen-aip-model-warning' );
	var status = $( 'prozen-aip-models-status' );
	var baseUrl = $( 'prozen-aip-base-url' );
	var apiKey = $( 'prozen-aip-api-key' );
	var loaded = [];

	function setStatus( text, ok ) {
		status.textContent = text;
		status.style.color = ok === undefined ? '' : ( ok ? '#007017' : '#b32d2e' );
	}

	// Highlight the current model among the names; warn (softly) if the server does not list it.
	function updateModelState() {
		var value = modelInput.value.trim();
		var chips = modelsBox.querySelectorAll( 'button[data-prozen-aip-model]' );
		for ( var i = 0; i < chips.length; i++ ) {
			var active = chips[ i ].getAttribute( 'data-prozen-aip-model' ) === value;
			chips[ i ].className = 'button button-small' + ( active ? ' button-primary' : '' );
			chips[ i ].setAttribute( 'aria-pressed', active ? 'true' : 'false' );
		}
		warning.hidden = ! ( loaded.length && value && loaded.indexOf( value ) === -1 );
	}

	function renderModels( ids ) {
		loaded = ids;
		while ( modelsBox.firstChild ) {
			modelsBox.removeChild( modelsBox.firstChild );
		}
		if ( ! ids.length ) {
			modelsBox.hidden = true;
			updateModelState();
			return;
		}
		var label = document.createElement( 'strong' );
		label.textContent = i18n.available + ' ';
		modelsBox.appendChild( label );
		ids.forEach( function ( id ) {
			var chip = document.createElement( 'button' );
			chip.type = 'button';
			chip.setAttribute( 'data-prozen-aip-model', id );
			chip.textContent = id;
			chip.style.margin = '0 6px 6px 0';
			chip.addEventListener( 'click', function () {
				modelInput.value = id;
				updateModelState();
			} );
			modelsBox.appendChild( chip );
		} );
		modelsBox.hidden = false;
		updateModelState();
	}

	if ( fetchBtn && modelInput && modelsBox && warning && status && window.wp && window.wp.apiFetch ) {
		if ( apiKey && data.maskedKey ) {
			apiKey.addEventListener( 'focus', function () {
				if ( apiKey.value === data.maskedKey ) {
					apiKey.select();
				}
			} );
		}

		modelInput.addEventListener( 'input', updateModelState );

		fetchBtn.addEventListener( 'click', function () {
			setStatus( i18n.loading );
			fetchBtn.disabled = true;
			var keyVal = apiKey ? apiKey.value.trim() : '';
			var keyToSend = ( keyVal && keyVal !== data.maskedKey ) ? keyVal : '';
			window.wp.apiFetch( {
				path: data.modelsPath,
				method: 'POST',
				data: { base_url: baseUrl ? baseUrl.value : '', api_key: keyToSend },
			} ).then( function ( result ) {
				if ( ! result.ok ) {
					renderModels( [] );
					setStatus( result.message, false );
					return;
				}
				renderModels( result.models );
				setStatus( result.message, true );
			} ).catch( function ( error ) {
				renderModels( [] );
				setStatus( ( error && error.message ) ? error.message : i18n.failed, false );
			} ).then( function () {
				fetchBtn.disabled = false;
			} );
		} );
	}
}() );
