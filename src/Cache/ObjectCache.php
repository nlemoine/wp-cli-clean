<?php

namespace n5s\WpCliClean\Cache;

/**
 * Tells the object cache what a direct query deleted
 *
 * WordPress does it itself when its functions delete. After a `DELETE`
 * query, a persistent cache (Redis, Memcached) would keep serving the rows
 * for as long as it lives. Only the keys of what was deleted are removed:
 * the cache is never flushed.
 */
final class ObjectCache {

	/**
	 * @param array<int|string> $keys
	 */
	public static function delete_multiple( array $keys, string $group ): void {
		if ( [] === $keys ) {
			return;
		}

		// Since WordPress 6.0.
		if ( function_exists( 'wp_cache_delete_multiple' ) ) {
			wp_cache_delete_multiple( $keys, $group );

			return;
		}

		foreach ( $keys as $key ) {
			wp_cache_delete( $key, $group );
		}
	}

	/**
	 * Invalidates the query caches of a group (`posts`, `comment`, `terms`, `users`, `sites`)
	 *
	 * They are keyed by the time the group last changed: they are not
	 * deleted, they stop being read.
	 */
	public static function set_last_changed( string $group ): void {
		// Since WordPress 6.3.
		if ( function_exists( 'wp_cache_set_last_changed' ) ) {
			wp_cache_set_last_changed( $group );

			return;
		}

		wp_cache_set( 'last_changed', microtime(), $group );
	}
}
