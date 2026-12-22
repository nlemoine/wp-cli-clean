<?php

namespace n5s\WpCliClean\Task;

use DateTimeImmutable;
use InvalidArgumentException;
use n5s\WpCliClean\Batch\Batches;
use n5s\WpCliClean\Batch\IdBatches;
use n5s\WpCliClean\Deleter\CallbackDeleter;
use n5s\WpCliClean\Deleter\Deleter;
use n5s\WpCliClean\Deleter\PostsSqlDeleter;
use n5s\WpCliClean\Scope;
use WP_Post;
use wpdb;

/**
 * The posts nobody will publish: auto-drafts and the trash
 */
final readonly class Posts implements Task {

	public const STATUSES = [ 'auto-draft', 'trash' ];

	/**
	 * How long WordPress keeps an auto-draft, in days
	 *
	 * See wp_delete_auto_drafts().
	 */
	public const AUTO_DRAFT_DAYS = 7;

	/**
	 * @param list<string> $statuses Among `auto-draft` and `trash`.
	 * @param DateTimeImmutable|null $before Only the posts put in the trash, and the auto-drafts made,
	 *                                       before this date. When null, auto-drafts are still kept as
	 *                                       long as WordPress keeps them.
	 * @param list<string> $post_types Only the posts of these types, of every type when empty.
	 * @param int $trash_days How many days a post stays in the trash before it is deleted, when no date
	 *                        is given. 0 for none: the whole trash is deleted.
	 */
	public function __construct(
		private wpdb $wpdb,
		private array $statuses = self::STATUSES,
		private ?DateTimeImmutable $before = null,
		private array $post_types = [],
		private int $trash_days = 0,
	) {
		if ( $trash_days < 0 ) {
			throw new InvalidArgumentException( sprintf( 'The days a post stays in the trash must not be negative, got %d.', $trash_days ) );
		}

		$unknown = array_diff( $statuses, self::STATUSES );
		if ( [] !== $unknown || [] === $statuses ) {
			throw new InvalidArgumentException(
				sprintf( 'Post status must be among %s, got "%s".', implode( ', ', self::STATUSES ), implode( ', ', $unknown ) )
			);
		}
	}

	public function get_name(): string {
		return 'posts';
	}

	public function get_description(): string {
		if ( null === $this->before && $this->trash_days > 0 ) {
			return sprintf( 'Posts in the trash for more than %d days and auto-drafts, with everything attached to them.', $this->trash_days );
		}

		return 'Posts in the trash and auto-drafts, with everything attached to them.';
	}

	public function get_table(): string {
		return $this->wpdb->posts;
	}

	public function get_batches( Scope $scope ): Batches {
		return new IdBatches( $this->wpdb, 'p.ID', "{$this->wpdb->posts} AS p", $this->get_where(), $scope->batch_size );
	}

	/**
	 * Get the condition of the posts to delete, on the `p` alias of the posts table
	 */
	private function get_where(): string {
		$wpdb = $this->wpdb;

		// Compared to local dates: an auto-draft has no GMT one.
		$before = $this->before?->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' );

		$statuses = [];
		if ( in_array( 'trash', $this->statuses, true ) ) {
			// As long as WordPress keeps it, a post in the trash can still be restored: not garbage yet.
			$trashed_before = $before;
			if ( null === $trashed_before && $this->trash_days > 0 ) {
				$trashed_before = ( new DateTimeImmutable( 'now', wp_timezone() ) )->modify( sprintf( '-%d days', $this->trash_days ) )->format( 'Y-m-d H:i:s' );
			}

			// Putting a post in the trash modifies it.
			$statuses[] = null === $trashed_before
				? "p.post_status = 'trash'"
				: (string) $wpdb->prepare( "( p.post_status = 'trash' AND p.post_modified < %s )", $trashed_before );
		}
		if ( in_array( 'auto-draft', $this->statuses, true ) ) {
			// By its date, as wp_delete_auto_drafts(): WordPress moves it forward to keep an auto-draft
			// (the ones of a Customizer changeset). One of the recent ones may be the post someone is writing.
			$statuses[] = (string) $wpdb->prepare(
				"( p.post_status = 'auto-draft' AND p.post_date < %s )",
				$before ?? ( new DateTimeImmutable( 'now', wp_timezone() ) )->modify( sprintf( '-%d days', self::AUTO_DRAFT_DAYS ) )->format( 'Y-m-d H:i:s' )
			);
		}
		$where = '( ' . implode( ' OR ', $statuses ) . ' )';

		if ( [] !== $this->post_types ) {
			// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder per value.
			$where .= $wpdb->prepare(
				' AND p.post_type IN ( ' . implode( ', ', array_fill( 0, count( $this->post_types ), '%s' ) ) . ' )',
				$this->post_types
			);
			// phpcs:enable
		}

		return $where;
	}

	public function get_api_deleter(): Deleter {
		$statuses = $this->statuses;

		return new CallbackDeleter(
			static function ( int $id ) use ( $statuses ): ?bool {
				// Restored from the trash, or saved, since the batch was read: as wp_scheduled_delete(), look again.
				$post = get_post( $id );
				if ( ! $post instanceof WP_Post || ! in_array( $post->post_status, $statuses, true ) ) {
					return null;
				}

				return wp_delete_post( $id, true ) instanceof WP_Post;
			}
		);
	}

	public function get_sql_deleter(): Deleter {
		// With the condition of the walk: restored from the trash since the batch was read, a post stays.
		return new PostsSqlDeleter( $this->wpdb, $this->get_where() );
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
