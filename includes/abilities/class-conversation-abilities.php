<?php
/**
 * Abilities: conversations (§20.3).
 *
 * @package TwentyOnePress\Sigma
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Abilities;

use TwentyOnePress\Sigma\Services\Conversation_Service;

defined( 'ABSPATH' ) || exit;

/**
 * Reading needs delta_assistant_view (or manage_options); everything else manage_options.
 */
final class Conversation_Abilities {

	/** A conversation uuid. */
	private const UUID = '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$';

	/**
	 * Definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$a            = Abilities::class;
		$uuid         = $a::string( __( 'Conversation uuid.', 'sigma' ), array( 'pattern' => self::UUID ) );
		$conversation = $a::object(
			array(
				'id'   => $a::integer( __( 'Conversation id.', 'sigma' ) ),
				'uuid' => $a::string( __( 'Conversation uuid.', 'sigma' ) ),
			),
			array( 'id', 'uuid' )
		);
		$message      = $a::object(
			array(
				'id'         => $a::integer( __( 'Message id.', 'sigma' ) ),
				'sender'     => $a::string( __( 'visitor, ai, agent or system.', 'sigma' ) ),
				'body'       => $a::string( __( 'The text; AI answers are plain text with Markdown, never HTML to render.', 'sigma' ) ),
				'meta'       => $a::object(),
				'created_at' => $a::string( __( 'When, UTC.', 'sigma' ) ),
			),
			array( 'id', 'sender', 'body' )
		);
		return array(
			'list-conversations'          => array(
				'label'       => __( 'List conversations', 'sigma' ),
				'description' => __( 'A page of visitor conversations, newest activity first, with a status filter and a search in emails, names, pages and messages.', 'sigma' ),
				'category'    => 'sigma-conversations',
				'permission'  => 'view',
				'annotations' => $a::read(),
				'input'       => array(
					'properties' => array(
						'status' => $a::string(
							__( 'Which conversations.', 'sigma' ),
							array(
								'enum'    => array( 'all', 'open', 'waiting', 'active', 'emailed', 'closed' ),
								'default' => 'all',
							)
						),
						'search' => $a::string( __( 'Words to look for.', 'sigma' ) ),
					) + $a::paging( 100, 20 ),
				),
				'output'      => $a::object(
					array(
						'items' => $a::list_of( $conversation ),
						'total' => $a::integer( __( 'Matching conversations.', 'sigma' ) ),
						'pages' => $a::integer( __( 'Pages.', 'sigma' ) ),
					),
					array( 'items', 'total', 'pages' )
				),
				'execute'     => static function ( array $input ): array {
					$status = (string) ( $input['status'] ?? 'all' );
					return Conversation_Service::list( (int) ( $input['page'] ?? 1 ), (int) ( $input['per_page'] ?? 20 ), 'all' === $status ? '' : $status, (string) ( $input['search'] ?? '' ) );
				},
			),
			'get-conversation'            => array(
				'label'       => __( 'Get a conversation', 'sigma' ),
				'description' => __( 'A conversation and a page of its messages, oldest first, each with the knowledge entries it cited.', 'sigma' ),
				'category'    => 'sigma-conversations',
				'permission'  => 'view',
				'annotations' => $a::read(),
				'input'       => array(
					'properties' => array( 'uuid' => $uuid ) + $a::paging( 500, 100 ),
					'required'   => array( 'uuid' ),
				),
				'output'      => $a::object(
					array(
						'conversation' => $conversation,
						'messages'     => $a::list_of( $message ),
						'total'        => $a::integer( __( 'Messages in all.', 'sigma' ) ),
						'pages'        => $a::integer( __( 'Pages.', 'sigma' ) ),
					),
					array( 'conversation', 'messages', 'total', 'pages' )
				),
				'execute'     => static fn( array $input ) => Conversation_Service::get( (string) $input['uuid'], (int) ( $input['page'] ?? 1 ), (int) ( $input['per_page'] ?? 100 ) ),
			),
			'find-conversations-by-email' => array(
				'label'       => __( 'Find conversations by email', 'sigma' ),
				'description' => __( 'Every conversation of a visitor email, for privacy requests (export or erase).', 'sigma' ),
				'category'    => 'sigma-conversations',
				'annotations' => $a::read(),
				'input'       => array(
					'properties' => array(
						'email' => $a::string( __( 'The visitor email.', 'sigma' ), array( 'format' => 'email' ) ),
					),
					'required'   => array( 'email' ),
				),
				'output'      => $a::object( array( 'items' => $a::list_of( $conversation ) ), array( 'items' ) ),
				'execute'     => static fn( array $input ): array => array( 'items' => Conversation_Service::find_by_email( (string) $input['email'] ) ),
			),
			'retry-support-email'         => array(
				'label'       => __( 'Retry a handoff email', 'sigma' ),
				'description' => __( 'Send the support email of a conversation\'s handoff again, to the configured support address.', 'sigma' ),
				'category'    => 'sigma-conversations',
				'annotations' => $a::write( false, false ),
				'input'       => array(
					'properties' => array( 'uuid' => $uuid ),
					'required'   => array( 'uuid' ),
				),
				'output'      => $a::object(
					array(
						'sent'         => $a::boolean( __( 'Whether it was sent.', 'sigma' ) ),
						'email_status' => $a::string( __( 'sent or failed.', 'sigma' ) ),
						'error'        => $a::string( __( 'The mail error, when it failed.', 'sigma' ) ),
					),
					array( 'sent', 'email_status', 'error' )
				),
				'execute'     => static fn( array $input ) => Conversation_Service::retry_email( (string) $input['uuid'] ),
			),
			'delete-conversations'        => array(
				'label'       => __( 'Delete conversations', 'sigma' ),
				'description' => __( 'Delete up to 100 conversations by id, with all their messages, for good. This cannot be undone.', 'sigma' ),
				'category'    => 'sigma-conversations',
				'annotations' => $a::write( true, true ),
				'input'       => array(
					'properties' => array(
						'ids' => $a::list_of(
							$a::integer( __( 'Conversation id.', 'sigma' ), array( 'minimum' => 1 ) ),
							array(
								'description' => __( 'Conversation ids (see sigma/list-conversations), 1 to 100.', 'sigma' ),
								'minItems'    => 1,
								'maxItems'    => Conversation_Service::DELETE_MAX,
							)
						),
					),
					'required'   => array( 'ids' ),
				),
				'output'      => $a::object(
					array(
						'deleted' => $a::list_of( array( 'type' => 'integer' ), array( 'description' => __( 'Ids deleted.', 'sigma' ) ) ),
						'missing' => $a::list_of( array( 'type' => 'integer' ), array( 'description' => __( 'Ids that did not exist.', 'sigma' ) ) ),
					),
					array( 'deleted', 'missing' )
				),
				'execute'     => static fn( array $input ) => Conversation_Service::delete( (array) $input['ids'] ),
			),
		);
	}
}
