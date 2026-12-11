<?php
/**
 * §21.6 release gate: a 0.2.5 site keeps its connection through the upgrade, with no admin action.
 *
 * @package TwentyOnePress\Sigma\Tests
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Tests\Integration;

use TwentyOnePress\Sigma\AI\Answerer;
use TwentyOnePress\Sigma\Admin\Notices;
use TwentyOnePress\Sigma\AI\Providers;
use TwentyOnePress\Sigma\Knowledge\Corpus;
use TwentyOnePress\Sigma\Plugin;
use TwentyOnePress\Sigma\Settings;
use TwentyOnePress\Sigma\Tests\Support\Integration_Test_Case;
use TwentyOnePress\Sigma\Tests\Support\Sigma_025;

require_once dirname( __DIR__, 3 ) . '/support/class-sigma-025.php';

/**
 * Each case stores settings exactly as 0.2.5's own sanitize() saves them (its code, loaded from the
 * v0.2.5 tag), runs the migration, then checks: the agent answers with the same provider, model and
 * key (HTTP answered by the test); key_enc is byte-identical; Providers::key() equals 0.2.5's
 * Settings::api_key(); the 0.2.5 fields are untouched; a second run changes nothing; 0.2.5's code still
 * reads its key and provider (a downgrade). The constant-key cases are in the unit layer
 * (Providers_Constants_Test, separate processes: a constant can't be undefined).
 */
final class Providers_Upgrade_Test extends Integration_Test_Case {

	/** Fixture keys: made up, never real. */
	private const ANTHROPIC = 'sk-ant-fixture-0000000000-anth';
	private const OPENAI    = 'sk-fixture-openai-0000000000-opna';

	public function set_up(): void {
		parent::set_up();
		$this->doc( 'Snippets', '<p>Snippets runs small pieces of code. Switch on Snippets under Features.</p>' );
	}

	/**
	 * Store settings as 0.2.5 saved them, as a site running 0.2.5 has them, with no store yet.
	 *
	 * @param array<string, mixed> $input What the 0.2.5 admin saved.
	 * @return array<string, mixed> The stored option.
	 */
	private function as_025( array $input ): array {
		Sigma_025::load();
		$stored = \Sigma025\Settings::sanitize( $input + array(
				'sources'     => array( 'post' ),
				'admins_only' => false,
			), \Sigma025\Settings::defaults() );
		$this->assertIsArray( $stored, '0.2.5 accepts the fixture' );
		update_option( Settings::OPTION, $stored, true );
		update_option( Plugin::VERSION_OPTION, '0.2.5', true );
		delete_option( Providers::OPTION );
		Settings::flush();
		Providers::flush();
		return $stored;
	}

	/**
	 * Run the migration, then the checks every case shares.
	 *
	 * @param array<string, mixed> $before   The 0.2.5 option.
	 * @param string               $provider The provider the agent must use.
	 * @param bool                 $same_key Providers::key() must equal 0.2.5's (not for Connectors, which 0.2.5 never read).
	 * @return array<string, mixed> The store.
	 */
	private function upgrade( array $before, string $provider, bool $same_key = true ): array {
		$key_025 = array(
			'anthropic' => Sigma_025::api_key( 'anthropic' ),
			'openai'    => Sigma_025::api_key( 'openai' ),
		);
		$this->assertTrue( Providers::maybe_migrate(), 'the first request migrates' );
		$store = Providers::store();
		$this->assertIsArray( $store );
		$this->assertSame( '0.2.5', $store['migrated']['from'] );
		foreach ( Providers::LEGACY as $id ) {
			$this->assertSame( (string) ( $before[ $id . '_key_enc' ] ?? '' ), $store['items'][ $id ]['key_enc'], "{$id}: key_enc is byte-identical" );
			$this->assertSame( (string) ( $before[ $id . '_key_last4' ] ?? '' ), $store['items'][ $id ]['key_last4'] );
		}

		$after = get_option( Settings::OPTION );
		$this->assertSame( $provider, $after['agent_provider'] );
		$this->assertSame( 1, $after['choice_rev'] );
		unset( $after['agent_provider'], $after['choice_rev'] );
		$this->assertSame( $before, $after, 'the 0.2.5 fields are untouched, and nothing else was added' );

		// A second run changes nothing.
		$snapshot = array( get_option( Settings::OPTION ), get_option( Providers::OPTION ) );
		$this->assertFalse( Providers::maybe_migrate() );
		$this->assertSame( $snapshot, array( get_option( Settings::OPTION ), get_option( Providers::OPTION ) ) );

		// Downgrade: 0.2.5's code on the migrated options reads the same key and provider.
		$this->assertSame( $key_025, array( 'anthropic' => Sigma_025::api_key( 'anthropic' ), 'openai' => Sigma_025::api_key( 'openai' ) ) );
		$this->assertSame( $provider, Sigma_025::choice()['provider'] );
		$this->assertSame( Sigma_025::choice()['model'], Providers::choice()['model'], 'the same model' );
		if ( $same_key && in_array( $provider, Providers::LEGACY, true ) ) {
			$this->assertSame( $key_025[ $provider ], Providers::key( $provider ), 'Providers::key() equals 0.2.5\'s Settings::api_key()' );
		}
		return $store;
	}

	/**
	 * Ask as a visitor; HTTP is answered like the provider would.
	 */
	private function ask(): \WP_REST_Response {
		Corpus::build();
		wp_set_current_user( 0 );
		[ $uuid, $token ] = $this->conversation();
		return $this->rest( 'POST', "/conversations/{$uuid}/ask", array( 'text' => 'How do I switch on snippets?' ), array( 'X-DA-Token' => $token ) );
	}

	/**
	 * Answer Anthropic and OpenAI calls.
	 */
	private function fake_providers(): void {
		$this->answer_http(
			static function ( string $url ) {
				if ( str_contains( $url, 'count_tokens' ) ) {
					return self::json( 200, array( 'input_tokens' => 100 ) );
				}
				if ( str_contains( $url, 'anthropic.com' ) ) {
					return self::json(
						200,
						array(
							'model'       => 'claude-sonnet-5-5',
							'stop_reason' => 'end_turn',
							'content'     => array(
								array(
									'type' => 'text',
									'text' => 'Switch it on under Features.',
								),
							),
							'usage'       => array(
								'input_tokens'  => 10,
								'output_tokens' => 5,
							),
						)
					);
				}
				return self::json(
					200,
					array(
						'model'   => 'gpt-6.1-terra',
						'choices' => array(
							array(
								'finish_reason' => 'stop',
								'message'       => array( 'content' => 'Switch it on under Features.' ),
							),
						),
						'usage'   => array(
							'prompt_tokens'     => 10,
							'completion_tokens' => 5,
						),
					)
				);
			}
		);
	}

	/**
	 * The last call to a host.
	 *
	 * @param string $host Host.
	 * @return array{url: string, args: array}
	 */
	private function call_to( string $host ): array {
		$calls = array_values( array_filter( $this->http, static fn( array $r ): bool => str_contains( $r['url'], $host ) && ! str_contains( $r['url'], 'count_tokens' ) ) );
		$this->assertNotEmpty( $calls, "a call to {$host}" );
		return end( $calls );
	}

	public function test_an_anthropic_key_stored_in_settings_carries_over(): void {
		$before = $this->as_025(
			array(
				'provider'        => 'anthropic',
				'anthropic_model' => 'claude-sonnet-5-5',
				'anthropic_key'   => self::ANTHROPIC,
			)
		);
		$this->upgrade( $before, 'anthropic' );
		$this->assertSame( self::ANTHROPIC, Providers::key( 'anthropic' ) );
		$this->assertSame(
			array(
				'set'    => true,
				'source' => 'settings',
				'last4'  => 'anth',
			),
			Providers::status( 'anthropic' ),
			'API Providers shows it as Connected · ••••anth'
		);
		$this->assertSame( 'answers', Providers::used_by( 'anthropic' )[0]['use'], 'Used by: AI agent' );

		$this->fake_providers();
		$this->assertSame( 200, $this->ask()->get_status(), 'the agent answers with no admin action' );
		$call = $this->call_to( 'api.anthropic.com/v1/messages' );
		$this->assertSame( self::ANTHROPIC, $call['args']['headers']['x-api-key'] );
		$this->assertSame( 'claude-sonnet-5-5', json_decode( $call['args']['body'], true )['model'] );
	}

	public function test_an_openai_key_stored_in_settings_carries_over(): void {
		$before = $this->as_025(
			array(
				'provider'      => 'openai',
				'openai_model'  => 'gpt-6.1-terra',
				'openai_key'    => self::OPENAI,
				'anthropic_key' => self::ANTHROPIC, // A second, unused key carries over too.
			)
		);
		$this->upgrade( $before, 'openai' );
		$this->assertSame( self::ANTHROPIC, Providers::key( 'anthropic' ) );
		$this->assertSame( array(), Providers::used_by( 'anthropic' ) );

		$this->fake_providers();
		$this->assertSame( 200, $this->ask()->get_status() );
		$call = $this->call_to( 'api.openai.com' );
		$this->assertSame( 'Bearer ' . self::OPENAI, $call['args']['headers']['authorization'] );
		$this->assertSame( 'gpt-6.1-terra', json_decode( $call['args']['body'], true )['model'] );
	}

	public function test_a_key_only_in_wordpress_connectors_is_used(): void {
		if ( ! function_exists( 'wp_get_connector' ) ) {
			$this->markTestSkipped( 'WordPress Connectors arrived in 7.0.' );
		}
		update_option( 'connectors_ai_anthropic_api_key', self::ANTHROPIC );
		$before = $this->as_025( array( 'provider' => 'anthropic' ) );
		$this->upgrade( $before, 'anthropic', false );
		$this->assertSame( '', Sigma_025::api_key( 'anthropic' ), '0.2.5 had no Connectors: it never saw this key' );
		$this->assertSame( self::ANTHROPIC, Providers::key( 'anthropic' ), 'the new build reads it at request time' );
		$this->assertSame( 'connectors', Providers::status( 'anthropic' )['source'] );
		$this->assertSame( array(), array_filter( (array) get_option( Providers::OPTION )['items'], static fn( array $i ): bool => '' !== $i['key_enc'] ), 'nothing is copied into the store' );

		$this->fake_providers();
		$this->assertSame( 200, $this->ask()->get_status() );
		$this->assertSame( self::ANTHROPIC, $this->call_to( 'api.anthropic.com/v1/messages' )['args']['headers']['x-api-key'] );
	}

	public function test_a_key_only_from_the_filter_is_used(): void {
		$key = static fn( string $value, string $provider ): string => 'anthropic' === $provider ? self::ANTHROPIC : $value;
		add_filter( 'sigma_api_key', $key, 10, 2 );
		$before = $this->as_025( array( 'provider' => 'anthropic' ) );
		$this->upgrade( $before, 'anthropic' );
		$this->assertSame( self::ANTHROPIC, Sigma_025::api_key( 'anthropic' ), 'same name and arguments as 0.2.5' );
		$this->assertSame( 'filter', Providers::status( 'anthropic' )['source'] );

		$this->fake_providers();
		$this->assertSame( 200, $this->ask()->get_status() );
		$this->assertSame( self::ANTHROPIC, $this->call_to( 'api.anthropic.com/v1/messages' )['args']['headers']['x-api-key'] );
	}

	public function test_no_key_at_all_is_the_empty_state_not_a_fatal(): void {
		$before = $this->as_025( array( 'provider' => 'anthropic' ) );
		$this->upgrade( $before, 'anthropic' );
		$this->assertSame( 'no_key', Answerer::unavailable_reason() );
		$this->assertFalse( Providers::configured( 'anthropic' ) );
		$this->assertSame(
			array(),
			array_values( array_filter( Providers::ids(), array( Providers::class, 'configured' ) ) ),
			'no provider is set up: the Connection card shows the empty state'
		);
		$this->assertSame( 503, $this->ask()->get_status() );
	}

	public function test_the_mock_provider_on_a_local_site_carries_over(): void {
		$before = $this->as_025( array( 'provider' => 'mock' ) );
		$this->upgrade( $before, 'mock' );
		$this->assertSame( '', Answerer::unavailable_reason() );
		$this->assertSame( 200, $this->ask()->get_status() );
	}

	public function test_a_corrupt_key_enc_shows_unreadable_and_nothing_is_lost(): void {
		$before                        = $this->as_025( array( 'provider' => 'anthropic' ) );
		$before['anthropic_key_enc']   = base64_encode( random_bytes( 24 ) . 'not-a-box-under-these-keys' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$before['anthropic_key_last4'] = 'AbCd';
		update_option( Settings::OPTION, $before, true );
		Settings::flush();
		$this->upgrade( $before, 'anthropic' );
		$this->assertSame(
			array(
				'set'    => false,
				'source' => 'unreadable',
				'last4'  => 'AbCd',
			),
			Providers::status( 'anthropic' ),
			'"Key unreadable"'
		);
		$this->assertSame( 'no_key', Answerer::unavailable_reason() );
	}

	public function test_the_review_build_upgrades_the_same_way(): void {
		// 0.3.0's review build (da-review) has 0.2.5's fields and reports 0.3.0.
		$before = $this->as_025(
			array(
				'provider'      => 'anthropic',
				'anthropic_key' => self::ANTHROPIC,
			)
		);
		update_option( Plugin::VERSION_OPTION, '0.3.0', true );
		$this->assertTrue( Providers::maybe_migrate() );
		$this->assertSame( '0.3.0', Providers::migrated()['from'] );
		$this->assertSame( self::ANTHROPIC, Providers::key( 'anthropic' ) );
		$this->assertSame( $before['anthropic_key_enc'], Providers::item( 'anthropic' )['key_enc'] );
	}

	public function test_a_held_lock_defers_the_migration_and_reads_fall_back_to_the_0_2_5_fields(): void {
		$before = $this->as_025(
			array(
				'provider'      => 'openai',
				'openai_key'    => self::OPENAI,
				'openai_model'  => 'gpt-6.1-terra',
				'anthropic_key' => self::ANTHROPIC,
			)
		);
		$this->assertTrue( Providers::lock(), 'another request holds the lock' );
		$this->assertFalse( Providers::maybe_migrate(), 'this one waits' );
		$this->assertNull( Providers::store() );
		$this->assertSame( $before, get_option( Settings::OPTION ) );
		$this->assertSame( array( 'openai', 'gpt-6.1-terra' ), array_values( Providers::choice() ), 'meanwhile the agent reads the 0.2.5 choice' );
		$this->assertSame( self::OPENAI, Providers::key( 'openai' ), 'and the 0.2.5 key' );
		$this->assertSame( '', Answerer::unavailable_reason() );

		// A key saved meanwhile starts the store from the copied keys: the other one isn't dropped.
		$this->assertTrue( Providers::set_key( 'google', 'AIza-fixture-0000000000' ) );
		$this->assertSame( self::ANTHROPIC, Providers::key( 'anthropic' ) );
		$this->assertSame( $before['anthropic_key_enc'], Providers::item( 'anthropic' )['key_enc'] );
	}

	public function test_a_stale_lock_is_taken_over(): void {
		$this->as_025( array( 'provider' => 'anthropic' ) );
		$this->assertTrue( Providers::lock() );
		global $wpdb;
		$wpdb->update( $wpdb->options, array( 'option_value' => (string) ( time() - Providers::LOCK_TTL - 5 ) ), array( 'option_name' => Providers::LOCK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertTrue( Providers::maybe_migrate(), 'a request that died does not block the migration for ever' );
		$this->assertFalse( (bool) get_option( Providers::LOCK ), 'and the lock is let go' );
	}

	public function test_twenty_parallel_requests_get_one_lock(): void {
		global $wpdb;
		// The test's own transaction holds locks on the options table, so the 20 workers use a copy of it.
		$table = $wpdb->options . '_ptest';
		$setup = $this->connection();
		$setup->query( "DROP TABLE IF EXISTS {$table}" );
		$this->assertTrue( $setup->query( "CREATE TABLE {$table} LIKE {$wpdb->options}" ), (string) $setup->error );
		$sql   = Providers::lock_sql( $table, time() );
		$links = array();
		for ( $i = 0; $i < 20; $i++ ) {
			$link = $this->connection();
			$link->query( $sql, MYSQLI_ASYNC ); // All 20 in flight at once.
			$links[] = $link;
		}
		$won = 0;
		foreach ( $links as $link ) {
			$this->assertNotFalse( $link->reap_async_query(), (string) $link->error );
			$won += (int) $link->affected_rows;
		}
		$this->assertSame( 1, $won, 'exactly one of 20 parallel requests migrates' );
		$setup->query( "DROP TABLE {$table}" );
		foreach ( $links as $link ) {
			$link->close();
		}
		$setup->close();
	}

	public function test_after_a_downgrade_the_0_2_5_choice_and_a_changed_key_come_back(): void {
		$before = $this->as_025(
			array(
				'provider'      => 'anthropic',
				'anthropic_key' => self::ANTHROPIC,
			)
		);
		$this->upgrade( $before, 'anthropic' );
		$this->assertTrue( Providers::set_key( 'google', 'AIza-fixture-0000000000' ) ); // Added in 0.3.0.

		// Back on 0.2.5, the admin switches to OpenAI with a new key: 0.2.5's save drops the 0.3.0 fields.
		$downgraded = \Sigma025\Settings::sanitize(
			array(
				'provider'   => 'openai',
				'openai_key' => self::OPENAI,
			),
			get_option( Settings::OPTION )
		);
		$this->assertArrayNotHasKey( 'choice_rev', $downgraded );
		update_option( Settings::OPTION, $downgraded, true );
		Settings::flush();

		// Upgraded again: the 0.2.5 choice and the key it changed come back; the 0.3.0 key stays.
		$this->assertTrue( Providers::maybe_migrate() );
		$this->assertSame( 'openai', Providers::choice()['provider'] );
		$this->assertSame( self::OPENAI, Providers::key( 'openai' ) );
		$this->assertSame( self::ANTHROPIC, Providers::key( 'anthropic' ) );
		$this->assertSame( 'AIza-fixture-0000000000', Providers::key( 'google' ) );
	}

	public function test_a_fresh_site_has_nothing_to_migrate_and_no_notice(): void {
		delete_option( Settings::OPTION );
		Settings::flush();
		$this->assertFalse( Providers::maybe_migrate() );
		$this->assertNull( Providers::migrated() );
		$this->assertSame( '', Providers::choice()['provider'], 'no provider until one is set up: the empty state' );
		$this->assertSame( 'no_provider', Providers::agent_problem() );
		$this->assertTrue( Providers::set_key( 'anthropic', self::ANTHROPIC ) );
		$this->assertSame( '', Providers::migrated()['from'], 'a store made by a first key write is no upgrade' );
		$this->assertSame( 'anthropic', Providers::choice()['provider'], 'the 0.2.5 default once it has a key, as 0.2.5 did' );
	}

	/**
	 * The notice ids an administrator sees on Settings.
	 *
	 * @return list<string>
	 */
	private function settings_notices(): array {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		return array_column( Notices::for_screen( 'settings' ), 'id' );
	}

	public function test_the_moved_notice_shows_only_when_a_connection_carried_over(): void {
		// A stored key was copied.
		$this->upgrade( $this->as_025( array( 'provider' => 'anthropic', 'anthropic_key' => self::ANTHROPIC ) ), 'anthropic' );
		$this->assertTrue( Providers::migrated()['carried'] );
		$this->assertContains( 'providers-moved', $this->settings_notices() );

		// No key anywhere: nothing moved, no notice.
		$this->upgrade( $this->as_025( array( 'provider' => 'anthropic' ) ), 'anthropic' );
		$this->assertFalse( Providers::migrated()['carried'] );
		$this->assertNotContains( 'providers-moved', $this->settings_notices() );

		// The Test provider with no key (da-review): no notice.
		$this->upgrade( $this->as_025( array( 'provider' => 'mock' ) ), 'mock' );
		$this->assertFalse( Providers::migrated()['carried'] );
		$this->assertNotContains( 'providers-moved', $this->settings_notices() );

		// The agent's key resolves from outside the store (the filter; wp-config.php and Connectors the same way).
		$key = static fn( string $value, string $provider ): string => 'openai' === $provider ? self::OPENAI : $value;
		add_filter( 'sigma_api_key', $key, 10, 2 );
		$this->upgrade( $this->as_025( array( 'provider' => 'openai' ) ), 'openai' );
		remove_filter( 'sigma_api_key', $key, 10 );
		$this->assertTrue( Providers::migrated()['carried'] );
		$this->assertContains( 'providers-moved', $this->settings_notices() );
	}

	public function test_a_fresh_site_never_gets_the_moved_notice(): void {
		delete_option( Settings::OPTION );
		Settings::flush();
		$this->assertFalse( Providers::maybe_migrate() );
		$this->assertTrue( Providers::set_key( 'anthropic', self::ANTHROPIC ) );
		$this->assertFalse( Providers::migrated()['carried'] );
		$this->assertNotContains( 'providers-moved', $this->settings_notices() );
	}

	public function test_a_fresh_site_s_first_save_keeps_the_empty_state(): void {
		delete_option( Settings::OPTION );
		Settings::flush();
		$this->settings( array( 'enabled' => true ) );
		$stored = get_option( Settings::OPTION );
		$this->assertSame( '', $stored['agent_provider'], 'the first save does not pick Anthropic' );
		$this->assertSame( 1, $stored['choice_rev'] );
		$this->assertSame( '', Settings::to_public()['agent_provider'] );
		$this->assertFalse( Providers::maybe_migrate() );
		$this->assertNull( Providers::migrated(), 'no notice' );
	}

	public function test_a_fresh_site_with_a_filter_key_keeps_answering_through_its_first_save(): void {
		delete_option( Settings::OPTION );
		Settings::flush();
		add_filter( 'sigma_api_key', static fn( string $key, string $id ): string => 'anthropic' === $id ? self::ANTHROPIC : $key, 10, 2 );
		$this->assertSame( 'anthropic', Providers::choice()['provider'], '0.2.5 answered with this key and its default provider' );
		$this->settings( array( 'enabled' => true ) );
		$this->assertSame( 'anthropic', get_option( Settings::OPTION )['agent_provider'] );
	}

	public function test_a_request_with_a_stale_read_does_not_migrate_again(): void {
		$before = $this->as_025(
			array(
				'provider'      => 'anthropic',
				'anthropic_key' => self::ANTHROPIC,
			)
		);
		$this->upgrade( $before, 'anthropic' );
		$this->settings( array( 'openai_key' => self::OPENAI ) );
		$this->settings( array( 'agent_provider' => 'openai' ) );
		$this->assertSame( 'openai', Providers::choice()['provider'], 'the admin moved the agent after the upgrade' );

		// Another request read the settings before the first one migrated, and gets the lock only now.
		$fired = 0;
		add_action(
			'sigma_providers_migrated',
			static function () use ( &$fired ): void {
				++$fired;
			}
		);
		$reads = 0;
		add_filter(
			'option_' . Settings::OPTION,
			static function ( $value ) use ( &$reads, $before ) {
				return 1 === ++$reads ? $before : $value;
			}
		);
		$this->assertFalse( Providers::maybe_migrate(), 'the read under the lock sees the migration done' );
		$this->assertGreaterThanOrEqual( 2, $reads, 'it read the settings again under the lock' );
		$this->assertSame( 0, $fired, 'no second migration' );
		Settings::flush();
		$this->assertSame( 'openai', Providers::choice()['provider'], 'the newer choice stands' );
	}

	public function test_a_key_saved_while_the_lock_is_held_still_gets_the_notice(): void {
		$this->as_025(
			array(
				'provider'      => 'anthropic',
				'anthropic_key' => self::ANTHROPIC,
			)
		);
		$this->assertTrue( Providers::lock() );
		$this->assertTrue( Providers::set_key( 'google', 'AIza-fixture-0000000000' ) );
		$this->assertSame( '', Providers::migrated()['from'], 'the store started without the migration' );
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => Providers::LOCK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertTrue( Providers::maybe_migrate() );
		$this->assertSame( '0.2.5', Providers::migrated()['from'], 'so the moved notice shows' );
		$this->assertSame( self::ANTHROPIC, Providers::key( 'anthropic' ) );
		$this->assertSame( 'AIza-fixture-0000000000', Providers::key( 'google' ) );
	}

	public function test_a_rekey_is_not_mistaken_for_a_0_2_5_change_after_a_downgrade(): void {
		$before = $this->as_025(
			array(
				'provider'      => 'anthropic',
				'anthropic_key' => self::ANTHROPIC,
			)
		);
		$this->upgrade( $before, 'anthropic' );
		$this->settings( array( 'anthropic_key' => 'sk-ant-fixture-2222222222-repl' ) ); // Replaced in 0.3.0.
		Settings::rekey(); // Re-encrypts the 0.2.5 field too: same key, new bytes.

		// Downgrade to 0.2.5 without touching the key, then upgrade again.
		$downgraded = get_option( Settings::OPTION );
		unset( $downgraded['choice_rev'], $downgraded['agent_provider'] );
		update_option( Settings::OPTION, $downgraded, true );
		Settings::flush();
		$this->assertTrue( Providers::maybe_migrate() );
		$this->assertSame( 'sk-ant-fixture-2222222222-repl', Providers::key( 'anthropic' ), 'the key replaced in 0.3.0 stays' );
	}

	public function test_the_settings_route_refuses_a_provider_that_is_not_set_up(): void {
		$this->settings( array( 'anthropic_key' => self::ANTHROPIC ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$response = $this->rest( 'POST', '/admin/settings', array( 'agent_provider' => 'mistral' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'agent_provider', $response->get_data()['data']['field'] );
	}

	public function test_a_new_key_never_changes_the_0_2_5_field(): void {
		$before = $this->as_025(
			array(
				'provider'      => 'anthropic',
				'anthropic_key' => self::ANTHROPIC,
			)
		);
		$this->upgrade( $before, 'anthropic' );
		$this->settings( array( 'anthropic_key' => 'sk-ant-fixture-1111111111-newk' ) );
		$this->assertSame( 'sk-ant-fixture-1111111111-newk', Providers::key( 'anthropic' ) );
		$this->assertSame( $before['anthropic_key_enc'], get_option( Settings::OPTION )['anthropic_key_enc'], 'a downgrade finds the key it had' );
		$this->assertSame( self::ANTHROPIC, Sigma_025::api_key( 'anthropic' ) );
	}

	/**
	 * A database connection of its own.
	 */
	private function connection(): \mysqli {
		global $wpdb;
		$parsed                   = $wpdb->parse_db_host( DB_HOST );
		[ $host, $port, $socket ] = is_array( $parsed ) ? $parsed : array( DB_HOST, null, null );
		$link                     = mysqli_init();
		$link->real_connect( (string) $host, DB_USER, DB_PASSWORD, DB_NAME, $port ? (int) $port : null, $socket ? (string) $socket : null );
		return $link;
	}
}
