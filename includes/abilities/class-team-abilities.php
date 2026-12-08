<?php
/**
 * Abilities: the team (§20.3). The team itself is the `team` setting (sigma/update-settings).
 *
 * @package TwentyOnePress\Sigma
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Abilities;

use TwentyOnePress\Sigma\Services\Team_Service;

defined( 'ABSPATH' ) || exit;

/**
 * Team abilities: list-team-candidates, refresh-avatars.
 */
final class Team_Abilities {

	/**
	 * Definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$a      = Abilities::class;
		$member = $a::object(
			array(
				'id'        => $a::integer( __( 'User id.', 'sigma' ) ),
				'name'      => $a::string( __( 'Display name.', 'sigma' ) ),
				'chat_name' => $a::string( __( 'Name shown in the chat.', 'sigma' ) ),
				'role'      => $a::string( __( 'Role.', 'sigma' ) ),
			),
			array( 'id', 'name' )
		);
		return array(
			'list-team-candidates' => array(
				'label'       => __( 'List team candidates', 'sigma' ),
				'description' => __( 'Users who can be on the support team (Authors and above), up to 50. Put their ids in the `team` setting with sigma/update-settings.', 'sigma' ),
				'category'    => 'sigma-team',
				'annotations' => $a::read(),
				'input'       => array(
					'properties' => array(
						'search' => $a::string( __( 'Name, login or email words.', 'sigma' ) ),
					),
				),
				'output'      => $a::object( array( 'items' => $a::list_of( $member ) ), array( 'items' ) ),
				'execute'     => static fn( array $input ): array => array( 'items' => Team_Service::candidates( (string) ( $input['search'] ?? '' ) ) ),
			),
			'refresh-avatars'      => array(
				'label'       => __( 'Refresh team avatars', 'sigma' ),
				'description' => __( 'Make the team\'s avatar copies again now. Returns the team with each member\'s avatar status.', 'sigma' ),
				'category'    => 'sigma-team',
				'annotations' => $a::write( false, true ),
				'output'      => $a::object( array( 'items' => $a::list_of( $member ) ), array( 'items' ) ),
				'execute'     => static function () {
					$team = Team_Service::refresh_avatars();
					return is_wp_error( $team ) ? $team : array( 'items' => $team );
				},
			),
		);
	}
}
