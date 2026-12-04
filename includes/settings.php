<?php
/**
 * Settings page (Settings > Prozen AI Proofreader).
 *
 * @package Prozen_AI_Proofreader
 */

defined( 'ABSPATH' ) || exit;

/**
 * Default settings.
 *
 * @return array
 */
function prozen_aip_default_settings() {
	return array(
		'prompt_general'      => '',
		'prompt_language'     => '',
		'protected_words'     => '',
		'base_url'            => '',
		'model'               => '',
		'api_key'             => '',
		'timeout'             => 120,
		'chunk_chars'         => 2000,
		'use_schema'          => 1,
		'extend_time_limit'   => 0,
		'extra_blocks'        => '',
		'ai_backend'          => 'disabled',       // 'disabled', 'openai_compat', or provider ID (e.g. 'anthropic')
		'wp_ai_client_model'  => 'default',        // 'default' or specific model ID
	);
}

/**
 * Saved settings merged with defaults.
 *
 * @return array
 */
function prozen_aip_get_settings() {
	$saved = get_option( 'prozen_aip_settings', array() );
	return wp_parse_args( is_array( $saved ) ? $saved : array(), prozen_aip_default_settings() );
}

/**
 * Is API mode configured and ready to use?
 *
 * @return bool
 */
function prozen_aip_api_ready() {
	$s       = prozen_aip_get_settings();
	$backend = $s['ai_backend'] ?? 'disabled';

	if ( 'disabled' === $backend ) {
		return false;
	}

	if ( 'openai_compat' === $backend ) {
		return '' !== $s['base_url'] && '' !== $s['model'];
	}

	// WP AI Client provider.
	return prozen_aip_is_provider_configured( $backend );
}

/**
 * Normalize line endings and trim.
 *
 * @param string $text Text.
 * @return string
 */
function prozen_aip_normalize_text( $text ) {
	return trim( str_replace( array( "\r\n", "\r" ), "\n", (string) $text ) );
}

/**
 * Limit a string to a number of characters.
 *
 * @param string $text Text.
 * @param int    $max  Maximum length.
 * @return string
 */
function prozen_aip_limit( $text, $max ) {
	return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
}

/**
 * Mask an API key to display first and last characters with dots in between.
 *
 * @param string $key API key.
 * @return string Masked key or empty string.
 */
function prozen_aip_mask_api_key( $key ) {
	$key = (string) $key;
	$len = strlen( $key );
	if ( 0 === $len ) {
		return '';
	}
	if ( $len <= 8 ) {
		return str_repeat( "\u{2022}", $len );
	}
	return substr( $key, 0, 4 ) . str_repeat( "\u{2022}", 8 ) . substr( $key, -4 );
}

/**
 * Sanitize settings. Note: options.php already unslashes the input.
 *
 * @param mixed $input Raw input.
 * @return array
 */
function prozen_aip_sanitize_settings( $input ) {
	$old   = prozen_aip_get_settings();
	$input = is_array( $input ) ? $input : array();
	$out   = prozen_aip_default_settings();
	$text  = function ( $key, $max ) use ( $input ) {
		$raw = isset( $input[ $key ] ) ? (string) $input[ $key ] : '';
		return prozen_aip_limit( prozen_aip_normalize_text( sanitize_textarea_field( $raw ) ), $max );
	};

	// Prompt: text equal to the default is stored as empty, so future improvements of the
	// default reach everyone who did not change it.
	$general = $text( 'prompt_general', 4000 );
	if ( $general === prozen_aip_normalize_text( sanitize_textarea_field( prozen_aip_default_general_prompt() ) ) ) {
		$general = '';
	}
	$out['prompt_general'] = $general;

	$language = $text( 'prompt_language', 2000 );
	$presets  = prozen_aip_language_presets();
	$key      = prozen_aip_site_language_key();
	if ( isset( $presets[ $key ]['text'] ) && $language === prozen_aip_normalize_text( sanitize_textarea_field( $presets[ $key ]['text'] ) ) ) {
		$language = '';
	}
	$out['prompt_language'] = $language;

	$out['protected_words'] = $text( 'protected_words', 2000 );
	$out['extra_blocks']    = $text( 'extra_blocks', 5000 );

	$url = isset( $input['base_url'] ) ? trim( (string) $input['base_url'] ) : '';
	if ( '' !== $url ) {
		$clean = esc_url_raw( $url, array( 'http', 'https' ) );
		if ( '' === $clean ) {
			add_settings_error( 'prozen_aip_settings', 'prozen_aip_url', __( 'The server address is not a valid http(s) URL.', 'prozen-ai-proofreader' ) );
		}
		$url = untrailingslashit( $clean );
	}
	$out['base_url'] = $url;
	$out['model']    = isset( $input['model'] ) ? sanitize_text_field( $input['model'] ) : '';

	$api_key = isset( $input['api_key'] ) ? trim( sanitize_text_field( $input['api_key'] ) ) : '';
	if ( $api_key === prozen_aip_mask_api_key( (string) $old['api_key'] ) ) {
		$api_key = (string) $old['api_key']; // Unchanged masked key.
	}
	$out['api_key'] = $api_key;

	$out['timeout']           = min( 600, max( 10, absint( isset( $input['timeout'] ) ? $input['timeout'] : 120 ) ) );
	$out['chunk_chars']       = min( 12000, max( 500, absint( isset( $input['chunk_chars'] ) ? $input['chunk_chars'] : 2000 ) ) );
	$out['use_schema']        = empty( $input['use_schema'] ) ? 0 : 1;
	$out['extend_time_limit'] = empty( $input['extend_time_limit'] ) ? 0 : 1;
	$out['ai_backend']        = isset( $input['ai_backend'] ) ? sanitize_text_field( $input['ai_backend'] ) : 'disabled';
	$out['wp_ai_client_model'] = isset( $input['wp_ai_client_model'] ) ? sanitize_text_field( $input['wp_ai_client_model'] ) : 'default';

	return $out;
}

/**
 * Register the setting.
 */
function prozen_aip_register_settings() {
	register_setting(
		'prozen_aip_settings',
		'prozen_aip_settings',
		array(
			'type'              => 'array',
			'sanitize_callback' => 'prozen_aip_sanitize_settings',
			'default'           => array(),
			'show_in_rest'      => false,
		)
	);
}
add_action( 'admin_init', 'prozen_aip_register_settings' );

/**
 * Add the settings page.
 */
function prozen_aip_add_settings_page() {
	add_options_page(
		__( 'Prozen AI Proofreader', 'prozen-ai-proofreader' ),
		__( 'Prozen AI Proofreader', 'prozen-ai-proofreader' ),
		'manage_options',
		'prozen-ai-proofreader',
		'prozen_aip_render_settings_page'
	);
}
add_action( 'admin_menu', 'prozen_aip_add_settings_page' );

/**
 * Script for the settings page.
 *
 * @param string $hook Admin page hook suffix.
 */
function prozen_aip_enqueue_settings_assets( $hook ) {
	if ( 'settings_page_prozen-ai-proofreader' !== $hook ) {
		return;
	}
	$handle = 'prozen-aip-settings';
	$path   = plugin_dir_path( PROZEN_AIP_FILE ) . 'assets/settings.js';
	$ver    = PROZEN_AIP_VERSION . ( file_exists( $path ) ? '.' . gmdate( 'Ymd-His', (int) filemtime( $path ) ) : '' );

	wp_enqueue_script( $handle, plugins_url( 'assets/settings.js', PROZEN_AIP_FILE ), array( 'wp-api-fetch' ), $ver, true );

	$presets = array();
	foreach ( prozen_aip_language_presets() as $code => $preset ) {
		$presets[ $code ] = trim( $preset['text'] );
	}
	$s = prozen_aip_get_settings();
	$active_providers = prozen_aip_get_active_ai_providers();
	$provider_models  = array();
	foreach ( $active_providers as $id => $provider ) {
		$provider_models[ $id ] = prozen_aip_get_provider_models( $id );
	}
	$data = array(
		'defaultGeneral'   => prozen_aip_default_general_prompt(),
		'presets'          => $presets,
		'modelsPath'       => '/prozen-aip/v1/models',
		'providerModels'   => $provider_models,
		'activeProviders'  => $active_providers,
		'currentBackend'   => $s['ai_backend'] ?? 'disabled',
		'currentModel'     => $s['wp_ai_client_model'] ?? 'default',
		'maskedKey'        => prozen_aip_mask_api_key( $s['api_key'] ),
		'providerModelsPath' => '/prozen-aip/v1/provider-models',
		'testPath'         => '/prozen-aip/v1/test',
		'i18n'             => array(
			'confirmUnlock'   => __( 'Changing the general rules can make the AI miss errors or change your text. Edit them only if you know what you are doing. Continue?', 'prozen-ai-proofreader' ),
			'loading'         => __( 'Loading...', 'prozen-ai-proofreader' ),
			'available'       => __( 'Available models:', 'prozen-ai-proofreader' ),
			'failed'          => __( 'Could not load the model list.', 'prozen-ai-proofreader' ),
			'defaultModel'    => __( 'Default (provider default)', 'prozen-ai-proofreader' ),
			'disabled'        => __( 'You\'ll still be able to copy prompts for AI chats (ChatGPT, Gemini, etc.).', 'prozen-ai-proofreader' ),
			'openaiCompat'    => __( 'OpenAI-compatible API (manual configuration below)', 'prozen-ai-proofreader' ),
			'refreshModels'   => __( 'Refresh models', 'prozen-ai-proofreader' ),
			'noModelsFound'   => __( 'No models found for this provider.', 'prozen-ai-proofreader' ),
			'testRunning'     => __( 'Checking...', 'prozen-ai-proofreader' ),
			'testFixed'       => __( 'Fixed:', 'prozen-ai-proofreader' ),
			'testError'       => __( 'Error:', 'prozen-ai-proofreader' ),
			'testFailed'      => __( 'The test request failed.', 'prozen-ai-proofreader' ),
			'testNoErrors'    => __( '(the model reported no errors)', 'prozen-ai-proofreader' ),
			/* translators: %d: number of fixes */
			'testSkipped'     => __( '(%d fixes could not be applied)', 'prozen-ai-proofreader' ),
		),
	);
	wp_add_inline_script( $handle, 'window.prozenAipSettings = ' . wp_json_encode( $data ) . ';', 'before' );
}
add_action( 'admin_enqueue_scripts', 'prozen_aip_enqueue_settings_assets' );

/**
 * Render the settings page.
 */
function prozen_aip_render_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$s        = prozen_aip_get_settings();
	$presets  = prozen_aip_language_presets();
	$site_key = prozen_aip_site_language_key();
	?>
	<div class="wrap">
		<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

		<form action="options.php" method="post">
			<?php settings_fields( 'prozen_aip_settings' ); ?>

			<h2><?php esc_html_e( 'AI Prompt', 'prozen-ai-proofreader' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Instructions included with every proofreading request. Output formatting rules are added automatically.', 'prozen-ai-proofreader' ); ?></p>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="prozen-aip-prompt-general"><?php esc_html_e( 'General rules', 'prozen-ai-proofreader' ); ?></label></th>
					<td>
						<textarea readonly class="large-text code" rows="9" id="prozen-aip-prompt-general" name="prozen_aip_settings[prompt_general]"><?php echo esc_textarea( prozen_aip_get_general_prompt() ); ?></textarea>
						<p>
							<button type="button" class="button" id="prozen-aip-unlock"><?php esc_html_e( 'Edit prompt', 'prozen-ai-proofreader' ); ?></button>
							<button type="button" class="button" id="prozen-aip-restore-general"><?php esc_html_e( 'Restore default', 'prozen-ai-proofreader' ); ?></button>
						</p>
						<p class="description"><?php esc_html_e( 'Locked by default. Keeping default rules allows future plugin updates to apply automatically.', 'prozen-ai-proofreader' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="prozen-aip-prompt-language"><?php esc_html_e( 'Language-specific rules', 'prozen-ai-proofreader' ); ?></label></th>
					<td>
						<textarea class="large-text code" rows="7" id="prozen-aip-prompt-language" name="prozen_aip_settings[prompt_language]"><?php echo esc_textarea( prozen_aip_get_language_prompt() ); ?></textarea>
						<p>
							<label for="prozen-aip-lang-preset"><?php esc_html_e( 'Template:', 'prozen-ai-proofreader' ); ?></label>
							<select id="prozen-aip-lang-preset">
								<?php foreach ( $presets as $code => $preset ) : ?>
									<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $code, $site_key ); ?>><?php echo esc_html( $preset['label'] ); ?></option>
								<?php endforeach; ?>
							</select>
							<button type="button" class="button" id="prozen-aip-apply-preset"><?php esc_html_e( 'Apply template', 'prozen-ai-proofreader' ); ?></button>
						</p>
						<p class="description">
							<?php
							printf(
								/* translators: 1: site locale, 2: template name */
								esc_html__( 'Language-specific rules. Defaults to site language (%1$s: %2$s).', 'prozen-ai-proofreader' ),
								esc_html( get_locale() ),
								esc_html( $presets[ $site_key ]['label'] )
							);
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="prozen-aip-protected-words"><?php esc_html_e( 'Protected words', 'prozen-ai-proofreader' ); ?></label></th>
					<td>
						<textarea class="large-text code" rows="4" id="prozen-aip-protected-words" name="prozen_aip_settings[protected_words]" placeholder="CTR&#10;WordPress"><?php echo esc_textarea( $s['protected_words'] ); ?></textarea>
						<p class="description"><?php esc_html_e( 'One term per line (brand names, trademarks, acronyms). The AI will ignore them, and suggestions touching them are discarded.', 'prozen-ai-proofreader' ); ?></p>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'AI Backend', 'prozen-ai-proofreader' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Choose how to connect to AI. WordPress AI Client uses providers configured at Settings → Connectors.', 'prozen-ai-proofreader' ); ?></p>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="prozen-aip-ai-backend"><?php esc_html_e( 'Backend', 'prozen-ai-proofreader' ); ?></label></th>
					<td>
						<select id="prozen-aip-ai-backend" name="prozen_aip_settings[ai_backend]">
							<option value="disabled" <?php selected( 'disabled', $s['ai_backend'] ); ?>><?php esc_html_e( 'Disabled', 'prozen-ai-proofreader' ); ?></option>
							<?php
							$active_providers = prozen_aip_get_active_ai_providers();
							foreach ( $active_providers as $id => $provider ) :
								?>
								<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $id, $s['ai_backend'] ); ?>>
									<?php echo esc_html( $provider['name'] ?? $id ); ?>
								</option>
								<?php
							endforeach;
							?>
							<option value="openai_compat" <?php selected( 'openai_compat', $s['ai_backend'] ); ?>><?php esc_html_e( 'OpenAI-compatible API (manual configuration below)', 'prozen-ai-proofreader' ); ?></option>
						</select>
						<p class="description" id="prozen-aip-backend-hint"></p>
					</td>
				</tr>

				<!-- Model for WP AI Client provider -->
				<tr id="prozen-aip-wp-ai-model-row" style="display: none;">
					<th scope="row"><label for="prozen-aip-wp-ai-model"><?php esc_html_e( 'Model', 'prozen-ai-proofreader' ); ?></label></th>
					<td>
						<select id="prozen-aip-wp-ai-model" name="prozen_aip_settings[wp_ai_client_model]">
							<option value="default" <?php selected( 'default', $s['wp_ai_client_model'] ); ?>><?php esc_html_e( 'Default (provider default)', 'prozen-ai-proofreader' ); ?></option>
							<!-- Options populated by JS from providerModels -->
						</select>
						<button type="button" class="button" id="prozen-aip-refresh-models" style="margin-left: 8px;"><?php esc_html_e( 'Refresh models', 'prozen-ai-proofreader' ); ?></button>
						<span id="prozen-aip-wp-ai-models-status" aria-live="polite" style="margin-left: 8px;"></span>
						<p class="description"><?php esc_html_e( 'Default lets the AI Client choose the best available model.', 'prozen-ai-proofreader' ); ?></p>
					</td>
				</tr>

			</table>

			<table class="form-table" role="presentation" id="prozen-aip-openai-fields">
				<tr>
					<th scope="row"><label for="prozen-aip-base-url"><?php esc_html_e( 'Server address', 'prozen-ai-proofreader' ); ?></label></th>
					<td>
						<input type="url" class="regular-text code" id="prozen-aip-base-url" name="prozen_aip_settings[base_url]" value="<?php echo esc_attr( $s['base_url'] ); ?>" placeholder="https://api.example.com/v1" />
						<p class="description"><?php esc_html_e( 'Base URL of an OpenAI-compatible API (e.g. https://api.example.com/v1).', 'prozen-ai-proofreader' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="prozen-aip-api-key"><?php esc_html_e( 'API key', 'prozen-ai-proofreader' ); ?></label></th>
					<td>
						<input type="text" class="regular-text code" id="prozen-aip-api-key" name="prozen_aip_settings[api_key]" value="<?php echo esc_attr( prozen_aip_mask_api_key( $s['api_key'] ) ); ?>" autocomplete="off" placeholder="<?php esc_attr_e( 'Leave empty if not required', 'prozen-ai-proofreader' ); ?>" />
						<p class="description"><?php esc_html_e( 'Leave empty if your server does not require authentication.', 'prozen-ai-proofreader' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="prozen-aip-model"><?php esc_html_e( 'Model', 'prozen-ai-proofreader' ); ?></label></th>
					<td>
						<input type="text" class="regular-text code" id="prozen-aip-model" name="prozen_aip_settings[model]" value="<?php echo esc_attr( $s['model'] ); ?>" placeholder="model-name" autocomplete="off" />
						<p>
							<button type="button" class="button" id="prozen-aip-fetch-models"><?php esc_html_e( 'Get model list', 'prozen-ai-proofreader' ); ?></button>
							<span id="prozen-aip-models-status" aria-live="polite"></span>
						</p>
						<div id="prozen-aip-models-list" hidden></div>
						<p id="prozen-aip-model-warning" class="description" style="color:#996800" hidden><?php esc_html_e( 'Model not in the server list, but will still be queried.', 'prozen-ai-proofreader' ); ?></p>
						<p class="description"><?php esc_html_e( 'Model name (e.g. gpt-4o, llama3). Click "Get model list" to query your server.', 'prozen-ai-proofreader' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="prozen-aip-timeout"><?php esc_html_e( 'Request timeout', 'prozen-ai-proofreader' ); ?></label></th>
					<td>
						<input type="number" min="10" max="600" id="prozen-aip-timeout" name="prozen_aip_settings[timeout]" value="<?php echo esc_attr( (string) $s['timeout'] ); ?>" /> <?php esc_html_e( 'seconds', 'prozen-ai-proofreader' ); ?>
						<p class="description"><?php esc_html_e( 'Maximum time to wait for a response from the AI server.', 'prozen-ai-proofreader' ); ?></p>
						<p style="margin-top: 10px;">
							<label><input type="checkbox" name="prozen_aip_settings[extend_time_limit]" value="1" <?php checked( 1, (int) $s['extend_time_limit'] ); ?> /> <?php esc_html_e( 'Extend PHP execution time limit', 'prozen-ai-proofreader' ); ?></label>
						</p>
						<p class="description"><?php esc_html_e( 'Enable if your hosting cuts off long requests before the AI answers.', 'prozen-ai-proofreader' ); ?></p>
					</td>
				</tr>
			</table>

			<table class="form-table" role="presentation" id="prozen-aip-schema-fields">
				<tr>
					<th scope="row"><label for="prozen-aip-chunk"><?php esc_html_e( 'Part size (characters)', 'prozen-ai-proofreader' ); ?></label></th>
					<td>
						<input type="number" min="500" max="12000" step="100" id="prozen-aip-chunk" name="prozen_aip_settings[chunk_chars]" value="<?php echo esc_attr( (string) $s['chunk_chars'] ); ?>" />
						<p class="description"><?php esc_html_e( 'Maximum length of each text chunk sent to the AI. Smaller chunks help prevent timeouts.', 'prozen-ai-proofreader' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Structured output', 'prozen-ai-proofreader' ); ?></th>
					<td>
						<label><input type="checkbox" name="prozen_aip_settings[use_schema]" value="1" <?php checked( 1, (int) $s['use_schema'] ); ?> /> <?php esc_html_e( 'Enforce JSON Schema (structured outputs)', 'prozen-ai-proofreader' ); ?></label>
						<p class="description"><?php esc_html_e( 'Enforces strict output structure via response_format. Disable if unsupported by your model or server — JSON will be requested in the prompt instead (WP AI Client does this automatically). Models unable to output JSON are not supported.', 'prozen-ai-proofreader' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="prozen-aip-test-text"><?php esc_html_e( 'Proofreading test', 'prozen-ai-proofreader' ); ?></label></th>
					<td>
						<textarea id="prozen-aip-test-text" class="large-text" rows="3"><?php
                            /* translators: This sample text contains intentional spelling and grammar errors to test the proofreader. Please include similar natural typos and mistakes in your translation. */
                            echo esc_textarea( __( 'Pleas click the buton to chek how the modle fixs erors.', 'prozen-ai-proofreader' ) );
                            ?></textarea>
						<p>
							<button type="button" class="button" id="prozen-aip-test-run"><?php esc_html_e( 'Run test', 'prozen-ai-proofreader' ); ?></button>
							<span id="prozen-aip-test-result" style="margin-left: 10px;" aria-live="polite"></span>
						</p>
						<p class="description"><?php esc_html_e( 'Sends this text to the AI as an article, using the connection settings from this form (no need to save first), and shows the corrected text.', 'prozen-ai-proofreader' ); ?></p>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Third-party Gutenberg blocks', 'prozen-ai-proofreader' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="prozen-aip-extra-blocks"><?php esc_html_e( 'Extra block attributes', 'prozen-ai-proofreader' ); ?></label></th>
					<td>
						<textarea class="large-text code" rows="5" id="prozen-aip-extra-blocks" name="prozen_aip_settings[extra_blocks]" placeholder="acme/pricing-table: title, description"><?php echo esc_textarea( $s['extra_blocks'] ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Specify text attributes for custom blocks. Format: block-name: attribute1, attribute2 (one per line).', 'prozen-ai-proofreader' ); ?></p>
					</td>
				</tr>
			</table>

			<?php submit_button(); ?>
		</form>
	</div>
	<?php
}
