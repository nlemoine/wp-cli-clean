<?php

namespace n5s\WpCliClean\Tests;

use n5s\WpCliClean\MetaKeyPatterns;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The meta keys a task leaves alone.
 */
final class MetaKeyPatternsTest extends TestCase {

	#[DataProvider( 'get_keys' )]
	public function test_a_key_is_left_alone_when_a_pattern_matches_all_of_it( string $meta_key, bool $is_match ): void {
		$patterns = new MetaKeyPatterns( [ '_my_plugin_*', 'color', 'a.b' ] );

		$this->assertSame( $is_match, $patterns->matches( $meta_key ) );
	}

	/**
	 * @return array<string, array{string, bool}>
	 */
	public static function get_keys(): array {
		return [
			'the key itself'                            => [ 'color', true ],
			'a star stands for any run of characters'   => [ '_my_plugin_cache', true ],
			'even none'                                 => [ '_my_plugin_', true ],
			'even a line break'                         => [ "_my_plugin_a\nb", true ],
			'the whole key, not its start'              => [ 'colors', false ],
			'nor its end'                               => [ 'my_color', false ],
			// In a SQL LIKE, it would: that is why the keys are compared in PHP.
			'an underscore is not any character'        => [ 'Xmy_plugin_cache', false ],
			'a dot is a dot'                            => [ 'aXb', false ],
			// The default collation of the database doesn't tell them apart: WordPress reads one for the other.
			'whatever the case of the key'              => [ '_My_Plugin_Cache', true ],
			'whatever the case of a key without a star' => [ 'COLOR', true ],
		];
	}

	public function test_the_case_of_a_pattern_doesnt_matter_either(): void {
		$this->assertTrue( ( new MetaKeyPatterns( [ '_My_Plugin_*' ] ) )->matches( '_my_plugin_cache' ) );
	}

	public function test_a_key_that_could_not_be_compared_is_left_alone(): void {
		$patterns = new MetaKeyPatterns( [ '*a*b*c*d*e' ] );

		// The pattern matches, but only once every later `a`, `b` and `c` was tried: with several
		// stars and a long key, that can be more steps than PCRE allows itself.
		$meta_key = 'abcd' . str_repeat( 'c', 60 ) . str_repeat( 'b', 60 ) . str_repeat( 'a', 60 ) . 'e';

		// phpcs:disable WordPress.PHP.IniSet.Risky -- a limit low enough to be reached, put back right after.
		$jit   = ini_set( 'pcre.jit', '0' );
		$limit = ini_set( 'pcre.backtrack_limit', '100' );

		try {
			// Not "no match": the row would be deleted although nothing said the key is not protected.
			$this->assertTrue( $patterns->matches( $meta_key ) );
			$this->assertSame( PREG_BACKTRACK_LIMIT_ERROR, preg_last_error() );
		} finally {
			ini_set( 'pcre.backtrack_limit', (string) $limit );
			ini_set( 'pcre.jit', (string) $jit );
		}
		// phpcs:enable
	}

	public function test_without_patterns_nothing_is_left_alone(): void {
		$patterns = new MetaKeyPatterns( [] );

		$this->assertTrue( $patterns->is_empty() );
		$this->assertFalse( $patterns->matches( 'color' ) );
	}
}
