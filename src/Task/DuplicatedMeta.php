<?php

namespace n5s\WpCliClean\Task;

use InvalidArgumentException;
use n5s\WpCliClean\Batch\Batches;
use n5s\WpCliClean\Batch\IdBatches;
use n5s\WpCliClean\Deleter\CallbackDeleter;
use n5s\WpCliClean\Deleter\Deleter;
use n5s\WpCliClean\Deleter\MetaSqlDeleter;
use n5s\WpCliClean\Deleter\Outcome;
use n5s\WpCliClean\MetaKeyPatterns;
use n5s\WpCliClean\Scope;
use n5s\WpCliClean\SkippedException;
use wpdb;

/**
 * The metadata an object has more than once: same key, same value
 *
 * The oldest row is kept. Not garbage for sure: `add_metadata()` allows
 * repeated values, and a plugin can count on them.
 */
final readonly class DuplicatedMeta implements Task {

	public const META_TYPES = [ 'post', 'comment', 'term', 'user' ];

	private MetaKeyPatterns $excluded_keys;

	/**
	 * @param string $meta_type Type of object the metadata is for: `post`, `comment`, `term` or `user`.
	 * @param list<string> $exclude_keys Meta keys to leave alone, `*` standing for any run of characters.
	 */
	public function __construct(
		private wpdb $wpdb,
		private string $meta_type,
		array $exclude_keys = [],
	) {
		if ( ! in_array( $meta_type, self::META_TYPES, true ) ) {
			throw new InvalidArgumentException( sprintf( 'There is no metadata for "%s".', $meta_type ) );
		}

		$this->excluded_keys = MetaKeyPatterns::for_task( $exclude_keys, $meta_type, $this->get_name() );
	}

	public function get_name(): string {
		return "duplicates:{$this->meta_type}meta";
	}

	public function get_description(): string {
		return sprintf( 'Metadata a %s has more than once with the same value, but the oldest.', $this->meta_type );
	}

	public function get_table(): string {
		return (string) _get_meta_table( $this->meta_type );
	}

	public function get_batches( Scope $scope ): Batches {
		$table         = $this->get_table();
		$id_column     = 'user' === $this->meta_type ? 'umeta_id' : 'meta_id';
		$object_column = $this->meta_type . '_id';
		$excluded_keys = $this->excluded_keys;

		// Before anything is read: what the site protects is not known, nothing can be deleted safely.
		if ( ! $excluded_keys->is_known() ) {
			throw new SkippedException( 'A callback of the wp_cli_clean_exclude_meta_keys filter returned no list of meta keys: the ones to leave alone are not known.' );
		}

		return new IdBatches(
			$this->wpdb,
			"m.{$id_column}",
			"{$table} AS m",
			// Compared twice. As the columns are, for the index on the key. Then byte by byte: for their
			// collation, `Cote` and `Côté` are the same value, and so are `sku` and `SKU`.
			"EXISTS ( SELECT 1 FROM {$table} AS o WHERE o.{$object_column} = m.{$object_column} AND o.meta_key = m.meta_key AND o.meta_value = m.meta_value AND CAST( o.meta_key AS BINARY ) = CAST( m.meta_key AS BINARY ) AND CAST( o.meta_value AS BINARY ) = CAST( m.meta_value AS BINARY ) AND o.{$id_column} < m.{$id_column} )",
			$scope->batch_size,
			false,
			$excluded_keys->is_empty() ? null : 'm.meta_key',
			$excluded_keys->is_empty() ? null : static fn( string $meta_key ): bool => ! $excluded_keys->matches( $meta_key )
		);
	}

	public function get_api_deleter(): Deleter {
		$wpdb      = $this->wpdb;
		$meta_type = $this->meta_type;
		$table     = $this->get_table();
		$id_column = 'user' === $meta_type ? 'umeta_id' : 'meta_id';

		return new CallbackDeleter(
			static fn( int $id ): ?bool => Outcome::of( delete_metadata_by_mid( $meta_type, $id ), $wpdb, $table, $id_column, $id )
		);
	}

	public function get_sql_deleter(): Deleter {
		return new MetaSqlDeleter( $this->wpdb, $this->meta_type );
	}

	public function is_in_all(): bool {
		return false;
	}

	public function get_after(): array {
		return [ 'orphans' ];
	}

	public function is_network_wide(): bool {
		return 'user' === $this->meta_type;
	}
}
