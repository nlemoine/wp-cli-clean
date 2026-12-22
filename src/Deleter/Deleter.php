<?php

namespace n5s\WpCliClean\Deleter;

/**
 * Deletes the items of a batch
 *
 * A task has two: one going through WordPress functions, one item at a
 * time, and (unless it can't be done safely) one running direct queries on
 * the whole batch, for `--fast`.
 */
interface Deleter {

	/**
	 * @param non-empty-list<int> $ids
	 */
	public function delete( array $ids ): Result;
}
