<?php

namespace n5s\WpCliClean\Batch;

/**
 * One batch of a {@see Batches} walk
 */
final readonly class Batch {

	/**
	 * @param non-empty-list<int> $ids
	 */
	public function __construct( public array $ids ) {
	}
}
