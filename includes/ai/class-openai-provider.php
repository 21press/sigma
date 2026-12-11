<?php
/**
 * OpenAI Chat Completions over wp_remote_post (§7.1).
 *
 * @package TwentyOnePress\Sigma
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\AI;

defined( 'ABSPATH' ) || exit;

/**
 * OpenAI caches a repeated prompt prefix by itself; the corpus goes first in a stable order so the
 * prefix repeats. No sampling parameters are sent (newer models reject them).
 *
 * Checked on 2026-11-24 against developers.openai.com/api/reference (chat completions create and
 * streaming events) and the model pages: instructions go in `developer` messages (o1 and newer);
 * `max_completion_tokens` includes reasoning tokens and every listed model reasons at `medium` by
 * default, so each request sets the lowest effort the model accepts, or the cap would be spent on
 * reasoning and the answer cut off.
 */
final class OpenAI_Provider implements Streaming_Provider {

	public const ENDPOINT = 'https://api.openai.com/v1/chat/completions';

	/**
	 * The lowest `reasoning_effort` each offered model accepts (the 6.2 models reject `none`). Other
	 * models (added with the `sigma_models` filter) get none sent; `sigma_openai_request` can add it.
	 */
	/**
	 * OpenRouter's reasoning efforts, lowest first (openrouter.ai/docs/use-cases/reasoning-tokens, checked on
	 * 2026-12-11): `none` turns reasoning off; a model whose reasoning is mandatory rejects `none`.
	 */
	public const OPENROUTER_EFFORTS = array( 'none', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max' );

	public const REASONING = array(
		'gpt-6-luna'    => 'none',
		'gpt-6.1-terra' => 'none',
		'gpt-6.2-sol'   => 'low',
		'gpt-6.2-astra' => 'low',
	);

	/**
	 * Create the provider.
	 *
	 * @param string $api_key      Key; never logged or returned.
	 * @param string $endpoint     Chat Completions URL.
	 * @param string $id           openai, or the id of an OpenAI-compatible provider (§21: openrouter, …, custom-<n>).
	 * @param string $auth         bearer | api-key (Azure) | none (a local server without a key).
	 * @param bool   $stream_usage Ask for usage in the stream (`stream_options`); some compatible servers reject it.
	 * @param bool   $compat       An OpenAI-compatible server: plain Chat Completions (`system`, `max_tokens`).
	 * @param array  $reasoning    OpenRouter only: model id => the lowest reasoning effort it accepts (from Load models).
	 */
	public function __construct(
		private readonly string $api_key,
		private readonly string $endpoint = self::ENDPOINT,
		private readonly string $id = 'openai',
		private readonly string $auth = 'bearer',
		private readonly bool $stream_usage = true,
		private readonly bool $compat = false,
		private readonly array $reasoning = array()
	) {}

	/**
	 * An OpenAI-compatible provider (§21, ported from Flareo AI 1.1.1): OpenRouter, Mistral, xAI,
	 * Perplexity, Azure OpenAI, Ollama, LM Studio or a custom server. All speak Chat Completions at
	 * `{base_url}/chat/completions`; Azure at
	 * `{base_url}/openai/deployments/{deployment}/chat/completions?api-version=…` with an api-key header.
	 *
	 * @param string               $id      Provider id.
	 * @param array<string, mixed> $profile Providers::profile(): preset, base_url, api_version, deployment, needs_key, stream_usage.
	 * @param string               $api_key Key, or '' for a local server.
	 */
	public static function compatible( string $id, array $profile, string $api_key ): self {
		// Only http(s) ever reaches the HTTP layer or cURL (never file:, gopher: …): another scheme leaves
		// no endpoint, and every call fails with bad_base_url. A base given with the path already on
		// (…/chat/completions) is taken as the base.
		$base   = (string) preg_replace( '#/chat/completions$#i', '', rtrim( trim( (string) ( $profile['base_url'] ?? '' ) ), '/' ) );
		$scheme = strtolower( (string) wp_parse_url( $base, PHP_URL_SCHEME ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === (string) wp_parse_url( $base, PHP_URL_HOST ) ) {
			return new self( $api_key, '', $id, 'none', false, true );
		}
		if ( 'azure' === ( $profile['preset'] ?? '' ) ) {
			$url = $base . '/openai/deployments/' . rawurlencode( (string) ( $profile['deployment'] ?? '' ) ) . '/chat/completions?api-version=' . rawurlencode( (string) ( $profile['api_version'] ?? '' ) );
			return new self( $api_key, $url, $id, 'api-key', true, true );
		}
		// A local server (Ollama, LM Studio, custom) may run without a key; a hosted one may not.
		$keyless = '' === $api_key && empty( $profile['needs_key'] );
		// OpenRouter alone takes the unified `reasoning` parameter; the other presets get none.
		$reasoning = 'openrouter' === ( $profile['preset'] ?? '' ) ? (array) ( $profile['reasoning'] ?? array() ) : array();
		return new self( $api_key, $base . '/chat/completions', $id, $keyless ? 'none' : 'bearer', ! empty( $profile['stream_usage'] ), true, $reasoning );
	}

	/**
	 * The lowest reasoning effort an OpenRouter model accepts, from its entry in OpenRouter's model list
	 * (`reasoning.mandatory`, `reasoning.supported_efforts`, `supported_parameters`); '' when it takes no reasoning
	 * parameter. `none` unless reasoning is mandatory or `none` isn't listed; a mandatory model with no list: `minimal`.
	 *
	 * @param array<string, mixed> $model One model from GET /api/v1/models.
	 */
	public static function openrouter_effort( array $model ): string {
		if ( ! in_array( 'reasoning', (array) ( $model['supported_parameters'] ?? array() ), true ) ) {
			return '';
		}
		$info      = (array) ( $model['reasoning'] ?? array() );
		$mandatory = ! empty( $info['mandatory'] );
		$listed    = array_values( array_intersect( self::OPENROUTER_EFFORTS, (array) ( $info['supported_efforts'] ?? array() ) ) );
		foreach ( $listed ? $listed : self::OPENROUTER_EFFORTS as $effort ) {
			if ( ! ( $mandatory && 'none' === $effort ) ) {
				return $effort;
			}
		}
		return '';
	}

	/**
	 * Provider id.
	 */
	public function id(): string {
		return $this->id;
	}

	/**
	 * Request headers.
	 *
	 * @param bool $stream For a stream.
	 * @return array<string, string>
	 */
	private function headers( bool $stream = false ): array {
		$headers = array( 'content-type' => 'application/json' );
		if ( $stream ) {
			$headers['accept'] = 'text/event-stream';
		}
		if ( 'api-key' === $this->auth ) {
			$headers['api-key'] = $this->api_key;
		} elseif ( 'bearer' === $this->auth ) {
			$headers['authorization'] = 'Bearer ' . $this->api_key;
		}
		return $headers;
	}

	/**
	 * The `no_key` error when a key is needed and missing.
	 */
	private function missing_key(): ?\WP_Error {
		if ( '' === $this->endpoint ) {
			return new \WP_Error(
				'ai_unavailable',
				__( 'The provider\'s base URL must start with https:// (or http:// for this server).', 'sigma' ),
				array(
					'status' => 503,
					'reason' => 'bad_base_url',
				)
			);
		}
		if ( '' !== $this->api_key || 'none' === $this->auth ) {
			return null;
		}
		return new \WP_Error(
			'ai_unavailable',
			$this->compat ? __( 'No API key is set.', 'sigma' ) : __( 'No OpenAI API key is set.', 'sigma' ),
			array(
				'status' => 503,
				'reason' => 'no_key',
			)
		);
	}

	/**
	 * The request body.
	 *
	 * @param Prompt                                     $prompt   System prompt.
	 * @param list<array{role: string, content: string}> $messages Turns.
	 * @param array<string, mixed>                       $options  model, max_tokens.
	 * @return array<string, mixed>
	 */
	public function body( Prompt $prompt, array $messages, array $options ): array {
		$model = (string) ( $options['model'] ?? 'gpt-6-luna' );
		$cap   = min( Provider::MAX_OUTPUT_TOKENS, max( 1, (int) ( $options['max_tokens'] ?? 900 ) ) ); // §10b: never above 1,200, reasoning included.
		$role  = $this->compat ? 'system' : 'developer'; // Compatible servers know `system`; OpenAI prefers `developer`.
		// One system (developer) message, the cached part first so prefix caching still matches; none when empty.
		// Mistral, Perplexity and some local servers refuse empty content or a second system message.
		$joined = $prompt->joined();
		$system = '' === $joined ? array() : array(
			array(
				'role'    => $role,
				'content' => $joined,
			),
		);
		$body   = array(
			'model'    => $model,
			'messages' => array_merge( $system, Prompt::turns( $messages ) ),
		);
		$body[ $this->compat ? 'max_tokens' : 'max_completion_tokens' ] = $cap;
		$effort = (string) ( $this->reasoning[ $model ] ?? '' );
		if ( $this->compat && in_array( $effort, self::OPENROUTER_EFFORTS, true ) ) {
			// OpenRouter (§10b): a model that reasons by default would spend the 1,200-token cap thinking and send no
			// text. Off where it can be, else its lowest effort; `exclude` keeps the reasoning text out of the reply.
			$body['reasoning'] = array(
				'effort'  => $effort,
				'exclude' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- OpenRouter's reasoning.exclude, not a WP_Query argument.
			);
		}
		if ( ! $this->compat && isset( self::REASONING[ $model ] ) ) {
			$body['reasoning_effort'] = self::REASONING[ $model ];
		}
		/**
		 * Filters the OpenAI (or OpenAI-compatible) request body.
		 *
		 * @param array  $body Body.
		 * @param string $id   openai, or the compatible provider's id.
		 */
		return (array) \TwentyOnePress\Sigma\Hooks::filter( 'openai_request', $body, $this->id );
	}

	/**
	 * Call the API.
	 *
	 * @param Prompt                                     $prompt   System prompt.
	 * @param list<array{role: string, content: string}> $messages Turns.
	 * @param array<string, mixed>                       $options  model, max_tokens.
	 * @return Answer|\WP_Error
	 */
	public function answer( Prompt $prompt, array $messages, array $options ) {
		$missing = $this->missing_key();
		if ( $missing ) {
			return $missing;
		}
		$body     = $this->body( $prompt, $messages, $options );
		$response = wp_remote_post(
			$this->endpoint,
			array(
				'timeout'     => 45,
				'redirection' => 0, // Never replay the key to another host.
				'headers'     => $this->headers(),
				'body'        => (string) wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return self::fail( 'http_error', $response->get_error_code() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $data ) ) {
			return self::fail( self::status_reason( $code, $data ), is_array( $data ) ? self::error_code( $data ) : 'bad_json' );
		}
		$choice = (array) ( $data['choices'][0] ?? array() );
		$text   = trim( (string) ( $choice['message']['content'] ?? '' ) );
		$failed = self::finished( (string) ( $choice['finish_reason'] ?? '' ), ! empty( $choice['message']['refusal'] ), $text );
		if ( null !== $failed ) {
			return $failed;
		}
		$usage  = (array) ( $data['usage'] ?? array() );
		$cached = (int) ( $usage['prompt_tokens_details']['cached_tokens'] ?? 0 );
		return new Answer(
			$text,
			(string) ( $data['model'] ?? $body['model'] ),
			array(
				'input'       => max( 0, (int) ( $usage['prompt_tokens'] ?? 0 ) - $cached ),
				'cache_write' => 0,
				'cache_read'  => $cached,
				'output'      => (int) ( $usage['completion_tokens'] ?? 0 ),
			)
		);
	}

	/**
	 * Whether this request can stream.
	 */
	public function can_stream(): bool {
		return null !== Stream_Transport::get();
	}

	/**
	 * Stream the answer (Chat Completions with `stream: true`, §8.3).
	 *
	 * @param Prompt                                     $prompt   System prompt.
	 * @param list<array{role: string, content: string}> $messages Turns.
	 * @param array<string, mixed>                       $options  model, max_tokens.
	 * @param callable(string): void                     $on_text  Text deltas.
	 * @param callable(): void                           $on_tick  About once a second.
	 * @return Answer|\WP_Error
	 */
	public function stream( Prompt $prompt, array $messages, array $options, callable $on_text, callable $on_tick ) {
		$missing = $this->missing_key();
		if ( $missing ) {
			return $missing;
		}
		$transport = Stream_Transport::get();
		if ( null === $transport ) {
			return $this->answer( $prompt, $messages, $options );
		}
		$body = $this->body( $prompt, $messages, $options ) + array( 'stream' => true );
		if ( $this->stream_usage ) {
			$body['stream_options'] = array( 'include_usage' => true );
		}
		$parser  = new Sse_Parser();
		$text    = '';
		$model   = (string) $body['model'];
		$usage   = array(
			'input'       => 0,
			'cache_write' => 0,
			'cache_read'  => 0,
			'output'      => 0,
		);
		$refused = false;
		$finish  = '';
		$error   = '';
		$result  = $transport(
			$this->endpoint,
			$this->headers( true ),
			(string) wp_json_encode( $body ),
			static function ( string $chunk ) use ( $parser, $on_text, &$text, &$model, &$usage, &$refused, &$finish, &$error ): void {
				foreach ( $parser->feed( $chunk ) as $event ) {
					if ( '[DONE]' === trim( $event['data'] ) ) {
						continue;
					}
					$data = json_decode( $event['data'], true );
					if ( ! is_array( $data ) ) {
						continue;
					}
					if ( isset( $data['error'] ) ) {
						$error = is_array( $data['error'] ) ? (string) ( $data['error']['code'] ?? $data['error']['type'] ?? 'error' ) : 'error';
						continue;
					}
					$model  = (string) ( $data['model'] ?? $model );
					$finish = (string) ( $data['choices'][0]['finish_reason'] ?? $finish );
					$delta  = (array) ( $data['choices'][0]['delta'] ?? array() );
					if ( ! empty( $delta['refusal'] ) ) {
						$refused = true;
					}
					if ( isset( $delta['content'] ) && '' !== (string) $delta['content'] ) {
						$text .= (string) $delta['content'];
						$on_text( (string) $delta['content'] );
					}
					if ( ! empty( $data['usage'] ) ) {
						$u      = (array) $data['usage'];
						$cached = (int) ( $u['prompt_tokens_details']['cached_tokens'] ?? 0 );
						$usage  = array(
							'input'       => max( 0, (int) ( $u['prompt_tokens'] ?? 0 ) - $cached ),
							'cache_write' => 0,
							'cache_read'  => $cached,
							'output'      => (int) ( $u['completion_tokens'] ?? 0 ),
						);
					}
				}
			},
			$on_tick
		);
		if ( is_wp_error( $result ) ) {
			// §10b: a cut or failed stream still bills what it used; usage arrives last, so it may be 0 here.
			return self::fail( $result->get_error_code(), (string) ( $result->get_error_data()['errno'] ?? '' ), array_sum( $usage ) > 0 ? $usage : null, $model );
		}
		if ( 200 !== (int) $result['status'] ) {
			$data = json_decode( (string) $result['error_body'], true );
			return self::fail( self::status_reason( (int) $result['status'], $data ), is_array( $data ) ? self::error_code( $data ) : 'bad_json' );
		}
		if ( '' !== $error ) {
			return self::fail( 'stream_error', $error );
		}
		$failed = self::finished( $finish, $refused, trim( $text ) );
		if ( null !== $failed ) {
			return $failed;
		}
		return new Answer( trim( $text ), $model, $usage );
	}

	/**
	 * How the answer ended: a refusal or the content filter is a refusal; hitting the token cap with
	 * nothing written (all of it spent on reasoning) is a failure. A cut-off answer with text is kept.
	 *
	 * @param string $finish_reason stop, length, content_filter, tool_calls or ''.
	 * @param bool   $refused       Whether the model sent a refusal.
	 * @param string $text          The answer.
	 * @return \WP_Error|null Null when the answer can be used.
	 */
	private static function finished( string $finish_reason, bool $refused, string $text ): ?\WP_Error {
		if ( $refused || 'content_filter' === $finish_reason ) {
			return new \WP_Error( 'ai_refused', 'refusal', array( 'status' => 200 ) );
		}
		if ( 'length' === $finish_reason && '' === $text ) {
			return self::fail( 'length', 'no_text' );
		}
		return null;
	}

	/**
	 * The provider's error code or type ('' when none).
	 *
	 * @param array<string, mixed> $data Error response.
	 */
	private static function error_code( array $data ): string {
		$error = $data['error'] ?? null;
		if ( is_array( $error ) ) {
			return (string) ( $error['code'] ?? $error['type'] ?? '' );
		}
		return is_string( $error ) ? 'error' : '';
	}

	/**
	 * The reason of a non-200: status_<code>, or `context_too_small` when the server says the prompt
	 * is longer than the model's context (§21.8: small local models). OpenAI says
	 * `context_length_exceeded`; Ollama, LM Studio and other servers say it in words.
	 *
	 * @param int   $code HTTP status.
	 * @param mixed $data Decoded body.
	 */
	public static function status_reason( int $code, $data ): string {
		if ( in_array( $code, array( 400, 413, 422 ), true ) && is_array( $data ) ) {
			$error = $data['error'] ?? '';
			$text  = strtolower( is_array( $error ) ? (string) ( $error['code'] ?? '' ) . ' ' . (string) ( $error['message'] ?? '' ) : (string) $error );
			if ( str_contains( $text, 'context_length' ) || preg_match( '/context (length|window|size)|maximum context|too many tokens|exceeds? the (model|context)/', $text ) ) {
				return 'context_too_small';
			}
		}
		return 'status_' . $code;
	}

	/**
	 * A provider failure.
	 *
	 * @param string                  $reason Short reason.
	 * @param string                  $detail Provider error code.
	 * @param array<string, int>|null $usage  Tokens billed before the failure, or null.
	 * @param string                  $model  Model that billed them.
	 */
	private static function fail( string $reason, string $detail, ?array $usage = null, string $model = '' ): \WP_Error {
		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( sprintf( 'sigma: openai-style call failed (%s %s)', $reason, $detail ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Status only, never the key or the chat.
		}
		return new \WP_Error(
			'ai_unavailable',
			__( 'The AI is not available right now.', 'sigma' ),
			array_filter(
				array(
					'status'      => 503,
					'reason'      => $reason,
					'usage'       => $usage,
					'usage_model' => '' !== $model ? $model : null,
				),
				static fn( $v ): bool => null !== $v
			)
		);
	}
}
