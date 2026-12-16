<?php
/**
 * AI provider (OpenAI-compatible chat completions API).
 *
 * Works with any OpenAI-compatible endpoint: OpenAI, Azure OpenAI (v1
 * deployment path), Google Gemini OpenAI-compat, Groq, OpenRouter,
 * Together, Ollama (with /v1), LM Studio, etc.
 *
 * Credentials are stored server-side in WordPress options and are never
 * exposed through the REST API. The provider is registered on the
 * `aks_story_planner` filter; any number of alternative providers may be
 * registered the same way from other plugins.
 *
 * Contract of the `aks_story_planner` filter:
 *   returns array{scenes: array, usage?: array} on success,
 *   WP_Error on failure (the story planner will surface the error reason
 *   and fall back to the deterministic planner), null when unconfigured.
 *
 * @package ai-kids-studio-core
 */

defined( 'ABSPATH' ) || exit;

class AKS_Core_AI_Provider {

	private const TIMEOUT      = 90;
	private const MAX_ATTEMPTS = 3;

	public static function init(): void {
		add_filter( 'aks_story_planner', array( __CLASS__, 'plan_scenes' ), 10, 2 );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function is_configured(): bool {
		return (string) get_option( 'aks_ai_provider', 'none' ) !== 'none'
			&& '' !== trim( (string) get_option( 'aks_ai_api_key', '' ) );
	}

	public static function config(): array {
		return array(
			'provider' => (string) get_option( 'aks_ai_provider', 'none' ),
			'base_url' => untrailingslashit( (string) get_option( 'aks_ai_base_url', 'https://api.openai.com/v1' ) ),
			'model'    => (string) get_option( 'aks_ai_model', 'gpt-4o-mini' ),
		);
	}

	/* ────────────────────────────────────────────────────────────────
	 * REST
	 * ──────────────────────────────────────────────────────────────── */

	public static function register_routes(): void {
		register_rest_route(
			AKS_CORE_REST_NAMESPACE,
			'/ai/test',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'test_handler' ),
				'permission_callback' => static fn() => current_user_can( 'manage_options' ),
			)
		);
	}

	/** GET /ai/test — connection validation for admins. */
	public static function test_handler() {
		$result = self::test_connection();
		if ( is_wp_error( $result ) ) {
			return new WP_REST_Response(
				array(
					'ok'      => false,
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
				),
				200
			);
		}
		return new WP_REST_Response( array( 'ok' => true, 'data' => $result ) );
	}

	/** Send a tiny completion to verify provider, key, model and JSON mode. */
	public static function test_connection() {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'aks_ai_not_configured', __( 'The AI provider is not configured (provider and API key are required).', 'ai-kids-studio-core' ) );
		}
		$result = self::request_completion(
			array(
				array(
					'role'    => 'system',
					'content' => 'Reply with a single JSON object: {"ok": true}',
				),
			),
			0.0,
			true
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$parsed = json_decode( $result['content'], true );
		if ( ! is_array( $parsed ) ) {
			return new WP_Error( 'aks_ai_invalid_response', __( 'The model replied with non-JSON content while JSON mode was requested.', 'ai-kids-studio-core' ) );
		}
		return array(
			'model'    => self::config()['model'],
			'usage'    => $result['usage'],
			'latency'  => $result['latency'],
		);
	}

	/* ────────────────────────────────────────────────────────────────
	 * Core request layer
	 * ──────────────────────────────────────────────────────────────── */

	/**
	 * Perform a chat completion with retries, timeout and usage capture.
	 *
	 * @return array{content: string, usage: array, latency: float}|WP_Error
	 */
	private static function request_completion( array $messages, float $temperature, bool $json_mode ): array {
		$cfg     = self::config();
		$api_key = (string) get_option( 'aks_ai_api_key' );

		$payload = array(
			'model'       => $cfg['model'],
			'temperature' => $temperature,
			'messages'    => $messages,
		);
		if ( $json_mode ) {
			// Supported by OpenAI and most compatible endpoints; harmless
			// where it is ignored because the prompt also demands JSON.
			$payload['response_format'] = array( 'type' => 'json_object' );
		}

		$attempt  = 0;
		$started  = microtime( true );

		while ( true ) {
			$attempt++;
			$response = wp_remote_post(
				$cfg['base_url'] . '/chat/completions',
				array(
					'timeout' => self::TIMEOUT,
					'headers' => array(
						'Content-Type'  => 'application/json',
						'Authorization' => 'Bearer ' . $api_key,
					),
					'body'    => wp_json_encode( $payload ),
				)
			);

			if ( is_wp_error( $response ) ) {
				$message = $response->get_error_message();
				if ( $attempt < self::MAX_ATTEMPTS ) {
					usleep( $attempt * 1000000 );
					continue;
				}
				return new WP_Error( 'aks_ai_network', sprintf( __( 'AI request failed after %d attempts: %s', 'ai-kids-studio-core' ), $attempt, $message ) );
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			$body = json_decode( wp_remote_retrieve_body( $response ), true );

			// 401/403/404 are deterministic credential/model errors — no retry.
			if ( 401 === $code || 403 === $code ) {
				return new WP_Error( 'aks_ai_auth', __( 'The AI API key was rejected (401/403). Check the key and the provider base URL.', 'ai-kids-studio-core' ) );
			}
			if ( 404 === $code ) {
				return new WP_Error( 'aks_ai_model_not_found', sprintf( __( 'The AI endpoint returned 404 — check the base URL and the model name "%s".', 'ai-kids-studio-core' ), $cfg['model'] ) );
			}
			if ( 429 === $code || $code >= 500 ) {
				if ( $attempt < self::MAX_ATTEMPTS ) {
					$retry_after = (int) ( $body['retry_after'] ?? 0 );
					usleep( max( $retry_after, $attempt ) * 1000000 );
					continue;
				}
				return new WP_Error( 'aks_ai_upstream', sprintf( __( 'The AI provider returned HTTP %d after %d attempts.', 'ai-kids-studio-core' ), $code, $attempt ) );
			}
			if ( 200 !== $code ) {
				$detail = is_array( $body ) ? (string) ( $body['error']['message'] ?? wp_json_encode( $body ) ) : '';
				return new WP_Error( 'aks_ai_http', sprintf( __( 'The AI provider returned HTTP %d: %s', 'ai-kids-studio-core' ), $code, mb_substr( $detail, 0, 300 ) ) );
			}

			$content = (string) ( $body['choices'][0]['message']['content'] ?? '' );
			if ( '' === $content ) {
				if ( $attempt < self::MAX_ATTEMPTS ) {
					usleep( $attempt * 1000000 );
					continue;
				}
				return new WP_Error( 'aks_ai_empty', __( 'The AI model returned an empty completion.', 'ai-kids-studio-core' ) );
			}

			return array(
				'content' => $content,
				'usage'   => array(
					'prompt_tokens'     => (int) ( $body['usage']['prompt_tokens'] ?? 0 ),
					'completion_tokens' => (int) ( $body['usage']['completion_tokens'] ?? 0 ),
					'total_tokens'      => (int) ( $body['usage']['total_tokens'] ?? 0 ),
				),
				'latency' => round( microtime( true ) - $started, 2 ),
				'attempts' => $attempt,
			);
		}
	}

	/* ────────────────────────────────────────────────────────────────
	 * Story planner provider
	 * ──────────────────────────────────────────────────────────────── */

	/**
	 * `aks_story_planner` filter callback.
	 *
	 * @param null|array $scenes  Incoming value (null).
	 * @param array      $context Story context (text, characters, backgrounds).
	 * @return array|WP_Error|null
	 */
	public static function plan_scenes( $scenes, array $context ) {
		if ( ! self::is_configured() ) {
			return null;
		}

		$messages = array(
			array(
				'role'    => 'system',
				'content' => "You are a children's animation scene planner for Arabic stories. Reply ONLY with a single JSON object: {\"scenes\": [...]}. Use ONLY the character/background/animation ids you are given — never invent ids. Write all story text in Arabic.",
			),
			array(
				'role'    => 'user',
				'content' => self::build_prompt( $context ),
			),
		);

		$result = self::request_completion( $messages, 0.4, true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$raw    = $result['content'];
		$parsed = json_decode( $raw, true );

		// Some models wrap JSON in markdown fences — strip and retry once.
		if ( ! is_array( $parsed ) && preg_match( '/\{.*\}/s', $raw, $m ) ) {
			$parsed = json_decode( $m[0], true );
		}
		if ( ! is_array( $parsed ) || ! is_array( $parsed['scenes'] ?? null ) || empty( $parsed['scenes'] ) ) {
			return new WP_Error( 'aks_ai_invalid_json', __( 'The AI reply was not a valid scene plan (invalid JSON or empty scenes array).', 'ai-kids-studio-core' ) );
		}
		if ( count( $parsed['scenes'] ) > 100 ) {
			return new WP_Error( 'aks_ai_too_many', __( 'The AI returned more than 100 scenes.', 'ai-kids-studio-core' ) );
		}

		return array(
			'scenes' => array_values( $parsed['scenes'] ),
			'usage'  => $result['usage'],
		);
	}

	/**
	 * Build the prompt, embedding the REAL animation ids so the model
	 * cannot reference clips that do not exist.
	 */
	private static function build_prompt( array $context ): string {
		$characters = array();
		foreach ( $context['characters'] as $c ) {
			$characters[] = sprintf(
				'- id: %d, name: %s, allowed animations: %s',
				$c['id'],
				$c['name'],
				empty( $c['animations'] ) ? '(none registered)' : implode( ', ', $c['animations'] )
			);
		}
		$backgrounds = array();
		foreach ( $context['backgrounds'] as $b ) {
			$backgrounds[] = sprintf( '- id: %d, name: %s', $b['id'], $b['name'] );
		}

		return sprintf(
			"Divide this Arabic children's story into 3-10 scenes.\n\nSTORY:\n%s\n\nCHARACTERS (use only these ids and only their allowed animation ids):\n%s\n\nBACKGROUNDS (use only these ids):\n%s\n\nOutput JSON with key \"scenes\", each scene:\n{\"scene_number\": int, \"title\": string (Arabic), \"description\": string (Arabic, 1-2 sentences describing what happens visually), \"duration\": float (3-20), \"background_id\": int, \"characters\": [{\"character_id\": int, \"animation_id\": string, \"position\": [x,y,z], \"scale\": 1}], \"dialogue\": [{\"character_id\": int, \"text\": string (Arabic)}], \"narration\": string (Arabic narration for this scene, may be empty), \"camera\": {\"type\": \"wide|front|close|side|custom\", \"position\": [x,y,z], \"target\": [x,y,z], \"zoom\": 1}, \"transition\": \"none|fade|slide|zoom\", \"sfx\": [string], \"assets\": [string] (asset names required by this scene, e.g. background/character references)}",
			$context['story_text'],
			implode( "\n", $characters ),
			implode( "\n", $backgrounds )
		);
	}
}

AKS_Core_AI_Provider::init();
