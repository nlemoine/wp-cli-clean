<?php

namespace n5s\WpCliClean\Task;

use n5s\WpCliClean\Deleter\Deleter;

/**
 * What the task of a plugin extends
 *
 * It answers what most tasks answer the same way: a task is left with its
 * name, what it deletes, its walk and what deletes a batch.
 *
 * And it is what lets {@see Task} grow. A method added to the interface
 * comes with its answer here: a task that extends this class goes on
 * working, one that implements the interface on its own has to follow.
 *
 * The answers are the careful ones: such a task has no `--fast`, and only
 * runs when it is named.
 */
abstract class AbstractTask implements Task {

	/**
	 * @return string|null Null: the items are not the rows of one table, `wp clean status` tells no share.
	 */
	public function get_table(): ?string {
		return null;
	}

	/**
	 * @return Deleter|null Null: the task doesn't run with `--fast`.
	 */
	public function get_sql_deleter(): ?Deleter {
		return null;
	}

	/**
	 * @return bool False: the task only runs when it is named.
	 */
	public function is_in_all(): bool {
		return false;
	}

	/**
	 * @return list<string> None: the task waits for no other.
	 */
	public function get_after(): array {
		return [];
	}

	/**
	 * @return bool False: the items belong to a site.
	 */
	public function is_network_wide(): bool {
		return false;
	}
}
