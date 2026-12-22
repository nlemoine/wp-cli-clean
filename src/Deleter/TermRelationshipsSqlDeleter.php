<?php

namespace n5s\WpCliClean\Deleter;

use n5s\WpCliClean\Cache\ObjectCache;
use n5s\WpCliClean\QueryException;
use wpdb;

/**
 * Deletes the term relationships of posts with direct queries
 *
 * The IDs are post IDs: the table has no ID of its own.
 */
final readonly class TermRelationshipsSqlDeleter implements Deleter {

	/**
	 * How many posts a query deletes the relationships of, at most
	 */
	private const MAX_POSTS = 1000;

	/**
	 * How many pairs of a post and a term a query names, at most
	 *
	 * Two lists in a query stand for every pair of their values. Past some
	 * tens of thousands, MySQL gives up looking each one up in the index
	 * (`range_optimizer_max_mem_size`) and reads the whole table instead,
	 * locking what it reads: 500 posts and 300 tags are 150000 pairs.
	 */
	private const MAX_PAIRS = 10000;

	/**
	 * @param list<string> $taxonomies The taxonomies whose relationships are deleted.
	 */
	public function __construct(
		private wpdb $wpdb,
		private array $taxonomies,
	) {
	}

	public function delete( array $ids ): Result {
		if ( [] === $this->taxonomies ) {
			return new Result( 0, $ids );
		}

		$wpdb = $this->wpdb;

		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder per value.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tr.object_id, tr.term_taxonomy_id, tt.taxonomy FROM {$wpdb->term_relationships} AS tr INNER JOIN {$wpdb->term_taxonomy} AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' ) AND tt.taxonomy IN ( ' . implode( ', ', array_fill( 0, count( $this->taxonomies ), '%s' ) ) . ' )',
				array_merge( $ids, $this->taxonomies )
			),
			ARRAY_N
		);
		QueryException::throw_if_failed( $wpdb );
		// Gone since the batch was read: not a failure, there is nothing left to delete.
		if ( [] === $rows ) {
			return new Result( 0, [], $ids );
		}

		$found = [];
		$terms = [];
		foreach ( $rows as [ $object_id, $term_taxonomy_id, $taxonomy ] ) {
			$found[ (int) $object_id ]                              = (int) $object_id;
			$terms[ (string) $taxonomy ][ (int) $term_taxonomy_id ] = (int) $term_taxonomy_id;
		}
		$found = array_values( $found );

		foreach ( $terms as $taxonomy => $term_taxonomy_ids ) {
			foreach ( array_chunk( $found, self::MAX_POSTS ) as $object_ids ) {
				foreach ( array_chunk( array_values( $term_taxonomy_ids ), max( 1, intdiv( self::MAX_PAIRS, count( $object_ids ) ) ) ) as $chunk ) {
					$wpdb->query(
						(string) $wpdb->prepare(
							"DELETE FROM {$wpdb->term_relationships} WHERE object_id IN ( " . implode( ', ', array_fill( 0, count( $object_ids ), '%d' ) ) . ' ) AND term_taxonomy_id IN ( ' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ' )',
							array_merge( $object_ids, $chunk )
						)
					);
					QueryException::throw_if_failed( $wpdb );
				}
			}

			ObjectCache::delete_multiple( $found, $taxonomy . '_relationships' );

			// Not a deletion hook: the counts stored with the terms would be wrong without it.
			// Deferred until the batch is done, see TaskRunner.
			wp_update_term_count( array_values( $term_taxonomy_ids ), (string) $taxonomy );
		}
		// phpcs:enable

		ObjectCache::set_last_changed( 'terms' );

		return new Result( count( $found ), [], array_values( array_diff( $ids, $found ) ) );
	}
}
