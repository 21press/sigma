<?php
/**
 * The AI: models, instructions, status and the preview, one service for the admin REST and the
 * abilities (§20.2).
 *
 * @package TwentyOnePress\Sigma
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Services;

use TwentyOnePress\Sigma\AI\Answerer;
use TwentyOnePress\Sigma\AI\Providers;
use TwentyOnePress\Sigma\Conversations\Repository;
use TwentyOnePress\Sigma\Security\Rate_Limiter;
use TwentyOnePress\Sigma\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Model output stays text: every answer is returned as a string, never as HTML (§20.4).
 */
final class Ai_Service {

	/** Longest preview question, in characters. */
	public const QUESTION_MAX = 2000;

	/**
	 * Providers and their models, with the agent's provider and model (§21.5): every provider, or one.
	 * `configured` says whether the agent can pick it; `model` is the agent's model for it.
	 *
	 * @param string $id One provider id, or '' for all.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function models( string $id = '' ) {
		$ids = Providers::ids();
		if ( Settings::provider_allowed( 'mock' ) ) {
			$ids[] = 'mock';
		}
		if ( '' !== $id ) {
			if ( ! in_array( $id, $ids, true ) ) {
				return Providers::unknown();
			}
			$ids = array( $id );
		}
		$providers = array();
		foreach ( $ids as $provider ) {
			$providers[] = array(
				'id'         => $provider,
				'label'      => Providers::label( $provider ),
				'configured' => Providers::configured( $provider ),
				'model'      => Settings::model( $provider ),
				'models'     => 'mock' === $provider ? array() : array_map(
					static fn( array $m ): array => array_intersect_key( $m, array_flip( array( 'id', 'label', 'default' ) ) ),
					Providers_Service::models( $provider )
				),
			);
		}
		$choice = Providers::choice();
		return array(
			'provider'  => $choice['provider'],
			'model'     => $choice['model'],
			'providers' => $providers,
		);
	}

	/**
	 * The editable instructions, the default and the protected system rules (read-only).
	 *
	 * @return array{instructions: string, is_default: bool, default: string, system_rules: string, max: int}
	 */
	public static function instructions(): array {
		$saved = (string) Settings::get( 'instructions' );
		return array(
			'instructions' => '' !== $saved ? $saved : Settings::default_instructions(),
			'is_default'   => '' === $saved,
			'default'      => Settings::default_instructions(),
			'system_rules' => Answerer::system_rules( 'whole' ),
			'max'          => Settings::INSTRUCTIONS_MAX,
		);
	}

	/**
	 * Save the instructions: same 4,000-character cap and cleaning as Settings.
	 *
	 * @param string $text Instructions ('' or the default text puts the default back).
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_instructions( string $text ) {
		$saved = Settings_Service::save( array( 'instructions' => $text ) );
		return is_wp_error( $saved ) ? $saved : self::instructions();
	}

	/**
	 * Put the default instructions back.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function reset_instructions() {
		return self::update_instructions( '' );
	}

	/**
	 * Whether the AI can answer now, without calling it (no tokens).
	 *
	 * @return array{ready: bool, ai_status: string, provider: string, provider_label: string, model: string, key: array{set: bool, source: string}}
	 */
	public static function status(): array {
		$choice = Providers::choice(); // §21.5: the agent's provider.
		$reason = Answerer::unavailable_reason();
		$key    = Providers::exists( $choice['provider'] ) ? Providers::status( $choice['provider'] ) : array(
			'set'    => false,
			'source' => 'none',
		);
		return array(
			'ready'          => '' === $reason,
			'ai_status'      => $reason,
			'provider'       => $choice['provider'],
			'provider_label' => '' !== $choice['provider'] ? Providers::label( $choice['provider'] ) : '',
			'model'          => $choice['model'],
			// The mock provider needs no key: not set, and `ready` says it can answer. Never the last 4 here.
			'key'            => array(
				'set'    => (bool) $key['set'],
				'source' => (string) $key['source'],
			),
		);
	}

	/**
	 * Ask the bot a question, optionally with draft instructions (§7.7). Real tokens, counted in
	 * usage; nothing is stored as a conversation. 20 an hour per user, shared with Settings' preview.
	 *
	 * @param string      $question     Question.
	 * @param string|null $instructions Draft instructions, or null for the saved ones.
	 * @param array       $history      Earlier turns: [{ role: user|assistant, content }], last 6 used.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview( string $question, ?string $instructions, array $history ) {
		$question = trim( $question );
		if ( '' === $question || mb_strlen( $question ) > self::QUESTION_MAX ) {
			return new \WP_Error(
				'invalid_setting',
				__( 'Ask a question of up to 2,000 characters.', 'sigma' ),
				array(
					'status' => 400,
					'field'  => 'question',
				)
			);
		}
		if ( null !== $instructions ) {
			$clean = Settings::clean_instructions( $instructions );
			if ( is_wp_error( $clean ) ) {
				return $clean;
			}
			$instructions = $clean;
		}
		$turns = array();
		foreach ( array_slice( $history, -6 ) as $turn ) {
			$role = is_array( $turn ) ? (string) ( $turn['role'] ?? '' ) : '';
			if ( in_array( $role, array( 'user', 'assistant' ), true ) && '' !== trim( (string) ( $turn['content'] ?? '' ) ) ) {
				$turns[] = array(
					'role'    => $role,
					'content' => mb_substr( (string) $turn['content'], 0, 4000 ),
				);
			}
		}
		$turns[] = array(
			'role'    => 'user',
			'content' => $question,
		);
		// Alternate roles, starting with the visitor (what the providers expect).
		$rows  = array_map(
			static fn( array $t ): array => array(
				'sender' => 'user' === $t['role'] ? 'visitor' : 'ai',
				'body'   => $t['content'],
			),
			$turns
		);
		$turns = Answerer::turns( $rows );

		$who  = 'u' . get_current_user_id();
		$wait = Rate_Limiter::hit( 'preview_admin_hour', $who );
		if ( $wait > 0 ) {
			return new \WP_Error(
				'rate_limited',
				__( 'That is 20 previews this hour. Try again later.', 'sigma' ),
				array(
					'status'      => 429,
					'retry_after' => $wait,
				)
			);
		}
		$answerer = new Answerer( new Repository() );
		$answer   = $answerer->preview( $turns, $instructions );
		if ( ! $answerer->reached_provider() ) {
			Rate_Limiter::refund( 'preview_admin_hour', $who );
		}
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$kb = Conversation_Service::with_knowledge( array( 'meta' => array( 'kb' => $answer['meta']['kb'] ?? array() ) ) )['meta']['kb'];
		return array(
			'body'              => (string) $answer['body'],
			'links'             => $answer['links'],
			'answered'          => (bool) $answer['answered'],
			'handoff_requested' => (bool) $answer['handoff'],
			'kb'                => is_array( $kb ) ? $kb : array(),
			'meta'              => array(
				'model' => (string) ( $answer['meta']['model'] ?? '' ),
				'cost'  => (float) ( $answer['meta']['cost'] ?? 0 ),
			),
		);
	}
}
