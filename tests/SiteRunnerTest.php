<?php

namespace n5s\WpCliClean\Tests;

use n5s\WpCliClean\Network\SiteResult;
use n5s\WpCliClean\Network\SiteRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What goes to the process of a site, and what is read back from it.
 */
final class SiteRunnerTest extends TestCase {

	public function test_a_site_with_nothing_to_do_has_not_failed(): void {
		$idle = new SiteResult( [], SiteRunner::NOTHING_TO_DO );

		$this->assertTrue( $idle->had_nothing_to_do() );
		$this->assertFalse( $idle->has_failed() );

		// The code of any error of WP-CLI.
		$failed = new SiteResult( [], 1 );

		$this->assertFalse( $failed->had_nothing_to_do() );
		$this->assertTrue( $failed->has_failed() );

		$done = new SiteResult( [], 0 );

		$this->assertFalse( $done->had_nothing_to_do() );
		$this->assertFalse( $done->has_failed() );
	}

	public function test_a_process_is_not_the_one_of_a_site_unless_it_is_told(): void {
		// On its own, a command that did nothing fails: only the process of a network reads the other code.
		$this->assertFalse( SiteRunner::is_site_process() );
	}

	public function test_the_wordpress_and_the_site_come_before_the_command(): void {
		// With WP_CLI_STRICT_ARGS_MODE, --url after the subcommand is an unknown parameter of it.
		// And the WordPress is said: WP-CLI 2.12 doesn't pass the alias of the command on, the
		// process would run on the WordPress of the current directory.
		$this->assertSame(
			"--path='/var/www/it'\\''s/' --url='example.com/second' clean posts --format='json'",
			SiteRunner::get_command( "/var/www/it's/", 'example.com/second', 'posts', [], [ 'format' => 'json' ] )
		);
	}

	public function test_a_value_keeps_its_bytes_whatever_the_locale(): void {
		$locale = setlocale( LC_CTYPE, '0' );
		setlocale( LC_CTYPE, 'C' );

		try {
			// escapeshellarg() drops what is no character of the locale: `cl_*` would be left alone
			// on every site, and not the keys that were asked for.
			$this->assertSame(
				"--path='/var/www' --url='example.com' clean orphans --exclude-key='clé_*,it'\\''s'",
				SiteRunner::get_command( '/var/www', 'example.com', 'orphans', [], [ 'exclude-key' => "clé_*,it's" ] )
			);
		} finally {
			setlocale( LC_CTYPE, (string) $locale );
		}
	}

	public function test_a_name_with_a_line_break_is_no_option(): void {
		$this->assertSame(
			"--path='/var/www' --url='example.com' clean posts --dry-run",
			SiteRunner::get_command(
				'/var/www',
				'example.com',
				'posts',
				[],
				[
					'dry-run' => true,
					"yes\n"   => true,
					'Fast'    => true,
					'a;b'     => 'c',
				]
			)
		);
	}

	public function test_what_a_site_said_is_read_line_by_line(): void {
		$read = self::read_lines( "Warning: one\nError: two\r\nPHP Notice: three\n\n" );

		$this->assertTrue( $read['has_said'] );
		$this->assertSame( [ 'one', 'PHP Notice: three' ], $read['warnings'] );
		$this->assertSame( [ 'two' ], $read['errors'] );
		$this->assertSame( [], $read['debug'] );
	}

	public function test_a_line_is_not_cut_inside_a_character(): void {
		// The second byte of `х` is 0x85, which `\R` takes for the end of a line.
		$read = self::read_lines( "Warning: Всё хорошо\n" );

		$this->assertSame( [ 'Всё хорошо' ], $read['warnings'] );
	}

	public function test_the_colours_of_a_site_dont_hide_what_a_line_is(): void {
		$read = self::read_lines( "\e[33;1mWarning:\e[0m one\n\e[31;1mError:\e[0m two\n\e[34;1mDebug (bootstrap):\e[0m three (0.1s)\n" );

		$this->assertSame( [ 'one' ], $read['warnings'] );
		$this->assertSame( [ 'two' ], $read['errors'] );
		$this->assertSame( [ 'three (0.1s)' ], $read['debug'] );
	}

	public function test_what_debug_printed_is_no_warning_and_its_backtrace_neither(): void {
		$read = self::read_lines( "Debug (bootstrap): Backtrace:\n  #0 WP_CLI::halt() called at [/var/www/Cleaner.php:154]\n  #1 Cleaner->clean() called at [/var/www/CleanCommand.php:841] (0.2s)\n" );

		$this->assertSame( [], $read['warnings'] );
		$this->assertCount( 3, $read['debug'] );
		$this->assertSame( '#0 WP_CLI::halt() called at [/var/www/Cleaner.php:154]', $read['debug'][1] );

		// A site that ended without a word: the command still has to tell with which code.
		$this->assertFalse( $read['has_said'] );
	}

	public function test_an_indented_line_is_only_debug_after_debug(): void {
		$read = self::read_lines( "Debug: one\nWarning: two\n  three\n" );

		$this->assertSame( [ 'one' ], $read['debug'] );
		$this->assertSame( [ 'two', '  three' ], $read['warnings'] );
	}

	/**
	 * @return array{has_said: bool, debug: list<string>, errors: list<string>, warnings: list<string>}
	 */
	private static function read_lines( string $stderr ): array {
		$debug    = [];
		$errors   = [];
		$warnings = [];

		$has_said = SiteRunner::read_lines(
			$stderr,
			static function ( string $line ) use ( &$debug ): void {
				$debug[] = $line;
			},
			static function ( string $line ) use ( &$errors ): void {
				$errors[] = $line;
			},
			static function ( string $line ) use ( &$warnings ): void {
				$warnings[] = $line;
			}
		);

		return [
			'has_said' => $has_said,
			'debug'    => $debug,
			'errors'   => $errors,
			'warnings' => $warnings,
		];
	}

	public function test_a_process_knows_the_site_it_was_started_for(): void {
		$path = (string) realpath( sys_get_temp_dir() );

		putenv( 'WP_CLI_CLEAN_SITE_PROCESS=2:' . $path );

		try {
			$this->assertTrue( SiteRunner::is_site_process() );
			$this->assertTrue( SiteRunner::is_expected_site( 2, $path ) );
			// However the directory is written.
			$this->assertTrue( SiteRunner::is_expected_site( 2, $path . '/' ) );
			// Another site of the same WordPress: --blog, carried over from the command of the network.
			$this->assertFalse( SiteRunner::is_expected_site( 1, $path ) );
			// The same site of another WordPress: an alias that was not carried over.
			$this->assertFalse( SiteRunner::is_expected_site( 2, __DIR__ ) );
		} finally {
			putenv( 'WP_CLI_CLEAN_SITE_PROCESS' );
		}

		$this->assertFalse( SiteRunner::is_expected_site( 2, $path ) );
	}

	public function test_a_flag_that_is_off_is_said_not_left_out(): void {
		// The site reads the defaults of its configuration again: left out, `network: true` there
		// would make it run every site in turn.
		$this->assertSame(
			"--path='/var/www/' --url='example.com' clean run 'posts' 'orphans:postmeta' --dry-run --no-network --no-fast",
			SiteRunner::get_command(
				'/var/www/',
				'example.com',
				'run',
				[ 'posts', 'orphans:postmeta' ],
				[
					'dry-run' => true,
					'network' => false,
					'fast'    => false,
				]
			)
		);
	}

	public function test_values_are_quoted_for_the_shell(): void {
		$this->assertSame(
			"--path='/var/www/' --url='example.com' clean orphans --exclude-key='_it'\\''s; rm -rf *' --batch-size='50'",
			SiteRunner::get_command(
				'/var/www/',
				'example.com',
				'orphans',
				[],
				[
					'exclude-key' => "_it's; rm -rf *",
					'batch-size'  => 50,
					// Neither is what a subcommand takes.
					'x; rm -rf *' => true,
					'post-type'   => [ 'post', 'page' ],
				]
			)
		);
	}

	public function test_the_rows_a_site_printed_are_read(): void {
		$this->assertSame(
			[
				[
					'task'    => 'posts',
					'found'   => 2,
					'deleted' => 2,
					'failed'  => 0,
				],
				[
					'task'    => 'status',
					'percent' => 12.5,
					'table'   => '',
				],
				// What the site doesn't know.
				[
					'task'    => 'files',
					'table'   => null,
					'percent' => null,
				],
			],
			SiteRunner::get_rows( '[{"task":"posts","found":2,"deleted":2,"failed":0},{"task":"status","percent":12.5,"table":""},{"task":"files","table":null,"percent":null}]' )
		);

		// A site with nothing to tell.
		$this->assertSame( [], SiteRunner::get_rows( '[]' ) );
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function malformed_output_provider(): iterable {
		yield 'nothing' => [ '' ];
		yield 'a notice a plugin printed before the result' => [ 'Notice: something [{"task":"posts","found":1,"deleted":1,"failed":0}]' ];
		yield 'a sentence' => [ 'Success: Deleted 2 items.' ];
		yield 'a number' => [ '3' ];
		yield 'one row, not a list of rows' => [ '{"task":"posts","found":1,"deleted":1,"failed":0}' ];
		yield 'rows by name' => [ '{"posts":{"task":"posts","found":1}}' ];
		yield 'a row that is not one' => [ '[{"task":"posts","found":1},"posts"]' ];
		yield 'a row without column names' => [ '[["posts",1,1,0]]' ];
		// What WP-CLI makes of a description that is not UTF-8.
		yield 'a cell that could not be encoded' => [ '[{"task":"logs","description":null}]' ];
		yield 'a cell that is true or false' => [ '[{"task":"posts","failed":false}]' ];
		yield 'a cell that holds more than a value' => [ '[{"task":"posts","found":[1,2]}]' ];
	}

	/**
	 * @dataProvider malformed_output_provider
	 */
	#[DataProvider( 'malformed_output_provider' )]
	public function test_what_is_not_the_result_of_the_command_is_refused( string $stdout ): void {
		$this->assertNull( SiteRunner::get_rows( $stdout ) );
	}
}
