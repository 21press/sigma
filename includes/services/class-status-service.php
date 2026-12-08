<?php
/**
 * Status, usage and the security checks, one service for the admin REST and the abilities (§20.2).
 *
 * @package TwentyOnePress\Sigma
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Services;

use TwentyOnePress\Sigma\Abilities\Abilities;
use TwentyOnePress\Sigma\Admin\Notices;
use TwentyOnePress\Sigma\Config;
use TwentyOnePress\Sigma\Knowledge\Corpus;
use TwentyOnePress\Sigma\Plugin;
use TwentyOnePress\Sigma\Security\Cloudflare;
use TwentyOnePress\Sigma\Security\Turnstile;
use TwentyOnePress\Sigma\Settings;
use TwentyOnePress\Sigma\Usage;

defined( 'ABSPATH' ) || exit;

/**
 * The overview an agent starts from.
 */
final class Status_Service {

	/**
	 * Everything an agent needs first: version, state, AI, mail, Turnstile, notices, knowledge, usage,
	 * and what it can do next.
	 *
	 * @return array<string, mixed>
	 */
	public static function overview(): array {
		$notices = array_map(
			static fn( array $n ): array => array(
				'id'   => (string) ( $n['id'] ?? '' ),
				'tone' => (string) ( $n['tone'] ?? '' ),
				'text' => wp_strip_all_tags( (string) ( $n['text'] ?? '' ) ),
			),
			Notices::collect()
		);
		$corpus  = Corpus::status();
		return array(
			'plugin'     => array(
				'name'    => 'Sigma',
				'version' => P21_SIGMA_VERSION,
				'site'    => home_url( '/' ),
			),
			'chat_box'   => array(
				'enabled'            => ! Plugin::killed(),
				'killed_by_constant' => (bool) Config::get( 'DISABLED' ),
				'admins_only'        => (bool) Settings::get( 'admins_only' ),
				'ai_enabled'         => (bool) Settings::get( 'ai_enabled' ),
				'human_enabled'      => (bool) Settings::get( 'human_enabled' ),
			),
			'ai'         => Ai_Service::status(),
			'mail'       => Mail_Service::health(),
			'turnstile'  => array(
				'enabled' => (bool) Settings::get( 'turnstile_enabled' ),
				'active'  => Settings::turnstile_on(),
				'secret'  => Settings::secret_status( 'turnstile_secret' ),
			),
			'knowledge'  => Knowledge_Service::counts() + array(
				'sources'         => array_values( (array) Settings::get( 'sources' ) ),
				'corpus_built'    => (bool) $corpus['built'],
				'corpus_tokens'   => (int) ( $corpus['tokens'] ?? 0 ),
				'rebuild_pending' => (bool) ( $corpus['rebuild_pending'] ?? false ),
			),
			'usage'      => Usage::summary()['this'],
			'notices'    => array_values( $notices ),
			'warnings'   => array_values( Settings::mail_warnings( Settings::all() ) ),
			'abilities'  => Abilities::status(),
			'next_steps' => Abilities::guide(),
		);
	}

	/**
	 * Usage: this month and last (summary), or one month in detail.
	 *
	 * @param string $period summary|month.
	 * @param string $month  YYYY-MM for `month` ('' = this month).
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function usage( string $period, string $month = '' ) {
		if ( 'month' !== $period ) {
			return array( 'summary' => Usage::summary() );
		}
		$month = '' === $month ? gmdate( 'Y-m' ) : $month;
		if ( ! preg_match( '/^(\d{4})-(0[1-9]|1[0-2])$/', $month, $m ) ) {
			return new \WP_Error(
				'invalid_month',
				__( 'A month is YYYY-MM.', 'sigma' ),
				array(
					'status' => 400,
					'field'  => 'month',
				)
			);
		}
		$usage = Usage::month( $m[1] . $m[2] );
		return array(
			'month' => $month,
			'usage' => array(
				'calls'       => (int) $usage['calls'],
				'input'       => (int) $usage['input'],
				'cache_write' => (int) $usage['cache_write'],
				'cache_read'  => (int) $usage['cache_read'],
				'output'      => (int) $usage['output'],
				'cost'        => round( (float) $usage['cost'], 4 ),
			),
		);
	}

	/**
	 * Siteverify with the saved secret and a dummy token (§10b).
	 *
	 * @return array{ok: bool, codes: list<string>}
	 */
	public static function test_turnstile(): array {
		return Turnstile::test_keys();
	}

	/**
	 * Download Cloudflare's current IP ranges.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function refresh_cloudflare() {
		return Cloudflare::refresh();
	}

	/**
	 * Where Cloudflare's ranges come from.
	 *
	 * @return array<string, mixed>
	 */
	public static function cloudflare(): array {
		return Cloudflare::status();
	}
}
