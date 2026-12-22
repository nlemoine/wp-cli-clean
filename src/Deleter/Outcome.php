<?php

namespace n5s\WpCliClean\Deleter;

use n5s\WpCliClean\QueryException;
use wpdb;

/**
 * What became of an item a WordPress function was asked to delete
 *
 * The functions answer the same for an item they could not delete and for
 * one that was no longer there: deleted since its batch was read, by the
 * site or by a hook fired for another item. Only the first is a failure.
 *
 * @internal
 */
final class Outcome {

	/**
	 * @param bool $is_deleted Whether the function said it deleted the item.
	 * @param string $table The table the item is a row of.
	 * @param string $id_column The column of its ID.
	 * @return bool|null True when it was deleted, false when it is still there, null when it is gone.
	 * @throws QueryException When the table can't be read.
	 */
	public static function of( bool $is_deleted, wpdb $wpdb, string $table, string $id_column, int $id ): ?bool {
		if ( $is_deleted ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and column names.
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table} WHERE {$id_column} = %d LIMIT 1", $id ) );
		QueryException::throw_if_failed( $wpdb );

		return null === $found ? null : false;
	}
}
