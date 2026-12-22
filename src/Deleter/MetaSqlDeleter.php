<?php

namespace n5s\WpCliClean\Deleter;

use InvalidArgumentException;
use n5s\WpCliClean\Cache\ObjectCache;
use n5s\WpCliClean\QueryException;
use wpdb;

/**
 * Deletes metadata rows with direct queries
 */
final readonly class MetaSqlDeleter implements Deleter {

	/**
	 * The group of the query caches each type of metadata invalidates
	 *
	 * What core does on `deleted_{$meta_type}_meta`.
	 */
	private const LAST_CHANGED_GROUPS = [
		'post'    => 'posts',
		'comment' => 'comment',
		'term'    => 'terms',
		'user'    => 'users',
		'blog'    => 'sites',
	];

	private string $table;

	private string $id_column;

	private string $object_column;

	/**
	 * @param string $meta_type Type of object the metadata is for: `post`, `comment`, `term`, `user` or `blog`.
	 */
	public function __construct(
		private wpdb $wpdb,
		private string $meta_type,
	) {
		$table = _get_meta_table( $meta_type );
		if ( false === $table ) {
			throw new InvalidArgumentException( sprintf( 'There is no metadata table for "%s".', $meta_type ) );
		}

		$this->table         = $table;
		$this->id_column     = 'user' === $meta_type ? 'umeta_id' : 'meta_id';
		$this->object_column = sanitize_key( $meta_type . '_id' );
	}

	public function delete( array $ids ): Result {
		$wpdb         = $this->wpdb;
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table and column names, one placeholder per ID.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT {$this->id_column}, {$this->object_column} FROM {$this->table} WHERE {$this->id_column} IN ( {$placeholders} )",
				$ids
			),
			ARRAY_N
		);
		QueryException::throw_if_failed( $wpdb );
		// Gone since the batch was read: not a failure, there is nothing left to delete.
		if ( [] === $rows ) {
			return new Result( 0, [], $ids );
		}

		$found      = array_map( 'intval', array_column( $rows, 0 ) );
		$object_ids = array_values( array_unique( array_map( 'intval', array_column( $rows, 1 ) ) ) );

		$wpdb->query(
			(string) $wpdb->prepare(
				"DELETE FROM {$this->table} WHERE {$this->id_column} IN ( " . implode( ', ', array_fill( 0, count( $found ), '%d' ) ) . ' )',
				$found
			)
		);
		// phpcs:enable
		QueryException::throw_if_failed( $wpdb );

		ObjectCache::delete_multiple( $object_ids, $this->meta_type . '_meta' );
		if ( isset( self::LAST_CHANGED_GROUPS[ $this->meta_type ] ) ) {
			ObjectCache::set_last_changed( self::LAST_CHANGED_GROUPS[ $this->meta_type ] );
		}

		return new Result( count( $found ), [], array_values( array_diff( $ids, $found ) ) );
	}
}
