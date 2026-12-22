<?php

namespace n5s\WpCliClean;

/**
 * Which taxonomies classify posts
 */
final class Taxonomies {

	/**
	 * Get the registered taxonomies whose objects are all posts
	 *
	 * `object_id` in the term relationships table is a post ID for them,
	 * and only for them: `link_category` points at links, and a plugin can
	 * classify users. A relationship of another taxonomy whose ID matches
	 * no post is not an orphan.
	 *
	 * @return list<string>
	 */
	public static function get_post_taxonomies(): array {
		$names = [];

		foreach ( get_taxonomies( [], 'objects' ) as $taxonomy ) {
			$object_types = (array) $taxonomy->object_type;

			// Attached to nothing: nothing says its objects are posts either.
			if ( [] === $object_types ) {
				continue;
			}

			if ( [] === array_filter( $object_types, static fn( $object_type ): bool => ! post_type_exists( $object_type ) ) ) {
				$names[] = $taxonomy->name;
			}
		}

		return $names;
	}
}
