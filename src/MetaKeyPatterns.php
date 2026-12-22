<?php

namespace n5s\WpCliClean;

/**
 * The meta keys a task leaves alone
 *
 * Compared in PHP: in a SQL `LIKE`, the underscore meta keys are full of
 * matches any character.
 *
 * Whatever their case, as the database compares them with its default
 * collation: `get_post_meta( $id, '_My_Key' )` reads the row of `_my_key`,
 * and a pattern that protects one protects the other.
 */
final readonly class MetaKeyPatterns {

	/**
	 * @var list<string>
	 */
	private array $regexes;

	/**
	 * @param list<string> $patterns Meta keys, `*` standing for any run of characters.
	 * @param bool $is_known Whether they are all the keys to leave alone, see {@see self::is_known()}.
	 */
	public function __construct( array $patterns, private bool $is_known = true ) {
		$this->regexes = array_map(
			static fn( string $pattern ): string => '/^' . str_replace( '\*', '.*', preg_quote( $pattern, '/' ) ) . '$/si',
			$patterns
		);
	}

	/**
	 * Get the patterns of a task: the ones given, and the ones the site adds
	 *
	 * The ones given always count: a callback that only returns its own
	 * keys must not undo what `--exclude-key` asked for.
	 *
	 * @param list<string> $patterns
	 * @param string $meta_type Type of object the metadata is for: `post`, `comment`, `term`, `user` or `blog`.
	 * @param string $task_name
	 */
	public static function for_task( array $patterns, string $meta_type, string $task_name ): self {
		$filtered = self::filter( $patterns, $meta_type, $task_name );

		// A callback that forgot to return: the keys the ones before it added are lost with it.
		if ( ! is_array( $filtered ) ) {
			return new self( $patterns, false );
		}

		return new self( array_values( array_unique( array_merge( $patterns, array_filter( $filtered, 'is_string' ) ) ) ) );
	}

	/**
	 * Get what the site makes of the patterns of a task
	 *
	 * @param list<string> $patterns
	 * @return mixed What the callbacks returned: nothing makes it a list. One that forgets to return
	 *               returns null.
	 */
	private static function filter( array $patterns, string $meta_type, string $task_name ): mixed {
		/**
		 * Filters the meta keys a task never deletes.
		 *
		 * The keys of `--exclude-key` are left alone whatever is returned.
		 *
		 * @param list<string> $patterns  Meta keys, `*` standing for any run of characters.
		 * @param string       $meta_type Type of object the metadata is for.
		 * @param string       $task_name Name of the task, e.g. `orphans:postmeta`.
		 */
		return apply_filters( 'wp_cli_clean_exclude_meta_keys', $patterns, $meta_type, $task_name );
	}

	/**
	 * Whether these are all the keys to leave alone
	 *
	 * Not when a callback of the filter returned something else than a
	 * list: what the site wanted to protect can't be told, and a task that
	 * went on would delete it.
	 */
	public function is_known(): bool {
		return $this->is_known;
	}

	public function is_empty(): bool {
		return [] === $this->regexes;
	}

	public function matches( string $meta_key ): bool {
		foreach ( $this->regexes as $regex ) {
			// 0 alone says the key is not the pattern. False says it could not be told (a pattern
			// with many `*` and a long key can use up what PCRE allows itself): the key is left alone.
			if ( 0 !== preg_match( $regex, $meta_key ) ) {
				return true;
			}
		}

		return false;
	}
}
