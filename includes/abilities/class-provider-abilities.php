<?php
/**
 * Abilities: API providers (§21.5).
 *
 * @package TwentyOnePress\Sigma
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Abilities;

use TwentyOnePress\Sigma\AI\Providers;
use TwentyOnePress\Sigma\Services\Providers_Service;

defined( 'ABSPATH' ) || exit;

/**
 * Provider abilities: list-providers, update-provider, add-custom-provider, remove-provider,
 * test-provider, refresh-provider-models. A key is write-only: no output ever holds one.
 */
final class Provider_Abilities {

	/** An id the abilities accept: a native, a preset or custom-<n>. */
	private const ID_PATTERN = '^(anthropic|openai|google|openrouter|mistral|xai|perplexity|azure|ollama|lmstudio|custom-[1-9][0-9]{0,5})$';

	/**
	 * Definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$a        = Abilities::class;
		$id       = $a::string( __( 'Provider id: anthropic, openai, google, openrouter, mistral, xai, perplexity, azure, ollama, lmstudio, or custom-<n> (see sigma/list-providers).', 'sigma' ), array( 'pattern' => self::ID_PATTERN ) );
		$provider = $a::object(
			array(
				'id'         => $a::string( __( 'Provider id.', 'sigma' ) ),
				'kind'       => $a::string( __( 'native, preset or custom.', 'sigma' ), array( 'enum' => array( 'native', 'preset', 'custom' ) ) ),
				'label'      => $a::string( __( 'Name.', 'sigma' ) ),
				'needs_key'  => $a::boolean( __( 'Whether it needs an API key (local servers may not).', 'sigma' ) ),
				'key'        => $a::object(
					array(
						'set'    => $a::boolean( __( 'Whether a key is set.', 'sigma' ) ),
						'source' => $a::string( __( 'Where it comes from: settings, constant (wp-config.php), connectors, filter, unreadable or none.', 'sigma' ) ),
						'last4'  => $a::string( __( 'The key\'s last 4 characters, to tell keys apart.', 'sigma' ) ),
					),
					array( 'set', 'source' )
				),
				'models'     => $a::list_of( $a::object() ),
				'used_by'    => $a::list_of( $a::object(), array( 'description' => __( 'What uses it: the AI agent, with its model and whether AI answers are on.', 'sigma' ) ) ),
				'ready'      => $a::boolean( __( 'Whether it can be called now.', 'sigma' ) ),
				'configured' => $a::boolean( __( 'Whether it is set up, so the agent can pick it.', 'sigma' ) ),
				'removable'  => $a::boolean( __( 'Whether sigma/remove-provider has anything to remove (a custom one, or something saved).', 'sigma' ) ),
				'test'       => array(
					'type'        => array( 'object', 'null' ),
					'description' => __( 'The last connection test as it is set up now ({ ok, at, code }), or null.', 'sigma' ),
				),
				'connection' => $a::object( array(), array(), true ) + array( 'description' => __( 'OpenAI-compatible only: base_url, base_url_editable, api_version, deployment, test_model, name.', 'sigma' ) ),
			),
			array( 'id', 'kind', 'label', 'needs_key', 'key', 'models', 'used_by', 'ready', 'configured' )
		);
		$removed  = $a::object(
			array(
				'removed'  => $a::boolean( __( 'Whether something was removed.', 'sigma' ) ),
				'cleared'  => $a::list_of( array( 'type' => 'string' ) ),
				'provider' => $a::object(),
			),
			array( 'removed' )
		);
		$fields   = array(
			'base_url'    => $a::string( __( 'Base URL: https, or http only to this server (Ollama, LM Studio). Azure, Ollama, LM Studio and custom ones only. A new address clears the stored key unless `key` comes with it.', 'sigma' ), array( 'maxLength' => 500 ) ),
			'api_version' => $a::string( __( 'Azure only: the API version, like 2024-10-21.', 'sigma' ), array( 'maxLength' => 30 ) ),
			'deployment'  => $a::string( __( 'Azure only: the deployment name.', 'sigma' ), array( 'maxLength' => 150 ) ),
			'test_model'  => $a::string( __( 'OpenAI-compatible only: the model sigma/test-provider uses.', 'sigma' ), array( 'maxLength' => 150 ) ),
			'name'        => $a::string( __( 'Custom only: its name.', 'sigma' ), array( 'maxLength' => Providers::NAME_MAX ) ),
		);
		return array(
			'list-providers'          => array(
				'label'       => __( 'List API providers', 'sigma' ),
				'description' => __( 'Every AI provider this site can use: whether it is set up, its key status (never the key; source and last 4 characters), its models with prices, its last connection test, and what uses it. The agent picks one with sigma/update-settings (agent_provider and the model).', 'sigma' ),
				'category'    => 'sigma-ai',
				'annotations' => $a::read(),
				'output'      => $a::object( array( 'providers' => $a::list_of( $provider ) ), array( 'providers' ) ),
				'execute'     => static fn(): array => Providers_Service::list(),
			),
			'update-provider'         => array(
				'label'       => __( 'Set up an API provider', 'sigma' ),
				'description' => __( 'Save a provider\'s API key (write-only; stored encrypted, never returned) and, for an OpenAI-compatible one, its connection. Only the fields given change. A new base URL with another scheme, host or port needs the key with it (it never removes a key); to remove a key, use sigma/remove-provider. A key set in wp-config.php wins over a saved one.', 'sigma' ),
				'category'    => 'sigma-ai',
				'annotations' => $a::write( false, true ),
				'input'       => array(
					'properties' => array(
						'id'  => $id,
						'key' => $a::string(
							__( 'The API key. Write-only.', 'sigma' ),
							array(
								'minLength' => 8,
								'maxLength' => 300,
							)
						),
					) + $fields,
					'required'   => array( 'id' ),
				),
				'output'      => $provider,
				'execute'     => static fn( array $input ) => Providers_Service::save( (string) $input['id'], array_intersect_key( $input, array_flip( array_merge( array( 'key' ), Providers_Service::CONNECTION ) ) ), true ),
			),
			'add-custom-provider'     => array(
				'label'       => __( 'Add a custom API provider', 'sigma' ),
				'description' => __( 'Add any OpenAI-compatible service (a gateway, a self-hosted model) by name and base URL, with an optional key. Returns the new provider; its id is custom-<n>. Set its model with sigma/update-settings (provider_models).', 'sigma' ),
				'category'    => 'sigma-ai',
				'annotations' => $a::write( false, false ),
				'input'       => array(
					'properties' => array(
						'name'     => $fields['name'],
						'base_url' => $fields['base_url'],
						'key'      => $a::string(
							__( 'The API key, if the service needs one. Write-only.', 'sigma' ),
							array(
								'minLength' => 8,
								'maxLength' => 300,
							)
						),
					),
					'required'   => array( 'name', 'base_url' ),
				),
				'output'      => $provider,
				'execute'     => static fn( array $input ) => Providers_Service::add_custom( (string) $input['name'], (string) $input['base_url'], (string) ( $input['key'] ?? '' ) ),
			),
			'remove-provider'         => array(
				'label'       => __( 'Remove an API provider', 'sigma' ),
				'description' => __( 'Remove a provider the AI agent doesn\'t use: a custom one entirely, any other back to empty (its stored key, connection, last test and loaded models). Refused (provider_in_use) while the AI agent uses it: pick another provider first. A key in wp-config.php or WordPress Connectors stays, so that provider stays set up.', 'sigma' ),
				'category'    => 'sigma-ai',
				'annotations' => $a::write( true, true ),
				'input'       => array(
					'properties' => array( 'id' => $id ),
					'required'   => array( 'id' ),
				),
				'output'      => $removed,
				'execute'     => static fn( array $input ) => Providers_Service::remove( (string) $input['id'] ),
			),
			'test-provider'           => array(
				'label'       => __( 'Test an API provider', 'sigma' ),
				'description' => __( 'Send one tiny request (at most 16 output tokens, counted in usage) to check the key and the address. Returns ok, a code (ok, no_key, status_401, status_404, status_429, http_error, context_too_small…) and a message; the result shows on the API Providers tab. At most 10 calls a minute per provider (shared with sigma/refresh-provider-models and the screen).', 'sigma' ),
				'category'    => 'sigma-ai',
				'annotations' => $a::write( false, false ),
				'input'       => array(
					'properties' => array(
						'id'    => $id,
						'model' => $a::string( __( 'The model to test with (OpenAI-compatible: then kept as its test model).', 'sigma' ), array( 'maxLength' => 150 ) ),
					),
					'required'   => array( 'id' ),
				),
				'output'      => $a::object(
					array(
						'ok'         => $a::boolean( __( 'Whether it connected.', 'sigma' ) ),
						'code'       => $a::string( __( 'Result code.', 'sigma' ) ),
						'message'    => $a::string( __( 'What it means.', 'sigma' ) ),
						'latency_ms' => $a::integer( __( 'Round trip, in milliseconds.', 'sigma' ) ),
					),
					array( 'ok', 'code', 'message', 'latency_ms' )
				),
				'execute'     => static fn( array $input ) => Providers_Service::test( (string) $input['id'], isset( $input['model'] ) ? (string) $input['model'] : null ),
			),
			'refresh-provider-models' => array(
				'label'       => __( 'Load an API provider\'s models', 'sigma' ),
				'description' => __( 'Ask the provider for its model list (one request) and keep it, so its models can be picked. Not for Azure, whose deployments are named in the Azure portal. At most 10 calls a minute per provider, shared with sigma/test-provider.', 'sigma' ),
				'category'    => 'sigma-ai',
				'annotations' => $a::write( false, true ),
				'input'       => array(
					'properties' => array( 'id' => $id ),
					'required'   => array( 'id' ),
				),
				'output'      => $a::object( array( 'models' => $a::list_of( $a::object() ) ), array( 'models' ) ),
				'execute'     => static fn( array $input ) => Providers_Service::refresh( (string) $input['id'] ),
			),
		);
	}
}
