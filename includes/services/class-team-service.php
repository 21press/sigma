<?php
/**
 * The team, one service for the admin REST and the abilities (§20.2). The team itself is a setting.
 *
 * @package TwentyOnePress\Sigma
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Services;

use TwentyOnePress\Sigma\Team\Avatars;
use TwentyOnePress\Sigma\Team\Team;

defined( 'ABSPATH' ) || exit;

/**
 * Candidates and avatar copies.
 */
final class Team_Service {

	/**
	 * Users who can be on the team (Author and above).
	 *
	 * @param string $search Name or email words.
	 * @return list<array<string, mixed>>
	 */
	public static function candidates( string $search = '' ): array {
		return array_values( Team::candidates( sanitize_text_field( $search ) ) );
	}

	/**
	 * The team, each member with its avatar status.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function members(): array {
		return array_values( array_map( array( Team::class, 'describe' ), Team::ids() ) );
	}

	/**
	 * Make the team's avatar copies again now.
	 *
	 * @return list<array<string, mixed>>|\WP_Error
	 */
	public static function refresh_avatars() {
		if ( ! Avatars::refresh_team() ) {
			return new \WP_Error( 'refresh_running', __( 'A refresh is already running. Try again in a minute.', 'sigma' ), array( 'status' => 409 ) );
		}
		return self::members();
	}
}
