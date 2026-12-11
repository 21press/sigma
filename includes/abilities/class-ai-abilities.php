<?php
/**
 * Abilities: the AI agent (§20.3).
 *
 * @package TwentyOnePress\Sigma
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Abilities;

use TwentyOnePress\Sigma\Services\Ai_Service;
use TwentyOnePress\Sigma\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * AI abilities: list-models, get-instructions, update-instructions, reset-instructions,
 * test-connection, ask-preview.
 */
final class Ai_Abilities {

	/**
	 * Definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$a            = Abilities::class;
		$instructions = $a::object(
			array(
				'instructions' => $a::string( __( 'The instructions in use (the default when none are saved).', 'sigma' ) ),
				'is_default'   => $a::boolean( __( 'Whether these are the default instructions.', 'sigma' ) ),
				'default'      => $a::string( __( 'The default instructions; {bot_name}, {product} and {pricing_url} are filled in when answering.', 'sigma' ) ),
				'system_rules' => $a::string( __( 'The protected system rules, read-only.', 'sigma' ) ),
				'max'          => $a::integer( __( 'Most characters.', 'sigma' ) ),
			),
			array( 'instructions', 'is_default', 'default', 'system_rules', 'max' )
		);
		return array(
			'list-models'         => array(
				'label'       => __( 'List AI models', 'sigma' ),
				'description' => __( 'The AI providers and their models (every provider, or the one given), with the agent\'s provider and model. `configured` says whether the agent can pick a provider; set one up with sigma/update-provider. Change the agent\'s choice with sigma/update-settings: agent_provider, and anthropic_model, openai_model, google_model or provider_models { id: model }.', 'sigma' ),
				'category'    => 'sigma-ai',
				'annotations' => $a::read(),
				'input'       => array(
					'properties' => array(
						'provider' => $a::string( __( 'One provider id (see sigma/list-providers).', 'sigma' ), array( 'maxLength' => 20 ) ),
					),
				),
				'output'      => $a::object(
					array(
						'provider'  => $a::string( __( 'The agent\'s provider.', 'sigma' ) ),
						'model'     => $a::string( __( 'The agent\'s model.', 'sigma' ) ),
						'providers' => $a::list_of( $a::object() ),
					),
					array( 'provider', 'model', 'providers' )
				),
				'execute'     => static fn( array $input ) => Ai_Service::models( (string) ( $input['provider'] ?? '' ) ),
			),
			'get-instructions'    => array(
				'label'       => __( 'Get the AI instructions', 'sigma' ),
				'description' => __( 'The editable instructions, the default text and the protected system rules (read-only).', 'sigma' ),
				'category'    => 'sigma-ai',
				'annotations' => $a::read(),
				'output'      => $instructions,
				'execute'     => static fn(): array => Ai_Service::instructions(),
			),
			'update-instructions' => array(
				'label'       => __( 'Update the AI instructions', 'sigma' ),
				'description' => __( 'Save new instructions for the AI (plain text, at most 4,000 characters). Try them first with sigma/ask-preview and its `instructions` input.', 'sigma' ),
				'category'    => 'sigma-ai',
				'annotations' => $a::write( false, true ),
				'input'       => array(
					'properties' => array(
						'instructions' => $a::string( __( 'The instructions. Empty puts the default back.', 'sigma' ), array( 'maxLength' => Settings::INSTRUCTIONS_MAX ) ),
					),
					'required'   => array( 'instructions' ),
				),
				'output'      => $instructions,
				'execute'     => static fn( array $input ) => Ai_Service::update_instructions( (string) $input['instructions'] ),
			),
			'reset-instructions'  => array(
				'label'       => __( 'Reset the AI instructions', 'sigma' ),
				'description' => __( 'Put the default instructions back. The saved custom text is lost.', 'sigma' ),
				'category'    => 'sigma-ai',
				'annotations' => $a::write( true, true ),
				'output'      => $instructions,
				'execute'     => static fn() => Ai_Service::reset_instructions(),
			),
			'test-connection'     => array(
				'label'       => __( 'Check whether the AI can answer', 'sigma' ),
				'description' => __( 'Whether the AI can answer now, without calling it (no cost): ai_status is empty when ready, else ai_off, no_provider, provider_not_allowed, no_sources or no_key. Names the agent\'s provider (id and label) and model. To check a key against the provider, use sigma/test-provider; for a real answer, sigma/ask-preview.', 'sigma' ),
				'category'    => 'sigma-ai',
				'annotations' => $a::read(),
				'output'      => $a::object(
					array(
						'ready'          => $a::boolean( __( 'Whether the AI can answer now.', 'sigma' ) ),
						'ai_status'      => $a::string( __( 'Why not; empty when ready.', 'sigma' ) ),
						'provider'       => $a::string( __( 'The agent\'s provider id.', 'sigma' ) ),
						'provider_label' => $a::string( __( 'Its name.', 'sigma' ) ),
						'model'          => $a::string( __( 'Model.', 'sigma' ) ),
						'key'            => $a::secret_status_schema(),
					),
					array( 'ready', 'ai_status', 'provider', 'provider_label', 'model', 'key' )
				),
				'execute'     => static fn(): array => Ai_Service::status(),
			),
			'ask-preview'         => array(
				'label'       => __( 'Ask the Sigma AI a question (preview)', 'sigma' ),
				'description' => __( 'Ask the AI a question the way a visitor would, optionally with draft instructions, and get its answer as plain text with the links and knowledge entries it used. Costs real tokens and counts in usage, but is not saved as a conversation. 20 an hour per user.', 'sigma' ),
				'category'    => 'sigma-ai',
				'annotations' => $a::write( false, false ),
				'input'       => array(
					'properties' => array(
						'question'     => $a::string(
							__( 'The question.', 'sigma' ),
							array(
								'minLength' => 1,
								'maxLength' => Ai_Service::QUESTION_MAX,
							)
						),
						'instructions' => $a::string( __( 'Draft instructions to try instead of the saved ones.', 'sigma' ), array( 'maxLength' => Settings::INSTRUCTIONS_MAX ) ),
						'history'      => $a::list_of(
							$a::object(
								array(
									'role'    => $a::string( __( 'Who said it.', 'sigma' ), array( 'enum' => array( 'user', 'assistant' ) ) ),
									'content' => $a::string( __( 'What was said.', 'sigma' ) ),
								),
								array( 'role', 'content' )
							),
							array(
								'description' => __( 'Earlier turns, oldest first; the last 6 are used.', 'sigma' ),
								'maxItems'    => 20,
							)
						),
					),
					'required'   => array( 'question' ),
				),
				'output'      => $a::object(
					array(
						'body'              => $a::string( __( 'The answer, plain text with Markdown; never HTML to render.', 'sigma' ) ),
						'links'             => $a::list_of( $a::object() ),
						'answered'          => $a::boolean( __( 'Whether the AI answered from the docs or knowledge.', 'sigma' ) ),
						'handoff_requested' => $a::boolean( __( 'Whether the AI offered a human.', 'sigma' ) ),
						'kb'                => $a::list_of( $a::object() ),
						'meta'              => $a::object(
							array(
								'model' => $a::string( __( 'Model.', 'sigma' ) ),
								'cost'  => array(
									'type'        => 'number',
									'description' => __( 'Estimated cost, USD.', 'sigma' ),
								),
							)
						),
					),
					array( 'body', 'links', 'answered', 'handoff_requested', 'kb', 'meta' )
				),
				'execute'     => static fn( array $input ) => Ai_Service::preview( (string) $input['question'], isset( $input['instructions'] ) ? (string) $input['instructions'] : null, (array) ( $input['history'] ?? array() ) ),
			),
		);
	}
}
