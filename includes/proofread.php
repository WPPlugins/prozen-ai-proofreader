<?php
/**
 * Server-side API mode: talks to an OpenAI-compatible server.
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
 * Request headers.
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
 * Send one part of the article to the AI server.
 *
 * @param string $text Text with block labels.
 * @return string|WP_Error Raw answer text.
 */
function prozen_aip_request( $text ) {
	$s = prozen_aip_get_settings();
	if ( ! prozen_aip_api_ready() ) {
		return new WP_Error( 'prozen_aip_not_configured', __( 'API mode is not configured.', 'prozen-ai-proofreader' ), array( 'status' => 400 ) );
	}

	$use_schema = ! empty( $s['use_schema'] );
	$body       = array(
		'model'       => $s['model'],
		'temperature' => 0,
		'stream'      => false,
		'messages'    => array(
			array(
				'role'    => 'system',
				'content' => prozen_aip_build_prompt( $use_schema ? 'schema' : 'text' ),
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

	if ( 200 !== $code ) {
		$detail = '';
		if ( is_array( $data ) && isset( $data['error'] ) ) {
			$detail = is_array( $data['error'] ) ? ( isset( $data['error']['message'] ) ? (string) $data['error']['message'] : '' ) : (string) $data['error'];
		}
		/* translators: 1: HTTP status code, 2: server message */
		$message = sprintf( __( 'The AI server returned HTTP %1$d. %2$s', 'prozen-ai-proofreader' ), $code, wp_html_excerpt( wp_strip_all_tags( $detail ), 300, "\u{2026}" ) );
		if ( $use_schema && $code >= 400 && $code < 500 ) {
			$message .= ' ' . __( 'If the server does not support structured output, turn it off in the plugin settings.', 'prozen-ai-proofreader' );
		}
		return new WP_Error( 'prozen_aip_http', trim( $message ), array( 'status' => 502 ) );
	}

	$content = ( is_array( $data ) && isset( $data['choices'][0]['message']['content'] ) ) ? $data['choices'][0]['message']['content'] : null;
	if ( ! is_string( $content ) || '' === trim( $content ) ) {
		return new WP_Error( 'prozen_aip_empty', __( 'The AI server returned an empty answer.', 'prozen-ai-proofreader' ), array( 'status' => 502 ) );
	}

	// Some reasoning models put their thoughts into <think> tags.
	$content = preg_replace( '#<think>.*?</think>#s', '', $content );
	return trim( (string) $content );
}

/**
 * Ask the server for its list of models.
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
 * REST callback: list models using the values typed on the settings page.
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
		return $result;
	}
	return rest_ensure_response( array( 'content' => $result ) );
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
 * Register the model list route (administrators only).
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
