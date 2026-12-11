<?php
/**
 * Conversations, one service for the admin REST and the abilities (§20.2). Every table access goes
 * through the Repository.
 *
 * @package TwentyOnePress\Sigma
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Services;

use TwentyOnePress\Sigma\Conversations\Repository;
use TwentyOnePress\Sigma\Knowledge\Knowledge_Base;
use TwentyOnePress\Sigma\Mail\Mailer;
use TwentyOnePress\Sigma\Mail\Transport;

defined( 'ABSPATH' ) || exit;

/**
 * Reading, retrying and deleting conversations.
 */
final class Conversation_Service {

	/** Statuses a conversation can have; '' is all. */
	public const STATUSES = array( '', 'open', 'waiting', 'active', 'emailed', 'closed' );

	/** Most conversations deleted in one call (§20.3). */
	public const DELETE_MAX = 100;

	/**
	 * A page of conversations, newest activity first.
	 *
	 * @param int    $page     Page.
	 * @param int    $per_page At most 100.
	 * @param string $status   A STATUSES value.
	 * @param string $search   Words in the email, name, page or messages.
	 * @return array{items: list<array<string, mixed>>, total: int, pages: int}
	 */
	public static function list( int $page, int $per_page, string $status, string $search ): array {
		$per_page = max( 1, min( 100, $per_page ) );
		$result   = ( new Repository() )->list(
			array(
				'page'     => $page,
				'per_page' => $per_page,
				'status'   => $status,
				'search'   => $search,
			)
		);
		return array(
			'items' => $result['items'],
			'total' => $result['total'],
			'pages' => (int) ceil( $result['total'] / $per_page ),
		);
	}

	/**
	 * A conversation and its messages, each with the knowledge entries it used.
	 *
	 * @param string   $uuid     Conversation uuid.
	 * @param int|null $page     Message page from 1, or null for every message (the admin screen).
	 * @param int      $per_page Messages per page, at most 500.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( string $uuid, ?int $page = null, int $per_page = 100 ) {
		$repo         = new Repository();
		$conversation = $repo->find_by_uuid( strtolower( $uuid ) );
		if ( ! $conversation ) {
			return new \WP_Error( 'not_found', __( 'This conversation does not exist.', 'sigma' ), array( 'status' => 404 ) );
		}
		if ( null === $page ) {
			return array(
				'conversation' => Repository::shape_conversation( $conversation ),
				'messages'     => array_map( array( self::class, 'with_knowledge' ), $repo->messages( (int) $conversation['id'] ) ),
			);
		}
		$per_page = max( 1, min( 500, $per_page ) );
		$total    = $repo->count_messages( (int) $conversation['id'] );
		return array(
			'conversation' => Repository::shape_conversation( $conversation ),
			'messages'     => array_map( array( self::class, 'with_knowledge' ), $repo->messages_page( (int) $conversation['id'], max( 1, $page ), $per_page ) ),
			'total'        => $total,
			'pages'        => (int) ceil( $total / $per_page ),
		);
	}

	/**
	 * A message with the knowledge entries it used as `meta.kb = [{ id, title }]` (§7.6), for
	 * "Used: …" in the transcript. Entries deleted since are dropped; titles are current.
	 *
	 * @param array<string, mixed> $message Message (meta decoded).
	 * @return array<string, mixed>
	 */
	public static function with_knowledge( array $message ): array {
		if ( empty( $message['meta']['kb'] ) || ! is_array( $message['meta']['kb'] ) ) {
			return $message;
		}
		$used = array();
		foreach ( $message['meta']['kb'] as $id ) {
			$post = Knowledge_Base::find( (int) $id );
			if ( null !== $post ) {
				$used[] = array(
					'id'    => (int) $post->ID,
					'title' => (string) $post->post_title,
				);
			}
		}
		$message['meta']['kb'] = $used;
		return $message;
	}

	/**
	 * Conversations of a visitor email (privacy requests).
	 *
	 * @param string $email Email.
	 * @return list<array<string, mixed>>
	 */
	public static function find_by_email( string $email ): array {
		return array_map( array( Repository::class, 'shape_conversation' ), ( new Repository() )->find_by_email( sanitize_email( $email ) ) );
	}

	/**
	 * Send a failed handoff email again.
	 *
	 * @param string $uuid Conversation uuid.
	 * @return array{sent: bool, email_status: string, error: string}|\WP_Error
	 */
	public static function retry_email( string $uuid ) {
		$repo         = new Repository();
		$conversation = $repo->find_by_uuid( strtolower( $uuid ) );
		if ( ! $conversation || empty( $conversation['visitor_email'] ) ) {
			return new \WP_Error( 'not_found', __( 'This conversation has no handoff to send.', 'sigma' ), array( 'status' => 404 ) );
		}
		$messages = $repo->messages( (int) $conversation['id'] );
		$handoffs = array_values( array_filter( $messages, static fn( array $m ): bool => ! empty( $m['meta']['handoff'] ) ) );
		$text     = $handoffs ? (string) end( $handoffs )['body'] : '';
		$sent     = ( new Mailer() )->send_handoff( $conversation, (string) $conversation['visitor_name'], (string) $conversation['visitor_email'], $text, $messages );
		$repo->update(
			(int) $conversation['id'],
			$sent ? array(
				'email_status' => 'sent',
				'emailed_at'   => Repository::now(),
			) : array( 'email_status' => 'failed' )
		);
		return array(
			'sent'         => $sent,
			'email_status' => $sent ? 'sent' : 'failed',
			'error'        => $sent ? '' : (string) Transport::status()['last_error'],
		);
	}

	/**
	 * Delete up to 100 conversations with their messages and counters, for good (§20.3).
	 *
	 * @param array $ids Conversation ids.
	 * @return array{deleted: list<int>, missing: list<int>}|\WP_Error
	 */
	public static function delete( array $ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		if ( ! $ids || count( $ids ) > self::DELETE_MAX ) {
			return new \WP_Error(
				'invalid_ids',
				/* translators: %d: most conversations per call. */
				sprintf( __( 'Give between 1 and %d conversation ids.', 'sigma' ), self::DELETE_MAX ),
				array(
					'status' => 400,
					'field'  => 'ids',
				)
			);
		}
		return ( new Repository() )->delete_with_counters( $ids );
	}
}
