<?php

namespace n5s\WpCliClean;

use DateTimeImmutable;
use InvalidArgumentException;
use n5s\WpCliClean\Memory\RuntimeMemory;
use n5s\WpCliClean\Network\SiteRunner;
use n5s\WpCliClean\Task\Revisions;
use n5s\WpCliClean\Task\UnusedTerms;
use RuntimeException;
use WP_CLI;
use wpdb;

/**
 * Deletes what a WordPress database piles up: revisions, trash, spam, expired transients, orphans.
 *
 * Everything is deleted in batches, memory stays flat, and a persistent
 * object cache is never flushed. By default with WordPress functions, hooks
 * included; with `--fast`, with direct queries.
 *
 * ## EXAMPLES
 *
 *     # See what there is to clean.
 *     $ wp clean status
 *
 *     # Keep the 5 most recent revisions of each post.
 *     $ wp clean revisions --keep=5
 *
 *     # Run every task that only deletes garbage, on every site of the network.
 *     $ wp clean run --all --network --yes
 *
 * @when after_wp_load
 */
final class CleanCommand {

	// The options that narrow what is deleted are declared `[--x[=<value>]]`, not `[--x=<value>]`.
	// WP-CLI drops the latter with a warning when it comes without a value (`--taxonomy $TAXONOMY`
	// with `$TAXONOMY` unset), and the command would run on everything. Declared this way, the
	// option reaches AssocArgs without its value, and is refused there.

	/**
	 * Shows what there is to clean, without deleting anything.
	 *
	 * For each task: how many items it would delete with its default
	 * settings, and which share of their table they are.
	 *
	 * ## OPTIONS
	 *
	 * [<task>...]
	 * : Only these tasks, or groups of tasks (`orphans` for every `orphans:*` task). Every task by default.
	 *
	 * [--network]
	 * : On every site of the network.
	 *
	 * [--batch-size=<number>]
	 * : How many items are read at a time, 10000 at most.
	 * ---
	 * default: 500
	 * ---
	 *
	 * [--fields=<fields>]
	 * : Limit the output to specific fields. Available: task, items, table, rows, percent, description, and site with `--network`.
	 *
	 * [--format=<format>]
	 * : Render output in a particular format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp clean status
	 *     +-----------+-------+----------+------+---------+----------------------------------------------+
	 *     | task      | items | table    | rows | percent | description                                  |
	 *     +-----------+-------+----------+------+---------+----------------------------------------------+
	 *     | revisions | 1204  | wp_posts | 1611 | 74.7    | Revisions beyond the number each post keeps. |
	 *     +-----------+-------+----------+------+---------+----------------------------------------------+
	 *
	 *     # How many orphans there are, in total.
	 *     $ wp clean status orphans --format=count
	 *     38
	 *
	 * @param list<string> $args
	 * @param array<string, mixed> $assoc_args
	 */
	public function status( array $args, array $assoc_args ): void {
		$wpdb = self::get_wpdb();

		try {
			$registry = self::get_task_factory()->create_registry();
			$names    = self::get_site_names( $registry, $args );

			// No name is every task: not what a site that has none of the tasks was asked for.
			$tasks = [] !== $args && [] === $names ? [] : $registry->get_tasks( $names );

			( new Cleaner( $wpdb, self::get_assoc_args( $assoc_args ) ) )->status( $tasks, $names );
		} catch ( InvalidArgumentException | RuntimeException $exception ) {
			WP_CLI::error( $exception->getMessage() );
		}
	}

	/**
	 * Deletes the revisions of posts beyond what each post keeps.
	 *
	 * Without `--keep`, `--older-than` nor `--before`, each post keeps what
	 * the site keeps: `WP_POST_REVISIONS` and the `wp_revisions_to_keep`
	 * filters. A site that keeps every revision (the default) has to be told
	 * which ones to delete, and so does a site that keeps none: WordPress
	 * never deletes the ones it has.
	 *
	 * With several of them, a revision is only deleted when it is beyond
	 * the number to keep and old enough.
	 *
	 * ## OPTIONS
	 *
	 * [<post-id>...]
	 * : Only the revisions of these posts.
	 *
	 * [--keep[=<number>]]
	 * : How many revisions each post keeps, the most recent ones. `0` deletes them all, but autosaves: see `--include-autosaves`.
	 *
	 * [--older-than[=<period>]]
	 * : Only the revisions older than this: a number and a unit among `h`, `d`, `w`, `m` (months) and `y`, e.g. `30d`.
	 *
	 * [--before[=<date>]]
	 * : Only the revisions made before this date, in the timezone of the site: `2026-01-31`, or `"2026-01-31 18:30"`.
	 *
	 * [--post-type[=<post-types>]]
	 * : Only the revisions of posts of these types, separated by commas.
	 *
	 * [--include-autosaves]
	 * : Delete autosaves like other revisions. They are kept by default, as WordPress keeps them.
	 *
	 * [--dry-run]
	 * : Count what would be deleted, delete nothing.
	 *
	 * [--yes]
	 * : Don't ask for confirmation.
	 *
	 * [--fast]
	 * : Delete with direct queries, in batches: much faster, but WordPress hooks are not fired.
	 *
	 * [--network]
	 * : On every site of the network.
	 *
	 * [--batch-size=<number>]
	 * : How many items are deleted at a time, 10000 at most.
	 * ---
	 * default: 500
	 * ---
	 *
	 * [--format=<format>]
	 * : Render output in a particular format. `ids` prints the IDs of what was deleted (found, in a dry run).
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - count
	 *   - ids
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # What the limit of the site would delete.
	 *     $ wp clean revisions --dry-run
	 *
	 *     # Keep 5 revisions per page, delete the others when they are older than 3 months.
	 *     $ wp clean revisions --keep=5 --older-than=3m --post-type=page
	 *
	 *     # Delete every revision of two posts, autosaves included.
	 *     $ wp clean revisions 12 34 --keep=0 --include-autosaves --yes
	 *
	 * @param list<string> $args
	 * @param array<string, mixed> $assoc_args
	 */
	public function revisions( array $args, array $assoc_args ): void {
		$wpdb = self::get_wpdb();

		$assoc_args = self::get_assoc_args( $assoc_args );

		try {
			// The same posts don't exist on the other sites of a network.
			if ( [] !== $args && $assoc_args->get_flag( 'network' ) ) {
				throw new InvalidArgumentException( 'Post IDs can\'t be given with --network.' );
			}

			$task = new Revisions(
				$wpdb,
				RuntimeMemory::from_globals( $wpdb ),
				self::get_post_ids( $args ),
				$assoc_args->get_int( 'keep' ),
				$assoc_args->get_before( self::get_current_time() ),
				$assoc_args->get_list( 'post-type' ),
				$assoc_args->get_flag( 'include-autosaves' )
			);

			( new Cleaner( $wpdb, $assoc_args ) )->clean( 'revisions', [ $task ], $args );
		} catch ( InvalidArgumentException | RuntimeException $exception ) {
			WP_CLI::error( $exception->getMessage() );
		}
	}

	/**
	 * Deletes the posts in the trash and auto-drafts.
	 *
	 * With everything attached to them: metadata, revisions, comments, term
	 * relationships, and the files of attachments.
	 *
	 * Only what WordPress would delete itself by now, unless `--older-than`
	 * or `--before` says otherwise. A post stays in the trash as long as
	 * WordPress keeps it there (`EMPTY_TRASH_DAYS`, 30 days by default): it
	 * can still be restored. An auto-draft is kept for 7 days: it may be the
	 * post someone is writing.
	 *
	 * ## OPTIONS
	 *
	 * [--status[=<statuses>]]
	 * : Only the posts with these statuses, separated by commas, among `auto-draft` and `trash`. Both by default.
	 *
	 * [--older-than[=<period>]]
	 * : Only the posts put in the trash, and the auto-drafts made, longer ago than this: a number and a unit among `h`, `d`, `w`, `m` (months) and `y`, e.g. `30d`. `0d` for all of them.
	 *
	 * [--before[=<date>]]
	 * : Only the posts put in the trash, and the auto-drafts made, before this date, in the timezone of the site: `2026-01-31`, or `"2026-01-31 18:30"`.
	 *
	 * [--post-type[=<post-types>]]
	 * : Only the posts of these types, separated by commas.
	 *
	 * [--dry-run]
	 * : Count what would be deleted, delete nothing.
	 *
	 * [--yes]
	 * : Don't ask for confirmation.
	 *
	 * [--fast]
	 * : Delete with direct queries, in batches: much faster, but WordPress hooks are not fired. Attachments are still deleted by WordPress, with their files.
	 *
	 * [--network]
	 * : On every site of the network.
	 *
	 * [--batch-size=<number>]
	 * : How many items are deleted at a time, 10000 at most.
	 * ---
	 * default: 500
	 * ---
	 *
	 * [--format=<format>]
	 * : Render output in a particular format. `ids` prints the IDs of what was deleted (found, in a dry run).
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - count
	 *   - ids
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # What WordPress no longer keeps: the trash after 30 days, auto-drafts after 7.
	 *     $ wp clean posts
	 *
	 *     # Empty the trash, whenever the posts were put there.
	 *     $ wp clean posts --status=trash --older-than=0d
	 *
	 * @param list<string> $args
	 * @param array<string, mixed> $assoc_args
	 */
	public function posts( array $args, array $assoc_args ): void {
		$wpdb = self::get_wpdb();

		$assoc_args = self::get_assoc_args( $assoc_args );

		try {
			$task = self::get_task_factory()->create_posts(
				$assoc_args->get_list( 'status' ),
				$assoc_args->get_before( self::get_current_time() ),
				$assoc_args->get_list( 'post-type' )
			);

			( new Cleaner( $wpdb, $assoc_args ) )->clean( 'posts', [ $task ] );
		} catch ( InvalidArgumentException | RuntimeException $exception ) {
			WP_CLI::error( $exception->getMessage() );
		}
	}

	/**
	 * Deletes spam comments and comments in the trash.
	 *
	 * With their metadata. Replies to a deleted comment are moved to its
	 * parent, as WordPress does.
	 *
	 * A comment stays in the trash or in the spam as long as WordPress keeps
	 * what is in the trash (`EMPTY_TRASH_DAYS`, 30 days by default), unless
	 * `--older-than` or `--before` says otherwise: it can still be restored.
	 * One that came in as spam is counted from the day it was made.
	 *
	 * ## OPTIONS
	 *
	 * [--status[=<statuses>]]
	 * : Only the comments with these statuses, separated by commas, among `spam`, `trash` and `unapproved` (the comments waiting for moderation, all of them). `spam` and `trash` by default.
	 *
	 * [--older-than[=<period>]]
	 * : Only the comments made longer ago than this: a number and a unit among `h`, `d`, `w`, `m` (months) and `y`, e.g. `30d`. `0d` for all of them.
	 *
	 * [--before[=<date>]]
	 * : Only the comments made before this date, in the timezone of the site: `2026-01-31`, or `"2026-01-31 18:30"`.
	 *
	 * [--dry-run]
	 * : Count what would be deleted, delete nothing.
	 *
	 * [--yes]
	 * : Don't ask for confirmation.
	 *
	 * [--fast]
	 * : Delete with direct queries, in batches: much faster, but WordPress hooks are not fired.
	 *
	 * [--network]
	 * : On every site of the network.
	 *
	 * [--batch-size=<number>]
	 * : How many items are deleted at a time, 10000 at most.
	 * ---
	 * default: 500
	 * ---
	 *
	 * [--format=<format>]
	 * : Render output in a particular format. `ids` prints the IDs of what was deleted (found, in a dry run).
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - count
	 *   - ids
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # Delete the spam of a site that gets a lot of it, the one of today included.
	 *     $ wp clean comments --status=spam --older-than=0d --fast --yes
	 *
	 * @param list<string> $args
	 * @param array<string, mixed> $assoc_args
	 */
	public function comments( array $args, array $assoc_args ): void {
		$wpdb = self::get_wpdb();

		$assoc_args = self::get_assoc_args( $assoc_args );

		try {
			$task = self::get_task_factory()->create_comments(
				$assoc_args->get_list( 'status' ),
				$assoc_args->get_before( self::get_current_time() )
			);

			( new Cleaner( $wpdb, $assoc_args ) )->clean( 'comments', [ $task ] );
		} catch ( InvalidArgumentException | RuntimeException $exception ) {
			WP_CLI::error( $exception->getMessage() );
		}
	}

	/**
	 * Deletes the expired transients stored in the database.
	 *
	 * WordPress deletes an expired transient when it is read, and all of
	 * them once a day from its cron: where the cron doesn't run, one that is
	 * never read again stays forever.
	 *
	 * With a persistent object cache, transients are not in the database:
	 * only the ones written before the cache was set up are found.
	 *
	 * ## OPTIONS
	 *
	 * [--all]
	 * : Delete the transients that are not expired too.
	 *
	 * [--dry-run]
	 * : Count what would be deleted, delete nothing.
	 *
	 * [--yes]
	 * : Don't ask for confirmation.
	 *
	 * [--fast]
	 * : Delete with direct queries, in batches: much faster, but WordPress hooks are not fired.
	 *
	 * [--network]
	 * : On every site of the network, and the transients of the network itself.
	 *
	 * [--batch-size=<number>]
	 * : How many items are deleted at a time, 10000 at most.
	 * ---
	 * default: 500
	 * ---
	 *
	 * [--format=<format>]
	 * : Render output in a particular format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp clean transients --yes
	 *     Success: Deleted 42 items.
	 *
	 * @param list<string> $args
	 * @param array<string, mixed> $assoc_args
	 */
	public function transients( array $args, array $assoc_args ): void {
		$wpdb = self::get_wpdb();

		$assoc_args = self::get_assoc_args( $assoc_args );

		try {
			$tasks = self::get_task_factory()->create_transients( $assoc_args->get_flag( 'all' ) );

			self::warn_about_object_cache();

			( new Cleaner( $wpdb, $assoc_args ) )->clean( 'transients', $tasks );
		} catch ( InvalidArgumentException | RuntimeException $exception ) {
			WP_CLI::error( $exception->getMessage() );
		}
	}

	/**
	 * Deletes what belongs to something that no longer exists.
	 *
	 * What a deletion with a direct query, an interrupted import or a
	 * plugin left behind.
	 *
	 * ## OPTIONS
	 *
	 * [<type>...]
	 * : Only these kinds of orphans. Every kind by default: but `usermeta` and `blogmeta` on a multisite without `--network`, which the network shares.
	 * ---
	 * options:
	 *   - postmeta
	 *   - commentmeta
	 *   - termmeta
	 *   - usermeta
	 *   - blogmeta
	 *   - term-relationships
	 *   - revisions
	 *   - comments
	 * ---
	 *
	 * [--exclude-key[=<meta-keys>]]
	 * : Meta keys to leave alone, separated by commas, whatever their case. `*` stands for any run of characters: `_my_plugin_*`.
	 *
	 * [--dry-run]
	 * : Count what would be deleted, delete nothing.
	 *
	 * [--yes]
	 * : Don't ask for confirmation.
	 *
	 * [--fast]
	 * : Delete with direct queries, in batches: much faster, but WordPress hooks are not fired.
	 *
	 * [--network]
	 * : On every site of the network, and in the tables of the network itself (`usermeta`, `blogmeta`).
	 *
	 * [--batch-size=<number>]
	 * : How many items are deleted at a time, 10000 at most.
	 * ---
	 * default: 500
	 * ---
	 *
	 * [--format=<format>]
	 * : Render output in a particular format. `ids` prints the IDs of what was deleted (found, in a dry run), for a single type. For `term-relationships`, they are the IDs of the posts that are gone: a relationship has no ID of its own.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - count
	 *   - ids
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp clean orphans --dry-run
	 *
	 *     # Only the metadata of posts and comments that are gone.
	 *     $ wp clean orphans postmeta commentmeta
	 *
	 * @param list<string> $args
	 * @param array<string, mixed> $assoc_args
	 */
	public function orphans( array $args, array $assoc_args ): void {
		$wpdb = self::get_wpdb();

		$assoc_args = self::get_assoc_args( $assoc_args );

		try {
			$tasks = self::get_task_factory()->create_orphans( $args, $assoc_args->get_list( 'exclude-key' ) );

			( new Cleaner( $wpdb, $assoc_args ) )->clean( 'orphans', $tasks, $args );
		} catch ( InvalidArgumentException | RuntimeException $exception ) {
			WP_CLI::error( $exception->getMessage() );
		}
	}

	/**
	 * Deletes the metadata an object has more than once with the same key and the same value.
	 *
	 * The oldest row is kept. Not garbage for sure: WordPress allows
	 * repeated values, and a plugin can count on them. Look at a dry run
	 * first, and leave alone the keys you are not sure about.
	 *
	 * ## OPTIONS
	 *
	 * [<type>...]
	 * : Only the duplicates of these tables. Every table by default: but `usermeta` on a multisite without `--network`, which the network shares.
	 * ---
	 * options:
	 *   - postmeta
	 *   - commentmeta
	 *   - termmeta
	 *   - usermeta
	 * ---
	 *
	 * [--exclude-key[=<meta-keys>]]
	 * : Meta keys to leave alone, separated by commas, whatever their case. `*` stands for any run of characters: `_my_plugin_*`.
	 *
	 * [--dry-run]
	 * : Count what would be deleted, delete nothing.
	 *
	 * [--yes]
	 * : Don't ask for confirmation.
	 *
	 * [--fast]
	 * : Delete with direct queries, in batches: much faster, but WordPress hooks are not fired.
	 *
	 * [--network]
	 * : On every site of the network, and in the tables of the network itself (`usermeta`).
	 *
	 * [--batch-size=<number>]
	 * : How many items are deleted at a time, 10000 at most.
	 * ---
	 * default: 500
	 * ---
	 *
	 * [--format=<format>]
	 * : Render output in a particular format. `ids` prints the IDs of what was deleted (found, in a dry run), for a single type.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - count
	 *   - ids
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # The IDs of the duplicated post metadata, to look at them.
	 *     $ wp clean duplicates postmeta --dry-run --format=ids
	 *
	 * @param list<string> $args
	 * @param array<string, mixed> $assoc_args
	 */
	public function duplicates( array $args, array $assoc_args ): void {
		$wpdb = self::get_wpdb();

		$assoc_args = self::get_assoc_args( $assoc_args );

		try {
			$tasks = self::get_task_factory()->create_duplicates( $args, $assoc_args->get_list( 'exclude-key' ) );

			( new Cleaner( $wpdb, $assoc_args ) )->clean( 'duplicates', $tasks, $args );
		} catch ( InvalidArgumentException | RuntimeException $exception ) {
			WP_CLI::error( $exception->getMessage() );
		}
	}

	/**
	 * Deletes the terms attached to nothing.
	 *
	 * A term with no relationship at all, that is not the default term of
	 * its taxonomy nor the parent of another term, and that no item of a
	 * menu links to. Menus are left alone unless `nav_menu` is named.
	 *
	 * A parent whose children are all deleted is unused in turn: it goes in
	 * the same run when it comes in a later batch, in the next run otherwise.
	 * A dry run can tell fewer terms than a run deletes.
	 *
	 * Not garbage for sure: a category can be waiting for its first post.
	 * Never part of `wp clean run --all`, and always deleted by WordPress:
	 * there is no `--fast`.
	 *
	 * ## OPTIONS
	 *
	 * [--taxonomy[=<taxonomies>]]
	 * : Only the terms of these taxonomies, separated by commas.
	 *
	 * [--dry-run]
	 * : Count what would be deleted, delete nothing.
	 *
	 * [--yes]
	 * : Don't ask for confirmation.
	 *
	 * [--network]
	 * : On every site of the network.
	 *
	 * [--batch-size=<number>]
	 * : How many items are deleted at a time, 10000 at most.
	 * ---
	 * default: 500
	 * ---
	 *
	 * [--format=<format>]
	 * : Render output in a particular format. `ids` prints the term taxonomy IDs of what was deleted (found, in a dry run).
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - count
	 *   - ids
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp clean terms --taxonomy=post_tag --dry-run
	 *
	 * @param list<string> $args
	 * @param array<string, mixed> $assoc_args
	 */
	public function terms( array $args, array $assoc_args ): void {
		$wpdb = self::get_wpdb();

		$assoc_args = self::get_assoc_args( $assoc_args );

		try {
			$taxonomies = $assoc_args->get_list( 'taxonomy' );

			// Each site of a network has its own taxonomies, and says which ones it doesn't know.
			// When none of them is known, the task says so itself.
			$unknown = array_values( array_filter( $taxonomies, static fn( string $taxonomy ): bool => ! taxonomy_exists( $taxonomy ) ) );
			if ( [] !== $unknown && count( $unknown ) < count( $taxonomies ) && ! $assoc_args->get_flag( 'network' ) ) {
				WP_CLI::warning( sprintf( 'No such taxonomy on this site: %s.', implode( ', ', $unknown ) ) );
			}

			$task = new UnusedTerms( $wpdb, $taxonomies );

			( new Cleaner( $wpdb, $assoc_args ) )->clean( 'terms', [ $task ] );
		} catch ( InvalidArgumentException | RuntimeException $exception ) {
			WP_CLI::error( $exception->getMessage() );
		}
	}

	/**
	 * Deletes the oEmbed responses WordPress caches.
	 *
	 * All three caches: the metadata of posts (`_oembed_*`), the
	 * `oembed_cache` posts and the `oembed_*` transients.
	 *
	 * Not garbage: WordPress fills them again by asking every provider, the
	 * first time each post is displayed. An embed whose provider no longer
	 * answers is lost. Never part of `wp clean run --all`.
	 *
	 * ## OPTIONS
	 *
	 * [--loose]
	 * : Take any `_oembed_*` meta key and `oembed_*` transient for a cache, as WordPress does. Only the names ending with a hash by default: a plugin can name its own data `_oembed_something`.
	 *
	 * [--dry-run]
	 * : Count what would be deleted, delete nothing.
	 *
	 * [--yes]
	 * : Don't ask for confirmation.
	 *
	 * [--fast]
	 * : Delete with direct queries, in batches: much faster, but WordPress hooks are not fired.
	 *
	 * [--network]
	 * : On every site of the network.
	 *
	 * [--batch-size=<number>]
	 * : How many items are deleted at a time, 10000 at most.
	 * ---
	 * default: 500
	 * ---
	 *
	 * [--format=<format>]
	 * : Render output in a particular format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp clean oembed --dry-run
	 *
	 * @param list<string> $args
	 * @param array<string, mixed> $assoc_args
	 */
	public function oembed( array $args, array $assoc_args ): void {
		$wpdb = self::get_wpdb();

		$assoc_args = self::get_assoc_args( $assoc_args );

		try {
			$tasks = self::get_task_factory()->create_oembed( $assoc_args->get_flag( 'loose' ) );

			self::warn_about_object_cache();

			( new Cleaner( $wpdb, $assoc_args ) )->clean( 'oembed', $tasks );
		} catch ( InvalidArgumentException | RuntimeException $exception ) {
			WP_CLI::error( $exception->getMessage() );
		}
	}

	/**
	 * Runs several tasks in a row, with their default settings.
	 *
	 * In the order that leaves nothing behind: what deletes posts comes
	 * before what looks for orphans. `wp clean status` lists the tasks,
	 * the ones plugins add included.
	 *
	 * `--all` runs the tasks that only delete garbage: `revisions` (beyond
	 * what the site keeps), `posts`, `comments`, `transients` and `orphans`.
	 * The others (`duplicates`, `oembed`, `terms`) have to be named.
	 *
	 * ## OPTIONS
	 *
	 * [<task>...]
	 * : The tasks to run, or groups of tasks (`orphans` for every `orphans:*` task).
	 *
	 * [--all]
	 * : Run every task that only deletes garbage.
	 *
	 * [--skip[=<tasks>]]
	 * : Tasks or groups of tasks not to run, separated by commas.
	 *
	 * [--dry-run]
	 * : Count what would be deleted, delete nothing.
	 *
	 * [--yes]
	 * : Don't ask for confirmation.
	 *
	 * [--fast]
	 * : Delete with direct queries, in batches: much faster, but WordPress hooks are not fired. A task that can't, like `terms`, is refused when it is named and left out otherwise.
	 *
	 * [--network]
	 * : On every site of the network, and in the tables of the network itself.
	 *
	 * [--batch-size=<number>]
	 * : How many items are deleted at a time, 10000 at most.
	 * ---
	 * default: 500
	 * ---
	 *
	 * [--format=<format>]
	 * : Render output in a particular format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # From a cron job, without the warnings: what went wrong is still told.
	 *     $ wp clean run --all --yes --quiet
	 *
	 *     # Everything but the orphaned user metadata.
	 *     $ wp clean run --all --skip=orphans:usermeta --dry-run
	 *
	 *     $ wp clean run posts comments orphans
	 *
	 * @param list<string> $args
	 * @param array<string, mixed> $assoc_args
	 */
	public function run( array $args, array $assoc_args ): void {
		$wpdb = self::get_wpdb();

		$assoc_args = self::get_assoc_args( $assoc_args );

		try {
			if ( $assoc_args->get_flag( 'all' ) === ( [] !== $args ) ) {
				throw new InvalidArgumentException( 'Either name the tasks to run or pass --all. `wp clean status` lists them.' );
			}

			$registry = self::get_task_factory()->create_registry();
			$names    = self::get_site_names( $registry, $args );
			$skip     = $assoc_args->get_list( 'skip' );

			if ( SiteRunner::is_site_process() ) {
				// Nothing to leave out, and nothing to say.
				$skip = array_values( array_diff( $skip, $registry->get_unknown( $skip ) ) );

				// No name is every task: not what this site was asked for. Its warnings said why, and
				// it is for the network to tell whether another site had the tasks.
				if ( [] !== $args && [] === $names ) {
					WP_CLI::halt( SiteRunner::NOTHING_TO_DO );
				}
			}

			$tasks = $registry->get_tasks( $names, $skip, true );

			( new Cleaner( $wpdb, $assoc_args ) )->clean( 'run', $tasks, $names );
		} catch ( InvalidArgumentException | RuntimeException $exception ) {
			WP_CLI::error( $exception->getMessage() );
		}
	}

	/**
	 * Get the names that stand for a task on this site
	 *
	 * All of them, or the command fails: but in the process of one site of
	 * a network. The command of the network checked the names on its own
	 * site before it ran this one: a name that stands for nothing here is
	 * no typo, it is the task of a plugin this site doesn't have.
	 *
	 * @param list<string> $names
	 * @return list<string>
	 */
	private static function get_site_names( TaskRegistry $registry, array $names ): array {
		if ( ! SiteRunner::is_site_process() ) {
			return $names;
		}

		$unknown = $registry->get_unknown( $names );
		foreach ( $unknown as $name ) {
			WP_CLI::warning( sprintf( 'There is no "%s" task on this site.', $name ) );
		}

		return array_values( array_diff( $names, $unknown ) );
	}

	/**
	 * Tells that the transients of a site with a persistent object cache are not all in the database
	 *
	 * Once: the sites of a network share the cache of the WordPress, and the
	 * command of the network already said it.
	 */
	private static function warn_about_object_cache(): void {
		if ( wp_using_ext_object_cache() && ! SiteRunner::is_site_process() ) {
			WP_CLI::warning( 'This site has a persistent object cache: its transients are stored there, out of reach. Only the ones left in the database are looked at.' );
		}
	}

	/**
	 * @param array<string, mixed> $assoc_args
	 */
	private static function get_assoc_args( array $assoc_args ): AssocArgs {
		$argv = $GLOBALS['argv'] ?? [];

		return new AssocArgs( $assoc_args, is_array( $argv ) ? array_values( array_filter( $argv, 'is_string' ) ) : [] );
	}

	private static function get_task_factory(): TaskFactory {
		$wpdb = self::get_wpdb();

		return new TaskFactory( $wpdb, RuntimeMemory::from_globals( $wpdb ) );
	}

	private static function get_wpdb(): wpdb {
		global $wpdb;

		if ( ! $wpdb instanceof wpdb ) {
			WP_CLI::error( 'The database of WordPress is not available.' );
		}

		// The first thing every subcommand does, before it reads or deletes anything.
		if ( SiteRunner::is_site_process() && ! SiteRunner::is_expected_site( get_current_blog_id(), ABSPATH ) ) {
			WP_CLI::error( 'This process was started to clean one site of a network, and runs on another site or another WordPress: nothing was done.' );
		}

		return $wpdb;
	}

	/**
	 * Get the post IDs given to a command
	 *
	 * @param list<string> $args
	 * @return list<int>
	 * @throws InvalidArgumentException When one of them is not an ID: `12,34` must not be read as post 12.
	 */
	private static function get_post_ids( array $args ): array {
		foreach ( $args as $arg ) {
			if ( 1 !== preg_match( '/^[1-9]\d*$/', $arg ) ) {
				throw new InvalidArgumentException( sprintf( 'Post IDs are numbers separated by spaces, got "%s".', $arg ) );
			}
		}

		return array_map( 'intval', $args );
	}

	/**
	 * Get the current time, in the timezone of the site: the one dates are typed in
	 */
	private static function get_current_time(): DateTimeImmutable {
		return new DateTimeImmutable( 'now', wp_timezone() );
	}
}
