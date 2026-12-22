<?php

namespace n5s\WpCliClean\Tests\Fake;

use wpdb;

/**
 * A database that answers with the pages it was given, then with nothing
 *
 * For what a real one never answers: rows out of order, an ID twice.
 */
final class PagesWpdb extends wpdb {

	/**
	 * @var list<list<array<int|string, mixed>>>
	 */
	public array $pages = [];

	/**
	 * What a query has to contain to be given a page; any query when empty
	 */
	public string $only_for = '';

	public function get_results( string $query, string $output = 'OBJECT' ): array {
		if ( '' !== $this->only_for && ! str_contains( $query, $this->only_for ) ) {
			return [];
		}

		$this->log[] = $query;

		return array_shift( $this->pages ) ?? [];
	}
}
