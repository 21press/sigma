<?php
/**
 * Abilities: security and usage (§20.3).
 *
 * @package TwentyOnePress\Sigma
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Abilities;

use TwentyOnePress\Sigma\Services\Status_Service;

defined( 'ABSPATH' ) || exit;

/**
 * Security abilities: test-turnstile, refresh-cloudflare-ranges, get-usage.
 */
final class Security_Abilities {

	/**
	 * Definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$a = Abilities::class;
		return array(
			'test-turnstile'            => array(
				'label'       => __( 'Test the Turnstile keys', 'sigma' ),
				'description' => __( 'Check the saved Cloudflare Turnstile keys with Cloudflare. Turnstile can be switched on (turnstile_enabled) only after this passes.', 'sigma' ),
				'category'    => 'sigma-security',
				'annotations' => $a::write( false, true ),
				'output'      => $a::object(
					array(
						'ok'    => $a::boolean( __( 'Whether Cloudflare accepted the secret.', 'sigma' ) ),
						'codes' => $a::list_of( array( 'type' => 'string' ) ),
					),
					array( 'ok', 'codes' )
				),
				'execute'     => static fn(): array => Status_Service::test_turnstile(),
			),
			'refresh-cloudflare-ranges' => array(
				'label'       => __( 'Refresh Cloudflare IP ranges', 'sigma' ),
				'description' => __( 'Download Cloudflare\'s current IP ranges, used to find the visitor IP behind Cloudflare. The current list stays when the download fails.', 'sigma' ),
				'category'    => 'sigma-security',
				'annotations' => $a::write( false, true ),
				'output'      => $a::object(
					array(
						'source' => $a::string( __( 'bundled or refreshed.', 'sigma' ) ),
						'count'  => $a::integer( __( 'Ranges.', 'sigma' ) ),
					),
					array( 'source', 'count' )
				),
				'execute'     => static fn() => Status_Service::refresh_cloudflare(),
			),
			'get-usage'                 => array(
				'label'       => __( 'Get AI usage', 'sigma' ),
				'description' => __( 'AI calls and estimated cost: this month and last (summary), or one month with token counts.', 'sigma' ),
				'category'    => 'sigma-security',
				'annotations' => $a::read(),
				'input'       => array(
					'properties' => array(
						'period' => $a::string(
							__( 'summary or month.', 'sigma' ),
							array(
								'enum'    => array( 'summary', 'month' ),
								'default' => 'summary',
							)
						),
						'month'  => $a::string( __( 'YYYY-MM, for period month (default: this month).', 'sigma' ), array( 'pattern' => '^\d{4}-(0[1-9]|1[0-2])$' ) ),
					),
				),
				'output'      => $a::object(
					array(
						'summary' => $a::object(),
						'month'   => $a::string( __( 'The month.', 'sigma' ) ),
						'usage'   => $a::object(),
					)
				),
				'execute'     => static fn( array $input ) => Status_Service::usage( (string) ( $input['period'] ?? 'summary' ), (string) ( $input['month'] ?? '' ) ),
			),
		);
	}
}
