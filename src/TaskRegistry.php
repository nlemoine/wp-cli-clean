<?php

namespace n5s\WpCliClean;

use InvalidArgumentException;
use n5s\WpCliClean\Task\Task;

/**
 * The tasks `wp clean status` lists and `wp clean run` runs
 *
 * Of this class, only {@see self::register()} is part of what the package
 * promises: it is what a plugin is given the registry for. The other
 * methods are the ones of the commands, and can change in any version.
 */
final class TaskRegistry {

	/**
	 * @var array<string, Task>
	 */
	private array $tasks = [];

	/**
	 * @throws InvalidArgumentException When the name is not valid or already taken.
	 */
	public function register( Task $task ): void {
		$name = $task->get_name();

		if ( 1 !== preg_match( '/^[a-z0-9][a-z0-9-]*(:[a-z0-9][a-z0-9-]*)?$/', $name ) ) {
			throw new InvalidArgumentException( sprintf( 'Task name "%s" must be made of lower case letters, digits and dashes, with at most one colon.', $name ) );
		}

		if ( isset( $this->tasks[ $name ] ) ) {
			throw new InvalidArgumentException( sprintf( 'Task "%s" is already registered.', $name ) );
		}

		$this->tasks[ $name ] = $task;
	}

	/**
	 * Get every task, in the order they run
	 *
	 * @return list<Task>
	 *
	 * @internal
	 */
	public function get_all(): array {
		return $this->sort( array_values( $this->tasks ) );
	}

	/**
	 * Get the tasks a name stands for: the task of that name and the tasks of that group
	 *
	 * @return list<Task> Empty when the name stands for nothing.
	 *
	 * @internal
	 */
	public function get( string $name ): array {
		return $this->sort(
			array_values(
				array_filter(
					$this->tasks,
					static fn( Task $task ): bool => $task->get_name() === $name || str_starts_with( $task->get_name(), $name . ':' )
				)
			)
		);
	}

	/**
	 * Get the names that stand for nothing: neither a task nor a group
	 *
	 * @param list<string> $names
	 * @return list<string>
	 *
	 * @internal
	 */
	public function get_unknown( array $names ): array {
		return array_values( array_filter( $names, fn( string $name ): bool => [] === $this->get( $name ) ) );
	}

	/**
	 * Get the tasks names stand for, in the order they run
	 *
	 * @param list<string> $names Names of tasks or of groups; none for every task.
	 * @param list<string> $skip Names of tasks or of groups to leave out.
	 * @param bool $only_in_all Without names, whether to leave out the tasks `--all` doesn't run.
	 * @return list<Task>
	 * @throws InvalidArgumentException When a name stands for nothing.
	 *
	 * @internal
	 */
	public function get_tasks( array $names = [], array $skip = [], bool $only_in_all = false ): array {
		$tasks = [];

		if ( [] === $names ) {
			$tasks = array_filter( $this->tasks, static fn( Task $task ): bool => ! $only_in_all || $task->is_in_all() );
		}

		foreach ( $names as $name ) {
			$named = $this->get( $name );
			if ( [] === $named ) {
				throw new InvalidArgumentException( sprintf( 'There is no "%s" task. `wp clean status` lists them.', $name ) );
			}

			foreach ( $named as $task ) {
				$tasks[ $task->get_name() ] = $task;
			}
		}

		foreach ( $skip as $name ) {
			$skipped = $this->get( $name );
			if ( [] === $skipped ) {
				throw new InvalidArgumentException( sprintf( 'There is no "%s" task to skip. `wp clean status` lists them.', $name ) );
			}

			foreach ( $skipped as $task ) {
				unset( $tasks[ $task->get_name() ] );
			}
		}

		// In the order they were registered, whatever the order they were named in.
		return $this->sort( array_values( array_intersect_key( $this->tasks, $tasks ) ) );
	}

	/**
	 * Sorts tasks so that each comes after the ones it asks to run after
	 *
	 * Otherwise in the order they were registered. A task asked to run
	 * after one that is not in the list just runs.
	 *
	 * @param list<Task> $tasks
	 * @return list<Task>
	 * @throws InvalidArgumentException When tasks ask to run after each other.
	 *
	 * @internal
	 */
	public function sort( array $tasks ): array {
		$sorted  = [];
		$pending = $tasks;

		while ( [] !== $pending ) {
			$remaining = [];

			foreach ( $pending as $task ) {
				if ( self::has_to_wait( $task, $pending ) ) {
					$remaining[] = $task;
				} else {
					$sorted[] = $task;
				}
			}

			if ( count( $remaining ) === count( $pending ) ) {
				throw new InvalidArgumentException(
					sprintf(
						'Tasks ask to run after each other: %s.',
						implode( ', ', array_map( static fn( Task $task ): string => $task->get_name(), $remaining ) )
					)
				);
			}

			$pending = $remaining;
		}

		return $sorted;
	}

	/**
	 * Whether a task has to wait for another one of the list
	 *
	 * @param list<Task> $pending
	 */
	private static function has_to_wait( Task $task, array $pending ): bool {
		foreach ( $task->get_after() as $after ) {
			foreach ( $pending as $other ) {
				if ( $other === $task ) {
					continue;
				}

				$name = $other->get_name();
				if ( $name === $after || str_starts_with( $name, $after . ':' ) ) {
					return true;
				}
			}
		}

		return false;
	}
}
