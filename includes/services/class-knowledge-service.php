<?php
/**
 * The knowledge base and the corpus, one service for the admin REST and the abilities (§20.2).
 *
 * @package TwentyOnePress\Sigma
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Services;

use TwentyOnePress\Sigma\Knowledge\Corpus;
use TwentyOnePress\Sigma\Knowledge\Knowledge_Base;

defined( 'ABSPATH' ) || exit;

/**
 * Entries are raw post_content, the same as the REST routes return.
 */
final class Knowledge_Service {

	/** Most ids in one bulk action. */
	public const BULK_MAX = 500;

	/**
	 * A page of entries (no text) with the counts.
	 *
	 * @param string $status   all|active|draft.
	 * @param string $search   Words.
	 * @param int    $page     Page.
	 * @param int    $per_page At most 100.
	 * @return array<string, mixed>
	 */
	public static function list( string $status, string $search, int $page, int $per_page ): array {
		return Knowledge_Base::query( $status, trim( $search ), $page, $per_page ) + Knowledge_Base::summary();
	}

	/**
	 * One entry with its text.
	 *
	 * @param int $id Entry id.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( int $id ) {
		$post = Knowledge_Base::find( $id );
		return null === $post ? self::missing() : Knowledge_Base::to_array( $post );
	}

	/**
	 * Create an entry.
	 *
	 * @param string $title   Title.
	 * @param string $content Text.
	 * @param bool   $active  Active (else draft).
	 * @param string $source  Source note.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create( string $title, string $content, bool $active, string $source = '' ) {
		$id = Knowledge_Base::create( $title, $content, $active, $source );
		return is_wp_error( $id ) ? $id : self::get( $id );
	}

	/**
	 * Change any of title, content, source, active.
	 *
	 * @param int                  $id     Entry id.
	 * @param array<string, mixed> $fields Fields.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( int $id, array $fields ) {
		$id = Knowledge_Base::update( $id, $fields );
		return is_wp_error( $id ) ? $id : self::get( $id );
	}

	/**
	 * Delete an entry for good (no trash).
	 *
	 * @param int $id Entry id.
	 * @return array{deleted: bool, id: int}|\WP_Error
	 */
	public static function delete( int $id ) {
		$result = Knowledge_Base::delete( $id );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return array(
			'deleted' => true,
			'id'      => $id,
		);
	}

	/**
	 * Every entry's id and title.
	 *
	 * @return list<array{id: int, title: string}>
	 */
	public static function titles(): array {
		return Knowledge_Base::titles();
	}

	/**
	 * Activate, draft or delete up to 500 entries.
	 *
	 * @param string $action activate|draft|delete.
	 * @param array  $ids    Ids.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function bulk( string $action, array $ids ) {
		if ( ! in_array( $action, array( 'activate', 'draft', 'delete' ), true ) ) {
			return self::invalid( 'action', __( 'Choose Make active, Move to draft or Delete.', 'sigma' ) );
		}
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		if ( ! $ids || count( $ids ) > self::BULK_MAX ) {
			return self::invalid( 'ids', __( 'Select between 1 and 500 entries.', 'sigma' ) );
		}
		$done   = array();
		$failed = array();
		foreach ( $ids as $id ) {
			$result = 'delete' === $action ? Knowledge_Base::delete( $id ) : Knowledge_Base::set_active( $id, 'activate' === $action );
			if ( is_wp_error( $result ) ) {
				$failed[] = array(
					'id'     => $id,
					'reason' => $result->get_error_code(),
				);
			} else {
				$done[] = $id;
			}
		}
		return array(
			'done'   => $done,
			'failed' => $failed,
		) + Knowledge_Base::summary();
	}

	/**
	 * Import .md/.txt files, with the admin's limits (50 files, 1 MB each, UTF-8).
	 *
	 * @param mixed $files  [{ name, title?, content }].
	 * @param bool  $active New entries active.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function import( $files, bool $active ) {
		if ( ! is_array( $files ) || ! $files || count( $files ) > Knowledge_Base::MAX_FILES ) {
			/* translators: %d: files. */
			return self::invalid( 'files', sprintf( __( 'Import between 1 and %d files at a time.', 'sigma' ), Knowledge_Base::MAX_FILES ) );
		}
		return array( 'results' => Knowledge_Base::import( array_values( $files ), $active ) ) + Knowledge_Base::summary();
	}

	/**
	 * Counts for Settings and the overview.
	 *
	 * @return array{active: int, draft: int, active_words: int}
	 */
	public static function counts(): array {
		$summary = Knowledge_Base::summary();
		return array(
			'active'       => $summary['counts']['active'],
			'draft'        => $summary['counts']['draft'],
			'active_words' => $summary['active_words'],
		);
	}

	/**
	 * The corpus without its text.
	 *
	 * @return array<string, mixed>
	 */
	public static function corpus(): array {
		return Corpus::status();
	}

	/**
	 * Rebuild the corpus in WP-Cron (§10b: as a logged-out visitor, not inside this request).
	 *
	 * @return array<string, mixed>
	 */
	public static function rebuild_corpus(): array {
		Corpus::schedule_now();
		return Corpus::status() + array( 'rebuilding' => true );
	}

	/**
	 * A 400 with the field named.
	 *
	 * @param string $field   Field.
	 * @param string $message Message.
	 */
	private static function invalid( string $field, string $message ): \WP_Error {
		return new \WP_Error(
			'invalid_entry',
			$message,
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}

	/**
	 * A 404.
	 */
	private static function missing(): \WP_Error {
		return new \WP_Error( 'not_found', __( 'There is no such entry.', 'sigma' ), array( 'status' => 404 ) );
	}
}
