Feature: Clean every site of a network

  Background:
    Given a WP multisite subdirectory installation
    And I run `wp site create --slug=second --porcelain`
    And I run `wp post create --post_title=Trashed --post_status=trash --porcelain`
    And I run `wp post create --post_title=Trashed --post_status=trash --porcelain --url=example.com/second`
    And I run `wp post create --post_title=Trashed --post_status=trash --porcelain --url=example.com/second`
    # For longer than WordPress keeps what is in the trash: `wp clean run` leaves the rest there.
    And I run `wp eval 'global $wpdb; foreach ( [ 1, 2 ] as $blog_id ) { switch_to_blog( $blog_id ); $wpdb->query( "UPDATE $wpdb->posts SET post_modified = \"2020-01-01 00:00:00\", post_modified_gmt = \"2020-01-01 00:00:00\" WHERE post_status = \"trash\"" ); restore_current_blog(); }'`
    And I run `wp eval 'global $wpdb; $wpdb->insert( $wpdb->usermeta, [ "user_id" => 9001, "meta_key" => "_orphan", "meta_value" => "1" ] ); $wpdb->insert( $wpdb->postmeta, [ "post_id" => 9001, "meta_key" => "_orphan", "meta_value" => "1" ] );'`
    And I run `wp eval 'global $wpdb; $wpdb->insert( $wpdb->postmeta, [ "post_id" => 9001, "meta_key" => "_orphan", "meta_value" => "1" ] );' --url=example.com/second`

  Scenario: Without --network, only the site of --url is cleaned
    When I run `wp clean posts --yes --url=example.com/second`
    Then STDOUT should be:
      """
      Success: Deleted 2 items.
      """

    When I run `wp clean posts --dry-run --format=count`
    Then STDOUT should be:
      """
      1
      """

  Scenario: Each site is cleaned in its own process
    When I run `wp clean posts --network --dry-run`
    Then STDOUT should be a table containing rows:
      | site               | task  | found | deleted | failed |
      | example.com        | posts | 1     | 0       | 0      |
      | example.com/second | posts | 2     | 0       | 0      |
    And STDOUT should contain:
      """
      Success: 3 items would be deleted.
      """

    # --url tells where the command runs, not which sites --network reaches.
    When I run `wp clean posts --network --dry-run --format=count --url=example.com/second`
    Then STDOUT should be:
      """
      3
      """

    When I run `wp clean posts --network --fast --yes`
    Then STDOUT should contain:
      """
      Success: Deleted 3 items with direct queries: WordPress hooks were not fired.
      """

    When I run `wp clean posts --network --dry-run --format=count`
    Then STDOUT should be:
      """
      0
      """

  Scenario Outline: A site is cleaned whatever its status: what is garbage there is garbage too
    Given I run `wp site <status> 2`

    When I run `wp clean posts --network --dry-run`
    Then STDOUT should be a table containing rows:
      | site               | task  | found | deleted | failed |
      | example.com        | posts | 1     | 0       | 0      |
      | example.com/second | posts | 2     | 0       | 0      |

    When I run `wp clean posts --network --yes`
    Then STDOUT should contain:
      """
      Success: Deleted 3 items.
      """

    Examples:
      | status     |
      | archive    |
      | spam       |
      | deactivate |

  Scenario: What a site doesn't know is still null once the network has read it
    # An empty table has no share to tell.
    When I run `wp clean status orphans:commentmeta --network --format=json`
    Then STDOUT should contain:
      """
      "table":"wp_commentmeta","rows":0,"percent":null,
      """
    And STDOUT should contain:
      """
      "table":"wp_2_commentmeta","rows":0,"percent":null,
      """

  Scenario: The tables shared by the network are cleaned once, and only with --network
    When I run `wp clean orphans --dry-run --url=example.com/second`
    Then STDOUT should not contain:
      """
      usermeta
      """
    And STDOUT should contain:
      """
      Success: 1 item would be deleted.
      """

    When I run `wp clean orphans usermeta --dry-run --url=example.com/second`
    Then STDOUT should be:
      """
      Success: 1 item would be deleted.
      """

    When I run `wp clean orphans --network --yes --format=json`
    Then STDOUT should contain:
      """
      {"site":"network","task":"orphans:usermeta","found":1,"deleted":1,"failed":0}
      """
    And STDOUT should contain:
      """
      {"site":"example.com","task":"orphans:postmeta","found":1,"deleted":1,"failed":0}
      """
    And STDOUT should contain:
      """
      {"site":"example.com\/second","task":"orphans:postmeta","found":1,"deleted":1,"failed":0}
      """
    And STDOUT should not contain:
      """
      "site":"example.com","task":"orphans:usermeta"
      """

    When I run `wp clean orphans --network --dry-run --format=count`
    Then STDOUT should be:
      """
      0
      """

  Scenario: Several tasks run on every site
    When I run `wp clean run --all --skip=revisions --network --yes`
    Then STDOUT should be a table containing rows:
      | site               | task             | found | deleted | failed |
      | network            | orphans:usermeta | 1     | 1       | 0      |
      | example.com        | posts            | 1     | 1       | 0      |
      | example.com/second | posts            | 2     | 2       | 0      |
      | example.com/second | orphans:postmeta | 1     | 1       | 0      |
    And STDOUT should contain:
      """
      Success: Deleted 6 items.
      """

    When I run `wp clean status posts orphans:usermeta --network --fields=site,task,items`
    Then STDOUT should be a table containing rows:
      | site               | task             | items |
      | network            | orphans:usermeta | 0     |
      | example.com        | posts            | 0     |
      | example.com/second | posts            | 0     |

  Scenario: With --fast, each site leaves out the tasks only WordPress deletes
    Given a wp-content/mu-plugins/logs.php file:
      """
      <?php
      use n5s\WpCliClean\Batch\Batches;
      use n5s\WpCliClean\Batch\IdBatches;
      use n5s\WpCliClean\Deleter\CallbackDeleter;
      use n5s\WpCliClean\Deleter\Deleter;
      use n5s\WpCliClean\Scope;
      use n5s\WpCliClean\Task\Task;
      use n5s\WpCliClean\TaskRegistry;

      add_action(
          'wp_cli_clean_register_tasks',
          static function ( TaskRegistry $registry ): void {
              $registry->register(
                  new class() implements Task {
                      public function get_name(): string {
                          return 'logs:old';
                      }

                      public function get_description(): string {
                          return 'Log entries.';
                      }

                      public function get_table(): ?string {
                          return $GLOBALS['wpdb']->posts;
                      }

                      public function get_batches( Scope $scope ): Batches {
                          global $wpdb;
                          return new IdBatches( $wpdb, 'ID', $wpdb->posts, "post_type = 'log'", $scope->batch_size );
                      }

                      public function get_api_deleter(): Deleter {
                          return new CallbackDeleter( static fn( int $id ): bool => (bool) wp_delete_post( $id, true ) );
                      }

                      public function get_sql_deleter(): ?Deleter {
                          return null;
                      }

                      public function is_in_all(): bool {
                          return true;
                      }

                      public function get_after(): array {
                          return [];
                      }

                      public function is_network_wide(): bool {
                          return false;
                      }
                  }
              );
          }
      );
      """
    And I run `wp eval 'wp_insert_post( [ "post_type" => "log", "post_status" => "publish", "post_title" => "One" ] );' --url=example.com/second`

    When I try `wp clean run --all --skip=revisions --fast --network --yes`
    Then STDOUT should be a table containing rows:
      | site               | task             | found | deleted | failed |
      | network            | orphans:usermeta | 1     | 1       | 0      |
      | example.com        | posts            | 1     | 1       | 0      |
      | example.com/second | posts            | 2     | 2       | 0      |
    And STDOUT should not contain:
      """
      logs
      """
    And STDERR should contain:
      """
      Warning: example.com/second: The "logs:old" task is left out: it can only delete with WordPress functions. Run it without --fast.
      """
    # Each site says it once, for itself.
    And STDERR should not contain:
      """
      Warning: The "logs:old" task is left out
      """
    And the return code should be 0

    When I run `wp post list --post_type=log --format=count --url=example.com/second`
    Then STDOUT should be:
      """
      1
      """

    When I try `wp clean run logs:old --fast --network --yes`
    Then STDERR should be:
      """
      Error: The "logs:old" task can only delete with WordPress functions: run it without --fast.
      """
    And the return code should be 1

    # Its group goes with it: no site is given a name that stands for the task, so no site can say
    # it was left out. The command of the network does.
    When I try `wp clean run logs posts --fast --network --dry-run`
    Then STDERR should be:
      """
      Warning: The "logs:old" task is left out: it can only delete with WordPress functions. Run it without --fast.
      """
    # The posts went with the run above.
    And STDOUT should be a table containing rows:
      | site               | task  | found | deleted | failed |
      | example.com/second | posts | 0     | 0       | 0      |
    And the return code should be 0

  Scenario: A site where the tasks have nothing they can do is no failure of the network
    Given a wp-content/mu-plugins/genre.php file:
      """
      <?php
      add_action(
          'init',
          static function (): void {
              if ( 2 === get_current_blog_id() ) {
                  register_taxonomy( 'genre', 'post' );
              }
          }
      );
      """
    And I run `wp term create genre Jazz --porcelain --url=example.com/second`

    # On its own, the site that doesn't know the taxonomy fails: nothing was done of what was asked.
    When I try `wp clean terms --taxonomy=genre --dry-run`
    Then STDERR should be:
      """
      Error: The "terms" task has nothing it can do. No such taxonomy on this site: genre.
      """
    And the return code should be 1

    When I try `wp clean terms --taxonomy=genre --network --yes`
    Then STDOUT should be a table containing rows:
      | site               | task  | found | deleted | failed |
      | example.com        | terms | 0     | 0       | 0      |
      | example.com/second | terms | 1     | 1       | 0      |
    And STDOUT should contain:
      """
      Success: Deleted 1 item.
      """
    And STDERR should be:
      """
      Warning: example.com: The "terms" task has nothing it can do. No such taxonomy on this site: genre.
      """
    And the return code should be 0

    # Without the warnings, a site that had nothing to do is not told as one that failed.
    When I try `wp clean terms --taxonomy=genre --network --dry-run --quiet`
    Then STDERR should be empty
    And the return code should be 0

    # No site knows this one: the network did nothing of what was asked either.
    When I try `wp clean terms --taxonomy=mood --network --yes`
    Then STDOUT should be empty
    And STDERR should contain:
      """
      Warning: example.com/second: The "terms" task has nothing it can do. No such taxonomy on this site: mood.
      """
    And STDERR should contain:
      """
      Error: The tasks had nothing they could do, on any site.
      """
    And the return code should be 1

  Scenario: A task only some sites have runs where it is, and is no failure elsewhere
    # A plugin that is active on one site of the network.
    Given a wp-content/mu-plugins/logs.php file:
      """
      <?php
      use n5s\WpCliClean\Batch\Batches;
      use n5s\WpCliClean\Batch\IdBatches;
      use n5s\WpCliClean\Deleter\CallbackDeleter;
      use n5s\WpCliClean\Deleter\Deleter;
      use n5s\WpCliClean\Scope;
      use n5s\WpCliClean\Task\AbstractTask;
      use n5s\WpCliClean\TaskRegistry;

      add_action(
          'wp_cli_clean_register_tasks',
          static function ( TaskRegistry $registry ): void {
              if ( 2 !== get_current_blog_id() ) {
                  return;
              }

              $registry->register(
                  new class() extends AbstractTask {
                      public function get_name(): string {
                          return 'logs';
                      }

                      public function get_description(): string {
                          return 'Log entries.';
                      }

                      public function get_batches( Scope $scope ): Batches {
                          global $wpdb;
                          return new IdBatches( $wpdb, 'ID', $wpdb->posts, "post_type = 'log'", $scope->batch_size );
                      }

                      public function get_api_deleter(): Deleter {
                          return new CallbackDeleter( static fn( int $id ): bool => (bool) wp_delete_post( $id, true ) );
                      }

                      public function is_in_all(): bool {
                          return true;
                      }
                  }
              );
          }
      );
      """
    And I run `wp eval 'wp_insert_post( [ "post_type" => "log", "post_status" => "publish", "post_title" => "One" ] );' --url=example.com/second`

    # A name is checked where the command runs: a typo is still one.
    When I try `wp clean run logs --network --dry-run`
    Then STDERR should be:
      """
      Error: There is no "logs" task. `wp clean status` lists them.
      """
    And the return code should be 1

    When I try `wp clean status logs posts --network --fields=site,task,items --url=example.com/second`
    Then STDOUT should be a table containing rows:
      | site               | task  | items |
      | example.com        | posts | 1     |
      | example.com/second | posts | 2     |
      | example.com/second | logs  | 1     |
    And STDERR should be:
      """
      Warning: example.com: There is no "logs" task on this site.
      """
    And the return code should be 0

    # The site that has none of the tasks asked for did nothing, and that is no failure: another had them.
    When I try `wp clean run logs --network --dry-run --url=example.com/second`
    Then STDOUT should contain:
      """
      Success: 1 item would be deleted.
      """
    And STDERR should be:
      """
      Warning: example.com: There is no "logs" task on this site.
      """
    And the return code should be 0

    # Nothing to leave out where the task is not, and nothing to say.
    When I run `wp clean run --all --skip=revisions,logs --network --dry-run --url=example.com/second`
    Then STDOUT should be a table containing rows:
      | site               | task  | found | deleted | failed |
      | example.com        | posts | 1     | 0       | 0      |
      | example.com/second | posts | 2     | 0       | 0      |
    And STDOUT should not contain:
      """
      logs
      """

    When I try `wp clean run logs posts --network --yes --url=example.com/second`
    Then STDOUT should be a table containing rows:
      | site               | task  | found | deleted | failed |
      | example.com        | posts | 1     | 1       | 0      |
      | example.com/second | posts | 2     | 2       | 0      |
      | example.com/second | logs  | 1     | 1       | 0      |
    And STDERR should be:
      """
      Warning: example.com: There is no "logs" task on this site.
      """
    And the return code should be 0

  Scenario: The transients of the network are stored apart
    Given I run `wp eval 'set_site_transient( "clean_network", "gone", 3600 ); update_site_option( "_site_transient_timeout_clean_network", 1 ); set_transient( "clean_site", "gone", 3600 ); update_option( "_transient_timeout_clean_site", 1 );'`

    When I run `wp clean transients --dry-run --format=count`
    Then STDOUT should be:
      """
      1
      """

    When I run `wp clean transients --network --yes --format=json`
    Then STDOUT should contain:
      """
      {"site":"network","task":"transients:network","found":1,"deleted":1,"failed":0}
      """
    And STDOUT should contain:
      """
      {"site":"example.com","task":"transients","found":1,"deleted":1,"failed":0}
      """

    When I run `wp eval 'var_export( get_site_transient( "clean_network" ) );'`
    Then STDOUT should be:
      """
      false
      """

  Scenario: The transients of the network are deleted in fast mode too
    Given I run `wp eval 'set_site_transient( "clean_network", "gone", 3600 ); update_site_option( "_site_transient_timeout_clean_network", 1 ); set_site_transient( "clean_fresh", "kept", 3600 );'`

    When I run `wp clean transients --network --fast --yes --format=json`
    Then STDOUT should contain:
      """
      {"site":"network","task":"transients:network","found":1,"deleted":1,"failed":0}
      """

    # The rows themselves: reading an expired transient deletes it.
    When I run `wp eval 'global $wpdb; echo implode( " ", $wpdb->get_col( "SELECT meta_key FROM $wpdb->sitemeta WHERE meta_key LIKE \"%clean\_%\" ORDER BY meta_key" ) );'`
    Then STDOUT should be:
      """
      _site_transient_clean_fresh _site_transient_timeout_clean_fresh
      """

  Scenario: A site that warns a lot doesn't block the command
    # What --debug, or a notice for each deleted item, is to a site: more than a pipe holds. Only
    # in the process of a site, which is the one asked for JSON.
    Given a wp-content/mu-plugins/noisy.php file:
      """
      <?php
      if ( in_array( '--format=json', $GLOBALS['argv'], true ) ) {
          fwrite( STDERR, str_repeat( 'Debug: ' . str_repeat( 'x', 92 ) . "\n", 3000 ) );
          fwrite( STDERR, "Warning: Something is off.\n" );
      }
      """

    When I try `wp clean posts --network --dry-run --format=count`
    Then STDOUT should be:
      """
      3
      """
    And STDERR should contain:
      """
      Warning: example.com/second: Something is off.
      """
    # What a site prints with --debug is not a warning.
    And STDERR should not contain:
      """
      xxx
      """
    And the return code should be 0

  Scenario: A default of the configuration doesn't make each site run the network again
    Given a wp-cli.yml file:
      """
      clean posts:
        network: true
      """

    When I run `wp clean posts --dry-run`
    Then STDOUT should be a table containing rows:
      | site               | task  | found | deleted | failed |
      | example.com        | posts | 1     | 0       | 0      |
      | example.com/second | posts | 2     | 0       | 0      |

  Scenario: The sites are reached when only what comes before a command is a parameter of WP-CLI
    When I run `WP_CLI_STRICT_ARGS_MODE=1 wp clean posts --network --dry-run --format=count`
    Then STDOUT should be:
      """
      3
      """

  Scenario: The options that narrow what is deleted reach every site
    Given I run `wp eval 'global $wpdb; $wpdb->query( $wpdb->prepare( "UPDATE $wpdb->posts SET post_modified = %s WHERE post_status = %s", current_time( "mysql" ), "trash" ) );' --url=example.com/second`

    When I run `wp clean posts --network --older-than=1y --dry-run`
    Then STDOUT should be a table containing rows:
      | site               | task  | found | deleted | failed |
      | example.com        | posts | 1     | 0       | 0      |
      | example.com/second | posts | 0     | 0       | 0      |

  Scenario: --network needs a network to make sense
    When I try `wp clean revisions 1 --keep=0 --network --yes`
    Then STDERR should contain:
      """
      Error: Post IDs can't be given with --network.
      """
    And the return code should be 1

    When I try `wp clean posts --network --dry-run --format=ids`
    Then STDERR should contain:
      """
      Error: The IDs of several sites or kinds of items would be mixed up
      """
    And the return code should be 1

  Scenario: Behind an alias, each site is cleaned in the WordPress of the alias
    # WP-CLI 2.12 doesn't pass the alias on to the process of a site: without the path of the
    # WordPress, it runs on the one of the current directory, or fails when there is none.
    Given an empty elsewhere directory
    And a elsewhere/wp-cli.yml file:
      """
      @network:
        path: {RUN_DIR}
      """

    When I run `wp @network clean posts --network --dry-run` from 'elsewhere'
    Then STDOUT should be a table containing rows:
      | site               | task  | found | deleted | failed |
      | example.com        | posts | 1     | 0       | 0      |
      | example.com/second | posts | 2     | 0       | 0      |

  Scenario: A process that is not on the site it was started for deletes nothing
    # --blog, an old name of --url, is carried over to the process of each site and wins there:
    # every site would be the second one, cleaned twice and listed under two names.
    When I try `wp --blog=example.com/second clean posts --network --yes`
    Then STDERR should contain:
      """
      Error: example.com: This process was started to clean one site of a network, and runs on another site or another WordPress: nothing was done.
      """
    And the return code should be 1

    When I run `wp post list --post_status=trash --format=count`
    Then STDOUT should be:
      """
      1
      """

  Scenario: A site that fails makes the command fail, and says why
    # A plugin of the second site refuses that its posts are deleted.
    Given a wp-content/mu-plugins/refuse.php file:
      """
      <?php
      add_filter( 'pre_delete_post', static fn( $check ) => 2 === get_current_blog_id() ? false : $check );
      """

    When I try `wp clean posts --network --yes`
    Then STDOUT should be a table containing rows:
      | site               | task  | found | deleted | failed |
      | example.com        | posts | 1     | 1       | 0      |
      | example.com/second | posts | 2     | 0       | 2      |
    And STDERR should contain:
      """
      Error: example.com/second: The "posts" task could not delete 2 items. IDs:
      """
    And STDERR should contain:
      """
      Error: Deleted 1 item, but not everything went well: see above.
      """
    And the return code should be 1

    # What failed is still told to a scheduled command, often run with --quiet.
    When I try `wp clean posts --network --yes --quiet`
    Then STDERR should contain:
      """
      Error: example.com/second: The "posts" task could not delete 2 items. IDs:
      """
    And the return code should be 1

  Scenario: A site whose result can't be read makes the command fail
    # A plugin of the second site prints something along with the result.
    Given a wp-content/mu-plugins/noise.php file:
      """
      <?php
      add_action(
          'init',
          static function (): void {
              if ( 2 === get_current_blog_id() ) {
                  echo 'Notice: something';
              }
          }
      );
      """

    When I try `wp clean posts --network --dry-run`
    Then STDERR should contain:
      """
      Error: example.com/second: the result of `wp
      """
    And STDERR should contain:
      """
      could not be read.
      """
    And the return code should be 1

  Scenario: A default of the configuration doesn't hide what the sites count
    # Read again by each site, which would leave out the fields the command of the network counts.
    Given a wp-cli.yml file:
      """
      clean status:
        fields: task,table
      """

    When I run `wp clean status posts --network --format=count`
    Then STDOUT should be:
      """
      3
      """

  Scenario: What stops every site is found before the tables of the network are cleaned
    # --prompt is carried over to the process of each site, which would ask where nobody sees the question.
    When I try `wp clean orphans --network --yes --prompt < /dev/null`
    Then STDERR should contain:
      """
      Error: --prompt can't be used with --network
      """
    And the return code should be 1

    # Each site is cleaned in a process of its own: where PHP can't start one, none is.
    When I try `WP_CLI_PHP_ARGS='-d disable_functions=proc_open' wp clean orphans --network --yes`
    Then STDERR should contain:
      """
      Error: Each site is cleaned in a process of its own, and PHP can't start one here
      """
    And the return code should be 1

    # Not after the orphans of the tables the network shares were deleted, with nothing told of them.
    When I run `wp clean orphans usermeta --dry-run --format=count`
    Then STDOUT should be:
      """
      1
      """
