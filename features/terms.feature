Feature: Delete the terms attached to nothing

  Background:
    Given a WP installation
    And I run `wp term create post_tag Unused --porcelain`
    And save STDOUT as {UNUSED}
    And I run `wp term create post_tag Used --porcelain`
    And save STDOUT as {USED}
    And I run `wp post term add 1 post_tag {USED} --by=id`
    And I run `wp term create category Parent --porcelain`
    And save STDOUT as {PARENT}
    And I run `wp term create category Child --parent={PARENT} --porcelain`
    And save STDOUT as {CHILD}
    # Used by a draft only: WordPress counts no post for it.
    And I run `wp term create post_tag Drafted --porcelain`
    And save STDOUT as {DRAFTED}
    And I run `wp post create --post_title=Draft --post_status=draft --tags_input=Drafted --porcelain`
    And I run `wp menu create Footer`

  Scenario: Unused terms are deleted, but default terms, parents, menus and terms of unpublished posts
    When I run `wp clean terms --yes`
    Then STDOUT should be:
      """
      Success: Deleted 2 items.
      """

    When I run `wp term list post_tag --hide_empty=0 --field=name --orderby=name`
    Then STDOUT should be:
      """
      Drafted
      Used
      """

    When I run `wp term list category --hide_empty=0 --field=name --orderby=name`
    Then STDOUT should be:
      """
      Parent
      Uncategorized
      """

    When I run `wp menu list --format=count`
    Then STDOUT should be:
      """
      1
      """

  Scenario: Taxonomies narrow what is deleted
    When I run `wp clean terms --taxonomy=post_tag --dry-run --format=count`
    Then STDOUT should be:
      """
      1
      """

  Scenario: Only WordPress deletes a term right
    When I try `wp clean terms --fast --yes`
    Then STDERR should contain:
      """
      Error: Parameter errors:
      """
    And the return code should be 1

    When I try `wp clean run terms --fast --yes`
    Then STDERR should contain:
      """
      Error: The "terms" task can only delete with WordPress functions: run it without --fast.
      """
    And the return code should be 1

  Scenario: The terms of a taxonomy that is not registered are left alone
    # Its plugin is off: nothing says the term is unused, and WordPress could not delete it.
    Given I run `wp eval 'global $wpdb; $wpdb->insert( $wpdb->terms, [ "name" => "Ghost", "slug" => "ghost" ] ); $wpdb->insert( $wpdb->term_taxonomy, [ "term_id" => $wpdb->insert_id, "taxonomy" => "ghost", "count" => 0 ] );'`

    When I run `wp clean terms --dry-run --format=count`
    Then STDOUT should be:
      """
      2
      """

    When I try `wp clean terms --taxonomy=ghost --yes`
    Then STDERR should contain:
      """
      No such taxonomy on this site: ghost.
      """
    And the return code should be 1

  Scenario: An option passed without its value is refused, not dropped
    # `--taxonomy $TAXONOMY` in a script where `$TAXONOMY` is not set: WP-CLI would drop the option
    # with a warning, and the unused terms of every taxonomy would be deleted.
    When I try `wp clean terms --taxonomy --yes`
    Then STDERR should contain:
      """
      Error: --taxonomy needs at least one value.
      """
    And the return code should be 1

    When I run `wp clean terms --dry-run --format=count`
    Then STDOUT should be:
      """
      2
      """

  Scenario: A taxonomy that is not registered is told, not passed in silence
    When I try `wp clean terms --taxonomy=post_tag,ghost --dry-run --format=count`
    Then STDOUT should be:
      """
      1
      """
    And STDERR should contain:
      """
      Warning: No such taxonomy on this site: ghost.
      """
    And the return code should be 0

  Scenario: The category of the posts sent by email is kept
    Given I run `wp term create category Mail --porcelain`
    And save STDOUT as {MAIL}
    And I run `wp option update default_email_category {MAIL}`

    When I run `wp clean terms --taxonomy=category --yes`
    Then STDOUT should be:
      """
      Success: Deleted 1 item.
      """

    When I run `wp term list category --hide_empty=0 --field=name --orderby=name`
    Then STDOUT should be:
      """
      Mail
      Parent
      Uncategorized
      """

  Scenario: A term attached to a post while its batch runs is not deleted
    Given I run `wp term create post_tag Later --porcelain`
    And save STDOUT as {LATER}
    # Someone tags a post with it between the moment the batch is read and its turn.
    And a wp-content/mu-plugins/tag.php file:
      """
      <?php
      add_action(
          'pre_delete_term',
          static function ( $term_id ) {
              global $wpdb;

              if ( {UNUSED} === (int) $term_id ) {
                  $wpdb->insert(
                      $wpdb->term_relationships,
                      [
                          'object_id'        => 1,
                          'term_taxonomy_id' => get_term( {LATER}, 'post_tag' )->term_taxonomy_id,
                      ]
                  );
              }
          }
      );
      """

    When I run `wp clean terms --taxonomy=post_tag --yes`
    Then STDOUT should be:
      """
      Success: Deleted 1 item.
      """

    When I run `wp post term list 1 post_tag --field=name`
    Then STDOUT should contain:
      """
      Later
      """

  Scenario: A term an item of a menu links to is kept, and the item with it
    # A category waiting for its first post, already in the menu of the site.
    Given I run `wp term create category Soon --porcelain`
    And save STDOUT as {SOON}
    And I run `wp menu item add-term footer category {SOON}`

    When I run `wp clean terms --yes`
    Then STDOUT should be:
      """
      Success: Deleted 2 items.
      """

    When I run `wp term list category --hide_empty=0 --include={SOON} --field=name`
    Then STDOUT should be:
      """
      Soon
      """

    When I run `wp menu item list footer --format=count`
    Then STDOUT should be:
      """
      1
      """
