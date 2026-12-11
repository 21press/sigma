<?php
/**
 * @package TwentyOnePress\Sigma\Tests
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Tests\Unit;

use Brain\Monkey\Functions;
use TwentyOnePress\Sigma\AI\Anthropic_Provider;
use TwentyOnePress\Sigma\AI\Google_Provider;
use TwentyOnePress\Sigma\AI\OpenAI_Provider;
use TwentyOnePress\Sigma\AI\Prompt;
use TwentyOnePress\Sigma\AI\Provider;
use TwentyOnePress\Sigma\AI\Providers;
use TwentyOnePress\Sigma\Tests\Support\Request_Shape;
use TwentyOnePress\Sigma\Tests\Support\Source;
use TwentyOnePress\Sigma\Tests\Support\Unit_Test_Case;

/**
 * Every preset's request against the documented request shape (tests/php/support/class-request-shape.php): the
 * connection test (a system prompt with no dynamic part) and a chat answer with history, answered and streamed,
 * on every offered model. The 0.3.0 blocker: the connection test sent Anthropic an empty system text block (400).
 *
 * @covers \TwentyOnePress\Sigma\AI\Anthropic_Provider::body
 * @covers \TwentyOnePress\Sigma\AI\OpenAI_Provider::body
 * @covers \TwentyOnePress\Sigma\AI\Google_Provider::body
 * @covers \TwentyOnePress\Sigma\AI\Prompt
 */
final class Request_Shape_Test extends Unit_Test_Case {

	/** The requests made: url, headers, body, stream, count. */
	private array $sent = array();

	/** Models per native preset (Settings::models()). */
	private const MODELS = array(
		'anthropic' => array( 'claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-opus-5-5', 'claude-fable-5-2' ),
		'openai'    => array( 'gpt-6-luna', 'gpt-6.1-terra', 'gpt-6.2-sol', 'gpt-6.2-astra' ),
		'google'    => array( 'gemini-3.5-flash-lite', 'gemini-3.8-flash', 'gemini-4-carbon' ),
	);

	protected function set_up(): void {
		parent::set_up();
		Source::load(
			'includes/ai/interface-provider.php',
			'includes/ai/interface-streaming-provider.php',
			'includes/ai/class-prompt.php',
			'includes/ai/class-answer.php',
			'includes/ai/class-sse-parser.php',
			'includes/ai/class-stream-transport.php',
			'includes/ai/class-anthropic-provider.php',
			'includes/ai/class-openai-provider.php',
			'includes/ai/class-google-provider.php',
			'includes/ai/class-providers.php'
		);
		Functions\when( 'wp_parse_url' )->alias( static fn( string $url, int $part = -1 ) => parse_url( $url, $part ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		$sent = &$this->sent;
		Functions\when( 'wp_remote_post' )->alias(
			static function ( string $url, array $args ) use ( &$sent ) {
				$sent[] = array(
					'url'     => $url,
					'headers' => $args['headers'],
					'body'    => json_decode( $args['body'], true ),
					'stream'  => false,
					'count'   => str_ends_with( $url, '/count_tokens' ),
				);
				return new \WP_Error( 'http_request_failed', 'not sent' );
			}
		);
		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, $value ) use ( &$sent ) {
				if ( 'sigma_stream_transport' !== $hook ) {
					return $value;
				}
				return static function ( $url, $headers, $body ) use ( &$sent ) {
					$sent[] = array(
						'url'     => $url,
						'headers' => $headers,
						'body'    => json_decode( $body, true ),
						'stream'  => true,
						'count'   => false,
					);
					return array(
						'status'     => 500,
						'error_body' => '',
					);
				};
			}
		);
	}

	/** The connection test's prompt and turn (Providers_Service::test()). */
	private static function connection_test(): array {
		return array(
			new Prompt( 'This is a connection test. Reply with the single word OK.', '' ),
			array(
				array(
					'role'    => 'user',
					'content' => 'Connection test: reply OK.',
				),
			),
		);
	}

	/** A chat with history: a greeting first, an empty turn, two user turns in a row. */
	private static function chat(): array {
		$turn = static fn( string $role, string $content ): array => array(
			'role'    => $role,
			'content' => $content,
		);
		return array(
			new Prompt( 'RULES AND CORPUS', 'PAGE AND DATE' ),
			array(
				$turn( 'assistant', 'Hi! Ask me anything.' ),
				$turn( 'user', 'How do I add a page?' ),
				$turn( 'assistant', 'Go to Pages, then Add New.' ),
				$turn( 'user', '   ' ),
				$turn( 'assistant', '' ),
				$turn( 'user', 'And a post?' ),
				$turn( 'user', 'Thanks.' ),
			),
		);
	}

	/**
	 * Each preset's client, as Providers::client() builds it.
	 *
	 * @return array<string, Provider>
	 */
	private static function clients(): array {
		$clients = array(
			'anthropic' => new Anthropic_Provider( 'sk-ant-test' ),
			'openai'    => new OpenAI_Provider( 'sk-test' ),
			'google'    => new Google_Provider( 'g-test' ),
		);
		foreach ( Providers::PRESETS + array( 'custom' => Providers::CUSTOM ) as $id => $preset ) {
			$local          = ! $preset['needs_key'];
			$clients[ $id ] = OpenAI_Provider::compatible(
				$id,
				array(
					'preset'       => $id,
					'base_url'     => '' !== $preset['base_url'] ? $preset['base_url'] : ( 'azure' === $id ? 'https://example.openai.azure.com' : 'http://127.0.0.1:8080/v1' ),
					'api_version'  => '2024-10-21',
					'deployment'   => 'gpt-4o-mini',
					'needs_key'    => $preset['needs_key'],
					'stream_usage' => $preset['stream_usage'],
					'reasoning'    => array( 'some-model' => 'none' ), // Only OpenRouter may send it.
				),
				$local ? '' : 'sk-test'
			);
		}
		return $clients;
	}

	/**
	 * Run the connection test and the chat, answered and streamed, on each model; every request checked.
	 *
	 * @param string   $preset Preset.
	 * @param Provider $client Client.
	 * @return list<string> Errors, with the request they came from.
	 */
	private function run_all( string $preset, Provider $client ): array {
		$errors = array();
		foreach ( self::MODELS[ $preset ] ?? array( 'some-model' ) as $model ) {
			foreach ( array( 'connection test' => self::connection_test(), 'chat' => self::chat() ) as $label => list( $prompt, $turns ) ) {
				$this->sent = array();
				$options    = array(
					'model'      => $model,
					'max_tokens' => 'connection test' === $label ? 16 : 900,
				);
				$client->answer( $prompt, $turns, $options );
				$client->stream( $prompt, $turns, $options, static function (): void {}, static function (): void {} );
				if ( $client instanceof Anthropic_Provider ) {
					$client->count_tokens( $prompt, $model );
				}
				$this->assertCount( $client instanceof Anthropic_Provider ? 3 : 2, $this->sent, "{$preset} {$model} {$label}: a request each" );
				foreach ( $this->sent as $request ) {
					foreach ( Request_Shape::errors( $preset, $request ) as $error ) {
						$errors[] = "{$preset} {$model} {$label}" . ( $request['stream'] ? ' (stream)' : '' ) . ( $request['count'] ? ' (count_tokens)' : '' ) . ": {$error}";
					}
				}
			}
		}
		return $errors;
	}

	public function test_every_preset_sends_a_request_its_provider_accepts(): void {
		$clients = self::clients();
		$this->assertSame( Request_Shape::PRESETS, array_keys( $clients ), 'all eleven presets' );
		$errors = array();
		foreach ( $clients as $preset => $client ) {
			$errors = array_merge( $errors, $this->run_all( $preset, $client ) );
		}
		$this->assertSame( array(), $errors );
	}

	public function test_the_connection_test_sends_no_empty_system_part(): void {
		list( $prompt, $turns ) = self::connection_test();
		$anthropic              = ( new Anthropic_Provider( 'k' ) )->body( $prompt, $turns, array( 'model' => 'claude-haiku-5-5' ) );
		$this->assertCount( 1, $anthropic['system'], 'one block: the dynamic part is empty' );
		$this->assertArrayHasKey( 'cache_control', $anthropic['system'][0] );
		$google = ( new Google_Provider( 'k' ) )->body( $prompt, $turns, array() );
		$this->assertCount( 1, $google['systemInstruction']['parts'] );
		$openai = ( new OpenAI_Provider( 'k' ) )->body( $prompt, $turns, array() );
		$this->assertSame( array( 'developer', 'user' ), array_column( $openai['messages'], 'role' ) );
		$this->assertSame( $prompt->cached, $openai['messages'][0]['content'] );
	}

	public function test_an_empty_system_prompt_sends_no_system_at_all(): void {
		$prompt = new Prompt( '', ' ' );
		$turns  = array(
			array(
				'role'    => 'user',
				'content' => 'Hi',
			),
		);
		$this->assertArrayNotHasKey( 'system', ( new Anthropic_Provider( 'k' ) )->body( $prompt, $turns, array() ) );
		$this->assertArrayNotHasKey( 'systemInstruction', ( new Google_Provider( 'k' ) )->body( $prompt, $turns, array() ) );
		$this->assertSame( array( 'user' ), array_column( ( new OpenAI_Provider( 'k' ) )->body( $prompt, $turns, array() )['messages'], 'role' ) );
	}

	public function test_a_compatible_server_gets_one_system_message_with_the_cached_part_first(): void {
		list( $prompt, $turns ) = self::chat();
		$body                   = self::clients()['perplexity']->body( $prompt, $turns, array( 'model' => 'sonar' ) );
		$this->assertSame( array( 'system', 'user', 'assistant', 'user' ), array_column( $body['messages'], 'role' ), 'alternating after one system message' );
		$this->assertSame( "RULES AND CORPUS\n\nPAGE AND DATE", $body['messages'][0]['content'] );
		$this->assertSame( "And a post?\n\nThanks.", $body['messages'][3]['content'], 'neighbours merged, the empty turns gone' );
	}

	public function test_the_checker_catches_what_the_providers_refuse(): void {
		$turn = array(
			'role'    => 'user',
			'content' => 'Hi',
		);
		// The 0.3.0 blocker: the second Anthropic system block was empty.
		$this->assertContains(
			'empty text at body.system.1.text',
			Request_Shape::errors(
				'anthropic',
				array(
					'url'     => Anthropic_Provider::ENDPOINT,
					'headers' => array(
						'x-api-key'         => 'k',
						'anthropic-version' => '2023-06-01',
					),
					'body'    => array(
						'model'      => 'claude-haiku-5-5',
						'max_tokens' => 16,
						'system'     => array(
							array(
								'type' => 'text',
								'text' => 'Rules',
							),
							array(
								'type' => 'text',
								'text' => '',
							),
						),
						'messages'   => array( $turn ),
						'thinking'   => array( 'type' => 'disabled' ),
					),
				)
			)
		);
		$compat = static fn( string $preset, array $messages ): array => Request_Shape::errors(
			$preset,
			array(
				'url'     => 'https://api.example.com/v1/chat/completions',
				'headers' => array( 'authorization' => 'Bearer k' ),
				'body'    => array(
					'model'      => 'm',
					'max_tokens' => 16,
					'messages'   => $messages,
				),
			)
		);
		$system = array(
			'role'    => 'system',
			'content' => 'Rules',
		);
		$this->assertContains( '2 system messages (at most one)', $compat( 'mistral', array( $system, $system, $turn ) ) );
		$this->assertContains( 'two user turns in a row at turn 1', $compat( 'perplexity', array( $system, $turn, $turn ) ) );
		$this->assertSame( array(), $compat( 'openrouter', array( $system, $turn, $turn ) ), 'only Perplexity needs strict alternation' );
		$this->assertContains( 'role developer not allowed', $compat( 'ollama', array( array( 'role' => 'developer' ) + $system, $turn ) ) );
		$this->assertContains( 'thinking disabled sent to Sonnet 5.5 (refused)', Request_Shape::errors( 'anthropic', array( 'body' => array( 'model' => 'claude-sonnet-5-5', 'thinking' => array( 'type' => 'disabled' ) ) ) ) );
		$this->assertContains( 'reasoning_effort none refused by gpt-6.2-sol', Request_Shape::errors( 'openai', array( 'body' => array( 'model' => 'gpt-6.2-sol', 'reasoning_effort' => 'none' ) ) ) );
	}

	public function test_openrouter_alone_gets_the_lowest_reasoning_effort_with_the_reasoning_left_out(): void {
		$clients = self::clients();
		list( $prompt, $turns ) = self::chat();
		$this->assertSame(
			array(
				'effort'  => 'none',
				'exclude' => true,
			),
			$clients['openrouter']->body( $prompt, $turns, array( 'model' => 'some-model' ) )['reasoning']
		);
		$this->assertArrayNotHasKey( 'reasoning', $clients['openrouter']->body( $prompt, $turns, array( 'model' => 'other-model' ) ), 'a model not loaded: nothing' );
		foreach ( array( 'mistral', 'xai', 'perplexity', 'azure', 'ollama', 'lmstudio', 'custom' ) as $preset ) {
			$this->assertArrayNotHasKey( 'reasoning', $clients[ $preset ]->body( $prompt, $turns, array( 'model' => 'some-model' ) ), $preset );
		}
		$this->assertArrayNotHasKey( 'reasoning', $clients['openai']->body( $prompt, $turns, array( 'model' => 'gpt-6-luna' ) ) );
		$this->assertNotEmpty( Request_Shape::errors( 'xai', array( 'body' => array( 'reasoning' => array( 'effort' => 'none' ) ) ) ), 'the checker refuses it elsewhere' );
	}

	public function test_openrouter_effort_follows_the_model_list(): void {
		$effort = static fn( array $reasoning, array $params = array( 'reasoning' ) ): string => OpenAI_Provider::openrouter_effort(
			array(
				'supported_parameters' => $params,
				'reasoning'            => $reasoning,
			)
		);
		// Entries as OpenRouter's GET /api/v1/models lists them (2026-12-11).
		$this->assertSame( 'none', $effort( array( 'mandatory' => false ) ), 'nvidia/nemotron-3.5-super-vl:free' );
		$this->assertSame( 'none', $effort( array( 'mandatory' => false, 'default_enabled' => true, 'supported_efforts' => array( 'high', 'medium', 'none' ) ) ), 'nemotron-3-ultra' );
		$this->assertSame( 'minimal', $effort( array( 'mandatory' => true, 'supported_efforts' => array( 'max', 'xhigh', 'high', 'medium', 'low', 'minimal' ) ) ), 'meta/muse-ember-1.1:free' );
		$this->assertSame( 'minimal', $effort( array( 'mandatory' => true ) ), 'recursive/flint-v1.1:free' );
		$this->assertSame( 'low', $effort( array( 'mandatory' => true, 'supported_efforts' => array( 'high', 'low' ) ) ) );
		$this->assertSame( 'medium', $effort( array( 'mandatory' => false, 'supported_efforts' => array( 'high', 'medium' ) ) ), 'none not listed' );
		$this->assertSame( '', $effort( array(), array( 'max_tokens' ) ), 'no reasoning parameter: nothing sent' );
	}

	public function test_prompt_turns_start_with_the_user_and_alternate(): void {
		list( , $turns ) = self::chat();
		$this->assertSame(
			array(
				array(
					'role'    => 'user',
					'content' => 'How do I add a page?',
				),
				array(
					'role'    => 'assistant',
					'content' => 'Go to Pages, then Add New.',
				),
				array(
					'role'    => 'user',
					'content' => "And a post?\n\nThanks.",
				),
			),
			Prompt::turns( $turns )
		);
		$this->assertSame( "A\n\nB", ( new Prompt( 'A', 'B' ) )->joined() );
		$this->assertSame( 'A', ( new Prompt( 'A', "\n" ) )->joined() );
	}
}
