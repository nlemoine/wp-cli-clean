<?php

namespace n5s\WpCliClean\Output;

use cli\progress\Bar;
use cli\Shell;
use InvalidArgumentException;
use n5s\WpCliClean\TaskResult;
use WP_CLI;
use WP_CLI\NoOp;
use WP_CLI\Utils;

/**
 * What `wp clean` prints, in the format it was asked for
 *
 * Messages are only for the eyes: in a format meant to be read by a program
 * (`json`, `csv`, `yaml`, `count`, `ids`), nothing but the data is printed
 * on STDOUT. Warnings and errors go to STDERR in every format.
 */
final class Reporter {

	public const FORMATS = [ 'table', 'json', 'csv', 'yaml', 'count', 'ids' ];

	/**
	 * Whether IDs were printed
	 */
	private bool $has_ids = false;

	/**
	 * @throws InvalidArgumentException When the format is not one of the formats.
	 */
	public function __construct( private readonly string $format ) {
		if ( ! in_array( $format, self::FORMATS, true ) ) {
			throw new InvalidArgumentException(
				sprintf( 'Format must be among %s, got "%s".', implode( ', ', self::FORMATS ), $format )
			);
		}
	}

	public function log( string $message ): void {
		if ( 'table' === $this->format ) {
			WP_CLI::log( $message );
		}
	}

	public function warning( string $message ): void {
		WP_CLI::warning( $message );
	}

	/**
	 * Tells what went wrong, without ending the command
	 *
	 * Not a warning: `--quiet` hides those, and a scheduled command that
	 * failed would only say that something did.
	 */
	public function failure( string $message ): void {
		WP_CLI::error( $message, false );
	}

	/**
	 * Ends the command with a return code of its own, and nothing more said
	 */
	public function halt( int $return_code ): never {
		WP_CLI::halt( $return_code );
	}

	/**
	 * Get a progress bar, for someone watching only
	 *
	 * @return Bar|NoOp|null Null when nobody is: the output is piped, or meant for a program.
	 */
	public function get_progress_bar( string $message, int $count ): Bar|NoOp|null {
		if ( 'table' !== $this->format || Shell::isPiped() || $count < 1 ) {
			return null;
		}

		return Utils\make_progress_bar( $message, $count );
	}

	/**
	 * Whether a progress bar would be shown
	 *
	 * Its total can cost a whole walk: not worth it for nobody.
	 */
	public function has_progress_bar(): bool {
		return 'table' === $this->format && ! Shell::isPiped();
	}

	/**
	 * Prints IDs as they come, separated by spaces: in the `ids` format only
	 *
	 * They are not kept until the end: there can be millions.
	 *
	 * @param list<int> $ids
	 */
	public function ids( array $ids ): void {
		if ( 'ids' !== $this->format || [] === $ids ) {
			return;
		}

		echo ( $this->has_ids ? ' ' : '' ) . implode( ' ', $ids );
		$this->has_ids = true;
	}

	/**
	 * Tells what a task could not delete
	 */
	public function task_result( TaskResult $result ): void {

		if ( $result->failed > 0 ) {
			$this->failure(
				sprintf(
					'The "%s" task could not delete %s. IDs: %s%s.',
					$result->task,
					self::get_items_count( $result->failed ),
					implode( ', ', $result->failed_ids ),
					$result->failed > count( $result->failed_ids ) ? '…' : ''
				)
			);
		}
	}

	/**
	 * Prints the rows, or the sum of one of their columns in the `count` format
	 *
	 * What is not known is `null` in the formats a program reads (`json`,
	 * `yaml`), and an empty cell in the others.
	 *
	 * @param list<array<string, int|float|string|null>> $rows
	 * @param list<string> $fields The columns, in order.
	 * @param string $count_field The column the `count` format sums.
	 */
	public function rows( array $rows, array $fields, string $count_field ): void {
		if ( 'ids' === $this->format ) {
			if ( $this->has_ids ) {
				echo "\n";
			}

			return;
		}

		if ( 'count' === $this->format ) {
			echo array_sum( array_map( 'intval', array_column( $rows, $count_field ) ) ) . "\n";

			return;
		}

		if ( in_array( $this->format, [ 'table', 'csv' ], true ) ) {
			$rows = array_map(
				static fn( array $row ): array => array_map( static fn( int|float|string|null $value ): int|float|string => $value ?? '', $row ),
				$rows
			);
		}

		Utils\format_items( $this->format, $rows, $fields );
	}

	/**
	 * Tells how the whole command went, and ends it with an error when something went wrong
	 *
	 * @param int $found How many items there were to delete.
	 * @param int $deleted How many were deleted.
	 * @param bool $failed Whether something went wrong: items that could not be deleted, a site that could not be cleaned.
	 * @param bool $dry_run Whether the items were only counted.
	 * @param bool $fast Whether the items were deleted with direct queries.
	 */
	public function summary( int $found, int $deleted, bool $failed, bool $dry_run, bool $fast ): void {
		if ( $failed ) {
			WP_CLI::error(
				$dry_run
					? sprintf( '%s would be deleted, but not everything went well: see above.', self::get_items_count( $found ) )
					: sprintf( 'Deleted %s, but not everything went well: see above.', self::get_items_count( $deleted ) )
			);
		}

		if ( 'table' !== $this->format ) {
			return;
		}

		if ( 0 === $found ) {
			WP_CLI::success( 'Nothing to clean.' );
		} elseif ( $dry_run ) {
			WP_CLI::success( sprintf( '%s would be deleted.', self::get_items_count( $found ) ) );
		} elseif ( $fast ) {
			WP_CLI::success( sprintf( 'Deleted %s with direct queries: WordPress hooks were not fired.', self::get_items_count( $deleted ) ) );
		} else {
			WP_CLI::success( sprintf( 'Deleted %s.', self::get_items_count( $deleted ) ) );
		}
	}

	/**
	 * Get a number of items, in words: `1 item`, `12 items`
	 */
	private static function get_items_count( int $count ): string {
		return sprintf( '%d %s', $count, 1 === $count ? 'item' : 'items' );
	}
}
