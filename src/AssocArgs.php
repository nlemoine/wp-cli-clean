<?php

namespace n5s\WpCliClean;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use WP_CLI\Utils;

/**
 * The associative arguments of a command (`--keep=5`, `--dry-run`), read as what they stand for
 */
final readonly class AssocArgs {

	/**
	 * How `--before` is written: a day, or a day and a time
	 *
	 * `!` leaves at zero what the format doesn't have.
	 */
	private const DATE_FORMATS = [ '!Y-m-d', '!Y-m-d H:i', '!Y-m-d H:i:s' ];

	/**
	 * @param array<string, mixed> $assoc_args
	 * @param list<string> $argv The command line they were read from. WP-CLI only keeps the last value
	 *                           of an option given twice: it is where the others can be seen.
	 */
	public function __construct(
		private array $assoc_args,
		private array $argv = [],
	) {
	}

	/**
	 * Whether a flag was passed
	 *
	 * @throws InvalidArgumentException When it was given a value: `--all=false` must not be read as
	 *                                  `--all`, which the string "false" is for PHP.
	 */
	public function get_flag( string $name ): bool {
		$value = Utils\get_flag_value( $this->assoc_args, $name, false );
		if ( ! is_bool( $value ) ) {
			throw new InvalidArgumentException( sprintf( '--%1$s takes no value: pass --%1$s or leave it out.', $name ) );
		}

		return $value;
	}

	public function get_string( string $name, string $default_value = '' ): string {
		$value = $this->assoc_args[ $name ] ?? $default_value;

		return is_scalar( $value ) ? (string) $value : $default_value;
	}

	/**
	 * Get a number that can't be negative
	 *
	 * @return int|null Null when the argument was not passed.
	 * @throws InvalidArgumentException When it is not such a number.
	 */
	public function get_int( string $name ): ?int {
		if ( ! isset( $this->assoc_args[ $name ] ) ) {
			return null;
		}

		$this->refuse_repeated( $name );

		$value = $this->assoc_args[ $name ];
		// A flag is not a number: `--keep` without a value.
		if ( ! is_scalar( $value ) || is_bool( $value ) || 1 !== preg_match( '/^\d+$/', (string) $value ) ) {
			throw new InvalidArgumentException( sprintf( '--%s must be a number, 0 or more.', $name ) );
		}

		return (int) $value;
	}

	/**
	 * Get the values of an argument that takes several, separated by commas
	 *
	 * @return list<string> Empty when the argument was not passed.
	 * @throws InvalidArgumentException When it was passed without any value: `--post-type="$TYPE"` or
	 *                                  `--post-type $TYPE` with `$TYPE` unset must not mean every post type.
	 */
	public function get_list( string $name ): array {
		if ( ! isset( $this->assoc_args[ $name ] ) ) {
			return [];
		}

		$this->refuse_repeated( $name, 'give it once, with its values separated by commas' );

		$values = array_values(
			array_filter(
				array_map( 'trim', explode( ',', $this->get_text( $name ) ) ),
				static fn( string $value ): bool => '' !== $value
			)
		);
		if ( [] === $values ) {
			throw new InvalidArgumentException( sprintf( '--%s needs at least one value.', $name ) );
		}

		return $values;
	}

	/**
	 * Get the date `--older-than` and `--before` make: the earliest of the two
	 *
	 * @param DateTimeImmutable $now The current time, in the timezone `--before` is read in.
	 * @return DateTimeImmutable|null Null when neither was passed.
	 * @throws InvalidArgumentException When one of them can't be read.
	 */
	public function get_before( DateTimeImmutable $now ): ?DateTimeImmutable {
		$dates = [];

		if ( isset( $this->assoc_args['older-than'] ) ) {
			$this->refuse_repeated( 'older-than' );

			try {
				$period = Period::from_string( $this->get_text( 'older-than' ) );

				// What is deleted is what comes before the date. No time at all asks for everything:
				// what was made within this very second too, as by the command right before this one
				// in a script.
				$dates[] = $period->is_zero() ? $now->modify( '+1 second' ) : $period->subtract_from( $now );
			} catch ( InvalidArgumentException $exception ) {
				throw new InvalidArgumentException( '--older-than: ' . $exception->getMessage(), 0, $exception );
			}
		}

		if ( isset( $this->assoc_args['before'] ) ) {
			$this->refuse_repeated( 'before' );

			$dates[] = self::get_date( $this->get_text( 'before' ), $now->getTimezone() );
		}

		return [] === $dates ? null : min( $dates );
	}

	/**
	 * Refuses an argument that was given more than once
	 *
	 * WP-CLI keeps the last value and says nothing: of `--exclude-key=_a
	 * --exclude-key=_b`, as `rsync` or `git` take it, only `_b` would be
	 * left alone.
	 *
	 * @throws InvalidArgumentException When it was.
	 */
	private function refuse_repeated( string $name, string $advice = 'give it once' ): void {
		$count = count(
			array_filter(
				$this->argv,
				static fn( string $argument ): bool => "--{$name}" === $argument || str_starts_with( $argument, "--{$name}=" )
			)
		);

		if ( $count > 1 ) {
			throw new InvalidArgumentException( sprintf( '--%s was given %d times: %s.', $name, $count, $advice ) );
		}
	}

	/**
	 * Get what an argument that takes a value was given
	 *
	 * @return string Empty when it was passed as a flag, without a value: `true` would be read as "1".
	 */
	private function get_text( string $name ): string {
		$value = $this->assoc_args[ $name ] ?? '';

		return is_scalar( $value ) && ! is_bool( $value ) ? (string) $value : '';
	}

	/**
	 * Get the date `--before` was given
	 *
	 * Only as written here, not as PHP would guess: `2024` is 20:24 today
	 * for `strtotime()`, and nothing at all is now.
	 *
	 * @throws InvalidArgumentException When it is not a date.
	 */
	private static function get_date( string $value, DateTimeZone $timezone ): DateTimeImmutable {
		foreach ( self::DATE_FORMATS as $format ) {
			$date = DateTimeImmutable::createFromFormat( $format, $value, $timezone );

			// A warning for a date that doesn't exist: February 31st is read as March 3rd.
			if ( false !== $date && false === DateTimeImmutable::getLastErrors() ) {
				return $date;
			}
		}

		throw new InvalidArgumentException( '--before must be a date, e.g. 2026-01-31 or "2026-01-31 18:30".' );
	}

	/**
	 * Get the arguments without some of them
	 *
	 * @param list<string> $names
	 * @return array<string, mixed>
	 */
	public function without( array $names ): array {
		return array_diff_key( $this->assoc_args, array_flip( $names ) );
	}
}
