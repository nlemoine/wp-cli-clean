<?php

namespace n5s\WpCliClean\Memory;

use Closure;
use wpdb;

/**
 * Releases what WordPress keeps in memory for the current process
 *
 * And never more: the object cache's local copy and the query log. A
 * process that walks thousands of objects otherwise keeps every row it read
 * until it ends.
 *
 * Never through `wp_cache_flush_runtime()`: for a drop-in that claims the
 * feature without defining it, core's fallback in `cache-compat.php` calls
 * `wp_cache_flush()`, which on a persistent cache empties the Redis or
 * Memcached shared by the whole site. The cache object is asked directly
 * instead, and `flush()` is only ever called on a cache that lives in
 * memory: the one of WordPress itself, whose class has no `flush_runtime()`
 * (the function of that name is `wp_cache_flush()` there).
 */
final readonly class RuntimeMemory {

	/**
	 * The cache and whether it is external are read on every release, not
	 * once: WordPress can replace the cache object after this is built
	 * (`wp_cache_init()`, tests).
	 *
	 * @param Closure(): ?object $cache The current `$wp_object_cache`.
	 * @param Closure(): bool $external What `wp_using_ext_object_cache()` answers.
	 */
	public function __construct(
		private Closure $cache,
		private Closure $external,
		private wpdb $wpdb,
	) {
	}

	/**
	 * Get the one reading the globals of the running WordPress
	 */
	public static function from_globals( wpdb $wpdb ): self {
		return new self(
			static fn(): ?object => is_object( $GLOBALS['wp_object_cache'] ?? null ) ? $GLOBALS['wp_object_cache'] : null,
			// The flag alone is not proof: plugins turn it off around a call, to force a transient
			// into the database, and the drop-in is still the cache then.
			static fn(): bool => (bool) wp_using_ext_object_cache() || file_exists( WP_CONTENT_DIR . '/object-cache.php' ),
			$wpdb
		);
	}

	public function release(): void {
		$this->release_object_cache();

		// Only filled with SAVEQUERIES (Query Monitor sets it), then grows with every query.
		$this->wpdb->queries = [];
	}

	private function release_object_cache(): void {
		$cache = ( $this->cache )();
		if ( null === $cache ) {
			return;
		}

		// is_callable(), not method_exists(): true for a private method too, which calling would break.
		$flush_runtime = [ $cache, 'flush_runtime' ];
		if ( is_callable( $flush_runtime ) ) {
			$flush_runtime();

			return;
		}

		$flush = [ $cache, 'flush' ];
		if ( ! ( $this->external )() && is_callable( $flush ) ) {
			$flush();

			return;
		}

		// The local copy, and the stats and debug/op logs some Memcached drop-ins append to on every
		// call, forever. Same order as WP-CLI's wp_clear_object_cache().
		foreach ( [ 'group_ops', 'stats', 'memcache_debug', 'cache' ] as $property ) {
			if ( isset( $cache->{$property} ) ) {
				$cache->{$property} = [];
			}
		}

		// Memcached drop-ins buffer some writes until shutdown: send them now.
		$remote_set = [ $cache, '__remoteset' ];
		if ( is_callable( $remote_set ) ) {
			$remote_set();
		}
	}
}
