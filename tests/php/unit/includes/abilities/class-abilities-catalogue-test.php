<?php
/**
 * @package TwentyOnePress\Sigma\Tests
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Tests\Unit;

use Brain\Monkey\Functions;
use TwentyOnePress\Sigma\Abilities\Abilities;
use TwentyOnePress\Sigma\Settings;
use TwentyOnePress\Sigma\Tests\Support\Source;
use TwentyOnePress\Sigma\Tests\Support\Unit_Test_Case;

/**
 * §20.3 and §20.7: the ability catalogue. Every admin REST route has an ability or a stated reason;
 * every setting is exposed; every ability declares its schemas, annotations and permission.
 *
 * @covers \TwentyOnePress\Sigma\Abilities\Abilities
 */
final class Abilities_Catalogue_Test extends Unit_Test_Case {

	/**
	 * Each admin route and method => the ability that does the same, or why there is none.
	 */
	private const ROUTES = array(
		'GET /admin/settings'                          => 'sigma/get-settings',
		'POST /admin/settings'                         => 'sigma/update-settings',
		'GET /admin/conversations'                     => 'sigma/list-conversations',
		'GET /admin/conversations/{uuid}'              => 'sigma/get-conversation',
		'POST /admin/conversations/{uuid}/retry-email' => 'sigma/retry-support-email',
		'GET /admin/corpus'                            => 'sigma/get-corpus',
		'POST /admin/corpus/rebuild'                   => 'sigma/rebuild-corpus',
		'POST /admin/mail/check'                       => 'sigma/check-mail',
		'POST /admin/mail/test'                        => 'sigma/send-test-email',
		'POST /admin/stream-test'                      => 'none: the browser times a live SSE stream; an ability returns JSON (sigma/test-connection reports AI readiness instead)',
		'GET /admin/team/candidates'                   => 'sigma/list-team-candidates',
		'POST /admin/team/refresh-avatars'             => 'sigma/refresh-avatars',
		'POST /admin/cloudflare-ranges/refresh'        => 'sigma/refresh-cloudflare-ranges',
		'POST /admin/preview/ask'                      => 'sigma/ask-preview',
		'POST /admin/turnstile/test'                   => 'sigma/test-turnstile',
		'GET /admin/knowledge'                         => 'sigma/list-knowledge',
		'POST /admin/knowledge'                        => 'sigma/create-knowledge',
		'GET /admin/knowledge/titles'                  => 'sigma/list-knowledge-titles',
		'POST /admin/knowledge/bulk'                   => 'sigma/bulk-knowledge',
		'POST /admin/knowledge/import'                 => 'sigma/import-knowledge',
		'GET /admin/knowledge/{id}'                    => 'sigma/get-knowledge',
		'PUT /admin/knowledge/{id}'                    => 'sigma/update-knowledge',
		'PATCH /admin/knowledge/{id}'                  => 'sigma/update-knowledge',
		'DELETE /admin/knowledge/{id}'                 => 'sigma/delete-knowledge',
		'POST /admin/notices/{id}/dismiss'             => 'none: hides a notice on one user\'s admin screen; sigma/get-overview lists the notices',
		'GET /admin/abilities'                         => 'none: the MCP Access page\'s list; an agent reads the abilities from its MCP layer',
		'GET /admin/providers'                         => 'sigma/list-providers',
		'POST /admin/providers/custom'                 => 'sigma/add-custom-provider',
		'POST /admin/providers/{id}'                   => 'sigma/update-provider',
		'DELETE /admin/providers/{id}'                 => 'sigma/remove-provider',
		'DELETE /admin/providers/{id}/key'             => 'sigma/remove-provider',
		'POST /admin/providers/{id}/test'              => 'sigma/test-provider',
		'POST /admin/providers/{id}/models/refresh'    => 'sigma/refresh-provider-models',
	);

	/** Abilities that remove or overwrite data (§20.4 rule 4). */
	private const DESTRUCTIVE = array( 'sigma/reset-settings', 'sigma/set-secret', 'sigma/reset-instructions', 'sigma/delete-knowledge', 'sigma/bulk-knowledge', 'sigma/import-knowledge', 'sigma/delete-conversations', 'sigma/remove-provider' );

	/** Abilities a delta_assistant_view user may run (the transcript routes' cap). */
	private const VIEW = array( 'sigma/list-conversations', 'sigma/get-conversation' );

	/**
	 * Captured register_rest_route() calls.
	 *
	 * @var list<array{route: string, args: array}>
	 */
	private array $routes = array();

	protected function set_up(): void {
		parent::set_up();
		Source::load(
			'includes/class-settings.php',
			'includes/ai/class-providers.php', // Provider_Abilities reads Providers::ids(); random order must not rely on another test loading it.
			'includes/knowledge/class-knowledge-base.php',
			'includes/services/class-settings-service.php',
			'includes/services/class-knowledge-service.php',
			'includes/services/class-conversation-service.php',
			'includes/services/class-ai-service.php',
			'includes/services/class-providers-service.php',
			'includes/services/class-mail-service.php',
			'includes/services/class-team-service.php',
			'includes/services/class-status-service.php',
			'includes/abilities/class-abilities.php',
			'includes/abilities/class-overview-abilities.php',
			'includes/abilities/class-settings-abilities.php',
			'includes/abilities/class-ai-abilities.php',
			'includes/abilities/class-provider-abilities.php',
			'includes/abilities/class-knowledge-abilities.php',
			'includes/abilities/class-conversation-abilities.php',
			'includes/abilities/class-mail-abilities.php',
			'includes/abilities/class-team-abilities.php',
			'includes/abilities/class-security-abilities.php',
			'includes/rest/class-visitor-controller.php',
			'includes/rest/class-admin-controller.php',
			'includes/rest/class-knowledge-controller.php',
			'includes/rest/class-providers-controller.php',
			'includes/admin/class-notices.php'
		);
		Abilities::flush();
		$this->routes = array();
		Functions\when( 'register_rest_route' )->alias(
			function ( string $ns, string $route, array $args ): bool {
				$this->routes[] = array(
					'route' => $route,
					'args'  => $args,
				);
				return true;
			}
		);
	}

	/**
	 * "METHOD /route" for every admin route, with the path parameters named simply.
	 *
	 * @return list<string>
	 */
	private function admin_routes(): array {
		( new \TwentyOnePress\Sigma\Rest\Admin_Controller() )->register_routes();
		( new \TwentyOnePress\Sigma\Rest\Knowledge_Controller() )->register_routes();
		( new \TwentyOnePress\Sigma\Rest\Providers_Controller() )->register_routes();
		\TwentyOnePress\Sigma\Admin\Notices::routes();
		$out = array();
		foreach ( $this->routes as $route ) {
			$path    = (string) preg_replace( '/\(\?P<(\w+)>[^)]*\)/', '{$1}', $route['route'] );
			$entries = isset( $route['args']['methods'] ) ? array( $route['args'] ) : $route['args'];
			foreach ( $entries as $entry ) {
				foreach ( array_map( 'trim', explode( ',', (string) $entry['methods'] ) ) as $method ) {
					$out[] = $method . ' ' . $path;
				}
			}
		}
		return $out;
	}

	public function test_every_admin_route_has_an_ability_or_a_stated_reason(): void {
		$routes = $this->admin_routes();
		sort( $routes );
		$mapped = array_keys( self::ROUTES );
		sort( $mapped );
		$this->assertSame( $mapped, $routes, 'a new admin route needs an ability or a reason in ROUTES' );
		$abilities = Abilities::definitions();
		foreach ( self::ROUTES as $route => $ability ) {
			if ( ! str_starts_with( $ability, 'none: ' ) ) {
				$this->assertArrayHasKey( $ability, $abilities, "{$route} → {$ability} exists" );
			}
		}
	}

	public function test_the_catalogue_is_the_one_in_the_plan(): void {
		$expected = array(
			'sigma-overview'      => array( 'get-overview' ),
			'sigma-settings'      => array( 'get-settings', 'get-settings-schema', 'update-settings', 'reset-settings', 'set-secret' ),
			'sigma-ai'            => array( 'list-models', 'get-instructions', 'update-instructions', 'reset-instructions', 'test-connection', 'ask-preview', 'list-providers', 'update-provider', 'add-custom-provider', 'remove-provider', 'test-provider', 'refresh-provider-models' ),
			'sigma-knowledge'     => array( 'list-knowledge', 'get-knowledge', 'create-knowledge', 'update-knowledge', 'delete-knowledge', 'bulk-knowledge', 'import-knowledge', 'list-knowledge-titles', 'get-corpus', 'rebuild-corpus' ),
			'sigma-conversations' => array( 'list-conversations', 'get-conversation', 'find-conversations-by-email', 'retry-support-email', 'delete-conversations' ),
			'sigma-mail'          => array( 'check-mail', 'send-test-email' ),
			'sigma-team'          => array( 'list-team-candidates', 'refresh-avatars' ),
			'sigma-security'      => array( 'test-turnstile', 'refresh-cloudflare-ranges', 'get-usage' ),
		);
		$actual   = array();
		foreach ( Abilities::definitions() as $name => $definition ) {
			$actual[ $definition['category'] ][] = substr( $name, strlen( 'sigma/' ) );
		}
		$this->assertSame( $expected, $actual );
		$this->assertSame( array_keys( $expected ), array_keys( Abilities::categories() ) );
		$this->assertCount( 40, Abilities::definitions() );
	}

	public function test_every_ability_declares_schemas_annotations_and_meta(): void {
		foreach ( Abilities::definitions() as $name => $definition ) {
			$this->assertMatchesRegularExpression( '#^sigma/[a-z0-9-]+$#', $name );
			$args = Abilities::args( $name, $definition );
			$this->assertNotSame( '', $args['label'], "{$name}: label" );
			$this->assertGreaterThan( 30, strlen( $args['description'] ), "{$name}: a description an agent can act on" );

			$input = $args['input_schema'];
			$this->assertSame( 'object', $input['type'], "{$name}: input is an object" );
			$this->assertFalse( $input['additionalProperties'], "{$name}: unknown input is refused" );
			$this->assertSame( array(), $input['default'], "{$name}: no input means {}" );
			foreach ( $input['properties'] ?? array() as $prop => $schema ) {
				$this->assertArrayHasKey( 'type', $schema, "{$name}.{$prop}: type" );
				$this->assertNotSame( '', (string) ( $schema['description'] ?? '' ), "{$name}.{$prop}: description" );
			}
			foreach ( $input['required'] ?? array() as $required ) {
				$this->assertArrayHasKey( $required, $input['properties'], "{$name}: required {$required} is a property" );
			}
			$this->assertSame( 'object', $args['output_schema']['type'], "{$name}: output is an object" );

			$annotations = $args['meta']['annotations'];
			$this->assertSame( array( 'destructive', 'idempotent', 'readonly' ), self::sorted_keys( $annotations ), "{$name}: all three annotations" );
			$this->assertSame( in_array( $name, self::DESTRUCTIVE, true ), $annotations['destructive'], "{$name}: destructive is marked (§20.4)" );
			if ( $annotations['readonly'] ) {
				$this->assertFalse( $annotations['destructive'], "{$name}: read-only is never destructive" );
			}
			$this->assertTrue( $args['meta']['show_in_rest'], "{$name}: core REST can run it" );
			$this->assertTrue( $args['meta']['mcp']['public'], "{$name}: MCP layers list it" );
			$this->assertTrue( $args['meta']['public'], "{$name}: public (WordPress 7.1)" );

			$this->assertSame( in_array( $name, self::VIEW, true ) ? array( Abilities::class, 'can_view' ) : array( Abilities::class, 'can_manage' ), $args['permission_callback'], "{$name}: the route's cap" );
			$this->assertInstanceOf( \Closure::class, $args['execute_callback'] );
		}
	}

	public function test_update_settings_exposes_every_writable_setting_and_nothing_else(): void {
		$input    = Abilities::args( 'sigma/update-settings', Abilities::definitions()['sigma/update-settings'] )['input_schema'];
		$exposed  = array_keys( $input['properties']['settings']['properties'] );
		$writable = array();
		foreach ( Settings::schema() as $key => $field ) {
			if ( 'setting' === $field['kind'] && $field['writable'] ) {
				$writable[] = $key;
			}
		}
		$this->assertSame( $writable, $exposed );
		$this->assertNotContains( 'abilities_enabled', $exposed );
		foreach ( $exposed as $key ) {
			$this->assertStringEndsNotWith( '_enc', $key );
			$this->assertArrayNotHasKey( $key, Settings::SECRETS );
			$this->assertSame( Settings::json_schema( $key ), $input['properties']['settings']['properties'][ $key ] );
		}
	}

	public function test_the_kill_switch_reads_the_constant_first(): void {
		$this->assertNull( Abilities::forced(), 'no constant in the unit run' );
		$this->assertTrue( Settings::defaults()['abilities_enabled'] );
	}

	/**
	 * Sorted keys.
	 *
	 * @param array<string, mixed> $array Array.
	 * @return list<string>
	 */
	private static function sorted_keys( array $array ): array {
		$keys = array_keys( $array );
		sort( $keys );
		return $keys;
	}
}
