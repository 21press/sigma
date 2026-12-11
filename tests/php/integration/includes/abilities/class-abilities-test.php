<?php
/**
 * @package TwentyOnePress\Sigma\Tests
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Tests\Integration;

use TwentyOnePress\Sigma\Abilities\Abilities;
use TwentyOnePress\Sigma\Conversations\Repository;
use TwentyOnePress\Sigma\Knowledge\Corpus;
use TwentyOnePress\Sigma\Knowledge\Knowledge_Base;
use TwentyOnePress\Sigma\Plugin;
use TwentyOnePress\Sigma\Settings;
use TwentyOnePress\Sigma\Tests\Support\Integration_Test_Case;

/**
 * §20.4 and §20.7: every Sigma ability run through core's /wp-abilities/v1 REST, as each role; the
 * secret-leak scan; the kill switch, the limits and delete-conversations.
 *
 * @covers \TwentyOnePress\Sigma\Abilities\Abilities
 * @covers \TwentyOnePress\Sigma\Services\Settings_Service
 * @covers \TwentyOnePress\Sigma\Services\Conversation_Service
 * @covers \TwentyOnePress\Sigma\Services\Mail_Service
 * @covers \TwentyOnePress\Sigma\Services\Ai_Service
 */
final class Abilities_Test extends Integration_Test_Case {

	/** Seeded secrets: none may ever appear in an ability's output. */
	private const SECRETS = array(
		'anthropic_key'    => 'sk-ant-LEAKCHECK-anthropic-1111',
		'openai_key'       => 'sk-oa-LEAKCHECK-openai-2222',
		'turnstile_secret' => 'LEAKCHECK-turnstile-3333',
		'smtp_password'    => 'LEAKCHECK-smtp-4444',
		'provider_key'     => 'sk-or-LEAKCHECK-provider-5555',
	);

	public function set_up(): void {
		parent::set_up();
		$this->doc( 'Snippets', '<p>Snippets runs small pieces of code. Switch on Snippets under Features.</p>' );
		$this->settings( array( 'sources' => array( 'post' ) ) );
		Corpus::build();
		$this->answer_http(
			static function ( string $url ) {
				if ( str_contains( $url, 'cloudflare.com/ips-v4' ) ) {
					return self::text( "173.245.48.0/20\n103.21.244.0/22\n" );
				}
				if ( str_contains( $url, 'cloudflare.com/ips-v6' ) ) {
					return self::text( "2400:cb00::/32\n" );
				}
				if ( str_ends_with( $url, '/v1/models' ) ) {
					return self::json( 200, array( 'data' => array( array( 'id' => 'llama-4' ) ) ) );
				}
				return new \WP_Error( 'http_blocked', 'No network in tests.' );
			}
		);
	}

	public function tear_down(): void {
		$this->reregister( true );
		parent::tear_down();
	}

	/**
	 * A plain text HTTP response.
	 *
	 * @param string $body Body.
	 */
	private static function text( string $body ): array {
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => 200,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * Run an ability through POST|GET|DELETE /wp-abilities/v1/abilities/{name}/run, with the method its
	 * annotations call for.
	 *
	 * @param string $name  Ability.
	 * @param array  $input Input.
	 */
	private function run_ability( string $name, array $input = array() ): \WP_REST_Response {
		$ability     = wp_has_ability( $name ) ? wp_get_ability( $name ) : null;
		$annotations = $ability ? $ability->get_meta()['annotations'] : array();
		$method      = 'POST';
		if ( ! empty( $annotations['readonly'] ) ) {
			$method = 'GET';
		} elseif ( ! empty( $annotations['destructive'] ) && ! empty( $annotations['idempotent'] ) ) {
			$method = 'DELETE';
		}
		$request = new \WP_REST_Request( $method, '/wp-abilities/v1/abilities/' . $name . '/run' );
		if ( 'POST' === $method ) {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( array( 'input' => (object) $input ) ) );
		} elseif ( $input ) {
			$request->set_query_params( array( 'input' => $input ) );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * A stored conversation with two messages and its per-conversation counters: [ id, uuid ].
	 *
	 * @return array{0: int, 1: string}
	 */
	private function stored_conversation(): array {
		[ $uuid ] = $this->conversation( true );
		$repo     = new Repository();
		$row      = $repo->find_by_uuid( $uuid );
		$repo->add_message( (int) $row['id'], 'visitor', 'How do I switch on snippets?' );
		$repo->add_message( (int) $row['id'], 'ai', 'Under Features.', array( 'kb' => array() ) );
		$repo->update(
			(int) $row['id'],
			array(
				'visitor_email' => 'visitor@example.org',
				'visitor_name'  => 'Vee',
			)
		);
		Repository::counter_add( 'rl:ask_hour:c:' . $uuid, HOUR_IN_SECONDS );
		Repository::counter_add( 'rl:ask_day:c:' . $uuid, DAY_IN_SECONDS );
		return array( (int) $row['id'], $uuid );
	}

	/**
	 * A valid input for each ability, with fresh fixtures.
	 *
	 * @param string $name Ability.
	 * @return array<string, mixed>
	 */
	private function input_for( string $name ): array {
		$entry = static fn(): int => (int) Knowledge_Base::create( 'Refunds', 'Refunds within 30 days.', true );
		switch ( $name ) {
			case 'sigma/get-settings':
				return array( 'section' => 'ai' );
			case 'sigma/update-settings':
				return array( 'settings' => array( 'brand_name' => 'Delta help' ) );
			case 'sigma/reset-settings':
				return array( 'keys' => array( 'brand_name' ) );
			case 'sigma/set-secret':
				return array(
					'name'  => 'openai_key',
					'value' => 'sk-test-abcdefgh-1234',
				);
			case 'sigma/update-instructions':
				return array( 'instructions' => 'Be brief.' );
			case 'sigma/ask-preview':
				return array( 'question' => 'How do I switch on snippets?' );
			case 'sigma/get-knowledge':
			case 'sigma/update-knowledge':
			case 'sigma/delete-knowledge':
				return array( 'id' => $entry() ) + ( 'sigma/update-knowledge' === $name ? array( 'status' => 'draft' ) : array() );
			case 'sigma/create-knowledge':
				return array(
					'title'   => 'Pricing',
					'content' => 'The Pro plan costs 49 USD a year.',
					'status'  => 'active',
				);
			case 'sigma/bulk-knowledge':
				return array(
					'action' => 'draft',
					'ids'    => array( $entry() ),
				);
			case 'sigma/import-knowledge':
				return array(
					'files' => array(
						array(
							'name'    => 'shipping.md',
							'content' => 'We ship worldwide.',
						),
					),
				);
			case 'sigma/get-conversation':
			case 'sigma/retry-support-email':
				return array( 'uuid' => $this->stored_conversation()[1] );
			case 'sigma/delete-conversations':
				return array( 'ids' => array( $this->stored_conversation()[0] ) );
			case 'sigma/find-conversations-by-email':
				return array( 'email' => 'visitor@example.org' );
			case 'sigma/get-usage':
				return array( 'period' => 'month' );
			case 'sigma/update-provider':
				return array(
					'id'  => 'openrouter',
					'key' => self::SECRETS['provider_key'],
				);
			case 'sigma/add-custom-provider':
				return array(
					'name'     => 'Gateway ' . wp_generate_password( 6, false ),
					'base_url' => 'https://llm.example.com/v1',
					'key'      => self::SECRETS['provider_key'],
				);
			case 'sigma/remove-provider':
				return array( 'id' => (string) \TwentyOnePress\Sigma\AI\Providers::add_custom( 'Old ' . wp_generate_password( 6, false ), 'https://old.example.com/v1' ) );
			case 'sigma/test-provider':
				return array( 'id' => 'anthropic' );
			case 'sigma/refresh-provider-models':
				return array( 'id' => 'ollama' );
			case 'sigma/list-models':
				return array( 'provider' => 'anthropic' );
			default:
				return array();
		}
	}

	/**
	 * Unregister Sigma's abilities and register them again with agent access on or off.
	 *
	 * @param bool $on Agent access.
	 */
	private function reregister( bool $on ): void {
		foreach ( array_keys( Abilities::definitions() ) as $name ) {
			if ( wp_has_ability( $name ) ) {
				wp_unregister_ability( $name );
			}
		}
		Settings::update( array( 'abilities_enabled' => $on ) );
		$GLOBALS['wp_current_filter'][] = 'wp_abilities_api_init';
		Abilities::register();
		array_pop( $GLOBALS['wp_current_filter'] );
	}

	public function test_every_ability_runs_for_an_admin_through_core_rest_and_matches_its_output_schema(): void {
		$this->assertCount( 40, Abilities::definitions() );
		foreach ( array_keys( Abilities::definitions() ) as $name ) {
			$this->assertTrue( wp_has_ability( $name ), "{$name} is registered" );
			self::clear_counters( 'rl:' );
			$response = $this->run_ability( $name, $this->input_for( $name ) );
			$this->assertSame( 200, $response->get_status(), "{$name}: " . wp_json_encode( $response->get_data() ) );
		}
	}

	public function test_remove_provider_resets_any_provider_nothing_uses_and_stays_destructive(): void {
		$this->assertTrue( wp_get_ability( 'sigma/remove-provider' )->get_meta()['annotations']['destructive'] );
		$this->assertTrue( \TwentyOnePress\Sigma\AI\Providers::save( 'lmstudio', array( 'base_url' => 'http://localhost:1234/v1' ) ) );
		$removed = $this->run_ability( 'sigma/remove-provider', array( 'id' => 'lmstudio' ) );
		$this->assertSame( 200, $removed->get_status(), (string) wp_json_encode( $removed->get_data() ) );
		$this->assertTrue( $removed->get_data()['removed'] );
		$this->assertSame( array( 'connection' ), $removed->get_data()['cleared'] );
		$this->assertFalse( $removed->get_data()['provider']['configured'] );
		$this->assertFalse( \TwentyOnePress\Sigma\AI\Providers::configured( 'lmstudio' ) );

		$this->settings( array( 'anthropic_key' => 'sk-ant-fixture-remove-0000' ) );
		$this->settings( array( 'agent_provider' => 'anthropic' ) );
		$in_use = $this->run_ability( 'sigma/remove-provider', array( 'id' => 'anthropic' ) );
		$this->assertSame( 409, $in_use->get_status() );
		$this->assertSame( 'provider_in_use', $in_use->get_data()['code'] );
		$this->assertSame( 'sk-ant-fixture-remove-0000', \TwentyOnePress\Sigma\AI\Providers::key( 'anthropic' ) );
	}

	public function test_list_models_offers_the_current_anthropic_models_with_prices(): void {
		$response = $this->run_ability( 'sigma/list-models', array( 'provider' => 'anthropic' ) );
		$this->assertSame( 200, $response->get_status() );
		$models = $response->get_data()['providers'][0]['models'];
		$this->assertSame( array( 'claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-opus-5-5', 'claude-fable-5-2' ), array_column( $models, 'id' ) );
		$this->assertSame( 'claude-haiku-5-5', array_values( array_filter( $models, static fn( array $m ): bool => ! empty( $m['default'] ) ) )[0]['id'], 'Haiku stays the default' );
		$fable = array_values( array_filter( \TwentyOnePress\Sigma\Services\Providers_Service::models( 'anthropic' ), static fn( array $m ): bool => 'claude-fable-5-2' === $m['id'] ) )[0];
		$this->assertSame( array( 'in' => 8.0, 'out' => 40.0 ), $fable['price'] );
		$this->assertSame( 'registry', $fable['price_source'] );
	}

	public function test_five_roles_get_what_their_caps_allow(): void {
		$users = array(
			'anonymous'     => 0,
			'subscriber'    => self::factory()->user->create( array( 'role' => 'subscriber' ) ),
			'author'        => self::factory()->user->create( array( 'role' => 'author' ) ),
			'editor'        => self::factory()->user->create( array( 'role' => 'editor' ) ),
			'administrator' => self::factory()->user->create( array( 'role' => 'administrator' ) ),
		);
		get_role( 'administrator' )->add_cap( Plugin::CAP_VIEW );
		$viewer = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_user_by( 'id', $viewer )->add_cap( Plugin::CAP_VIEW );
		$users['editor + delta_assistant_view'] = $viewer;

		$view_only = array( 'sigma/list-conversations', 'sigma/get-conversation' );
		foreach ( $users as $role => $user_id ) {
			foreach ( array_keys( Abilities::definitions() ) as $name ) {
				wp_set_current_user( $user_id );
				$input = $this->input_for( $name );
				self::clear_counters( 'rl:' );
				$allowed  = 'administrator' === $role || ( 'editor + delta_assistant_view' === $role && in_array( $name, $view_only, true ) );
				$response = $this->run_ability( $name, $input );
				$status   = $response->get_status();
				if ( $allowed ) {
					$this->assertSame( 200, $status, "{$role} may run {$name}: " . wp_json_encode( $response->get_data() ) );
				} else {
					$this->assertSame( 0 === $user_id ? 401 : 403, $status, "{$role} may not run {$name}" );
				}
			}
		}
	}

	public function test_no_ability_output_ever_contains_a_secret(): void {
		$stored_before = Settings::all();
		$this->settings(
			array(
				'anthropic_key'      => self::SECRETS['anthropic_key'],
				'openai_key'         => self::SECRETS['openai_key'],
				'turnstile_site_key' => '1x00000000000000000000AA',
				'turnstile_secret'   => self::SECRETS['turnstile_secret'],
				'mail_transport'     => 'smtp',
				'smtp_host'          => '127.0.0.1',
				'smtp_port'          => 9,
				'smtp_encryption'    => 'none',
				'smtp_auth'          => true,
				'smtp_username'      => 'mailer',
				'smtp_password'      => self::SECRETS['smtp_password'],
				'mail_from_email'    => 'help@example.org',
			)
		);
		$stored = get_option( Settings::OPTION );
		$this->assertNotSame( $stored_before, $stored );
		$needles = array_values( self::SECRETS );
		foreach ( array( 'smtp_password_enc', 'turnstile_secret_enc' ) as $field ) {
			$this->assertNotSame( '', $stored[ $field ], "{$field} is seeded" );
			$needles[] = $stored[ $field ];
		}
		foreach ( array( 'anthropic', 'openai' ) as $provider ) { // §21.3: the keys live in the provider store.
			$enc = \TwentyOnePress\Sigma\AI\Providers::item( $provider )['key_enc'];
			$this->assertNotSame( '', $enc, "{$provider} key_enc is seeded" );
			$needles[] = $enc;
		}
		$logged = array();
		add_action(
			'sigma_ability_executed',
			static function ( $name, $input, $result ) use ( &$logged ) {
				$logged[] = wp_json_encode( array( $name, $input, is_wp_error( $result ) ? $result->get_error_message() : $result ) );
			},
			10,
			3
		);
		$scanned = 0;
		foreach ( Abilities::definitions() as $name => $definition ) {
			if ( empty( $definition['annotations']['readonly'] ) && ! in_array( $name, array( 'sigma/update-settings', 'sigma/reset-settings', 'sigma/set-secret', 'sigma/send-test-email', 'sigma/test-turnstile', 'sigma/update-provider', 'sigma/add-custom-provider', 'sigma/test-provider', 'sigma/refresh-provider-models' ), true ) ) {
				continue;
			}
			$input = 'sigma/set-secret' === $name ? array(
				'name'  => 'anthropic_key',
				'value' => self::SECRETS['anthropic_key'],
			) : $this->input_for( $name );
			self::clear_counters( 'rl:' );
			$json = (string) wp_json_encode( $this->run_ability( $name, $input )->get_data() );
			foreach ( $needles as $needle ) {
				$this->assertStringNotContainsString( $needle, $json, "{$name} leaks a secret" );
			}
			$this->assertStringNotContainsString( 'LEAKCHECK', $json, "{$name}: no part of a secret" );
			$this->assertDoesNotMatchRegularExpression( '/"[a-z_]+_(enc|last4)"/', $json, "{$name}: no stored secret fields" );
			++$scanned;
		}
		$this->assertGreaterThan( 20, $scanned );
		$this->assertNotEmpty( $logged );
		foreach ( $logged as $entry ) {
			$this->assertStringNotContainsString( 'LEAKCHECK', $entry, 'sigma_ability_executed never carries a secret' );
		}
		$this->assertTrue( Settings::secret_status( 'anthropic_key' )['set'], 'set-secret stored the key' );
	}

	public function test_update_provider_never_removes_a_key(): void {
		$id = (string) \TwentyOnePress\Sigma\AI\Providers::add_custom( 'Lab', 'https://lab.example.com/v1', self::SECRETS['provider_key'] );
		$moved = $this->run_ability(
			'sigma/update-provider',
			array(
				'id'       => $id,
				'base_url' => 'https://elsewhere.example.net/v1',
			)
		);
		$this->assertSame( 400, $moved->get_status(), 'a new host without the key is refused' );
		$this->assertSame( 'key_required', $moved->as_error()->get_error_code() );
		$this->assertSame( 'base_url', $moved->as_error()->get_error_data()['field'] );
		$this->assertStringContainsString( 'sigma/remove-provider', $moved->as_error()->get_error_message() );
		$this->assertSame( self::SECRETS['provider_key'], \TwentyOnePress\Sigma\AI\Providers::key( $id ), 'the key stays' );
		$this->assertSame( 'https://lab.example.com/v1', \TwentyOnePress\Sigma\AI\Providers::profile( $id )['base_url'] );

		$this->assertSame( 200, $this->run_ability( 'sigma/update-provider', array( 'id' => $id, 'base_url' => 'https://lab.example.com/v2' ) )->get_status(), 'the same host is fine' );
		$this->assertSame(
			200,
			$this->run_ability(
				'sigma/update-provider',
				array(
					'id'       => $id,
					'base_url' => 'https://elsewhere.example.net/v1',
					'key'      => 'sk-new-fixture-key-0000',
				)
			)->get_status(),
			'with the key it moves'
		);
		$this->assertSame( 'sk-new-fixture-key-0000', \TwentyOnePress\Sigma\AI\Providers::key( $id ) );
	}

	public function test_update_settings_refuses_secrets_stored_fields_and_agent_access(): void {
		foreach ( array( 'anthropic_key', 'smtp_password', 'anthropic_key_enc', 'turnstile_last4', 'abilities_enabled', 'no_such_setting' ) as $key ) {
			$response = $this->run_ability( 'sigma/update-settings', array( 'settings' => array( $key => 'false' ) ) );
			$this->assertSame( 400, $response->get_status(), "{$key} is refused" );
		}
		$this->assertTrue( Settings::get( 'abilities_enabled' ), 'agent access unchanged' );
		$this->assertSame( 400, $this->run_ability( 'sigma/reset-settings', array( 'keys' => array( 'abilities_enabled' ) ) )->get_status() );

		$bad = $this->run_ability( 'sigma/update-settings', array( 'settings' => array( 'retention_days' => 0 ) ) );
		$this->assertSame( 400, $bad->get_status(), 'the schema refuses it before the service' );
		$bad = $this->run_ability( 'sigma/update-settings', array( 'settings' => array( 'support_email' => 'nope' ) ) );
		$this->assertSame( 'support_email', $bad->as_error()->get_error_data()['field'], 'the same validation as the Settings screen' );
	}

	public function test_update_settings_saves_what_the_admin_route_saves(): void {
		$patch  = array(
			'brand_name'     => 'Delta help',
			'position'       => 'left',
			'retention_days' => 30,
			'team'           => array(),
			'color_bg_dark'  => '#101010',
		);
		$result = $this->run_ability( 'sigma/update-settings', array( 'settings' => $patch ) );
		$this->assertSame( 200, $result->get_status() );
		$this->assertEqualsCanonicalizing( array( 'brand_name', 'position', 'retention_days', 'color_bg_dark' ), $result->get_data()['changed'] );
		$by_ability = Settings::all();

		delete_option( Settings::OPTION );
		Settings::flush();
		$this->settings(
			array(
				'admins_only'   => false,
				'provider'      => 'mock',
				'support_email' => 'support@example.org',
				'sources'       => array( 'post' ),
			)
		);
		$this->assertSame( 200, $this->rest( 'POST', '/admin/settings', $patch )->get_status() );
		$this->assertSame( $by_ability, Settings::all(), 'the ability and the admin route store the same' );

		$view = $this->run_ability( 'sigma/get-settings' )->get_data()['settings'];
		$this->assertSame( 'left', $view['chat_box']['position'] );
		$this->assertSame( array( 'set', 'source' ), array_keys( $view['ai']['anthropic_key'] ) );
		$this->assertTrue( $view['mcp']['abilities_enabled'] );
	}

	public function test_set_secret_sets_and_clears_and_returns_only_the_status(): void {
		$set = $this->run_ability(
			'sigma/set-secret',
			array(
				'name'  => 'openai_key',
				'value' => 'sk-test-abcdefgh-5678',
			)
		);
		$this->assertSame(
			array(
				'name'   => 'openai_key',
				'set'    => true,
				'source' => 'settings',
			),
			$set->get_data()
		);
		$this->assertSame( 'sk-test-abcdefgh-5678', Settings::api_key( 'openai' ) );
		$this->assertSame( 400, $this->run_ability( 'sigma/set-secret', array( 'name' => 'openai_key' ) )->get_status(), 'a value or clear' );
		$cleared = $this->run_ability(
			'sigma/set-secret',
			array(
				'name'  => 'openai_key',
				'clear' => true,
			)
		);
		$this->assertFalse( $cleared->get_data()['set'] );
		$this->assertSame( '', Settings::api_key( 'openai' ) );
		$this->assertSame(
			400,
			$this->run_ability(
				'sigma/set-secret',
				array(
					'name'  => 'admin_password',
					'value' => 'x',
				)
			)->get_status(),
			'only the four secrets'
		);
	}

	public function test_agent_access_off_registers_no_ability_and_the_admin_sees_the_status(): void {
		$status = $this->rest( 'GET', '/admin/settings' )->get_data()['abilities'];
		$this->assertSame(
			array(
				'enabled' => true,
				'count'   => 40,
				'forced'  => null,
			),
			$status
		);

		$this->reregister( false );
		foreach ( array_keys( Abilities::definitions() ) as $name ) {
			$this->assertFalse( wp_has_ability( $name ), "{$name} is gone" );
		}
		if ( version_compare( (string) get_bloginfo( 'version' ), '7.1', '<' ) ) {
			$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' ); // 6.9's run route notices an unknown ability; 7.1 does not.
		}
		$this->assertSame( 404, $this->run_ability( 'sigma/get-overview' )->get_status() );
		$off = $this->rest( 'POST', '/admin/settings', array( 'abilities_enabled' => false ) )->get_data()['abilities'];
		$this->assertSame( array( false, 40 ), array( $off['enabled'], $off['count'] ), 'the count stays meaningful while off' );

		$this->reregister( true );
		$this->assertTrue( wp_has_ability( 'sigma/get-overview' ) );
	}

	public function test_delete_conversations_removes_rows_messages_and_counters_through_the_repository(): void {
		[ $first, $uuid_one ] = $this->stored_conversation();
		[ $second ]           = $this->stored_conversation();
		[ $kept, $uuid_kept ] = $this->stored_conversation();

		$response = $this->run_ability( 'sigma/delete-conversations', array( 'ids' => array( $first, $second, 999999 ) ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'deleted' => array( $first, $second ),
				'missing' => array( 999999 ),
			),
			$response->get_data()
		);
		$repo = new Repository();
		$this->assertNull( $repo->find( $first ) );
		$this->assertSame( array(), $repo->messages( $first ) );
		$this->assertSame( 0, Repository::counter_get( 'rl:ask_hour:c:' . $uuid_one ), 'its counters went with it' );
		$this->assertNotNull( $repo->find( $kept ), 'others stay' );
		$this->assertSame( 1, Repository::counter_get( 'rl:ask_hour:c:' . $uuid_kept ) );

		$this->assertSame( 400, $this->run_ability( 'sigma/delete-conversations', array( 'ids' => range( 1, 101 ) ) )->get_status(), 'at most 100' );
		$this->assertSame( 400, $this->run_ability( 'sigma/delete-conversations', array( 'ids' => array() ) )->get_status(), 'at least 1' );
		$this->assertTrue( wp_get_ability( 'sigma/delete-conversations' )->get_meta()['annotations']['destructive'] );
	}

	public function test_ask_preview_answers_as_text_and_shares_the_20_an_hour_limit(): void {
		$answer = $this->run_ability( 'sigma/ask-preview', array( 'question' => 'How do I switch on snippets?' ) );
		$this->assertSame( 200, $answer->get_status() );
		$this->assertIsString( $answer->get_data()['body'] );
		$this->assertSame( 0, ( new Repository() )->list( array() )['total'], 'not stored as a conversation' );

		Repository::counter_add( 'rl:preview_admin_hour:u' . get_current_user_id(), HOUR_IN_SECONDS, 19 );
		$limited = $this->run_ability( 'sigma/ask-preview', array( 'question' => 'Again?' ) );
		$this->assertSame( 429, $limited->get_status(), 'the 21st this hour, with the admin preview counted too' );
		$this->assertSame( 429, $this->rest( 'POST', '/admin/preview/ask', array( 'question' => 'Hi' ) )->get_status(), 'one budget with Settings' );
	}

	public function test_send_test_email_goes_only_to_the_support_address_five_an_hour(): void {
		$this->assertSame( 400, $this->run_ability( 'sigma/send-test-email', array( 'to' => 'someone@example.com' ) )->get_status(), 'no recipient can be named' );
		for ( $i = 1; $i <= 5; $i++ ) {
			$sent = $this->run_ability( 'sigma/send-test-email' );
			$this->assertSame( 200, $sent->get_status(), "test email {$i}" );
			$this->assertSame( 'support@example.org', $sent->get_data()['to'] );
		}
		$this->assertSame( 'support@example.org', tests_retrieve_phpmailer_instance()->get_sent( 0 )->to[0][0] );
		$this->assertSame( 429, $this->run_ability( 'sigma/send-test-email' )->get_status(), 'the 6th this hour' );
		$this->assertSame( 429, $this->rest( 'POST', '/admin/mail/test' )->get_status(), 'the admin button shares the limit' );
	}

	public function test_knowledge_round_trip_and_limits(): void {
		$created = $this->run_ability(
			'sigma/create-knowledge',
			array(
				'title'   => 'Pricing',
				'content' => 'The Pro plan costs 49 USD a year.',
				'status'  => 'active',
			)
		)->get_data();
		$this->assertSame( 'active', $created['status'] );
		$updated = $this->run_ability(
			'sigma/update-knowledge',
			array(
				'id'      => $created['id'],
				'content' => 'The Pro plan costs 59 USD a year.',
			)
		)->get_data();
		$this->assertSame( 'The Pro plan costs 59 USD a year.', $updated['content'] );
		$this->assertSame( $updated, $this->rest( 'GET', '/admin/knowledge/' . $created['id'] )->get_data(), 'the same as the admin route' );
		$this->assertSame( 200, $this->run_ability( 'sigma/delete-knowledge', array( 'id' => $created['id'] ) )->get_status() );
		$this->assertSame( 404, $this->run_ability( 'sigma/get-knowledge', array( 'id' => $created['id'] ) )->get_status() );
		$this->assertSame(
			400,
			$this->run_ability(
				'sigma/bulk-knowledge',
				array(
					'action' => 'draft',
					'ids'    => range( 1, 501 ),
				)
			)->get_status(),
			'at most 500'
		);
		$refused = $this->run_ability(
			'sigma/import-knowledge',
			array(
				'files' => array(
					array(
						'name'    => 'tool.exe',
						'content' => 'x',
					),
				),
			)
		)->get_data();
		$this->assertSame( 'extension', $refused['results'][0]['reason'], 'the admin\'s file rules' );
		$this->assertSame( 400, $this->run_ability( 'sigma/update-instructions', array( 'instructions' => str_repeat( 'a', 4001 ) ) )->get_status(), 'the instruction cap' );
	}
}
