<?php
/**
 * @package TwentyOnePress\Sigma\Tests
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Tests\Integration;

use TwentyOnePress\Sigma\Abilities\Abilities;
use TwentyOnePress\Sigma\AI\Providers;
use TwentyOnePress\Sigma\Settings;
use TwentyOnePress\Sigma\Tests\Support\Integration_Test_Case;

/**
 * §21.5 and §21.10: the API Providers routes and GET /admin/abilities. Who may call them (capability
 * and nonce), the shapes the admin UI reads, the in-use and changed-address rules, and that no
 * response ever holds a key.
 *
 * @covers \TwentyOnePress\Sigma\Rest\Providers_Controller
 * @covers \TwentyOnePress\Sigma\Services\Providers_Service
 * @covers \TwentyOnePress\Sigma\Abilities\Abilities::catalogue
 */
final class Providers_Controller_Test extends Integration_Test_Case {

	/** Fixture keys: made up, never real. */
	private const KEYS = array(
		'anthropic' => 'sk-ant-LEAKCHECK-0000-anth',
		'google'    => 'AIza-LEAKCHECK-0000-goog',
		'mistral'   => 'mistral-LEAKCHECK-0000-mist',
		'custom'    => 'custom-LEAKCHECK-0000-cust',
	);

	/**
	 * Every response body of this test, to scan for keys at the end.
	 *
	 * @var list<string>
	 */
	private array $seen = array();

	/**
	 * HTTP calls the provider driver made.
	 *
	 * @var list<array{url: string, args: array}>
	 */
	private array $calls = array();

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->answer_http(
			function ( string $url, array $args = array() ) {
				$this->calls[] = array(
					'url'  => $url,
					'args' => $args,
				);
				if ( str_contains( $url, '/models' ) ) {
					return self::json(
						200,
						array(
							'data' => array(
								array( 'id' => 'llama-4' ),
								array(
									'id'             => 'qwen-3',
									'name'           => 'Qwen <b>3</b>',
									'context_length' => 32768,
								),
								array( 'id' => 'bad id with spaces' ),
							),
						)
					);
				}
				if ( str_contains( $url, 'refuse.example.com' ) ) {
					return self::json( 401, array( 'error' => array( 'message' => 'Incorrect API key provided.' ) ) );
				}
				if ( str_contains( $url, 'small.example.com' ) ) {
					return self::json( 400, array( 'error' => array( 'message' => "This model's maximum context length is 8192 tokens." ) ) );
				}
				return self::json(
					200,
					array(
						'model'   => 'llama-4',
						'choices' => array(
							array(
								'finish_reason' => 'stop',
								'message'       => array( 'content' => 'OK' ),
							),
						),
						'usage'   => array(
							'prompt_tokens'     => 10,
							'completion_tokens' => 1,
						),
					)
				);
			}
		);
	}

	public function tear_down(): void {
		foreach ( $this->seen as $json ) {
			foreach ( self::KEYS as $key ) {
				$this->assertStringNotContainsString( $key, $json, 'no response holds a key' );
			}
			$this->assertStringNotContainsString( 'LEAKCHECK', $json );
			$this->assertDoesNotMatchRegularExpression( '/"key_enc"/', $json );
		}
		parent::tear_down();
	}

	/**
	 * A request, kept for the key scan.
	 *
	 * @param string $method Method.
	 * @param string $route  Route.
	 * @param array  $body   Body.
	 */
	private function call( string $method, string $route, array $body = array() ): \WP_REST_Response {
		$response     = $this->rest( $method, $route, $body );
		$this->seen[] = (string) wp_json_encode( $response->get_data() );
		return $response;
	}

	/**
	 * A provider from GET /admin/providers.
	 *
	 * @param string $id Id.
	 * @return array<string, mixed>
	 */
	private function listed( string $id ): array {
		foreach ( $this->call( 'GET', '/admin/providers' )->get_data()['providers'] as $provider ) {
			if ( $id === $provider['id'] ) {
				return $provider;
			}
		}
		$this->fail( "{$id} is listed" );
	}

	/**
	 * Every route, as [ method, route ].
	 *
	 * @return array<string, array{0: string, 1: string, 2?: array}>
	 */
	public static function routes(): array {
		return array(
			'list'          => array( 'GET', '/admin/providers' ),
			'save'          => array( 'POST', '/admin/providers/mistral' ),
			'add custom'    => array(
				'POST',
				'/admin/providers/custom',
				array(
					'name'     => 'Lab',
					'base_url' => 'https://lab.example.com/v1',
				),
			),
			'delete custom' => array( 'DELETE', '/admin/providers/custom-1' ),
			'remove any'    => array( 'DELETE', '/admin/providers/ollama' ),
			'remove key'    => array( 'DELETE', '/admin/providers/anthropic/key' ),
			'test'          => array( 'POST', '/admin/providers/anthropic/test' ),
			'refresh'       => array( 'POST', '/admin/providers/ollama/models/refresh' ),
			'abilities'     => array( 'GET', '/admin/abilities' ),
		);
	}

	/**
	 * @dataProvider routes
	 */
	public function test_only_administrators_with_a_nonce_may_call( string $method, string $route, array $body = array() ): void {
		foreach ( array( 0 => 401, 'subscriber' => 403, 'editor' => 403, 'author' => 403 ) as $role => $status ) {
			wp_set_current_user( 0 === $role ? 0 : self::factory()->user->create( array( 'role' => $role ) ) );
			$this->assertSame( $status, $this->rest( $method, $route, $body )->get_status(), (string) $role );
		}

		// Cookie auth without the REST nonce: WordPress drops the user, so even an admin is refused.
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$GLOBALS['wp_rest_auth_cookie'] = true;
		unset( $_SERVER['HTTP_X_WP_NONCE'], $_REQUEST['_wpnonce'] );
		rest_cookie_check_errors( null );
		$this->assertSame( 401, $this->rest( $method, $route, $body )->get_status(), 'no nonce' );
		wp_set_current_user( $admin );
		$_SERVER['HTTP_X_WP_NONCE'] = wp_create_nonce( 'wp_rest' );
		$this->assertTrue( rest_cookie_check_errors( null ) );
		$this->assertNotContains( $this->rest( $method, $route, $body )->get_status(), array( 401, 403 ), 'with the nonce' );
		unset( $GLOBALS['wp_rest_auth_cookie'], $_SERVER['HTTP_X_WP_NONCE'] );
	}

	public function test_the_list_has_every_provider_in_order_with_the_contract_fields(): void {
		$this->settings( array( 'anthropic_key' => self::KEYS['anthropic'] ) );
		$this->settings( array( 'agent_provider' => 'anthropic' ) );
		$providers = $this->call( 'GET', '/admin/providers' )->get_data()['providers'];
		$this->assertSame( array( 'anthropic', 'openai', 'google', 'openrouter', 'mistral', 'xai', 'perplexity', 'azure', 'ollama', 'lmstudio' ), array_column( $providers, 'id' ) );
		$anthropic = $providers[0];
		$this->assertSame( array( 'id', 'kind', 'label', 'needs_key', 'key', 'models', 'used_by', 'ready', 'configured', 'test', 'removable' ), array_keys( $anthropic ) );
		$this->assertSame(
			array(
				'set'    => true,
				'source' => 'settings',
				'last4'  => 'anth',
			),
			$anthropic['key']
		);
		$this->assertSame( 'native', $anthropic['kind'] );
		$this->assertTrue( $anthropic['configured'] );
		$this->assertSame( array( 'id', 'label', 'context', 'price', 'price_source', 'default' ), array_keys( $anthropic['models'][0] ) );
		$this->assertSame( 'registry', $anthropic['models'][0]['price_source'] );
		$this->assertSame( 'anthropic', Providers::choice()['provider'] );
		$this->assertSame(
			array(
				array(
					'feature' => 'agent',
					'use'     => 'answers',
					'model'   => Settings::model( 'anthropic' ),
					'on'      => true,
				),
			),
			$anthropic['used_by']
		);
		$azure = $providers[7];
		$this->assertSame( 'preset', $azure['kind'] );
		$this->assertSame( array( 'base_url', 'base_url_editable', 'api_version', 'deployment', 'test_model' ), array_keys( $azure['connection'] ) );
		$this->assertFalse( $azure['configured'] );
		$this->assertNull( $azure['test'] );
	}

	public function test_save_a_key_and_a_connection_and_an_empty_key_removes_it(): void {
		$saved = $this->call( 'POST', '/admin/providers/google', array( 'key' => self::KEYS['google'] ) );
		$this->assertSame( 200, $saved->get_status() );
		$this->assertSame( 'goog', $saved->get_data()['key']['last4'] );
		$this->assertSame( self::KEYS['google'], Providers::key( 'google' ) );

		$bad = $this->call( 'POST', '/admin/providers/google', array( 'key' => 'short' ) );
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( 'key', $bad->get_data()['data']['field'] );

		$ollama = $this->call( 'POST', '/admin/providers/ollama', array( 'base_url' => 'http://localhost:11500/v1/' ) )->get_data();
		$this->assertSame( 'http://localhost:11500/v1', $ollama['connection']['base_url'] );
		$this->assertTrue( $ollama['configured'], 'a keyless preset is set up once saved' );

		foreach ( array( 'http://llm.example.com/v1', 'ftp://llm.example.com', 'https://169.254.169.254/v1', 'https://user:pw@llm.example.com' ) as $url ) {
			$refused = $this->call( 'POST', '/admin/providers/ollama', array( 'base_url' => $url ) );
			$this->assertSame( 400, $refused->get_status(), $url );
			$this->assertSame( 'base_url', $refused->get_data()['data']['field'], $url );
		}
		$fixed = $this->call( 'POST', '/admin/providers/mistral', array( 'base_url' => 'https://evil.example.com/v1' ) )->get_data();
		$this->assertSame( 'https://api.mistral.ai/v1', $fixed['connection']['base_url'], 'a fixed preset ignores a base URL' );

		$removed = $this->call( 'POST', '/admin/providers/google', array( 'key' => '' ) )->get_data();
		$this->assertFalse( $removed['key']['set'] );
		$this->assertSame( 404, $this->call( 'POST', '/admin/providers/custom-9', array( 'name' => 'x' ) )->get_status(), 'an id this site does not have' );
		$this->assertSame( 404, $this->call( 'POST', '/admin/providers/nope' )->get_status() );
	}

	public function test_a_new_address_clears_the_stored_key_unless_one_comes_with_it(): void {
		$id = $this->call(
			'POST',
			'/admin/providers/custom',
			array(
				'name'     => 'Gateway',
				'base_url' => 'https://llm.example.com/v1',
				'key'      => self::KEYS['custom'],
			)
		)->get_data()['id'];
		$this->assertSame( self::KEYS['custom'], Providers::key( $id ) );
		$this->call( 'POST', "/admin/providers/{$id}", array( 'name' => 'Gateway 2' ) );
		$this->assertSame( self::KEYS['custom'], Providers::key( $id ), 'a rename keeps the key' );
		$this->call( 'POST', "/admin/providers/{$id}", array( 'base_url' => 'https://llm.example.com/v2' ) );
		$this->assertSame( self::KEYS['custom'], Providers::key( $id ), 'the same host keeps it' );
		$moved = $this->call( 'POST', "/admin/providers/{$id}", array( 'base_url' => 'https://other.example.net/v1' ) )->get_data();
		$this->assertFalse( $moved['key']['set'], 'a new host never gets the stored key' );
		$this->assertSame( '', Providers::key( $id ) );
		$this->call(
			'POST',
			"/admin/providers/{$id}",
			array(
				'base_url' => 'https://third.example.org/v1',
				'key'      => self::KEYS['custom'],
			)
		);
		$this->assertSame( self::KEYS['custom'], Providers::key( $id ), 'a key that comes with the change is kept' );
	}

	public function test_a_refused_field_removes_nothing(): void {
		$id = $this->call(
			'POST',
			'/admin/providers/custom',
			array(
				'name'     => 'Gateway',
				'base_url' => 'https://llm.example.com/v1',
				'key'      => self::KEYS['custom'],
			)
		)->get_data()['id'];
		foreach ( array(
			array( 'base_url' => 'http://bad.example.com/v1' ),
			array( 'name' => 'OpenAI' ),
			array( 'test_model' => 'bad model id' ),
		) as $bad ) {
			$response = $this->call( 'POST', "/admin/providers/{$id}", array( 'key' => '' ) + $bad );
			$this->assertSame( 400, $response->get_status(), (string) wp_json_encode( $bad ) );
			$this->assertSame( self::KEYS['custom'], Providers::key( $id ), 'the key is still there: ' . wp_json_encode( $bad ) );
		}
		$this->assertSame( 'https://llm.example.com/v1', Providers::profile( $id )['base_url'] );
		$this->assertSame( 400, $this->call( 'POST', '/admin/providers/google', array( 'key' => 'short' ) )->get_status() );
	}

	public function test_custom_providers_are_added_twice_named_uniquely_and_deleted(): void {
		$first = $this->call(
			'POST',
			'/admin/providers/custom',
			array(
				'name'     => 'Lab',
				'base_url' => 'https://lab.example.com/v1',
			)
		);
		$this->assertSame( 201, $first->get_status() );
		$this->assertSame( 'custom-1', $first->get_data()['id'] );
		$this->assertSame( 'custom', $first->get_data()['kind'] );
		$this->assertSame( 'Lab', $first->get_data()['connection']['name'] );
		$second = $this->call(
			'POST',
			'/admin/providers/custom',
			array(
				'name'     => 'Lab 2',
				'base_url' => 'https://lab.example.com/v1',
			)
		)->get_data();
		$this->assertSame( 'custom-2', $second['id'] );

		foreach ( array( 'lab', 'OpenAI', 'Mistral' ) as $taken ) {
			$dup = $this->call(
				'POST',
				'/admin/providers/custom',
				array(
					'name'     => $taken,
					'base_url' => 'https://lab.example.com/v1',
				)
			);
			$this->assertSame( 'duplicate_name', $dup->get_data()['code'], $taken );
			$this->assertSame( 'name', $dup->get_data()['data']['field'] );
		}

		$deleted = $this->call( 'DELETE', '/admin/providers/custom-1' );
		$this->assertSame(
			array(
				'removed' => true,
				'cleared' => array(),
			),
			$deleted->get_data()
		);
		$this->assertSame( 404, $this->call( 'DELETE', '/admin/providers/custom-1' )->get_status() );
		$third = $this->call(
			'POST',
			'/admin/providers/custom',
			array(
				'name'     => 'Lab',
				'base_url' => 'https://lab.example.com/v1',
			)
		)->get_data();
		$this->assertSame( 'custom-3', $third['id'], 'an id is never reused' );
		$this->assertSame( array( 'custom-2', 'custom-3' ), Providers::custom_ids() );
	}

	public function test_removing_what_the_agent_uses_is_refused_with_who_uses_it(): void {
		$this->settings( array( 'anthropic_key' => self::KEYS['anthropic'] ) );
		$this->settings( array( 'agent_provider' => 'anthropic' ) );
		$in_use = $this->call( 'DELETE', '/admin/providers/anthropic/key' );
		$this->assertSame( 409, $in_use->get_status() );
		$this->assertSame( 'provider_in_use', $in_use->get_data()['code'] );
		$this->assertSame( 'agent', $in_use->get_data()['data']['used_by'][0]['feature'] );
		$this->assertSame( 409, $this->call( 'POST', '/admin/providers/anthropic', array( 'key' => '' ) )->get_status(), 'an empty key is the same removal' );
		$this->assertSame( self::KEYS['anthropic'], Providers::key( 'anthropic' ) );

		$id = $this->call(
			'POST',
			'/admin/providers/custom',
			array(
				'name'     => 'Lab',
				'base_url' => 'https://lab.example.com/v1',
				'key'      => self::KEYS['custom'],
			)
		)->get_data()['id'];
		$this->settings(
			array(
				'agent_provider'  => $id,
				'provider_models' => array( $id => 'llama-4' ),
			)
		);
		$this->assertSame( 409, $this->call( 'DELETE', "/admin/providers/{$id}" )->get_status() );
		$moved = $this->call( 'POST', "/admin/providers/{$id}", array( 'base_url' => 'https://elsewhere.example.net/v1' ) );
		$this->assertSame( 409, $moved->get_status(), 'a new address would leave the agent without a key' );
		$this->assertSame( 'https://lab.example.com/v1', Providers::profile( $id )['base_url'], 'nothing was saved' );
		$this->assertSame( self::KEYS['custom'], Providers::key( $id ) );

		$this->settings( array( 'agent_provider' => 'anthropic' ) );
		$removed = $this->call( 'DELETE', '/admin/providers/anthropic/key' );
		$this->assertSame( 409, $removed->get_status(), 'the agent is back on Anthropic' );
		$this->assertSame( 200, $this->call( 'DELETE', "/admin/providers/{$id}" )->get_status(), 'no longer in use' );
		$this->assertArrayNotHasKey( $id, (array) Settings::get( 'provider_models' ), 'its model choice goes with it' );
		$this->assertSame( array( 'removed' => false ), array_intersect_key( $this->call( 'DELETE', '/admin/providers/openai/key' )->get_data(), array( 'removed' => 0 ) ), 'nothing stored, nothing removed' );
	}

	public function test_any_provider_nothing_uses_can_be_removed_back_to_empty(): void {
		// A keyless local server: saved, tested and with loaded models. Removable, then gone from the list.
		$this->assertSame( 200, $this->call( 'POST', '/admin/providers/ollama', array( 'base_url' => 'http://localhost:11434/v1' ) )->get_status() );
		Providers::record_test( 'ollama', true, 'ok' );
		Providers::store_live( 'ollama', array( array( 'id' => 'llama-4', 'label' => 'llama-4', 'context' => 0 ) ) );
		$this->settings( array( 'provider_models' => array( 'ollama' => 'llama-4' ) ) );
		$row = $this->provider( 'ollama' );
		$this->assertTrue( $row['configured'] );
		$this->assertTrue( $row['removable'] );

		$removed = $this->call( 'DELETE', '/admin/providers/ollama' );
		$this->assertSame( 200, $removed->get_status() );
		$this->assertTrue( $removed->get_data()['removed'] );
		$this->assertSame( array( 'connection', 'test', 'models' ), $removed->get_data()['cleared'] );
		$this->assertSame( 'ollama', $removed->get_data()['provider']['id'] );
		$this->assertFalse( $removed->get_data()['provider']['configured'], 'back in the Add list' );
		$this->assertFalse( $removed->get_data()['provider']['removable'] );
		$this->assertArrayNotHasKey( 'ollama', (array) ( Providers::store()['items'] ?? array() ) );
		$this->assertArrayNotHasKey( 'ollama', (array) get_option( Providers::TESTS_OPTION, array() ) );
		$this->assertSame( array(), Providers::live( 'ollama' ) );
		$this->assertArrayNotHasKey( 'ollama', (array) Settings::get( 'provider_models' ) );
		$again = $this->call( 'DELETE', '/admin/providers/ollama' )->get_data();
		$this->assertFalse( $again['removed'], 'nothing left to remove' );
		$this->assertSame( array(), $again['cleared'] );

		// A native with a stored key: the key goes, and the row is not set up any more.
		$this->assertSame( 200, $this->call( 'POST', '/admin/providers/google', array( 'key' => self::KEYS['google'] ) )->get_status() );
		$this->assertTrue( $this->provider( 'google' )['removable'] );
		$google = $this->call( 'DELETE', '/admin/providers/google' )->get_data();
		$this->assertSame( array( 'key' ), $google['cleared'] );
		$this->assertSame( 'none', $google['provider']['key']['source'] );
		$this->assertSame( '', Providers::key( 'google' ) );

		// A key from outside the store (here the filter, like wp-config.php or Connectors) stays: only the
		// saved test goes, and the row is still set up, with nothing more to remove.
		$filter = static fn( string $value, string $provider ): string => 'mistral' === $provider ? self::KEYS['mistral'] : $value;
		add_filter( 'sigma_api_key', $filter, 10, 2 );
		$this->assertFalse( $this->provider( 'mistral' )['removable'], 'nothing saved: no Remove' );
		Providers::record_test( 'mistral', true, 'ok' );
		$this->assertTrue( $this->provider( 'mistral' )['removable'] );
		$mistral = $this->call( 'DELETE', '/admin/providers/mistral' )->get_data();
		$this->assertSame( array( 'test' ), $mistral['cleared'] );
		$this->assertTrue( $mistral['provider']['configured'], 'still set up by the filter key' );
		$this->assertSame( 'filter', $mistral['provider']['key']['source'] );
		$this->assertFalse( $mistral['provider']['removable'] );
		remove_filter( 'sigma_api_key', $filter, 10 );

		$this->assertSame( 404, $this->call( 'DELETE', '/admin/providers/custom-77' )->get_status(), 'unknown_provider' );
		$this->assertSame( 404, $this->call( 'DELETE', '/admin/providers/mock' )->get_status(), 'the Test provider is no route' );
	}

	public function test_a_provider_in_use_is_never_removed(): void {
		$this->assertSame( 200, $this->call( 'POST', '/admin/providers/lmstudio', array( 'base_url' => 'http://localhost:1234/v1' ) )->get_status() );
		$this->settings(
			array(
				'agent_provider'  => 'lmstudio',
				'provider_models' => array( 'lmstudio' => 'qwen-3' ),
			)
		);
		$in_use = $this->call( 'DELETE', '/admin/providers/lmstudio' );
		$this->assertSame( 409, $in_use->get_status() );
		$this->assertSame( 'provider_in_use', $in_use->get_data()['code'] );
		$this->assertSame( 'agent', $in_use->get_data()['data']['used_by'][0]['feature'] );
		$this->assertTrue( Providers::configured( 'lmstudio' ), 'nothing was removed' );
		$this->assertSame( 'qwen-3', Settings::get( 'provider_models' )['lmstudio'] );
	}

	/**
	 * One provider as GET /admin/providers lists it.
	 *
	 * @param string $id Provider id.
	 * @return array<string, mixed>
	 */
	private function provider( string $id ): array {
		foreach ( $this->call( 'GET', '/admin/providers' )->get_data()['providers'] as $row ) {
			if ( $id === $row['id'] ) {
				return $row;
			}
		}
		$this->fail( "{$id} is listed" );
	}

	public function test_a_test_is_recorded_and_reset_by_a_new_key(): void {
		$this->call( 'POST', '/admin/providers/ollama', array( 'base_url' => 'http://localhost:11434/v1' ) );
		$result = $this->call( 'POST', '/admin/providers/ollama/test', array( 'model' => 'llama-4' ) );
		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( array( 'ok', 'code', 'message', 'latency_ms' ), array_keys( $result->get_data() ) );
		$this->assertTrue( $result->get_data()['ok'] );
		$this->assertSame( 16, json_decode( (string) end( $this->calls )['args']['body'], true )['max_tokens'], 'a tiny request' );
		$test = $this->listed( 'ollama' )['test'];
		$this->assertTrue( $test['ok'] );
		$this->assertSame( 'llama-4', $this->listed( 'ollama' )['connection']['test_model'], 'the model is kept to test with' );

		$this->call( 'POST', '/admin/providers/ollama', array( 'base_url' => 'http://127.0.0.1:11434/v1' ) );
		$this->assertNull( $this->listed( 'ollama' )['test'], 'a new address is "not tested" again' );

		$none = $this->call( 'POST', '/admin/providers/google/test' )->get_data();
		$this->assertSame( array( false, 'no_key' ), array( $none['ok'], $none['code'] ) );
		$this->assertNull( $this->listed( 'google' )['test'], 'a missing key is no failed test' );
		$this->assertSame( 'unknown_provider', $this->call( 'POST', '/admin/providers/custom-77/test' )->get_data()['code'] );
	}

	public function test_failures_say_what_to_do(): void {
		foreach ( array(
			'refuse.example.com' => array( 'status_401', 'refused the key' ),
			'small.example.com'  => array( 'context_too_small', 'lower context_budget with sigma/update-settings' ),
		) as $host => [ $code, $words ] ) {
			$id     = $this->call(
				'POST',
				'/admin/providers/custom',
				array(
					'name'     => $host,
					'base_url' => "https://{$host}/v1",
					'key'      => self::KEYS['custom'],
				)
			)->get_data()['id'];
			$result = $this->call( 'POST', "/admin/providers/{$id}/test", array( 'model' => 'llama-4' ) )->get_data();
			$this->assertFalse( $result['ok'] );
			$this->assertSame( $code, $result['code'] );
			$this->assertStringContainsString( $words, $result['message'] );
			$this->assertStringNotContainsString( 'Advanced', $result['message'] );
			$this->assertFalse( $this->listed( $id )['test']['ok'], 'a failed test is recorded' );
		}
	}

	public function test_load_models_keeps_the_list_and_drops_ids_settings_would_refuse(): void {
		$models = $this->call( 'POST', '/admin/providers/ollama/models/refresh' )->get_data()['models'];
		$this->assertSame( array( 'llama-4', 'qwen-3' ), array_column( $models, 'id' ) );
		$this->assertSame( 'Qwen 3', $models[1]['label'], 'tags stripped' );
		$this->assertSame( 32768, $models[1]['context'] );
		$this->assertNull( $models[0]['price'] );
		$this->assertSame( 'unknown', $models[0]['price_source'] );
		$this->assertSame( 'http://localhost:11434/v1/models', end( $this->calls )['url'] );
		$this->assertSame( 0, end( $this->calls )['args']['redirection'], 'never follows a redirect with a key' );
		$this->assertSame( array( 'llama-4', 'qwen-3' ), array_column( $this->listed( 'ollama' )['models'], 'id' ), 'kept' );

		$this->assertSame( 400, $this->call( 'POST', '/admin/providers/azure/models/refresh' )->get_status(), 'Azure names deployments in its portal' );
		$no_key = $this->call( 'POST', '/admin/providers/mistral/models/refresh' );
		$this->assertSame( 400, $no_key->get_status() );
		$this->assertSame( 'key', $no_key->get_data()['data']['field'] );
	}

	public function test_tests_and_model_loads_are_limited_to_10_a_minute_per_provider_per_user(): void {
		$this->call( 'POST', '/admin/providers/ollama', array( 'base_url' => 'http://localhost:11434/v1' ) );
		for ( $i = 0; $i < 6; $i++ ) {
			$this->assertSame( 200, $this->call( 'POST', '/admin/providers/ollama/test', array( 'model' => 'llama-4' ) )->get_status() );
		}
		for ( $i = 0; $i < 4; $i++ ) {
			$this->assertSame( 200, $this->call( 'POST', '/admin/providers/ollama/models/refresh' )->get_status(), 'shared with Load models' );
		}
		$calls = count( $this->calls );
		foreach ( array( '/admin/providers/ollama/test', '/admin/providers/ollama/models/refresh' ) as $route ) {
			$over = $this->call( 'POST', $route, array( 'model' => 'llama-4' ) );
			$this->assertSame( 429, $over->get_status(), $route );
			$this->assertSame( 'rate_limited', $over->get_data()['code'] );
			$this->assertGreaterThan( 0, $over->get_data()['data']['retry_after'] );
			$wait = $over->get_data()['data']['retry_after'];
			$this->assertSame( sprintf( 1 === $wait ? 'Too many tries for this provider. Wait %d second and try again.' : 'Too many tries for this provider. Wait %d seconds and try again.', $wait ), $over->get_data()['message'], 'the message says how long' );
		}
		$this->assertCount( $calls, $this->calls, 'no request past the limit' );

		$this->call( 'POST', '/admin/providers/lmstudio', array( 'base_url' => 'http://localhost:1234/v1' ) );
		$this->assertSame( 200, $this->call( 'POST', '/admin/providers/lmstudio/test', array( 'model' => 'qwen-3' ) )->get_status(), 'per provider' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 200, $this->call( 'POST', '/admin/providers/ollama/test', array( 'model' => 'llama-4' ) )->get_status(), 'per user' );

		for ( $i = 0; $i < 12; $i++ ) {
			$this->assertSame( 'no_key', $this->call( 'POST', '/admin/providers/google/test' )->get_data()['code'], 'a check that sends nothing is not counted' );
		}
	}

	public function test_a_site_has_at_most_50_custom_providers_and_parallel_adds_never_share_an_id(): void {
		for ( $i = 1; $i <= Providers::CUSTOM_MAX; $i++ ) {
			$this->assertSame( "custom-{$i}", Providers::add_custom( "Lab {$i}", 'https://lab.example.com/v1' ) );
		}
		$over = $this->call(
			'POST',
			'/admin/providers/custom',
			array(
				'name'     => 'One more',
				'base_url' => 'https://lab.example.com/v1',
			)
		);
		$this->assertSame( 400, $over->get_status() );
		$this->assertSame( 'name', $over->get_data()['data']['field'] );
		$this->assertCount( 50, Providers::custom_ids() );

		Providers::delete_custom( 'custom-50' );
		$this->assertTrue( Providers::lock(), 'another request is adding one' );
		$busy = Providers::add_custom( 'Waiting', 'https://lab.example.com/v1' );
		$this->assertInstanceOf( \WP_Error::class, $busy, 'it waits, then gives up instead of taking the same id' );
		$this->assertSame( 503, $busy->get_error_data()['status'] );
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => Providers::LOCK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 'custom-51', Providers::add_custom( 'Waiting', 'https://lab.example.com/v1' ) );
		$this->assertFalse( (bool) get_option( Providers::LOCK ), 'the lock is let go' );
	}

	public function test_a_new_port_is_a_new_server_and_mapped_metadata_addresses_are_refused(): void {
		$this->call( 'POST', '/admin/providers/ollama', array( 'base_url' => 'http://localhost:11434/v1', 'key' => self::KEYS['custom'] ) );
		$this->assertSame( self::KEYS['custom'], Providers::key( 'ollama' ) );
		$this->call( 'POST', '/admin/providers/ollama', array( 'base_url' => 'http://localhost:9999/v1' ) );
		$this->assertSame( '', Providers::key( 'ollama' ), 'another port never gets the key' );
		foreach ( array( 'https://[::ffff:169.254.169.254]/v1', 'https://[::ffff:a9fe:a9fe]/v1' ) as $url ) {
			$refused = $this->call( 'POST', '/admin/providers/ollama', array( 'base_url' => $url ) );
			$this->assertSame( 400, $refused->get_status(), $url );
			$this->assertSame( 'base_url', $refused->get_data()['data']['field'], $url );
		}
	}

	public function test_the_abilities_route_lists_all_40_with_their_flags_also_when_off(): void {
		foreach ( array( true, false ) as $on ) {
			Settings::update( array( 'abilities_enabled' => $on ) );
			$data = $this->call( 'GET', '/admin/abilities' )->get_data();
			$this->assertSame( array( 'enabled', 'forced', 'count', 'mcp', 'categories' ), array_keys( $data ) );
			$this->assertSame( $on, $data['enabled'] );
			$this->assertNull( $data['forced'], 'SIGMA_ABILITIES is not defined here' );
			$this->assertSame( 40, $data['count'] );
			$this->assertSame( array( 'delta', 'adapter' ), array_keys( $data['mcp'] ) );
			$this->assertIsBool( $data['mcp']['delta'] );
			$this->assertSame( array_keys( Abilities::categories() ), array_column( $data['categories'], 'slug' ) );
			$listed = array();
			foreach ( $data['categories'] as $category ) {
				$this->assertSame( array( 'slug', 'label', 'description', 'abilities' ), array_keys( $category ) );
				foreach ( $category['abilities'] as $ability ) {
					$this->assertSame( array( 'name', 'label', 'description', 'readonly', 'destructive' ), array_keys( $ability ), 'no input schemas' );
					$definition = Abilities::definitions()[ $ability['name'] ];
					$this->assertSame( $category['slug'], $definition['category'] );
					$this->assertSame( (bool) $definition['annotations']['readonly'], $ability['readonly'], $ability['name'] );
					$this->assertSame( (bool) $definition['annotations']['destructive'], $ability['destructive'], $ability['name'] );
					$listed[] = $ability['name'];
				}
			}
			$this->assertSame( array_keys( Abilities::definitions() ), $listed );
		}
		add_filter(
			'sigma_mcp_layers',
			static fn(): array => array(
				'delta'   => true,
				'adapter' => false,
			)
		);
		$this->assertSame(
			array(
				'delta'   => true,
				'adapter' => false,
			),
			$this->call( 'GET', '/admin/abilities' )->get_data()['mcp']
		);
	}
}
