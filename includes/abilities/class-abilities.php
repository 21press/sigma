<?php
/**
 * Sigma's WordPress abilities (§20): every feature an admin has, for AI agents, through the core
 * Abilities API. Any MCP layer (Delta's gateway, the MCP Adapter) or core's /wp-abilities/v1 REST
 * picks them up. Sigma ships no transport and no auth of its own: an agent acts as the WordPress user
 * its MCP layer signed in as, with that user's capabilities.
 *
 * @package TwentyOnePress\Sigma
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Abilities;

use TwentyOnePress\Sigma\Plugin;
use TwentyOnePress\Sigma\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Categories, registration, the kill switch and the shared schema helpers.
 */
final class Abilities {

	/** Ability namespace. */
	public const NS = 'sigma';

	/** Category slug => [ label, description ]. Filled by categories(). */
	private const CATEGORY_SLUGS = array( 'overview', 'settings', 'ai', 'knowledge', 'conversations', 'mail', 'team', 'security' );

	/** The classes that define the abilities, one per category. */
	private const PROVIDERS = array(
		Overview_Abilities::class,
		Settings_Abilities::class,
		Ai_Abilities::class,
		Provider_Abilities::class,
		Knowledge_Abilities::class,
		Conversation_Abilities::class,
		Mail_Abilities::class,
		Team_Abilities::class,
		Security_Abilities::class,
	);

	/**
	 * Request memo of definitions().
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private static ?array $definitions = null;

	/**
	 * Hook into the Abilities API (WordPress 6.9+).
	 */
	public static function hooks(): void {
		add_action( 'wp_abilities_api_categories_init', array( self::class, 'register_categories' ) );
		add_action( 'wp_abilities_api_init', array( self::class, 'register' ) );
	}

	/**
	 * Whether the abilities are on: SIGMA_ABILITIES in wp-config.php when defined, else the setting.
	 */
	public static function enabled(): bool {
		$forced = self::forced();
		return null !== $forced ? $forced : (bool) Settings::get( 'abilities_enabled' );
	}

	/**
	 * The value of SIGMA_ABILITIES when wp-config.php defines it, else null.
	 */
	public static function forced(): ?bool {
		if ( ! defined( 'SIGMA_ABILITIES' ) ) {
			return null;
		}
		return (bool) filter_var( constant( 'SIGMA_ABILITIES' ), FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Agent access for Settings → Advanced: on or off after the constant, how many abilities Sigma
	 * registers when on, and the constant's value (null when not defined).
	 *
	 * @return array{enabled: bool, count: int, forced: bool|null}
	 */
	public static function status(): array {
		return array(
			'enabled' => self::enabled(),
			'count'   => count( self::definitions() ),
			'forced'  => self::forced(),
		);
	}

	/**
	 * The MCP Access page's list (§21.10): every ability by category, with its read-only and destructive
	 * flags, whether access is on, and which MCP layer this site has. Read from definitions(), not the
	 * WordPress registry, so the list shows while access is off. No input schemas: the response stays small.
	 *
	 * @return array{enabled: bool, forced: bool|null, count: int, mcp: array{delta: bool, adapter: bool}, categories: list<array<string, mixed>>}
	 */
	public static function catalogue(): array {
		$by = array();
		foreach ( self::definitions() as $name => $definition ) {
			$annotations                              = $definition['annotations'] + array(
				'readonly'    => false,
				'destructive' => false,
			);
			$by[ (string) $definition['category'] ][] = array(
				'name'        => $name,
				'label'       => (string) $definition['label'],
				'description' => (string) $definition['description'],
				'readonly'    => (bool) $annotations['readonly'],
				'destructive' => (bool) $annotations['destructive'],
			);
		}
		$categories = array();
		foreach ( self::categories() as $slug => $category ) {
			$categories[] = array(
				'slug'        => $slug,
				'label'       => $category['label'],
				'description' => $category['description'],
				'abilities'   => $by[ $slug ] ?? array(),
			);
		}
		/**
		 * Filters which MCP layers Sigma reports as active on the MCP Access page.
		 *
		 * @since 0.3.0
		 *
		 * @param array{delta: bool, adapter: bool} $mcp delta: the Delta theme (its gateway); adapter: the MCP Adapter plugin.
		 */
		$mcp = (array) \TwentyOnePress\Sigma\Hooks::filter(
			'mcp_layers',
			array(
				'delta'   => defined( 'P21_DELTA_VERSION' ),
				'adapter' => class_exists( '\WP\MCP\Core\McpAdapter' ),
			)
		);
		return array(
			'enabled'    => self::enabled(),
			'forced'     => self::forced(),
			'count'      => count( self::definitions() ),
			'mcp'        => array(
				'delta'   => ! empty( $mcp['delta'] ),
				'adapter' => ! empty( $mcp['adapter'] ),
			),
			'categories' => $categories,
		);
	}

	/**
	 * The categories (§20.2).
	 *
	 * @return array<string, array{label: string, description: string}>
	 */
	public static function categories(): array {
		$labels = array(
			'overview'      => array( __( 'Sigma: overview', 'sigma' ), __( 'Start here: the state of the Sigma help desk and what an agent can do.', 'sigma' ) ),
			'settings'      => array( __( 'Sigma: settings', 'sigma' ), __( 'Read and change every Sigma setting; set write-only secrets.', 'sigma' ) ),
			'ai'            => array( __( 'Sigma: AI agent', 'sigma' ), __( 'API providers, models, instructions, status and a preview of the AI help desk.', 'sigma' ) ),
			'knowledge'     => array( __( 'Sigma: knowledge base', 'sigma' ), __( 'Knowledge entries the AI answers from, and the corpus of docs.', 'sigma' ) ),
			'conversations' => array( __( 'Sigma: conversations', 'sigma' ), __( 'Visitor conversations: read, find by email, retry handoff emails, delete.', 'sigma' ) ),
			'mail'          => array( __( 'Sigma: mail', 'sigma' ), __( 'Check the mail connection and send a test email to the support address.', 'sigma' ) ),
			'team'          => array( __( 'Sigma: team', 'sigma' ), __( 'Who can be on the support team, and their avatars.', 'sigma' ) ),
			'security'      => array( __( 'Sigma: security and usage', 'sigma' ), __( 'Cloudflare Turnstile, Cloudflare IP ranges and AI usage.', 'sigma' ) ),
		);
		$out    = array();
		foreach ( self::CATEGORY_SLUGS as $slug ) {
			$out[ self::NS . '-' . $slug ] = array(
				'label'       => $labels[ $slug ][0],
				'description' => $labels[ $slug ][1],
			);
		}
		return $out;
	}

	/**
	 * Register the categories, unless agent access is off.
	 */
	public static function register_categories(): void {
		if ( ! self::enabled() || ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		foreach ( self::categories() as $slug => $category ) {
			wp_register_ability_category( $slug, $category );
		}
	}

	/**
	 * Register every ability, unless agent access is off (then none exists for any caller).
	 */
	public static function register(): void {
		if ( ! self::enabled() || ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		foreach ( self::definitions() as $name => $definition ) {
			wp_register_ability( $name, self::args( $name, $definition ) );
		}
	}

	/**
	 * Every ability, by full name, as the category classes define it.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		if ( null === self::$definitions ) {
			$all = array();
			foreach ( self::PROVIDERS as $provider ) {
				foreach ( $provider::definitions() as $short => $definition ) {
					$all[ self::NS . '/' . $short ] = $definition;
				}
			}
			self::$definitions = $all;
		}
		return self::$definitions;
	}

	/**
	 * Forget the memo (tests switch languages and settings).
	 */
	public static function flush(): void {
		self::$definitions = null;
	}

	/**
	 * What an agent can do next, for sigma/get-overview: per category, the abilities in it.
	 *
	 * @return list<array{category: string, abilities: list<string>}>
	 */
	public static function guide(): array {
		$by = array();
		foreach ( self::definitions() as $name => $definition ) {
			if ( self::NS . '/get-overview' !== $name ) {
				$by[ (string) $definition['category'] ][] = $name;
			}
		}
		$out = array();
		foreach ( $by as $category => $names ) {
			$out[] = array(
				'category'  => $category,
				'abilities' => $names,
			);
		}
		return $out;
	}

	/**
	 * The arguments of wp_register_ability() for one definition.
	 *
	 * @param string               $name       Full name.
	 * @param array<string, mixed> $definition Definition.
	 * @return array<string, mixed>
	 */
	public static function args( string $name, array $definition ): array {
		$annotations = $definition['annotations'] + array(
			'readonly'    => false,
			'destructive' => false,
			'idempotent'  => false,
		);
		$input       = $definition['input'] ?? array();
		return array(
			'label'               => $definition['label'],
			'description'         => $definition['description'],
			'category'            => $definition['category'],
			'input_schema'        => self::object( $input['properties'] ?? array(), $input['required'] ?? array(), $input['open'] ?? false ) + array( 'default' => array() ),
			'output_schema'       => $definition['output'],
			'execute_callback'    => self::executor( $name, $definition['execute'] ),
			'permission_callback' => 'view' === ( $definition['permission'] ?? 'manage' ) ? array( self::class, 'can_view' ) : array( self::class, 'can_manage' ),
			'meta'                => array(
				'annotations'  => $annotations,
				'show_in_rest' => true, // Core's /wp-abilities/v1 can run it (§20.1).
				'public'       => true, // WordPress 7.1+: meant for REST, MCP and agents.
				'mcp'          => array(
					'public' => true, // Delta's gateway and the MCP Adapter list it (§20.1).
					'type'   => 'tool',
				),
			),
		);
	}

	/**
	 * The execute callback: run the ability, then fire `sigma_ability_executed` (§20.3) for a future
	 * audit log. A secret value never reaches the action.
	 *
	 * @param string   $name     Full name.
	 * @param callable $callback fn( array $input ): mixed.
	 */
	private static function executor( string $name, callable $callback ): \Closure {
		return static function ( $input = null ) use ( $name, $callback ) {
			$input  = is_array( $input ) ? $input : array();
			$result = $callback( $input );
			$logged = self::redact( $input );
			if ( array_key_exists( 'value', $logged ) && self::NS . '/set-secret' === $name ) {
				$logged['value'] = '[redacted]';
			}
			/**
			 * Fires after a Sigma ability ran, successfully or not.
			 *
			 * @since 0.3.0
			 *
			 * @param string          $name    Ability name, like sigma/update-settings.
			 * @param array           $input   Input (secret values redacted).
			 * @param mixed|\WP_Error $result  Result.
			 * @param int             $user_id The WordPress user the agent acts as.
			 */
			do_action( 'sigma_ability_executed', $name, $logged, $result, get_current_user_id() );
			return $result;
		};
	}

	/**
	 * The input with every `key` (an API key, at any depth) replaced by "[redacted]" (§21.5).
	 *
	 * @param array<mixed> $input Input.
	 * @return array<mixed>
	 */
	public static function redact( array $input ): array {
		foreach ( $input as $field => $value ) {
			if ( 'key' === $field && null !== $value && '' !== $value ) {
				$input[ $field ] = '[redacted]';
			} elseif ( is_array( $value ) ) {
				$input[ $field ] = self::redact( $value );
			}
		}
		return $input;
	}

	/**
	 * Manage Sigma: the cap of the admin routes.
	 */
	public static function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Read transcripts: the cap of the conversation routes.
	 */
	public static function can_view(): bool {
		return current_user_can( Plugin::CAP_VIEW ) || current_user_can( 'manage_options' );
	}

	// ----- JSON Schema helpers for the category classes. -----

	/**
	 * An object schema.
	 *
	 * @param array<string, array<string, mixed>> $properties Properties.
	 * @param string[]                            $required   Required properties.
	 * @param bool                                $open       Allow other properties.
	 * @return array<string, mixed>
	 */
	public static function object( array $properties = array(), array $required = array(), bool $open = true ): array {
		$schema = array( 'type' => 'object' );
		if ( $properties ) {
			$schema['properties'] = $properties;
		}
		if ( $required ) {
			$schema['required'] = $required;
		}
		if ( ! $open ) {
			$schema['additionalProperties'] = false;
		}
		return $schema;
	}

	/**
	 * A string schema.
	 *
	 * @param string               $description Description.
	 * @param array<string, mixed> $rules       More rules.
	 * @return array<string, mixed>
	 */
	public static function string( string $description, array $rules = array() ): array {
		return array(
			'type'        => 'string',
			'description' => $description,
		) + $rules;
	}

	/**
	 * An integer schema.
	 *
	 * @param string               $description Description.
	 * @param array<string, mixed> $rules       More rules.
	 * @return array<string, mixed>
	 */
	public static function integer( string $description, array $rules = array() ): array {
		return array(
			'type'        => 'integer',
			'description' => $description,
		) + $rules;
	}

	/**
	 * A boolean schema.
	 *
	 * @param string               $description Description.
	 * @param array<string, mixed> $rules       More rules.
	 * @return array<string, mixed>
	 */
	public static function boolean( string $description, array $rules = array() ): array {
		return array(
			'type'        => 'boolean',
			'description' => $description,
		) + $rules;
	}

	/**
	 * An array schema.
	 *
	 * @param array<string, mixed> $items Item schema.
	 * @param array<string, mixed> $rules More rules.
	 * @return array<string, mixed>
	 */
	public static function list_of( array $items, array $rules = array() ): array {
		return array(
			'type'  => 'array',
			'items' => $items,
		) + $rules;
	}

	/**
	 * Paging input: page and per_page.
	 *
	 * @param int $max     Largest per_page.
	 * @param int $fallback Default per_page.
	 * @return array<string, array<string, mixed>>
	 */
	public static function paging( int $max, int $fallback ): array {
		return array(
			'page'     => self::integer(
				__( 'Page, from 1.', 'sigma' ),
				array(
					'minimum' => 1,
					'default' => 1,
				)
			),
			'per_page' => self::integer(
				/* translators: %d: maximum. */
				sprintf( __( 'Items per page, at most %d.', 'sigma' ), $max ),
				array(
					'minimum' => 1,
					'maximum' => $max,
					'default' => $fallback,
				)
			),
		);
	}

	/**
	 * A secret's status: set or not and where from, never the value.
	 *
	 * @return array<string, mixed>
	 */
	public static function secret_status_schema(): array {
		return self::object(
			array(
				'set'    => self::boolean( __( 'Whether the secret is set.', 'sigma' ) ),
				'source' => self::string( __( 'Where it comes from.', 'sigma' ), array( 'enum' => array( 'none', 'settings', 'constant', 'connectors', 'filter', 'unreadable' ) ) ),
			),
			array( 'set', 'source' )
		);
	}

	/**
	 * Annotations of a read-only ability.
	 *
	 * @return array{readonly: bool, destructive: bool, idempotent: bool}
	 */
	public static function read(): array {
		return array(
			'readonly'    => true,
			'destructive' => false,
			'idempotent'  => true,
		);
	}

	/**
	 * Annotations of a writing ability.
	 *
	 * @param bool $destructive May remove or overwrite data.
	 * @param bool $idempotent  Repeating it has no further effect.
	 * @return array{readonly: bool, destructive: bool, idempotent: bool}
	 */
	public static function write( bool $destructive, bool $idempotent ): array {
		return array(
			'readonly'    => false,
			'destructive' => $destructive,
			'idempotent'  => $idempotent,
		);
	}
}
