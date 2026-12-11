<?php
/**
 * WordPress Connectors bridge (§21.3, ported from Flareo AI 1.1.1).
 *
 * @package TwentyOnePress\Sigma
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress 7.0 added Connectors (Settings → Connectors): one place for a site's AI provider keys.
 * When Sigma has no key of its own for a provider, it reads the connector's key at request time, in
 * core's order (environment variable, then PHP constant, then the option), using the names
 * `wp_get_connector()` gives. Nothing is copied into Sigma's storage. On WordPress 6.9, which has no
 * Connectors, this returns '' and nothing else changes.
 */
final class Connectors {

	/** Sigma provider id => connector id. Only the providers core registers by default. */
	public const MAP = array(
		'anthropic' => 'anthropic',
		'openai'    => 'openai',
		'google'    => 'google',
	);

	/**
	 * The connector's API key for a provider, or ''.
	 *
	 * @param string $provider Sigma provider id.
	 */
	public static function key( string $provider ): string {
		$auth = self::auth( $provider );
		if ( ! $auth ) {
			return '';
		}
		$env = (string) ( $auth['env_var_name'] ?? '' );
		if ( '' !== $env ) {
			$value = getenv( $env );
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				return trim( $value );
			}
		}
		$constant = (string) ( $auth['constant_name'] ?? '' );
		if ( '' !== $constant && defined( $constant ) ) {
			$value = constant( $constant );
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				return trim( $value );
			}
		}
		$setting = (string) ( $auth['setting_name'] ?? '' );
		if ( '' !== $setting ) {
			$value = get_option( $setting, '' );
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				return trim( $value );
			}
		}
		return '';
	}

	/**
	 * The connector's `authentication` array when it is an API-key connector, else null.
	 *
	 * @param string $provider Sigma provider id.
	 * @return array<string, string>|null
	 */
	public static function auth( string $provider ): ?array {
		$id = self::MAP[ $provider ] ?? '';
		if ( '' === $id || ! function_exists( 'wp_get_connector' ) ) {
			return null;
		}
		/**
		 * Filters whether Sigma reads keys from WordPress Connectors.
		 *
		 * @param bool   $use      Read them (default true).
		 * @param string $provider Sigma provider id.
		 */
		if ( ! Hooks::filter( 'use_connectors', true, $provider ) ) {
			return null;
		}
		$connector = wp_get_connector( $id );
		if ( ! is_array( $connector ) ) {
			return null;
		}
		$auth = $connector['authentication'] ?? null;
		if ( ! is_array( $auth ) || 'api_key' !== ( $auth['method'] ?? '' ) ) {
			return null;
		}
		return array_map( 'strval', array_intersect_key( $auth, array_flip( array( 'method', 'setting_name', 'constant_name', 'env_var_name' ) ) ) );
	}
}
