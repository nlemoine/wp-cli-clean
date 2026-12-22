<?php

namespace n5s\WpCliClean\Batch;

use Countable;
use IteratorAggregate;

/**
 * A walk over the IDs of what a task deletes, one batch at a time
 *
 * Memory stays flat however many there are. Lazy: nothing is queried until
 * it is iterated, and it can be iterated again.
 *
 * Iterating yields the IDs one by one, `read_batches()` yields them grouped.
 * `count()` gives the total, for a progress bar or `wp clean status`.
 *
 * What every implementation guarantees:
 * - a batch is never empty;
 * - the walk never asks again for what it already yielded: an ID that could
 *   not be deleted is passed, the walk still ends;
 * - what was deleted since the walk started, by the caller or by anything
 *   else, doesn't shift the next batches.
 *
 * @extends IteratorAggregate<int, int>
 */
interface Batches extends IteratorAggregate, Countable {

	/**
	 * @return iterable<int, Batch>
	 */
	public function read_batches(): iterable;

	/**
	 * How many IDs the walk visits
	 *
	 * Can cost a query, or a whole walk: call it when a total is needed.
	 */
	public function count(): int;
}
