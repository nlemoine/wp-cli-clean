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
 * The oEmbed responses cached as `oembed_cache` posts
 *
 * Where WordPress caches the embeds that are not in a post: widgets,
 * template parts.
 */
final readonly class OembedPosts implements Task {

	public function __construct( private wpdb $wpdb ) {
	}

	public function get_name(): string {
		return 'oembed:posts';
	}

	public function get_description(): string {
		return 'oEmbed responses cached as posts.';
	}

	public function get_table(): string {
		return $this->wpdb->posts;
	}

	public function get_batches( Scope $scope ): Batches {
		$wpdb = $this->wpdb;

		return new IdBatches( $wpdb, 'p.ID', "{$wpdb->posts} AS p", "p.post_type = 'oembed_cache'", $scope->batch_size );
	}

	public function get_api_deleter(): Deleter {
		$wpdb = $this->wpdb;

		return new CallbackDeleter(
			static fn( int $id ): ?bool => Outcome::of( wp_delete_post( $id, true ) instanceof WP_Post, $wpdb, $wpdb->posts, 'ID', $id )
		);
	}

	public function get_sql_deleter(): Deleter {
		return new PostsSqlDeleter( $this->wpdb );
	}

	public function is_in_all(): bool {
		return false;
	}

	public function get_after(): array {
		return [];
	}

	public function is_network_wide(): bool {
		return false;
	}
}
