<?php

namespace n5s\WpCliClean\Tests;

use n5s\WpCliClean\Memory\RuntimeMemory;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * What is released between two batches, and what must never be.
 */
final class RuntimeMemoryTest extends TestCase {

	public function test_a_cache_that_can_flush_its_runtime_is_asked_to(): void {
		$cache = new class() {

			/**
			 * @var list<string>
			 */
			public array $calls = [];

			public function flush_runtime(): bool {
				$this->calls[] = 'flush_runtime';

				return true;
			}

			public function flush(): bool {
				$this->calls[] = 'flush';

				return true;
			}
		};

		$this->get_runtime_memory( $cache, true )->release();

		$this->assertSame( [ 'flush_runtime' ], $cache->calls );
	}

	public function test_a_cache_that_lives_in_memory_is_flushed(): void {
		$cache = new class() {

			public int $flushed = 0;

			public function flush(): bool {
				++$this->flushed;

				return true;
			}
		};

		$this->get_runtime_memory( $cache, false )->release();

		$this->assertSame( 1, $cache->flushed );
	}

	public function test_a_persistent_cache_is_never_flushed(): void {
		$cache = new class() {

			public int $flushed = 0;

			public int $sent = 0;

			/**
			 * @var array<string, mixed>
			 */
			public array $cache = [ 'posts:1' => 'a post' ];

			/**
			 * @var array<string, mixed>
			 */
			public array $group_ops = [ 'posts' => [ 'get' ] ];

			/**
			 * @var array<string, mixed>
			 */
			public array $stats = [ 'get' => 12 ];

			/**
			 * @var array<string, mixed>
			 */
			public array $memcache_debug = [ 'a line' ];

			public string $unrelated = 'kept';

			public function flush(): bool {
				++$this->flushed;

				return true;
			}

			// phpcs:ignore PHPCompatibility.FunctionNameRestrictions.ReservedFunctionNames.MethodDoubleUnderscore, WordPress.NamingConventions.ValidFunctionName.MethodDoubleUnderscore -- the name Memcached drop-ins gave it.
			public function __remoteset(): void {
				++$this->sent;
			}
		};

		$this->get_runtime_memory( $cache, true )->release();

		// Redis or Memcached is shared by the whole site: only the copy of the process goes.
		$this->assertSame( 0, $cache->flushed );
		$this->assertSame( [], $cache->cache );
		$this->assertSame( [], $cache->group_ops );
		$this->assertSame( [], $cache->stats );
		$this->assertSame( [], $cache->memcache_debug );
		$this->assertSame( 'kept', $cache->unrelated );
		// Writes buffered until shutdown are sent now.
		$this->assertSame( 1, $cache->sent );
	}

	public function test_a_method_that_can_not_be_called_is_not_called(): void {
		$cache = new class() {

			public int $flushed = 0;

			/**
			 * @var array<string, mixed>
			 */
			public array $cache = [ 'posts:1' => 'a post' ];

			public function flush(): bool {
				++$this->flushed;

				return true;
			}

			// A drop-in that keeps it to itself: method_exists() would say it is there.
			private function flush_runtime(): bool {
				++$this->flushed;

				return true;
			}

			public function has_private_method(): bool {
				return is_callable( [ $this, 'flush_runtime' ] );
			}
		};

		$this->get_runtime_memory( $cache, true )->release();

		$this->assertTrue( $cache->has_private_method() );
		$this->assertSame( 0, $cache->flushed );
		$this->assertSame( [], $cache->cache );
	}

	public function test_the_query_log_is_emptied(): void {
		$wpdb          = new wpdb();
		$wpdb->queries = [ [ 'SELECT 1', 0.1, 'caller' ] ];

		( new RuntimeMemory( static fn(): ?object => null, static fn(): bool => false, $wpdb ) )->release();

		$this->assertSame( [], $wpdb->queries );
	}

	public function test_the_cache_is_read_on_every_release(): void {
		$first  = new class() {

			public int $flushed = 0;

			public function flush(): bool {
				++$this->flushed;

				return true;
			}
		};
		$second = clone $first;

		// WordPress can replace the cache object: wp_cache_init().
		$current        = $first;
		$runtime_memory = new RuntimeMemory(
			static function () use ( &$current ): object {
				return $current;
			},
			static fn(): bool => false,
			new wpdb()
		);

		$runtime_memory->release();
		$current = $second;
		$runtime_memory->release();

		$this->assertSame( 1, $first->flushed );
		$this->assertSame( 1, $second->flushed );
	}

	private function get_runtime_memory( object $cache, bool $external ): RuntimeMemory {
		return new RuntimeMemory( static fn(): object => $cache, static fn(): bool => $external, new wpdb() );
	}
}
