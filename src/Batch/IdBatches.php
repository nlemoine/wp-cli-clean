<?php

namespace n5s\WpCliClean\Batch;

use Closure;
use Generator;
use InvalidArgumentException;
use n5s\WpCliClean\QueryException;
use wpdb;

/**
 * The IDs of the rows matching a query, walked in batches by ascending ID
 *
 * Paginated by key, not by offset: each batch asks for the IDs above the
 * last one seen. A batch costs the same wherever it is in the walk, and
 * deleting the rows of a batch doesn't shift the next ones. A row that
 * could not be deleted is passed instead of being asked for again, forever.
 *
 * Only IDs are read, with a direct query: no object is loaded and no cache
 * is primed. `WP_Query` only knows posts, and has no "ID above" argument:
 * one walk serves every table.
 *
 * The walk ends on an empty page, not on a short one: one more (indexed)
 * query, but rows dropped by the filter can't end it early.
 */
final readonly class IdBatches implements Batches {

	/**
	 * The clauses are SQL: table and column names, and values that went
	 * through `$wpdb->prepare()`. They are run as they are given, a `%`
	 * included.
	 *
	 * @param string $id_column The column the walk follows, e.g. `p.ID`.
	 * @param string $from The table and its joins, e.g. `wp_posts AS p`.
	 * @param string $where The condition, without the `WHERE` keyword.
	 * @param bool $distinct Whether the joins can repeat an ID.
	 * @param string|null $filter_column A column read along with the ID, e.g. `m.meta_key`.
	 * @param (Closure(string): bool)|null $filter Whether to keep a row, from the value of that column.
	 */
	public function __construct(
		private wpdb $wpdb,
		private string $id_column,
		private string $from,
		private string $where,
		private int $batch_size,
		private bool $distinct = false,
		private ?string $filter_column = null,
		private ?Closure $filter = null,
	) {
		if ( $batch_size < 1 ) {
			throw new InvalidArgumentException( sprintf( 'Batch size must be at least 1, got %d.', $batch_size ) );
		}

		if ( ( null === $filter_column ) !== ( null === $filter ) ) {
			throw new InvalidArgumentException( 'A filter needs the column it reads, and the other way round.' );
		}
	}

	/**
	 * @return Generator<int, int>
	 */
	public function getIterator(): Generator {
		foreach ( $this->read_batches() as $batch ) {
			foreach ( $batch->ids as $id ) {
				yield $id => $id;
			}
		}
	}

	/**
	 * @return Generator<int, Batch>
	 * @throws QueryException When a page can't be read: an empty one would end the walk.
	 */
	public function read_batches(): Generator {
		// Below any ID. Zero is one, where the column is not the key of its table: the term relationships of a post 0.
		$cursor = -1;

		while ( true ) {
			$rows = $this->get_rows( $cursor );
			if ( [] === $rows ) {
				return;
			}

			$ids = [];
			foreach ( $rows as [ $id, $value ] ) {
				if ( $id <= $cursor ) {
					throw new UnexpectedQueryResultException(
						sprintf( 'The walk asked for IDs above %d in ascending order and got %d.', $cursor, $id )
					);
				}
				$cursor = $id;

				if ( null === $this->filter || ( $this->filter )( $value ) ) {
					$ids[] = $id;
				}
			}

			// Every row of the page was filtered out: the cursor still moved past them.
			if ( [] !== $ids ) {
				yield new Batch( $ids );
			}
		}
	}

	public function count(): int {
		if ( null !== $this->filter ) {
			$count = 0;
			foreach ( $this->read_batches() as $batch ) {
				$count += count( $batch->ids );
			}

			return $count;
		}

		$count = $this->distinct ? "COUNT( DISTINCT {$this->id_column} )" : 'COUNT(*)';

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- names and prepared clauses, see the constructor.
		$found = $this->wpdb->get_var( "SELECT {$count} FROM {$this->from} WHERE {$this->where}" );
		QueryException::throw_if_failed( $this->wpdb );

		return max( 0, (int) $found );
	}

	/**
	 * Get the next page of rows
	 *
	 * @return list<array{int, string}> The ID and the value of the filter column, empty without one.
	 */
	private function get_rows( int $cursor ): array {
		$distinct = $this->distinct ? 'DISTINCT' : '';
		$fields   = null === $this->filter_column ? $this->id_column : "{$this->id_column}, {$this->filter_column}";

		// Not through prepare() again: a `%` of the clauses, the one of a LIKE, would be read as a
		// placeholder, and the query that comes back empty finds nothing without an error. What is
		// added here is two integers.
		$wpdb    = $this->wpdb;
		$results = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- names and prepared clauses, see the constructor.
			"SELECT {$distinct} {$fields} FROM {$this->from} WHERE ( {$this->where} ) AND {$this->id_column} > {$cursor} ORDER BY {$this->id_column} ASC LIMIT {$this->batch_size}",
			ARRAY_N
		);
		QueryException::throw_if_failed( $wpdb );

		$rows = [];
		foreach ( (array) $results as $result ) {
			$rows[] = [ (int) $result[0], (string) ( $result[1] ?? '' ) ];
		}

		return $rows;
	}
}
