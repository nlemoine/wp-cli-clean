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
 * The metadata of objects that are gone
 */
final readonly class OrphanedMeta implements Task {

	/**
	 * The table and the ID column of the objects of each type of metadata
	 */
	private const OBJECTS = [
		'post'    => [ 'posts', 'ID' ],
		'comment' => [ 'comments', 'comment_ID' ],
		'term'    => [ 'terms', 'term_id' ],
		'user'    => [ 'users', 'ID' ],
		'blog'    => [ 'blogs', 'blog_id' ],
	];

	private MetaKeyPatterns $excluded_keys;

	/**
	 * @param string $meta_type Type of object the metadata is for: `post`, `comment`, `term`, `user` or `blog`.
	 * @param list<string> $exclude_keys Meta keys to leave alone, `*` standing for any run of characters.
	 */
	public function __construct(
		private wpdb $wpdb,
		private string $meta_type,
		array $exclude_keys = [],
	) {
		if ( ! isset( self::OBJECTS[ $meta_type ] ) ) {
			throw new InvalidArgumentException( sprintf( 'There is no metadata for "%s".', $meta_type ) );
		}

		$this->excluded_keys = MetaKeyPatterns::for_task( $exclude_keys, $meta_type, $this->get_name() );
	}

	public function get_name(): string {
		return "orphans:{$this->meta_type}meta";
	}

	public function get_description(): string {
		return sprintf( 'Metadata of %ss that no longer exist.', $this->meta_type );
	}

	public function get_table(): string {
		return (string) _get_meta_table( $this->meta_type );
	}

	public function get_batches( Scope $scope ): Batches {
		[ $object_table, $object_id_column ] = self::OBJECTS[ $this->meta_type ];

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
			"{$this->get_table()} AS m LEFT JOIN {$this->wpdb->$object_table} AS o ON o.{$object_id_column} = m.{$object_column}",
			"o.{$object_id_column} IS NULL",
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
		return true;
	}

	public function get_after(): array {
		return [ 'revisions', 'posts', 'comments', 'oembed' ];
	}

	public function is_network_wide(): bool {
		return in_array( $this->meta_type, [ 'user', 'blog' ], true );
	}
}
