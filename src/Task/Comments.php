<?php

namespace n5s\WpCliClean\Task;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use n5s\WpCliClean\Batch\Batches;
use n5s\WpCliClean\Batch\IdBatches;
use n5s\WpCliClean\Deleter\CallbackDeleter;
use n5s\WpCliClean\Deleter\CommentsSqlDeleter;
use n5s\WpCliClean\Deleter\Deleter;
use n5s\WpCliClean\Scope;
use WP_Comment;
use wpdb;

/**
 * The comments nobody will read: spam and the trash
 */
final readonly class Comments implements Task {

	/**
	 * What each status is in the `comment_approved` column
	 */
	public const STATUSES = [
		'spam'       => 'spam',
		'trash'      => 'trash',
		'unapproved' => '0',
	];

	public const DEFAULT_STATUSES = [ 'spam', 'trash' ];

	/**
	 * The comments that are not waiting for moderation when they are not approved
	 *
	 * The notes of the block editor (since WordPress 6.9): a note is
	 * approved when it is resolved, an open one is still being discussed.
	 * WordPress leaves both types out of its own comment queries.
	 */
	private const UNMODERATED_TYPES = [ 'note', 'reaction' ];

	/**
	 * @param list<string> $statuses Among `spam`, `trash` and `unapproved`.
	 * @param DateTimeImmutable|null $before Only the comments made before this date.
	 * @param int $trash_days How many days a comment stays in the trash or the spam before it is deleted,
	 *                        when no date is given. 0 for none: all of them are deleted. A comment waiting
	 *                        for moderation is in neither: it is deleted whenever it was made.
	 */
	public function __construct(
		private wpdb $wpdb,
		private array $statuses = self::DEFAULT_STATUSES,
		private ?DateTimeImmutable $before = null,
		private int $trash_days = 0,
	) {
		if ( $trash_days < 0 ) {
			throw new InvalidArgumentException( sprintf( 'The days a comment stays in the trash must not be negative, got %d.', $trash_days ) );
		}

		$unknown = array_diff( $statuses, array_keys( self::STATUSES ) );
		if ( [] !== $unknown || [] === $statuses ) {
			throw new InvalidArgumentException(
				sprintf( 'Comment status must be among %s, got "%s".', implode( ', ', array_keys( self::STATUSES ) ), implode( ', ', $unknown ) )
			);
		}
	}

	public function get_name(): string {
		return 'comments';
	}

	public function get_description(): string {
		if ( null === $this->before && $this->trash_days > 0 ) {
			return sprintf( 'Spam comments and comments in the trash, for more than %d days.', $this->trash_days );
		}

		return 'Spam comments and comments in the trash.';
	}

	public function get_table(): string {
		return $this->wpdb->comments;
	}

	public function get_batches( Scope $scope ): Batches {
		return new IdBatches( $this->wpdb, 'c.comment_ID', "{$this->wpdb->comments} AS c", $this->get_where(), $scope->batch_size );
	}

	/**
	 * Get the condition of the comments to delete, on the `c` alias of the comments table
	 */
	private function get_where(): string {
		$wpdb = $this->wpdb;

		$where = (string) $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder per value.
			'c.comment_approved IN ( ' . implode( ', ', array_fill( 0, count( $this->statuses ), '%s' ) ) . ' )',
			$this->get_approved_values()
		);

		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder per value.
		$where .= $wpdb->prepare(
			" AND NOT ( c.comment_approved = '0' AND c.comment_type IN ( " . implode( ', ', array_fill( 0, count( self::UNMODERATED_TYPES ), '%s' ) ) . ' ) )',
			self::UNMODERATED_TYPES
		);
		// phpcs:enable

		if ( null !== $this->before ) {
			$where .= $wpdb->prepare( ' AND c.comment_date_gmt < %s', $this->before->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ) );
		} elseif ( $this->trash_days > 0 ) {
			// As long as WordPress keeps it, a comment in the trash can still be restored: not garbage
			// yet. WordPress notes when it put a comment in the trash or in the spam. A comment that
			// came in as spam has no such note: it has been spam since it was made.
			$since = time() - $this->trash_days * DAY_IN_SECONDS;

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a table name.
			$is_old = (string) $wpdb->prepare(
				"c.comment_date_gmt < %s AND NOT EXISTS ( SELECT 1 FROM {$wpdb->commentmeta} AS t WHERE t.comment_id = c.comment_ID AND t.meta_key = '_wp_trash_meta_time' AND CAST( t.meta_value AS UNSIGNED ) >= %d )",
				gmdate( 'Y-m-d H:i:s', $since ),
				$since
			);
			// phpcs:enable

			// A comment waiting for moderation is in no trash: asked for, all of them are.
			$where .= in_array( 'unapproved', $this->statuses, true )
				? " AND ( c.comment_approved = '0' OR ( {$is_old} ) )"
				: " AND {$is_old}";
		}

		return $where;
	}

	public function get_api_deleter(): Deleter {
		$approved_values = $this->get_approved_values();

		return new CallbackDeleter(
			static function ( int $id ) use ( $approved_values ): ?bool {
				// Approved or restored since the batch was read, or deleted with its note.
				$comment = get_comment( $id );
				if ( ! $comment instanceof WP_Comment || ! in_array( $comment->comment_approved, $approved_values, true ) ) {
					return null;
				}

				return wp_delete_comment( $id, true );
			}
		);
	}

	public function get_sql_deleter(): Deleter {
		// With the condition of the walk: taken out of the spam since the batch was read, a comment stays.
		return new CommentsSqlDeleter( $this->wpdb, $this->get_where() );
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

	/**
	 * Get what the statuses are in the `comment_approved` column
	 *
	 * @return list<string>
	 */
	private function get_approved_values(): array {
		return array_map( static fn( string $status ): string => self::STATUSES[ $status ], $this->statuses );
	}
}
