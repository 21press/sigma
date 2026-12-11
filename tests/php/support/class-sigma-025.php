<?php
/**
 * Sigma 0.2.5's own Settings code, for the downgrade checks of the §21.6 upgrade gate.
 *
 * @package TwentyOnePress\Sigma\Tests
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Tests\Support;

/**
 * Loads `tests/fixtures/sigma-0.2.5/includes/class-{settings,config,hooks}.php` (copies of the v0.2.5
 * tag, unchanged) under the namespace `Sigma025`, so 0.2.5's Settings::api_key() and its reading of
 * `provider` run next to the new build, on the same stored options.
 */
final class Sigma_025 {

	/**
	 * Load the old classes once.
	 */
	public static function load(): void {
		if ( class_exists( '\Sigma025\Settings', false ) ) {
			return;
		}
		foreach ( array( 'class-hooks.php', 'class-config.php', 'class-settings.php' ) as $file ) {
			$code = (string) file_get_contents( dirname( __DIR__, 3 ) . '/tests/fixtures/sigma-0.2.5/includes/' . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A test fixture.
			$code = str_replace( array( 'declare( strict_types=1 );', 'namespace TwentyOnePress\Sigma;', '\TwentyOnePress\Sigma\\' ), array( '', 'namespace Sigma025;', '\Sigma025\\' ), $code );
			eval( '?>' . $code ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Loads a fixed copy of the released 0.2.5 code under another namespace.
		}
	}

	/**
	 * 0.2.5's key for a provider, read from the options as they are now.
	 *
	 * @param string $provider anthropic|openai.
	 */
	public static function api_key( string $provider ): string {
		self::load();
		\Sigma025\Settings::flush();
		return \Sigma025\Settings::api_key( $provider );
	}

	/**
	 * 0.2.5's provider and model, read from the options as they are now.
	 *
	 * @return array{provider: string, model: string}
	 */
	public static function choice(): array {
		self::load();
		\Sigma025\Settings::flush();
		$provider = (string) \Sigma025\Settings::get( 'provider' );
		return array(
			'provider' => $provider,
			'model'    => \Sigma025\Settings::model( $provider ),
		);
	}
}
