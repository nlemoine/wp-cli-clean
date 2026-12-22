<?php

namespace n5s\WpCliClean\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use n5s\WpCliClean\Batch\Batch;
use n5s\WpCliClean\Batch\RevisionBatches;
use n5s\WpCliClean\Memory\RuntimeMemory;
use n5s\WpCliClean\QueryException;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * Which revisions are in excess, post by post.
 */
final class RevisionBatchesTest extends TestCase {

	private wpdb $wpdb;

	protected function setUp(): void {
		$this->wpdb = new wpdb();
	}

	public function test_the_oldest_revisions_beyond_the_number_to_keep_are_in_excess(): void {
		$revisions = self::get_revisions( 7, [ 11, 12, 13, 14, 15 ] );

		$this->assertSame( [ 11, 12, 13 ], RevisionBatches::get_excess( 7, $revisions, 2 ) );
		$this->assertSame( [ 11, 12, 13, 14, 15 ], RevisionBatches::get_excess( 7, $revisions, 0 ) );
		$this->assertSame( [], RevisionBatches::get_excess( 7, $revisions, 5 ) );
		$this->assertSame( [], RevisionBatches::get_excess( 7, $revisions, 50 ) );
	}

	public function test_an_autosave_is_kept_and_counts_among_the_kept_ones(): void {
		$revisions                 = self::get_revisions( 7, [ 11, 12, 13, 14 ] );
		$revisions[1]['post_name'] = '7-autosave-v1';

		// As WordPress does when it saves a revision: two to delete, one of them is spared.
		$this->assertSame( [ 11 ], RevisionBatches::get_excess( 7, $revisions, 2 ) );
		$this->assertSame( [ 11, 12 ], RevisionBatches::get_excess( 7, $revisions, 2, null, true ) );
	}

	public function test_the_autosave_of_another_post_is_not_one(): void {
		$revisions                 = self::get_revisions( 7, [ 11, 12 ] );
		$revisions[0]['post_name'] = '17-autosave-v1';

		$this->assertSame( [ 11, 12 ], RevisionBatches::get_excess( 7, $revisions, 0 ) );
	}

	public function test_a_revision_has_to_be_beyond_the_number_to_keep_and_old_enough(): void {
		$revisions = [
			self::get_revision( 7, 11, '2026-01-01 00:00:00' ),
			self::get_revision( 7, 12, '2026-02-01 00:00:00' ),
			self::get_revision( 7, 13, '2026-03-01 00:00:00' ),
			self::get_revision( 7, 14, '2026-04-01 00:00:00' ),
		];

		// Old enough, but among the kept ones.
		$this->assertSame( [ 11 ], RevisionBatches::get_excess( 7, $revisions, 3, '2026-03-15 00:00:00' ) );
		// Beyond the number to keep, but too recent.
		$this->assertSame( [ 11 ], RevisionBatches::get_excess( 7, $revisions, 1, '2026-02-01 00:00:00' ) );
		// The date alone.
		$this->assertSame( [ 11, 12, 13 ], RevisionBatches::get_excess( 7, $revisions, 0, '2026-03-15 00:00:00' ) );
	}

	public function test_the_walk_goes_post_by_post_in_batches(): void {
		$this->insert_post( 1 );
		$this->insert_post( 2 );
		$this->insert_post( 3 );
		$this->insert_revisions( 1, [ 11, 12, 13 ] );
		$this->insert_revisions( 2, [ 21 ] );
		$this->insert_revisions( 3, [ 31, 32, 33, 34 ] );

		$batches = iterator_to_array( $this->get_batches( 2, [], [], 1 )->read_batches(), false );

		$this->assertSame(
			[ [ 11, 12 ], [ 31, 32 ], [ 33 ] ],
			array_map( static fn( Batch $batch ): array => $batch->ids, $batches )
		);
	}

	public function test_the_walk_counts_what_it_would_yield(): void {
		$this->insert_post( 1 );
		$this->insert_revisions( 1, [ 11, 12, 13 ] );

		$this->assertCount( 2, $this->get_batches( 10, [], [], 1 ) );
		$this->assertCount( 3, $this->get_batches( 10, [], [], 0 ) );
		$this->assertCount( 0, $this->get_batches( 10, [], [], 3 ) );
	}

	public function test_deleting_a_batch_does_not_shift_the_next_ones(): void {
		foreach ( [ 1, 2, 3 ] as $post_id ) {
			$this->insert_post( $post_id );
			$this->insert_revisions( $post_id, [ $post_id * 10 + 1, $post_id * 10 + 2 ] );
		}

		$seen = [];
		foreach ( $this->get_batches( 1, [], [], 0 )->read_batches() as $batch ) {
			array_push( $seen, ...$batch->ids );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- integers, and the stand-in for wpdb.
			$this->wpdb->query( 'DELETE FROM wp_posts WHERE ID IN ( ' . implode( ', ', $batch->ids ) . ' )' );
		}

		$this->assertSame( [ 11, 12, 21, 22, 31, 32 ], $seen );
	}

	public function test_only_the_revisions_of_the_given_posts_are_walked(): void {
		foreach ( [ 1, 2, 3 ] as $post_id ) {
			$this->insert_post( $post_id );
			$this->insert_revisions( $post_id, [ $post_id * 10 + 1 ] );
		}

		$this->assertSame(
			[
				11 => 11,
				31 => 31,
			],
			iterator_to_array( $this->get_batches( 10, [ 1, 3 ], [], 0 ) )
		);
	}

	public function test_only_the_revisions_of_posts_of_the_given_types_are_walked(): void {
		$this->insert_post( 1, 'post' );
		$this->insert_post( 2, 'page' );
		$this->insert_revisions( 1, [ 11 ] );
		$this->insert_revisions( 2, [ 21 ] );

		$this->assertSame( [ 21 => 21 ], iterator_to_array( $this->get_batches( 10, [], [ 'page' ], 0 ) ) );
	}

	public function test_a_revision_whose_post_is_gone_is_not_one_in_excess(): void {
		$this->insert_revisions( 9, [ 91, 92 ] );

		// An orphan, which another task deletes.
		$this->assertSame( [], iterator_to_array( $this->get_batches( 10, [], [], 0 ) ) );
	}

	public function test_a_revision_with_another_status_is_not_one_for_wordpress(): void {
		$this->insert_post( 1 );
		$this->insert_revisions( 1, [ 11, 12 ] );
		$this->insert_revisions( 1, [ 13, 14 ], '2026-01-02 00:00:00', 'trash' );

		// As wp_get_post_revisions(): neither deleted, nor counted among the ones the post keeps.
		$this->assertSame( [ 11 => 11 ], iterator_to_array( $this->get_batches( 10, [], [], 1 ) ) );
	}

	public function test_a_post_whose_only_revisions_have_another_status_is_not_read(): void {
		$this->insert_post( 1 );
		$this->insert_post( 2 );
		$this->insert_revisions( 1, [ 11, 12 ] );
		$this->insert_revisions( 2, [ 21, 22 ], '2026-01-01 00:00:00', 'trash' );

		$this->assertSame(
			[
				11 => 11,
				12 => 12,
			],
			iterator_to_array( $this->get_batches( 10, [], [], 0 ) )
		);

		// Counted as they are read: a post without a revision WordPress knows is not asked for its own.
		$this->assertSame(
			[],
			array_filter( $this->wpdb->log, static fn( string $query ): bool => str_contains( $query, 'post_parent = 2' ) )
		);
	}

	public function test_the_oldest_revisions_are_the_ones_made_first_not_the_ones_stored_first(): void {
		$this->insert_post( 1 );
		// An import, or a restored backup: the IDs don't follow the dates.
		$this->insert_revisions( 1, [ 11 ], '2026-03-01 00:00:00' );
		$this->insert_revisions( 1, [ 12 ], '2026-01-01 00:00:00' );
		$this->insert_revisions( 1, [ 13 ], '2026-02-01 00:00:00' );

		// As wp_save_post_revision() trims: by date, the most recent one is kept.
		$this->assertSame( [ 12, 13 ], array_values( iterator_to_array( $this->get_batches( 10, [], [], 1 ) ) ) );
	}

	public function test_a_date_alone_tells_which_revisions_go(): void {
		$this->insert_post( 1 );
		$this->insert_revisions( 1, [ 11, 12 ], '2026-01-01 00:00:00' );
		$this->insert_revisions( 1, [ 13 ], '2026-06-01 00:00:00' );

		$batches = new RevisionBatches(
			$this->wpdb,
			$this->get_runtime_memory(),
			10,
			[],
			[],
			null,
			// Midnight in Paris is still the day before in GMT, which the revisions are dated in.
			new DateTimeImmutable( '2026-01-01 00:30:00+01:00' )
		);

		$this->assertSame( [], iterator_to_array( $batches ) );

		$batches = new RevisionBatches( $this->wpdb, $this->get_runtime_memory(), 10, [], [], null, new DateTimeImmutable( '2026-03-01 00:00:00+00:00' ) );

		$this->assertSame(
			[
				11 => 11,
				12 => 12,
			],
			iterator_to_array( $batches )
		);
	}

	public function test_a_query_that_fails_is_not_the_end_of_the_walk(): void {
		$this->insert_post( 1 );
		$this->insert_revisions( 1, [ 11, 12 ] );
		$this->wpdb->query( 'ALTER TABLE wp_posts RENAME TO wp_posts_gone' );

		$this->expectException( QueryException::class );
		$this->expectExceptionMessage( 'Database error: ' );

		iterator_to_array( $this->get_batches( 10, [], [], 0 ) );
	}

	public function test_a_negative_number_to_keep_is_refused(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'The number of revisions to keep must not be negative, got -1.' );

		$this->get_batches( 10, [], [], -1 );
	}

	public function test_a_batch_size_below_one_is_refused(): void {
		$this->expectException( InvalidArgumentException::class );

		$this->get_batches( 0, [], [], 1 );
	}

	/**
	 * @param list<int> $post_ids
	 * @param list<string> $post_types
	 */
	private function get_batches( int $batch_size, array $post_ids, array $post_types, int $keep ): RevisionBatches {
		return new RevisionBatches( $this->wpdb, $this->get_runtime_memory(), $batch_size, $post_ids, $post_types, $keep );
	}

	private function get_runtime_memory(): RuntimeMemory {
		return new RuntimeMemory( static fn(): ?object => null, static fn(): bool => false, $this->wpdb );
	}

	private function insert_post( int $id, string $post_type = 'post' ): void {
		$this->wpdb->insert(
			'wp_posts',
			[
				'ID'        => $id,
				'post_type' => $post_type,
			]
		);
	}

	/**
	 * @param list<int> $ids In the order they were made.
	 */
	private function insert_revisions( int $post_id, array $ids, string $date = '2026-01-01 00:00:00', string $post_status = 'inherit' ): void {
		foreach ( $ids as $id ) {
			$this->wpdb->insert(
				'wp_posts',
				[
					'ID'            => $id,
					'post_parent'   => $post_id,
					'post_type'     => 'revision',
					'post_status'   => $post_status,
					'post_name'     => "{$post_id}-revision-v1",
					'post_date'     => $date,
					'post_date_gmt' => $date,
				]
			);
		}
	}

	/**
	 * @param list<int> $ids In the order they were made.
	 * @return list<array{ID: int, post_name: string, post_date_gmt: string}>
	 */
	private static function get_revisions( int $post_id, array $ids ): array {
		return array_map( static fn( int $id ): array => self::get_revision( $post_id, $id, '2026-01-01 00:00:00' ), $ids );
	}

	/**
	 * @return array{ID: int, post_name: string, post_date_gmt: string}
	 */
	private static function get_revision( int $post_id, int $id, string $date ): array {
		return [
			'ID'            => $id,
			'post_name'     => "{$post_id}-revision-v1",
			'post_date_gmt' => $date,
		];
	}
}
