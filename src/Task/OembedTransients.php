<?php

namespace n5s\WpCliClean\Task;

use n5s\WpCliClean\Batch\Batches;
use n5s\WpCliClean\Batch\IdBatches;
use n5s\WpCliClean\Deleter\Deleter;
use n5s\WpCliClean\Deleter\TransientsApiDeleter;
use n5s\WpCliClean\Deleter\TransientsSqlDeleter;
use n5s\WpCliClean\Scope;
use wpdb;

/**
 * The oEmbed responses cached as transients
 *
 * `oembed_{md5}`: what the block editor asked through the REST API. With a
 * persistent object cache, transients are not in the database: the ones of
 * the cache are out of reach, they expire by themselves.
 */
final readonly class OembedTransients implements Task {

	/**
	 * @param bool $loose Whether any transient whose name starts with `oembed_` is a cache; only the
	 *                    names ending with a hash otherwise.
	 */
	public function __construct(
		private wpdb $wpdb,
		private bool $loose = false,
	) {
	}

	public function get_name(): string {
		return 'oembed:transients';
	}

	public function get_description(): string {
		return 'oEmbed responses cached as transients.';
	}

	public function get_table(): string {
		return $this->wpdb->options;
	}

	public function get_batches( Scope $scope ): Batches {
		$wpdb = $this->wpdb;

		// One row per transient: its value. Its timeout is deleted with it.
		return new IdBatches(
			$wpdb,
			'option_id',
			$wpdb->options,
			(string) $wpdb->prepare( 'option_name LIKE %s', $wpdb->esc_like( '_transient_oembed_' ) . '%' ),
			$scope->batch_size,
			false,
			$this->loose ? null : 'option_name',
			$this->loose ? null : static fn( string $option_name ): bool => 1 === preg_match( '/^_transient_oembed_[0-9a-f]{32}$/', $option_name )
		);
	}

	public function get_api_deleter(): Deleter {
		return new TransientsApiDeleter( $this->wpdb );
	}

	public function get_sql_deleter(): Deleter {
		return new TransientsSqlDeleter( $this->wpdb );
	}

	public function is_in_all(): bool {
		return false;
	}

	public function get_after(): array {
		return [];
	}

	public function is_network_wide(): bool {
		return false;
	}
}
