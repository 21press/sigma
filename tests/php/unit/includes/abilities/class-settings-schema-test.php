<?php
/**
 * @package TwentyOnePress\Sigma\Tests
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Tests\Unit;

use Brain\Monkey\Functions;
use TwentyOnePress\Sigma\Settings;
use TwentyOnePress\Sigma\Tests\Support\Source;
use TwentyOnePress\Sigma\Tests\Support\Unit_Test_Case;

/**
 * §20.2 and §20.7: Settings::schema() is the one description of every setting. These tests pin it to
 * defaults() and probe it against sanitize(), so a setting can't be added, or its rules changed,
 * without the abilities' schemas following.
 *
 * @covers \TwentyOnePress\Sigma\Settings::schema
 * @covers \TwentyOnePress\Sigma\Settings::json_schema
 */
final class Settings_Schema_Test extends Unit_Test_Case {

	protected function set_up(): void {
		parent::set_up();
		Source::load( 'includes/class-settings.php' );
		Functions\when( 'is_email' )->alias( static fn( $e ) => false !== filter_var( $e, FILTER_VALIDATE_EMAIL ) ? $e : false );
		Functions\when( 'sanitize_email' )->returnArg();
		Functions\when( 'wp_http_validate_url' )->alias( static fn( $u ) => preg_match( '#^https?://[^/]+#', (string) $u ) ? $u : false );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'wp_get_environment_type' )->justReturn( 'local' );
		Functions\when( 'is_post_type_viewable' )->justReturn( true );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'wp_attachment_is_image' )->justReturn( true );
	}

	public function test_every_stored_setting_is_described_exactly_once(): void {
		$schema   = Settings::schema();
		$defaults = Settings::defaults();
		$stored   = array_keys( array_filter( $schema, static fn( array $f ): bool => 'secret' !== $f['kind'] ) );
		sort( $stored );
		$keys = array_keys( $defaults );
		sort( $keys );
		$this->assertSame( $keys, $stored, 'every key of defaults() is in the schema as a setting or a secret\'s stored field, and nothing else' );

		foreach ( Settings::SECRETS as $name => $fields ) {
			$this->assertSame( 'secret', $schema[ $name ]['kind'], "{$name} is a secret" );
			$this->assertArrayNotHasKey( $name, $defaults, "{$name} is never stored in clear" );
			foreach ( $fields as $field ) {
				$this->assertSame( 'internal', $schema[ $field ]['kind'], "{$field} is never exposed" );
				$this->assertSame( $name, $schema[ $field ]['secret'] );
			}
		}
		$internal = array_keys( array_filter( $schema, static fn( array $f ): bool => 'internal' === $f['kind'] ) );
		foreach ( $keys as $key ) {
			if ( str_ends_with( $key, '_enc' ) || str_ends_with( $key, '_last4' ) ) {
				$this->assertContains( $key, $internal, "{$key} is internal" );
			}
		}
	}

	public function test_each_setting_has_a_section_label_type_and_its_default(): void {
		$defaults = Settings::defaults();
		foreach ( Settings::schema() as $key => $field ) {
			$this->assertContains( $field['section'], Settings::SECTIONS, "{$key}: a known section" );
			$this->assertNotSame( '', trim( (string) $field['label'] ), "{$key}: a label" );
			if ( 'setting' !== $field['kind'] ) {
				continue;
			}
			$this->assertSame( $defaults[ $key ], $field['default'], "{$key}: the default is defaults()'s" );
			$expected = array(
				'boolean' => 'boolean',
				'integer' => 'integer',
				'string'  => 'string',
				'array'   => 'array',
				'object'  => 'array', // provider_models (§21.3): a map, PHP's array.
			)[ $field['type'] ];
			$this->assertSame( $expected, gettype( $defaults[ $key ] ), "{$key}: the type matches the default" );
		}
	}

	public function test_only_abilities_enabled_is_locked_for_agents(): void {
		$locked = array();
		foreach ( Settings::schema() as $key => $field ) {
			if ( 'setting' === $field['kind'] && ! $field['writable'] ) {
				$locked[] = $key;
			}
			if ( 'setting' !== $field['kind'] ) {
				$this->assertFalse( $field['writable'], "{$key}: secrets and stored fields are never written as settings" );
			}
		}
		$this->assertSame( array( 'abilities_enabled' ), $locked );
		$this->assertTrue( Settings::defaults()['abilities_enabled'], 'agent access is on by default (§20.2)' );
	}

	public function test_enums_match_what_sanitize_accepts(): void {
		foreach ( Settings::schema() as $key => $field ) {
			if ( empty( $field['enum'] ) ) {
				continue;
			}
			foreach ( $field['enum'] as $value ) {
				$current = 'launcher_icon' === $key && 'image' === $value ? array( 'bot_avatar' => 5 ) : array();
				if ( 'mail_transport' === $key && 'smtp' === $value ) {
					$current = array(
						'smtp_host'       => 'smtp.example.org',
						'mail_from_email' => 'help@example.org',
						'smtp_auth'       => false,
					);
				}
				$result = Settings::sanitize( array( $key => $value ), $current + Settings::defaults() );
				$this->assertIsArray( $result, "{$key} accepts {$value}" );
				$this->assertSame( $value, $result[ $key ] );
			}
			$refused = Settings::sanitize( array( $key => 'zz-not-a-choice' ), Settings::defaults() );
			$this->assertInstanceOf( \WP_Error::class, $refused, "{$key} refuses a value outside its enum" );
			$this->assertSame( $key, $refused->get_error_data()['field'] );
		}
	}

	public function test_ranges_and_lengths_match_what_sanitize_accepts(): void {
		$checked = 0;
		foreach ( Settings::schema() as $key => $field ) {
			if ( 'setting' !== $field['kind'] ) {
				continue;
			}
			if ( isset( $field['minimum'], $field['maximum'] ) ) {
				foreach ( array( $field['minimum'], $field['maximum'] ) as $ok ) {
					$this->assertIsArray( Settings::sanitize( array( $key => $ok ), Settings::defaults() ), "{$key} accepts {$ok}" );
				}
				foreach ( array( $field['minimum'] - 1, $field['maximum'] + 1 ) as $bad ) {
					$this->assertInstanceOf( \WP_Error::class, Settings::sanitize( array( $key => $bad ), Settings::defaults() ), "{$key} refuses {$bad}" );
				}
				++$checked;
			}
			if ( isset( $field['maxLength'] ) ) {
				$this->assertIsArray( Settings::sanitize( array( $key => str_repeat( 'a', $field['maxLength'] ) ), Settings::defaults() ), "{$key} accepts {$field['maxLength']} characters" );
				$this->assertInstanceOf( \WP_Error::class, Settings::sanitize( array( $key => str_repeat( 'a', $field['maxLength'] + 1 ) ), Settings::defaults() ), "{$key} refuses one more" );
				++$checked;
			}
			if ( isset( $field['pattern'] ) ) {
				$this->assertIsArray( Settings::sanitize( array( $key => '#1D1D1F' ), Settings::defaults() ), "{$key} accepts a hex colour" );
				$this->assertInstanceOf( \WP_Error::class, Settings::sanitize( array( $key => 'red' ), Settings::defaults() ), "{$key} refuses a name" );
				$this->assertSame( 1 === preg_match( '/' . $field['pattern'] . '/', '' ), is_array( Settings::sanitize( array( $key => '' ), Settings::defaults() ) ), "{$key}: empty is allowed by both or neither" );
				++$checked;
			}
		}
		$this->assertGreaterThan( 20, $checked );
	}

	public function test_booleans_are_saved_as_booleans(): void {
		foreach ( Settings::schema() as $key => $field ) {
			if ( 'setting' === $field['kind'] && 'boolean' === $field['type'] ) {
				$this->assertFalse( Settings::sanitize( array( $key => false ), Settings::defaults() )[ $key ], "{$key} saves false" );
				if ( 'turnstile_enabled' !== $key ) { // Needs tested keys first (its own test).
					$this->assertTrue( Settings::sanitize( array( $key => 'true' ), Settings::defaults() )[ $key ], "{$key} saves true" );
				}
			}
		}
	}

	public function test_json_schema_carries_the_rules(): void {
		$this->assertSame(
			array(
				'type'        => 'integer',
				'description' => Settings::schema()['retention_days']['label'],
				'minimum'     => 1,
				'maximum'     => 3650,
			),
			Settings::json_schema( 'retention_days' )
		);
		$this->assertSame( array( 'right', 'left' ), Settings::json_schema( 'position' )['enum'] );
		$this->assertSame( 60, Settings::json_schema( 'greeting' )['maxLength'] );
		$this->assertSame( array( 'type' => 'integer' ), Settings::json_schema( 'team' )['items'] );
	}
}
