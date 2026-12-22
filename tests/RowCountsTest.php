<?php

namespace n5s\WpCliClean\Tests;

use n5s\WpCliClean\QueryException;
use n5s\WpCliClean\RowCounts;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * The rows of the tables `wp clean status` tells a share of.
 */
final class RowCountsTest extends TestCase {

	public function test_a_table_is_counted_once_however_many_tasks_ask(): void {
		$wpdb = new wpdb();
		$wpdb->insert( 'wp_posts', [ 'ID' => 1 ] );
		$wpdb->insert( 'wp_posts', [ 'ID' => 2 ] );
		$wpdb->insert(
			'wp_postmeta',
			[
				'meta_id' => 1,
				'post_id' => 1,
			]
		);

		$row_counts = new RowCounts( $wpdb );

		$this->assertSame( 2, $row_counts->get( 'wp_posts' ) );
		$this->assertSame( 2, $row_counts->get( 'wp_posts' ) );
		$this->assertSame( 1, $row_counts->get( 'wp_postmeta' ) );
		$this->assertSame( 2, $row_counts->get( 'wp_posts' ) );

		$this->assertSame( [ 'SELECT COUNT(*) FROM wp_posts', 'SELECT COUNT(*) FROM wp_postmeta' ], $wpdb->log );
	}

	public function test_an_empty_table_is_not_counted_again(): void {
		$wpdb       = new wpdb();
		$row_counts = new RowCounts( $wpdb );

		$this->assertSame( 0, $row_counts->get( 'wp_posts' ) );
		$this->assertSame( 0, $row_counts->get( 'wp_posts' ) );
		$this->assertCount( 1, $wpdb->log );
	}

	public function test_a_table_that_cant_be_counted_is_not_an_empty_one(): void {
		$this->expectException( QueryException::class );

		( new RowCounts( new wpdb() ) )->get( 'wp_gone' );
	}
}
