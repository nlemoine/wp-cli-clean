<?php

namespace n5s\WpCliClean\Batch;

use DateTimeImmutable;
use DateTimeZone;
use Generator;
use InvalidArgumentException;
use n5s\WpCliClean\Memory\RuntimeMemory;
use n5s\WpCliClean\QueryException;
use n5s\WpCliClean\SkippedException;
use WP_Post;
use wpdb;

/**
 * The revisions in excess, walked post by post
 *
 * Which revisions are in excess is decided for each post: the walk follows
 * the IDs of the posts that have revisions, not the IDs of the revisions.
 * Posts within the limit cost nothing more than being counted.
 *
 * Without a number of revisions to keep nor a date, the limit is the one of
 * the site: `wp_revisions_to_keep()`, that is `WP_POST_REVISIONS` and the
 * filters of each post type. A post whose revisions are not limited is left
 * alone, and so is a post whose type is not registered or keeps no
 * revisions: WordPress answers 0 for both, and deletes the revisions of
 * neither. So is a post the site keeps no revision of (`WP_POST_REVISIONS`
 * at 0): WordPress stops making revisions then, and never deletes the ones
 * the post has. Deleting them all is for who asks, with a number.
 *
 * The limit of the site is asked without `get_post()`, which would leave
 * every post that has revisions in the object cache the site shares, its
 * content included. When no filter is hooked, the limit is the one of the
 * post type and no post is read at all. When one is, it is handed posts
 * read from the database and kept out of the cache. So are the revisions
 * handed to `wp_save_post_revision_revisions_before_deletion`, with which
 * a site takes revisions out of the ones WordPress trims.
 */
final readonly class RevisionBatches implements Batches {

	/**
	 * How many posts are read at a time to be handed to a filter, with their content
	 */
	private const POSTS_PER_QUERY = 100;

	/**
	 * @param list<int> $post_ids Only the revisions of these posts, of every post when empty.
	 * @param list<string> $post_types Only the revisions of posts of these types, of every type when empty.
	 * @param int|null $keep How many revisions each post keeps, the most recent ones.
	 * @param DateTimeImmutable|null $before Only the revisions made before this date.
	 * @param bool $include_autosaves Whether autosaves are deleted like other revisions.
	 */
	public function __construct(
		private wpdb $wpdb,
		private RuntimeMemory $runtime_memory,
		private int $batch_size,
		private array $post_ids = [],
		private array $post_types = [],
		private ?int $keep = null,
		private ?DateTimeImmutable $before = null,
		private bool $include_autosaves = false,
	) {
		if ( $batch_size < 1 ) {
			throw new InvalidArgumentException( sprintf( 'Batch size must be at least 1, got %d.', $batch_size ) );
		}

		if ( null !== $keep && $keep < 0 ) {
			throw new InvalidArgumentException( sprintf( 'The number of revisions to keep must not be negative, got %d.', $keep ) );
		}
	}

	/**
	 * Get the revisions of a post that are in excess
	 *
	 * As WordPress does when it saves a revision: the oldest ones beyond
	 * the number to keep, and autosaves count among the kept ones.
	 *
	 * @param int $post_id
	 * @param list<array{ID: int, post_name: string, post_date_gmt: string}> $revisions The revisions of the post, oldest first.
	 * @param int $keep How many revisions the post keeps.
	 * @param string|null $before Only the revisions made before this date, as stored: `Y-m-d H:i:s` in GMT.
	 * @param bool $include_autosaves Whether autosaves are deleted like other revisions.
	 * @return list<int>
	 */
	public static function get_excess( int $post_id, array $revisions, int $keep, ?string $before = null, bool $include_autosaves = false ): array {
		$excess = [];

		foreach ( array_slice( $revisions, 0, max( 0, count( $revisions ) - $keep ) ) as $revision ) {
			// As wp_is_post_autosave(): the name of an autosave starts with the ID of its post.
			if ( ! $include_autosaves && str_starts_with( $revision['post_name'], "{$post_id}-autosave" ) ) {
				continue;
			}

			if ( null !== $before && $revision['post_date_gmt'] >= $before ) {
				continue;
			}

			$excess[] = $revision['ID'];
		}

		return $excess;
	}

	/**
	 * @return Generator<int, int>
	 */
	public function getIterator(): Generator {
		foreach ( $this->read_batches() as $batch ) {
			foreach ( $batch->ids as $id ) {
				yield $id => $id;
			}
		}
	}

	/**
	 * @return Generator<int, Batch>
	 * @throws SkippedException When the limit is the one of the site, and the site has none or keeps no revisions.
	 */
	public function read_batches(): Generator {
		$before    = $this->before?->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$cursor    = 0;
		$ids       = [];
		$limited   = 0;
		$unlimited = 0;
		$disabled  = 0;

		// Whether the site says how many revisions a post keeps: no number, no date was given.
		$is_site_limit = null === $this->keep && null === $this->before;

		while ( true ) {
			$page = $this->get_page( $cursor );
			if ( [] === $page ) {
				break;
			}

			// For the whole page, before its first batch is handed over.
			$limits = $this->get_limits( array_column( $page, 'post_type', 'post_id' ) );

			foreach ( $page as [ 'post_id' => $post_id, 'count' => $count ] ) {
				if ( $post_id <= $cursor ) {
					throw new UnexpectedQueryResultException(
						sprintf( 'The walk asked for post IDs above %d in ascending order and got %d.', $cursor, $post_id )
					);
				}
				$cursor = $post_id;

				$keep = $limits[ $post_id ] ?? null;
				if ( null === $keep ) {
					continue;
				}
				if ( $keep < 0 ) {
					++$unlimited;
					continue;
				}
				// The site keeps none: WordPress makes no revision of the post, and trims none.
				if ( 0 === $keep && $is_site_limit ) {
					++$disabled;
					continue;
				}
				++$limited;

				if ( $count <= $keep ) {
					continue;
				}

				array_push( $ids, ...self::get_excess( $post_id, $this->get_trimmed_revisions( $post_id ), $keep, $before, $this->include_autosaves ) );

				foreach ( array_chunk( $ids, max( 1, $this->batch_size ) ) as $batch ) {
					// The last one waits for the revisions of the next posts.
					if ( count( $batch ) < $this->batch_size ) {
						$ids = $batch;
						break;
					}

					$ids = [];
					yield new Batch( $batch );
				}
			}

			// What the filters of the site loaded to answer, see get_limits().
			$this->runtime_memory->release();
		}

		if ( [] !== $ids ) {
			yield new Batch( $ids );
		}

		// Only for the posts the site itself keeps every revision of. The ones whose type is left
		// alone don't make a site that limits its revisions one that doesn't.
		if ( 0 === $limited && $unlimited > 0 ) {
			throw new SkippedException( 'Revisions are not limited on this site (WP_POST_REVISIONS): tell `wp clean revisions` which ones to delete with --keep, --older-than or --before.' );
		}

		if ( 0 === $limited && $disabled > 0 ) {
			throw new SkippedException( 'This site keeps no revisions (WP_POST_REVISIONS), and WordPress leaves alone the ones it has: tell `wp clean revisions` to delete them with --keep=0, --older-than or --before.' );
		}
	}

	/**
	 * @throws SkippedException When the limit is the one of the site, and the site has none or keeps no revisions.
	 */
	public function count(): int {
		$count = 0;
		foreach ( $this->read_batches() as $batch ) {
			$count += count( $batch->ids );
		}

		return $count;
	}

	/**
	 * Get the next posts that have revisions, with how many each has
	 *
	 * A revision whose post is gone is not counted: it is an orphan, not a
	 * revision in excess.
	 *
	 * @return list<array{post_id: int, post_type: string, count: int}> In ascending order of post ID.
	 */
	private function get_page( int $cursor ): array {
		$wpdb = $this->wpdb;

		$where = '';
		$args  = [ $cursor ];
		if ( [] !== $this->post_ids ) {
			$where .= ' AND r.post_parent IN ( ' . implode( ', ', array_fill( 0, count( $this->post_ids ), '%d' ) ) . ' )';
			$args   = array_merge( $args, $this->post_ids );
		}
		if ( [] !== $this->post_types ) {
			$where .= ' AND p.post_type IN ( ' . implode( ', ', array_fill( 0, count( $this->post_types ), '%s' ) ) . ' )';
			$args   = array_merge( $args, $this->post_types );
		}
		$args[] = $this->batch_size;

		// The type of the post, which a group has one of: MIN() only says so to a database that asks.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders only, one per value.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.post_parent, MIN( p.post_type ), COUNT(*) FROM {$wpdb->posts} AS r INNER JOIN {$wpdb->posts} AS p ON p.ID = r.post_parent WHERE r.post_type = 'revision' AND r.post_status = 'inherit' AND r.post_parent > %d {$where} GROUP BY r.post_parent ORDER BY r.post_parent ASC LIMIT %d",
				$args
			),
			ARRAY_N
		);
		// phpcs:enable
		QueryException::throw_if_failed( $wpdb );

		$page = [];
		foreach ( $rows as [ $post_id, $post_type, $count ] ) {
			$page[] = [
				'post_id'   => (int) $post_id,
				'post_type' => (string) $post_type,
				'count'     => (int) $count,
			];
		}

		return $page;
	}

	/**
	 * Get how many revisions each post keeps
	 *
	 * @param array<int, string> $post_types The type of each post, by post ID.
	 * @return array<int, int|null> By post ID. -1 when the site keeps every revision of the post. Null when the
	 *                              revisions of the post are left alone because of its type, whatever the site
	 *                              keeps, or when the post is gone.
	 */
	private function get_limits( array $post_types ): array {
		if ( null !== $this->keep ) {
			return array_fill_keys( array_keys( $post_types ), $this->keep );
		}

		// Only a date was given: it alone tells which revisions go.
		if ( null !== $this->before ) {
			return array_fill_keys( array_keys( $post_types ), 0 );
		}

		$limits     = [];
		$type_limit = [];
		$asked      = [];

		foreach ( $post_types as $post_id => $post_type ) {
			$limits[ $post_id ] = null;

			// Not registered: the plugin of the post type is off, or left out with --skip-plugins, and
			// nothing says its revisions are not wanted.
			//
			// Without revisions: the type makes none, and WordPress never trims the ones it has,
			// wp_save_post_revision() returns before. They date from when it kept some, or it only
			// keeps some where its plugin says so (in the admin). 0 would delete them all, on a site
			// that limits nothing too.
			if ( ! post_type_exists( $post_type ) || ! post_type_supports( $post_type, 'revisions' ) ) {
				continue;
			}

			// A callback can answer for each post: it is shown the post.
			if ( has_filter( 'wp_revisions_to_keep' ) || has_filter( "wp_{$post_type}_revisions_to_keep" ) ) {
				$asked[] = $post_id;
				continue;
			}

			// Nobody to show a post to: the answer is the same for every post of the type.
			$type_limit[ $post_type ] ??= wp_revisions_to_keep(
				new WP_Post(
					(object) [
						'post_type' => $post_type,
						'filter'    => 'raw',
					]
				)
			);

			$limits[ $post_id ] = $type_limit[ $post_type ];
		}

		foreach ( array_chunk( $asked, self::POSTS_PER_QUERY ) as $post_ids ) {
			foreach ( $this->read_posts( $post_ids ) as $post_id => $post ) {
				$limits[ $post_id ] = wp_revisions_to_keep( $post );
			}
		}

		return $limits;
	}

	/**
	 * Get posts as WordPress hands them to a filter, read from the database and kept out of the object cache
	 *
	 * What `get_post()` returns, without what it does on the way: with a
	 * persistent cache, each post it reads is written there, for the whole
	 * site and with its content. A callback that calls `get_post()` on
	 * what it is given gets the same object back, and adds nothing either.
	 *
	 * @param list<int> $post_ids
	 * @return array<int, WP_Post> By ID.
	 */
	private function read_posts( array $post_ids ): array {
		$wpdb = $this->wpdb;

		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder per ID.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->posts} WHERE ID IN ( " . implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) ) . ' )',
				$post_ids
			)
		);
		// phpcs:enable
		QueryException::throw_if_failed( $wpdb );

		$posts = [];
		foreach ( $rows as $row ) {
			// As WP_Post::get_instance() makes them.
			$post               = new WP_Post( sanitize_post( $row, 'raw' ) );
			$posts[ $post->ID ] = $post;
		}

		return $posts;
	}

	/**
	 * Get the revisions of a post WordPress would trim, oldest first
	 *
	 * All of them, but when the limit is the one of the site: a site can
	 * take revisions out of the ones WordPress trims when it saves a post,
	 * to keep them whatever their number. They are kept here too.
	 *
	 * @return list<array{ID: int, post_name: string, post_date_gmt: string}>
	 */
	private function get_trimmed_revisions( int $post_id ): array {
		$revisions = $this->get_revisions( $post_id );

		// A number or a date was given: it says which revisions go, not the site.
		if ( null !== $this->keep || null !== $this->before ) {
			return $revisions;
		}

		if ( [] === $revisions || ! has_filter( 'wp_save_post_revision_revisions_before_deletion' ) ) {
			return $revisions;
		}

		$by_id = array_column( $revisions, null, 'ID' );
		$read  = [];
		foreach ( array_chunk( array_keys( $by_id ), self::POSTS_PER_QUERY ) as $revision_ids ) {
			$read += $this->read_posts( $revision_ids );
		}

		// By ID and oldest first, as wp_get_post_revisions() returns them.
		$posts = [];
		foreach ( array_keys( $by_id ) as $revision_id ) {
			if ( isset( $read[ $revision_id ] ) ) {
				$posts[ $revision_id ] = $read[ $revision_id ];
			}
		}

		/** This filter is documented in wp-includes/revision.php */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- a hook of WordPress.
		$trimmed = apply_filters( 'wp_save_post_revision_revisions_before_deletion', $posts, $post_id );

		// Nothing WordPress could count: it would trim nothing.
		if ( ! is_array( $trimmed ) ) {
			return [];
		}

		// In the order the site gave them, and nothing it added.
		$revisions = [];
		foreach ( $trimmed as $revision ) {
			if ( $revision instanceof WP_Post && isset( $by_id[ $revision->ID ] ) ) {
				$revisions[] = $by_id[ $revision->ID ];
			}
		}

		return $revisions;
	}

	/**
	 * Get the revisions of a post, oldest first
	 *
	 * Those of `wp_get_post_revisions()`: a row of the type with another status is not a
	 * revision for WordPress. In the order WordPress asks for when it trims them, see
	 * wp_save_post_revision().
	 *
	 * @return list<array{ID: int, post_name: string, post_date_gmt: string}>
	 */
	private function get_revisions( int $post_id ): array {
		$wpdb = $this->wpdb;

		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_name, post_date_gmt FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_status = 'inherit' AND post_parent = %d ORDER BY post_date ASC, ID ASC",
				$post_id
			),
			ARRAY_A
		);
		QueryException::throw_if_failed( $wpdb );

		return array_map(
			static fn( array $row ): array => [
				'ID'            => (int) $row['ID'],
				'post_name'     => (string) $row['post_name'],
				'post_date_gmt' => (string) $row['post_date_gmt'],
			],
			$rows
		);
	}
}
