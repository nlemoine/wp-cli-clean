<?php

namespace n5s\WpCliClean;

use Closure;
use InvalidArgumentException;
use n5s\WpCliClean\Memory\RuntimeMemory;
use n5s\WpCliClean\Task\Task;

/**
 * Runs a task: walks its items and deletes them, one batch at a time
 */
final readonly class TaskRunner {

	public function __construct( private RuntimeMemory $runtime_memory ) {
	}

	/**
	 * @param bool $fast Whether the items are deleted with direct queries instead of WordPress functions.
	 * @param bool $dry_run Whether the items are only walked.
	 * @param (Closure(list<int>, int): void)|null $on_batch Called after each batch with the IDs that were
	 *                                                       deleted (found, in a dry run) and the size of the batch.
	 * @throws InvalidArgumentException When the task can't delete with direct queries, and is asked to.
	 */
	public function run( Task $task, Scope $scope, bool $fast = false, bool $dry_run = false, ?Closure $on_batch = null ): TaskResult {
		$deleter = $fast ? $task->get_sql_deleter() : $task->get_api_deleter();
		if ( null === $deleter ) {
			throw new InvalidArgumentException( sprintf( 'Task "%s" can only delete with WordPress functions.', $task->get_name() ) );
		}

		$found      = 0;
		$deleted    = 0;
		$failed     = 0;
		$failed_ids = [];
		$skipped    = null;

		// The counts stored with terms and posts are updated once for a batch, not for each item.
		$term_counting    = wp_defer_term_counting();
		$comment_counting = wp_defer_comment_counting();
		if ( ! $dry_run ) {
			wp_defer_term_counting( true );
			wp_defer_comment_counting( true );
		}

		try {
			foreach ( $task->get_batches( $scope )->read_batches() as $batch ) {
				$found += count( $batch->ids );

				if ( $dry_run ) {
					$ids = $batch->ids;
				} else {
					$result   = $deleter->delete( $batch->ids );
					$deleted += $result->deleted;
					$failed  += count( $result->failed );
					$ids      = array_values( array_diff( $batch->ids, $result->failed, $result->kept ) );

					$failed_ids = array_slice( array_merge( $failed_ids, $result->failed ), 0, TaskResult::MAX_FAILED_IDS );

					// Now, not at the end of the task: interrupted, it would leave counts nothing fixes.
					wp_defer_term_counting( false );
					wp_defer_comment_counting( false );
					wp_defer_term_counting( true );
					wp_defer_comment_counting( true );
				}

				if ( null !== $on_batch ) {
					$on_batch( $ids, count( $batch->ids ) );
				}

				// What the functions that deleted the batch loaded.
				$this->runtime_memory->release();
			}
		} catch ( SkippedException $exception ) {
			$skipped = $exception->getMessage();
		} finally {
			if ( ! $dry_run ) {
				wp_defer_term_counting( $term_counting );
				wp_defer_comment_counting( $comment_counting );
			}
		}

		return new TaskResult( $task->get_name(), $found, $deleted, $failed, $failed_ids, $skipped );
	}
}
