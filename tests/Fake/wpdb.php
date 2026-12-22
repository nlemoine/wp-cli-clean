<?php
// phpcs:ignoreFile -- a stand-in for the class of WordPress: its name and its methods are not ours to choose.

/**
 * What the walks need from `wpdb`, on an SQLite database in memory
 *
 * WordPress is not loaded in the unit tests. The queries the walks build
 * are run for real: an ID above the cursor, an order, a limit.
 */
class wpdb {

	public string $posts = 'wp_posts';

	public string $postmeta = 'wp_postmeta';

	/**
	 * @var list<mixed>
	 */
	public array $queries = [];

	/**
	 * Why the last query failed, empty when it did not
	 */
	public string $last_error = '';

	/**
	 * Every query that was run, in order
	 *
	 * @var list<string>
	 */
	public array $log = [];

	private PDO $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->exec( 'CREATE TABLE wp_posts ( ID INTEGER PRIMARY KEY, post_parent INTEGER NOT NULL DEFAULT 0, post_type TEXT NOT NULL DEFAULT "post", post_status TEXT NOT NULL DEFAULT "publish", post_name TEXT NOT NULL DEFAULT "", post_date TEXT NOT NULL DEFAULT "", post_date_gmt TEXT NOT NULL DEFAULT "" )' );
		$this->pdo->exec( 'CREATE TABLE wp_postmeta ( meta_id INTEGER PRIMARY KEY, post_id INTEGER NOT NULL, meta_key TEXT, meta_value TEXT )' );
	}

	/**
	 * @param array<string, int|string> $row
	 */
	public function insert( string $table, array $row ): void {
		$statement = $this->pdo->prepare(
			sprintf( 'INSERT INTO %s ( %s ) VALUES ( %s )', $table, implode( ', ', array_keys( $row ) ), implode( ', ', array_fill( 0, count( $row ), '?' ) ) )
		);
		$statement->execute( array_values( $row ) );
	}

	/**
	 * @param mixed ...$args
	 */
	public function prepare( string $query, ...$args ): string {
		if ( isset( $args[0] ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}

		return (string) preg_replace_callback(
			'/%[ds]/',
			function ( array $matches ) use ( &$args ): string {
				$arg = array_shift( $args );

				return '%d' === $matches[0] ? (string) (int) $arg : $this->pdo->quote( (string) $arg );
			},
			$query
		);
	}

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	/**
	 * @return list<array<int|string, mixed>>
	 */
	public function get_results( string $query, string $output = 'OBJECT' ): array {
		$this->log[] = $query;

		$this->last_error = '';

		// MySQL escapes with a backslash in a LIKE, SQLite has to be told.
		$query = (string) preg_replace( "/LIKE ('(?:[^']|'')*')/", "LIKE $1 ESCAPE '\\'", $query );

		// As wpdb: a failed query is an empty result, and an error to go and read.
		try {
			return $this->pdo->query( $query )->fetchAll( 'ARRAY_N' === $output ? PDO::FETCH_NUM : PDO::FETCH_ASSOC );
		} catch ( PDOException $exception ) {
			$this->last_error = $exception->getMessage();

			return [];
		}
	}

	/**
	 * @return list<string>
	 */
	public function get_col( string $query ): array {
		return array_map( 'strval', array_column( $this->get_results( $query, 'ARRAY_N' ), 0 ) );
	}

	public function get_var( string $query ): ?string {
		$rows = $this->get_results( $query, 'ARRAY_N' );

		return isset( $rows[0][0] ) ? (string) $rows[0][0] : null;
	}

	public function query( string $query ): int|false {
		$this->log[]      = $query;
		$this->last_error = '';

		try {
			return (int) $this->pdo->exec( $query );
		} catch ( PDOException $exception ) {
			$this->last_error = $exception->getMessage();

			return false;
		}
	}
}

if ( ! defined( 'ARRAY_N' ) ) {
	define( 'ARRAY_N', 'ARRAY_N' );
}

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
