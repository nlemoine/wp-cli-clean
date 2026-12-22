<?php

namespace n5s\WpCliClean;

use DateTimeImmutable;
use InvalidArgumentException;
use n5s\WpCliClean\Memory\RuntimeMemory;
use n5s\WpCliClean\Task\Comments;
use n5s\WpCliClean\Task\DuplicatedMeta;
use n5s\WpCliClean\Task\OembedMeta;
use n5s\WpCliClean\Task\OembedPosts;
use n5s\WpCliClean\Task\OembedTransients;
use n5s\WpCliClean\Task\OrphanedComments;
use n5s\WpCliClean\Task\OrphanedMeta;
use n5s\WpCliClean\Task\OrphanedRevisions;
use n5s\WpCliClean\Task\OrphanedTermRelationships;
use n5s\WpCliClean\Task\Posts;
use n5s\WpCliClean\Task\Revisions;
use n5s\WpCliClean\Task\Task;
use n5s\WpCliClean\Task\Transients;
use n5s\WpCliClean\Task\UnusedTerms;
use wpdb;

/**
 * Creates the tasks of the package
 */
final readonly class TaskFactory {

	/**
	 * The kinds of orphans, by the name they are asked by
	 */
	public const ORPHAN_TYPES = [ 'postmeta', 'commentmeta', 'termmeta', 'usermeta', 'blogmeta', 'term-relationships', 'revisions', 'comments' ];

	/**
	 * The kinds of duplicates, by the name they are asked by
	 */
	public const DUPLICATE_TYPES = [ 'postmeta', 'commentmeta', 'termmeta', 'usermeta' ];

	public function __construct(
		private wpdb $wpdb,
		private RuntimeMemory $runtime_memory,
	) {
	}

	/**
	 * Creates the registry `wp clean status` and `wp clean run` read
	 *
	 * With every task of the package, set as the command of the same name
	 * runs it by default, and the tasks plugins add.
	 */
	public function create_registry(): TaskRegistry {
		$registry = new TaskRegistry();

		$tasks = array_merge(
			[
				new Revisions( $this->wpdb, $this->runtime_memory ),
				$this->create_posts(),
				$this->create_comments(),
			],
			$this->create_transients(),
			$this->create_oembed(),
			$this->create_orphans(),
			$this->create_duplicates(),
			[ new UnusedTerms( $this->wpdb ) ]
		);

		foreach ( $tasks as $task ) {
			$registry->register( $task );
		}

		/**
		 * Fires when `wp clean status` and `wp clean run` list the tasks.
		 *
		 * @param TaskRegistry $registry Where a plugin registers its own tasks.
		 */
		do_action( 'wp_cli_clean_register_tasks', $registry );

		return $registry;
	}

	/**
	 * Creates the task of `wp clean posts`
	 *
	 * Without a date, what was put in the trash is left there as long as
	 * WordPress keeps it, as an auto-draft is: it can still be restored, it
	 * is not garbage yet. A date says otherwise, and a period of no time
	 * (`--older-than=0d`) stands for the whole trash.
	 *
	 * @param list<string> $statuses Among `auto-draft` and `trash`; both when empty.
	 * @param DateTimeImmutable|null $before Only the posts put in the trash, and the auto-drafts made, before this date.
	 * @param list<string> $post_types Only the posts of these types, of every type when empty.
	 * @throws InvalidArgumentException When a status is unknown.
	 */
	public function create_posts( array $statuses = [], ?DateTimeImmutable $before = null, array $post_types = [] ): Posts {
		return new Posts( $this->wpdb, [] === $statuses ? Posts::STATUSES : $statuses, $before, $post_types, self::get_trash_days() );
	}

	/**
	 * Creates the task of `wp clean comments`
	 *
	 * Without a date, what was put in the trash or in the spam is left
	 * there as long as WordPress keeps what is in the trash.
	 *
	 * @param list<string> $statuses Among `spam`, `trash` and `unapproved`; `spam` and `trash` when empty.
	 * @param DateTimeImmutable|null $before Only the comments made before this date.
	 * @throws InvalidArgumentException When a status is unknown.
	 */
	public function create_comments( array $statuses = [], ?DateTimeImmutable $before = null ): Comments {
		return new Comments( $this->wpdb, [] === $statuses ? Comments::DEFAULT_STATUSES : $statuses, $before, self::get_trash_days() );
	}

	/**
	 * Get how many days WordPress keeps what is in the trash, before it deletes it itself
	 *
	 * @return int 0 when the site has no trash (`EMPTY_TRASH_DAYS` at 0): what is deleted there is gone at once.
	 */
	private static function get_trash_days(): int {
		return defined( 'EMPTY_TRASH_DAYS' ) ? max( 0, (int) EMPTY_TRASH_DAYS ) : 30;
	}

	/**
	 * @param bool $all Whether transients that are not expired are deleted too.
	 * @return list<Task> The transients of the site, and on a multisite the ones of the network.
	 */
	public function create_transients( bool $all = false ): array {
		$tasks = [ new Transients( $this->wpdb, $all ) ];
		if ( is_multisite() ) {
			$tasks[] = new Transients( $this->wpdb, $all, true );
		}

		return $tasks;
	}

	/**
	 * @param bool $loose Whether any name starting like the name of a cache is one.
	 * @return list<Task>
	 */
	public function create_oembed( bool $loose = false ): array {
		return [
			new OembedMeta( $this->wpdb, $loose ),
			new OembedPosts( $this->wpdb ),
			new OembedTransients( $this->wpdb, $loose ),
		];
	}

	/**
	 * @param list<string> $types Among {@see self::ORPHAN_TYPES}; every kind when empty.
	 * @param list<string> $exclude_keys Meta keys to leave alone, `*` standing for any run of characters.
	 * @return list<Task>
	 * @throws InvalidArgumentException When a kind is unknown, or has no table on this site.
	 */
	public function create_orphans( array $types = [], array $exclude_keys = [] ): array {
		// Only a multisite has the table, and only once its network was upgraded to WordPress 5.1.
		$has_blogmeta = is_multisite() && is_site_meta_supported();
		if ( in_array( 'blogmeta', $types, true ) && ! $has_blogmeta ) {
			throw new InvalidArgumentException( is_multisite() ? 'This network has no blogmeta table.' : 'There is no blogmeta table on a single site.' );
		}

		$tasks = [];
		foreach ( self::get_types( self::ORPHAN_TYPES, $types ) as $type ) {
			if ( 'blogmeta' === $type && ! $has_blogmeta ) {
				continue;
			}

			$tasks[] = match ( $type ) {
				'term-relationships' => new OrphanedTermRelationships( $this->wpdb ),
				'revisions'          => new OrphanedRevisions( $this->wpdb ),
				'comments'           => new OrphanedComments( $this->wpdb ),
				default              => new OrphanedMeta( $this->wpdb, substr( $type, 0, -4 ), $exclude_keys ),
			};
		}

		return $tasks;
	}

	/**
	 * @param list<string> $types Among {@see self::DUPLICATE_TYPES}; every kind when empty.
	 * @param list<string> $exclude_keys Meta keys to leave alone, `*` standing for any run of characters.
	 * @return list<Task>
	 * @throws InvalidArgumentException When a kind is unknown.
	 */
	public function create_duplicates( array $types = [], array $exclude_keys = [] ): array {
		return array_map(
			fn( string $type ): Task => new DuplicatedMeta( $this->wpdb, substr( $type, 0, -4 ), $exclude_keys ),
			self::get_types( self::DUPLICATE_TYPES, $types )
		);
	}

	/**
	 * Get the kinds asked for, in the order of the known ones
	 *
	 * @param list<string> $known
	 * @param list<string> $types
	 * @return list<string>
	 * @throws InvalidArgumentException When a kind is unknown.
	 */
	private static function get_types( array $known, array $types ): array {
		$unknown = array_diff( $types, $known );
		if ( [] !== $unknown ) {
			throw new InvalidArgumentException(
				sprintf( 'Type must be among %s, got "%s".', implode( ', ', $known ), implode( ', ', $unknown ) )
			);
		}

		return [] === $types ? $known : array_values( array_intersect( $known, $types ) );
	}
}
