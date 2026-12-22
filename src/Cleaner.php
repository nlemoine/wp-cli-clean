<?php

namespace n5s\WpCliClean;

use InvalidArgumentException;
use n5s\WpCliClean\Memory\RuntimeMemory;
use n5s\WpCliClean\Network\SiteRunner;
use n5s\WpCliClean\Output\Confirmation;
use n5s\WpCliClean\Output\Reporter;
use n5s\WpCliClean\Task\Task;
use RuntimeException;
use wpdb;

/**
 * Runs the tasks a subcommand of `wp clean` was asked for, and tells what became of their items
 *
 * On this site, or with `--network` on every site of the network: the
 * tasks of the tables the network shares run once, in this process, and
 * the subcommand is run again on each site for the others.
 *
 * On a multisite without `--network`, the tasks of the shared tables are
 * left out unless they are named: cleaning one site doesn't reach beyond it.
 */
final readonly class Cleaner {

	/**
	 * What the items of the tables shared by a network are listed under, in place of a site
	 */
	private const NETWORK = 'network';

	/**
	 * What is said of a task that `--fast` leaves out
	 */
	private const LEFT_OUT = 'The "%s" task is left out: it can only delete with WordPress functions. Run it without --fast.';

	/**
	 * What `wp clean status` tells of a task, in order
	 */
	private const STATUS_FIELDS = [ 'task', 'items', 'table', 'rows', 'percent', 'description' ];

	private Options $options;

	private Reporter $reporter;

	private TaskRunner $task_runner;

	private SiteRunner $site_runner;

	private Confirmation $confirmation;

	/**
	 * @param AssocArgs $assoc_args The associative arguments of the subcommand.
	 * @param Confirmation|null $confirmation What asks before deleting; one that asks on the terminal when null.
	 * @throws InvalidArgumentException When an option every subcommand takes can't be read.
	 */
	public function __construct(
		private wpdb $wpdb,
		private AssocArgs $assoc_args,
		?Confirmation $confirmation = null,
	) {
		$this->options = Options::from_assoc_args( $assoc_args );

		// In a format read by a program, nothing but the data is printed on STDOUT: the question goes
		// where the warnings go.
		$this->confirmation = $confirmation ?? new Confirmation( null, 'table' === $this->options->format ? null : STDERR );

		$this->reporter    = new Reporter( $this->options->format );
		$this->task_runner = new TaskRunner( RuntimeMemory::from_globals( $wpdb ) );
		$this->site_runner = new SiteRunner( $wpdb, $this->reporter );

		if ( $this->options->network && ! is_multisite() ) {
			throw new InvalidArgumentException( 'This is not a multisite: run the command without --network.' );
		}
	}

	/**
	 * Deletes the items of tasks
	 *
	 * @param string $subcommand The subcommand that is running, to run it again on each site.
	 * @param list<Task> $tasks The tasks it stands for, in the order they run.
	 * @param list<string> $args Its positional arguments: the names of the tasks that were asked for, if any.
	 * @throws InvalidArgumentException When the options don't go with the tasks.
	 * @throws RuntimeException When the confirmation can't be asked, when no process can be started for the
	 *                          sites, or when no task had anything it could do.
	 */
	public function clean( string $subcommand, array $tasks, array $args = [] ): void {
		$options    = $this->options;
		$site_tasks = $this->get_site_tasks( $tasks );
		$tasks      = $this->get_local_tasks( $tasks, $args );

		if ( [] === $tasks && [] === $site_tasks ) {
			throw new InvalidArgumentException( 'There is no task to run.' );
		}

		if ( $options->fast ) {
			$slow_tasks = self::get_slow_tasks( array_merge( $tasks, $site_tasks ), $args );
			$is_fast    = static fn( Task $task ): bool => ! in_array( $task, $slow_tasks, true );

			$fast_site_tasks = array_values( array_filter( $site_tasks, $is_fast ) );
			$site_args       = self::get_site_args( $fast_site_tasks, $args );

			foreach ( $slow_tasks as $task ) {
				// Said here for the tasks that run here. Each site says it for its own, which it finds
				// again: the plugin of a task is not on every site. Unless no site is given a name
				// that stands for the task: its group went with it, and no site would know.
				$is_found_by_sites = in_array( $task, $site_tasks, true )
					&& ( [] === $args || [] !== array_filter( $site_args, static fn( string $arg ): bool => self::stands_for( $arg, $task ) ) );

				if ( ! $is_found_by_sites ) {
					$this->reporter->warning( sprintf( self::LEFT_OUT, $task->get_name() ) );
				}
			}

			$tasks      = array_values( array_filter( $tasks, $is_fast ) );
			$site_tasks = $fast_site_tasks;
		}

		if ( 'ids' === $options->format && ( $options->network || count( $tasks ) > 1 ) ) {
			throw new InvalidArgumentException( 'The IDs of several sites or kinds of items would be mixed up: ask for one at a time with --format=ids.' );
		}

		// Before the question, and before the tables the network shares are cleaned.
		if ( [] !== $site_tasks ) {
			SiteRunner::check_can_run();
		}

		if ( ! $options->dry_run && ! $options->yes && ! $this->confirm( array_merge( $tasks, $site_tasks ) ) ) {
			$this->reporter->log( 'Nothing was deleted.' );

			return;
		}

		$rows   = [];
		$failed = false;

		$skipped = [];
		try {
			foreach ( $tasks as $task ) {
				$result = $this->run_task( $task );
				$failed = $failed || $result->failed > 0;
				$rows[] = $options->network ? [ 'site' => self::NETWORK ] + $result->to_array() : $result->to_array();

				if ( null !== $result->skipped ) {
					$skipped[] = sprintf( 'The "%s" task has nothing it can do. %s', $result->task, $result->skipped );
				}
			}
		} catch ( RuntimeException $exception ) {
			$this->print_rows( $rows, true );

			throw $exception;
		}

		$has_run = count( $skipped ) < count( $tasks );

		// Nothing ran at all: not a success, whatever was asked had no effect.
		if ( ! $has_run && [] === $site_tasks && ! SiteRunner::is_site_process() ) {
			throw new RuntimeException( implode( ' ', $skipped ) );
		}
		array_map( $this->reporter->warning( ... ), $skipped );

		// On one site of a network, it is for the network to say: a failure when no site had
		// anything to do, nothing but a warning when another had.
		if ( ! $has_run && [] === $site_tasks ) {
			$this->print_rows( $rows );
			$this->reporter->halt( SiteRunner::NOTHING_TO_DO );
		}

		if ( [] !== $site_tasks ) {
			// --no-network, said: a site reads the defaults of its configuration again, and a
			// `network: true` there would make it run every site in turn, without end.
			$site_assoc_args = $this->assoc_args->without( [ 'network', 'format', 'yes', 'url' ] ) + [
				'yes'     => true,
				'network' => false,
			];

			try {
				foreach ( $this->site_runner->run( $subcommand, self::get_site_args( $site_tasks, $args ), $site_assoc_args ) as $site_result ) {
					$failed  = $failed || $site_result->has_failed();
					$has_run = $has_run || ! $site_result->had_nothing_to_do();

					array_push( $rows, ...$site_result->rows );
				}
			} catch ( RuntimeException $exception ) {
				$this->print_rows( $rows, true );

				throw $exception;
			}

			// Each site said why, in a warning.
			if ( ! $has_run ) {
				throw new RuntimeException( 'The tasks had nothing they could do, on any site.' );
			}
		}

		$this->print_rows( $rows );

		$this->reporter->summary(
			(int) array_sum( array_column( $rows, 'found' ) ),
			(int) array_sum( array_column( $rows, 'deleted' ) ),
			$failed,
			$options->dry_run,
			$options->fast
		);
	}

	/**
	 * Prints what became of the items of each task
	 *
	 * @param list<array<string, int|float|string|null>> $rows
	 * @param bool $is_interrupted Whether a task stopped the command: what the tasks before it deleted
	 *                             is told before the error, and no sentence follows to sum it up.
	 */
	private function print_rows( array $rows, bool $is_interrupted = false ): void {
		$options = $this->options;

		if ( $is_interrupted && [] === $rows ) {
			return;
		}

		// Nothing to line up for a single task: the sentence that follows says it all.
		if ( 'table' !== $options->format || count( $rows ) > 1 || $is_interrupted ) {
			$this->reporter->rows(
				$rows,
				$options->network ? [ 'site', 'task', 'found', 'deleted', 'failed' ] : [ 'task', 'found', 'deleted', 'failed' ],
				$options->dry_run ? 'found' : 'deleted'
			);
		}
	}

	/**
	 * Tells what tasks would delete, without deleting anything
	 *
	 * @param list<Task> $tasks The tasks, in the order they run.
	 * @param list<string> $args The names of the tasks that were asked for, if any.
	 * @throws InvalidArgumentException When the options don't go with the tasks.
	 * @throws RuntimeException When no process can be started for the sites, or when one of them could not be read.
	 */
	public function status( array $tasks, array $args = [] ): void {
		$options = $this->options;
		$fields  = self::STATUS_FIELDS;

		// With --network, whatever the tasks: the ones of the tables it shares are rows of the network.
		if ( $options->network ) {
			array_unshift( $fields, 'site' );
		}

		if ( 'ids' === $options->format ) {
			throw new InvalidArgumentException( 'There are no IDs to print here: run a task with --dry-run --format=ids.' );
		}

		$only = $this->assoc_args->get_list( 'fields' );
		if ( [] !== $only ) {
			// Before anything is counted, and not dropped: without any field left, there is nothing to print.
			$unknown = array_diff( $only, $fields );
			if ( [] !== $unknown ) {
				throw new InvalidArgumentException(
					sprintf( 'Field must be among %s, got "%s".', implode( ', ', $fields ), implode( ', ', $unknown ) )
				);
			}

			$fields = $only;
		}

		$site_tasks = $this->get_site_tasks( $tasks );
		if ( [] !== $site_tasks ) {
			SiteRunner::check_can_run();
		}

		$rows       = [];
		$failed     = false;
		$row_counts = new RowCounts( $this->wpdb );

		foreach ( $this->get_local_tasks( $tasks, $args ) as $task ) {
			$status = TaskStatus::from_task( $task, $options->scope, $row_counts );
			if ( null !== $status->skipped ) {
				$this->reporter->warning( sprintf( 'The "%s" task has nothing it can do. %s', $status->task, $status->skipped ) );
			}

			$rows[] = $options->network ? [ 'site' => self::NETWORK ] + $status->to_array() : $status->to_array();
		}

		if ( [] !== $site_tasks ) {
			// Every field, said: a site reads the defaults of its configuration again, and a `fields`
			// there would leave out the ones this process counts and prints.
			$site_assoc_args = [
				'batch-size' => $options->scope->batch_size,
				'fields'     => implode( ',', self::STATUS_FIELDS ),
				'network'    => false,
			];

			foreach ( $this->site_runner->run( 'status', self::get_site_args( $site_tasks, $args ), $site_assoc_args ) as $site_result ) {
				$failed = $failed || $site_result->has_failed();

				array_push( $rows, ...$site_result->rows );
			}
		}

		$this->reporter->rows( $rows, $fields, 'items' );

		if ( $failed ) {
			throw new RuntimeException( 'Some sites could not be read.' );
		}
	}

	/**
	 * Get the tasks that run in this process
	 *
	 * @param list<Task> $tasks
	 * @param list<string> $args
	 * @return list<Task>
	 */
	private function get_local_tasks( array $tasks, array $args ): array {
		if ( $this->options->network ) {
			return array_values( array_filter( $tasks, static fn( Task $task ): bool => $task->is_network_wide() ) );
		}

		if ( ! is_multisite() ) {
			return $tasks;
		}

		return array_values(
			array_filter( $tasks, static fn( Task $task ): bool => ! $task->is_network_wide() || self::is_named( $task, $args ) )
		);
	}

	/**
	 * Get the tasks that run on each site of the network, in a process of its own
	 *
	 * @param list<Task> $tasks
	 * @return list<Task> None without `--network`.
	 */
	private function get_site_tasks( array $tasks ): array {
		if ( ! $this->options->network ) {
			return [];
		}

		return array_values( array_filter( $tasks, static fn( Task $task ): bool => ! $task->is_network_wide() ) );
	}

	/**
	 * Get the tasks that can't run with `--fast`: the ones that have no direct queries to delete with
	 *
	 * They are left out, with a warning. Not run with WordPress functions instead:
	 * `--fast` says that hooks are not fired. And not refused: a plugin that
	 * registers such a task would take `wp clean run --all --fast` away
	 * from the whole site.
	 *
	 * @param list<Task> $tasks
	 * @param list<string> $args
	 * @return list<Task>
	 * @throws InvalidArgumentException When one of them was asked for by its name, or when no other task is left.
	 */
	private static function get_slow_tasks( array $tasks, array $args ): array {
		$slow_tasks = array_values( array_filter( $tasks, static fn( Task $task ): bool => null === $task->get_sql_deleter() ) );

		foreach ( $slow_tasks as $task ) {
			// Asked for by its name, leaving it out would not be what was asked. And with nothing else to run, nothing would be done at all.
			if ( self::is_named( $task, $args ) || count( $slow_tasks ) === count( $tasks ) ) {
				throw new InvalidArgumentException(
					sprintf( 'The "%s" task can only delete with WordPress functions: run it without --fast.', $task->get_name() )
				);
			}
		}

		return $slow_tasks;
	}

	/**
	 * Get the positional arguments of the subcommand run on each site
	 *
	 * The same ones, without the names of the tasks that ran here: a
	 * named task runs, even on a table shared by the network.
	 *
	 * @param list<Task> $site_tasks
	 * @param list<string> $args
	 * @return list<string>
	 */
	private static function get_site_args( array $site_tasks, array $args ): array {
		return array_values(
			array_filter(
				$args,
				static function ( string $arg ) use ( $site_tasks ): bool {
					foreach ( $site_tasks as $task ) {
						if ( self::stands_for( $arg, $task ) ) {
							return true;
						}
					}

					return false;
				}
			)
		);
	}

	/**
	 * Whether an argument stands for a task: its name, the kind it is of (`postmeta` for `orphans:postmeta`), or its group (`orphans`)
	 */
	private static function stands_for( string $arg, Task $task ): bool {
		return self::is_named( $task, [ $arg ] ) || str_starts_with( $task->get_name(), $arg . ':' );
	}

	/**
	 * Whether a task is one of the arguments: by its name, or by the kind it is of (`postmeta` for `orphans:postmeta`)
	 *
	 * The name of its group doesn't name it.
	 *
	 * @param list<string> $args
	 */
	private static function is_named( Task $task, array $args ): bool {
		$name = $task->get_name();

		foreach ( $args as $arg ) {
			if ( $name === $arg || str_ends_with( $name, ':' . $arg ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Asks before anything is deleted
	 *
	 * @param list<Task> $tasks
	 * @throws RuntimeException When no answer can be read.
	 */
	private function confirm( array $tasks ): bool {
		$names = array_values( array_unique( array_map( static fn( Task $task ): string => $task->get_name(), $tasks ) ) );

		return $this->confirmation->ask(
			sprintf(
				'This deletes for good, on %s: %s.%s Continue?',
				$this->options->network ? 'every site of the network' : home_url(),
				implode( ', ', $names ),
				$this->options->fast ? ' With direct queries: WordPress hooks are not fired.' : ''
			)
		);
	}

	/**
	 * Runs a task in this process, and reports as it goes
	 */
	private function run_task( Task $task ): TaskResult {
		$options  = $this->options;
		$reporter = $this->reporter;
		$progress = null;

		if ( ! $options->dry_run && $reporter->has_progress_bar() ) {
			try {
				$progress = $reporter->get_progress_bar( sprintf( 'Deleting %s', $task->get_name() ), $task->get_batches( $options->scope )->count() );
			} catch ( SkippedException ) {
				$progress = null;
			}
		}

		$result = $this->task_runner->run(
			$task,
			$options->scope,
			$options->fast,
			$options->dry_run,
			static function ( array $ids, int $count ) use ( $reporter, $progress ): void {
				$reporter->ids( $ids );
				$progress?->tick( $count );
			}
		);

		$progress?->finish();
		$reporter->task_result( $result );

		return $result;
	}
}
