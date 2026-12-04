<?php
/**
 * Server-side API mode: talks to an OpenAI-compatible server or WordPress AI Client.
 *
 * @package Prozen_AI_Proofreader
 */

defined( 'ABSPATH' ) || exit;

/**
 * Capability required to use API mode from the editor.
 *
 * @return string
 */
function prozen_aip_capability() {
	return apply_filters( 'prozen_aip_capability', 'edit_posts' );
}

/**
 * Request headers for OpenAI-compatible API.
 *
 * @param array $s Settings.
 * @return array
 */
function prozen_aip_api_headers( $s ) {
	$headers = array(
		'Content-Type' => 'application/json',
		'Accept'       => 'application/json',
	);
	if ( '' !== $s['api_key'] ) {
		$headers['Authorization'] = 'Bearer ' . $s['api_key'];
	}
	return $headers;
}

/**
 * JSON schema of the answer.
 *
 * @return array
 */
function prozen_aip_response_schema() {
	return array(
		'type'                 => 'object',
		'properties'           => array(
			'fixes' => array(
				'type'  => 'array',
				'items' => array(
					'type'                 => 'object',
					'properties'           => array(
						'ref'         => array( 'type' => 'string' ),
						'context'     => array( 'type' => 'string' ),
						'original'    => array( 'type' => 'string' ),
						'replacement' => array( 'type' => 'string' ),
						'type'        => array(
							'type' => 'string',
							'enum' => array( 'spelling', 'grammar', 'punctuation', 'obvious_style' ),
						),
					),
					'required'             => array( 'ref', 'context', 'original', 'replacement', 'type' ),
					'additionalProperties' => false,
				),
			),
		),
		'required'             => array( 'fixes' ),
		'additionalProperties' => false,
	);
}
/**
 * Is debug logging enabled?
 *
 * @return bool
 */
function prozen_aip_debug_enabled() {
	return (bool) apply_filters( 'prozen_aip_debug', defined( 'WP_DEBUG' ) && WP_DEBUG );
}

/**
 * Write one line to the PHP error log when debug logging is enabled.
 *
 * @param string $label Short label of the event.
 * @param mixed  $data  Optional data; arrays and objects are JSON-encoded.
 */
function prozen_aip_debug_log( $label, $data = null ) {
	if ( ! prozen_aip_debug_enabled() ) {
		return;
	}
	if ( null !== $data && ! is_string( $data ) ) {
		$data = wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR );
	}
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Opt-in debug output.
	error_log( 'Prozen AIP ' . $label . ( null === $data ? '' : ': ' . $data ) );
}

/**
 * Shorten a string for the debug log.
 *
 * @param mixed $text Text.
 * @param int   $max  Maximum number of characters to keep.
 * @return string
 */
function prozen_aip_debug_excerpt( $text, $max = 1500 ) {
	$text = (string) $text;
	if ( mb_strlen( $text ) <= $max ) {
		return $text;
	}
	return mb_substr( $text, 0, $max ) . '... [' . mb_strlen( $text ) . ' chars total]';
}
/**
 * Make sure the model answered in JSON. The editor reads the answer as JSON, so a model
 * that ignores the JSON instructions cannot be used.
 *
 * @param string $content Model answer.
 * @return string|WP_Error The same answer, or an error asking to choose another model.
 */
function prozen_aip_check_json_answer( $content ) {
	// An empty list of fixes is a valid JSON answer too.
	if ( preg_match( '/"fixes"\s*:\s*\[/', $content ) ) {
		return $content;
	}
	prozen_aip_debug_log( 'answer is not JSON with "fixes"', prozen_aip_debug_excerpt( $content, 500 ) );
	return new WP_Error(
		'prozen_aip_not_json',
		__( 'The model did not answer in the required JSON format, so it probably does not support JSON output. Choose another model in the plugin settings.', 'prozen-ai-proofreader' ),
		array( 'status' => 502 )
	);
}

/**
 * Send one part of the article to the AI server.
 *
 * @param string $text Text with block labels.
 * @return string|WP_Error Raw answer text.
 */
function prozen_aip_request( $text ) {
	$s       = prozen_aip_get_settings();
	$backend = $s['ai_backend'] ?? 'disabled';

	if ( 'disabled' === $backend ) {
		return new WP_Error( 'prozen_aip_disabled', __( 'AI backend is disabled.', 'prozen-ai-proofreader' ), array( 'status' => 400 ) );
	}

	$use_schema = ! empty( $s['use_schema'] );
	$model      = ( 'default' === ( $s['wp_ai_client_model'] ?? 'default' ) ) ? null : $s['wp_ai_client_model'];
	prozen_aip_debug_log(
		'request',
		array(
			'backend'    => $backend,
			'model'      => $model,
			'format'     => 'json',
			'use_schema' => $use_schema,
			'text_chars' => mb_strlen( $text ),
		)
	);

	if ( 'openai_compat' === $backend ) {
		$answer = prozen_aip_request_openai_compat( $text, $use_schema );
	} else {
		// WP AI Client provider.
		$answer = prozen_aip_wp_ai_client_request( $text, $use_schema, $model, $backend );
	}

	if ( is_wp_error( $answer ) ) {
		return $answer;
	}

	// The editor reads the answer as JSON: report models that cannot produce it.
	return prozen_aip_check_json_answer( $answer );
}

/**
 * OpenAI-compatible API request.
 *
 * @param string $text
 * @param bool   $use_schema
 * @return string|WP_Error
 */
function prozen_aip_request_openai_compat( $text, $use_schema ) {
	$s = prozen_aip_get_settings();

	$openai_ready = '' !== $s['base_url'] && '' !== $s['model'];
	if ( ! $openai_ready ) {
		return new WP_Error( 'prozen_aip_not_configured', __( 'OpenAI-compatible API is not configured.', 'prozen-ai-proofreader' ), array( 'status' => 400 ) );
	}

	$body = array(
		'model'       => $s['model'],
		'temperature' => 0,
		'stream'      => false,
		'messages'    => array(
			array(
				'role'    => 'system',
				'content' => prozen_aip_build_prompt( 'schema' ),
			),
			array(
				'role'    => 'user',
				'content' => $text,
			),
		),
	);
	if ( $use_schema ) {
		$body['response_format'] = array(
			'type'        => 'json_schema',
			'json_schema' => array(
				'name'   => 'fixes',
				'strict' => true,
				'schema' => prozen_aip_response_schema(),
			),
		);
	}

	$timeout = (int) $s['timeout'];
	prozen_aip_debug_log(
		'openai request',
		array(
			'url'             => $s['base_url'] . '/chat/completions',
			'model'           => $s['model'],
			'format'          => 'json',
			'response_format' => isset( $body['response_format'] ) ? 'json_schema' : 'none',
			'timeout'         => $timeout,
			'text_chars'      => mb_strlen( $text ),
			'prompt_chars'    => mb_strlen( $body['messages'][0]['content'] ),
		)
	);
	prozen_aip_debug_log( 'openai system prompt', prozen_aip_debug_excerpt( $body['messages'][0]['content'], 6000 ) );
	prozen_aip_debug_log( 'openai user text', prozen_aip_debug_excerpt( $text, 1500 ) );
	if ( ! empty( $s['extend_time_limit'] ) && function_exists( 'set_time_limit' ) ) {
		// Opt-in setting (off by default): a slow model can answer after the PHP time limit of the host.
		set_time_limit( $timeout + 15 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_set_time_limit -- Optional setting, off by default, only while waiting for a slow AI server.
	}

	$response = wp_safe_remote_post(
		$s['base_url'] . '/chat/completions',
		array(
			'timeout'  => $timeout,
			'headers'  => prozen_aip_api_headers( $s ),
			'body'     => wp_json_encode( $body ),
		)
	);

	if ( is_wp_error( $response ) ) {
		return new WP_Error(
			'prozen_aip_connection',
			/* translators: %s: technical error message */
			sprintf( __( 'Could not connect to the AI server: %s', 'prozen-ai-proofreader' ), $response->get_error_message() ),
			array( 'status' => 502 )
		);
	}

	$code = (int) wp_remote_retrieve_response_code( $response );
	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	prozen_aip_debug_log(
		'openai http',
		array(
			'code'       => $code,
			'body_bytes' => strlen( wp_remote_retrieve_body( $response ) ),
			'json_valid' => is_array( $data ),
		)
	);
	prozen_aip_debug_log( 'openai body', prozen_aip_debug_excerpt( wp_remote_retrieve_body( $response ), 3000 ) );

	if ( 200 !== $code ) {
		$detail = '';
		if ( is_array( $data ) && isset( $data['error'] ) ) {
			$detail = is_array( $data['error'] ) ? ( isset( $data['error']['message'] ) ? (string) $data['error']['message'] : '' ) : (string) $data['error'];
		}
		/* translators: 1: HTTP status code, 2: server message */
		$message = sprintf( __( 'The AI server returned HTTP %1$d. %2$s', 'prozen-ai-proofreader' ), $code, wp_html_excerpt( wp_strip_all_tags( $detail ), 300, "\u{2026}" ) );
		if ( $use_schema && $code >= 400 && $code < 500 ) {
			$message .= ' ' . __( 'The model or server may not support structured JSON output. Turn off "Enforce JSON Schema" in the plugin settings or choose another model.', 'prozen-ai-proofreader' );
		}
		return new WP_Error( 'prozen_aip_http', trim( $message ), array( 'status' => 502 ) );
	}

	$content = ( is_array( $data ) && isset( $data['choices'][0]['message']['content'] ) ) ? $data['choices'][0]['message']['content'] : null;
	prozen_aip_debug_log(
		'openai choice',
		array(
			'finish_reason' => $data['choices'][0]['finish_reason'] ?? null,
			'usage'         => $data['usage'] ?? null,
			'message_keys'  => ( isset( $data['choices'][0]['message'] ) && is_array( $data['choices'][0]['message'] ) ) ? array_keys( $data['choices'][0]['message'] ) : null,
			'content_type'  => gettype( $content ),
			'content_chars' => is_string( $content ) ? mb_strlen( $content ) : null,
		)
	);
	if ( ! is_string( $content ) || '' === trim( $content ) ) {
		return new WP_Error( 'prozen_aip_empty', __( 'The AI server returned an empty answer.', 'prozen-ai-proofreader' ), array( 'status' => 502 ) );
	}

	// Some reasoning models put their thoughts into </think> tags.
	$stripped = preg_replace( '#<think>.*?</think>#is', '', $content );
	if ( null !== $stripped ) {
		$content = $stripped;
	} else {
		prozen_aip_debug_log( 'openai think-strip failed', 'preg_last_error=' . preg_last_error() );
	}
	$content = trim( $content );
	prozen_aip_debug_log( 'openai final answer', prozen_aip_debug_excerpt( $content, 3000 ) );
	return $content;
}

/**
 * Ask the server for its list of models (OpenAI-compatible API).
 *
 * @param array $override Optional settings to use instead of the saved ones (base_url, api_key).
 * @return array { ok: bool, message: string, models: string[] }
 */
function prozen_aip_fetch_models( $override = array() ) {
	$s = array_merge( prozen_aip_get_settings(), $override );
	if ( '' === $s['base_url'] ) {
		return array(
			'ok'      => false,
			'message' => __( 'Enter the server address first.', 'prozen-ai-proofreader' ),
			'models'  => array(),
		);
	}

	$response = wp_safe_remote_get(
		$s['base_url'] . '/models',
		array(
			'timeout' => 15,
			'headers' => prozen_aip_api_headers( $s ),
		)
	);
	if ( is_wp_error( $response ) ) {
		return array(
			'ok'      => false,
			/* translators: %s: technical error message */
			'message' => sprintf( __( 'Could not connect to the AI server: %s', 'prozen-ai-proofreader' ), $response->get_error_message() ),
			'models'  => array(),
		);
	}

	$code = (int) wp_remote_retrieve_response_code( $response );
	if ( 200 !== $code ) {
		return array(
			'ok'      => false,
			/* translators: %d: HTTP status code */
			'message' => sprintf( __( 'The AI server returned HTTP %d.', 'prozen-ai-proofreader' ), $code ),
			'models'  => array(),
		);
	}

	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	$ids  = array();
	if ( is_array( $data ) && isset( $data['data'] ) && is_array( $data['data'] ) ) {
		foreach ( $data['data'] as $model ) {
			if ( is_array( $model ) && isset( $model['id'] ) && is_string( $model['id'] ) && '' !== $model['id'] ) {
				$ids[] = $model['id'];
			}
		}
	}
	$ids = array_slice( array_values( array_unique( $ids ) ), 0, 300 );
	sort( $ids, SORT_NATURAL | SORT_FLAG_CASE );

	if ( ! $ids ) {
		return array(
			'ok'      => false,
			'message' => __( 'The server answered but returned no models. You can still type a model name by hand.', 'prozen-ai-proofreader' ),
			'models'  => array(),
		);
	}

	return array(
		'ok'      => true,
		/* translators: %d: number of models */
		'message' => sprintf( _n( 'Found %d model.', 'Found %d models.', count( $ids ), 'prozen-ai-proofreader' ), count( $ids ) ),
		'models'  => $ids,
	);
}

/**
 * REST callback: list models using the values typed on the settings page (OpenAI-compatible).
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response
 */
function prozen_aip_rest_models( $request ) {
	$override = array(
		'base_url' => untrailingslashit( esc_url_raw( trim( (string) $request->get_param( 'base_url' ) ), array( 'http', 'https' ) ) ),
	);
	$key   = trim( sanitize_text_field( (string) $request->get_param( 'api_key' ) ) );
	$saved = prozen_aip_get_settings();
	if ( '' !== $key && $key !== prozen_aip_mask_api_key( $saved['api_key'] ) ) {
		$override['api_key'] = $key;
	}
	return rest_ensure_response( prozen_aip_fetch_models( $override ) );
}

/**
 * REST callback: proofread one part of the article.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function prozen_aip_rest_proofread( $request ) {
	$text = (string) $request->get_param( 'text' );
	if ( '' === trim( $text ) ) {
		return new WP_Error( 'prozen_aip_no_text', __( 'There is no text to check.', 'prozen-ai-proofreader' ), array( 'status' => 400 ) );
	}
	if ( strlen( $text ) > 60000 ) {
		return new WP_Error( 'prozen_aip_too_long', __( 'The text part is too long.', 'prozen-ai-proofreader' ), array( 'status' => 413 ) );
	}
	$result = prozen_aip_request( $text );
	if ( is_wp_error( $result ) ) {
		prozen_aip_debug_log( 'rest error', $result->get_error_code() . ' | ' . $result->get_error_message() );
	}
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	$answer = array( 'content' => $result );
	if ( prozen_aip_debug_enabled() ) {
		$answer['debug'] = array(
			'answer_chars' => mb_strlen( $result ),
			'text_chars'   => mb_strlen( $text ),
		);
	}
	return rest_ensure_response( $answer );
}

/**
 * Register the proofread route.
 */
function prozen_aip_register_proofread_route() {
	register_rest_route(
		'prozen-aip/v1',
		'/proofread',
		array(
			'methods'             => 'POST',
			'callback'            => 'prozen_aip_rest_proofread',
			'permission_callback' => function () {
				return current_user_can( prozen_aip_capability() );
			},
			'args'                => array(
				'text' => array(
					'type'     => 'string',
					'required' => true,
				),
			),
		)
	);
}
add_action( 'rest_api_init', 'prozen_aip_register_proofread_route' );

/**
 * Register the model list route (administrators only) for OpenAI-compatible API.
 */
function prozen_aip_register_models_route() {
	register_rest_route(
		'prozen-aip/v1',
		'/models',
		array(
			'methods'             => 'POST',
			'callback'            => 'prozen_aip_rest_models',
			'permission_callback' => function () {
				return current_user_can( 'manage_options' );
			},
			'args'                => array(
				'base_url' => array( 'type' => 'string' ),
				'api_key'  => array( 'type' => 'string' ),
			),
		)
	);
}
add_action( 'rest_api_init', 'prozen_aip_register_models_route' );

/**
 * Settings for the proofreading test: saved settings with the connection values from the form.
 *
 * @param mixed $form Values posted from the settings page.
 * @return array
 */
function prozen_aip_test_settings( $form ) {
	$s = prozen_aip_get_settings();
	if ( ! is_array( $form ) || ! isset( $form['ai_backend'] ) ) {
		return $s;
	}

	foreach ( array( 'ai_backend', 'wp_ai_client_model', 'model' ) as $field ) {
		if ( isset( $form[ $field ] ) && is_string( $form[ $field ] ) ) {
			$s[ $field ] = sanitize_text_field( $form[ $field ] );
		}
	}
	if ( isset( $form['base_url'] ) && is_string( $form['base_url'] ) ) {
		$s['base_url'] = untrailingslashit( esc_url_raw( trim( $form['base_url'] ), array( 'http', 'https' ) ) );
	}
	if ( isset( $form['api_key'] ) && is_string( $form['api_key'] ) ) {
		$api_key = trim( sanitize_text_field( $form['api_key'] ) );
		// The masked value means "unchanged".
		if ( $api_key !== prozen_aip_mask_api_key( (string) $s['api_key'] ) ) {
			$s['api_key'] = $api_key;
		}
	}
	if ( isset( $form['timeout'] ) ) {
		$s['timeout'] = min( 600, max( 10, absint( $form['timeout'] ) ) );
	}
	$s['use_schema'] = empty( $form['use_schema'] ) ? 0 : 1;

	return $s;
}

/**
 * Apply the fixes reported by the model to one text (used by the settings page test only).
 *
 * @param string $text  Original text.
 * @param array  $fixes Fixes from the JSON answer.
 * @return array { text: string, applied: int, skipped: int }
 */
function prozen_aip_apply_fixes_to_text( $text, $fixes ) {
	$ranges  = array();
	$skipped = 0;

	foreach ( $fixes as $fix ) {
		$original    = ( is_array( $fix ) && isset( $fix['original'] ) && is_string( $fix['original'] ) ) ? $fix['original'] : '';
		$replacement = ( is_array( $fix ) && isset( $fix['replacement'] ) && is_string( $fix['replacement'] ) ) ? $fix['replacement'] : '';
		$context     = ( is_array( $fix ) && isset( $fix['context'] ) && is_string( $fix['context'] ) ) ? $fix['context'] : '';
		if ( '' === $original ) {
			++$skipped;
			continue;
		}

		$pos = false;
		// Prefer the position inside the context: the same word can occur several times.
		if ( '' !== $context ) {
			$context_pos = strpos( $text, $context );
			$inner_pos   = strpos( $context, $original );
			if ( false !== $context_pos && false !== $inner_pos ) {
				$pos = $context_pos + $inner_pos;
			}
		}
		if ( false === $pos && 1 === substr_count( $text, $original ) ) {
			$pos = strpos( $text, $original );
		}
		if ( false === $pos ) {
			++$skipped;
			continue;
		}
		$ranges[] = array( $pos, strlen( $original ), $replacement );
	}

	// Apply from the end of the text; a fix that overlaps an already applied one is skipped.
	usort(
		$ranges,
		function ( $a, $b ) {
			return $b[0] <=> $a[0];
		}
	);
	$applied = 0;
	$limit   = PHP_INT_MAX;
	foreach ( $ranges as $range ) {
		if ( $range[0] + $range[1] > $limit ) {
			++$skipped;
			continue;
		}
		$text  = substr_replace( $text, $range[2], $range[0], $range[1] );
		$limit = $range[0];
		++$applied;
	}

	return array(
		'text'    => $text,
		'applied' => $applied,
		'skipped' => $skipped,
	);
}

/**
 * REST callback: proofread a sample text as if it were an article of one block.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function prozen_aip_rest_test( $request ) {
	$text = trim( sanitize_textarea_field( (string) $request->get_param( 'text' ) ) );
	if ( '' === $text ) {
		return new WP_Error( 'prozen_aip_no_text', __( 'There is no text to check.', 'prozen-ai-proofreader' ), array( 'status' => 400 ) );
	}
	if ( mb_strlen( $text ) > 1000 ) {
		return new WP_Error( 'prozen_aip_too_long', __( 'The text part is too long.', 'prozen-ai-proofreader' ), array( 'status' => 413 ) );
	}

	// Use the values from the form instead of the saved ones, only for this request.
	$settings = prozen_aip_test_settings( $request->get_param( 'settings' ) );
	$override = function () use ( $settings ) {
		return $settings;
	};
	add_filter( 'pre_option_prozen_aip_settings', $override );
	try {
		// The same request the editor sends for one block.
		$answer = prozen_aip_request( '[[b1-' . substr( md5( $text ), 0, 4 ) . "]]\n" . $text );
	} finally {
		remove_filter( 'pre_option_prozen_aip_settings', $override );
	}
	if ( is_wp_error( $answer ) ) {
		return $answer;
	}

	$start = strpos( $answer, '{' );
	$end   = strrpos( $answer, '}' );
	$data  = ( false !== $start && false !== $end && $end > $start ) ? json_decode( substr( $answer, $start, $end - $start + 1 ), true ) : null;
	if ( ! is_array( $data ) || ! isset( $data['fixes'] ) || ! is_array( $data['fixes'] ) ) {
		return new WP_Error( 'prozen_aip_test_json', __( 'The answer is not valid JSON. Choose another model in the plugin settings.', 'prozen-ai-proofreader' ), array( 'status' => 502 ) );
	}

	$result = prozen_aip_apply_fixes_to_text( $text, $data['fixes'] );
	return rest_ensure_response(
		array(
			'fixed'   => $result['text'],
			'found'   => count( $data['fixes'] ),
			'applied' => $result['applied'],
			'skipped' => $result['skipped'],
		)
	);
}

/**
 * Register the test route (administrators only).
 */
function prozen_aip_register_test_route() {
	register_rest_route(
		'prozen-aip/v1',
		'/test',
		array(
			'methods'             => 'POST',
			'callback'            => 'prozen_aip_rest_test',
			'permission_callback' => function () {
				return current_user_can( 'manage_options' );
			},
			'args'                => array(
				'text'     => array(
					'type'     => 'string',
					'required' => true,
				),
				'settings' => array( 'type' => 'object' ),
			),
		)
	);
}
add_action( 'rest_api_init', 'prozen_aip_register_test_route' );
