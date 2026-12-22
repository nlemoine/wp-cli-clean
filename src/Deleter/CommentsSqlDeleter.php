<?php

namespace n5s\WpCliClean\Deleter;

use n5s\WpCliClean\Cache\ObjectCache;
use n5s\WpCliClean\QueryException;
use wpdb;

/**
 * Deletes comments and their metadata with direct queries
 *
 * As `wp_delete_comment()` does, the replies to a deleted comment are moved
 * to its parent, and the reactions to a deleted note are deleted with it.
 *
 * A batch is read before it is deleted: given the condition of the task, a
 * comment that no longer meets it (taken out of the spam in between) is
 * left alone, as the callback of the task leaves it alone without `--fast`.
 */
final readonly class CommentsSqlDeleter implements Deleter {

	/**
	 * How many rows one query changes
	 */
	private const CHUNK_SIZE = 500;

	/**
	 * @param string|null $where The condition a comment still has to meet to be deleted, on the `c` alias
	 *                           of the comments table: SQL, with values that went through `$wpdb->prepare()`.
	 *                           Null when nothing can change it in between: the comments of a deleted post.
	 */
	public function __construct(
		private wpdb $wpdb,
		private ?string $where = null,
	) {
	}

	public function delete( array $ids ): Result {
		$wpdb      = $this->wpdb;
		$condition = null === $this->where ? '1' : "( {$this->where} )";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- a prepared clause, see the constructor, and one placeholder per ID.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.comment_ID, c.comment_parent, c.comment_post_ID, c.comment_type, {$condition} FROM {$wpdb->comments} AS c WHERE c.comment_ID IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' )',
				$ids
			),
			ARRAY_N
		);
		// phpcs:enable
		QueryException::throw_if_failed( $wpdb );

		$parents  = [];
		$post_ids = [];
		$notes    = [];

		// Gone since the batch was read: not a failure, there is nothing left to delete.
		$kept = array_values( array_diff( $ids, array_map( 'intval', array_column( $rows, 0 ) ) ) );

		foreach ( $rows as [ $id, $parent, $post_id, $comment_type, $is_match ] ) {
			if ( 0 === (int) $is_match ) {
				$kept[] = (int) $id;
				continue;
			}

			$parents[ (int) $id ]       = (int) $parent;
			$post_ids[ (int) $post_id ] = (int) $post_id;

			if ( 'note' === $comment_type ) {
				$notes[] = (int) $id;
			}
		}
		$found = array_keys( $parents );
		if ( [] === $found ) {
			return new Result( 0, array_values( array_diff( $ids, $kept ) ), $kept );
		}

		// Before the replies are moved: a reaction is not a reply.
		$this->delete_rows( $this->get_reactions( $notes ) );
		$this->move_children( $parents );
		$this->delete_rows( $found );

		// What wp_count_comments() keeps, for the site and for each post.
		ObjectCache::delete_multiple(
			array_map( static fn( int $post_id ): string => "comments-{$post_id}", [ 0, ...array_values( $post_ids ) ] ),
			'counts'
		);
		ObjectCache::set_last_changed( 'comment' );

		return new Result( count( $found ), array_values( array_diff( $ids, $found, $kept ) ), $kept );
	}

	/**
	 * Get the reactions to notes
	 *
	 * An orphaned reaction would keep the identity of its author on a note
	 * that no longer exists: WordPress deletes them with the note, in every
	 * status.
	 *
	 * @param list<int> $notes Comment IDs.
	 * @return list<int>
	 */
	private function get_reactions( array $notes ): array {
		if ( [] === $notes ) {
			return [];
		}

		$wpdb = $this->wpdb;

		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder per ID.
		$reactions = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT comment_ID FROM {$wpdb->comments} WHERE comment_type = 'reaction' AND comment_parent IN ( " . implode( ', ', array_fill( 0, count( $notes ), '%d' ) ) . ' )',
				$notes
			)
		);
		// phpcs:enable
		QueryException::throw_if_failed( $wpdb );

		return array_map( 'intval', $reactions );
	}

	/**
	 * Moves the replies to the deleted comments to the closest ancestor that stays
	 *
	 * @param array<int, int> $parents The parent of each deleted comment, by comment ID.
	 */
	private function move_children( array $parents ): void {
		$wpdb = $this->wpdb;
		$ids  = array_keys( $parents );

		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder per ID.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT comment_ID, comment_parent FROM {$wpdb->comments} WHERE comment_parent IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' )',
				$ids
			),
			ARRAY_N
		);
		// phpcs:enable
		QueryException::throw_if_failed( $wpdb );

		$children = [];
		foreach ( $rows as [ $id, $parent ] ) {
			// A reply deleted with the batch goes nowhere.
			if ( ! isset( $parents[ (int) $id ] ) ) {
				$children[ Ancestors::get_closest( $parents, (int) $parent ) ][] = (int) $id;
			}
		}

		foreach ( $children as $parent => $comment_ids ) {
			foreach ( array_chunk( $comment_ids, self::CHUNK_SIZE ) as $chunk ) {
				// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one placeholder per value.
				$wpdb->query(
					(string) $wpdb->prepare(
						"UPDATE {$wpdb->comments} SET comment_parent = %d WHERE comment_ID IN ( " . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ' )',
						array_merge( [ $parent ], $chunk )
					)
				);
				// phpcs:enable
				QueryException::throw_if_failed( $wpdb );

				ObjectCache::delete_multiple( $chunk, 'comment' );
			}
		}
	}

	/**
	 * Deletes the comments and their metadata
	 *
	 * @param list<int> $comment_ids
	 */
	private function delete_rows( array $comment_ids ): void {
		$wpdb = $this->wpdb;

		foreach ( array_chunk( $comment_ids, self::CHUNK_SIZE ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders only, one per ID.
			$wpdb->query( (string) $wpdb->prepare( "DELETE FROM {$wpdb->commentmeta} WHERE comment_id IN ( {$placeholders} )", $chunk ) );
			QueryException::throw_if_failed( $wpdb );

			$wpdb->query( (string) $wpdb->prepare( "DELETE FROM {$wpdb->comments} WHERE comment_ID IN ( {$placeholders} )", $chunk ) );
			QueryException::throw_if_failed( $wpdb );
			// phpcs:enable

			ObjectCache::delete_multiple( $chunk, 'comment' );
			ObjectCache::delete_multiple( $chunk, 'comment_meta' );
		}
	}
}
