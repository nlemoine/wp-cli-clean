<?php

namespace n5s\WpCliClean;

use InvalidArgumentException;

/**
 * The options every subcommand of `wp clean` takes
 */
final readonly class Options {

	/**
	 * @param string $format How the result is printed: `table`, `json`, `csv`, `yaml`, `count` or `ids`.
	 * @param bool $dry_run Whether the items are only counted.
	 * @param bool $yes Whether nothing is asked before deleting.
	 * @param bool $fast Whether the items are deleted with direct queries instead of WordPress functions.
	 * @param bool $network Whether every site of the network is cleaned.
	 */
	public function __construct(
		public Scope $scope,
		public string $format = 'table',
		public bool $dry_run = false,
		public bool $yes = false,
		public bool $fast = false,
		public bool $network = false,
	) {
	}

	/**
	 * @throws InvalidArgumentException When `--batch-size` is not a number of items.
	 */
	public static function from_assoc_args( AssocArgs $assoc_args ): self {
		$batch_size = $assoc_args->get_string( 'batch-size', (string) Scope::DEFAULT_BATCH_SIZE );
		if ( 1 !== preg_match( '/^[1-9]\d{0,8}$/', $batch_size ) || (int) $batch_size > Scope::MAX_BATCH_SIZE ) {
			throw new InvalidArgumentException( sprintf( '--batch-size must be a number of items, from 1 to %d.', Scope::MAX_BATCH_SIZE ) );
		}

		return new self(
			new Scope( (int) $batch_size ),
			$assoc_args->get_string( 'format', 'table' ),
			$assoc_args->get_flag( 'dry-run' ),
			$assoc_args->get_flag( 'yes' ),
			$assoc_args->get_flag( 'fast' ),
			$assoc_args->get_flag( 'network' )
		);
	}
}
