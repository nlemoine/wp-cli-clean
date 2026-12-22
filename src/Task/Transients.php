<?php

namespace n5s\WpCliClean\Task;

use n5s\WpCliClean\Batch\Batches;
use n5s\WpCliClean\Batch\IdBatches;
use n5s\WpCliClean\Deleter\Deleter;
use n5s\WpCliClean\Deleter\NetworkTransientsSqlDeleter;
use n5s\WpCliClean\Deleter\TransientsApiDeleter;
use n5s\WpCliClean\Deleter\TransientsSqlDeleter;
use n5s\WpCliClean\Scope;
use wpdb;

/**
 * The transients stored in the database, expired ones unless told otherwise
 *
 * WordPress deletes an expired transient when it is read, and all of them
 * once a day from its cron: where the cron doesn't run, one that is never
 * read again stays forever. With a persistent object cache, transients are
 * not in the database at all: what is found there dates from before the
 * cache.
 *
 * One item is one transient: the row of its value and the row of its
 * timeout.
 */
final readonly class Transients implements Task {

	/**
	 * @param bool $all Whether transients that are not expired are deleted too.
	 * @param bool $network Whether they are the site transients of a multisite, stored in `sitemeta`.
	 */
	public function __construct(
		private wpdb $wpdb,
		private bool $all = false,
		private bool $network = false,
	) {
	}

	public function get_name(): string {
		return $this->network ? 'transients:network' : 'transients';
	}

	public function get_description(): string {
		if ( $this->network ) {
			return $this->all ? 'Every transient of the network.' : 'Expired transients of the network.';
		}

		return $this->all ? 'Every transient.' : 'Expired transients.';
	}

	public function get_table(): string {
		return (string) ( $this->network ? $this->wpdb->sitemeta : $this->wpdb->options );
	}

	public function get_batches( Scope $scope ): Batches {
		$wpdb  = $this->wpdb;
		$table = $this->get_table();

		[ $id_column, $name_column, $value_column ] = $this->network
			? [ 'meta_id', 'meta_key', 'meta_value' ]
			: [ 'option_id', 'option_name', 'option_value' ];

		$transient      = $wpdb->esc_like( '_transient_' ) . '%';
		$site_transient = $wpdb->esc_like( '_site_transient_' ) . '%';
		$timeout        = $wpdb->esc_like( '_transient_timeout_' ) . '%';
		$site_timeout   = $wpdb->esc_like( '_site_transient_timeout_' ) . '%';

		// The other row of a transient is looked for among the rows of the same network.
		$same_network = $this->network ? ' AND t.site_id = o.site_id' : '';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and column names.
		if ( $this->all ) {
			// One row per transient: its value. Or its timeout when it has no value: WordPress writes
			// the timeout first, a request that stopped in between left it alone.
			$where = (string) $wpdb->prepare(
				"( ( ( o.{$name_column} LIKE %s OR o.{$name_column} LIKE %s ) AND o.{$name_column} NOT LIKE %s AND o.{$name_column} NOT LIKE %s )"
				. " OR ( ( o.{$name_column} LIKE %s OR o.{$name_column} LIKE %s ) AND NOT EXISTS ( SELECT 1 FROM {$table} AS t WHERE t.{$name_column} = REPLACE( o.{$name_column}, '_transient_timeout_', '_transient_' ){$same_network} ) ) )",
				$transient,
				$site_transient,
				$timeout,
				$site_timeout,
				$timeout,
				$site_timeout
			);
		} else {
			// One row per transient: its timeout, which a transient without expiration doesn't have.
			//
			// A name alone doesn't make a timeout: `_transient_timeout_lock` is also the value of a
			// transient named `timeout_lock`, which would be deleted fresh along with the unrelated
			// `lock`. A timeout is a number, and the value of such a transient has a timeout of its
			// own, `_transient_timeout_timeout_lock`.
			//
			// Unless it has no expiration, and is a number itself: a counter named `timeout_retry`.
			// What tells it from a timeout is that WordPress loads it with every request, and never
			// a timeout. Only in the options table: the one of a network has no such column, and a
			// transient of a network named this way is still taken for a timeout there.
			$not_autoloaded = $this->network ? '' : " AND o.autoload IN ( 'no', 'off', 'auto-off' )";

			$where = (string) $wpdb->prepare(
				"( o.{$name_column} LIKE %s OR o.{$name_column} LIKE %s ) AND o.{$value_column} REGEXP '^[0-9]+$' AND CAST( o.{$value_column} AS UNSIGNED ) < %d{$not_autoloaded}"
				. " AND NOT EXISTS ( SELECT 1 FROM {$table} AS t WHERE t.{$name_column} = REPLACE( o.{$name_column}, '_transient_timeout_', '_transient_timeout_timeout_' ){$same_network} )",
				$timeout,
				$site_timeout,
				time()
			);
		}

		if ( $this->network ) {
			$where .= $wpdb->prepare( ' AND o.site_id = %d', get_current_network_id() );
		}
		// phpcs:enable

		return new IdBatches( $wpdb, "o.{$id_column}", "{$table} AS o", $where, $scope->batch_size );
	}

	public function get_api_deleter(): Deleter {
		return new TransientsApiDeleter( $this->wpdb, $this->network ? get_current_network_id() : null, ! $this->all );
	}

	public function get_sql_deleter(): Deleter {
		return $this->network
			? new NetworkTransientsSqlDeleter( $this->wpdb, get_current_network_id() )
			: new TransientsSqlDeleter( $this->wpdb );
	}

	public function is_in_all(): bool {
		return true;
	}

	public function get_after(): array {
		return [];
	}

	public function is_network_wide(): bool {
		return $this->network;
	}
}
