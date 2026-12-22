<?php

namespace n5s\WpCliClean\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use n5s\WpCliClean\Period;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What `--older-than` takes.
 */
final class PeriodTest extends TestCase {

	/**
	 * @return iterable<string, array{string, string}>
	 */
	public static function period_provider(): iterable {
		yield 'hours' => [ '12h', '2026-06-14 12:00:00' ];
		yield 'days' => [ '30d', '2026-05-16 00:00:00' ];
		yield 'weeks' => [ '2w', '2026-06-01 00:00:00' ];
		yield 'months, not minutes' => [ '6m', '2025-12-15 00:00:00' ];
		yield 'years' => [ '1y', '2025-06-15 00:00:00' ];
		yield 'nothing at all' => [ '0d', '2026-06-15 00:00:00' ];
	}

	/**
	 * @dataProvider period_provider
	 */
	#[DataProvider( 'period_provider' )]
	public function test_a_number_and_a_unit_make_a_period( string $period, string $expected ): void {
		$now = new DateTimeImmutable( '2026-06-15 00:00:00' );

		$this->assertSame(
			$expected,
			Period::from_string( $period )->subtract_from( $now )->format( 'Y-m-d H:i:s' )
		);
	}

	public function test_only_no_time_at_all_is_zero(): void {
		$this->assertTrue( Period::from_string( '0d' )->is_zero() );
		$this->assertTrue( Period::from_string( '00h' )->is_zero() );
		$this->assertFalse( Period::from_string( '1h' )->is_zero() );
		$this->assertFalse( Period::from_string( '10d' )->is_zero() );
	}

	/**
	 * @return iterable<string, array{string, string, string}>
	 */
	public static function month_end_provider(): iterable {
		// PHP alone answers March 3rd, May 1st and March 1st: items a few days old would be deleted.
		yield 'a month before March 31st' => [ '2026-03-31 18:30:00', '1m', '2026-02-28 18:30:00' ];
		yield 'a month before March 29th' => [ '2026-03-29 18:30:00', '1m', '2026-02-28 18:30:00' ];
		yield 'a month before May 31st' => [ '2026-05-31 18:30:00', '1m', '2026-04-30 18:30:00' ];
		yield 'a month before a 31st, in a leap year' => [ '2028-03-31 18:30:00', '1m', '2028-02-29 18:30:00' ];
		yield 'a year before February 29th' => [ '2028-02-29 18:30:00', '1y', '2027-02-28 18:30:00' ];
		yield 'a month before January 31st' => [ '2026-01-31 18:30:00', '1m', '2025-12-31 18:30:00' ];
		yield 'six months before August 31st' => [ '2026-08-31 18:30:00', '6m', '2026-02-28 18:30:00' ];
		yield 'a month before a day every month has' => [ '2026-03-15 18:30:00', '1m', '2026-02-15 18:30:00' ];
	}

	/**
	 * @dataProvider month_end_provider
	 */
	#[DataProvider( 'month_end_provider' )]
	public function test_a_month_before_the_end_of_a_month_is_the_end_of_the_month_before( string $now, string $period, string $expected ): void {
		$this->assertSame(
			$expected,
			Period::from_string( $period )->subtract_from( new DateTimeImmutable( $now ) )->format( 'Y-m-d H:i:s' )
		);
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function invalid_provider(): iterable {
		yield 'no unit' => [ '30' ];
		yield 'no number' => [ 'd' ];
		yield 'an unknown unit' => [ '30s' ];
		yield 'a unit in upper case' => [ '30D' ];
		yield 'a negative number' => [ '-3d' ];
		yield 'two units' => [ '1y6m' ];
		yield 'words' => [ '30 days' ];
		yield 'nothing' => [ '' ];
		// More than a date can go back: an error of PHP, not of the command, without the limit.
		yield 'a number without end' => [ '99999999999999999999d' ];
	}

	/**
	 * @dataProvider invalid_provider
	 */
	#[DataProvider( 'invalid_provider' )]
	public function test_anything_else_is_refused( string $period ): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( sprintf( '"%s" is not a period', $period ) );

		Period::from_string( $period );
	}
}
