<?php

namespace n5s\WpCliClean\Tests;

use n5s\WpCliClean\Deleter\Ancestors;
use n5s\WpCliClean\Deleter\CallbackDeleter;
use n5s\WpCliClean\Deleter\TransientsSqlDeleter;
use n5s\WpCliClean\MetaKeyPatterns;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What deleters do that needs no WordPress to be checked.
 */
final class DeleterTest extends TestCase {

	public function test_each_item_is_deleted_or_reported(): void {
		$deleter = new CallbackDeleter( static fn( int $id ): bool => 0 === $id % 2 );

		$result = $deleter->delete( [ 1, 2, 3, 4, 6 ] );

		$this->assertSame( 3, $result->deleted );
		$this->assertSame( [ 1, 3 ], $result->failed );
		$this->assertSame( [], $result->kept );
	}

	public function test_an_item_left_alone_is_neither_deleted_nor_a_failure(): void {
		// A post restored from the trash after the batch was read.
		$deleter = new CallbackDeleter( static fn( int $id ): ?bool => 2 === $id ? null : 3 !== $id );

		$result = $deleter->delete( [ 1, 2, 3 ] );

		$this->assertSame( 1, $result->deleted );
		$this->assertSame( [ 3 ], $result->failed );
		$this->assertSame( [ 2 ], $result->kept );
	}

	public function test_children_go_to_the_closest_ancestor_that_stays(): void {
		// 1 > 2 > 3 > 4: 2 and 3 are deleted.
		$parents = [
			2 => 1,
			3 => 2,
		];

		$this->assertSame( 1, Ancestors::get_closest( $parents, 2 ) );
		$this->assertSame( 1, Ancestors::get_closest( $parents, 3 ) );
	}

	public function test_children_go_to_the_top_when_no_ancestor_stays(): void {
		$this->assertSame( 0, Ancestors::get_closest( [ 2 => 0 ], 2 ) );
		$this->assertSame(
			0,
			Ancestors::get_closest(
				[
					2 => 0,
					3 => 2,
				],
				3
			)
		);
		// Not one of the deleted items.
		$this->assertSame( 0, Ancestors::get_closest( [ 2 => 1 ], 9 ) );
	}

	public function test_parents_that_point_at_each_other_end_at_the_top(): void {
		$parents = [
			2 => 3,
			3 => 2,
			4 => 4,
		];

		$this->assertSame( 0, Ancestors::get_closest( $parents, 2 ) );
		$this->assertSame( 0, Ancestors::get_closest( $parents, 3 ) );
		$this->assertSame( 0, Ancestors::get_closest( $parents, 4 ) );
	}

	/**
	 * @return iterable<string, array{string, list<string>}>
	 */
	public static function option_name_provider(): iterable {
		yield 'the value of a transient' => [ '_transient_feed', [ '_transient_feed', '_transient_timeout_feed' ] ];
		yield 'the timeout of a transient' => [ '_transient_timeout_feed', [ '_transient_timeout_feed', '_transient_feed' ] ];
		yield 'the value of a site transient' => [ '_site_transient_update_core', [ '_site_transient_update_core', '_site_transient_timeout_update_core' ] ];
		yield 'the timeout of a site transient' => [ '_site_transient_timeout_update_core', [ '_site_transient_timeout_update_core', '_site_transient_update_core' ] ];
		yield 'an option that is not a transient' => [ 'siteurl', [ 'siteurl' ] ];
	}

	/**
	 * @param list<string> $expected
	 *
	 * @dataProvider option_name_provider
	 */
	#[DataProvider( 'option_name_provider' )]
	public function test_a_transient_is_two_options( string $option_name, array $expected ): void {
		$this->assertSame( $expected, TransientsSqlDeleter::get_option_names( $option_name ) );
	}

	public function test_a_star_stands_for_any_run_of_characters_in_a_meta_key(): void {
		$patterns = new MetaKeyPatterns( [ '_edit_lock', '_my_plugin_*', '*_cache' ] );

		$this->assertTrue( $patterns->matches( '_edit_lock' ) );
		$this->assertTrue( $patterns->matches( '_my_plugin_' ) );
		$this->assertTrue( $patterns->matches( '_my_plugin_settings' ) );
		$this->assertTrue( $patterns->matches( 'oembed_cache' ) );
		$this->assertFalse( $patterns->matches( '_edit_lock_2' ) );
		$this->assertFalse( $patterns->matches( 'the_my_plugin_settings' ) );
		$this->assertFalse( $patterns->is_empty() );
	}

	public function test_nothing_else_is_special_in_a_meta_key(): void {
		// What an underscore, a dot or a question mark would mean in a LIKE or in a regular expression.
		$patterns = new MetaKeyPatterns( [ '_a.b', 'c?d', 'e/f', '[g]' ] );

		$this->assertTrue( $patterns->matches( '_a.b' ) );
		$this->assertFalse( $patterns->matches( 'xaxb' ) );
		$this->assertFalse( $patterns->matches( '_axb' ) );
		$this->assertTrue( $patterns->matches( 'c?d' ) );
		$this->assertFalse( $patterns->matches( 'cd' ) );
		$this->assertTrue( $patterns->matches( 'e/f' ) );
		$this->assertTrue( $patterns->matches( '[g]' ) );
		$this->assertFalse( $patterns->matches( 'g' ) );
	}

	public function test_no_pattern_matches_nothing(): void {
		$patterns = new MetaKeyPatterns( [] );

		$this->assertTrue( $patterns->is_empty() );
		$this->assertFalse( $patterns->matches( '_edit_lock' ) );
	}
}
