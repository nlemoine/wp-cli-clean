# wp-cli-clean

[![Latest Version](https://img.shields.io/github/release/nlemoine/wp-cli-clean.svg?style=flat-square)](https://github.com/nlemoine/wp-cli-clean/releases)
[![Software License](https://img.shields.io/badge/license-MIT-brightgreen.svg?style=flat-square)](https://github.com/nlemoine/wp-cli-clean/blob/main/LICENSE)
[![Code Quality](https://img.shields.io/github/actions/workflow/status/nlemoine/wp-cli-clean/code-quality.yml?style=flat-square&branch=main&label=code%20quality)](https://github.com/nlemoine/wp-cli-clean/actions/workflows/code-quality.yml?query=branch%3Amain)
[![Unit Tests](https://img.shields.io/github/actions/workflow/status/nlemoine/wp-cli-clean/unit-tests.yml?style=flat-square&branch=main&label=unit%20tests)](https://github.com/nlemoine/wp-cli-clean/actions/workflows/unit-tests.yml?query=branch%3Amain)
[![Functional Tests](https://img.shields.io/github/actions/workflow/status/nlemoine/wp-cli-clean/functional-tests.yml?style=flat-square&branch=main&label=functional%20tests)](https://github.com/nlemoine/wp-cli-clean/actions/workflows/functional-tests.yml?query=branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/n5s/wp-cli-clean.svg?style=flat-square)](https://packagist.org/packages/n5s/wp-cli-clean/stats)

Clean up the WordPress database from the command line: delete old revisions, trash, spam, expired transients, orphaned and duplicate metadata.

- **In batches.** Memory stays flat on a table of millions of rows, locks stay short.
- **Safe with a persistent object cache.** Redis or Memcached is never flushed: memory is released between batches without touching what the site shares, and what is deleted is removed from the cache, key by key.
- **Two ways to delete.** With WordPress functions by default, hooks included. With direct queries when there is too much for that (`--fast`).
- **Nothing happens by accident.** Every command has a `--dry-run`, asks before deleting, and fails instead of pretending when it can't ask.
- **Multisite.** `--network` cleans every site, each in its own process.

## Install

Using composer:

```sh
composer require n5s/wp-cli-clean
```

Using `wp package install`:

```sh
wp package install nlemoine/wp-cli-clean
```

## Requirements

- PHP 8.2 or later
- WP-CLI 2.12 or 3.x
- WordPress 6.9 or later: the oldest version the tests run on. An older one may well work, it is just not tested.

## Usage

```sh
# What is there to clean?
wp clean status

# What would be deleted?
wp clean revisions --keep=5 --dry-run

# Delete it.
wp clean revisions --keep=5

# From a cron job: every task that only deletes garbage, on every site.
wp clean run --all --network --yes --quiet
```

`--quiet` leaves out the warnings, like the one of a site that doesn't limit its revisions (the default), where `revisions` has nothing to do: a cron job would mail it every night. What could not be deleted is still told, as an error.

### Options of every command that deletes

| Option | |
| --- | --- |
| `--dry-run` | Count what would be deleted, delete nothing. |
| `--yes` | Don't ask for confirmation. When no answer can be read (a cron job, a closed STDIN) and `--yes` was not passed, the command fails: a script never takes a command that did nothing for a success. |
| `--fast` | Delete with direct queries instead of WordPress functions. See [Fast mode](#fast-mode). |
| `--network` | On every site of the network. See [Multisite](#multisite). |
| `--batch-size=<number>` | How many items are deleted at a time. 500 by default, 10000 at most. |
| `--format=<format>` | `table` (default), `json`, `csv`, `yaml`, `count`, or `ids` for the IDs of what was deleted (found, in a dry run). `ids` is for one kind of items at a time: not for `transients`, `oembed` and `run`, nor with `--network`. They are the IDs of the rows, but for `terms` (term taxonomy IDs) and `orphans term-relationships` (the IDs of the posts that are gone: a relationship has none of its own). In every format but `table`, nothing else is printed on STDOUT: the confirmation is asked on STDERR. |

A command ends with a non-zero code when items could not be deleted. Their IDs are listed, with `--quiet` too, and they are passed: the command never loops on them. An item that is gone when its turn comes, deleted by the site in the meantime, is not one of them: there is nothing left to delete. It stops with an error when a query fails (a lost connection, a lock wait timeout): what is left is deleted by running it again.

What can't be read is refused, not guessed: `--before=2024` is not a date, `--post-type=` with nothing after it is not every post type, and neither is `--post-type $TYPE` in a script where `$TYPE` is not set. A flag takes no value: `--all=false` is refused, not read as `--all`. An option is given once: of `--exclude-key=_a --exclude-key=_b`, WP-CLI would only keep `_b`, so it is refused too. Its values are separated by commas.

### `wp clean status [<task>...]`

Lists the tasks, how many items each would delete with its default settings, and which share of their table they are. Deletes nothing.

`percent` is the items over the rows of the table. An order of magnitude where an item is not one row: a transient is two rows, and an item of `orphans:term-relationships` is a post with all its relationships.

What is not known is `null` in `json` and `yaml`, and an empty cell in a table and in `csv`: the `table` and the `rows` of a task a plugin added, when its items are not the rows of one table, and the `percent` of an empty table.

```
$ wp clean status posts comments orphans:postmeta
+------------------+-------+-------------+-------+---------+---------------------------------------------------------------------------------------------+
| task             | items | table       | rows  | percent | description                                                                                 |
+------------------+-------+-------------+-------+---------+---------------------------------------------------------------------------------------------+
| posts            | 214   | wp_posts    | 18230 | 1.2     | Posts in the trash for more than 30 days and auto-drafts, with everything attached to them. |
| comments         | 9120  | wp_comments | 9544  | 95.6    | Spam comments and comments in the trash, for more than 30 days.                             |
| orphans:postmeta | 37    | wp_postmeta | 96412 | 0       | Metadata of posts that no longer exist.                                                     |
+------------------+-------+-------------+-------+---------+---------------------------------------------------------------------------------------------+
```

### `wp clean revisions [<post-id>...]`

Deletes the revisions of posts beyond what each post keeps.

| Option | |
| --- | --- |
| `--keep=<number>` | How many revisions each post keeps, the most recent ones. `0` deletes them all, but autosaves. |
| `--older-than=<period>` | Only the revisions older than this: `12h`, `30d`, `2w`, `6m` (months), `1y`. A month before the 31st is the last day of the month before. |
| `--before=<date>` | Only the revisions made before this date: `2026-01-31`, or `"2026-01-31 18:30"`, in the timezone of the site. |
| `--post-type=<post-types>` | Only the revisions of posts of these types, separated by commas. |
| `--include-autosaves` | Delete autosaves like other revisions. |

Without `--keep`, `--older-than` nor `--before`, each post keeps what the site keeps: `WP_POST_REVISIONS` and the `wp_revisions_to_keep` filters, per post type. The revisions a site takes out of the ones WordPress trims, with the `wp_save_post_revision_revisions_before_deletion` filter, are kept too. A site that keeps every revision, which is the default, has to be told which ones to delete: the command fails rather than guess. So does a site that keeps none (`WP_POST_REVISIONS` at `0` or `false`): WordPress stops making revisions there and never deletes the ones it has, so the command doesn't either unless it is given a number (`--keep=0`). A post whose type is not registered, because its plugin is off or left out with `--skip-plugins`, is left alone: WordPress answers that it keeps no revision. So is a post whose type keeps no revisions: WordPress answers the same, and never deletes the ones it has. Name a number to delete them: `--post-type=book --keep=0`.

With several of them, a revision is only deleted when it is beyond the number to keep **and** old enough.

Autosaves are kept, as WordPress keeps them when it trims revisions, and they count among the kept ones.

### `wp clean posts`

Deletes the posts in the trash and auto-drafts, with everything attached to them.

| Option | |
| --- | --- |
| `--status=<statuses>` | Among `auto-draft` and `trash`. Both by default. |
| `--older-than=<period>`, `--before=<date>` | Only the posts put in the trash, and the auto-drafts made, before. `--older-than=0d` for all of them. |
| `--post-type=<post-types>` | Only the posts of these types. |

Only what WordPress would delete itself by now, unless `--older-than` or `--before` says otherwise. A post stays in the trash as long as WordPress keeps it there (`EMPTY_TRASH_DAYS`, 30 days by default): deleted by mistake yesterday, it can still be restored after tonight's cron job. An auto-draft is kept for 7 days: it may be the post someone is writing.

```sh
# Empty the trash, whenever the posts were put there.
wp clean posts --status=trash --older-than=0d
```

### `wp clean comments`

Deletes spam comments and comments in the trash.

| Option | |
| --- | --- |
| `--status=<statuses>` | Among `spam`, `trash` and `unapproved`. `spam,trash` by default: the moderation queue is only deleted when asked for. The open notes of the block editor are not part of it. |
| `--older-than=<period>`, `--before=<date>` | Only the comments made before. `--older-than=0d` for all of them. |

A comment stays in the trash or in the spam as long as WordPress keeps what is in the trash (`EMPTY_TRASH_DAYS`, 30 days by default), unless `--older-than` or `--before` says otherwise. One that came in as spam is counted from the day it was made. The moderation queue has no such delay: asked for, all of it is deleted.

### `wp clean transients`

Deletes the expired transients stored in the database. WordPress deletes an expired transient when it is read, and all of them once a day from its cron: where the cron doesn't run, one that is never read again stays forever. `--all` deletes the ones that are not expired too, and the timeouts left without a value. The value of a transient is deleted before its timeout: a command that is stopped halfway never leaves an expired value that no longer expires.

With a persistent object cache, transients are not in the database: only the ones written before the cache was set up are found, and the command says so.

### `wp clean orphans [<type>...]`

Deletes what belongs to something that no longer exists: what a deletion with a direct query, an interrupted import or a plugin left behind.

| Type | |
| --- | --- |
| `postmeta`, `commentmeta`, `termmeta`, `usermeta` | Metadata of an object that is gone. |
| `blogmeta` | Metadata of a site that is gone, on a multisite. |
| `term-relationships` | Relationships between a term and a post that is gone. Only in the taxonomies that classify posts: a relationship of `link_category` points at a link. |
| `revisions` | Revisions of a post that is gone. |
| `comments` | Comments on a post that is gone. |

`--exclude-key=<meta-keys>` leaves meta keys alone, separated by commas. `*` stands for any run of characters: `--exclude-key='_my_plugin_*'`. Whatever their case: `_My_Plugin_key` is left alone too.

### `wp clean duplicates [<type>...]`

Deletes the metadata an object has more than once with the same key and the same value, in `postmeta`, `commentmeta`, `termmeta` and `usermeta`. The oldest row is kept. Takes `--exclude-key` too.

Not garbage for sure: WordPress allows repeated values, and a plugin can count on them. Look at a dry run first.

### `wp clean terms`

Deletes the terms attached to nothing: no relationship at all (a count of zero is not enough, WordPress only counts published posts), not the default term of their taxonomy, not the parent of another term, not a term an item of a menu links to (WordPress would delete the item with it). `--taxonomy=<taxonomies>` narrows it down. Menus are left alone unless `nav_menu` is named, and so are the terms of a taxonomy that is not registered.

Not garbage for sure: a category can be waiting for its first post. Terms are always deleted by WordPress: there is no `--fast`.

A term that is the parent of another is kept. When its children are unused too, they are deleted and it becomes one the command deletes: in the same run when it comes in a later batch, in the next run otherwise. A dry run counts the terms as they are, so it can tell fewer than a run deletes.

### `wp clean oembed`

Deletes the oEmbed responses WordPress caches, in all three places: the metadata of posts (`_oembed_{hash}`, `_oembed_time_{hash}`), the `oembed_cache` posts and the `oembed_{hash}` transients.

Only the names ending with a hash are taken for a cache. `--loose` takes any `_oembed_*` meta key and `oembed_*` transient, as WordPress itself does.

Not garbage: WordPress fills the caches again by asking every provider, the first time each post is displayed. An embed whose provider no longer answers is lost.

### `wp clean run [<task>...] [--all] [--skip=<tasks>]`

Runs several tasks in a row with their default settings, in the order that leaves nothing behind: what deletes posts comes before what looks for orphans.

`--all` runs the tasks that only delete garbage: `revisions` (beyond what the site keeps), `posts`, `comments`, `transients` and `orphans`. The others (`duplicates`, `oembed`, `terms`) have to be named:

```sh
wp clean run --all --skip=orphans:usermeta --dry-run
wp clean run posts comments orphans
wp clean run duplicates terms
```

Which tasks of the package `--all` runs only changes in a major version: one more would delete more in every cron job that is already there.

A name with a colon is a task of a group, and the name of the group stands for all of them: `orphans` for `orphans:postmeta`, `orphans:commentmeta`...

A task named here does what the command of the same name does without any option: `wp clean run posts` is `wp clean posts`.

## Fast mode

By default, each item is deleted by the WordPress function made for it (`wp_delete_post()`, `wp_delete_comment()`, `delete_metadata_by_mid()`...): hooks are fired, plugins are told, the object cache is kept right by WordPress. That is one item at a time, and it is slow when there are hundreds of thousands.

With `--fast`, a batch is deleted with a few `DELETE ... WHERE id IN (...)` queries, along with the rows that depend on it (the metadata, revisions, comments and term relationships of a post). The batches are the same as without it: locks stay short, there is no giant transaction, replication keeps up.

What `--fast` does itself:

- it removes what it deleted from the object cache, key by key, and invalidates the query caches of the tables it touched;
- it moves to its parent what WordPress moves when a post or a comment is deleted: the replies to a comment, the attachments of a post, and its children of the same type when the type is hierarchical;
- it updates the counts of the terms whose relationships it deleted;
- it still deletes attachments with `wp_delete_attachment()`: their files have to go too;
- it looks again at each post and comment right before deleting it: restored from the trash or taken out of the spam since its batch was read, it stays.

What it doesn't do: fire the hooks. Whatever WordPress or a plugin does when something is deleted is not done. A menu item pointing at a deleted post stays, for instance, and so does what a plugin keeps about a post in its own tables.

A task that only WordPress functions can delete, like `terms`, doesn't run with `--fast`. Named, it is refused (`wp clean run terms --fast`). Reached through `--all` or the name of its group, it is left out with a warning and the others run.

## Object cache

A command that walks a whole table has to release memory as it goes. The usual ways are not safe with every object cache drop-in. `wp_cache_flush()` empties the Redis or Memcached of the site. `wp_cache_flush_runtime()` does nothing with a drop-in that doesn't say it supports it, and is that same `wp_cache_flush()` with one that says so without defining the function.

`wp clean` never calls either. Between two batches, it asks the cache object itself: `flush_runtime()` when it has one, `flush()` only when the cache lives in the memory of the process, and otherwise it empties the local copy of the drop-in and nothing else.

## Multisite

Without `--network`, a command cleans the site of `--url`, like any WP-CLI command.

With `--network`, it runs once per site, each in its own process (`wp clean ... --url=<site>`): a site is cleaned with its own plugins, hooks included, and its memory starts from scratch. The results are listed by site. The confirmation lists the tasks of the site the command is run from: a task only a plugin of another site registers runs there with `--all`.

Every site of the network is cleaned, whatever its status: archived, marked as spam or deactivated, a site still has its tables, and what is garbage there is garbage too. Where there are several networks, only the sites of the one the command is run from are.

A site where the tasks have nothing they can do, because it doesn't register the taxonomy that was asked for or doesn't limit its revisions, is told in a warning: the command goes on and doesn't fail for it. It fails when that is every site.

The same goes for a task that only some sites have, registered by a plugin that is not active everywhere. Its name is checked on the site the command is run from (`--url`), where it has to exist. A site that doesn't have it says so in a warning and runs the other tasks that were named; in `--skip`, it is just not there to leave out.

The tables the network shares (`usermeta`, `blogmeta`, and `sitemeta` for the transients of the network) are cleaned once, not once per site. And only with `--network`, or when they are named (`wp clean orphans usermeta`): cleaning one site doesn't reach beyond it.

## Extending

### Adding a task

A task is one kind of items to delete: a walk over their IDs, and what deletes a batch of them. A plugin registers its own on the `wp_cli_clean_register_tasks` action. It is then listed by `wp clean status` and run by `wp clean run`, with every option of the package.

```php
// class-old-logs.php
use n5s\WpCliClean\Batch\Batches;
use n5s\WpCliClean\Batch\IdBatches;
use n5s\WpCliClean\Deleter\CallbackDeleter;
use n5s\WpCliClean\Deleter\Deleter;
use n5s\WpCliClean\Scope;
use n5s\WpCliClean\Task\AbstractTask;

final class Old_Logs extends AbstractTask {

	public function get_name(): string {
		return 'my-plugin:logs';
	}

	public function get_description(): string {
		return 'Log entries older than a month.';
	}

	public function get_batches( Scope $scope ): Batches {
		global $wpdb;

		return new IdBatches(
			$wpdb,
			'ID',
			$wpdb->posts,
			(string) $wpdb->prepare( "post_type = 'my_log' AND post_date_gmt < %s", gmdate( 'Y-m-d H:i:s', time() - MONTH_IN_SECONDS ) ),
			$scope->batch_size
		);
	}

	public function get_api_deleter(): Deleter {
		return new CallbackDeleter( static fn( int $id ): bool => (bool) wp_delete_post( $id, true ) );
	}

	// The table the items are rows of: `wp clean status` tells which share of it they are.
	public function get_table(): ?string {
		global $wpdb;

		return $wpdb->posts;
	}

	// Part of `wp clean run --all`. Without this, the task only runs when it is named.
	public function is_in_all(): bool {
		return true;
	}
}
```

The four first methods are the ones a task has to write. `AbstractTask` answers the others, and each can be overridden:

| Method | Default | What it says |
|---|---|---|
| `get_table()` | `null` | The table the items are rows of, for `wp clean status`. |
| `is_in_all()` | `false` | Whether `wp clean run --all` runs the task. For what is garbage for sure. |
| `get_sql_deleter()` | `null` | What deletes a batch with direct queries, for `--fast`. Without one, the task doesn't run with `--fast`. |
| `get_after()` | `[]` | The tasks that have to run before this one, by name or by group. |
| `is_network_wide()` | `false` | Whether the table is shared by every site of a network: the task then runs once with `--network`. |

The class goes in a file of its own, loaded from the callback: the classes of the package only exist while `wp clean` runs. Declared in a file the plugin always loads, the class would end every web request with a fatal error.

```php
// my-plugin.php
add_action(
	'wp_cli_clean_register_tasks',
	static function ( \n5s\WpCliClean\TaskRegistry $registry ): void {
		require_once __DIR__ . '/class-old-logs.php';

		$registry->register( new Old_Logs() );
	}
);
```

In `n5s\WpCliClean`, `Task\Task`, `Task\AbstractTask`, `Batch\Batches`, `Batch\Batch`, `Batch\IdBatches`, `Deleter\Deleter`, `Deleter\Result`, `Deleter\CallbackDeleter`, `Scope`, `TaskRegistry`, `SkippedException` and `QueryException` are the public API of the package: they follow semantic versioning. Of `TaskRegistry`, that is `register()`: the other methods are the ones of the commands. The rest can change in any version.

One exception, and the reason to extend `AbstractTask` rather than implement `Task`: a method can be added to the interface in a minor version, with its default in the class.

A task that throws a `RuntimeException` stops the command, which fails with its message after telling what the tasks before it did. Two of them are part of the API. `SkippedException` says that the task has nothing it can do on this site: the command warns and goes on with the next task. When no task is left that did something, it fails with that message instead: a command that had no effect is not a success. `QueryException::throw_if_failed( $wpdb )`, right after a query, throws when the query failed: `wpdb` doesn't, and a `DELETE` that failed would be counted as rows deleted.

The callback of a `CallbackDeleter` returns `true` when it deleted the item, `false` when it could not, and `null` when there was nothing to do: the item is no longer what the task deletes, or it is gone. A batch is read before it is deleted, and a post can be restored from the trash in between, or deleted by the site. Neither is a failure. It returns a boolean of its own, not what a WordPress function returned: `wp_delete_post()` returns `null` when it fails, hence the `(bool)` of the example.

### Protecting meta keys

`--exclude-key` only lasts for a command. To keep meta keys out of `orphans` and `duplicates` for good, `wp clean run` included (the keys of `--exclude-key` stay protected whatever list the callback returns):

```php
add_filter(
	'wp_cli_clean_exclude_meta_keys',
	static function ( array $patterns, string $meta_type, string $task_name ): array {
		if ( 'post' === $meta_type ) {
			$patterns[] = '_my_plugin_*';
		}

		return $patterns;
	},
	10,
	3
);
```

A callback that returns anything but a list, one that forgets its `return` for instance, loses the keys the callbacks before it added. The tasks it filters then don't run, and say so: which keys to leave alone is not known.

## Development

```sh
composer install

composer phpunit   # unit tests
composer behat     # functional tests
composer phpcs     # coding standards
composer phpstan   # static analysis
composer test      # all of them
```

The functional tests install WordPress for each scenario. On SQLite, they need no database server:

```sh
WP_CLI_TEST_DBTYPE=sqlite composer behat
```

On MySQL, as the CI runs them, once the test database is created:

```sh
composer prepare-tests
composer behat
```

## License

MIT
