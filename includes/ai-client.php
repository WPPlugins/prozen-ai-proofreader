<?php
/**
 * WordPress AI Client integration (WP 7.0+).
 *
 * @package Prozen_AI_Proofreader
 */

defined( 'ABSPATH' ) || exit;

/**
 * Get active AI providers (configured in Connectors + registered in AI Client).
 *
 * @return array[id => connector_data]
 */
function prozen_aip_get_active_ai_providers(): array {
	if ( ! function_exists( 'wp_supports_ai' ) || ! function_exists( 'wp_get_connectors' ) || ! wp_supports_ai() ) {
		return array();
	}

	$registry = \WordPress\AiClient\AiClient::defaultRegistry();
	$active   = array();

	foreach ( wp_get_connectors() as $id => $connector ) {
		if ( 'ai_provider' !== ( $connector['type'] ?? '' ) ) {
			continue;
		}
		if ( ! $registry->hasProvider( $id ) || ! $registry->isProviderConfigured( $id ) ) {
			continue;
		}
		$active[ $id ] = $connector;
	}

	return $active;
}

/**
 * Get models for a specific provider that support text generation.
 *
 * @param string $provider_id
 * @return string[] List of model IDs.
 */
function prozen_aip_get_provider_models( string $provider_id ): array {
	if ( ! function_exists( 'wp_supports_ai' ) || ! wp_supports_ai() ) {
		return array();
	}

	$registry = \WordPress\AiClient\AiClient::defaultRegistry();
	if ( ! $registry->hasProvider( $provider_id ) ) {
		return array();
	}

	$requirements = new \WordPress\AiClient\Providers\Models\DTO\ModelRequirements(
		array( \WordPress\AiClient\Providers\Models\Enums\CapabilityEnum::textGeneration() ),
		array()
	);

	try {
		$models = $registry->findProviderModelsMetadataForSupport( $provider_id, $requirements );
		$ids    = array();
		foreach ( $models as $model ) {
			$ids[] = $model->getId();
		}
		return $ids;
	} catch ( \Throwable $e ) {
		return array();
	}
}

/**
 * Check if a specific provider is configured.
 *
 * @param string $provider_id
 * @return bool
 */
function prozen_aip_is_provider_configured( string $provider_id ): bool {
	if ( ! function_exists( 'wp_supports_ai' ) || ! wp_supports_ai() ) {
		return false;
	}
	return \WordPress\AiClient\AiClient::isConfigured( $provider_id );
}

/**
 * Send proofread request via WP AI Client.
 *
 * @param string      $text        Text with block labels.
 * @param bool        $use_schema  Whether to request structured JSON output.
 * @param string|null $model       Model ID or null for Default (provider default).
 * @param string      $provider_id Provider ID (e.g. 'anthropic', 'google', 'openai').
 * @return string|WP_Error Raw answer text or WP_Error.
 */
function prozen_aip_wp_ai_client_request( string $text, bool $use_schema = true, ?string $model = null, string $provider_id = '' ) {
	if ( ! function_exists( 'wp_ai_client_prompt' ) || ! prozen_aip_is_provider_configured( $provider_id ) ) {
		return new WP_Error(
			'prozen_aip_wp_ai_unavailable',
            /* translators: %s: AI provider identifier (e.g., openai, anthropic). */
            sprintf( __( 'Provider "%s" is not configured.', 'prozen-ai-proofreader' ), $provider_id ),
			array( 'status' => 503 )
		);
	}

	$prompt_text_schema = prozen_aip_build_prompt( 'schema' );

	/**
	 * Clean model response: strip reasoning blocks, explanations, markdown code fences, etc.
	 */
	$clean_response = function ( string $raw ): string {
		$cleaned = $raw;

		if ( '' === $cleaned ) {
			return '';
		}

		// Unicode markers used in the prompt.
		$o = "\u{27E6}"; // ⟦
		$c = "\u{27E7}"; // ⟧
		// Remove reasoning blocks written in <think> tags.
		$stripped = preg_replace( '#<think>.*?</think>#is', '', $cleaned );
		if ( null !== $stripped ) {
			$cleaned = $stripped;
		}

		// NOTE: Do NOT remove ⟦...⟧ blocks — they are part of the expected response format!

		// Remove markdown code fences (```json ... ``` or ``` ... ```).
		$cleaned = preg_replace( '#^```[a-zA-Z]*\n#', '', $cleaned );
		$cleaned = preg_replace( '#\n```$#', '', $cleaned );
		$cleaned = preg_replace( '#^```\n#', '', $cleaned );
		$cleaned = preg_replace( '#\n```$#', '', $cleaned );

		// Remove leading/trailing explanatory text before first ⟦FIX⟧ or { or ⟦DOC⟧.
		$first_fix = strpos( $cleaned, $o . 'FIX' );
		$first_doc = strpos( $cleaned, $o . 'DOC' );
		$first_json = strpos( $cleaned, '{' );
		$first_pos = null;
		foreach ( array_filter( array( $first_fix, $first_doc, $first_json ), fn( $v ) => $v !== false ) as $pos ) {
			if ( $first_pos === null || $pos < $first_pos ) {
				$first_pos = $pos;
			}
		}
		if ( $first_pos !== null && $first_pos > 0 ) {
			$cleaned = substr( $cleaned, $first_pos );
		}

		// Remove trailing text after last ⟦END⟧ or }.
		$end_marker = $o . 'END' . $c;
		$last_end   = strrpos( $cleaned, $end_marker );
		$cut        = ( false === $last_end ) ? false : $last_end + strlen( $end_marker );
		$last_brace = strrpos( $cleaned, '}' );
		if ( false !== $last_brace && ( false === $cut || $last_brace + 1 > $cut ) ) {
			$cut = $last_brace + 1;
		}
		if ( false !== $cut && $cut < strlen( $cleaned ) ) {
			$cleaned = substr( $cleaned, 0, $cut );
		}

		return trim( $cleaned );
	};

	/**
	 * Inner function to attempt a request with given prompt and schema flag.
	 */
	$attempt    = function ( string $prompt, bool $with_schema ) use ( $provider_id, $model, $text, $clean_response ) {
		$context = array(
			'provider' => $provider_id,
			'model'    => $model,
			'schema'   => $with_schema,
		);

		try {
			if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
				return new WP_Error(
					'prozen_aip_wp_ai_unavailable',
					/* translators: %s: AI provider identifier (e.g., openai, anthropic). */
					sprintf( __( 'Provider "%s" is not configured.', 'prozen-ai-proofreader' ), $provider_id ),
					array( 'status' => 503 )
				);
			}
			$builder = wp_ai_client_prompt( $prompt )
				->with_text( $text )
				->using_temperature( 0 );

			if ( $provider_id ) {
				$builder->using_provider( $provider_id );
			}
			if ( $model && 'default' !== $model ) {
				$builder->using_model_preference( $model );
			}
			if ( $with_schema ) {
				$builder->as_json_response( prozen_aip_response_schema() );
			}

			if ( ! $builder->is_supported_for_text_generation() ) {
				return new WP_Error( 'prozen_aip_wp_ai_unsupported', __( 'The selected model does not support this kind of request. Choose another model in the plugin settings.', 'prozen-ai-proofreader' ), array( 'status' => 501 ) );
			}

			prozen_aip_debug_log(
				'wp-ai request',
				array_merge(
					$context,
					array(
						'prompt_chars' => mb_strlen( $prompt ),
						'text_chars'   => mb_strlen( $text ),
					)
				)
			);
			// Use generate_text_result to get full response object for better error handling.
			$result_obj = $builder->generate_text_result();

			if ( is_wp_error( $result_obj ) ) {
				prozen_aip_debug_log( 'WP_Error', $result_obj->get_error_message() . ' | Context: ' . wp_json_encode( $context ) );
				return $result_obj;
			}

			// Extract text from result object.
			$raw_text = '';
			if ( is_string( $result_obj ) ) {
				$raw_text = $result_obj;
			} elseif ( is_object( $result_obj ) && method_exists( $result_obj, 'toMessage' ) ) {
				$message = $result_obj->toMessage();
				if ( method_exists( $message, 'getParts' ) ) {
					foreach ( $message->getParts() as $part ) {
						if ( method_exists( $part, 'getText' ) && null !== $part->getText() && ( ! method_exists( $part, 'getChannel' ) || $part->getChannel()->isContent() ) ) {
							$raw_text .= $part->getText();
						}
					}
				}
			}

			if ( '' === $raw_text ) {
				if ( prozen_aip_debug_enabled() ) {
					prozen_aip_debug_log(
						'empty text',
						array(
							'context'      => $context,
							'result_type'  => gettype( $result_obj ),
							'result_class' => is_object( $result_obj ) ? get_class( $result_obj ) : null,
						)
					);
					if ( is_object( $result_obj ) ) {
						try {
							foreach ( $result_obj->getCandidates() as $candidate ) {
								$kinds = array();
								foreach ( $candidate->getMessage()->getParts() as $part ) {
									$kinds[] = $part->getChannel()->value . '/' . $part->getType()->value;
								}
								prozen_aip_debug_log( 'candidate finish reason', $candidate->getFinishReason()->value . ' | parts: ' . implode( ', ', $kinds ) );
							}
						} catch ( Throwable $e ) {
							prozen_aip_debug_log( 'could not inspect candidates', $e->getMessage() );
						}
					}
				}
				return new WP_Error( 'prozen_aip_empty_response', __( 'The AI returned an empty response. If the model uses long reasoning, try a different model or provider.', 'prozen-ai-proofreader' ), array( 'status' => 502 ) );
			}

			$cleaned = $clean_response( $raw_text );

			prozen_aip_debug_log(
				'wp-ai answer',
				array(
					'raw_chars'     => mb_strlen( $raw_text ),
					'cleaned_chars' => mb_strlen( $cleaned ),
					'schema'        => $with_schema,
				)
			);
			prozen_aip_debug_log( 'wp-ai raw', prozen_aip_debug_excerpt( $raw_text, 3000 ) );
			prozen_aip_debug_log( 'wp-ai cleaned', prozen_aip_debug_excerpt( $cleaned, 3000 ) );

			return $cleaned;

		} catch ( Throwable $e ) {
			prozen_aip_debug_log( 'exception', $e->getMessage() . ' | Context: ' . wp_json_encode( $context ) );
			prozen_aip_debug_log( 'exception trace', $e->getTraceAsString() );
			return new WP_Error( 'prozen_aip_wp_ai_exception', $e->getMessage(), array( 'status' => 500 ) );
		}
	};

	if ( $use_schema ) {
		$result = $attempt( $prompt_text_schema, true );
		if ( ! is_wp_error( $result ) || 'prozen_aip_empty_response' === $result->get_error_code() ) {
			return $result;
		}
		// The model or provider may not accept a schema: ask for JSON in the prompt only.
		prozen_aip_debug_log( 'request with schema failed, retrying with JSON in the prompt only', $result->get_error_code() . ' | ' . $result->get_error_message() );
	}

	$result = $attempt( $prompt_text_schema, false );
	if ( is_wp_error( $result ) && ! in_array( $result->get_error_code(), array( 'prozen_aip_empty_response', 'prozen_aip_wp_ai_unsupported' ), true ) ) {
		// Add a hint: the model may not support JSON output at all.
		return new WP_Error(
			$result->get_error_code(),
			trim( $result->get_error_message() . ' ' . __( 'If this model does not support JSON output, choose another model in the plugin settings.', 'prozen-ai-proofreader' ) ),
			$result->get_error_data()
		);
	}
	return $result;
}

/**
 * REST callback: get models for a specific WP AI Client provider.
 *
 * @param WP_REST_Request $request
 * @return WP_REST_Response
 */
function prozen_aip_rest_provider_models( $request ) {
	$provider_id = sanitize_text_field( (string) $request->get_param( 'provider' ) );
	if ( ! $provider_id ) {
		return new WP_Error( 'prozen_aip_no_provider', __( 'Provider parameter is required.', 'prozen-ai-proofreader' ), array( 'status' => 400 ) );
	}

	$models = prozen_aip_get_provider_models( $provider_id );

	return rest_ensure_response( array(
		'provider' => $provider_id,
		'models'   => $models,
	) );
}

/**
 * Register the provider models route.
 */
function prozen_aip_register_provider_models_route() {
	register_rest_route(
		'prozen-aip/v1',
		'/provider-models',
		array(
			'methods'             => 'GET',
			'callback'            => 'prozen_aip_rest_provider_models',
			'permission_callback' => function () {
				return current_user_can( 'manage_options' );
			},
			'args'                => array(
				'provider' => array(
					'type'     => 'string',
					'required' => true,
				),
			),
		)
	);
}
add_action( 'rest_api_init', 'prozen_aip_register_provider_models_route' );
