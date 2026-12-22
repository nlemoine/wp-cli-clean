<?php

namespace n5s\WpCliClean\Tests;

use InvalidArgumentException;
use n5s\WpCliClean\Task\Task;
use n5s\WpCliClean\TaskRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The tasks `wp clean status` lists and `wp clean run` runs.
 */
final class TaskRegistryTest extends TestCase {

	public function test_tasks_run_in_the_order_they_were_registered(): void {
		$registry = self::get_registry( [ new FakeTask( 'posts' ), new FakeTask( 'comments' ), new FakeTask( 'transients' ) ] );

		$this->assertSame( [ 'posts', 'comments', 'transients' ], self::get_names( $registry->get_all() ) );
	}

	public function test_a_task_runs_after_the_ones_it_asks_to(): void {
		$registry = self::get_registry(
			[
				new FakeTask( 'terms', true, [ 'orphans' ] ),
				new FakeTask( 'orphans:postmeta', true, [ 'posts', 'comments' ] ),
				new FakeTask( 'orphans:commentmeta', true, [ 'posts', 'comments' ] ),
				new FakeTask( 'posts' ),
				new FakeTask( 'comments' ),
			]
		);

		// A group stands for each of its tasks.
		$this->assertSame(
			[ 'posts', 'comments', 'orphans:postmeta', 'orphans:commentmeta', 'terms' ],
			self::get_names( $registry->get_all() )
		);
	}

	public function test_a_task_asked_to_run_after_one_that_is_not_there_just_runs(): void {
		$registry = self::get_registry( [ new FakeTask( 'orphans:postmeta', true, [ 'posts', 'woocommerce' ] ), new FakeTask( 'posts' ) ] );

		$this->assertSame( [ 'orphans:postmeta' ], self::get_names( $registry->get_tasks( [ 'orphans:postmeta' ] ) ) );
		$this->assertSame( [ 'posts', 'orphans:postmeta' ], self::get_names( $registry->get_all() ) );
	}

	public function test_tasks_that_ask_to_run_after_each_other_are_refused(): void {
		$registry = self::get_registry( [ new FakeTask( 'first', true, [ 'second' ] ), new FakeTask( 'second', true, [ 'first' ] ) ] );

		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Tasks ask to run after each other: first, second.' );

		$registry->get_all();
	}

	public function test_a_name_stands_for_a_task_or_for_a_group(): void {
		$registry = self::get_registry(
			[
				new FakeTask( 'transients' ),
				new FakeTask( 'transients:network' ),
				new FakeTask( 'orphans:postmeta' ),
				new FakeTask( 'orphans:usermeta' ),
			]
		);

		$this->assertSame( [ 'orphans:postmeta', 'orphans:usermeta' ], self::get_names( $registry->get( 'orphans' ) ) );
		$this->assertSame( [ 'orphans:usermeta' ], self::get_names( $registry->get( 'orphans:usermeta' ) ) );
		// The task of that name, and the ones of the group of that name.
		$this->assertSame( [ 'transients', 'transients:network' ], self::get_names( $registry->get( 'transients' ) ) );
		$this->assertSame( [], $registry->get( 'orphan' ) );
		$this->assertSame( [], $registry->get( 'usermeta' ) );
	}

	public function test_named_tasks_run_in_their_order_and_once(): void {
		$registry = self::get_registry(
			[
				new FakeTask( 'posts' ),
				new FakeTask( 'orphans:postmeta', true, [ 'posts' ] ),
				new FakeTask( 'orphans:usermeta', true, [ 'posts' ] ),
			]
		);

		$this->assertSame(
			[ 'posts', 'orphans:postmeta', 'orphans:usermeta' ],
			self::get_names( $registry->get_tasks( [ 'orphans:usermeta', 'orphans', 'posts' ] ) )
		);
	}

	public function test_without_names_every_task_is_wanted_or_only_the_ones_of_all(): void {
		$registry = self::get_registry( [ new FakeTask( 'posts' ), new FakeTask( 'terms', false ), new FakeTask( 'comments' ) ] );

		$this->assertSame( [ 'posts', 'terms', 'comments' ], self::get_names( $registry->get_tasks() ) );
		$this->assertSame( [ 'posts', 'comments' ], self::get_names( $registry->get_tasks( [], [], true ) ) );
		// A task that is named runs.
		$this->assertSame( [ 'terms' ], self::get_names( $registry->get_tasks( [ 'terms' ], [], true ) ) );
	}

	public function test_tasks_and_groups_can_be_skipped(): void {
		$registry = self::get_registry(
			[
				new FakeTask( 'posts' ),
				new FakeTask( 'orphans:postmeta' ),
				new FakeTask( 'orphans:usermeta' ),
				new FakeTask( 'comments' ),
			]
		);

		$this->assertSame( [ 'posts', 'orphans:postmeta', 'comments' ], self::get_names( $registry->get_tasks( [], [ 'orphans:usermeta' ] ) ) );
		$this->assertSame( [ 'posts' ], self::get_names( $registry->get_tasks( [], [ 'orphans', 'comments' ] ) ) );
	}

	public function test_the_names_that_stand_for_nothing_are_told_apart(): void {
		$registry = self::get_registry( [ new FakeTask( 'posts' ), new FakeTask( 'orphans:postmeta' ) ] );

		// A task, a group, and neither: what the site of a network leaves out, its plugins are not the ones of the others.
		$this->assertSame( [ 'logs', 'postmeta' ], $registry->get_unknown( [ 'posts', 'logs', 'orphans', 'orphans:postmeta', 'postmeta' ] ) );
		$this->assertSame( [], $registry->get_unknown( [] ) );
	}

	public function test_a_name_that_stands_for_nothing_is_refused(): void {
		$registry = self::get_registry( [ new FakeTask( 'posts' ) ] );

		try {
			$registry->get_tasks( [ 'post' ] );
			$this->fail( 'An unknown task should not be taken for no task.' );
		} catch ( InvalidArgumentException $exception ) {
			$this->assertSame( 'There is no "post" task. `wp clean status` lists them.', $exception->getMessage() );
		}

		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'There is no "post" task to skip. `wp clean status` lists them.' );

		$registry->get_tasks( [], [ 'post' ] );
	}

	public function test_a_name_is_taken_once(): void {
		$registry = self::get_registry( [ new FakeTask( 'posts' ) ] );

		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Task "posts" is already registered.' );

		$registry->register( new FakeTask( 'posts' ) );
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function invalid_name_provider(): iterable {
		yield 'nothing' => [ '' ];
		yield 'upper case' => [ 'Posts' ];
		yield 'a space' => [ 'old posts' ];
		yield 'an underscore' => [ 'old_posts' ];
		yield 'two colons' => [ 'orphans:meta:post' ];
		yield 'a group without a task' => [ 'orphans:' ];
		yield 'what would be read as an option' => [ '--all' ];
	}

	/**
	 * @dataProvider invalid_name_provider
	 */
	#[DataProvider( 'invalid_name_provider' )]
	public function test_a_name_is_made_of_lower_case_letters_digits_and_dashes( string $name ): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( sprintf( 'Task name "%s" must be made of', $name ) );

		( new TaskRegistry() )->register( new FakeTask( $name ) );
	}

	/**
	 * @param list<Task> $tasks
	 */
	private static function get_registry( array $tasks ): TaskRegistry {
		$registry = new TaskRegistry();
		foreach ( $tasks as $task ) {
			$registry->register( $task );
		}

		return $registry;
	}

	/**
	 * @param list<Task> $tasks
	 * @return list<string>
	 */
	private static function get_names( array $tasks ): array {
		return array_map( static fn( Task $task ): string => $task->get_name(), $tasks );
	}
}
