<?php

namespace n5s\WpCliClean\Deleter;

/**
 * Where the children of deleted posts or comments go
 */
final class Ancestors {

	/**
	 * Get the closest ancestor of a deleted item that is not deleted with it
	 *
	 * @param array<int, int> $parents The parent of each deleted item, by ID.
	 * @param int $id The ID of a deleted item.
	 * @return int 0 when there is none.
	 */
	public static function get_closest( array $parents, int $id ): int {
		$parent = $parents[ $id ] ?? 0;
		$seen   = [ $id => true ];

		// A parent deleted in the same batch can't adopt anything. Parents that point at each other end nowhere.
		while ( isset( $parents[ $parent ] ) && ! isset( $seen[ $parent ] ) ) {
			$seen[ $parent ] = true;
			$parent          = $parents[ $parent ];
		}

		return isset( $parents[ $parent ] ) ? 0 : $parent;
	}
}
