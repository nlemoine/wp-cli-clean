<?php

namespace n5s\WpCliClean\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use n5s\WpCliClean\AssocArgs;
use n5s\WpCliClean\Batch\Batch;
use n5s\WpCliClean\Batch\IdBatches;
use n5s\WpCliClean\Batch\RevisionBatches;
use n5s\WpCliClean\Batch\UnexpectedQueryResultException;
use n5s\WpCliClean\Deleter\Ancestors;
use n5s\WpCliClean\Memory\RuntimeMemory;
use n5s\WpCliClean\Options;
use n5s\WpCliClean\Task\Task;
use n5s\WpCliClean\TaskRegistry;
use n5s\WpCliClean\Tests\Fake\PagesWpdb;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * The conditions that decide what is deleted, one at a time
 *
 * The ones no other test failed for when they were taken out of the code.
 */
final class DeletionConditionsTest extends TestCase {

	private wpdb $wpdb;

	protected function setUp(): void {
		$this->wpdb = new wpdb();
	}

	public function test_an_attachment_of_the_post_is_not_one_of_its_revisions(): void {
		$this->wpdb->insert( 'wp_posts', [ 'ID' => 1 ] );
		$this->insert_revision( 1, 11, '2026-02-01 00:00:00' );
		$this->insert_revision( 1, 12, '2026-03-01 00:00:00' );
		// A picture uploaded to the post before it was revised: same parent, same status. With
		// --fast, its file would go with it.
		$this->wpdb->insert(
			'wp_posts',
			[
				'ID'            => 5,
				'post_parent'   => 1,
				'post_type'     => 'attachment',
				'post_status'   => 'inherit',
				'post_name'     => 'picture',
				'post_date'     => '2026-01-01 00:00:00',
				'post_date_gmt' => '2026-01-01 00:00:00',
			]
		);

		$this->assertSame( [ 11, 12 ], iterator_to_array( $this->get_revision_batches( 0 ), false ) );
		$this->assertSame( [ 11 ], iterator_to_array( $this->get_revision_batches( 1 ), false ) );
	}

	public function test_the_number_to_keep_still_counts_with_a_date(): void {
		$this->wpdb->insert( 'wp_posts', [ 'ID' => 1 ] );
		$this->insert_revision( 1, 11, '2026-01-01 00:00:00' );
		$this->insert_revision( 1, 12, '2026-01-02 00:00:00' );
		$this->insert_revision( 1, 13, '2026-01-03 00:00:00' );

		// All three are old enough, one is kept.
		$this->assertSame(
			[ 11, 12 ],
			iterator_to_array( $this->get_revision_batches( 1, new DateTimeImmutable( '2026-03-01 00:00:00+00:00' ) ), false )
		);
	}

	public function test_the_date_still_counts_with_a_number_to_keep(): void {
		$this->wpdb->insert( 'wp_posts', [ 'ID' => 1 ] );
		$this->insert_revision( 1, 11, '2026-01-01 00:00:00' );
		$this->insert_revision( 1, 12, '2026-06-01 00:00:00' );
		$this->insert_revision( 1, 13, '2026-06-02 00:00:00' );

		// Two are beyond the one to keep, only one of them is old enough.
		$this->assertSame(
			[ 11 ],
			iterator_to_array( $this->get_revision_batches( 1, new DateTimeImmutable( '2026-03-01 00:00:00+00:00' ) ), false )
		);
	}

	public function test_the_date_of_a_revision_is_its_gmt_one(): void {
		$this->wpdb->insert( 'wp_posts', [ 'ID' => 1 ] );
		// A site at UTC-8: made on March 1st 02:00 GMT, dated February 28th 18:00 there.
		$this->wpdb->insert(
			'wp_posts',
			[
				'ID'            => 11,
				'post_parent'   => 1,
				'post_type'     => 'revision',
				'post_status'   => 'inherit',
				'post_name'     => '1-revision-v1',
				'post_date'     => '2026-02-28 18:00:00',
				'post_date_gmt' => '2026-03-01 02:00:00',
			]
		);

		$batches = new RevisionBatches( $this->wpdb, $this->get_runtime_memory( $this->wpdb ), 10, [], [], null, new DateTimeImmutable( '2026-03-01 00:00:00+00:00' ) );

		$this->assertSame( [], iterator_to_array( $batches, false ) );
	}

	public function test_a_walk_by_a_column_that_is_not_the_key_is_in_ascending_order(): void {
		foreach ( [ 9, 7, 8, 3, 5 ] as $index => $post_id ) {
			$this->wpdb->insert(
				'wp_postmeta',
				[
					'meta_id'  => $index + 1,
					'post_id'  => $post_id,
					'meta_key' => 'color',
				]
			);
		}

		$batches = new IdBatches( $this->wpdb, 'm.post_id', 'wp_postmeta AS m', '1 = 1', 2, true );

		$this->assertSame(
			[ [ 3, 5 ], [ 7, 8 ], [ 9 ] ],
			array_map( static fn( Batch $batch ): array => $batch->ids, iterator_to_array( $batches->read_batches(), false ) )
		);
	}

	public function test_a_condition_with_an_or_doesnt_reach_beyond_the_cursor(): void {
		foreach ( [ [ 1, 'log' ], [ 2, 'trace' ], [ 3, 'post' ], [ 4, 'log' ] ] as [ $id, $post_type ] ) {
			$this->wpdb->insert(
				'wp_posts',
				[
					'ID'        => $id,
					'post_type' => $post_type,
				]
			);
		}

		// Without its brackets, the second half of the condition would be true below the cursor
		// too: the walk would never end.
		$batches = new IdBatches( $this->wpdb, 'p.ID', 'wp_posts AS p', "p.post_type = 'log' OR p.post_type = 'trace'", 1 );

		$this->assertSame( [ 1, 2, 4 ], iterator_to_array( $batches, false ) );
	}

	public function test_a_page_out_of_order_stops_the_walk(): void {
		$wpdb        = new PagesWpdb();
		$wpdb->pages = [ [ [ 5 ], [ 3 ] ] ];

		$this->expectException( UnexpectedQueryResultException::class );

		iterator_to_array( new IdBatches( $wpdb, 'p.ID', 'wp_posts AS p', '1 = 1', 10 ), false );
	}

	public function test_an_id_that_comes_twice_stops_the_walk(): void {
		$wpdb        = new PagesWpdb();
		$wpdb->pages = [ [ [ 5 ], [ 5 ] ] ];

		$this->expectException( UnexpectedQueryResultException::class );

		iterator_to_array( new IdBatches( $wpdb, 'p.ID', 'wp_posts AS p', '1 = 1', 10 ), false );
	}

	public function test_posts_out_of_order_stop_the_walk_of_revisions(): void {
		$wpdb           = new PagesWpdb();
		$wpdb->only_for = 'GROUP BY r.post_parent';
		$wpdb->pages    = [ [ [ 2, 'post', 3 ], [ 1, 'post', 3 ] ] ];

		$this->expectException( UnexpectedQueryResultException::class );

		iterator_to_array( new RevisionBatches( $wpdb, $this->get_runtime_memory( $wpdb ), 10, [], [], 5 ), false );
	}

	public function test_a_task_of_a_named_group_can_be_skipped(): void {
		$registry = new TaskRegistry();
		foreach ( [ 'posts', 'orphans:postmeta', 'orphans:usermeta' ] as $name ) {
			$registry->register( new FakeTask( $name ) );
		}

		$this->assertSame(
			[ 'orphans:postmeta' ],
			array_map( static fn( Task $task ): string => $task->get_name(), $registry->get_tasks( [ 'orphans' ], [ 'orphans:usermeta' ], true ) )
		);
	}

	public function test_the_tasks_of_a_named_group_run_whether_in_all_or_not(): void {
		$registry = new TaskRegistry();
		$registry->register( new FakeTask( 'duplicates:postmeta', false ) );
		$registry->register( new FakeTask( 'duplicates:usermeta', false ) );

		$this->assertCount( 2, $registry->get_tasks( [ 'duplicates' ], [], true ) );
	}

	public function test_a_task_can_ask_to_run_after_its_own_group(): void {
		$registry = new TaskRegistry();
		$registry->register( new FakeTask( 'logs:old', true, [ 'logs' ] ) );
		$registry->register( new FakeTask( 'logs:new' ) );

		// It waits for the others of the group, not for itself.
		$this->assertCount( 2, $registry->get_all() );
	}

	public function test_a_period_given_as_nothing_is_refused(): void {
		// `--older-than="$AGE"` in a script where `$AGE` is not set.
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( '--older-than: "" is not a period' );

		( new AssocArgs( [ 'older-than' => '' ] ) )->get_before( new DateTimeImmutable( '2026-06-15 12:00:00' ) );
	}

	public function test_children_go_past_every_deleted_ancestor(): void {
		// 1 > 2 > 3 > 4 > 5: 2, 3 and 4 are deleted.
		$parents = [
			2 => 1,
			3 => 2,
			4 => 3,
		];

		$this->assertSame( 1, Ancestors::get_closest( $parents, 4 ) );
	}

	public function test_each_flag_is_read_from_its_own_option(): void {
		$options = Options::from_assoc_args( new AssocArgs( [ 'dry-run' => true ] ) );
		$this->assertSame( [ true, false, false, false ], [ $options->dry_run, $options->yes, $options->fast, $options->network ] );

		$options = Options::from_assoc_args( new AssocArgs( [ 'yes' => true ] ) );
		$this->assertSame( [ false, true, false, false ], [ $options->dry_run, $options->yes, $options->fast, $options->network ] );
	}

	private function get_revision_batches( int $keep, ?DateTimeImmutable $before = null ): RevisionBatches {
		return new RevisionBatches( $this->wpdb, $this->get_runtime_memory( $this->wpdb ), 10, [], [], $keep, $before );
	}

	private function get_runtime_memory( wpdb $wpdb ): RuntimeMemory {
		return new RuntimeMemory( static fn(): ?object => null, static fn(): bool => false, $wpdb );
	}

	private function insert_revision( int $post_id, int $id, string $date ): void {
		$this->wpdb->insert(
			'wp_posts',
			[
				'ID'            => $id,
				'post_parent'   => $post_id,
				'post_type'     => 'revision',
				'post_status'   => 'inherit',
				'post_name'     => "{$post_id}-revision-v1",
				'post_date'     => $date,
				'post_date_gmt' => $date,
			]
		);
	}
}
