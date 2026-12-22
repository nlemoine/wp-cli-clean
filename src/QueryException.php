<?php

namespace n5s\WpCliClean;

use RuntimeException;
use wpdb;

/**
 * A query failed
 *
 * `wpdb` doesn't throw: a failed `SELECT` returns what an empty result
 * returns, and a failed `DELETE` returns false. Unchecked, a lost connection
 * or a lock wait timeout ends a walk as if there was nothing left, and rows
 * that are still there are counted as deleted.
 */
final class QueryException extends RuntimeException {

	/**
	 * To call right after a query.
	 *
	 * @throws self When the last query of `wpdb` failed.
	 */
	public static function throw_if_failed( wpdb $wpdb ): void {
		if ( '' !== (string) $wpdb->last_error ) {
			throw new self( sprintf( 'Database error: %s', $wpdb->last_error ) );
		}
	}
}
