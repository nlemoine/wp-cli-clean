Feature: Delete what belongs to something that no longer exists

  Background:
    Given a WP installation
    And I run `wp eval 'global $wpdb; $wpdb->insert( $wpdb->postmeta, [ "post_id" => 9001, "meta_key" => "_orphan", "meta_value" => "1" ] ); $wpdb->insert( $wpdb->postmeta, [ "post_id" => 9001, "meta_key" => "_keep_me", "meta_value" => "1" ] ); $wpdb->insert( $wpdb->commentmeta, [ "comment_id" => 9001, "meta_key" => "_orphan", "meta_value" => "1" ] ); $wpdb->insert( $wpdb->termmeta, [ "term_id" => 9001, "meta_key" => "_orphan", "meta_value" => "1" ] ); $wpdb->insert( $wpdb->usermeta, [ "user_id" => 9001, "meta_key" => "_orphan", "meta_value" => "1" ] ); $wpdb->insert( $wpdb->term_relationships, [ "object_id" => 9001, "term_taxonomy_id" => 1 ] ); $wpdb->insert( $wpdb->posts, [ "post_type" => "revision", "post_status" => "inherit", "post_parent" => 9001, "post_name" => "9001-revision-v1" ] ); $wpdb->insert( $wpdb->comments, [ "comment_post_ID" => 9001, "comment_content" => "orphan", "comment_approved" => "1" ] ); add_post_meta( 1, "_in_use", "1" );'`

  Scenario: Every kind of orphan is found
    When I run `wp clean orphans --dry-run`
    Then STDOUT should be a table containing rows:
      | task                       | found | deleted | failed |
      | orphans:postmeta           | 2     | 0       | 0      |
      | orphans:commentmeta        | 1     | 0       | 0      |
      | orphans:termmeta           | 1     | 0       | 0      |
      | orphans:usermeta           | 1     | 0       | 0      |
      | orphans:term-relationships | 1     | 0       | 0      |
      | orphans:revisions          | 1     | 0       | 0      |
      | orphans:comments           | 1     | 0       | 0      |
    And STDOUT should contain:
      """
      Success: 8 items would be deleted.
      """

  Scenario: Orphans are deleted, what is in use is not
    When I run `wp clean orphans --yes`
    Then STDOUT should contain:
      """
      Success: Deleted 8 items.
      """

    When I run `wp clean orphans --dry-run --format=count`
    Then STDOUT should be:
      """
      0
      """

    When I run `wp post meta get 1 _in_use`
    Then STDOUT should be:
      """
      1
      """
    And I run `wp post term list 1 category --format=count`
    And STDOUT should be:
      """
      1
      """

  Scenario: Fast mode deletes the same orphans
    When I run `wp clean orphans --fast --batch-size=1 --yes`
    Then STDOUT should contain:
      """
      Success: Deleted 8 items with direct queries: WordPress hooks were not fired.
      """

    When I run `wp clean orphans --dry-run --format=count`
    Then STDOUT should be:
      """
      0
      """

    When I run `wp post term list 1 category --format=count`
    Then STDOUT should be:
      """
      1
      """

  Scenario: Kinds and meta keys narrow what is deleted
    # Whatever the case: the database doesn't tell `_KEEP_me` from `_keep_me`, WordPress reads one for the other.
    When I run `wp clean orphans postmeta --exclude-key='_KEEP_*' --dry-run --format=count`
    Then STDOUT should be:
      """
      1
      """

    When I run `wp clean orphans postmeta --exclude-key='_keep_*' --yes`
    Then STDOUT should be:
      """
      Success: Deleted 1 item.
      """

    When I run `wp clean orphans postmeta commentmeta --dry-run`
    Then STDOUT should be a table containing rows:
      | task                | found | deleted | failed |
      | orphans:postmeta    | 1     | 0       | 0      |
      | orphans:commentmeta | 1     | 0       | 0      |
    And STDOUT should not contain:
      """
      orphans:usermeta
      """

    When I try `wp clean orphans blogmeta --dry-run`
    Then STDERR should contain:
      """
      Error: There is no blogmeta table on a single site.
      """
    And the return code should be 1

  Scenario: A site can protect meta keys for good
    Given a wp-content/mu-plugins/keep.php file:
      """
      <?php
      add_filter(
          'wp_cli_clean_exclude_meta_keys',
          static function ( array $patterns, string $meta_type ): array {
              return 'post' === $meta_type ? array_merge( $patterns, [ '_keep_me' ] ) : $patterns;
          },
          10,
          2
      );
      """

    When I run `wp clean orphans postmeta --dry-run --format=count`
    Then STDOUT should be:
      """
      1
      """

  Scenario: The relationships of taxonomies that don't classify posts are not orphans
    Given I run `wp eval 'global $wpdb; $term = wp_insert_term( "Blogroll", "link_category" ); $wpdb->insert( $wpdb->term_relationships, [ "object_id" => 9002, "term_taxonomy_id" => $term["term_taxonomy_id"] ] );'`

    When I run `wp clean orphans term-relationships --dry-run --format=ids`
    Then STDOUT should be:
      """
      9001
      """

  Scenario Outline: The relationships of a post 0 are orphans too
    # Counted by `wp clean status`, they have to be deleted as well: zero is an ID there.
    Given I run `wp eval 'global $wpdb; $wpdb->insert( $wpdb->term_relationships, [ "object_id" => 0, "term_taxonomy_id" => 1 ] );'`

    When I run `wp clean orphans term-relationships --dry-run --format=ids`
    Then STDOUT should be:
      """
      0 9001
      """

    When I run `wp clean orphans term-relationships --yes <mode>`
    Then STDOUT should contain:
      """
      Success: Deleted 2 items
      """

    When I run `wp eval 'global $wpdb; echo $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->term_relationships WHERE object_id IN ( 0, 9001 )" );'`
    Then STDOUT should be:
      """
      0
      """

    Examples:
      | mode   |
      |        |
      | --fast |

  Scenario Outline: A relationship whose term is gone too is deleted, not only counted
    # WordPress lists the terms of an object from the terms table: it can't remove what it can't list.
    Given I run `wp eval 'global $wpdb; $term = wp_insert_term( "Ghost", "post_tag" ); $wpdb->insert( $wpdb->term_relationships, [ "object_id" => 9003, "term_taxonomy_id" => $term["term_taxonomy_id"] ] ); $wpdb->delete( $wpdb->terms, [ "term_id" => $term["term_id"] ] );'`

    When I run `wp clean orphans term-relationships --yes <mode>`
    Then STDOUT should contain:
      """
      Success: Deleted 2 items
      """

    When I run `wp clean orphans term-relationships --dry-run --format=count`
    Then STDOUT should be:
      """
      0
      """

    Examples:
      | mode   |
      |        |
      | --fast |

  Scenario: A callback that returns nothing stops the tasks it was to protect keys from
    # Two plugins protect their keys, and the second one forgets to return: what the first one
    # added is lost with it. Nothing says which keys to leave alone anymore.
    Given a wp-content/mu-plugins/keep.php file:
      """
      <?php
      add_filter(
          'wp_cli_clean_exclude_meta_keys',
          static function ( $patterns ) {
              $patterns[] = '_keep_*';

              return $patterns;
          }
      );
      add_filter(
          'wp_cli_clean_exclude_meta_keys',
          static function ( $patterns ) {
              $patterns[] = '_mine';
          },
          20
      );
      """

    When I try `wp clean orphans postmeta --yes`
    Then STDERR should be:
      """
      Error: The "orphans:postmeta" task has nothing it can do. A callback of the wp_cli_clean_exclude_meta_keys filter returned no list of meta keys: the ones to leave alone are not known.
      """
    And STDOUT should be empty
    And the return code should be 1

    When I try `wp clean duplicates postmeta --exclude-key=_keep_me --dry-run`
    Then STDERR should contain:
      """
      Error: The "duplicates:postmeta" task has nothing it can do. A callback of the wp_cli_clean_exclude_meta_keys filter returned no list of meta keys
      """
    And the return code should be 1

    # The other tasks run: they have no keys to leave alone.
    When I try `wp clean orphans --yes`
    Then STDOUT should be a table containing rows:
      | task                       | found | deleted | failed |
      | orphans:postmeta           | 0     | 0       | 0      |
      | orphans:term-relationships | 1     | 1       | 0      |
      | orphans:revisions          | 1     | 1       | 0      |
    And STDERR should contain:
      """
      Warning: The "orphans:postmeta" task has nothing it can do. A callback of the wp_cli_clean_exclude_meta_keys filter returned no list of meta keys
      """
    And the return code should be 0

    When I run `wp eval 'global $wpdb; echo $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->postmeta WHERE post_id = 9001" );'`
    Then STDOUT should be:
      """
      2
      """

  Scenario: An option passed without its value is refused, not dropped
    # `--exclude-key $KEYS` in a script where `$KEYS` is not set: WP-CLI would drop the option with
    # a warning, and the keys it was to protect would be deleted.
    When I try `wp clean orphans postmeta --exclude-key --yes`
    Then STDERR should contain:
      """
      Error: --exclude-key needs at least one value.
      """
    And the return code should be 1

    When I run `wp clean orphans postmeta --dry-run --format=count`
    Then STDOUT should be:
      """
      2
      """

  Scenario: A reaction deleted with its note is not a comment that could not be deleted
    # WordPress deletes the reactions to a note when it deletes the note: both are in the batch.
    Given I run `wp eval '$note = wp_insert_comment( [ "comment_post_ID" => 9002, "comment_type" => "note", "comment_content" => "A note", "comment_approved" => "1" ] ); wp_insert_comment( [ "comment_post_ID" => 9002, "comment_type" => "reaction", "comment_parent" => $note, "comment_content" => "+1", "comment_approved" => "1" ] );'`

    When I run `wp clean orphans comments --batch-size=10 --yes`
    Then STDOUT should contain:
      """
      Success: Deleted
      """

    When I run `wp clean orphans comments --dry-run --format=count`
    Then STDOUT should be:
      """
      0
      """

  Scenario: Fast mode deletes the relationships of many posts with many terms
    # More pairs of a post and a term than one query names: they are deleted in several.
    Given I run `wp eval 'global $wpdb; foreach ( range( 1, 101 ) as $number ) { $id = (int) wp_insert_term( "Tag " . $number, "post_tag" )["term_taxonomy_id"]; $wpdb->query( "INSERT INTO $wpdb->term_relationships ( object_id, term_taxonomy_id ) VALUES " . implode( ", ", array_map( static fn( $post_id ) => "( $post_id, $id )", range( 9101, 9201 ) ) ) ); }'`

    When I run `wp clean orphans term-relationships --fast --yes`
    Then STDOUT should contain:
      """
      Success: Deleted 102 items
      """

    When I run `wp eval 'global $wpdb; echo $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->term_relationships WHERE object_id > 9000" );'`
    Then STDOUT should be:
      """
      0
      """

  Scenario Outline: An orphan that is gone when its turn comes is not a failure
    # Deleted by the site since the batch was read: here by a hook, or along with the query that
    # looks at the batch again.
    Given I run `wp eval 'global $wpdb; $wpdb->insert( $wpdb->postmeta, [ "post_id" => 9001, "meta_key" => "_gone", "meta_value" => "1" ] );'`
    And a wp-content/mu-plugins/gone.php file:
      """
      <?php
      function delete_the_gone_row() {
          global $wpdb;
          remove_filter( 'query', 'delete_the_gone_row_before' );
          $wpdb->delete( $wpdb->postmeta, [ 'meta_key' => '_gone' ] );
      }
      function delete_the_gone_row_before( $query ) {
          if ( str_starts_with( $query, 'SELECT meta_id, post_id FROM' ) ) {
              delete_the_gone_row();
          }
          return $query;
      }
      add_action( 'delete_postmeta', 'delete_the_gone_row' );
      add_filter( 'query', 'delete_the_gone_row_before' );
      """

    When I run `wp clean orphans postmeta --yes --format=json <mode>`
    Then STDOUT should be:
      """
      [{"task":"orphans:postmeta","found":3,"deleted":2,"failed":0}]
      """
    And the return code should be 0

    Examples:
      | mode   |
      |        |
      | --fast |
