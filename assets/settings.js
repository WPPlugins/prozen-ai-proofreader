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

	// OpenAI-compatible model: ONE text field. The list from the server only offers clickable names.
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

	// Backend switching logic.
	var backendSelect = $( 'prozen-aip-ai-backend' );
	var openaiFields = $( 'prozen-aip-openai-fields' );
	var wpAiModelRow = $( 'prozen-aip-wp-ai-model-row' );
	var schemaFields = $( 'prozen-aip-schema-fields' );
	var wpAiModelSelect = $( 'prozen-aip-wp-ai-model' );
	var backendHint = $( 'prozen-aip-backend-hint' );
	var refreshModelsBtn = $( 'prozen-aip-refresh-models' );
	var modelsStatus = $( 'prozen-aip-wp-ai-models-status' );

	var providerModels = data.providerModels || {};
	var activeProviders = data.activeProviders || {};

	function updateBackendUI() {
		var backend = backendSelect ? backendSelect.value : 'disabled';
		// The structured output option applies to every backend except "disabled".
		if ( schemaFields ) {
			if ( backend === 'disabled' ) {
				schemaFields.style.setProperty( 'display', 'none', 'important' );
			} else {
				schemaFields.style.removeProperty( 'display' );
			}
		}
		if ( backend === 'disabled' ) {
			// Hide everything AI-related.
			if ( openaiFields ) {
				openaiFields.style.setProperty( 'display', 'none', 'important' );
			}
			if ( wpAiModelRow ) {
				wpAiModelRow.style.setProperty( 'display', 'none', 'important' );
			}
			if ( backendHint ) {
				backendHint.textContent = i18n.disabled || 'AI is disabled.';
			}
		} else if ( backend === 'openai_compat' ) {
			// Show OpenAI-compatible fields.
			if ( openaiFields ) {
				openaiFields.style.removeProperty( 'display' );
			}
			if ( wpAiModelRow ) {
				wpAiModelRow.style.setProperty( 'display', 'none', 'important' );
			}
			if ( backendHint ) {
				backendHint.textContent = '';
			}
		} else if ( activeProviders[ backend ] ) {
			// WP AI Client provider selected.
			if ( openaiFields ) {
				openaiFields.style.setProperty( 'display', 'none', 'important' );
			}
			if ( wpAiModelRow ) {
				wpAiModelRow.style.removeProperty( 'display' );
			}
			if ( backendHint ) {
				var provider = activeProviders[ backend ];
				backendHint.textContent = 'Using ' + ( provider.name || backend ) + ' via WordPress AI Client.';
			}
			populateProviderModels( backend );
		} else {
			// Fallback.
			if ( openaiFields ) {
				openaiFields.style.setProperty( 'display', 'none', 'important' );
			}
			if ( wpAiModelRow ) {
				wpAiModelRow.style.setProperty( 'display', 'none', 'important' );
			}
			if ( backendHint ) {
				backendHint.textContent = 'Unknown backend.';
			}
		}
	}

	function populateProviderModels( providerId ) {
		if ( ! wpAiModelSelect ) {
			return;
		}
		var models = providerModels[ providerId ] || [];
		var current = wpAiModelSelect.value;
		var options = '<option value="default">' + ( i18n.defaultModel || 'Default (provider default)' ) + '</option>';
		if ( models.length ) {
			models.forEach( function ( m ) {
				options += '<option value="' + m + '">' + m + '</option>';
			} );
		}
		wpAiModelSelect.innerHTML = options;
		wpAiModelSelect.value = current;
	}

	function setModelsStatus( text, ok ) {
		if ( modelsStatus ) {
			modelsStatus.textContent = text;
			modelsStatus.style.color = ok === undefined ? '' : ( ok ? '#007017' : '#b32d2e' );
		}
	}

	// Refresh models via AJAX.
	if ( refreshModelsBtn && backendSelect && window.wp && window.wp.apiFetch ) {
		refreshModelsBtn.addEventListener( 'click', function () {
			var providerId = backendSelect.value;
			if ( ! providerId || providerId === 'disabled' || providerId === 'openai_compat' ) {
				return;
			}
			setModelsStatus( i18n.loading );
			refreshModelsBtn.disabled = true;
			window.wp.apiFetch( {
				path: data.providerModelsPath + '?provider=' + encodeURIComponent( providerId ),
				method: 'GET',
			} ).then( function ( result ) {
				if ( result.models && result.models.length ) {
					providerModels[ providerId ] = result.models;
					populateProviderModels( providerId );
					setModelsStatus( i18n.available + ' ' + result.models.length, true );
				} else {
					providerModels[ providerId ] = [];
					populateProviderModels( providerId );
					setModelsStatus( i18n.noModelsFound, false );
				}
			} ).catch( function ( error ) {
				setModelsStatus( ( error && error.message ) ? error.message : i18n.failed, false );
			} ).then( function () {
				refreshModelsBtn.disabled = false;
			} );
		} );
	}

	// Proofreading test: sends the sample text with the values currently in the form.
	var testBtn = $( 'prozen-aip-test-run' );
	var testText = $( 'prozen-aip-test-text' );
	var testResult = $( 'prozen-aip-test-result' );

	function collectTestSettings( form ) {
		var wanted = [ 'ai_backend', 'wp_ai_client_model', 'base_url', 'model', 'api_key', 'use_schema', 'timeout' ];
		var out = {};
		if ( ! form ) {
			return out;
		}
		Array.prototype.forEach.call( form.elements, function ( el ) {
			var m = el.name ? el.name.match( /^prozen_aip_settings\[(\w+)\]$/ ) : null;
			if ( ! m || wanted.indexOf( m[ 1 ] ) === -1 ) {
				return;
			}
			if ( el.type === 'checkbox' && ! el.checked ) {
				return;
			}
			out[ m[ 1 ] ] = el.value;
		} );
		return out;
	}

	function showTestResult( ok, message ) {
		testResult.textContent = ( ok ? i18n.testFixed : i18n.testError ) + ' ' + message;
		testResult.style.color = ok ? '#007017' : '#b32d2e';
	}

	if ( testBtn && testText && testResult && window.wp && window.wp.apiFetch ) {
		testBtn.addEventListener( 'click', function () {
			testResult.textContent = i18n.testRunning;
			testResult.style.color = '';
			testBtn.disabled = true;
			window.wp.apiFetch( {
				path: data.testPath,
				method: 'POST',
				data: { text: testText.value, settings: collectTestSettings( testText.form ) },
			} ).then( function ( result ) {
				var message = result.fixed;
				if ( ! result.found ) {
					message += ' ' + i18n.testNoErrors;
				} else if ( result.skipped ) {
					message += ' ' + i18n.testSkipped.replace( '%d', result.skipped );
				}
				showTestResult( true, message );
			} ).catch( function ( error ) {
				showTestResult( false, ( error && error.message ) ? error.message : i18n.testFailed );
			} ).then( function () {
				testBtn.disabled = false;
			} );
		} );
	}

	if ( backendSelect ) {
		backendSelect.addEventListener( 'change', updateBackendUI );
	}
	updateBackendUI();

	// Initialize provider models select with current backend's models.
	if ( data.currentBackend && data.currentBackend !== 'disabled' && data.currentBackend !== 'openai_compat' ) {
		populateProviderModels( data.currentBackend );
	}
}() );
