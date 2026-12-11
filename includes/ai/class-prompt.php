<?php
/**
 * The system prompt in two blocks (§7.1).
 *
 * @package TwentyOnePress\Sigma
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\AI;

defined( 'ABSPATH' ) || exit;

/**
 * Block 1 (cached): rules + the whole corpus; byte-identical across requests until the docs or the
 * settings change. Block 2 (not cached): site name, current page, today's date.
 */
final class Prompt {

	/**
	 * Create a prompt.
	 *
	 * @param string $cached  Rules and corpus.
	 * @param string $dynamic Per-request context.
	 */
	public function __construct(
		public readonly string $cached,
		public readonly string $dynamic
	) {}

	/**
	 * The turns a provider gets, in the shape every provider accepts: no turn with empty text (Anthropic, Gemini
	 * and many OpenAI-compatible servers refuse one), same-role neighbours merged so user and assistant alternate
	 * (Perplexity refuses anything else), and the first turn the user's.
	 *
	 * @param list<array{role: string, content: string}> $messages Turns.
	 * @return list<array{role: string, content: string}>
	 */
	public static function turns( array $messages ): array {
		$out = array();
		foreach ( $messages as $m ) {
			$text = (string) ( $m['content'] ?? '' );
			$role = 'assistant' === ( $m['role'] ?? '' ) ? 'assistant' : 'user';
			if ( '' === trim( $text ) || ( ! $out && 'assistant' === $role ) ) {
				continue;
			}
			$last = count( $out ) - 1;
			if ( $last >= 0 && $out[ $last ]['role'] === $role ) {
				$out[ $last ]['content'] .= "\n\n" . $text;
				continue;
			}
			$out[] = array(
				'role'    => $role,
				'content' => $text,
			);
		}
		return $out;
	}

	/**
	 * The system prompt as one text: the cached part first (so a provider's prefix cache still matches), then
	 * the per-request part, without empty parts. '' when both are empty.
	 */
	public function joined(): string {
		return implode( "\n\n", array_filter( array( $this->cached, $this->dynamic ), static fn( string $p ): bool => '' !== trim( $p ) ) );
	}
}
