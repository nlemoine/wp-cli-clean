<?php

namespace n5s\WpCliClean\Deleter;

use n5s\WpCliClean\Cache\ObjectCache;
use n5s\WpCliClean\QueryException;
use wpdb;

/**
 * Deletes posts with direct queries
 *
 * Along with what `wp_delete_post()` deletes with a post: its metadata, its
 * revisions, its comments and its term relationships. And it moves to its
 * parent what `wp_delete_post()` moves: its attachments, and its children of
 * the same type when the type is hierarchical. The other posts that have it
 * for parent keep pointing at it, as they do with WordPress.
 *
 * Attachments are the exception: their files have to be deleted too, which
 * only `wp_delete_attachment()` does.
 *
 * A batch is read before it is deleted: given the condition of the task, a
 * post that no longer meets it (restored from the trash in between) is left
 * alone, as the callback of the task leaves it alone without `--fast`.
 */
final readonly class PostsSqlDeleter implements Deleter {

	/**
	 * How many rows one query changes
	 */
	private const CHUNK_SIZE = 500;

	private CommentsSqlDeleter $comments;

	/**
	 * @param string|null $where The condition a post still has to meet to be deleted, on the `p` alias
	 *                           of the posts table: SQL, with values that went through `$wpdb->prepare()`.
	 *                           Null when nothing can change it in between: a revision stays a revision.
	 */
	public function __construct(
		private wpdb $wpdb,
		private ?string $where = null,
	) {
		$this->comments = new CommentsSqlDeleter( $wpdb );
	}

	public function delete( array $ids ): Result {
		$wpdb      = $this->wpdb;
		$condition = null === $this->where ? '1' : "( {$this->where} )";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- a prepared clause, see the constructor, and one placeholder per ID.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_parent, p.post_type, {$condition} FROM {$wpdb->posts} AS p WHERE p.ID IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' )',
				$ids
			),
			ARRAY_N
		);
		// phpcs:enable
		QueryException::throw_if_failed( $wpdb );

		$parents     = [];
		$post_types  = [];
		$attachments = [];
		$deleted     = [];
		$read        = [];
		foreach ( $rows as [ $id, $parent, $post_type, $is_match ] ) {
			$read[] = (int) $id;
		}

		// Gone since the batch was read: not a failure, there is nothing left to delete.
		$kept = array_values( array_diff( $ids, $read ) );

		foreach ( $rows as [ $id, $parent, $post_type, $is_match ] ) {
			if ( 0 === (int) $is_match ) {
				$kept[] = (int) $id;
			} elseif ( 'attachment' === $post_type ) {
				$attachments[] = (int) $id;
			} else {
				$parents[ (int) $id ]    = (int) $parent;
				$post_types[ (int) $id ] = (string) $post_type;
			}
		}

		if ( [] !== $parents ) {
			$found = array_keys( $parents );

			$this->move_children( $parents, $post_types );
			$this->delete_comments( $found );
			$this->delete_term_relationships( $post_types );
			$this->delete_rows( array_merge( $found, $this->get_revisions( $found ) ) );

			$this->clean_caches( array_values( array_unique( $post_types ) ) );

			$deleted = $found;
		}

		// Last, and looked at again one by one: deleting files takes time, the rows above must not
		// wait for it between the moment they are read and the moment they are deleted.
		foreach ( $attachments as $id ) {
			if ( ! $this->is_match( $id ) ) {
				$kept[] = $id;
			} elseif ( wp_delete_attachment( $id, true ) ) {
				$deleted[] = $id;
			}
		}

		return new Result( count( $deleted ), array_values( array_diff( $ids, $deleted, $kept ) ), $kept );
	}

	/**
	 * Whether a post still meets the condition of the task
	 */
	private function is_match( int $post_id ): bool {
		if ( null === $this->where ) {
			return true;
		}

		$wpdb = $this->wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a prepared clause, see the constructor.
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->posts} AS p WHERE p.ID = %d AND ( {$this->where} )", $post_id ) );
		QueryException::throw_if_failed( $wpdb );

		return null !== $found;
	}

	/**
	 * Moves children of the deleted posts to the closest ancestor that stays
	 *
	 * @param array<int, int> $parents The parent of each deleted post, by post ID.
	 * @param array<int, string> $post_types The type of each deleted post, by post ID.
	 */
	private function move_children( array $parents, array $post_types ): void {
		$wpdb = $this->wpdb;
		$ids  = array_keys( $parents );

		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder per ID.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_parent, post_type FROM {$wpdb->posts} WHERE post_type <> 'revision' AND post_parent IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' )',
				$ids
			),
			ARRAY_N
		);
		// phpcs:enable
		QueryException::throw_if_failed( $wpdb );

		$children = [];
		foreach ( $rows as [ $id, $parent, $post_type ] ) {
			// A child deleted with the batch goes nowhere.
			if ( isset( $parents[ (int) $id ] ) ) {
				continue;
			}

			// The variations of a product are not pages below a page: only its parent says what they belong to.
			$parent_type = $post_types[ (int) $parent ] ?? '';
			if ( 'attachment' !== $post_type && ( $post_type !== $parent_type || ! is_post_type_hierarchical( $parent_type ) ) ) {
				continue;
			}

			$children[ Ancestors::get_closest( $parents, (int) $parent ) ][] = (int) $id;
		}

		foreach ( $children as $parent => $post_ids ) {
			foreach ( array_chunk( $post_ids, self::CHUNK_SIZE ) as $chunk ) {
				// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one placeholder per value.
				$wpdb->query(
					(string) $wpdb->prepare(
						"UPDATE {$wpdb->posts} SET post_parent = %d WHERE ID IN ( " . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ' )',
						array_merge( [ $parent ], $chunk )
					)
				);
				// phpcs:enable
				QueryException::throw_if_failed( $wpdb );

				ObjectCache::delete_multiple( $chunk, 'posts' );
				ObjectCache::delete_multiple( self::get_post_parent_keys( $chunk ), 'posts' );
			}
		}
	}

	/**
	 * @param non-empty-list<int> $post_ids
	 */
	private function delete_comments( array $post_ids ): void {
		$wpdb = $this->wpdb;

		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder per ID.
		$comment_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT comment_ID FROM {$wpdb->comments} WHERE comment_post_ID IN ( " . implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) ) . ' )',
				$post_ids
			)
		);
		// phpcs:enable
		QueryException::throw_if_failed( $wpdb );

		foreach ( array_chunk( array_map( 'intval', $comment_ids ), self::CHUNK_SIZE ) as $chunk ) {
			$this->comments->delete( $chunk );
		}
	}

	/**
	 * Deletes the relationships of each post with the terms of the taxonomies of its type
	 *
	 * @param array<int, string> $post_types The type of each deleted post, by post ID.
	 */
	private function delete_term_relationships( array $post_types ): void {
		$post_ids = [];
		foreach ( $post_types as $id => $post_type ) {
			$post_ids[ $post_type ][] = $id;
		}

		foreach ( $post_ids as $post_type => $ids ) {
			( new TermRelationshipsSqlDeleter( $this->wpdb, array_values( get_object_taxonomies( $post_type ) ) ) )->delete( $ids );
		}
	}

	/**
	 * @param non-empty-list<int> $post_ids
	 * @return list<int>
	 */
	private function get_revisions( array $post_ids ): array {
		$wpdb = $this->wpdb;

		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder per ID.
		$revision_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_parent IN ( " . implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) ) . ' )',
				$post_ids
			)
		);
		// phpcs:enable
		QueryException::throw_if_failed( $wpdb );

		return array_map( 'intval', $revision_ids );
	}

	/**
	 * Deletes the posts and their metadata
	 *
	 * @param list<int> $post_ids
	 */
	private function delete_rows( array $post_ids ): void {
		$wpdb = $this->wpdb;

		foreach ( array_chunk( $post_ids, self::CHUNK_SIZE ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders only, one per ID.
			$wpdb->query( (string) $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ( {$placeholders} )", $chunk ) );
			QueryException::throw_if_failed( $wpdb );

			$wpdb->query( (string) $wpdb->prepare( "DELETE FROM {$wpdb->posts} WHERE ID IN ( {$placeholders} )", $chunk ) );
			QueryException::throw_if_failed( $wpdb );
			// phpcs:enable

			// The keys of clean_post_cache().
			ObjectCache::delete_multiple( $chunk, 'posts' );
			ObjectCache::delete_multiple( self::get_post_parent_keys( $chunk ), 'posts' );
			ObjectCache::delete_multiple( $chunk, 'post_meta' );
		}
	}

	/**
	 * Removes from the cache what is kept for a whole post type
	 *
	 * @param list<string> $post_types The types of the deleted posts.
	 */
	private function clean_caches( array $post_types ): void {
		// What wp_count_posts() keeps.
		ObjectCache::delete_multiple( array_map( static fn( string $post_type ): string => "posts-{$post_type}", $post_types ), 'counts' );

		// What get_all_page_ids() keeps: it doesn't follow the time the group last changed.
		if ( in_array( 'page', $post_types, true ) ) {
			wp_cache_delete( 'all_page_ids', 'posts' );
		}

		ObjectCache::set_last_changed( 'posts' );
	}

	/**
	 * Get the keys of the parent of each post, as `WP_Query` caches it
	 *
	 * @param list<int> $post_ids
	 * @return list<string>
	 */
	private static function get_post_parent_keys( array $post_ids ): array {
		return array_map( static fn( int $id ): string => "post_parent:{$id}", $post_ids );
	}
}
