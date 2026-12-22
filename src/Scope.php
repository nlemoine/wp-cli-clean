<?php

namespace n5s\WpCliClean;

use InvalidArgumentException;

/**
 * How a task is asked to walk what it deletes
 */
final readonly class Scope {

	public const DEFAULT_BATCH_SIZE = 500;

	/**
	 * The most a batch can hold
	 *
	 * A batch is deleted with `WHERE id IN (...)`. Past some tens of
	 * thousands of values, MySQL gives up looking each one up in the index
	 * (`range_optimizer_max_mem_size`) and reads the whole table instead,
	 * locking what it reads.
	 */
	public const MAX_BATCH_SIZE = 10000;

	/**
	 * @param int $batch_size How many items a batch holds at most.
	 */
	public function __construct( public int $batch_size = self::DEFAULT_BATCH_SIZE ) {
		if ( $batch_size < 1 || $batch_size > self::MAX_BATCH_SIZE ) {
			throw new InvalidArgumentException( sprintf( 'Batch size must be from 1 to %d, got %d.', self::MAX_BATCH_SIZE, $batch_size ) );
		}
	}
}
