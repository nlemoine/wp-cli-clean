<?php

namespace n5s\WpCliClean\Deleter;

use n5s\WpCliClean\Cache\ObjectCache;
use n5s\WpCliClean\QueryException;
use wpdb;

/**
 * Deletes the site transients of a network with direct queries
 *
 * On a multisite, they are rows of the `sitemeta` table. The IDs are meta
 * IDs, of either row of a transient: its value or its timeout. Both rows
 * are deleted.
 */
final readonly class NetworkTransientsSqlDeleter implements Deleter {

	public function __construct(
		private wpdb $wpdb,
		private int $network_id,
	) {
	}

	public function delete( array $ids ): Result {
		$wpdb = $this->wpdb;

		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder per value.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_id, meta_key FROM {$wpdb->sitemeta} WHERE meta_id IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' )',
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
			array_push( $option_names, ...TransientsSqlDeleter::get_option_names( (string) $option_name ) );
		}

		$wpdb->query(
			(string) $wpdb->prepare(
				"DELETE FROM {$wpdb->sitemeta} WHERE site_id = %d AND meta_key IN ( " . implode( ', ', array_fill( 0, count( $option_names ), '%s' ) ) . ' )',
				array_merge( [ $this->network_id ], $option_names )
			)
		);
		// phpcs:enable
		QueryException::throw_if_failed( $wpdb );

		// The keys of get_network_option().
		ObjectCache::delete_multiple(
			array_map( fn( string $option_name ): string => "{$this->network_id}:{$option_name}", $option_names ),
			'site-options'
		);

		return new Result( count( $found ), [], array_values( array_diff( $ids, $found ) ) );
	}
}
