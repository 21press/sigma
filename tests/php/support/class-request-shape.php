<?php
/**
 * The request shape each provider accepts, from its documented rules: a checker the unit tests and the strict
 * OpenAI-compatible stub server share. Plain PHP, no WordPress, so the stub (php -S) can load it.
 *
 * Rules, checked on 2026-12-11 against the providers' API references:
 *
 * - Every provider: no empty text anywhere (Anthropic: 400 "text content blocks must be non-empty"; Gemini: a
 *   part must hold data; Mistral, Perplexity and llama.cpp-based local servers refuse empty content); no
 *   sampling parameters (Sigma sends none; Claude Fable 5.2 and the reasoning models reject them); the last
 *   turn is the user's.
 * - Anthropic Messages: `model`; `max_tokens` (required); `system` as text blocks; `messages` with the roles
 *   user and assistant only, alternating from the user. `thinking.type: disabled` only where thinking can be
 *   turned off (Haiku 5.5); Sonnet 5.5 refuses `disabled`; Opus 5.5 and Fable 5.2 take no `thinking` but
 *   `output_config.effort`.
 * - OpenAI Chat Completions: `model`; one `developer` (or `system`) message, first; then user and assistant;
 *   `max_completion_tokens` (not the deprecated `max_tokens`); `reasoning_effort` only for reasoning models,
 *   and never `none` on the 6.2 models.
 * - Gemini generateContent: the model in the URL, not the body; `contents` with the roles user and model,
 *   alternating from the user; `systemInstruction.parts`; `generationConfig.maxOutputTokens`;
 *   `thinkingConfig.thinkingLevel` only on Gemini 3 and newer.
 * - OpenAI-compatible (OpenRouter, Mistral, xAI, Perplexity, Azure OpenAI, Ollama, LM Studio, custom): `model`;
 *   at most one `system` message and only first (no `developer`: not every server knows it); `max_tokens`;
 *   no `reasoning_effort`; `stream_options` only where the preset asks for stream usage. Perplexity: after
 *   the system message, user and assistant strictly alternate, from the user. Azure: the deployment and
 *   api-version in the URL and the key in an `api-key` header. OpenRouter alone may get its unified `reasoning`
 *   parameter (openrouter.ai/docs/use-cases/reasoning-tokens): `effort` (none, minimal, low, medium, high, xhigh,
 *   max) or `max_tokens`, not both, plus `exclude`.
 *
 * @package TwentyOnePress\Sigma\Tests
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Tests\Support;

/**
 * Request_Shape::errors( $preset, $request ) lists what a provider would refuse; [] when the request is fine.
 */
final class Request_Shape {

	/** Every preset the checker knows. */
	public const PRESETS = array( 'anthropic', 'openai', 'google', 'openrouter', 'mistral', 'xai', 'perplexity', 'azure', 'ollama', 'lmstudio', 'custom' );

	/** The OpenAI-compatible presets that ask for usage in the stream. */
	private const STREAM_USAGE = array( 'openrouter', 'xai', 'azure' );

	/** The compatible presets that need a key (a local server may run without one). */
	private const NEEDS_KEY = array( 'openrouter', 'mistral', 'xai', 'perplexity', 'azure' );

	/** The compatible presets where user and assistant must strictly alternate after the system message. */
	private const ALTERNATE = array( 'perplexity' );

	/** Sampling parameters Sigma never sends. */
	private const SAMPLING = array( 'temperature', 'top_p', 'top_k', 'n', 'presence_penalty', 'frequency_penalty' );

	/**
	 * What the provider would refuse.
	 *
	 * @param string               $preset  One of PRESETS.
	 * @param array<string, mixed> $request url, headers (lower-case names), body (decoded), stream (bool), count (Anthropic count_tokens).
	 * @return list<string>
	 */
	public static function errors( string $preset, array $request ): array {
		$body    = (array) ( $request['body'] ?? array() );
		$headers = array_change_key_case( (array) ( $request['headers'] ?? array() ) );
		$url     = (string) ( $request['url'] ?? '' );
		$errors  = self::empty_texts( $body, 'body' );
		foreach ( self::SAMPLING as $param ) {
			if ( array_key_exists( $param, $body ) ) {
				$errors[] = "sampling parameter {$param} sent";
			}
		}
		$more = match ( $preset ) {
			'anthropic' => self::anthropic( $body, $headers, $url, ! empty( $request['count'] ) ),
			'openai'    => self::openai( $body, $headers, $url ),
			'google'    => self::google( $body, $headers, $url ),
			default     => in_array( $preset, self::PRESETS, true ) ? self::compatible( $preset, $body, $headers, $url, ! empty( $request['stream'] ) ) : array( "unknown preset {$preset}" ),
		};
		return array_values( array_merge( $errors, $more ) );
	}

	/**
	 * Every `text` or `content` string that is empty or only whitespace, by path.
	 *
	 * @param mixed  $value Value.
	 * @param string $path  Path so far.
	 * @return list<string>
	 */
	private static function empty_texts( $value, string $path ): array {
		$errors = array();
		if ( ! is_array( $value ) ) {
			return $errors;
		}
		foreach ( $value as $key => $item ) {
			$here = $path . '.' . $key;
			if ( in_array( $key, array( 'text', 'content' ), true ) && is_string( $item ) && '' === trim( $item ) ) {
				$errors[] = "empty text at {$here}";
			}
			if ( is_array( $item ) && in_array( $key, array( 'parts', 'content', 'system' ), true ) && array() === $item ) {
				$errors[] = "empty list at {$here}";
			}
			$errors = array_merge( $errors, self::empty_texts( $item, $here ) );
		}
		return $errors;
	}

	/**
	 * Keys outside the allowed set.
	 *
	 * @param array<string, mixed> $body    Body.
	 * @param list<string>         $allowed Allowed keys.
	 * @return list<string>
	 */
	private static function unknown_keys( array $body, array $allowed ): array {
		$errors = array();
		foreach ( array_diff( array_keys( $body ), $allowed ) as $key ) {
			$errors[] = "unexpected field {$key}";
		}
		return $errors;
	}

	/**
	 * A cap that must be set, an int between 1 and 1,200 (Provider::MAX_OUTPUT_TOKENS).
	 *
	 * @param mixed  $value Value.
	 * @param string $name  Field name.
	 * @return list<string>
	 */
	private static function cap( $value, string $name ): array {
		return is_int( $value ) && $value >= 1 && $value <= 1200 ? array() : array( "{$name} missing or outside 1-1200" );
	}

	/**
	 * Role order of the turns after any system message.
	 *
	 * @param list<array<string, mixed>> $turns     Turns.
	 * @param string                     $assistant The assistant's role name (assistant, model).
	 * @param bool                       $alternate Must user and assistant strictly alternate.
	 * @return list<string>
	 */
	private static function order( array $turns, string $assistant, bool $alternate ): array {
		$errors = array();
		$roles  = array_map( static fn( $t ): string => (string) ( is_array( $t ) ? ( $t['role'] ?? '' ) : '' ), $turns );
		if ( ! $roles ) {
			return array( 'no turns' );
		}
		foreach ( $roles as $i => $role ) {
			if ( ! in_array( $role, array( 'user', $assistant ), true ) ) {
				$errors[] = "role {$role} not allowed at turn {$i}";
			}
		}
		if ( 'user' !== $roles[0] ) {
			$errors[] = 'the first turn is not the user\'s';
		}
		if ( 'user' !== end( $roles ) ) {
			$errors[] = 'the last turn is not the user\'s';
		}
		if ( $alternate ) {
			for ( $i = 1, $n = count( $roles ); $i < $n; $i++ ) {
				if ( $roles[ $i ] === $roles[ $i - 1 ] ) {
					$errors[] = "two {$roles[ $i ]} turns in a row at turn {$i}";
				}
			}
		}
		return $errors;
	}

	/**
	 * Anthropic Messages (and count_tokens).
	 *
	 * @param array<string, mixed>  $body    Body.
	 * @param array<string, string> $headers Headers.
	 * @param string                $url     URL.
	 * @param bool                  $count   A count_tokens request (no max_tokens, no output_config).
	 * @return list<string>
	 */
	private static function anthropic( array $body, array $headers, string $url, bool $count ): array {
		$errors = $count
			? self::unknown_keys( $body, array( 'model', 'system', 'messages', 'thinking' ) )
			: self::unknown_keys( $body, array( 'model', 'max_tokens', 'system', 'messages', 'thinking', 'output_config', 'stream' ) );
		$model  = (string) ( $body['model'] ?? '' );
		if ( ! str_starts_with( $model, 'claude-' ) ) {
			$errors[] = 'model missing';
		}
		if ( ! $count ) {
			$errors = array_merge( $errors, self::cap( $body['max_tokens'] ?? null, 'max_tokens' ) );
		}
		if ( ! in_array( $url, array( 'https://api.anthropic.com/v1/messages', 'https://api.anthropic.com/v1/messages/count_tokens' ), true ) ) {
			$errors[] = "wrong url {$url}";
		}
		if ( '' === (string) ( $headers['x-api-key'] ?? '' ) || '' === (string) ( $headers['anthropic-version'] ?? '' ) ) {
			$errors[] = 'x-api-key or anthropic-version header missing';
		}
		if ( isset( $body['system'] ) ) {
			$breakpoints = 0;
			foreach ( (array) $body['system'] as $i => $block ) {
				if ( 'text' !== ( $block['type'] ?? '' ) || ! is_string( $block['text'] ?? null ) ) {
					$errors[] = "system block {$i} is not a text block";
				}
				$breakpoints += isset( $block['cache_control'] ) ? 1 : 0;
			}
			if ( $breakpoints > 4 ) {
				$errors[] = 'more than 4 cache breakpoints';
			}
		}
		$errors = array_merge( $errors, self::order( (array) ( $body['messages'] ?? array() ), 'assistant', true ) );
		$type   = $body['thinking']['type'] ?? null;
		if ( str_starts_with( $model, 'claude-haiku-5' ) ) {
			if ( isset( $body['output_config'] ) ) {
				$errors[] = 'output_config effort sent to Haiku';
			}
		} elseif ( str_starts_with( $model, 'claude-sonnet-5-5' ) ) {
			if ( 'disabled' === $type ) {
				$errors[] = 'thinking disabled sent to Sonnet 5.5 (refused)';
			}
		} elseif ( null !== $type || isset( $body['thinking'] ) ) {
			$errors[] = "thinking sent to {$model} (always on: effort only)";
		}
		if ( isset( $body['output_config'] ) && ! in_array( $body['output_config']['effort'] ?? '', array( 'low', 'medium', 'high', 'max' ), true ) ) {
			$errors[] = 'output_config.effort not a known level';
		}
		return $errors;
	}

	/**
	 * OpenAI Chat Completions.
	 *
	 * @param array<string, mixed>  $body    Body.
	 * @param array<string, string> $headers Headers.
	 * @param string                $url     URL.
	 * @return list<string>
	 */
	private static function openai( array $body, array $headers, string $url ): array {
		$errors = self::unknown_keys( $body, array( 'model', 'messages', 'max_completion_tokens', 'reasoning_effort', 'stream', 'stream_options' ) );
		$model  = (string) ( $body['model'] ?? '' );
		if ( '' === $model ) {
			$errors[] = 'model missing';
		}
		if ( 'https://api.openai.com/v1/chat/completions' !== $url ) {
			$errors[] = "wrong url {$url}";
		}
		if ( ! str_starts_with( (string) ( $headers['authorization'] ?? '' ), 'Bearer ' ) ) {
			$errors[] = 'no bearer key';
		}
		$errors = array_merge( $errors, self::cap( $body['max_completion_tokens'] ?? null, 'max_completion_tokens' ), self::system_first( (array) ( $body['messages'] ?? array() ), array( 'developer', 'system' ), false ) );
		$effort = $body['reasoning_effort'] ?? null;
		if ( null !== $effort ) {
			if ( ! str_starts_with( $model, 'gpt-6' ) && ! preg_match( '/^o\d/', $model ) ) {
				$errors[] = "reasoning_effort sent to {$model}";
			}
			if ( 'none' === $effort && str_starts_with( $model, 'gpt-6.2' ) ) {
				$errors[] = "reasoning_effort none refused by {$model}";
			}
		}
		return $errors;
	}

	/**
	 * Chat messages: at most one system-type message and only first, then the turns.
	 *
	 * @param list<array<string, mixed>> $messages  Messages.
	 * @param list<string>               $system    System role names allowed.
	 * @param bool                       $alternate Must the turns alternate.
	 * @return list<string>
	 */
	private static function system_first( array $messages, array $system, bool $alternate ): array {
		$errors = array();
		$count  = 0;
		foreach ( $messages as $i => $m ) {
			$role = (string) ( $m['role'] ?? '' );
			if ( in_array( $role, array( 'system', 'developer' ), true ) ) {
				++$count;
				if ( ! in_array( $role, $system, true ) ) {
					$errors[] = "role {$role} not allowed";
				}
				if ( 0 !== $i ) {
					$errors[] = "a {$role} message at position {$i}, not first";
				}
			}
			if ( ! is_string( $m['content'] ?? null ) ) {
				$errors[] = "message {$i} content is not a string";
			}
		}
		if ( $count > 1 ) {
			$errors[] = "{$count} system messages (at most one)";
		}
		$turns = array_values( array_filter( $messages, static fn( $m ): bool => ! in_array( $m['role'] ?? '', array( 'system', 'developer' ), true ) ) );
		return array_merge( $errors, self::order( $turns, 'assistant', $alternate ) );
	}

	/**
	 * Gemini generateContent.
	 *
	 * @param array<string, mixed>  $body    Body.
	 * @param array<string, string> $headers Headers.
	 * @param string                $url     URL.
	 * @return list<string>
	 */
	private static function google( array $body, array $headers, string $url ): array {
		$errors = self::unknown_keys( $body, array( 'contents', 'systemInstruction', 'generationConfig' ) );
		if ( ! preg_match( '#^https://generativelanguage\.googleapis\.com/v1beta/models/([A-Za-z0-9._-]+):(generateContent|streamGenerateContent\?alt=sse)$#', $url, $m ) ) {
			$errors[] = "wrong url {$url}";
		}
		$model = $m[1] ?? '';
		if ( '' === (string) ( $headers['x-goog-api-key'] ?? '' ) || str_contains( $url, 'key=' ) ) {
			$errors[] = 'the key is not (only) in x-goog-api-key';
		}
		if ( isset( $body['systemInstruction'] ) && ! ( (array) ( $body['systemInstruction']['parts'] ?? array() ) ) ) {
			$errors[] = 'systemInstruction without parts';
		}
		foreach ( (array) ( $body['contents'] ?? array() ) as $i => $turn ) {
			if ( ! ( (array) ( $turn['parts'] ?? array() ) ) ) {
				$errors[] = "contents {$i} has no parts";
			}
		}
		$errors = array_merge( $errors, self::order( (array) ( $body['contents'] ?? array() ), 'model', true ), self::cap( $body['generationConfig']['maxOutputTokens'] ?? null, 'generationConfig.maxOutputTokens' ) );
		$level  = $body['generationConfig']['thinkingConfig']['thinkingLevel'] ?? null;
		if ( null !== $level && ( ! preg_match( '/^gemini-([3-9]|\d\d)/', $model ) || ! in_array( $level, array( 'MINIMAL', 'LOW', 'MEDIUM', 'HIGH' ), true ) ) ) {
			$errors[] = "thinkingLevel {$level} not accepted by {$model}";
		}
		return $errors;
	}

	/**
	 * An OpenAI-compatible server.
	 *
	 * @param string                $preset  Preset.
	 * @param array<string, mixed>  $body    Body.
	 * @param array<string, string> $headers Headers.
	 * @param string                $url     URL.
	 * @param bool                  $stream  A stream request.
	 * @return list<string>
	 */
	private static function compatible( string $preset, array $body, array $headers, string $url, bool $stream ): array {
		$errors = self::unknown_keys( $body, array_merge( array( 'model', 'messages', 'max_tokens', 'stream', 'stream_options' ), 'openrouter' === $preset ? array( 'reasoning' ) : array() ) );
		if ( isset( $body['reasoning'] ) ) {
			$r = (array) $body['reasoning'];
			foreach ( array_diff( array_keys( $r ), array( 'effort', 'max_tokens', 'exclude', 'enabled' ) ) as $key ) {
				$errors[] = "unexpected reasoning field {$key}";
			}
			if ( isset( $r['effort'] ) && ! in_array( $r['effort'], array( 'none', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max' ), true ) ) {
				$errors[] = 'reasoning.effort not a known level';
			}
			if ( isset( $r['effort'], $r['max_tokens'] ) ) {
				$errors[] = 'reasoning.effort and reasoning.max_tokens together';
			}
			if ( isset( $r['exclude'] ) && ! is_bool( $r['exclude'] ) ) {
				$errors[] = 'reasoning.exclude not a boolean';
			}
		}
		if ( '' === trim( (string) ( $body['model'] ?? '' ) ) ) {
			$errors[] = 'model missing';
		}
		$errors = array_merge( $errors, self::cap( $body['max_tokens'] ?? null, 'max_tokens' ), self::system_first( (array) ( $body['messages'] ?? array() ), array( 'system' ), in_array( $preset, self::ALTERNATE, true ) ) );
		if ( isset( $body['stream_options'] ) && ( ! $stream || ! in_array( $preset, self::STREAM_USAGE, true ) ) ) {
			$errors[] = "stream_options sent to {$preset}";
		}
		if ( $stream && true !== ( $body['stream'] ?? null ) ) {
			$errors[] = 'stream not true';
		}
		$path = (string) parse_url( $url, PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- No WordPress here.
		if ( 'azure' === $preset ) {
			if ( ! preg_match( '#/openai/deployments/[^/]+/chat/completions$#', $path ) || ! preg_match( '/[?&]api-version=[^&]+/', $url ) ) {
				$errors[] = "wrong Azure url {$url}";
			}
			if ( '' === (string) ( $headers['api-key'] ?? '' ) || isset( $headers['authorization'] ) ) {
				$errors[] = 'Azure needs the key in api-key, and no authorization header';
			}
			return $errors;
		}
		if ( ! str_ends_with( $path, '/chat/completions' ) ) {
			$errors[] = "wrong url {$url}";
		}
		if ( in_array( $preset, self::NEEDS_KEY, true ) && ! str_starts_with( (string) ( $headers['authorization'] ?? '' ), 'Bearer ' ) ) {
			$errors[] = 'no bearer key';
		}
		return $errors;
	}
}
