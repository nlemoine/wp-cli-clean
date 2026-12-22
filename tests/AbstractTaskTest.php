<?php

namespace n5s\WpCliClean\Tests;

use LogicException;
use n5s\WpCliClean\Batch\Batches;
use n5s\WpCliClean\Deleter\Deleter;
use n5s\WpCliClean\Scope;
use n5s\WpCliClean\Task\AbstractTask;
use n5s\WpCliClean\Task\Task;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * What the task of a plugin extends.
 */
final class AbstractTaskTest extends TestCase {

	public function test_a_task_that_only_says_what_it_deletes_is_a_careful_one(): void {
		$task = self::get_task();

		// No table to tell a share of, no --fast, not part of --all, in no order, on one site.
		$this->assertNull( $task->get_table() );
		$this->assertNull( $task->get_sql_deleter() );
		$this->assertFalse( $task->is_in_all() );
		$this->assertSame( [], $task->get_after() );
		$this->assertFalse( $task->is_network_wide() );
	}

	public function test_it_leaves_a_task_only_what_no_default_can_answer(): void {
		// A method added to the interface without its default here would break every task of a plugin:
		// that is what the class is for.
		$abstract = array_map(
			static fn( ReflectionMethod $method ): string => $method->getName(),
			array_filter(
				( new ReflectionClass( AbstractTask::class ) )->getMethods(),
				static fn( ReflectionMethod $method ): bool => $method->isAbstract()
			)
		);
		sort( $abstract );

		$this->assertSame( [ 'get_api_deleter', 'get_batches', 'get_description', 'get_name' ], $abstract );
	}

	private static function get_task(): Task {
		return new class() extends AbstractTask {

			public function get_name(): string {
				return 'logs';
			}

			public function get_description(): string {
				return 'Log entries.';
			}

			public function get_batches( Scope $scope ): Batches {
				throw new LogicException( 'This task is not meant to run.' );
			}

			public function get_api_deleter(): Deleter {
				throw new LogicException( 'This task is not meant to run.' );
			}
		};
	}
}
