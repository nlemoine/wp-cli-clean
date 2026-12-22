<?php

namespace n5s\WpCliClean\Task;

use n5s\WpCliClean\Batch\Batches;
use n5s\WpCliClean\Batch\IdBatches;
use n5s\WpCliClean\Deleter\CallbackDeleter;
use n5s\WpCliClean\Deleter\Deleter;
use n5s\WpCliClean\Deleter\TermRelationshipsSqlDeleter;
use n5s\WpCliClean\Scope;
use n5s\WpCliClean\Taxonomies;
use wpdb;

/**
 * The term relationships of posts that are gone
 *
 * Only in the registered taxonomies that classify posts: elsewhere, the
 * object of a relationship is not a post (a link, a user), or nothing tells
 * what it is.
 *
 * One item is one post that is gone: the table has no ID of its own.
 */
final readonly class OrphanedTermRelationships implements Task {

	public function __construct( private wpdb $wpdb ) {
	}

	public function get_name(): string {
		return 'orphans:term-relationships';
	}

	public function get_description(): string {
		return 'Term relationships of posts that no longer exist.';
	}

	public function get_table(): string {
		return $this->wpdb->term_relationships;
	}

	public function get_batches( Scope $scope ): Batches {
		$wpdb       = $this->wpdb;
		$taxonomies = Taxonomies::get_post_taxonomies();

		// Never an empty IN (): it is a syntax error.
		$where = '1 = 0';
		if ( [] !== $taxonomies ) {
			$where = 'p.ID IS NULL AND ' . (string) $wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder per value.
				'tt.taxonomy IN ( ' . implode( ', ', array_fill( 0, count( $taxonomies ), '%s' ) ) . ' )',
				$taxonomies
			);
		}

		return new IdBatches(
			$wpdb,
			'tr.object_id',
			"{$wpdb->term_relationships} AS tr INNER JOIN {$wpdb->term_taxonomy} AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id LEFT JOIN {$wpdb->posts} AS p ON p.ID = tr.object_id",
			$where,
			$scope->batch_size,
			true
		);
	}

	public function get_api_deleter(): Deleter {
		$taxonomies  = Taxonomies::get_post_taxonomies();
		$sql_deleter = $this->get_sql_deleter();

		return new CallbackDeleter(
			static function ( int $id ) use ( $taxonomies, $sql_deleter ): ?bool {
				// WordPress takes 0 for no object at all: only a query deletes the relationships of a post 0.
				if ( 0 === $id ) {
					$result = $sql_deleter->delete( [ $id ] );

					// Gone since the batch was read.
					return [] === $result->kept ? 1 === $result->deleted : null;
				}

				wp_delete_object_term_relationships( $id, $taxonomies );

				// WordPress only removes the relationships it can list, and it lists them from the
				// terms: one whose term is gone too is left, and would be found again by every run.
				// Only a query deletes it.
				$sql_deleter->delete( [ $id ] );

				return true;
			}
		);
	}

	public function get_sql_deleter(): Deleter {
		return new TermRelationshipsSqlDeleter( $this->wpdb, Taxonomies::get_post_taxonomies() );
	}

	public function is_in_all(): bool {
		return true;
	}

	public function get_after(): array {
		return [ 'revisions', 'posts', 'comments', 'oembed' ];
	}

	public function is_network_wide(): bool {
		return false;
	}
}
