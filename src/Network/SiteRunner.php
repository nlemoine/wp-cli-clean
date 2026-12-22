<?php

namespace n5s\WpCliClean\Network;

use Generator;
use n5s\WpCliClean\Batch\IdBatches;
use n5s\WpCliClean\Output\Reporter;
use RuntimeException;
use WP_CLI;
use WP_CLI\Utils;
use WP_Site;
use wpdb;

/**
 * Runs a subcommand of `wp clean` on every site of the network, each in its own process
 *
 * Not `switch_to_blog()`: each site runs with its own plugins, hooks
 * included, and its memory starts from scratch.
 */
final readonly class SiteRunner {

	/**
	 * What the process of a site returns when none of its tasks had anything it could do there
	 *
	 * Not a failure of the network: a taxonomy is not registered on every
	 * site. Only returned to a process that says it runs the network, see
	 * {@see self::is_site_process()}: on its own, a command that did
	 * nothing fails like any other.
	 */
	public const NOTHING_TO_DO = 3;

	/**
	 * The environment variable that tells a process it runs for one site of a network, and which one
	 *
	 * Not part of what the package promises: only this class writes and
	 * reads it.
	 */
	private const ENVIRONMENT_VARIABLE = 'WP_CLI_CLEAN_SITE_PROCESS';

	/**
	 * How many sites are read at a time
	 */
	private const BATCH_SIZE = 100;

	/**
	 * The columns of `wp clean status` a site may not know
	 *
	 * Null anywhere else is what WP-CLI makes of a text that could not be
	 * encoded: a row that was not read as it was printed.
	 */
	private const NULLABLE_COLUMNS = [ 'table', 'rows', 'percent' ];

	public function __construct(
		private wpdb $wpdb,
		private Reporter $reporter,
	) {
	}

	/**
	 * @param string $subcommand E.g. `revisions`.
	 * @param list<string> $args Its positional arguments.
	 * @param array<string, mixed> $assoc_args Its associative arguments, without `--url` nor `--format`.
	 *                                         A flag that is off is passed as `false`, not left out.
	 * @return Generator<SiteResult> One for each site.
	 */
	public function run( string $subcommand, array $args, array $assoc_args ): Generator {
		foreach ( $this->get_sites() as $site ) {
			yield $this->run_on_site( (int) $site->blog_id, untrailingslashit( $site->domain . $site->path ), $subcommand, $args, $assoc_args );
		}
	}

	/**
	 * Makes sure a process can be started for each site, before anything is deleted
	 *
	 * Found out at the first site otherwise: after the tables the network
	 * shares were cleaned, and with nothing told of them.
	 *
	 * @throws RuntimeException When it can't.
	 */
	public static function check_can_run(): void {
		if ( ! Utils\check_proc_available( null, true ) ) {
			throw new RuntimeException( 'Each site is cleaned in a process of its own, and PHP can\'t start one here: `proc_open()` or `proc_close()` is disabled (see `disable_functions`).' );
		}

		// Carried over to the process of each site, which would ask for its options where nobody
		// sees the question, and wait.
		if ( WP_CLI::get_config( 'prompt' ) ) {
			throw new RuntimeException( '--prompt can\'t be used with --network: each site would ask in turn, where nobody sees the question.' );
		}
	}

	/**
	 * Whether this process was started by this class, to clean one site of a network
	 */
	public static function is_site_process(): bool {
		return '' !== (string) getenv( self::ENVIRONMENT_VARIABLE );
	}

	/**
	 * Whether this process runs on the site it was started for
	 *
	 * What a process is told on its command line is not all it reads: an
	 * alias, a configuration file or a parameter of WP-CLI carried over
	 * from the command of the network can send it to another site, or to
	 * another WordPress. It then deletes there, and the result is listed
	 * under the name of the site that was asked for. So the process is also
	 * told where it should be, out of reach of all that, and checks.
	 *
	 * @param int $blog_id The site this process runs on.
	 * @param string $path The directory of the WordPress this process runs on.
	 */
	public static function is_expected_site( int $blog_id, string $path ): bool {
		return self::get_site_mark( $blog_id, $path ) === (string) getenv( self::ENVIRONMENT_VARIABLE );
	}

	/**
	 * Get what tells a site of an installation from every other
	 */
	private static function get_site_mark( int $blog_id, string $path ): string {
		// The same directory however it was reached: through a link, with or without its last slash.
		$real_path = realpath( $path );

		return $blog_id . ':' . ( false === $real_path ? rtrim( $path, '/\\' ) : $real_path );
	}

	/**
	 * @param list<string> $args
	 * @param array<string, mixed> $assoc_args
	 */
	private function run_on_site( int $blog_id, string $url, string $subcommand, array $args, array $assoc_args ): SiteResult {
		$assoc_args['format'] = 'json';

		$command = self::get_command( ABSPATH, $url, $subcommand, $args, $assoc_args );

		// WP_CLI::runcommand() reads what the process prints to the end before it reads what it warns
		// about. A site that warns a lot (--debug, a notice for each deleted item) fills the pipe of
		// its warnings and waits for it to be read, forever. In a file, it never waits.
		$stderr_file = tempnam( Utils\get_temp_dir(), 'wp-clean-' );

		// Inherited by the process, and by nothing else: it is put back right after.
		$environment = getenv( self::ENVIRONMENT_VARIABLE );
		putenv( self::ENVIRONMENT_VARIABLE . '=' . self::get_site_mark( $blog_id, ABSPATH ) );

		try {
			$process = WP_CLI::runcommand(
				false === $stderr_file ? $command : $command . ' 2>' . self::quote( $stderr_file ),
				[
					'return'     => 'all',
					'launch'     => true,
					'exit_error' => false,
				]
			);

			$has_lines = $this->report_lines( $url, false === $stderr_file ? (string) $process->stderr : (string) file_get_contents( $stderr_file ) );
		} finally {
			putenv( false === $environment ? self::ENVIRONMENT_VARIABLE : self::ENVIRONMENT_VARIABLE . '=' . $environment );

			if ( false !== $stderr_file && file_exists( $stderr_file ) ) {
				unlink( $stderr_file );
			}
		}

		$return_code = (int) $process->return_code;

		// Not for a site that had nothing to do: it said why in warnings, which --quiet leaves
		// out, and it is no failure.
		if ( 0 !== $return_code && self::NOTHING_TO_DO !== $return_code && ! $has_lines ) {
			$this->reporter->failure( sprintf( '%s: `wp %s` ended with code %d.', $url, $command, $return_code ) );
		}

		$rows = self::get_rows( (string) $process->stdout );
		if ( null === $rows ) {
			// A plugin of the site printed something along with the result: the site would be
			// missing from the report although the command ran there.
			if ( 0 === $return_code ) {
				$this->reporter->failure( sprintf( '%s: the result of `wp %s` could not be read.', $url, $command ) );
				$return_code = 1;
			}

			$rows = [];
		}

		return new SiteResult(
			array_map( static fn( array $row ): array => [ 'site' => $url ] + $row, $rows ),
			$return_code
		);
	}

	/**
	 * Get the command that runs a subcommand on a site
	 *
	 * @param list<string> $args
	 * @param array<string, mixed> $assoc_args
	 */
	public static function get_command( string $path, string $url, string $subcommand, array $args, array $assoc_args ): string {
		// The WordPress and the site first: with WP_CLI_STRICT_ARGS_MODE, only what comes before the
		// command is a parameter of WP-CLI itself.
		//
		// The WordPress, said: WP-CLI 2.12 doesn't pass the alias of the command on to the process
		// (`wp @prod clean ...`), which would then run on the WordPress of the current directory.
		$command = '--path=' . self::quote( $path ) . ' --url=' . self::quote( $url ) . ' clean ' . $subcommand;

		foreach ( $args as $arg ) {
			$command .= ' ' . self::quote( $arg );
		}

		foreach ( $assoc_args as $name => $value ) {
			// Only what the synopsis of a subcommand can name goes into a shell command.
			// To its very end: `$` would let a line break through.
			if ( 1 !== preg_match( '/\A[a-z][a-z0-9-]*\z/', $name ) ) {
				continue;
			}

			if ( true === $value ) {
				$command .= " --{$name}";
			} elseif ( false === $value ) {
				// Said, not left out: the site reads the defaults of its configuration again, and one
				// of them could turn the flag on.
				$command .= " --no-{$name}";
			} elseif ( is_scalar( $value ) ) {
				$command .= " --{$name}=" . self::quote( (string) $value );
			}
		}

		return $command;
	}

	/**
	 * Quotes a value for the shell
	 *
	 * Not with `escapeshellarg()`: it drops the bytes that are no character
	 * of the locale PHP runs with. With the `C` locale, `clé_*` becomes
	 * `cl_*`: the meta keys to leave alone would be other ones on every
	 * site, and nothing would say so.
	 */
	private static function quote( string $value ): string {
		if ( Utils\is_windows() ) {
			return escapeshellarg( $value );
		}

		return "'" . str_replace( "'", "'\\''", $value ) . "'";
	}

	/**
	 * Reports what a site warned about, or why it failed
	 *
	 * @param string $stderr What its process wrote on STDERR.
	 * @return bool Whether it said anything but what `--debug` asks for.
	 */
	private function report_lines( string $url, string $stderr ): bool {
		return self::read_lines(
			$stderr,
			static fn( string $line ) => WP_CLI::debug( sprintf( '%s: %s', $url, $line ), 'clean' ),
			fn( string $line ) => $this->reporter->failure( sprintf( '%s: %s', $url, $line ) ),
			fn( string $line ) => $this->reporter->warning( sprintf( '%s: %s', $url, $line ) )
		);
	}

	/**
	 * Reads what a process wrote on STDERR, line by line
	 *
	 * @param callable(string): void $on_debug Given what `--debug` printed, without its label.
	 * @param callable(string): void $on_error Given an error, without its label.
	 * @param callable(string): void $on_warning Given a warning without its label, and any other line.
	 * @return bool Whether there was an error, a warning or another line.
	 */
	public static function read_lines( string $stderr, callable $on_debug, callable $on_error, callable $on_warning ): bool {
		// Not `\R`: without the `u` modifier it also cuts at the byte 0x85, which is half of a
		// character in UTF-8, and with it a line that is not UTF-8 would be lost.
		$lines = preg_split( '/\r\n|\n|\r/', $stderr );
		$lines = false === $lines ? [] : $lines;

		$has_said = false;
		$is_debug = false;

		foreach ( $lines as $line ) {
			// The colours of the process (--color): the labels would not be found, and this process
			// puts its own.
			$line = preg_replace( '/\e\[[0-9;]*m/', '', $line ) ?? $line;
			if ( '' === trim( $line ) ) {
				continue;
			}

			// What --debug prints is not a warning: it is only shown to who asked for it.
			if ( 1 === preg_match( '/^Debug(?: \([^)]*\))?: (.*)$/', $line, $matches ) ) {
				$on_debug( $matches[1] );
				$is_debug = true;
				continue;
			}

			// The rest of it: the lines of a backtrace.
			if ( $is_debug && 1 === preg_match( '/^\s/', $line ) ) {
				$on_debug( trim( $line ) );
				continue;
			}

			$is_debug = false;
			$has_said = true;

			// An error stays one: a warning is not shown with --quiet.
			if ( str_starts_with( $line, 'Error: ' ) ) {
				$on_error( substr( $line, strlen( 'Error: ' ) ) );
				continue;
			}

			$on_warning( str_starts_with( $line, 'Warning: ' ) ? substr( $line, strlen( 'Warning: ' ) ) : $line );
		}

		return $has_said;
	}

	/**
	 * Get the rows a site printed
	 *
	 * @return list<array<string, int|float|string|null>>|null Null when what it printed is not the result of the command.
	 */
	public static function get_rows( string $stdout ): ?array {
		$results = json_decode( $stdout, true );
		if ( ! is_array( $results ) || ! array_is_list( $results ) ) {
			return null;
		}

		$rows = [];
		foreach ( $results as $result ) {
			if ( ! is_array( $result ) ) {
				return null;
			}

			$row = [];
			foreach ( $result as $column => $value ) {
				if ( ! is_string( $column ) || is_bool( $value ) ) {
					return null;
				}

				if ( null === $value ? ! in_array( $column, self::NULLABLE_COLUMNS, true ) : ! is_scalar( $value ) ) {
					return null;
				}

				$row[ $column ] = $value;
			}

			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * @return Generator<WP_Site>
	 */
	private function get_sites(): Generator {
		$batches = new IdBatches(
			$this->wpdb,
			'blog_id',
			(string) $this->wpdb->blogs,
			(string) $this->wpdb->prepare( 'site_id = %d', get_current_network_id() ),
			self::BATCH_SIZE
		);

		foreach ( $batches as $blog_id ) {
			$site = get_site( $blog_id );
			if ( $site instanceof WP_Site ) {
				yield $site;
			}
		}
	}
}
