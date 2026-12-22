<?php

namespace n5s\WpCliClean\Tests;

use InvalidArgumentException;
use n5s\WpCliClean\Batch\Batch;
use n5s\WpCliClean\Batch\IdBatches;
use n5s\WpCliClean\QueryException;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * The walk every task but the revisions one is made of.
 */
final class IdBatchesTest extends TestCase {

	private wpdb $wpdb;

	protected function setUp(): void {
		$this->wpdb = new wpdb();
	}

	public function test_ids_come_in_batches_in_ascending_order(): void {
		$this->insert_posts( [ 5, 3, 9, 1, 7 ] );

		$batches = iterator_to_array( $this->get_batches( 2 )->read_batches(), false );

		$this->assertSame( [ [ 1, 3 ], [ 5, 7 ], [ 9 ] ], array_map( static fn( Batch $batch ): array => $batch->ids, $batches ) );
	}

	public function test_a_percent_sign_of_the_condition_is_not_a_placeholder(): void {
		// The condition of a plugin, already prepared. Run through prepare() again, `%d` of `%draft%`
		// would be read as a placeholder: the walk would find nothing, and say nothing.
		$this->wpdb->insert(
			'wp_posts',
			[
				'ID'        => 1,
				'post_name' => 'a-draft-of-mine',
			]
		);
		$this->wpdb->insert(
			'wp_posts',
			[
				'ID'        => 2,
				'post_name' => 'published',
			]
		);

		$batches = new IdBatches( $this->wpdb, 'ID', 'wp_posts', "post_name LIKE '%draft%'", 10 );

		$this->assertSame( [ 1 ], iterator_to_array( $batches, false ) );
		// What `wp clean status` says is what a run finds.
		$this->assertCount( 1, $batches );
	}

	public function test_iterating_yields_the_ids_one_by_one(): void {
		$this->insert_posts( [ 1, 2, 3 ] );

		$this->assertSame(
			[
				1 => 1,
				2 => 2,
				3 => 3,
			],
			iterator_to_array( $this->get_batches( 2 ) )
		);
	}

	public function test_nothing_is_queried_until_it_is_iterated(): void {
		$batches = $this->get_batches( 2 );
		$batches->read_batches();

		$this->assertSame( [], $this->wpdb->log );
	}

	public function test_a_full_last_page_does_not_end_the_walk_early(): void {
		$this->insert_posts( [ 1, 2, 3, 4 ] );

		$this->assertCount( 2, iterator_to_array( $this->get_batches( 2 )->read_batches(), false ) );
		// Two pages, and the empty one that ends the walk.
		$this->assertCount( 3, $this->wpdb->log );
	}

	public function test_an_id_that_is_still_there_is_not_asked_for_again(): void {
		$this->insert_posts( [ 1, 2, 3, 4, 5 ] );

		// Nothing is deleted between two batches: the worst a deleter can do.
		$seen = [];
		foreach ( $this->get_batches( 2 )->read_batches() as $batch ) {
			array_push( $seen, ...$batch->ids );
		}

		$this->assertSame( [ 1, 2, 3, 4, 5 ], $seen );
	}

	public function test_deleting_a_batch_does_not_shift_the_next_ones(): void {
		$this->insert_posts( [ 1, 2, 3, 4, 5, 6 ] );

		$seen = [];
		foreach ( $this->get_batches( 2 )->read_batches() as $batch ) {
			array_push( $seen, ...$batch->ids );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- integers, and the stand-in for wpdb.
			$this->wpdb->query( 'DELETE FROM wp_posts WHERE ID IN ( ' . implode( ', ', $batch->ids ) . ' )' );
		}

		$this->assertSame( [ 1, 2, 3, 4, 5, 6 ], $seen );
	}

	public function test_only_the_rows_matching_the_condition_are_walked(): void {
		$this->insert_posts( [ 1, 2 ] );
		$this->insert_posts( [ 3, 4 ], 'revision' );

		$batches = new IdBatches( $this->wpdb, 'p.ID', 'wp_posts AS p', "p.post_type = 'revision'", 10 );

		$this->assertSame(
			[
				3 => 3,
				4 => 4,
			],
			iterator_to_array( $batches )
		);
		$this->assertCount( 2, $batches );
	}

	public function test_rows_of_a_join_are_walked_by_the_column_of_the_walk(): void {
		$this->insert_posts( [ 1 ] );
		foreach ( [ [ 1, 1 ], [ 2, 8 ], [ 3, 9 ], [ 4, 1 ] ] as [ $meta_id, $post_id ] ) {
			$this->wpdb->insert(
				'wp_postmeta',
				[
					'meta_id'  => $meta_id,
					'post_id'  => $post_id,
					'meta_key' => 'color',
				]
			);
		}

		$batches = new IdBatches( $this->wpdb, 'm.meta_id', 'wp_postmeta AS m LEFT JOIN wp_posts AS p ON p.ID = m.post_id', 'p.ID IS NULL', 10 );

		$this->assertSame(
			[
				2 => 2,
				3 => 3,
			],
			iterator_to_array( $batches )
		);
	}

	public function test_an_id_repeated_by_a_join_counts_once(): void {
		$this->insert_posts( [ 1, 2 ] );
		foreach ( [ 1, 1, 1, 2 ] as $index => $post_id ) {
			$this->wpdb->insert(
				'wp_postmeta',
				[
					'meta_id'  => $index + 1,
					'post_id'  => $post_id,
					'meta_key' => 'color',
				]
			);
		}

		$batches = new IdBatches( $this->wpdb, 'p.ID', 'wp_posts AS p INNER JOIN wp_postmeta AS m ON m.post_id = p.ID', '1 = 1', 10, true );

		$this->assertSame(
			[
				1 => 1,
				2 => 2,
			],
			iterator_to_array( $batches )
		);
		$this->assertCount( 2, $batches );
	}

	public function test_rows_the_filter_refuses_are_left_out(): void {
		$this->insert_meta_keys( [ '_oembed_abc', '_edit_lock', '_oembed_def' ] );

		$batches = $this->get_filtered_batches( 10 );

		$this->assertSame(
			[
				1 => 1,
				3 => 3,
			],
			iterator_to_array( $batches )
		);
		$this->assertCount( 2, $batches );
	}

	public function test_a_page_the_filter_empties_does_not_end_the_walk(): void {
		$this->insert_meta_keys( [ '_edit_lock', '_edit_last', '_thumbnail_id', '_wp_old_slug', '_oembed_abc' ] );

		$batches = iterator_to_array( $this->get_filtered_batches( 2 )->read_batches(), false );

		// Never an empty batch: the two first pages yield nothing.
		$this->assertCount( 1, $batches );
		$this->assertSame( [ 5 ], $batches[0]->ids );
	}

	public function test_a_like_pattern_survives_the_query_of_the_walk(): void {
		$this->insert_meta_keys( [ '_oembed_abc', 'xoembedxabc', '100%_sure' ] );

		$batches = new IdBatches(
			$this->wpdb,
			'm.meta_id',
			'wp_postmeta AS m',
			$this->wpdb->prepare( 'm.meta_key LIKE %s', $this->wpdb->esc_like( '_oembed_' ) . '%' ),
			10
		);

		// An underscore is not "any character" once escaped.
		$this->assertSame( [ 1 => 1 ], iterator_to_array( $batches ) );
	}

	public function test_zero_is_an_id(): void {
		// The term relationships of a post 0: counted, they have to be walked too.
		$this->insert_posts( [ 0, 1, 2 ] );

		$batches = $this->get_batches( 2 );

		$this->assertSame( [ 0, 1, 2 ], iterator_to_array( $batches, false ) );
		$this->assertCount( 3, $batches );
	}

	public function test_a_query_that_fails_is_not_the_end_of_the_walk(): void {
		$this->insert_posts( [ 1, 2, 3 ] );
		$batches = $this->get_batches( 2 );
		$this->wpdb->query( 'ALTER TABLE wp_posts RENAME TO wp_posts_gone' );

		try {
			iterator_to_array( $batches );
			$this->fail( 'A failed query should not be taken for an empty page.' );
		} catch ( QueryException $exception ) {
			$this->assertStringStartsWith( 'Database error: ', $exception->getMessage() );
		}

		$this->expectException( QueryException::class );

		count( $batches );
	}

	public function test_an_empty_table_yields_nothing(): void {
		$batches = $this->get_batches( 2 );

		$this->assertSame( [], iterator_to_array( $batches ) );
		$this->assertCount( 0, $batches );
	}

	public function test_a_batch_size_below_one_is_refused(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Batch size must be at least 1, got 0.' );

		$this->get_batches( 0 );
	}

	public function test_a_filter_without_its_column_is_refused(): void {
		$this->expectException( InvalidArgumentException::class );

		new IdBatches( $this->wpdb, 'p.ID', 'wp_posts AS p', '1 = 1', 10, false, null, static fn(): bool => true );
	}

	private function get_batches( int $batch_size ): IdBatches {
		return new IdBatches( $this->wpdb, 'p.ID', 'wp_posts AS p', '1 = 1', $batch_size );
	}

	private function get_filtered_batches( int $batch_size ): IdBatches {
		return new IdBatches(
			$this->wpdb,
			'm.meta_id',
			'wp_postmeta AS m',
			'1 = 1',
			$batch_size,
			false,
			'm.meta_key',
			static fn( string $meta_key ): bool => str_starts_with( $meta_key, '_oembed_' )
		);
	}

	/**
	 * @param list<int> $ids
	 */
	private function insert_posts( array $ids, string $post_type = 'post' ): void {
		foreach ( $ids as $id ) {
			$this->wpdb->insert(
				'wp_posts',
				[
					'ID'        => $id,
					'post_type' => $post_type,
				]
			);
		}
	}

	/**
	 * @param list<string> $meta_keys One row each, with IDs from 1.
	 */
	private function insert_meta_keys( array $meta_keys ): void {
		foreach ( $meta_keys as $index => $meta_key ) {
			$this->wpdb->insert(
				'wp_postmeta',
				[
					'meta_id'  => $index + 1,
					'post_id'  => 1,
					'meta_key' => $meta_key,
				]
			);
		}
	}
}
