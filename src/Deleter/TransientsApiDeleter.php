<?php

namespace n5s\WpCliClean\Deleter;

use n5s\WpCliClean\QueryException;
use wpdb;

/**
 * Deletes transients stored in the database with the functions that delete options
 *
 * Not `delete_transient()`: with a persistent object cache, it would look
 * there and leave the rows.
 *
 * The IDs are option IDs (meta IDs for the transients of a network), of
 * either row of a transient: its value or its timeout. Both rows are
 * deleted.
 *
 * WordPress keeps the name of every option it deletes, twice: in the hooks
 * that were fired (`delete_option_{$name}`), for the life of the process,
 * and in the options known not to exist (`notoptions`), which a persistent
 * object cache keeps and sends again on each deletion. Both are forgotten
 * after each batch: a million transients would otherwise take hundreds of
 * megabytes here, and leave their names in the cache of the site.
 */
final readonly class TransientsApiDeleter implements Deleter {

	/**
	 * @param int|null $network_id The network whose transients are deleted, stored in `sitemeta`; the ones
	 *                             of the site, stored in `options`, when null.
	 * @param bool $expired_only Whether the IDs are the ones of timeouts that have passed: a transient set
	 *                           again since the batch was read is then left alone.
	 */
	public function __construct(
		private wpdb $wpdb,
		private ?int $network_id = null,
		private bool $expired_only = false,
	) {
	}

	public function delete( array $ids ): Result {
		$deleted = 0;
		$failed  = [];
		$kept    = [];
		$names   = [];

		foreach ( $ids as $id ) {
			$option_name = $this->get_option_name( $id );

			// Gone, or set again, since the batch was read. WordPress deletes an expired transient
			// when it is read: a hook fired for another transient of the batch is enough.
			if ( null === $option_name ) {
				$kept[] = $id;
				continue;
			}

			// The value before its timeout, as WordPress does: a value without a timeout is a
			// transient that never expires. Interrupted in between, or with a query that failed,
			// the timeout is still there for the next run to find.
			$option_names = TransientsSqlDeleter::get_option_names( $option_name );
			if ( $this->expired_only ) {
				// The row that was read is the timeout.
				$option_names = array_reverse( $option_names );
			}

			$is_deleted = false;
			$is_left    = false;
			foreach ( $option_names as $name ) {
				$names[] = $name;

				if ( $this->delete_option( $name ) ) {
					$is_deleted = true;
				} elseif ( $this->has_option( $name ) ) {
					// Not a row that was never there: one that could not be deleted. What comes
					// after it stays.
					$is_left = true;
					break;
				}
			}

			if ( $is_left ) {
				$failed[] = $id;
			} elseif ( $is_deleted ) {
				++$deleted;
			} else {
				// Both rows went between the two looks at them.
				$kept[] = $id;
			}
		}

		$this->forget( $names );

		return new Result( $deleted, $failed, $kept );
	}

	/**
	 * Get the name of the option with this ID
	 *
	 * @return string|null Null when the task no longer deletes it: it is gone, or its timeout was moved forward.
	 */
	private function get_option_name( int $id ): ?string {
		$wpdb = $this->wpdb;

		[ $table, $id_column, $name_column, $value_column ] = null === $this->network_id
			? [ $wpdb->options, 'option_id', 'option_name', 'option_value' ]
			: [ $wpdb->sitemeta, 'meta_id', 'meta_key', 'meta_value' ];

		// The value of a timeout only: the one of a transient can weigh megabytes, and says nothing.
		$columns = $this->expired_only ? "{$name_column}, {$value_column}" : $name_column;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and column names.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT {$columns} FROM {$table} WHERE {$id_column} = %d", $id ), ARRAY_N );
		QueryException::throw_if_failed( $wpdb );

		if ( ! is_array( $row ) || ! is_string( $row[0] ?? null ) ) {
			return null;
		}

		if ( $this->expired_only && is_numeric( $row[1] ?? null ) && (int) $row[1] >= time() ) {
			return null;
		}

		return $row[0];
	}

	/**
	 * Whether the row of an option is in the database
	 *
	 * Asked there: the functions that delete an option answer false for one
	 * that could not be deleted as for one that doesn't exist.
	 */
	private function has_option( string $name ): bool {
		$wpdb = $this->wpdb;

		$found = null === $this->network_id
			? $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) )
			: $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->sitemeta} WHERE site_id = %d AND meta_key = %s LIMIT 1", $this->network_id, $name ) );
		QueryException::throw_if_failed( $wpdb );

		return null !== $found;
	}

	private function delete_option( string $name ): bool {
		return null === $this->network_id ? delete_option( $name ) : delete_network_option( $this->network_id, $name );
	}

	/**
	 * Forgets the names WordPress kept of the options it deleted
	 *
	 * @param list<string> $names
	 */
	private function forget( array $names ): void {
		if ( [] === $names ) {
			return;
		}

		// How many times each hook was fired, by name, for did_action(): one entry for each option.
		global $wp_actions;
		if ( is_array( $wp_actions ) ) {
			foreach ( $names as $name ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- only the entries this batch added.
				unset( $wp_actions[ "delete_option_{$name}" ], $wp_actions[ "pre_delete_site_option_{$name}" ], $wp_actions[ "delete_site_option_{$name}" ] );
			}
		}

		// The options known not to exist: asked for again, a name is looked up in the database, and
		// kept there by WordPress if it is still missing.
		[ $key, $group ] = null === $this->network_id || ! is_multisite()
			? [ 'notoptions', 'options' ]
			: [ "{$this->network_id}:notoptions", 'site-options' ];

		$notoptions = wp_cache_get( $key, $group );
		if ( ! is_array( $notoptions ) ) {
			return;
		}

		$remaining = array_diff_key( $notoptions, array_flip( $names ) );
		if ( count( $remaining ) < count( $notoptions ) ) {
			wp_cache_set( $key, $remaining, $group );
		}
	}
}
