<?php

namespace n5s\WpCliClean\Task;

use n5s\WpCliClean\Batch\Batches;
use n5s\WpCliClean\Batch\IdBatches;
use n5s\WpCliClean\Deleter\CallbackDeleter;
use n5s\WpCliClean\Deleter\Deleter;
use n5s\WpCliClean\Deleter\Outcome;
use n5s\WpCliClean\Deleter\PostsSqlDeleter;
use n5s\WpCliClean\Scope;
use WP_Post;
use wpdb;

/**
 * The revisions of posts that are gone
 */
final readonly class OrphanedRevisions implements Task {

	public function __construct( private wpdb $wpdb ) {
	}

	public function get_name(): string {
		return 'orphans:revisions';
	}

	public function get_description(): string {
		return 'Revisions of posts that no longer exist.';
	}

	public function get_table(): string {
		return $this->wpdb->posts;
	}

	public function get_batches( Scope $scope ): Batches {
		$wpdb = $this->wpdb;

		return new IdBatches(
			$wpdb,
			'r.ID',
			"{$wpdb->posts} AS r LEFT JOIN {$wpdb->posts} AS p ON p.ID = r.post_parent",
			"r.post_type = 'revision' AND p.ID IS NULL",
			$scope->batch_size
		);
	}

	public function get_api_deleter(): Deleter {
		$wpdb = $this->wpdb;

		return new CallbackDeleter(
			static fn( int $id ): ?bool => Outcome::of( wp_delete_post_revision( $id ) instanceof WP_Post, $wpdb, $wpdb->posts, 'ID', $id )
		);
	}

	public function get_sql_deleter(): Deleter {
		return new PostsSqlDeleter( $this->wpdb );
	}

	public function is_in_all(): bool {
		return true;
	}

	public function get_after(): array {
		return [ 'revisions', 'posts', 'comments', 'oembed' ];
	}

	public function is_network_wide(): bool {
		return false;
	}
}
