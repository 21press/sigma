<?php
/**
 * Google Gemini over the Gemini API (§21, ported from Flareo AI 1.1.1): generateContent, and
 * streamGenerateContent as SSE.
 *
 * @package TwentyOnePress\Sigma
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\AI;

defined( 'ABSPATH' ) || exit;

/**
 * The key goes in the `x-goog-api-key` header, never in the URL (it would end up in server logs).
 * The system prompt is `systemInstruction`; turns use the roles `user` and `model`. A safety stop
 * or a blocked prompt is a refusal. Gemini caches repeated prompt prefixes by itself (implicit
 * caching), reported as `cachedContentTokenCount`.
 */
final class Google_Provider implements Streaming_Provider {

	public const BASE = 'https://generativelanguage.googleapis.com/v1beta/models/';

	/**
	 * The lowest thinking level each offered model allows (from Flareo's registry): answers grounded in
	 * the docs need little thinking, and thinking tokens bill as output. Other models get none sent.
	 */
	public const THINKING = array(
		'gemini-3.5-flash-lite' => 'MINIMAL',
		'gemini-3.8-flash'      => 'LOW',
		'gemini-4-carbon'       => 'LOW',
	);

	/** Values of finishReason that mean the model would not answer. */
	private const REFUSALS = array( 'SAFETY', 'RECITATION', 'BLOCKLIST', 'PROHIBITED_CONTENT', 'SPII', 'IMAGE_SAFETY' );

	/**
	 * Create the provider.
	 *
	 * @param string $api_key Key; never logged or returned.
	 */
	public function __construct( private readonly string $api_key ) {}

	/**
	 * Provider id.
	 */
	public function id(): string {
		return 'google';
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
		$contents = array();
		foreach ( Prompt::turns( $messages ) as $m ) {
			$contents[] = array(
				'role'  => 'assistant' === $m['role'] ? 'model' : 'user',
				'parts' => array( array( 'text' => (string) $m['content'] ) ),
			);
		}
		// No empty part: Gemini refuses a part with no data (the connection test has no dynamic part).
		$parts = array();
		foreach ( array( $prompt->cached, $prompt->dynamic ) as $part ) {
			if ( '' !== trim( $part ) ) {
				$parts[] = array( 'text' => $part );
			}
		}
		$body = array();
		if ( $parts ) {
			$body['systemInstruction'] = array( 'parts' => $parts );
		}
		$body += array(
			'contents'         => $contents,
			'generationConfig' => array(
				'maxOutputTokens' => min( Provider::MAX_OUTPUT_TOKENS, max( 1, (int) ( $options['max_tokens'] ?? 900 ) ) ), // §10b.
			),
		);
		$level = self::THINKING[ self::model( $options ) ] ?? '';
		if ( '' !== $level ) {
			$body['generationConfig']['thinkingConfig'] = array( 'thinkingLevel' => $level );
		}
		/**
		 * Filters the Gemini request body, for example to raise
		 * generationConfig.thinkingConfig.thinkingLevel ("LOW", "MEDIUM", "HIGH").
		 *
		 * @param array  $body  Body.
		 * @param string $model Model id.
		 */
		return (array) \TwentyOnePress\Sigma\Hooks::filter( 'google_request', $body, self::model( $options ) );
	}

	/**
	 * The model id from the options.
	 *
	 * @param array<string, mixed> $options Options.
	 */
	private static function model( array $options ): string {
		$model = (string) ( $options['model'] ?? '' );
		return preg_match( '/^[A-Za-z0-9._\-]{1,100}$/', $model ) ? $model : 'gemini-3.5-flash-lite';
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
		if ( '' === $this->api_key ) {
			return self::no_key();
		}
		$model    = self::model( $options );
		$response = wp_remote_post(
			self::BASE . $model . ':generateContent',
			array(
				'timeout'     => 45,
				'redirection' => 0, // Never replay the key to another host.
				'headers'     => $this->headers(),
				'body'        => (string) wp_json_encode( $this->body( $prompt, $messages, $options ) ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return self::fail( 'http_error', $response->get_error_code() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $data ) ) {
			return self::fail( self::status_reason( $code, $data ), is_array( $data ) ? (string) ( $data['error']['status'] ?? '' ) : 'bad_json' );
		}
		$text   = self::text( $data );
		$usage  = self::usage( (array) ( $data['usageMetadata'] ?? array() ) );
		$failed = self::finished( $data, $text, $usage, $model );
		if ( $failed ) {
			return $failed;
		}
		return new Answer( trim( $text ), (string) ( $data['modelVersion'] ?? $model ), $usage );
	}

	/**
	 * Whether this request can stream.
	 */
	public function can_stream(): bool {
		return null !== Stream_Transport::get();
	}

	/**
	 * Stream the answer (`streamGenerateContent?alt=sse`).
	 *
	 * @param Prompt                                     $prompt   System prompt.
	 * @param list<array{role: string, content: string}> $messages Turns.
	 * @param array<string, mixed>                       $options  model, max_tokens.
	 * @param callable(string): void                     $on_text  Text deltas.
	 * @param callable(): mixed                          $on_tick  About once a second; true cuts the stream.
	 * @return Answer|\WP_Error
	 */
	public function stream( Prompt $prompt, array $messages, array $options, callable $on_text, callable $on_tick ) {
		if ( '' === $this->api_key ) {
			return self::no_key();
		}
		$transport = Stream_Transport::get();
		if ( null === $transport ) {
			return $this->answer( $prompt, $messages, $options );
		}
		$model  = self::model( $options );
		$parser = new Sse_Parser();
		$text   = '';
		$last   = array();
		$usage  = self::usage( array() );
		$result = $transport(
			self::BASE . $model . ':streamGenerateContent?alt=sse',
			$this->headers( true ),
			(string) wp_json_encode( $this->body( $prompt, $messages, $options ) ),
			static function ( string $chunk ) use ( $parser, $on_text, &$text, &$last, &$usage ): void {
				foreach ( $parser->feed( $chunk ) as $event ) {
					$data = json_decode( $event['data'], true );
					if ( ! is_array( $data ) ) {
						continue;
					}
					$piece = self::text( $data );
					if ( '' !== $piece ) {
						$text .= $piece;
						$on_text( $piece );
					}
					if ( ! empty( $data['usageMetadata'] ) ) {
						$usage = self::usage( (array) $data['usageMetadata'] ); // Cumulative: the last one counts.
					}
					$last = $data;
				}
			},
			$on_tick
		);
		$billed = array_sum( $usage ) > 0 ? $usage : null;
		if ( is_wp_error( $result ) ) {
			return self::fail( $result->get_error_code(), (string) ( $result->get_error_data()['errno'] ?? '' ), $billed, $model );
		}
		if ( 200 !== (int) $result['status'] ) {
			$data = json_decode( (string) $result['error_body'], true );
			return self::fail( self::status_reason( (int) $result['status'], $data ), is_array( $data ) ? (string) ( $data['error']['status'] ?? '' ) : 'bad_json' );
		}
		$failed = self::finished( $last, $text, $usage, $model );
		if ( $failed ) {
			return $failed;
		}
		return new Answer( trim( $text ), (string) ( $last['modelVersion'] ?? $model ), $usage );
	}

	/**
	 * Headers: the key in x-goog-api-key.
	 *
	 * @param bool $stream For a stream.
	 * @return array<string, string>
	 */
	private function headers( bool $stream = false ): array {
		$headers = array(
			'content-type'   => 'application/json',
			'x-goog-api-key' => $this->api_key,
		);
		if ( $stream ) {
			$headers['accept'] = 'text/event-stream';
		}
		return $headers;
	}

	/**
	 * The answer text of a response (or a stream chunk): the first candidate's parts, without thoughts.
	 *
	 * @param array<string, mixed> $data Response.
	 */
	private static function text( array $data ): string {
		$text = '';
		foreach ( (array) ( $data['candidates'][0]['content']['parts'] ?? array() ) as $part ) {
			if ( is_array( $part ) && empty( $part['thought'] ) && isset( $part['text'] ) ) {
				$text .= (string) $part['text'];
			}
		}
		return $text;
	}

	/**
	 * Usage in Sigma's shape. Thinking tokens are billed as output.
	 *
	 * @param array<string, mixed> $meta usageMetadata.
	 * @return array{input: int, cache_write: int, cache_read: int, output: int}
	 */
	private static function usage( array $meta ): array {
		$cached = (int) ( $meta['cachedContentTokenCount'] ?? 0 );
		return array(
			'input'       => max( 0, (int) ( $meta['promptTokenCount'] ?? 0 ) - $cached ),
			'cache_write' => 0,
			'cache_read'  => $cached,
			'output'      => (int) ( $meta['candidatesTokenCount'] ?? 0 ) + (int) ( $meta['thoughtsTokenCount'] ?? 0 ),
		);
	}

	/**
	 * How the answer ended: a blocked prompt or a safety stop is a refusal; the token cap with no
	 * text at all (spent on thinking) is a billed failure. A cut-off answer with text is kept.
	 *
	 * @param array<string, mixed>                                              $data  Response (last chunk).
	 * @param string                                                            $text  The answer.
	 * @param array{input: int, cache_write: int, cache_read: int, output: int} $usage Usage.
	 * @param string                                                            $model Model.
	 */
	private static function finished( array $data, string $text, array $usage, string $model ): ?\WP_Error {
		$finish = (string) ( $data['candidates'][0]['finishReason'] ?? '' );
		if ( ! empty( $data['promptFeedback']['blockReason'] ) || in_array( $finish, self::REFUSALS, true ) ) {
			return new \WP_Error( 'ai_refused', 'refusal', array( 'status' => 200 ) );
		}
		if ( '' === trim( $text ) ) {
			return self::fail( 'MAX_TOKENS' === $finish ? 'length' : 'empty', $finish, array_sum( $usage ) > 0 ? $usage : null, $model );
		}
		return null;
	}

	/**
	 * The reason of a non-200: status_<code>, or `context_too_small` when the prompt is longer than
	 * the model takes (§21.8).
	 *
	 * @param int   $code HTTP status.
	 * @param mixed $data Decoded body.
	 */
	private static function status_reason( int $code, $data ): string {
		$error   = is_array( $data ) && is_array( $data['error'] ?? null ) ? $data['error'] : array();
		$message = strtolower( (string) ( $error['message'] ?? '' ) );
		$reasons = array();
		foreach ( (array) ( $error['details'] ?? array() ) as $detail ) {
			$reasons[] = is_array( $detail ) ? (string) ( $detail['reason'] ?? '' ) : '';
		}
		// Gemini answers a bad key with 400 INVALID_ARGUMENT (API_KEY_INVALID), and a key without access
		// with 403 PERMISSION_DENIED: both are "the provider refused the key".
		if ( in_array( 'API_KEY_INVALID', $reasons, true ) || str_contains( $message, 'api key not valid' ) || ( 403 === $code && 'PERMISSION_DENIED' === ( $error['status'] ?? '' ) ) ) {
			return 'status_401';
		}
		if ( 400 === $code && preg_match( '/exceeds the maximum number of tokens|input token count .* exceeds/', $message ) ) {
			return 'context_too_small';
		}
		return 'status_' . $code;
	}

	/**
	 * The `no_key` error.
	 */
	private static function no_key(): \WP_Error {
		return new \WP_Error(
			'ai_unavailable',
			__( 'No Google API key is set.', 'sigma' ),
			array(
				'status' => 503,
				'reason' => 'no_key',
			)
		);
	}

	/**
	 * A provider failure: logged without the key or the prompt.
	 *
	 * @param string                  $reason Short reason.
	 * @param string                  $detail Provider error status.
	 * @param array<string, int>|null $usage  Tokens billed before the failure, or null.
	 * @param string                  $model  Model that billed them.
	 */
	private static function fail( string $reason, string $detail, ?array $usage = null, string $model = '' ): \WP_Error {
		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( sprintf( 'sigma: google call failed (%s %s)', $reason, $detail ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Status only, never the key or the chat.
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
