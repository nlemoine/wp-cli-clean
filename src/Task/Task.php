<?php

namespace n5s\WpCliClean\Task;

use n5s\WpCliClean\Batch\Batches;
use n5s\WpCliClean\Deleter\Deleter;
use n5s\WpCliClean\Scope;
use n5s\WpCliClean\SkippedException;

/**
 * One kind of items `wp clean` deletes
 *
 * A plugin adds its own on the `wp_cli_clean_register_tasks` action:
 *
 *     add_action(
 *         'wp_cli_clean_register_tasks',
 *         static function ( \n5s\WpCliClean\TaskRegistry $registry ): void {
 *             $registry->register( new My_Task() );
 *         }
 *     );
 *
 * It is then listed by `wp clean status` and run by `wp clean run`, with the
 * same options as the tasks of the package: `--dry-run`, `--fast`,
 * `--network`, `--batch-size`.
 *
 * Extend {@see AbstractTask} rather than implement this interface: a method
 * can be added here in a minor version, with its default there.
 */
interface Task {

	/**
	 * Get the name the task is run by: `revisions`, `orphans:postmeta`
	 *
	 * Lower case letters, digits and dashes. With a colon, what comes
	 * before it names a group of tasks: `wp clean run orphans` runs every
	 * `orphans:*` task.
	 */
	public function get_name(): string;

	/**
	 * Get what the task deletes, in one sentence
	 */
	public function get_description(): string;

	/**
	 * Get the table the items are rows of, with its prefix
	 *
	 * `wp clean status` tells which share of the table they are.
	 *
	 * @return string|null Null when they are not the rows of one table.
	 */
	public function get_table(): ?string;

	/**
	 * Get the walk over the IDs of the items to delete
	 *
	 * Called for each run, and once more before it when a progress bar needs
	 * a total. For a dry run or a count, nothing is deleted afterwards.
	 *
	 * @throws SkippedException When there is nothing the task can do on this site.
	 */
	public function get_batches( Scope $scope ): Batches;

	/**
	 * Get what deletes the items with WordPress functions, hooks included
	 */
	public function get_api_deleter(): Deleter;

	/**
	 * Get what deletes the items with direct queries, for `--fast`
	 *
	 * It deletes the rows that depend on the items too, and removes the
	 * items from the object cache: nothing else will.
	 *
	 * @return Deleter|null Null when only WordPress functions can do it right: the task doesn't run with
	 *                      `--fast`. It is refused when it is named, left out otherwise.
	 */
	public function get_sql_deleter(): ?Deleter;

	/**
	 * Whether `wp clean run --all` runs the task
	 *
	 * False for what is not garbage for sure: the task then only runs when
	 * it is named.
	 */
	public function is_in_all(): bool;

	/**
	 * Get the tasks to run before this one, by name or by group
	 *
	 * Orphans are looked for once the tasks that delete posts are done.
	 *
	 * @return list<string>
	 */
	public function get_after(): array;

	/**
	 * Whether the items are in a table shared by every site of a multisite
	 *
	 * Such a task runs once with `--network`, not once per site.
	 */
	public function is_network_wide(): bool;
}
