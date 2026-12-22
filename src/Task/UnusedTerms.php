<?php

namespace n5s\WpCliClean\Task;

use n5s\WpCliClean\Batch\Batches;
use n5s\WpCliClean\Batch\IdBatches;
use n5s\WpCliClean\Deleter\CallbackDeleter;
use n5s\WpCliClean\Deleter\Deleter;
use n5s\WpCliClean\Deleter\Outcome;
use n5s\WpCliClean\QueryException;
use n5s\WpCliClean\Scope;
use n5s\WpCliClean\SkippedException;
use WP_Term;
use wpdb;

/**
 * The terms attached to nothing
 *
 * A count of zero is not enough: WordPress only counts published posts, a
 * term used by drafts or by posts in the trash has none. The term must have
 * no relationship at all. The default term of a taxonomy and the parent of
 * another term are kept. So is a term an item of a menu links to: with the
 * term, WordPress deletes the item, and the menu of the site changes.
 *
 * Not garbage for sure: a category can be waiting for its first post. And
 * only `wp_delete_term()` deletes a term right: there is no `--fast`.
 *
 * One item is one term in one taxonomy (a term taxonomy ID).
 */
final readonly class UnusedTerms implements Task {

	/**
	 * Taxonomies left alone unless they are named: a term is not unused there because nothing is attached to it
	 *
	 * A menu without items is still a menu.
	 */
	private const EXCLUDED_TAXONOMIES = [ 'nav_menu' ];

	/**
	 * @param list<string> $taxonomies Only the terms of these taxonomies, of every taxonomy when empty.
	 */
	public function __construct(
		private wpdb $wpdb,
		private array $taxonomies = [],
	) {
	}

	public function get_name(): string {
		return 'terms';
	}

	public function get_description(): string {
		return 'Terms attached to nothing, but default terms, parents of other terms and terms a menu links to.';
	}

	public function get_table(): string {
		return $this->wpdb->term_taxonomy;
	}

	public function get_batches( Scope $scope ): Batches {
		$wpdb = $this->wpdb;

		$where = "tt.count = 0 AND NOT EXISTS ( SELECT 1 FROM {$wpdb->term_relationships} AS tr WHERE tr.term_taxonomy_id = tt.term_taxonomy_id ) AND NOT EXISTS ( SELECT 1 FROM {$wpdb->term_taxonomy} AS c WHERE c.parent = tt.term_id )";

		// Only in registered taxonomies: wp_delete_term() knows no other, and a term of a plugin
		// that is off is not unused.
		$taxonomies = [] === $this->taxonomies
			? array_values( array_diff( get_taxonomies(), self::EXCLUDED_TAXONOMIES ) )
			: array_values( array_filter( $this->taxonomies, 'taxonomy_exists' ) );
		if ( [] === $taxonomies ) {
			throw new SkippedException( sprintf( 'No such taxonomy on this site: %s.', implode( ', ', $this->taxonomies ) ) );
		}

		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder per value.
		$where .= $wpdb->prepare(
			' AND tt.taxonomy IN ( ' . implode( ', ', array_fill( 0, count( $taxonomies ), '%s' ) ) . ' )',
			$taxonomies
		);
		// phpcs:enable

		$kept_terms = $this->get_default_terms();
		foreach ( $this->get_menu_terms() as $taxonomy => $term_ids ) {
			$kept_terms[ $taxonomy ] = array_merge( $kept_terms[ $taxonomy ] ?? [], $term_ids );
		}

		foreach ( $kept_terms as $taxonomy => $term_ids ) {
			// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder per value.
			$where .= $wpdb->prepare(
				' AND NOT ( tt.taxonomy = %s AND tt.term_id IN ( ' . implode( ', ', array_fill( 0, count( $term_ids ), '%d' ) ) . ' ) )',
				array_merge( [ $taxonomy ], $term_ids )
			);
			// phpcs:enable
		}

		return new IdBatches( $wpdb, 'tt.term_taxonomy_id', "{$wpdb->term_taxonomy} AS tt", $where, $scope->batch_size );
	}

	public function get_api_deleter(): Deleter {
		$wpdb = $this->wpdb;

		return new CallbackDeleter(
			static function ( int $id ) use ( $wpdb ): ?bool {
				// Attached to a post since the batch was read: wp_delete_term() would delete the
				// relationship with the term.
				$used = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->term_relationships} WHERE term_taxonomy_id = %d LIMIT 1", $id ) );
				QueryException::throw_if_failed( $wpdb );
				if ( null !== $used ) {
					return null;
				}

				$term = get_term_by( 'term_taxonomy_id', $id );

				return Outcome::of(
					$term instanceof WP_Term && true === wp_delete_term( $term->term_id, $term->taxonomy ),
					$wpdb,
					$wpdb->term_taxonomy,
					'term_taxonomy_id',
					$id
				);
			}
		);
	}

	public function get_sql_deleter(): ?Deleter {
		return null;
	}

	public function is_in_all(): bool {
		return false;
	}

	public function get_after(): array {
		return [ 'posts', 'orphans' ];
	}

	public function is_network_wide(): bool {
		return false;
	}

	/**
	 * Get the IDs of the terms the items of menus link to
	 *
	 * A category waiting for its first post can already be in the menu of
	 * the site. When a term is deleted, WordPress deletes the items that
	 * link to it (`_wp_delete_tax_menu_item()`).
	 *
	 * @return array<string, list<int>> By taxonomy.
	 * @throws QueryException When the items can't be read.
	 */
	private function get_menu_terms(): array {
		$wpdb = $this->wpdb;

		// Under two names: wpdb reads a row by the names of its columns, and would keep one of them.
		$rows = (array) $wpdb->get_results(
			"SELECT DISTINCT o.meta_value AS taxonomy, i.meta_value AS term_id FROM {$wpdb->postmeta} AS i"
			. " INNER JOIN {$wpdb->postmeta} AS t ON t.post_id = i.post_id AND t.meta_key = '_menu_item_type' AND t.meta_value = 'taxonomy'"
			. " INNER JOIN {$wpdb->postmeta} AS o ON o.post_id = i.post_id AND o.meta_key = '_menu_item_object'"
			. " INNER JOIN {$wpdb->posts} AS p ON p.ID = i.post_id AND p.post_type = 'nav_menu_item'"
			. " WHERE i.meta_key = '_menu_item_object_id'",
			ARRAY_N
		);
		QueryException::throw_if_failed( $wpdb );

		$menu_terms = [];
		foreach ( $rows as [ $taxonomy, $term_id ] ) {
			if ( is_numeric( $term_id ) && (int) $term_id > 0 ) {
				$menu_terms[ (string) $taxonomy ][] = (int) $term_id;
			}
		}

		return $menu_terms;
	}

	/**
	 * Get the IDs of the terms taxonomies fall back on
	 *
	 * The `default_category` option, and `default_term_{$taxonomy}` for the
	 * taxonomies registered with a default term. And the category of the
	 * posts sent by email, `default_email_category`: wp-mail.php assigns it
	 * without checking that it still exists.
	 *
	 * By taxonomy: an option can outlive its term. WordPress still ships
	 * `default_link_category` set to 2, and whatever term has this ID now
	 * is not the default term of anything.
	 *
	 * @return array<string, list<int>>
	 */
	private function get_default_terms(): array {
		$default_terms = [];

		foreach ( get_taxonomies() as $taxonomy ) {
			foreach ( [ 'default_' . $taxonomy, 'default_term_' . $taxonomy ] as $option ) {
				$term_id = get_option( $option );
				if ( is_numeric( $term_id ) && (int) $term_id > 0 ) {
					$default_terms[ $taxonomy ][] = (int) $term_id;
				}
			}
		}

		$email_category = get_option( 'default_email_category' );
		if ( is_numeric( $email_category ) && (int) $email_category > 0 ) {
			$default_terms['category'][] = (int) $email_category;
		}

		return $default_terms;
	}
}
