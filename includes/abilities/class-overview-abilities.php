<?php
/**
 * Abilities: overview (§20.3).
 *
 * @package TwentyOnePress\Sigma
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Abilities;

use TwentyOnePress\Sigma\Services\Status_Service;

defined( 'ABSPATH' ) || exit;

/**
 * The overview ability: sigma/get-overview.
 */
final class Overview_Abilities {

	/**
	 * Definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$a = Abilities::class;
		return array(
			'get-overview' => array(
				'label'       => __( 'Get the Sigma overview', 'sigma' ),
				'description' => __( 'Start here. The state of the Sigma help desk: version, whether the chat box and AI are on, provider and model, API key status (never the key), mail and Turnstile health, warnings and admin notices, knowledge counts, this month\'s AI usage, and the other Sigma abilities by category.', 'sigma' ),
				'category'    => 'sigma-overview',
				'annotations' => $a::read(),
				'output'      => $a::object(
					array(
						'plugin'     => $a::object( array( 'version' => $a::string( __( 'Sigma version.', 'sigma' ) ) ) ),
						'chat_box'   => $a::object( array( 'enabled' => $a::boolean( __( 'Whether visitors see the chat box.', 'sigma' ) ) ) ),
						'ai'         => $a::object(
							array(
								'ready'          => $a::boolean( __( 'Whether the AI can answer now.', 'sigma' ) ),
								'ai_status'      => $a::string( __( 'Why it cannot answer: ai_off, no_provider, provider_not_allowed, no_sources, no_key; empty when ready.', 'sigma' ) ),
								'provider'       => $a::string( __( 'The agent\'s provider id.', 'sigma' ) ),
								'provider_label' => $a::string( __( 'Its name.', 'sigma' ) ),
								'key'            => $a::secret_status_schema(),
							)
						),
						'mail'       => $a::object(),
						'turnstile'  => $a::object(),
						'knowledge'  => $a::object(),
						'usage'      => $a::object(),
						'notices'    => $a::list_of( $a::object() ),
						'warnings'   => $a::list_of( array( 'type' => 'string' ) ),
						'abilities'  => $a::object(),
						'next_steps' => $a::list_of( $a::object() ),
					),
					array( 'plugin', 'chat_box', 'ai', 'mail', 'knowledge', 'usage', 'next_steps' )
				),
				'execute'     => static fn(): array => Status_Service::overview(),
			),
		);
	}
}
