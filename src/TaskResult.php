<?php

namespace n5s\WpCliClean;

/**
 * What became of the items of a task
 */
final readonly class TaskResult {

	/**
	 * How many IDs of items that could not be deleted are kept, to be shown
	 */
	public const MAX_FAILED_IDS = 20;

	/**
	 * @param string $task Name of the task.
	 * @param int $found How many items the task had to delete.
	 * @param int $deleted How many were deleted: none in a dry run.
	 * @param int $failed How many could not be deleted.
	 * @param list<int> $failed_ids The IDs of the first ones that could not.
	 * @param string|null $skipped Why the task had nothing it could do, when that is the case.
	 */
	public function __construct(
		public string $task,
		public int $found = 0,
		public int $deleted = 0,
		public int $failed = 0,
		public array $failed_ids = [],
		public ?string $skipped = null,
	) {
	}

	/**
	 * @return array{task: string, found: int, deleted: int, failed: int}
	 */
	public function to_array(): array {
		return [
			'task'    => $this->task,
			'found'   => $this->found,
			'deleted' => $this->deleted,
			'failed'  => $this->failed,
		];
	}
}
