<?php

namespace n5s\WpCliClean\Deleter;

use n5s\WpCliClean\Cache\ObjectCache;
use n5s\WpCliClean\QueryException;
use wpdb;

/**
 * Deletes transients stored in the options table with direct queries
 *
 * The IDs are option IDs, of either row of a transient: its value or its
 * timeout. Both rows are deleted.
 */
final readonly class TransientsSqlDeleter implements Deleter {

	public function __construct( private wpdb $wpdb ) {
	}

	/**
	 * Get the names of the two options of a transient, from the name of either
	 *
	 * @return list<string> The given name first.
	 */
	public static function get_option_names( string $option_name ): array {
		foreach ( [ '_site_transient_', '_transient_' ] as $prefix ) {
			if ( ! str_starts_with( $option_name, $prefix ) ) {
				continue;
			}

			$timeout_prefix = $prefix . 'timeout_';
			if ( str_starts_with( $option_name, $timeout_prefix ) ) {
				return [ $option_name, $prefix . substr( $option_name, strlen( $timeout_prefix ) ) ];
			}

			return [ $option_name, $timeout_prefix . substr( $option_name, strlen( $prefix ) ) ];
		}

		return [ $option_name ];
	}

	public function delete( array $ids ): Result {
		$wpdb = $this->wpdb;

		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder per value.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_id, option_name FROM {$wpdb->options} WHERE option_id IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' )',
				$ids
			),
			ARRAY_N
		);
		QueryException::throw_if_failed( $wpdb );
		// Gone since the batch was read: not a failure, there is nothing left to delete.
		if ( [] === $rows ) {
			return new Result( 0, [], $ids );
		}

		$found        = [];
		$option_names = [];
		foreach ( $rows as [ $id, $option_name ] ) {
			$found[] = (int) $id;
			array_push( $option_names, ...self::get_option_names( (string) $option_name ) );
		}

		// Asked, not guessed from the names: a transient without expiration is autoloaded and an
		// expiring one is not, but only as long as WordPress wrote them.
		$is_autoloaded = null !== $wpdb->get_var(
			(string) $wpdb->prepare(
				"SELECT 1 FROM {$wpdb->options} WHERE option_name IN ( " . implode( ', ', array_fill( 0, count( $option_names ), '%s' ) ) . " ) AND autoload NOT IN ( 'no', 'off', 'auto-off' ) LIMIT 1",
				$option_names
			)
		);
		QueryException::throw_if_failed( $wpdb );

		$wpdb->query(
			(string) $wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name IN ( " . implode( ', ', array_fill( 0, count( $option_names ), '%s' ) ) . ' )',
				$option_names
			)
		);
		// phpcs:enable
		QueryException::throw_if_failed( $wpdb );

		ObjectCache::delete_multiple( $option_names, 'options' );

		// The options loaded with every request, in one cache entry. Only when one of them is gone:
		// dropped after each batch of expired transients, every request of a busy site would
		// read them all from the database again, for nothing.
		if ( $is_autoloaded ) {
			wp_cache_delete( 'alloptions', 'options' );
		}

		return new Result( count( $found ), [], array_values( array_diff( $ids, $found ) ) );
	}
}
