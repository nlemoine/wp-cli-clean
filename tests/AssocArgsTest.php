<?php

namespace n5s\WpCliClean\Tests;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use n5s\WpCliClean\AssocArgs;
use n5s\WpCliClean\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the arguments of a command stand for.
 */
final class AssocArgsTest extends TestCase {

	public function test_a_flag_is_set_or_not(): void {
		$assoc_args = new AssocArgs(
			[
				'dry-run' => true,
				'fast'    => false,
			]
		);

		$this->assertTrue( $assoc_args->get_flag( 'dry-run' ) );
		$this->assertFalse( $assoc_args->get_flag( 'fast' ) );
		$this->assertFalse( $assoc_args->get_flag( 'network' ) );
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function flag_value_provider(): iterable {
		// Every one of them but the last is true for PHP.
		yield 'false' => [ 'false' ];
		yield 'no' => [ 'no' ];
		yield 'true' => [ 'true' ];
		yield 'a number' => [ '1' ];
		yield 'zero' => [ '0' ];
		yield 'nothing' => [ '' ];
	}

	/**
	 * @dataProvider flag_value_provider
	 */
	#[DataProvider( 'flag_value_provider' )]
	public function test_a_flag_given_a_value_is_refused( string $value ): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( '--all takes no value: pass --all or leave it out.' );

		( new AssocArgs( [ 'all' => $value ] ) )->get_flag( 'all' );
	}

	public function test_a_list_is_separated_by_commas(): void {
		$assoc_args = new AssocArgs(
			[
				'status'    => 'spam, trash,,',
				'post-type' => 'page',
			]
		);

		$this->assertSame( [ 'spam', 'trash' ], $assoc_args->get_list( 'status' ) );
		$this->assertSame( [ 'page' ], $assoc_args->get_list( 'post-type' ) );
		$this->assertSame( [], $assoc_args->get_list( 'taxonomy' ) );
	}

	/**
	 * @return iterable<string, array{string|bool}>
	 */
	public static function empty_list_provider(): iterable {
		// `--post-type="$TYPE"` in a script where `$TYPE` is not set.
		yield 'nothing' => [ '' ];
		yield 'a space' => [ ' ' ];
		yield 'commas' => [ ', ,' ];
		// `--post-type $TYPE`: the option comes as a flag, and `true` is "1" as a string.
		yield 'a flag' => [ true ];
		yield 'a negated flag' => [ false ];
	}

	/**
	 * @dataProvider empty_list_provider
	 */
	#[DataProvider( 'empty_list_provider' )]
	public function test_a_list_passed_without_a_value_is_not_no_list( string|bool $value ): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( '--post-type needs at least one value.' );

		( new AssocArgs( [ 'post-type' => $value ] ) )->get_list( 'post-type' );
	}

	public function test_a_number_is_read_when_it_is_passed(): void {
		$this->assertSame( 5, ( new AssocArgs( [ 'keep' => '5' ] ) )->get_int( 'keep' ) );
		// Zero is a number: `--keep=0` keeps nothing, it is not "no limit".
		$this->assertSame( 0, ( new AssocArgs( [ 'keep' => '0' ] ) )->get_int( 'keep' ) );
		$this->assertNull( ( new AssocArgs( [] ) )->get_int( 'keep' ) );
	}

	/**
	 * @return iterable<string, array{mixed}>
	 */
	public static function invalid_number_provider(): iterable {
		yield 'a negative number' => [ '-1' ];
		yield 'a word' => [ 'all' ];
		yield 'a decimal number' => [ '1.5' ];
		yield 'nothing' => [ '' ];
		// `--keep` without a value.
		yield 'a flag' => [ true ];
	}

	/**
	 * @dataProvider invalid_number_provider
	 */
	#[DataProvider( 'invalid_number_provider' )]
	public function test_anything_but_a_number_is_refused( mixed $value ): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( '--keep must be a number, 0 or more.' );

		( new AssocArgs( [ 'keep' => $value ] ) )->get_int( 'keep' );
	}

	public function test_a_period_and_a_date_make_the_earliest_of_the_two(): void {
		$now = new DateTimeImmutable( '2026-06-15 12:00:00', new DateTimeZone( 'Europe/Paris' ) );

		$this->assertNull( ( new AssocArgs( [] ) )->get_before( $now ) );

		$this->assertSame(
			'2026-05-16 12:00:00',
			( new AssocArgs( [ 'older-than' => '30d' ] ) )->get_before( $now )?->format( 'Y-m-d H:i:s' )
		);

		// No time at all is everything, what was made within this very second included: what is
		// deleted is what comes before the date.
		$this->assertSame(
			'2026-06-15 12:00:01',
			( new AssocArgs( [ 'older-than' => '0d' ] ) )->get_before( $now )?->format( 'Y-m-d H:i:s' )
		);
		$this->assertSame(
			'2026-06-15 11:00:00',
			( new AssocArgs( [ 'older-than' => '1h' ] ) )->get_before( $now )?->format( 'Y-m-d H:i:s' )
		);

		// A date is read in the timezone of the site.
		$this->assertSame(
			'2026-01-01T00:00:00+01:00',
			( new AssocArgs( [ 'before' => '2026-01-01' ] ) )->get_before( $now )?->format( 'c' )
		);

		$both = [
			'older-than' => '30d',
			'before'     => '2026-01-01',
		];
		$this->assertSame( '2026-01-01', ( new AssocArgs( $both ) )->get_before( $now )?->format( 'Y-m-d' ) );

		$both['older-than'] = '1y';
		$this->assertSame( '2025-06-15', ( new AssocArgs( $both ) )->get_before( $now )?->format( 'Y-m-d' ) );
	}

	public function test_a_period_or_a_date_that_can_not_be_read_is_refused(): void {
		$now = new DateTimeImmutable( '2026-06-15 12:00:00' );

		try {
			( new AssocArgs( [ 'older-than' => 'a while' ] ) )->get_before( $now );
			$this->fail( 'A period that is not one should not be taken for none.' );
		} catch ( InvalidArgumentException $exception ) {
			$this->assertStringStartsWith( '--older-than: "a while" is not a period', $exception->getMessage() );
		}

		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( '--before must be a date, e.g. 2026-01-31 or "2026-01-31 18:30".' );

		( new AssocArgs( [ 'before' => 'the day it rained' ] ) )->get_before( $now );
	}

	public function test_a_period_or_a_date_passed_without_a_value_is_refused(): void {
		$now = new DateTimeImmutable( '2026-06-15 12:00:00' );

		// `--older-than $PERIOD` in a script where `$PERIOD` is not set: the option comes as a flag.
		try {
			( new AssocArgs( [ 'older-than' => true ] ) )->get_before( $now );
			$this->fail( 'A period without a value should not be taken for none.' );
		} catch ( InvalidArgumentException $exception ) {
			$this->assertStringStartsWith( '--older-than: "" is not a period', $exception->getMessage() );
		}

		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( '--before must be a date' );

		( new AssocArgs( [ 'before' => true ] ) )->get_before( $now );
	}

	/**
	 * @return iterable<string, array{string, string}>
	 */
	public static function date_provider(): iterable {
		yield 'a day' => [ '2026-01-31', '2026-01-31T00:00:00+01:00' ];
		yield 'a day and a time' => [ '2026-01-31 18:30', '2026-01-31T18:30:00+01:00' ];
		yield 'a day and a time, to the second' => [ '2026-01-31 18:30:15', '2026-01-31T18:30:15+01:00' ];
	}

	/**
	 * @dataProvider date_provider
	 */
	#[DataProvider( 'date_provider' )]
	public function test_a_date_is_a_day_with_or_without_a_time( string $value, string $expected ): void {
		$now = new DateTimeImmutable( '2026-06-15 12:00:00', new DateTimeZone( 'Europe/Paris' ) );

		$this->assertSame( $expected, ( new AssocArgs( [ 'before' => $value ] ) )->get_before( $now )?->format( 'c' ) );
	}

	/**
	 * @return iterable<string, array{mixed}>
	 */
	public static function invalid_date_provider(): iterable {
		// What strtotime() reads as 20:24 today: every revision would be older.
		yield 'a year' => [ '2024' ];
		// What it reads as now.
		yield 'nothing' => [ '' ];
		yield 'a word it knows' => [ 'tomorrow' ];
		// What it reads as March 3rd.
		yield 'a day that does not exist' => [ '2026-02-31' ];
		yield 'a month that does not exist' => [ '2026-13-01' ];
		yield 'another order' => [ '31/01/2026' ];
		yield 'something after the date' => [ '2026-01-31 or so' ];
		// `--before` without a value.
		yield 'a flag' => [ true ];
	}

	/**
	 * @dataProvider invalid_date_provider
	 */
	#[DataProvider( 'invalid_date_provider' )]
	public function test_a_date_is_not_guessed( mixed $value ): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( '--before must be a date' );

		( new AssocArgs( [ 'before' => $value ] ) )->get_before( new DateTimeImmutable( '2026-06-15 12:00:00' ) );
	}

	public function test_arguments_can_be_left_out(): void {
		$assoc_args = new AssocArgs(
			[
				'keep'    => '5',
				'network' => true,
				'format'  => 'json',
			]
		);

		$this->assertSame( [ 'keep' => '5' ], $assoc_args->without( [ 'network', 'format', 'yes' ] ) );
	}

	public function test_the_options_every_subcommand_takes_have_defaults(): void {
		$options = Options::from_assoc_args( new AssocArgs( [] ) );

		$this->assertSame( 500, $options->scope->batch_size );
		$this->assertSame( 'table', $options->format );
		$this->assertFalse( $options->dry_run );
		$this->assertFalse( $options->yes );
		$this->assertFalse( $options->fast );
		$this->assertFalse( $options->network );

		$options = Options::from_assoc_args(
			new AssocArgs(
				[
					'batch-size' => '50',
					'format'     => 'json',
					'dry-run'    => true,
					'yes'        => true,
					'fast'       => true,
					'network'    => true,
				]
			)
		);

		$this->assertSame( 50, $options->scope->batch_size );
		$this->assertSame( 'json', $options->format );
		$this->assertTrue( $options->dry_run );
		$this->assertTrue( $options->yes );
		$this->assertTrue( $options->fast );
		$this->assertTrue( $options->network );
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function invalid_batch_size_provider(): iterable {
		yield 'zero' => [ '0' ];
		yield 'a negative number' => [ '-10' ];
		yield 'a word' => [ 'all' ];
		yield 'a leading zero' => [ '010' ];
		// One query names every item of a batch: past some tens of thousands, MySQL reads the whole table.
		yield 'more than a query should name' => [ '10001' ];
		yield 'more than a number holds' => [ '99999999999999999999' ];
	}

	public function test_a_batch_holds_ten_thousand_items_at_most(): void {
		$this->assertSame( 10000, Options::from_assoc_args( new AssocArgs( [ 'batch-size' => '10000' ] ) )->scope->batch_size );
	}

	/**
	 * @dataProvider invalid_batch_size_provider
	 */
	#[DataProvider( 'invalid_batch_size_provider' )]
	public function test_a_batch_holds_at_least_one_item( string $batch_size ): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( '--batch-size must be a number of items, from 1 to 10000.' );

		Options::from_assoc_args( new AssocArgs( [ 'batch-size' => $batch_size ] ) );
	}

	public function test_an_option_given_twice_is_refused(): void {
		// WP-CLI keeps the last value and says nothing: `_a` would not be left alone.
		$assoc_args = new AssocArgs(
			[ 'exclude-key' => '_b' ],
			[ 'wp', 'clean', 'orphans', '--exclude-key=_a', '--exclude-key=_b', '--dry-run' ]
		);

		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( '--exclude-key was given 2 times: give it once, with its values separated by commas.' );

		$assoc_args->get_list( 'exclude-key' );
	}

	public function test_a_number_or_a_date_given_twice_is_refused_too(): void {
		$assoc_args = new AssocArgs(
			[
				'keep'       => '0',
				'older-than' => '1d',
				'before'     => '2026-01-01',
			],
			[ 'wp', 'clean', 'revisions', '--keep=5', '--keep', '0', '--older-than=1y', '--older-than=1d', '--before=2020-01-01', '--before=2026-01-01' ]
		);

		foreach ( [ 'keep', 'older-than', 'before' ] as $name ) {
			try {
				'keep' === $name ? $assoc_args->get_int( $name ) : $assoc_args->get_before( new DateTimeImmutable( '2026-06-15 12:00:00' ) );
				$this->fail( "--{$name} given twice was read." );
			} catch ( InvalidArgumentException $exception ) {
				$this->assertStringContainsString( 'was given 2 times: give it once.', $exception->getMessage() );
			}
		}
	}

	public function test_an_option_given_once_is_read_whatever_looks_like_it(): void {
		$assoc_args = new AssocArgs(
			[ 'skip' => 'revisions,orphans' ],
			// Not --skip: parameters of WP-CLI whose names start like it, and a value that looks like it.
			[ 'wp', '--skip-plugins', '--skip-themes=twentytwenty', 'clean', 'run', '--all', '--skip=revisions,orphans', '--exclude-key=--skip' ]
		);

		$this->assertSame( [ 'revisions', 'orphans' ], $assoc_args->get_list( 'skip' ) );
	}

	public function test_without_a_command_line_nothing_is_refused(): void {
		$this->assertSame( [ '_a' ], ( new AssocArgs( [ 'exclude-key' => '_a' ] ) )->get_list( 'exclude-key' ) );
	}
}
