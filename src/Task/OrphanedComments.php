<?php

namespace n5s\WpCliClean\Task;

use n5s\WpCliClean\Batch\Batches;
use n5s\WpCliClean\Batch\IdBatches;
use n5s\WpCliClean\Deleter\CallbackDeleter;
use n5s\WpCliClean\Deleter\CommentsSqlDeleter;
use n5s\WpCliClean\Deleter\Deleter;
use n5s\WpCliClean\Scope;
use WP_Comment;
use wpdb;

/**
 * The comments on posts that are gone
 *
 * A comment on no post at all (post ID 0) is left alone: a plugin can
 * store notes that way.
 */
final readonly class OrphanedComments implements Task {

	public function __construct( private wpdb $wpdb ) {
	}

	public function get_name(): string {
		return 'orphans:comments';
	}

	public function get_description(): string {
		return 'Comments on posts that no longer exist.';
	}

	public function get_table(): string {
		return $this->wpdb->comments;
	}

	public function get_batches( Scope $scope ): Batches {
		$wpdb = $this->wpdb;

		return new IdBatches(
			$wpdb,
			'c.comment_ID',
			"{$wpdb->comments} AS c LEFT JOIN {$wpdb->posts} AS p ON p.ID = c.comment_post_ID",
			'c.comment_post_ID > 0 AND p.ID IS NULL',
			$scope->batch_size
		);
	}

	public function get_api_deleter(): Deleter {
		return new CallbackDeleter(
			static function ( int $id ): ?bool {
				// Gone since the batch was read: WordPress deletes the reactions to a note with the
				// note, and both can be in the batch. Not a comment that could not be deleted.
				if ( ! get_comment( $id ) instanceof WP_Comment ) {
					return null;
				}

				return wp_delete_comment( $id, true );
			}
		);
	}

	public function get_sql_deleter(): Deleter {
		return new CommentsSqlDeleter( $this->wpdb );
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
