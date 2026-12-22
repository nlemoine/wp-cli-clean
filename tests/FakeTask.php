<?php

namespace n5s\WpCliClean\Tests;

use LogicException;
use n5s\WpCliClean\Batch\Batches;
use n5s\WpCliClean\Deleter\Deleter;
use n5s\WpCliClean\Scope;
use n5s\WpCliClean\Task\Task;

/**
 * A task that has a name and a place among the others, and deletes nothing
 */
final readonly class FakeTask implements Task {

	/**
	 * @param list<string> $after
	 */
	public function __construct(
		private string $name,
		private bool $in_all = true,
		private array $after = [],
		private bool $network_wide = false,
	) {
	}

	public function get_name(): string {
		return $this->name;
	}

	public function get_description(): string {
		return 'Nothing.';
	}

	public function get_table(): ?string {
		return null;
	}

	public function get_batches( Scope $scope ): Batches {
		throw new LogicException( 'This task is not meant to run.' );
	}

	public function get_api_deleter(): Deleter {
		throw new LogicException( 'This task is not meant to run.' );
	}

	public function get_sql_deleter(): ?Deleter {
		return null;
	}

	public function is_in_all(): bool {
		return $this->in_all;
	}

	public function get_after(): array {
		return $this->after;
	}

	public function is_network_wide(): bool {
		return $this->network_wide;
	}
}
