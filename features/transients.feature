Feature: Delete the expired transients stored in the database

  Background:
    Given a WP installation
    # WordPress stores its own transients while it installs: start from none.
    And I run `wp clean transients --all --yes`
    And I run `wp eval 'set_transient( "clean_expired", "gone", 3600 ); set_site_transient( "clean_site_expired", "gone", 3600 ); update_option( "_transient_timeout_clean_expired", 1 ); update_option( "_site_transient_timeout_clean_site_expired", 1 ); set_transient( "clean_fresh", "kept", 3600 ); set_transient( "clean_forever", "kept" );'`

  Scenario: Expired transients are deleted, value and timeout
    When I run `wp clean transients --dry-run --format=count`
    Then STDOUT should be:
      """
      2
      """

    When I run `wp clean transients --yes`
    Then STDOUT should be:
      """
      Success: Deleted 2 items.
      """

    When I run `wp eval 'global $wpdb; echo implode( " ", $wpdb->get_col( "SELECT option_name FROM $wpdb->options WHERE option_name LIKE \"%clean\_%\" ORDER BY option_name" ) );'`
    Then STDOUT should be:
      """
      _transient_clean_forever _transient_clean_fresh _transient_timeout_clean_fresh
      """

  Scenario: Every transient is deleted when asked for
    When I run `wp clean transients --all --fast --yes`
    Then STDOUT should contain:
      """
      with direct queries
      """

    When I run `wp eval 'global $wpdb; echo (int) $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->options WHERE option_name LIKE \"%clean\_%\"" );'`
    Then STDOUT should be:
      """
      0
      """

  Scenario: Fast mode deletes the same transients
    When I run `wp clean transients --fast --yes`
    Then STDOUT should be:
      """
      Success: Deleted 2 items with direct queries: WordPress hooks were not fired.
      """

    # The rows themselves: reading an expired transient deletes it.
    When I run `wp eval 'global $wpdb; echo implode( " ", $wpdb->get_col( "SELECT option_name FROM $wpdb->options WHERE option_name LIKE \"%clean\_%\" ORDER BY option_name" ) );'`
    Then STDOUT should be:
      """
      _transient_clean_forever _transient_clean_fresh _transient_timeout_clean_fresh
      """

  Scenario Outline: A transient whose name starts like a timeout is not one
    # `_transient_timeout_lock` is the value of this one, not the timeout of a transient named `lock`.
    Given I run `wp eval 'set_transient( "timeout_lock", "held", 3600 ); set_transient( "timeout_note", "kept" ); set_transient( "lock", "unrelated" );'`

    When I run `wp clean transients --yes <mode>`
    Then STDOUT should contain:
      """
      Success: Deleted 2 items
      """

    When I run `wp eval 'global $wpdb; echo implode( " ", $wpdb->get_col( "SELECT option_name FROM $wpdb->options WHERE option_name LIKE \"%transient%lock\" OR option_name LIKE \"%transient%note\" ORDER BY option_name" ) );'`
    Then STDOUT should be:
      """
      _transient_lock _transient_timeout_lock _transient_timeout_note _transient_timeout_timeout_lock
      """

    Examples:
      | mode   |
      |        |
      | --fast |

  Scenario Outline: A timeout left without its value is deleted, with --all too
    # WordPress writes the timeout first: a request that stopped in between left it alone.
    Given I run `wp eval 'update_option( "_transient_timeout_clean_orphan", time() + 3600 );'`

    When I run `wp clean transients --all --yes <mode>`
    Then STDOUT should contain:
      """
      Success: Deleted
      """

    When I run `wp eval 'global $wpdb; echo (int) $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->options WHERE option_name LIKE \"%clean\_%\"" );'`
    Then STDOUT should be:
      """
      0
      """

    Examples:
      | mode   |
      |        |
      | --fast |

  Scenario: A transient that is gone or set again when its turn comes is not a failure
    # WordPress deletes an expired transient when it is read: here by a hook, fired when another
    # transient of the batch is deleted. And another one is set again in between.
    Given I run `wp eval 'set_transient( "clean_again", "old", 3600 ); update_option( "_transient_timeout_clean_again", 1 );'`
    And a wp-content/mu-plugins/read.php file:
      """
      <?php
      add_action(
          'delete_option__transient_timeout_clean_expired',
          static function () {
              get_site_transient( 'clean_site_expired' );
              set_transient( 'clean_again', 'new', 3600 );
          }
      );
      """

    When I run `wp clean transients --yes --format=json`
    Then STDOUT should be:
      """
      [{"task":"transients","found":3,"deleted":1,"failed":0}]
      """
    And the return code should be 0

    When I run `wp eval 'echo get_transient( "clean_again" );'`
    Then STDOUT should be:
      """
      new
      """

  Scenario: The hooks fired for each transient are not kept until the end
    # WordPress counts how many times each hook was fired, by name, and there is one name for each
    # option deleted: a million transients would take hundreds of megabytes.
    Given a wp-content/mu-plugins/hooks.php file:
      """
      <?php
      register_shutdown_function(
          static function () {
              $names = array_filter( array_keys( $GLOBALS['wp_actions'] ), static fn( $name ) => str_starts_with( $name, 'delete_option__' ) );

              file_put_contents( WP_CONTENT_DIR . '/hooks.txt', 'kept:' . count( $names ) . ';' );
          }
      );
      """

    When I run `wp clean transients --yes`
    Then STDOUT should be:
      """
      Success: Deleted 2 items.
      """
    And the wp-content/hooks.txt file should contain:
      """
      kept:0;
      """

  Scenario: A flag takes no value
    When I try `wp clean transients --all=false --yes`
    Then STDERR should contain:
      """
      Error: --all takes no value: pass --all or leave it out.
      """
    And the return code should be 1

    When I run `wp clean transients --dry-run --format=count`
    Then STDOUT should be:
      """
      2
      """

  Scenario: A transient deleted halfway is not left without its timeout
    # A value without a timeout is a transient that never expires: the value goes first.
    Given a wp-content/mu-plugins/interrupt.php file:
      """
      <?php
      // The command stops right after the first row of a transient is deleted: a kill, a lost connection.
      add_action(
          'deleted_option',
          static function ( $option ): void {
              if ( str_contains( $option, 'clean_expired' ) ) {
                  exit( 1 );
              }
          }
      );
      """

    When I try `wp clean transients --yes`
    Then the return code should be 1

    Given a wp-content/mu-plugins/interrupt.php file:
      """
      <?php
      """

    When I run `wp eval 'var_export( [ get_option( "_transient_clean_expired" ), get_option( "_transient_timeout_clean_expired" ) ] );'`
    Then STDOUT should contain:
      """
      0 => false,
      """
    And STDOUT should contain:
      """
      1 => '1',
      """

    # What is left is found again.
    When I run `wp clean transients --yes`
    Then STDOUT should be:
      """
      Success: Deleted 2 items.
      """

  Scenario: A transient whose value could not be deleted keeps its timeout, and is not said to be deleted
    Given a wp-content/mu-plugins/broken.php file:
      """
      <?php
      add_filter(
          'query',
          static fn( $query ) => str_starts_with( ltrim( $query ), 'DELETE' ) && str_contains( $query, "'_transient_clean_expired'" ) ? 'DELETE FROM a_table_that_is_gone' : $query
      );
      """

    When I try `wp clean transients --format=json --yes`
    Then STDOUT should be JSON containing:
      """
      [{"task":"transients","found":2,"deleted":1,"failed":1}]
      """
    And STDERR should contain:
      """
      Error: The "transients" task could not delete 1 item. IDs:
      """
    And the return code should be 1

    When I run `wp eval 'echo get_option( "_transient_clean_expired" ), " ", get_option( "_transient_timeout_clean_expired" );'`
    Then STDOUT should be:
      """
      gone 1
      """

  Scenario Outline: A counter without expiration whose name starts like a timeout is not one either
    # A number below the current time, as a timeout that has passed. But WordPress loads it with
    # every request, and never a timeout: deleted as one, the unrelated `retry` would go with it.
    Given I run `wp eval 'set_transient( "timeout_retry", 3 ); set_transient( "retry", "kept" );'`

    When I run `wp clean transients --yes <mode>`
    Then STDOUT should contain:
      """
      Success: Deleted 2 items
      """

    When I run `wp eval 'echo get_transient( "timeout_retry" ), " ", get_transient( "retry" );'`
    Then STDOUT should be:
      """
      3 kept
      """

    Examples:
      | mode   |
      |        |
      | --fast |
