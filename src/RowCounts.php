<?php

namespace n5s\WpCliClean;

use wpdb;

/**
 * How many rows tables have, each counted once
 *
 * Tasks share tables: asked for each task, `wp clean status` would count
 * the posts four times and their metadata three, and counting the rows of
 * a table reads a whole index.
 */
final class RowCounts {

	/**
	 * @var array<string, int>
	 */
	private array $counts = [];

	public function __construct( private readonly wpdb $wpdb ) {
	}

	/**
	 * @param string $table Name of the table, with its prefix.
	 * @throws QueryException When the table can't be counted.
	 */
	public function get( string $table ): int {
		if ( ! isset( $this->counts[ $table ] ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a table name.
			$count = (int) $this->wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
			QueryException::throw_if_failed( $this->wpdb );

			$this->counts[ $table ] = $count;
		}

		return $this->counts[ $table ];
	}
}
