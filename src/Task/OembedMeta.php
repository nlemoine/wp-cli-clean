<?php

namespace n5s\WpCliClean\Task;

use n5s\WpCliClean\Batch\Batches;
use n5s\WpCliClean\Batch\IdBatches;
use n5s\WpCliClean\Deleter\CallbackDeleter;
use n5s\WpCliClean\Deleter\Deleter;
use n5s\WpCliClean\Deleter\MetaSqlDeleter;
use n5s\WpCliClean\Deleter\Outcome;
use n5s\WpCliClean\Scope;
use wpdb;

/**
 * The oEmbed responses cached in the metadata of posts
 *
 * `_oembed_{md5}` and `_oembed_time_{md5}`. Not garbage: a cache, which
 * WordPress fills again by asking every provider, the first time each post
 * is displayed.
 */
final readonly class OembedMeta implements Task {

	/**
	 * @param bool $loose Whether any meta key starting with `_oembed_` is a cache, as for WordPress
	 *                    itself; only the keys ending with a hash otherwise.
	 */
	public function __construct(
		private wpdb $wpdb,
		private bool $loose = false,
	) {
	}

	public function get_name(): string {
		return 'oembed:postmeta';
	}

	public function get_description(): string {
		return 'oEmbed responses cached in post metadata.';
	}

	public function get_table(): string {
		return $this->wpdb->postmeta;
	}

	public function get_batches( Scope $scope ): Batches {
		$wpdb = $this->wpdb;

		return new IdBatches(
			$wpdb,
			'm.meta_id',
			"{$wpdb->postmeta} AS m",
			(string) $wpdb->prepare( 'm.meta_key LIKE %s', $wpdb->esc_like( '_oembed_' ) . '%' ),
			$scope->batch_size,
			false,
			$this->loose ? null : 'm.meta_key',
			$this->loose ? null : static fn( string $meta_key ): bool => 1 === preg_match( '/^_oembed_(time_)?[0-9a-f]{32}$/', $meta_key )
		);
	}

	public function get_api_deleter(): Deleter {
		$wpdb = $this->wpdb;

		return new CallbackDeleter(
			static fn( int $id ): ?bool => Outcome::of( delete_metadata_by_mid( 'post', $id ), $wpdb, $wpdb->postmeta, 'meta_id', $id )
		);
	}

	public function get_sql_deleter(): Deleter {
		return new MetaSqlDeleter( $this->wpdb, 'post' );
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
