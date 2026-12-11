<?php
/**
 * @package TwentyOnePress\Sigma\Tests
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Tests\Unit;

use Brain\Monkey\Functions;
use TwentyOnePress\Sigma\AI\Answer;
use TwentyOnePress\Sigma\AI\Google_Provider;
use TwentyOnePress\Sigma\AI\OpenAI_Provider;
use TwentyOnePress\Sigma\AI\Prompt;
use TwentyOnePress\Sigma\Tests\Support\Source;
use TwentyOnePress\Sigma\Tests\Support\Unit_Test_Case;

/**
 * §21.6 driver tests (ported from Flareo AI 1.1.1): the Google driver and the OpenAI-compatible
 * providers against the response fixtures in tests/php/fixtures/providers (see the README there: shaped
 * from the API references), with mocked HTTP and no network. Plus the errors: 401, 429, a timeout, a
 * wrong base URL and a context that is too small.
 *
 * @covers \TwentyOnePress\Sigma\AI\Google_Provider
 * @covers \TwentyOnePress\Sigma\AI\OpenAI_Provider::compatible
 */
final class Provider_Fixtures_Test extends Unit_Test_Case {

	/**
	 * The last request: url, headers, body (decoded).
	 *
	 * @var array<string, mixed>
	 */
	private array $sent = array();

	protected function set_up(): void {
		parent::set_up();
		Source::load(
			'includes/ai/interface-provider.php',
			'includes/ai/interface-streaming-provider.php',
			'includes/ai/class-prompt.php',
			'includes/ai/class-answer.php',
			'includes/ai/class-sse-parser.php',
			'includes/ai/class-stream-transport.php',
			'includes/ai/class-openai-provider.php',
			'includes/ai/class-google-provider.php',
			'includes/ai/class-providers.php'
		);
		Functions\when( 'untrailingslashit' )->alias( static fn( string $s ): string => rtrim( $s, '/\\' ) );
		Functions\when( 'wp_parse_url' )->alias( static fn( string $url, int $part = -1 ) => parse_url( $url, $part ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
	}

	/**
	 * A fixture file.
	 *
	 * @param string $name File name.
	 */
	private static function fixture( string $name ): string {
		return (string) file_get_contents( dirname( __DIR__, 3 ) . '/fixtures/providers/' . $name ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test fixture.
	}

	/**
	 * Answer wp_remote_post with a fixture.
	 *
	 * @param int    $status HTTP status.
	 * @param string $body   Body.
	 */
	private function post_answers( int $status, string $body ): void {
		$sent = &$this->sent;
		Functions\when( 'wp_remote_post' )->alias(
			static function ( string $url, array $args ) use ( $status, $body, &$sent ) {
				$sent = array(
					'url'     => $url,
					'headers' => $args['headers'],
					'body'    => json_decode( $args['body'], true ),
				);
				return array(
					'response' => array( 'code' => $status ),
					'body'     => $body,
				);
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $r ) => $r['response']['code'] );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $r ) => $r['body'] );
	}

	/**
	 * A stream transport answering with a fixture in small pieces.
	 *
	 * @param string $raw SSE body.
	 */
	private function stream_answers( string $raw ): void {
		$sent = &$this->sent;
		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, $value ) use ( $raw, &$sent ) {
				if ( 'sigma_stream_transport' !== $hook ) {
					return $value;
				}
				return static function ( $url, $headers, $body, $on_chunk ) use ( $raw, &$sent ) {
					$sent = array(
						'url'     => $url,
						'headers' => $headers,
						'body'    => json_decode( $body, true ),
					);
					foreach ( str_split( $raw, 11 ) as $piece ) {
						$on_chunk( $piece );
					}
					return array(
						'status'     => 200,
						'error_body' => '',
					);
				};
			}
		);
	}

	/**
	 * The turns of a test question.
	 *
	 * @return array<int, array{role: string, content: string}>
	 */
	private static function turns(): array {
		return array(
			array(
				'role'    => 'user',
				'content' => 'Snippets?',
			),
			array(
				'role'    => 'assistant',
				'content' => 'Which plan?',
			),
			array(
				'role'    => 'user',
				'content' => 'Pro.',
			),
		);
	}

	public function test_google_generate_content_text_usage_and_request(): void {
		$this->post_answers( 200, self::fixture( 'google-generate.json' ) );
		$answer = ( new Google_Provider( 'g-key-1234' ) )->answer( new Prompt( 'RULES', 'PAGE' ), self::turns(), array( 'model' => 'gemini-3.5-flash-lite' ) );
		$this->assertInstanceOf( Answer::class, $answer );
		$this->assertSame( 'Switch on Snippets under Features [1].', $answer->text, 'thought parts are dropped' );
		$this->assertSame(
			array(
				'input'       => 200,
				'cache_write' => 0,
				'cache_read'  => 4000,
				'output'      => 65,
			),
			$answer->usage,
			'thinking tokens bill as output'
		);
		$this->assertSame( Google_Provider::BASE . 'gemini-3.5-flash-lite:generateContent', $this->sent['url'] );
		$this->assertSame( 'g-key-1234', $this->sent['headers']['x-goog-api-key'] );
		$this->assertStringNotContainsString( 'g-key-1234', $this->sent['url'], 'the key is never in the URL' );
		$this->assertSame( array( 'RULES', 'PAGE' ), array_column( $this->sent['body']['systemInstruction']['parts'], 'text' ) );
		$this->assertSame( array( 'user', 'model', 'user' ), array_column( $this->sent['body']['contents'], 'role' ) );
		$this->assertSame( 900, $this->sent['body']['generationConfig']['maxOutputTokens'] );
		$this->assertSame( array( 'thinkingLevel' => 'MINIMAL' ), $this->sent['body']['generationConfig']['thinkingConfig'], 'the lowest level the model allows' );
	}

	public function test_google_thinking_level_is_set_per_model(): void {
		foreach ( array(
			'gemini-3.8-flash'      => 'LOW',
			'gemini-4-carbon'       => 'LOW',
			'gemini-3.5-flash-lite' => 'MINIMAL',
		) as $model => $level ) {
			$this->post_answers( 200, self::fixture( 'google-generate.json' ) );
			( new Google_Provider( 'k' ) )->answer( new Prompt( 'R', 'P' ), self::turns(), array( 'model' => $model ) );
			$this->assertSame( $level, $this->sent['body']['generationConfig']['thinkingConfig']['thinkingLevel'], $model );
		}
		$this->post_answers( 200, self::fixture( 'google-generate.json' ) );
		( new Google_Provider( 'k' ) )->answer( new Prompt( 'R', 'P' ), self::turns(), array( 'model' => 'gemini-live-only-model' ) );
		$this->assertArrayNotHasKey( 'thinkingConfig', $this->sent['body']['generationConfig'], 'a model Sigma does not list keeps Google\'s default' );
	}

	public function test_google_output_cap_never_passes_1200(): void {
		$this->post_answers( 200, self::fixture( 'google-generate.json' ) );
		( new Google_Provider( 'k' ) )->answer( new Prompt( 'R', 'P' ), self::turns(), array( 'max_tokens' => 5000 ) );
		$this->assertSame( 1200, $this->sent['body']['generationConfig']['maxOutputTokens'] );
	}

	public function test_google_stream_deltas_and_cumulative_usage(): void {
		$this->stream_answers( self::fixture( 'google-stream.sse' ) );
		$deltas = array();
		$answer = ( new Google_Provider( 'g-key' ) )->stream(
			new Prompt( 'R', 'P' ),
			self::turns(),
			array( 'model' => 'gemini-3.8-flash' ),
			static function ( string $t ) use ( &$deltas ): void {
				$deltas[] = $t;
			},
			static fn(): bool => false
		);
		$this->assertSame( array( 'Switch on ', 'Snippets under Features [1].' ), $deltas );
		$this->assertSame( 'Switch on Snippets under Features [1].', $answer->text );
		$this->assertSame( 24, $answer->usage['output'], 'the last usageMetadata counts' );
		$this->assertSame( Google_Provider::BASE . 'gemini-3.8-flash:streamGenerateContent?alt=sse', $this->sent['url'] );
	}

	public function test_google_safety_and_blocked_prompts_are_refusals(): void {
		foreach ( array( 'google-safety.json', 'google-blocked.json' ) as $file ) {
			$this->post_answers( 200, self::fixture( $file ) );
			$this->assertSame( 'ai_refused', ( new Google_Provider( 'k' ) )->answer( new Prompt( 'R', 'P' ), self::turns(), array() )->get_error_code(), $file );
		}
	}

	public function test_google_error_status_is_unavailable_with_the_status(): void {
		$this->post_answers( 400, self::fixture( 'google-error-400.json' ) );
		$error = ( new Google_Provider( 'bad' ) )->answer( new Prompt( 'R', 'P' ), self::turns(), array() );
		$this->assertSame( 'status_401', $error->get_error_data()['reason'], 'Gemini\'s 400 API_KEY_INVALID is a refused key' );
		$this->assertSame( 'no_key', ( new Google_Provider( '' ) )->answer( new Prompt( 'R', 'P' ), self::turns(), array() )->get_error_data()['reason'] );
	}

	public function test_a_mistral_profile_streams_without_stream_options_and_reads_usage_from_the_last_chunk(): void {
		$this->stream_answers( self::fixture( 'compatible-mistral-stream.sse' ) );
		$provider = OpenAI_Provider::compatible( 'mistral', self::profile( 'mistral', 'https://api.mistral.ai/v1/' ), 'm-key' );
		$answer   = $provider->stream( new Prompt( 'R', 'P' ), self::turns(), array( 'model' => 'mistral-small-latest' ), static function (): void {}, static fn(): bool => false );
		$this->assertSame( 'mistral', $provider->id(), 'the provider\'s own id (the model and the price follow it)' );
		$this->assertSame( 'Switch on Snippets under Features.', $answer->text );
		$this->assertSame( 12, $answer->usage['output'] );
		$this->assertSame( 'https://api.mistral.ai/v1/chat/completions', $this->sent['url'] );
		$this->assertSame( 'Bearer m-key', $this->sent['headers']['authorization'] );
		$this->assertArrayNotHasKey( 'stream_options', $this->sent['body'], 'Mistral is not asked for stream_options' );
		$this->assertSame( 'system', $this->sent['body']['messages'][0]['role'] );
		$this->assertSame( 900, $this->sent['body']['max_tokens'] );
		$this->assertArrayNotHasKey( 'max_completion_tokens', $this->sent['body'] );
		$this->assertArrayNotHasKey( 'reasoning_effort', $this->sent['body'] );
	}

	public function test_an_openrouter_profile_asks_for_usage_and_skips_comments(): void {
		$this->stream_answers( self::fixture( 'compatible-openrouter-stream.sse' ) );
		$answer = OpenAI_Provider::compatible( 'openrouter', self::profile( 'openrouter', 'https://openrouter.ai/api/v1' ), 'or-key' )->stream( new Prompt( 'R', 'P' ), self::turns(), array( 'model' => 'mistralai/mistral-small' ), static function (): void {}, static fn(): bool => false );
		$this->assertSame( 'Switch on Snippets.', $answer->text );
		$this->assertSame( 2048, $answer->usage['cache_read'] );
		$this->assertSame( array( 'include_usage' => true ), $this->sent['body']['stream_options'] );
	}

	public function test_an_ollama_profile_needs_no_key_and_sends_no_auth_header(): void {
		$this->post_answers( 200, self::fixture( 'compatible-ollama-chat.json' ) );
		$answer = OpenAI_Provider::compatible( 'ollama', self::profile( 'ollama', 'http://localhost:11434/v1' ), '' )->answer( new Prompt( 'R', 'P' ), self::turns(), array( 'model' => 'llama3.3' ) );
		$this->assertSame( 'Switch on Snippets under Features.', $answer->text );
		$this->assertSame( 'http://localhost:11434/v1/chat/completions', $this->sent['url'] );
		$this->assertArrayNotHasKey( 'authorization', $this->sent['headers'] );
	}

	public function test_an_azure_profile_uses_the_deployment_url_and_an_api_key_header(): void {
		$this->post_answers( 200, self::fixture( 'compatible-ollama-chat.json' ) );
		OpenAI_Provider::compatible(
			'azure',
			array(
				'deployment'  => 'chat-prod',
				'api_version' => '2024-10-21',
			) + self::profile( 'azure', 'https://acme.openai.azure.com' ),
			'az-key'
		)->answer( new Prompt( 'R', 'P' ), self::turns(), array( 'model' => 'gpt-x' ) );
		$this->assertSame( 'https://acme.openai.azure.com/openai/deployments/chat-prod/chat/completions?api-version=2024-10-21', $this->sent['url'] );
		$this->assertSame( 'az-key', $this->sent['headers']['api-key'] );
		$this->assertArrayNotHasKey( 'authorization', $this->sent['headers'] );
	}

	public function test_a_hosted_profile_without_a_key_is_no_key(): void {
		$called = false;
		Functions\when( 'wp_remote_post' )->alias(
			static function () use ( &$called ) {
				$called = true;
			}
		);
		$error = OpenAI_Provider::compatible( 'xai', self::profile( 'xai', 'https://api.x.ai/v1' ), '' )->answer( new Prompt( 'R', 'P' ), self::turns(), array() );
		$this->assertSame( 'no_key', $error->get_error_data()['reason'] );
		$this->assertFalse( $called, 'nothing is sent' );
	}

	/**
	 * A profile as Providers::profile() gives it for a preset.
	 *
	 * @param string $preset   Preset (or custom).
	 * @param string $base_url Base URL.
	 * @return array<string, mixed>
	 */
	private static function profile( string $preset, string $base_url ): array {
		$info = \TwentyOnePress\Sigma\AI\Providers::PRESETS[ $preset ] ?? \TwentyOnePress\Sigma\AI\Providers::CUSTOM;
		return array(
			'preset'       => $preset,
			'base_url'     => $base_url,
			'api_version'  => '',
			'deployment'   => '',
			'needs_key'    => $info['needs_key'],
			'stream_usage' => $info['stream_usage'],
		);
	}

	/**
	 * A stream transport that fails the way curl does (WP_Error) or answers a status with an error body.
	 *
	 * @param \WP_Error|array{status: int, error_body: string} $result What the transport returns.
	 */
	private function stream_returns( $result ): void {
		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, $value ) use ( $result ) {
				return 'sigma_stream_transport' === $hook ? static fn() => $result : $value;
			}
		);
	}

	public function test_errors_have_a_reason_the_admin_can_act_on(): void {
		$compat = static fn(): OpenAI_Provider => OpenAI_Provider::compatible( 'custom-1', self::profile( 'custom', 'https://llm.example.com/v1' ), 'c-key' );
		foreach ( array(
			array( 401, 'compatible-error-401.json', 'status_401' ),
			array( 429, 'compatible-error-429.json', 'status_429' ),
			array( 404, '<html>Not Found</html>', 'status_404' ), // A wrong base URL: the server has no such path.
			array( 400, 'compatible-ollama-context.json', 'context_too_small' ),
			array( 400, 'compatible-openai-context.json', 'context_too_small' ),
		) as [ $status, $file, $reason ] ) {
			$body = str_ends_with( $file, '.json' ) ? self::fixture( $file ) : $file;
			$this->post_answers( $status, $body );
			$error = $compat()->answer( new Prompt( 'R', 'P' ), self::turns(), array( 'model' => 'llama-4' ) );
			$this->assertInstanceOf( \WP_Error::class, $error, $file );
			$this->assertSame( 'ai_unavailable', $error->get_error_code() );
			$this->assertSame( $reason, $error->get_error_data()['reason'], $file );

			$this->stream_returns(
				array(
					'status'     => $status,
					'error_body' => $body,
				)
			);
			$streamed = $compat()->stream( new Prompt( 'R', 'P' ), self::turns(), array( 'model' => 'llama-4' ), static function (): void {}, static fn(): bool => false );
			$this->assertSame( $reason, $streamed->get_error_data()['reason'], "{$file}, streamed" );
		}
		foreach ( array(
			array( 429, 'google-error-429.json', 'status_429' ),
			array( 400, 'google-error-context.json', 'context_too_small' ),
			array( 400, 'google-error-400.json', 'status_401' ),
			array( 403, 'google-error-403.json', 'status_401' ),
			array( 400, 'google-error-400-argument.json', 'status_400' ),
		) as [ $status, $file, $reason ] ) {
			$this->post_answers( $status, self::fixture( $file ) );
			$this->assertSame( $reason, ( new Google_Provider( 'g' ) )->answer( new Prompt( 'R', 'P' ), self::turns(), array() )->get_error_data()['reason'], $file );
			$this->stream_returns(
				array(
					'status'     => $status,
					'error_body' => self::fixture( $file ),
				)
			);
			$streamed = ( new Google_Provider( 'g' ) )->stream( new Prompt( 'R', 'P' ), self::turns(), array(), static function (): void {}, static fn(): bool => false );
			$this->assertSame( $reason, $streamed->get_error_data()['reason'], "{$file}, streamed" );
		}
	}

	public function test_a_timeout_or_an_unreachable_base_url_is_unavailable_and_never_retried_elsewhere(): void {
		Functions\when( 'wp_remote_post' )->justReturn( new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' ) );
		$error = OpenAI_Provider::compatible( 'lmstudio', self::profile( 'lmstudio', 'http://localhost:1234/v1' ), '' )->answer( new Prompt( 'R', 'P' ), self::turns(), array( 'model' => 'qwen' ) );
		$this->assertSame( 'http_error', $error->get_error_data()['reason'] );

		$this->stream_returns( new \WP_Error( 'stream_http_error', 'Failed to connect', array( 'errno' => 7 ) ) );
		$streamed = OpenAI_Provider::compatible( 'lmstudio', self::profile( 'lmstudio', 'http://localhost:1234/v1' ), '' )->stream( new Prompt( 'R', 'P' ), self::turns(), array( 'model' => 'qwen' ), static function (): void {}, static fn(): bool => false );
		$this->assertSame( 'stream_http_error', $streamed->get_error_data()['reason'], 'streamed: the transport\'s reason (explain() reads every stream_ reason as unreachable)' );

		$this->stream_returns( new \WP_Error( 'stream_timeout', 'Operation timed out', array( 'errno' => 28 ) ) );
		foreach ( array(
			OpenAI_Provider::compatible( 'openrouter', self::profile( 'openrouter', 'https://openrouter.ai/api/v1' ), 'k' ),
			new Google_Provider( 'g' ),
		) as $provider ) {
			$error = $provider->stream( new Prompt( 'R', 'P' ), self::turns(), array( 'model' => 'm' ), static function (): void {}, static fn(): bool => false );
			$this->assertSame( 'stream_timeout', $error->get_error_data()['reason'], $provider->id() );
		}
	}

	public function test_no_request_follows_a_redirect_with_the_key(): void {
		$args = array();
		Functions\when( 'wp_remote_post' )->alias(
			static function ( string $url, array $a ) use ( &$args ) {
				$args[] = $a;
				return array(
					'response' => array( 'code' => 301 ),
					'body'     => '',
				);
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $r ) => $r['response']['code'] );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $r ) => $r['body'] );
		$moved = OpenAI_Provider::compatible( 'custom-2', self::profile( 'custom', 'https://llm.example.com/v1' ), 'c-key' )->answer( new Prompt( 'R', 'P' ), self::turns(), array( 'model' => 'm' ) );
		( new Google_Provider( 'g' ) )->answer( new Prompt( 'R', 'P' ), self::turns(), array() );
		( new OpenAI_Provider( 'sk' ) )->answer( new Prompt( 'R', 'P' ), self::turns(), array() );
		$this->assertSame( array( 0, 0, 0 ), array_column( $args, 'redirection' ) );
		$this->assertSame( 'status_301', $moved->get_error_data()['reason'] );
	}

	public function test_openai_itself_keeps_its_own_request_shape(): void {
		$this->post_answers( 200, self::fixture( 'compatible-ollama-chat.json' ) );
		$provider = new OpenAI_Provider( 'sk-openai' );
		$provider->answer( new Prompt( 'R', 'P' ), self::turns(), array( 'model' => 'gpt-6.2-sol' ) );
		$this->assertSame( 'openai', $provider->id() );
		$this->assertSame( OpenAI_Provider::ENDPOINT, $this->sent['url'] );
		$this->assertSame( 'developer', $this->sent['body']['messages'][0]['role'] );
		$this->assertSame( 900, $this->sent['body']['max_completion_tokens'] );
		$this->assertSame( 'low', $this->sent['body']['reasoning_effort'] );
	}

	public function test_only_http_and_https_base_urls_are_ever_called(): void {
		$calls = 0;
		Functions\when( 'wp_remote_post' )->alias(
			static function () use ( &$calls ) {
				++$calls;
				return new \WP_Error( 'x', 'x' );
			}
		);
		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, $value ) use ( &$calls ) {
				return 'sigma_stream_transport' === $hook ? static function () use ( &$calls ) {
					++$calls;
					return new \WP_Error( 'stream_http_error', 'x' );
				} : $value;
			}
		);
		foreach ( array( 'file:///etc/passwd', 'gopher://127.0.0.1:6379/_x', 'ftp://llm.example.com/v1', 'llm.example.com/v1', '' ) as $url ) {
			$provider = OpenAI_Provider::compatible( 'custom-1', self::profile( 'custom', $url ), 'c-key' );
			$this->assertSame( 'bad_base_url', $provider->answer( new Prompt( 'R', 'P' ), self::turns(), array( 'model' => 'm' ) )->get_error_data()['reason'], $url );
			$this->assertSame( 'bad_base_url', $provider->stream( new Prompt( 'R', 'P' ), self::turns(), array( 'model' => 'm' ), static function (): void {}, static fn(): bool => false )->get_error_data()['reason'], "{$url}, streamed" );
		}
		$this->assertSame( 0, $calls, 'no request was made' );
	}

	public function test_a_base_url_with_the_path_on_is_not_doubled(): void {
		$this->post_answers( 200, self::fixture( 'compatible-ollama-chat.json' ) );
		OpenAI_Provider::compatible( 'custom-1', self::profile( 'custom', 'https://llm.example.com/v1/chat/completions/' ), 'c-key' )->answer( new Prompt( 'R', 'P' ), self::turns(), array( 'model' => 'm' ) );
		$this->assertSame( 'https://llm.example.com/v1/chat/completions', $this->sent['url'] );
	}
}
