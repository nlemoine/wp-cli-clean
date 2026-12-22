<?php

namespace n5s\WpCliClean\Deleter;

use Closure;

/**
 * Deletes one item at a time with a WordPress function
 *
 * The hooks of the function are fired, and WordPress invalidates the object
 * cache itself.
 */
final readonly class CallbackDeleter implements Deleter {

	/**
	 * A callback returns a boolean it made itself, not what a WordPress function
	 * returned: `wp_delete_post()` returns null when it fails, and a post that
	 * could not be deleted would be told as one left alone.
	 *
	 *     new CallbackDeleter( static fn( int $id ): bool => (bool) wp_delete_post( $id, true ) );
	 *
	 * @param Closure(int): ?bool $callback Deletes the item with this ID, and tells whether it did. Null
	 *                                      when there was nothing to do: since the batch was read, the item
	 *                                      stopped being what the task deletes (a post restored from the
	 *                                      trash), or it is gone.
	 */
	public function __construct( private Closure $callback ) {
	}

	public function delete( array $ids ): Result {
		$deleted = 0;
		$failed  = [];
		$kept    = [];

		foreach ( $ids as $id ) {
			$is_deleted = ( $this->callback )( $id );

			if ( null === $is_deleted ) {
				$kept[] = $id;
			} elseif ( $is_deleted ) {
				++$deleted;
			} else {
				$failed[] = $id;
			}
		}

		return new Result( $deleted, $failed, $kept );
	}
}
