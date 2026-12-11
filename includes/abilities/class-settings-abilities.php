<?php
/**
 * Abilities: settings (§20.3). The schema comes from Settings::schema().
 *
 * @package TwentyOnePress\Sigma
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Abilities;

use TwentyOnePress\Sigma\Services\Settings_Service;
use TwentyOnePress\Sigma\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Settings abilities: get-settings, update-settings, get-settings-schema, reset-settings, set-secret.
 */
final class Settings_Abilities {

	/**
	 * Definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$a        = Abilities::class;
		$writable = array();
		foreach ( Settings::schema() as $key => $field ) {
			if ( 'setting' === $field['kind'] && $field['writable'] ) {
				$writable[ $key ] = Settings::json_schema( $key );
			}
		}
		$changed = $a::object(
			array(
				'changed'       => $a::list_of( array( 'type' => 'string' ), array( 'description' => __( 'Settings whose value changed.', 'sigma' ) ) ),
				'mail_warnings' => $a::list_of( array( 'type' => 'string' ), array( 'description' => __( 'Mail settings that may not work; they do not block the save.', 'sigma' ) ) ),
			),
			array( 'changed', 'mail_warnings' )
		);
		return array(
			'get-settings'        => array(
				'label'       => __( 'Get Sigma settings', 'sigma' ),
				'description' => __( 'Every Sigma setting grouped by section (chat_box, ai, human, mail, security, mcp), optionally one section. Secrets (API keys, SMTP password, Turnstile secret) show only whether they are set and where from.', 'sigma' ),
				'category'    => 'sigma-settings',
				'annotations' => $a::read(),
				'input'       => array(
					'properties' => array(
						'section' => $a::string( __( 'One section only.', 'sigma' ), array( 'enum' => Settings::SECTIONS ) ),
					),
				),
				'output'      => $a::object( array( 'settings' => $a::object() ), array( 'settings' ) ),
				'execute'     => static fn( array $input ): array => array( 'settings' => Settings_Service::agent_view( (string) ( $input['section'] ?? '' ) ) ),
			),
			'get-settings-schema' => array(
				'label'       => __( 'Get the Sigma settings schema', 'sigma' ),
				'description' => __( 'Every setting with its type, allowed values, limits, default, section and whether an agent can write it, plus the model choices and the default widget texts.', 'sigma' ),
				'category'    => 'sigma-settings',
				'annotations' => $a::read(),
				'output'      => $a::object(
					array(
						'sections' => $a::list_of( array( 'type' => 'string' ) ),
						'fields'   => $a::object(),
						'models'   => $a::object(),
					),
					array( 'sections', 'fields' )
				),
				'execute'     => static fn(): array => Settings_Service::agent_schema(),
			),
			'update-settings'     => array(
				'label'       => __( 'Update Sigma settings', 'sigma' ),
				'description' => __( 'Change some settings: pass only the ones to change in `settings`. Validated exactly like the Settings screen; a bad value changes nothing and names the field. The AI agent\'s provider is agent_provider (a provider that is set up: see sigma/list-providers), its model anthropic_model, openai_model, google_model or provider_models { id: model }. Secrets go through sigma/set-secret, provider keys through sigma/update-provider; abilities_enabled cannot be changed by an agent. Returns the changed keys and mail warnings.', 'sigma' ),
				'category'    => 'sigma-settings',
				'annotations' => $a::write( false, true ),
				'input'       => array(
					'properties' => array(
						'settings' => $a::object( $writable ) + array(
							'description'   => __( 'Settings to change, by name (see sigma/get-settings-schema).', 'sigma' ),
							'minProperties' => 1,
						),
					),
					'required'   => array( 'settings' ),
				),
				'output'      => $changed,
				'execute'     => static fn( array $input ) => Settings_Service::agent_update( (array) $input['settings'] ),
			),
			'reset-settings'      => array(
				'label'       => __( 'Reset Sigma settings', 'sigma' ),
				'description' => __( 'Put whole sections or single settings back to their defaults. Never touches secrets or agent access.', 'sigma' ),
				'category'    => 'sigma-settings',
				'annotations' => $a::write( true, true ),
				'input'       => array(
					'properties' => array(
						'sections' => $a::list_of(
							array(
								'type' => 'string',
								'enum' => Settings::SECTIONS,
							),
							array( 'description' => __( 'Sections to reset.', 'sigma' ) )
						),
						'keys'     => $a::list_of( array( 'type' => 'string' ), array( 'description' => __( 'Single settings to reset.', 'sigma' ) ) ),
					),
				),
				'output'      => $changed,
				'execute'     => static fn( array $input ) => Settings_Service::reset( array_map( 'strval', (array) ( $input['sections'] ?? array() ) ), array_map( 'strval', (array) ( $input['keys'] ?? array() ) ) ),
			),
			'set-secret'          => array(
				'label'       => __( 'Set or clear a Sigma secret', 'sigma' ),
				'description' => __( 'Set or clear a write-only secret: anthropic_key, openai_key, smtp_password or turnstile_secret. Give `value`, or `clear: true`. Fails when wp-config.php defines it. The value is stored encrypted and is never returned; only the new status is. anthropic_key and openai_key are the Anthropic and OpenAI keys of sigma/update-provider; other providers\' keys go through that ability.', 'sigma' ),
				'category'    => 'sigma-settings',
				'annotations' => $a::write( true, false ),
				'input'       => array(
					'properties' => array(
						'name'  => $a::string( __( 'Which secret.', 'sigma' ), array( 'enum' => array_keys( Settings::SECRETS ) ) ),
						'value' => $a::string( __( 'The new value.', 'sigma' ), array( 'maxLength' => 500 ) ),
						'clear' => $a::boolean( __( 'Remove the stored value.', 'sigma' ) ),
					),
					'required'   => array( 'name' ),
				),
				'output'      => $a::object(
					array(
						'name'   => $a::string( __( 'Which secret.', 'sigma' ) ),
						'set'    => $a::boolean( __( 'Whether it is set now.', 'sigma' ) ),
						'source' => $a::string( __( 'Where it comes from.', 'sigma' ) ),
					),
					array( 'name', 'set', 'source' )
				),
				'execute'     => static fn( array $input ) => Settings_Service::set_secret( (string) $input['name'], isset( $input['value'] ) ? (string) $input['value'] : null, ! empty( $input['clear'] ) ),
			),
		);
	}
}
