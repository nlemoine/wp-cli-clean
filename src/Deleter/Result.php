<?php

namespace n5s\WpCliClean\Deleter;

/**
 * What became of a batch
 */
final readonly class Result {

	/**
	 * @param int $deleted How many items were deleted.
	 * @param list<int> $failed The IDs that could not be deleted: they are still there.
	 * @param list<int> $kept The IDs nothing was done with: they are no longer what the task deletes, or
	 *                        they were gone when their turn came. Not a failure.
	 */
	public function __construct(
		public int $deleted,
		public array $failed = [],
		public array $kept = [],
	) {
	}
}
