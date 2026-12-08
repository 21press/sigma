<?php
/**
 * Abilities: the knowledge base and the corpus (§20.3).
 *
 * @package TwentyOnePress\Sigma
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Abilities;

use TwentyOnePress\Sigma\Knowledge\Knowledge_Base;
use TwentyOnePress\Sigma\Services\Knowledge_Service;

defined( 'ABSPATH' ) || exit;

/**
 * Entries are raw text (Markdown or plain), the same as the admin REST.
 */
final class Knowledge_Abilities {

	/**
	 * Definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$a       = Abilities::class;
		$id      = $a::integer( __( 'Entry id.', 'sigma' ), array( 'minimum' => 1 ) );
		$entry   = $a::object(
			array(
				'id'          => $a::integer( __( 'Entry id.', 'sigma' ) ),
				'title'       => $a::string( __( 'Title.', 'sigma' ) ),
				'status'      => $a::string( __( 'active (the AI uses it) or draft.', 'sigma' ), array( 'enum' => array( 'active', 'draft' ) ) ),
				'source'      => $a::string( __( 'Where it came from.', 'sigma' ) ),
				'imported_at' => array(
					'type'        => array( 'string', 'null' ),
					'description' => __( 'When it was imported, UTC.', 'sigma' ),
				),
				'updated_at'  => $a::string( __( 'Last change, UTC.', 'sigma' ) ),
				'words'       => $a::integer( __( 'Words.', 'sigma' ) ),
				'content'     => $a::string( __( 'The text.', 'sigma' ) ),
			),
			array( 'id', 'title', 'status' )
		);
		$title   = $a::string( __( 'Title, at most 200 characters.', 'sigma' ), array( 'maxLength' => Knowledge_Base::MAX_TITLE ) );
		$content = $a::string( __( 'The text, Markdown or plain, at most 1 MB.', 'sigma' ) );
		$status  = $a::string( __( 'active: the AI answers from it; draft: kept but not used.', 'sigma' ), array( 'enum' => array( 'active', 'draft' ) ) );
		$source  = $a::string( __( 'Where it came from (a note or URL), optional.', 'sigma' ) );
		$summary = array(
			'counts'       => $a::object(),
			'active_words' => $a::integer( __( 'Words in active entries.', 'sigma' ) ),
		);
		$corpus  = $a::object( array( 'built' => $a::boolean( __( 'Whether the corpus has been built.', 'sigma' ) ) ), array( 'built' ) );
		return array(
			'list-knowledge'        => array(
				'label'       => __( 'List knowledge entries', 'sigma' ),
				'description' => __( 'A page of knowledge entries (without their text), newest change first, with counts per status. The AI answers from active entries.', 'sigma' ),
				'category'    => 'sigma-knowledge',
				'annotations' => $a::read(),
				'input'       => array(
					'properties' => array(
						'status' => $a::string(
							__( 'Which entries.', 'sigma' ),
							array(
								'enum'    => array( 'all', 'active', 'draft' ),
								'default' => 'all',
							)
						),
						'search' => $a::string( __( 'Words in the title or text.', 'sigma' ) ),
					) + $a::paging( 100, 20 ),
				),
				'output'      => $a::object(
					array(
						'items' => $a::list_of( $entry ),
						'total' => $a::integer( __( 'Matching entries.', 'sigma' ) ),
						'pages' => $a::integer( __( 'Pages.', 'sigma' ) ),
					) + $summary,
					array( 'items', 'total', 'pages', 'counts' )
				),
				'execute'     => static fn( array $input ): array => Knowledge_Service::list( (string) ( $input['status'] ?? 'all' ), (string) ( $input['search'] ?? '' ), (int) ( $input['page'] ?? 1 ), (int) ( $input['per_page'] ?? 20 ) ),
			),
			'get-knowledge'         => array(
				'label'       => __( 'Get a knowledge entry', 'sigma' ),
				'description' => __( 'One knowledge entry with its full text.', 'sigma' ),
				'category'    => 'sigma-knowledge',
				'annotations' => $a::read(),
				'input'       => array(
					'properties' => array( 'id' => $id ),
					'required'   => array( 'id' ),
				),
				'output'      => $entry,
				'execute'     => static fn( array $input ) => Knowledge_Service::get( (int) $input['id'] ),
			),
			'create-knowledge'      => array(
				'label'       => __( 'Create a knowledge entry', 'sigma' ),
				'description' => __( 'Add a knowledge entry: first-hand facts the AI treats as the truth (prices, policies, how-tos). Draft unless status is active.', 'sigma' ),
				'category'    => 'sigma-knowledge',
				'annotations' => $a::write( false, false ),
				'input'       => array(
					'properties' => array(
						'title'   => $title,
						'content' => $content,
						'status'  => $status + array( 'default' => 'draft' ),
						'source'  => $source,
					),
					'required'   => array( 'title', 'content' ),
				),
				'output'      => $entry,
				'execute'     => static function ( array $input ) {
					$active = isset( $input['status'] ) && 'active' === $input['status'];
					return Knowledge_Service::create( (string) $input['title'], (string) $input['content'], $active, (string) ( $input['source'] ?? '' ) );
				},
			),
			'update-knowledge'      => array(
				'label'       => __( 'Update a knowledge entry', 'sigma' ),
				'description' => __( 'Change the title, text, status or source of a knowledge entry. Only the fields given change.', 'sigma' ),
				'category'    => 'sigma-knowledge',
				'annotations' => $a::write( false, true ),
				'input'       => array(
					'properties' => array(
						'id'      => $id,
						'title'   => $title,
						'content' => $content,
						'status'  => $status,
						'source'  => $source,
					),
					'required'   => array( 'id' ),
				),
				'output'      => $entry,
				'execute'     => static function ( array $input ) {
					$fields = array_intersect_key( $input, array_flip( array( 'title', 'content', 'source' ) ) );
					if ( isset( $input['status'] ) ) {
						$fields['active'] = 'active' === $input['status'];
					}
					return Knowledge_Service::update( (int) $input['id'], $fields );
				},
			),
			'delete-knowledge'      => array(
				'label'       => __( 'Delete a knowledge entry', 'sigma' ),
				'description' => __( 'Delete a knowledge entry for good (no trash).', 'sigma' ),
				'category'    => 'sigma-knowledge',
				'annotations' => $a::write( true, true ),
				'input'       => array(
					'properties' => array( 'id' => $id ),
					'required'   => array( 'id' ),
				),
				'output'      => $a::object(
					array(
						'deleted' => $a::boolean( __( 'Deleted.', 'sigma' ) ),
						'id'      => $a::integer( __( 'Entry id.', 'sigma' ) ),
					),
					array( 'deleted', 'id' )
				),
				'execute'     => static fn( array $input ) => Knowledge_Service::delete( (int) $input['id'] ),
			),
			'bulk-knowledge'        => array(
				'label'       => __( 'Activate, draft or delete knowledge entries', 'sigma' ),
				'description' => __( 'Make up to 500 entries active, move them to draft, or delete them for good.', 'sigma' ),
				'category'    => 'sigma-knowledge',
				'annotations' => $a::write( true, false ),
				'input'       => array(
					'properties' => array(
						'action' => $a::string( __( 'What to do.', 'sigma' ), array( 'enum' => array( 'activate', 'draft', 'delete' ) ) ),
						'ids'    => $a::list_of(
							$a::integer( __( 'Entry id.', 'sigma' ), array( 'minimum' => 1 ) ),
							array(
								'description' => __( 'Entry ids, 1 to 500.', 'sigma' ),
								'minItems'    => 1,
								'maxItems'    => Knowledge_Service::BULK_MAX,
							)
						),
					),
					'required'   => array( 'action', 'ids' ),
				),
				'output'      => $a::object(
					array(
						'done'   => $a::list_of( array( 'type' => 'integer' ) ),
						'failed' => $a::list_of( $a::object() ),
					) + $summary,
					array( 'done', 'failed' )
				),
				'execute'     => static fn( array $input ) => Knowledge_Service::bulk( (string) $input['action'], (array) $input['ids'] ),
			),
			'import-knowledge'      => array(
				'label'       => __( 'Import knowledge files', 'sigma' ),
				'description' => __( 'Import up to 50 .md or .txt files (UTF-8, 1 MB each). Each becomes an entry; a title that matches an existing entry replaces its text.', 'sigma' ),
				'category'    => 'sigma-knowledge',
				'annotations' => $a::write( true, false ),
				'input'       => array(
					'properties' => array(
						'files'  => $a::list_of(
							$a::object(
								array(
									'name'    => $a::string( __( 'File name, ending in .md or .txt.', 'sigma' ) ),
									'title'   => $a::string( __( 'Title (default: the file name).', 'sigma' ) ),
									'content' => $a::string( __( 'The file text.', 'sigma' ) ),
								),
								array( 'name', 'content' )
							),
							array(
								'description' => __( 'Files, 1 to 50.', 'sigma' ),
								'minItems'    => 1,
								'maxItems'    => Knowledge_Base::MAX_FILES,
							)
						),
						'active' => $a::boolean( __( 'New entries active (default: draft).', 'sigma' ) ),
					),
					'required'   => array( 'files' ),
				),
				'output'      => $a::object( array( 'results' => $a::list_of( $a::object() ) ) + $summary, array( 'results' ) ),
				'execute'     => static fn( array $input ) => Knowledge_Service::import( $input['files'], ! empty( $input['active'] ) ),
			),
			'list-knowledge-titles' => array(
				'label'       => __( 'List knowledge titles', 'sigma' ),
				'description' => __( 'The id and title of every knowledge entry, any status.', 'sigma' ),
				'category'    => 'sigma-knowledge',
				'annotations' => $a::read(),
				'output'      => $a::object(
					array(
						'items' => $a::list_of(
							$a::object(
								array(
									'id'    => $a::integer( __( 'Entry id.', 'sigma' ) ),
									'title' => $a::string( __( 'Title.', 'sigma' ) ),
								)
							)
						),
					),
					array( 'items' )
				),
				'execute'     => static fn(): array => array( 'items' => Knowledge_Service::titles() ),
			),
			'get-corpus'            => array(
				'label'       => __( 'Get the corpus status', 'sigma' ),
				'description' => __( 'The corpus the AI answers from: whether it is built, its sources and documents, its size against the budget, and whether a rebuild is pending.', 'sigma' ),
				'category'    => 'sigma-knowledge',
				'annotations' => $a::read(),
				'output'      => $corpus,
				'execute'     => static fn(): array => Knowledge_Service::corpus(),
			),
			'rebuild-corpus'        => array(
				'label'       => __( 'Rebuild the corpus', 'sigma' ),
				'description' => __( 'Rebuild the corpus now, in WP-Cron. It also rebuilds by itself after content changes.', 'sigma' ),
				'category'    => 'sigma-knowledge',
				'annotations' => $a::write( false, true ),
				'output'      => $corpus,
				'execute'     => static fn(): array => Knowledge_Service::rebuild_corpus(),
			),
		);
	}
}
