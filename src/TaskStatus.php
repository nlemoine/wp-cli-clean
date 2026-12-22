<?php

namespace n5s\WpCliClean;

use n5s\WpCliClean\Task\Task;

/**
 * What a task would delete with its settings
 */
final readonly class TaskStatus {

	/**
	 * @param string $task Name of the task.
	 * @param int $items How many items it would delete.
	 * @param string|null $table The table they are rows of, when they are the rows of one table.
	 * @param int|null $rows How many rows the table has.
	 * @param string $description What the task deletes.
	 * @param string|null $skipped Why the task has nothing it can do, when that is the case.
	 */
	public function __construct(
		public string $task,
		public int $items,
		public ?string $table,
		public ?int $rows,
		public string $description,
		public ?string $skipped = null,
	) {
	}

	/**
	 * @param RowCounts $row_counts The rows of the tables, counted once for all the tasks of a command.
	 * @throws QueryException When the items or the rows can't be counted.
	 */
	public static function from_task( Task $task, Scope $scope, RowCounts $row_counts ): self {
		$skipped = null;

		try {
			$items = $task->get_batches( $scope )->count();
		} catch ( SkippedException $exception ) {
			$items   = 0;
			$skipped = $exception->getMessage();
		}

		$table = $task->get_table();
		$rows  = null === $table ? null : $row_counts->get( $table );

		return new self( $task->get_name(), $items, $table, $rows, $task->get_description(), $skipped );
	}

	/**
	 * Get the row `wp clean status` prints
	 *
	 * What is not known is null, not an empty string or a zero: the items
	 * of a task are not always the rows of one table, and an empty table
	 * has no share to tell.
	 *
	 * @return array{task: string, items: int, table: string|null, rows: int|null, percent: float|null, description: string}
	 */
	public function to_array(): array {
		return [
			'task'        => $this->task,
			'items'       => $this->items,
			'table'       => $this->table,
			'rows'        => $this->rows,
			'percent'     => null !== $this->rows && $this->rows > 0 ? round( 100 * $this->items / $this->rows, 1 ) : null,
			'description' => $this->description,
		];
	}
}
