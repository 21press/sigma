<?php
/**
 * @package TwentyOnePress\Sigma\Tests
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Tests\Integration;

use TwentyOnePress\Sigma\AI\Answerer;
use TwentyOnePress\Sigma\AI\OpenAI_Provider;
use TwentyOnePress\Sigma\AI\Prompt;
use TwentyOnePress\Sigma\AI\Providers;
use TwentyOnePress\Sigma\Knowledge\Corpus;
use TwentyOnePress\Sigma\Services\Providers_Service;
use TwentyOnePress\Sigma\Tests\Support\Integration_Test_Case;

require_once dirname( __DIR__, 3 ) . '/support/class-request-shape.php';

/**
 * Every OpenAI-compatible preset over real HTTP against a strict local server
 * (tests/php/support/stub/openai-compatible-server.php, run with php -S on 127.0.0.1): it refuses empty content,
 * more than one system message, bad role order and the wrong fields with a 400, as the strictest real servers do.
 * Per preset: Test connection (Providers_Service::test()), a visitor chat of two questions (the second one sends
 * history), and a streamed answer. Only the stub's address may be reached; every other request stays refused.
 *
 * @covers \TwentyOnePress\Sigma\AI\OpenAI_Provider
 * @covers \TwentyOnePress\Sigma\Services\Providers_Service::test
 */
final class Compatible_Stub_Test extends Integration_Test_Case {

	private const KEY = 'sk-stub-0000000000000000';

	/** The php -S process. */
	private static $server = null;

	/** The stub's base, http://127.0.0.1:<port>. */
	private static string $base = '';

	/** The stub's request log (JSON lines). */
	private static string $log = '';

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		$probe = stream_socket_server( 'tcp://127.0.0.1:0' );
		$port  = (int) substr( (string) strrchr( (string) stream_socket_get_name( $probe, false ), ':' ), 1 );
		fclose( $probe ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		self::$base = "http://127.0.0.1:{$port}";
		self::$log  = (string) wp_tempnam( 'sigma-stub-log' );
		$env        = array( 'SIGMA_STUB_LOG' => self::$log ) + getenv();
		$null       = array( 'file', '/dev/null', 'a' );
		// phpcs:ignore Generic.PHP.ForbiddenFunctions.Found, WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Starts the local test server.
		self::$server = proc_open( array( PHP_BINARY, '-S', "127.0.0.1:{$port}", dirname( __DIR__, 3 ) . '/support/stub/openai-compatible-server.php' ), array( $null, $null, $null ), $pipes, null, $env );
		for ( $i = 0; $i < 100; $i++ ) {
			$socket = @fsockopen( '127.0.0.1', $port, $errno, $errstr, 0.1 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( $socket ) {
				fclose( $socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				return;
			}
			usleep( 50000 );
		}
		throw new \RuntimeException( 'The stub server did not start.' );
	}

	public static function tear_down_after_class(): void {
		if ( is_resource( self::$server ) ) {
			proc_terminate( self::$server );
			proc_close( self::$server );
		}
		wp_delete_file( self::$log );
		parent::tear_down_after_class();
	}

	public function set_up(): void {
		parent::set_up();
		file_put_contents( self::$log, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		// The sandbox refuses every request (priority PHP_INT_MAX); here only the stub's address goes out.
		// WP_UnitTestCase restores the hooks after each test.
		remove_all_filters( 'pre_http_request', PHP_INT_MAX );
		add_filter(
			'pre_http_request',
			static fn( $pre, array $args, string $url ) => false !== $pre || str_starts_with( $url, self::$base . '/' ) ? $pre : new \WP_Error( 'blocked', "Only the stub may be reached: {$url}" ),
			PHP_INT_MAX,
			3
		);
	}

	/** The presets: [ preset ]. */
	public static function presets(): array {
		$presets = array();
		foreach ( array_merge( array_keys( Providers::PRESETS ), array( 'custom' ) ) as $preset ) {
			$presets[ $preset ] = array( $preset );
		}
		return $presets;
	}

	/**
	 * Set a preset up against the stub, the way an admin would, and return its id and model. A preset with a
	 * fixed address (OpenRouter, Mistral, xAI, Perplexity) and Azure (https only) get the stub's address through
	 * the `sigma_provider` filter, with the same driver (OpenAI_Provider::compatible()) and their own profile.
	 *
	 * @param string $preset Preset.
	 * @return array{0: string, 1: string} Provider id, model.
	 */
	private function connect( string $preset ): array {
		$stub = self::$base . "/{$preset}/v1";
		if ( 'custom' === $preset ) {
			$id = Providers::add_custom( 'Stub', $stub );
			$this->assertIsString( $id );
			return array( $id, 'stub-small' );
		}
		$fields = match ( $preset ) {
			'ollama', 'lmstudio' => array( 'base_url' => $stub ),
			'azure'              => array(
				'key'         => self::KEY,
				'base_url'    => 'https://stub.openai.azure.com',
				'deployment'  => 'stub-deployment',
				'api_version' => '2024-10-21',
			),
			default              => array( 'key' => self::KEY ),
		};
		$saved = Providers_Service::save( $preset, $fields );
		$this->assertIsArray( $saved, $preset . ' saved: ' . ( is_wp_error( $saved ) ? $saved->get_error_message() : '' ) );
		// A loaded model with a reasoning effort, on every preset: only OpenRouter may send it.
		Providers::store_live(
			$preset,
			array(
				array(
					'id'        => 'stub-small',
					'label'     => 'Stub small',
					'context'   => 0,
					'reasoning' => 'none',
				),
			)
		);
		if ( ! Providers::base_url_editable( $preset ) || 'azure' === $preset ) {
			$base = 'azure' === $preset ? self::$base . '/azure' : $stub;
			add_filter(
				'sigma_provider',
				static fn( $provider, string $id ) => $id === $preset ? OpenAI_Provider::compatible( $id, array( 'base_url' => $base ) + Providers::driver_profile( $id ), Providers::key( $id ) ) : $provider,
				10,
				2
			);
		}
		return array( $preset, 'azure' === $preset ? 'stub-deployment' : 'stub-small' );
	}

	/**
	 * The stub's log.
	 *
	 * @return list<array{preset: string, url: string, body: array, errors: list<string>}>
	 */
	private static function requests(): array {
		$lines = array_filter( explode( "\n", (string) file_get_contents( self::$log ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return array_values( array_map( static fn( string $line ): array => json_decode( $line, true ), $lines ) );
	}

	/**
	 * Test connection.
	 *
	 * @dataProvider presets
	 *
	 * @param string $preset Preset.
	 */
	public function test_test_connection_passes_the_strict_server( string $preset ): void {
		[ $id, $model ] = $this->connect( $preset );
		$result         = Providers_Service::test( $id, $model );
		$requests       = self::requests();
		$this->assertCount( 1, $requests );
		$this->assertSame( array(), $requests[0]['errors'] );
		$this->assertSame( $preset, $requests[0]['preset'] );
		$this->assertSame( array( 'system', 'user' ), array_column( $requests[0]['body']['messages'], 'role' ), 'one system message: the test has no dynamic part' );
		$this->assertSame( array( true, 'ok' ), array( $result['ok'], $result['code'] ), $result['message'] );
		$this->assertSame(
			'openrouter' === $preset ? array(
				'effort'  => 'none',
				'exclude' => true,
			) : null,
			$requests[0]['body']['reasoning'] ?? null,
			'OpenRouter alone gets the reasoning parameter'
		);
	}

	public function test_load_models_keeps_each_openrouter_models_lowest_reasoning_effort(): void {
		Providers_Service::save( 'openrouter', array( 'key' => self::KEY ) );
		$model = static fn( string $id, array $reasoning, bool $param = true ): array => array(
			'id'                   => $id,
			'name'                 => $id,
			'context_length'       => 1000,
			'supported_parameters' => $param ? array( 'max_tokens', 'reasoning', 'include_reasoning' ) : array( 'max_tokens' ),
			'reasoning'            => $reasoning,
		);
		// Entries shaped like OpenRouter's GET /api/v1/models (2026-12-11).
		$this->answer_http(
			fn( string $url ) => 'https://openrouter.ai/api/v1/models' === $url ? self::json(
				200,
				array(
					'data' => array(
						$model( 'a/off:free', array( 'mandatory' => false ) ),
						$model( 'a/listed:free', array( 'mandatory' => false, 'supported_efforts' => array( 'high', 'medium', 'none' ) ) ),
						$model( 'a/mandatory:free', array( 'mandatory' => true, 'supported_efforts' => array( 'max', 'high', 'low', 'minimal' ) ) ),
						$model( 'a/mandatory-unlisted:free', array( 'mandatory' => true ) ),
						$model( 'a/plain:free', array(), false ),
					),
				)
			) : new \WP_Error( 'unexpected', $url )
		);
		$this->assertIsArray( Providers_Service::refresh( 'openrouter' ) );
		$this->assertSame(
			array(
				'a/off:free'                => 'none',
				'a/listed:free'             => 'none',
				'a/mandatory:free'          => 'minimal',
				'a/mandatory-unlisted:free' => 'minimal',
			),
			Providers::driver_profile( 'openrouter' )['reasoning']
		);
		$this->assertArrayNotHasKey( 'reasoning', Providers_Service::models( 'openrouter' )[0], 'not in the admin\'s model list' );
		$body = Providers::client( 'openrouter' )->body( new Prompt( 'Rules', '' ), array( array( 'role' => 'user', 'content' => 'Hi' ) ), array( 'model' => 'a/mandatory:free' ) );
		$this->assertSame( array( 'effort' => 'minimal', 'exclude' => true ), $body['reasoning'] );
		$this->assertArrayNotHasKey( 'reasoning', Providers::client( 'openrouter' )->body( new Prompt( 'Rules', '' ), array( array( 'role' => 'user', 'content' => 'Hi' ) ), array( 'model' => 'a/plain:free' ) ) );
	}

	/**
	 * A visitor chat with history, then the same history streamed.
	 *
	 * @dataProvider presets
	 *
	 * @param string $preset Preset.
	 */
	public function test_a_chat_with_history_passes_the_strict_server( string $preset ): void {
		[ $id, $model ] = $this->connect( $preset );
		$this->settings(
			array(
				'agent_provider'  => $id,
				'provider_models' => array( $id => $model ),
				'sources'         => array( 'post' ),
			)
		);
		$this->doc( 'Pages', '<p>Add a page under Pages, then Add New. Add a post under Posts, then Add New.</p>' );
		Corpus::build();
		[ $uuid, $token ] = $this->conversation();
		foreach ( array( 'How do I add a page?', 'And a post?' ) as $question ) {
			self::clear_counters( 'rl:' );
			$response = $this->rest( 'POST', "/conversations/{$uuid}/ask", array( 'text' => $question ), array( 'X-DA-Token' => $token ) );
			$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
			$this->assertSame( 'OK', $response->get_data()['message']['body'] );
		}
		$requests = self::requests();
		$this->assertCount( 2, $requests );
		$this->assertSame( array(), array_merge( $requests[0]['errors'], $requests[1]['errors'] ) );
		$this->assertSame( array( 'system', 'user', 'assistant', 'user' ), array_column( $requests[1]['body']['messages'], 'role' ), 'the second question carries the first answer' );

		$rows   = array(
			array(
				'sender' => 'ai',
				'body'   => 'Hi! Ask me anything.',
			),
			array(
				'sender' => 'visitor',
				'body'   => 'How do I add a page?',
			),
			array(
				'sender' => 'ai',
				'body'   => 'Go to Pages, then Add New.',
			),
			array(
				'sender' => 'visitor',
				'body'   => 'And a post?',
			),
		);
		$text   = '';
		$answer = Providers::client( $id )->stream(
			new Prompt( Answerer::rules(), 'Page: /' ),
			Answerer::turns( $rows ),
			array(
				'model'      => $model,
				'max_tokens' => 900,
			),
			static function ( string $delta ) use ( &$text ): void {
				$text .= $delta;
			},
			static function (): void {}
		);
		$this->assertNotWPError( $answer );
		$this->assertSame( 'OK', $text );
		$streamed = self::requests()[2];
		$this->assertSame( array(), $streamed['errors'] );
		$this->assertTrue( $streamed['body']['stream'] );
		$this->assertSame( in_array( $preset, array( 'openrouter', 'xai', 'azure' ), true ), isset( $streamed['body']['stream_options'] ), 'usage asked only where the preset allows it' );
	}

	public function test_the_strict_server_refuses_what_the_strictest_servers_refuse(): void {
		$post = static fn( string $preset, array $messages ): array => wp_remote_post(
			self::$base . "/{$preset}/v1/chat/completions",
			array(
				'headers' => array(
					'content-type'  => 'application/json',
					'authorization' => 'Bearer ' . self::KEY,
				),
				'body'    => (string) wp_json_encode(
					array(
						'model'      => 'm',
						'max_tokens' => 16,
						'messages'   => $messages,
					)
				),
			)
		);
		$system = array(
			'role'    => 'system',
			'content' => 'Rules',
		);
		$user   = array(
			'role'    => 'user',
			'content' => 'Hi',
		);
		$empty  = array( 'content' => '' ) + $system;
		foreach ( array(
			array( 'mistral', array( $system, $empty, $user ), 'empty text' ),
			array( 'openrouter', array( $system, $system, $user ), '2 system messages' ),
			array( 'perplexity', array( $system, $user, $user ), 'two user turns in a row' ),
			array( 'ollama', array( $user, $system ), 'not first' ),
		) as [ $preset, $messages, $words ] ) {
			$response = $post( $preset, $messages );
			$this->assertSame( 400, wp_remote_retrieve_response_code( $response ), $preset );
			$this->assertStringContainsString( $words, wp_remote_retrieve_body( $response ), $preset );
		}
		$this->assertSame( 200, wp_remote_retrieve_response_code( $post( 'perplexity', array( $system, $user ) ) ) );
	}
}
