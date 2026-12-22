Feature: Delete the metadata an object has more than once

  Background:
    Given a WP installation
    And I run `wp eval 'echo add_post_meta( 1, "color", "blue" );'`
    And save STDOUT as {OLDEST}
    And I run `wp eval 'add_post_meta( 1, "color", "blue" ); add_post_meta( 1, "color", "blue" ); add_post_meta( 1, "color", "red" ); add_post_meta( 1, "_counter", "1" ); add_post_meta( 1, "_counter", "1" ); add_user_meta( 1, "badge", "gold" ); add_user_meta( 1, "badge", "gold" );'`

  Scenario: The oldest row of each duplicate is kept
    When I run `wp clean duplicates --dry-run`
    Then STDOUT should be a table containing rows:
      | task                | found | deleted | failed |
      | duplicates:postmeta | 3     | 0       | 0      |
      | duplicates:usermeta | 1     | 0       | 0      |

    When I run `wp clean duplicates postmeta --exclude-key=_counter --yes`
    Then STDOUT should be:
      """
      Success: Deleted 2 items.
      """

    When I run `wp eval 'global $wpdb; echo implode( " ", $wpdb->get_col( "SELECT meta_id FROM $wpdb->postmeta WHERE post_id = 1 AND meta_key = \"color\" AND meta_value = \"blue\"" ) );'`
    Then STDOUT should be:
      """
      {OLDEST}
      """

    When I run `wp eval 'echo implode( " ", get_post_meta( 1, "color" ) ), " ", count( get_post_meta( 1, "_counter" ) );'`
    Then STDOUT should be:
      """
      blue red 2
      """

  Scenario: Fast mode deletes the same duplicates
    When I run `wp clean duplicates --fast --yes`
    Then STDOUT should contain:
      """
      Success: Deleted 4 items with direct queries: WordPress hooks were not fired.
      """

    When I run `wp eval 'echo implode( " ", get_post_meta( 1, "color" ) ), " ", count( get_post_meta( 1, "_counter" ) ), " ", count( get_user_meta( 1, "badge" ) );'`
    Then STDOUT should be:
      """
      blue red 1 1
      """

  Scenario: Values that only look the same are not duplicates
    # The same for the collation of the columns: case, accents and trailing spaces.
    Given I run `wp eval 'add_post_meta( 1, "city", "Cote" ); add_post_meta( 1, "city", "Côté" ); add_post_meta( 1, "city", "cote" ); add_post_meta( 1, "city", "Cote " ); add_post_meta( 1, "Color", "blue" );'`

    When I run `wp clean duplicates postmeta --exclude-key=_counter --yes`
    Then STDOUT should be:
      """
      Success: Deleted 2 items.
      """

    When I run `wp eval 'global $wpdb; echo $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->postmeta WHERE post_id = 1 AND meta_key = \"city\"" ), " ", $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->postmeta WHERE post_id = 1 AND meta_value = \"blue\"" );'`
    Then STDOUT should be:
      """
      4 2
      """

  Scenario: An option passed without its value is refused, not dropped
    # `--exclude-key $KEYS` in a script where `$KEYS` is not set.
    When I try `wp clean duplicates --exclude-key --yes`
    Then STDERR should contain:
      """
      Error: --exclude-key needs at least one value.
      """
    And the return code should be 1

    When I run `wp clean duplicates --dry-run --format=count`
    Then STDOUT should be:
      """
      4
      """

  Scenario: An option given twice is refused, its first value would be forgotten
    # WP-CLI keeps the last one and says nothing: `_counter` would not be left alone.
    When I try `wp clean duplicates postmeta --exclude-key=_counter --exclude-key=color --dry-run`
    Then STDERR should be:
      """
      Error: --exclude-key was given 2 times: give it once, with its values separated by commas.
      """
    And STDOUT should be empty
    And the return code should be 1
