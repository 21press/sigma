<?php
/**
 * The provider store's rules (§21.6 unit): the key order, host pinning, for_agent() errors, per-provider
 * models, "used by" and the in-use block. The constant-key cases of the upgrade gate run in separate
 * processes (a constant can't be undefined).
 *
 * @package TwentyOnePress\Sigma\Tests
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Tests\Unit;

use Brain\Monkey\Functions;
use TwentyOnePress\Sigma\AI\Providers;
use TwentyOnePress\Sigma\Settings;
use TwentyOnePress\Sigma\Tests\Support\Source;
use TwentyOnePress\Sigma\Tests\Support\Unit_Test_Case;

/**
 * Options live in an array; the drivers are the real classes.
 */
final class Providers_Test extends Unit_Test_Case {

	/** Fixture keys: made up, never real. */
	private const ANTHROPIC = 'sk-ant-fixture-0000000000-anth';
	private const CONSTANT  = 'sk-ant-fixture-constant-000-cnst';

	/**
	 * The options table.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	protected function set_up(): void {
		parent::set_up();
		Source::load(
			'includes/class-settings.php',
			'includes/class-connectors.php',
			'includes/ai/interface-provider.php',
			'includes/ai/interface-streaming-provider.php',
			'includes/ai/class-anthropic-provider.php',
			'includes/ai/class-openai-provider.php',
			'includes/ai/class-mock-provider.php',
			'includes/ai/class-google-provider.php',
			'includes/ai/class-providers.php'
		);
		$this->options = array();
		Functions\when( 'get_option' )->alias( fn( string $name, $fallback = false ) => $this->options[ $name ] ?? $fallback );
		Functions\when( 'update_option' )->alias(
			function ( string $name, $value ): bool {
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_parse_url' )->alias( static fn( string $url, int $part = -1 ) => parse_url( $url, $part ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Settings::flush();
		Providers::flush();
	}

	/**
	 * Saved settings.
	 *
	 * @param array<string, mixed> $values Values.
	 */
	private function settings( array $values ): void {
		$this->options[ Settings::OPTION ] = $values + array( 'choice_rev' => 1 );
		Settings::flush();
	}

	/**
	 * A saved store.
	 *
	 * @param array<string, array<string, string>> $items  Items.
	 * @param list<string>                         $custom Custom ids.
	 */
	private function store( array $items, array $custom = array() ): void {
		$this->options[ Providers::OPTION ] = array(
			'rev'         => 1,
			'items'       => $items,
			'custom'      => $custom,
			'next_custom' => count( $custom ) + 1,
		);
		Providers::flush();
	}

	public function test_the_key_order_is_constant_then_stored_then_connectors_then_filter(): void {
		$this->store(
			array(
				'anthropic' => array(
					'key_enc'   => Settings::encrypt( self::ANTHROPIC ),
					'key_last4' => 'anth',
				),
			)
		);
		$this->assertSame( self::ANTHROPIC, Providers::key( 'anthropic' ), 'stored, no constant' );
		$this->assertSame( 'settings', Providers::status( 'anthropic' )['source'] );

		Functions\when( 'apply_filters' )->alias( static fn( string $hook, $value, ...$args ) => 'sigma_api_key' === $hook && '' === $value ? 'sk-from-filter-0000' : $value );
		$this->assertSame( 'sk-from-filter-0000', Providers::key( 'openai' ), 'nothing else: the filter' );
		$this->assertSame( self::ANTHROPIC, Providers::key( 'anthropic' ), 'the filter gets the stored key first' );
		$this->assertSame(
			array(
				'set'    => true,
				'source' => 'filter',
				'last4'  => '0000',
			),
			Providers::status( 'openai' )
		);
	}

	public function test_an_unreadable_stored_key_never_falls_through_to_connectors(): void {
		$this->store(
			array(
				'anthropic' => array(
					'key_enc'   => base64_encode( str_repeat( 'x', 60 ) ),
					'key_last4' => 'AbCd',
				),
			)
		); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$this->assertSame( '', Providers::key( 'anthropic' ) );
		$this->assertSame( 'unreadable', Providers::status( 'anthropic' )['source'] );
	}

	public function test_before_the_store_exists_keys_come_from_the_0_2_5_fields(): void {
		$this->options[ Settings::OPTION ] = array(
			'provider'          => 'anthropic',
			'anthropic_key_enc' => Settings::encrypt( self::ANTHROPIC ),
		);
		$this->assertNull( Providers::store() );
		$this->assertSame( self::ANTHROPIC, Providers::key( 'anthropic' ) );
		$this->assertSame( 'anthropic', Providers::choice()['provider'], 'choice_rev 0: the 0.2.5 field' );
	}

	public function test_a_pinned_constant_key_goes_only_to_its_host(): void {
		$this->assertTrue( Providers::constant_key_applies( 'res.openai.azure.com', null ), 'no pin: used, with a warning' );
		$this->assertTrue( Providers::constant_key_applies( 'res.openai.azure.com', 'RES.openai.azure.com ' ) );
		$this->assertFalse( Providers::constant_key_applies( 'evil.example', 'res.openai.azure.com' ) );
		$this->assertFalse( Providers::constant_key_applies( '', 'res.openai.azure.com' ) );
	}

	public function test_for_agent_errors_say_what_is_missing(): void {
		$this->settings( array( 'agent_provider' => '' ) );
		$this->assert_no_provider( 'no_provider', 'none chosen' );

		$this->settings( array( 'agent_provider' => 'anthropic' ) );
		$this->assert_no_provider( 'no_key', 'a native without a key' );

		$this->settings( array( 'agent_provider' => 'custom-7' ) );
		$this->assert_no_provider( 'no_provider', 'a removed custom provider' );

		$this->settings( array( 'agent_provider' => 'mock' ) );
		$this->assert_no_provider( 'provider_not_allowed', 'the test provider off a local site' );

		$this->store(
			array(
				'custom-1' => array(
					'base_url' => 'https://llm.example.com/v1',
					'name'     => 'Gateway',
				),
			),
			array( 'custom-1' )
		);
		$this->settings( array( 'agent_provider' => 'custom-1' ) );
		$this->assert_no_provider( 'no_provider', 'a compatible provider without a model' );
		$this->settings(
			array(
				'agent_provider'  => 'custom-1',
				'provider_models' => array( 'custom-1' => 'llama-4' ),
			)
		);
		if ( ! Providers::has_driver( 'custom-1' ) ) {
			$this->assert_no_provider( 'no_provider', 'set up, but no driver for it yet: never sent to Anthropic' );
			return;
		}
		$agent = Providers::for_agent();
		$this->assertIsArray( $agent );
		$this->assertSame( array( 'custom-1', 'llama-4' ), array( $agent['id'], $agent['model'] ) );
	}

	/**
	 * For_agent() refuses with a reason.
	 *
	 * @param string $reason  Expected reason.
	 * @param string $message Why.
	 */
	private function assert_no_provider( string $reason, string $message ): void {
		$error = Providers::for_agent();
		$this->assertInstanceOf( \WP_Error::class, $error, $message );
		$this->assertSame( 'no_provider', $error->get_error_code() );
		$this->assertSame( $reason, $error->get_error_data()['reason'], $message );
	}

	public function test_each_provider_has_its_own_model(): void {
		$this->settings(
			array(
				'anthropic_model' => 'claude-opus-5-5',
				'openai_model'    => 'gpt-6.2-sol',
				'google_model'    => 'gemini-3.8-flash',
				'provider_models' => array( 'openrouter' => 'meta/llama-4' ),
			)
		);
		$this->assertSame( 'claude-opus-5-5', Settings::model( 'anthropic' ) );
		$this->assertSame( 'gpt-6.2-sol', Settings::model( 'openai' ) );
		$this->assertSame( 'gemini-3.8-flash', Settings::model( 'google' ) );
		$this->assertSame( 'meta/llama-4', Settings::model( 'openrouter' ) );
		$this->assertSame( '', Settings::model( 'mistral' ), 'a compatible provider has no default model' );
		$this->assertSame( 'mock', Settings::model( 'mock' ) );

		$this->store(
			array(
				'azure' => array(
					'base_url'    => 'https://res.openai.azure.com',
					'deployment'  => 'prod-gpt',
					'api_version' => '2024-10-21',
				),
			)
		);
		$this->assertSame( 'prod-gpt', Settings::model( 'azure' ), 'Azure: the deployment when no model is set' );
	}

	public function test_used_by_names_the_agent_and_remove_is_blocked_while_it_uses_it(): void {
		$this->store(
			array(
				'anthropic' => array(
					'key_enc'   => Settings::encrypt( self::ANTHROPIC ),
					'key_last4' => 'anth',
				),
			)
		);
		$this->settings(
			array(
				'agent_provider'  => 'anthropic',
				'anthropic_model' => 'claude-sonnet-5-5',
				'ai_enabled'      => false,
			)
		);
		$this->assertSame(
			array(
				array(
					'feature' => 'agent',
					'use'     => 'answers',
					'model'   => 'claude-sonnet-5-5',
					'on'      => false,
				),
			),
			Providers::used_by( 'anthropic' )
		);
		$this->assertSame( array(), Providers::used_by( 'openai' ) );

		$blocked = Providers::remove_key( 'anthropic' );
		$this->assertInstanceOf( \WP_Error::class, $blocked, 'blocked even with AI answers off' );
		$this->assertSame( 'provider_in_use', $blocked->get_error_code() );
		$this->assertSame( 409, $blocked->get_error_data()['status'] );
		$this->assertSame( self::ANTHROPIC, Providers::key( 'anthropic' ) );

		$this->assertTrue( Providers::set_key( 'anthropic', 'sk-ant-fixture-1111111111-newk' ), 'replacing a key is always allowed' );
		$this->assertSame( 'newk', Providers::status( 'anthropic' )['last4'] );

		$this->settings( array( 'agent_provider' => 'openai' ) );
		$this->assertSame( array( 'removed' => true ), Providers::remove_key( 'anthropic' ) );
		$this->assertSame( 'none', Providers::status( 'anthropic' )['source'] );
		$this->assertSame( array( 'removed' => false ), Providers::remove_key( 'anthropic' ), 'nothing stored: nothing to remove' );
	}

	public function test_where_a_key_goes_is_scheme_host_and_port(): void {
		$this->assertSame( 'https://llm.example.com:443', Providers::url_origin( 'https://LLM.example.com/v1' ) );
		$this->assertSame( Providers::url_origin( 'https://llm.example.com/v1' ), Providers::url_origin( 'https://llm.example.com:443/v2' ) );
		$this->assertNotSame( Providers::url_origin( 'http://localhost:11434/v1' ), Providers::url_origin( 'http://localhost:1234/v1' ) );
		$this->assertSame( '', Providers::url_origin( 'not a url' ) );
		$this->assertSame( '169.254.169.254', Providers::unmapped( '::ffff:169.254.169.254' ) );
		$this->assertSame( '169.254.169.254', Providers::unmapped( '::ffff:a9fe:a9fe' ) );
		$this->assertSame( '2001:db8::1', Providers::unmapped( '2001:db8::1' ) );
		$this->assertTrue( Providers::metadata_host( '[::ffff:169.254.169.254]' ) );
		$this->assertFalse( Providers::metadata_host( '127.0.0.1' ) );
	}

	public function test_ids_and_kinds(): void {
		$this->store( array(), array( 'custom-1', 'custom-3', 'bogus' ) );
		$this->assertSame( array( 'anthropic', 'openai', 'google', 'openrouter', 'mistral', 'xai', 'perplexity', 'azure', 'ollama', 'lmstudio', 'custom-1', 'custom-3' ), Providers::ids() );
		$this->assertSame( array( 'native', 'preset', 'custom' ), array( Providers::kind( 'google' ), Providers::kind( 'azure' ), Providers::kind( 'custom-3' ) ) );
		$this->assertFalse( Providers::needs_key( 'ollama' ) );
		$this->assertTrue( Providers::needs_key( 'openrouter' ) );
		$this->assertTrue( Providers::base_url_editable( 'lmstudio' ) );
		$this->assertFalse( Providers::base_url_editable( 'mistral' ) );
		$this->assertSame( 'https://api.mistral.ai/v1', Providers::profile( 'mistral' )['base_url'] );
	}

	public function test_each_id_gets_its_own_driver(): void {
		$this->store(
			array(
				'google'   => array( 'key_enc' => Settings::encrypt( 'google-fixture-key-0000' ) ),
				'ollama'   => array( 'base_url' => 'http://localhost:11434/v1' ),
				'custom-1' => array(
					'base_url' => 'https://llm.example.com/v1',
					'name'     => 'Lab',
				),
			),
			array( 'custom-1' )
		);
		$drivers = array();
		foreach ( array( 'anthropic', 'openai', 'google', 'mistral', 'ollama', 'custom-1', 'mock' ) as $id ) {
			$client         = Providers::client( $id );
			$drivers[ $id ] = array( ( new \ReflectionClass( $client ) )->getShortName(), $client->id() );
		}
		$this->assertSame(
			array(
				'anthropic' => array( 'Anthropic_Provider', 'anthropic' ),
				'openai'    => array( 'OpenAI_Provider', 'openai' ),
				'google'    => array( 'Google_Provider', 'google' ),
				'mistral'   => array( 'OpenAI_Provider', 'mistral' ),
				'ollama'    => array( 'OpenAI_Provider', 'ollama' ),
				'custom-1'  => array( 'OpenAI_Provider', 'custom-1' ),
				'mock'      => array( 'Mock_Provider', 'mock' ),
			),
			$drivers
		);
	}

	public function test_a_keyless_preset_is_set_up_only_once_something_was_saved_for_it(): void {
		$this->store( array() );
		$this->assertFalse( Providers::configured( 'ollama' ), 'an untouched preset is not listed as set up' );
		$this->store( array( 'ollama' => array( 'base_url' => 'http://localhost:11434/v1' ) ) );
		$this->assertTrue( Providers::configured( 'ollama' ) );
		$this->assertFalse( Providers::configured( 'openrouter' ), 'a hosted preset needs its key' );
		$this->store(
			array(
				'azure' => array(
					'key_enc'  => Settings::encrypt( 'azure-fixture-key-0000' ),
					'base_url' => 'https://res.openai.azure.com',
				),
			)
		);
		$this->assertFalse( Providers::configured( 'azure' ), 'Azure needs its deployment and API version' );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_key_only_in_sigma_anthropic_key_carries_over(): void {
		define( 'SIGMA_ANTHROPIC_KEY', self::CONSTANT );
		$this->options[ Settings::OPTION ] = array( 'provider' => 'anthropic' );
		$this->assert_constant_upgrade();
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_key_only_in_the_old_delta_assistant_constant_carries_over(): void {
		define( 'DELTA_ASSISTANT_ANTHROPIC_KEY', self::CONSTANT );
		$this->options[ Settings::OPTION ] = array( 'provider' => 'anthropic' );
		$this->assert_constant_upgrade();
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_constant_wins_over_a_stored_key_and_an_azure_key_follows_its_pin(): void {
		define( 'SIGMA_ANTHROPIC_KEY', self::CONSTANT );
		define( 'SIGMA_AZURE_KEY', 'azure-constant-key-0000' );
		define( 'SIGMA_AZURE_HOST', 'res.openai.azure.com' );
		$this->store(
			array(
				'anthropic' => array(
					'key_enc'   => Settings::encrypt( self::ANTHROPIC ),
					'key_last4' => 'anth',
				),
				'azure'     => array( 'base_url' => 'https://res.openai.azure.com' ),
			)
		);
		$this->assertSame( self::CONSTANT, Providers::key( 'anthropic' ) );
		$this->assertSame( 'azure-constant-key-0000', Providers::key( 'azure' ) );
		$this->assertTrue( Providers::status( 'azure' )['host_pinned'] );
		$this->store( array( 'azure' => array( 'base_url' => 'https://evil.example' ) ) );
		$this->assertSame( '', Providers::key( 'azure' ), 'a changed address never gets the constant key' );
	}

	/**
	 * The constant case of the §21.6 gate, without WordPress: the migration, the key, the choice.
	 */
	private function assert_constant_upgrade(): void {
		$before                                   = $this->options[ Settings::OPTION ];
		$this->options['delta_assistant_version'] = '0.2.5';
		global $wpdb;
		$wpdb = new class() { // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A stand-in for the lock's queries.
			/** Options table. @var string */
			public string $options = 'wp_options';
			/**
			 * A query: one row for the lock insert and its delete.
			 *
			 * @param string $sql SQL.
			 */
			public function query( string $sql ): int {
				return 1;
			}
			/**
			 * Prepare: the query as is.
			 *
			 * @param string $sql SQL.
			 */
			public function prepare( string $sql ): string {
				return $sql;
			}
		};
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'add_option' )->alias(
			function ( string $name, $value ): bool {
				if ( isset( $this->options[ $name ] ) ) {
					return false;
				}
				$this->options[ $name ] = $value;
				return true;
			}
		);
		$this->assertTrue( Providers::maybe_migrate() );
		$this->assertSame( self::CONSTANT, Providers::key( 'anthropic' ), 'Providers::key() equals 0.2.5\'s (the constant)' );
		$this->assertSame( 'constant', Providers::status( 'anthropic' )['source'] );
		$this->assertSame( 'anthropic', Providers::choice()['provider'] );
		$this->assertSame( '', Providers::agent_problem(), 'the agent can answer' );
		$this->assertSame( '', $this->options[ Providers::OPTION ]['items']['anthropic']['key_enc'], 'nothing copied: the constant stays the source' );
		$after = $this->options[ Settings::OPTION ];
		unset( $after['agent_provider'], $after['choice_rev'] );
		$this->assertSame( $before, $after, 'the 0.2.5 fields are untouched' );
		$this->assertFalse( Providers::maybe_migrate(), 'a second run does nothing' );
	}
}
