<?php

namespace n5s\WpCliClean\Task;

use DateTimeImmutable;
use InvalidArgumentException;
use n5s\WpCliClean\Batch\Batches;
use n5s\WpCliClean\Batch\RevisionBatches;
use n5s\WpCliClean\Deleter\CallbackDeleter;
use n5s\WpCliClean\Deleter\Deleter;
use n5s\WpCliClean\Deleter\Outcome;
use n5s\WpCliClean\Deleter\PostsSqlDeleter;
use n5s\WpCliClean\Memory\RuntimeMemory;
use n5s\WpCliClean\Scope;
use WP_Post;
use wpdb;

/**
 * The revisions of posts beyond what each post keeps
 */
final readonly class Revisions implements Task {

	/**
	 * @param list<int> $post_ids Only the revisions of these posts, of every post when empty.
	 * @param int|null $keep How many revisions each post keeps; what the site keeps when null and no date is given.
	 * @param DateTimeImmutable|null $before Only the revisions made before this date.
	 * @param list<string> $post_types Only the revisions of posts of these types, of every type when empty.
	 * @param bool $include_autosaves Whether autosaves are deleted like other revisions.
	 */
	public function __construct(
		private wpdb $wpdb,
		private RuntimeMemory $runtime_memory,
		private array $post_ids = [],
		private ?int $keep = null,
		private ?DateTimeImmutable $before = null,
		private array $post_types = [],
		private bool $include_autosaves = false,
	) {
		if ( [] !== array_filter( $post_ids, static fn( int $post_id ): bool => $post_id < 1 ) ) {
			throw new InvalidArgumentException( 'Post IDs must be numbers above 0.' );
		}
	}

	public function get_name(): string {
		return 'revisions';
	}

	public function get_description(): string {
		return 'Revisions beyond the number each post keeps.';
	}

	public function get_table(): string {
		return $this->wpdb->posts;
	}

	public function get_batches( Scope $scope ): Batches {
		return new RevisionBatches(
			$this->wpdb,
			$this->runtime_memory,
			$scope->batch_size,
			$this->post_ids,
			$this->post_types,
			$this->keep,
			$this->before,
			$this->include_autosaves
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
		return [];
	}

	public function is_network_wide(): bool {
		return false;
	}
}
