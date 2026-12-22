<?php

namespace n5s\WpCliClean;

use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * A length of time as typed on the command line: `12h`, `30d`, `2w`, `6m`, `1y`
 */
final readonly class Period {

	/**
	 * What each unit is in an ISO 8601 duration
	 */
	private const UNITS = [
		'h' => 'PT%dH',
		'd' => 'P%dD',
		'w' => 'P%dW',
		'm' => 'P%dM',
		'y' => 'P%dY',
	];

	/**
	 * The units whose length depends on the calendar
	 */
	private const CALENDAR_UNITS = [ 'm', 'y' ];

	private function __construct(
		private DateInterval $date_interval,
		private bool $is_calendar,
		private bool $is_zero,
	) {
	}

	/**
	 * @param string $period A number and a unit: `h` for hours, `d` for days, `w` for weeks, `m` for months, `y` for years.
	 * @throws InvalidArgumentException When it is not a number and a unit.
	 */
	public static function from_string( string $period ): self {
		// Five digits: more than DateInterval can read is not a period either.
		if ( 1 !== preg_match( '/^(\d{1,5})([hdwmy])$/', $period, $matches ) ) {
			throw new InvalidArgumentException(
				sprintf( '"%s" is not a period: give a number and a unit among h (hours), d (days), w (weeks), m (months) and y (years), e.g. 30d.', $period )
			);
		}

		return new self(
			new DateInterval( sprintf( self::UNITS[ $matches[2] ], (int) $matches[1] ) ),
			in_array( $matches[2], self::CALENDAR_UNITS, true ),
			0 === (int) $matches[1]
		);
	}

	/**
	 * Whether it is no time at all: `0d`, the way to ask for everything
	 */
	public function is_zero(): bool {
		return $this->is_zero;
	}

	/**
	 * Get the date this long before another
	 *
	 * A month before the 31st is the last day of the month before, not the
	 * 31st of a month that has 30 days: PHP reads that one as the 1st of
	 * the month after, and March 31st minus a month would be March 3rd.
	 */
	public function subtract_from( DateTimeImmutable $date ): DateTimeImmutable {
		if ( ! $this->is_calendar ) {
			return $date->sub( $this->date_interval );
		}

		// From the 1st, which every month has.
		$month = $date->modify( 'first day of this month' )->sub( $this->date_interval );

		return $month->setDate(
			(int) $month->format( 'Y' ),
			(int) $month->format( 'n' ),
			min( (int) $date->format( 'j' ), (int) $month->format( 't' ) )
		);
	}
}
