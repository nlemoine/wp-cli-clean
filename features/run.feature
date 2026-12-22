Feature: See what there is to clean and run several tasks in a row

  Background:
    Given a WP installation
    And I run `wp post create --post_title=Trashed --post_status=trash --porcelain`
    And I run `wp comment create --comment_post_ID=1 --comment_content=Spam --comment_approved=spam --porcelain`
    # For longer than WordPress keeps what is in the trash: `wp clean run` leaves the rest there.
    And I run `wp eval 'global $wpdb; $wpdb->query( "UPDATE $wpdb->posts SET post_modified = \"2020-01-01 00:00:00\", post_modified_gmt = \"2020-01-01 00:00:00\" WHERE post_status = \"trash\"" ); $wpdb->query( "UPDATE $wpdb->comments SET comment_date = \"2020-01-01 00:00:00\", comment_date_gmt = \"2020-01-01 00:00:00\" WHERE comment_approved = \"spam\"" );'`
    # A revision, on a site that keeps them all.
    And I run `wp eval 'wp_update_post( [ "ID" => 1, "post_content" => "changed" ] );'`
    And I run `wp eval 'global $wpdb; $wpdb->insert( $wpdb->postmeta, [ "post_id" => 9001, "meta_key" => "_orphan", "meta_value" => "1" ] ); add_post_meta( 1, "color", "blue" ); add_post_meta( 1, "color", "blue" );'`

  Scenario: The status lists every task without deleting anything
    When I try `wp clean status --fields=task,items,table`
    Then STDOUT should be a table containing rows:
      | task                | items | table       |
      | revisions           | 0     | wp_posts    |
      | posts               | 1     | wp_posts    |
      | comments            | 1     | wp_comments |
      | orphans:postmeta    | 1     | wp_postmeta |
      | duplicates:postmeta | 1     | wp_postmeta |
      | terms               | 0     | wp_term_taxonomy |
    And STDERR should contain:
      """
      Warning: The "revisions" task has nothing it can do. Revisions are not limited on this site
      """
    And the return code should be 0

    When I run `wp clean status posts orphans --format=json`
    Then STDOUT should contain:
      """
      {"task":"posts","items":1,"table":"wp_posts",
      """
    And STDOUT should contain:
      """
      {"task":"orphans:postmeta","items":1,"table":"wp_postmeta",
      """
    And STDOUT should not contain:
      """
      "task":"comments"
      """

    When I run `wp clean status orphans --format=count`
    Then STDOUT should be:
      """
      1
      """

    When I run `wp clean posts --dry-run --format=count`
    Then STDOUT should be:
      """
      1
      """

  Scenario: Tasks have to be named, or all of them asked for
    When I try `wp clean run`
    Then STDERR should contain:
      """
      Error: Either name the tasks to run or pass --all. `wp clean status` lists them.
      """
    And the return code should be 1

    When I try `wp clean run posts --all --yes`
    Then the return code should be 1

    When I try `wp clean run nothing --yes`
    Then STDERR should contain:
      """
      Error: There is no "nothing" task. `wp clean status` lists them.
      """
    And the return code should be 1

    When I try `wp clean run --all --skip=nothing --yes`
    Then STDERR should contain:
      """
      Error: There is no "nothing" task to skip.
      """
    And the return code should be 1

    # `--skip $TASKS` in a script where `$TASKS` is not set: WP-CLI would drop the option with a
    # warning, and the tasks it was to skip would run.
    When I try `wp clean run --all --skip --yes`
    Then STDERR should contain:
      """
      Error: --skip needs at least one value.
      """
    And the return code should be 1

    When I run `wp clean run posts comments --dry-run --format=count`
    Then STDOUT should be:
      """
      2
      """

    When I try `wp clean status --fields=task,nothing`
    Then STDERR should contain:
      """
      Error: Field must be among task, items, table, rows, percent, description, got "nothing".
      """
    And the return code should be 1

  Scenario: Every task that only deletes garbage runs, in order
    When I try `wp clean run --all --yes`
    Then STDOUT should be a table containing rows:
      | task                | found | deleted | failed |
      | revisions           | 0     | 0       | 0      |
      | posts               | 1     | 1       | 0      |
      | comments            | 1     | 1       | 0      |
      | orphans:postmeta    | 1     | 1       | 0      |
    And STDOUT should not contain:
      """
      duplicates
      """
    And STDOUT should not contain:
      """
      oembed
      """
    # Columns are separated by tabs when the output is not a terminal.
    And STDOUT should not match /^terms\t/m
    And STDOUT should contain:
      """
      Success: Deleted 3 items.
      """
    And STDERR should contain:
      """
      Warning: The "revisions" task has nothing it can do.
      """
    And the return code should be 0

  Scenario: Tasks are run by name or by group, and can be skipped
    When I run `wp clean run posts duplicates --dry-run`
    Then STDOUT should be a table containing rows:
      | task                | found | deleted | failed |
      | posts               | 1     | 0       | 0      |
      | duplicates:postmeta | 1     | 0       | 0      |
    And STDOUT should not contain:
      """
      comments
      """

    When I run `wp clean run --all --skip=revisions,orphans --dry-run`
    Then STDOUT should contain:
      """
      Success: 2 items would be deleted.
      """
    And STDOUT should not contain:
      """
      orphans
      """

  Scenario: What is not known is null for a program, and an empty cell for someone
    # A task whose items are not the rows of one table.
    Given a wp-content/mu-plugins/files.php file:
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
              $registry->register(
                  new class() extends AbstractTask {
                      public function get_name(): string {
                          return 'files';
                      }

                      public function get_description(): string {
                          return 'Files nothing uses.';
                      }

                      public function get_batches( Scope $scope ): Batches {
                          global $wpdb;
                          return new IdBatches( $wpdb, 'ID', $wpdb->posts, "post_type = 'file'", $scope->batch_size );
                      }

                      public function get_api_deleter(): Deleter {
                          return new CallbackDeleter( static fn( int $id ): bool => (bool) wp_delete_post( $id, true ) );
                      }
                  }
              );
          }
      );
      """

    When I run `wp clean status files --format=json`
    Then STDOUT should be:
      """
      [{"task":"files","items":0,"table":null,"rows":null,"percent":null,"description":"Files nothing uses."}]
      """

    # An empty table has no share to tell.
    When I run `wp clean status orphans:commentmeta --format=json`
    Then STDOUT should contain:
      """
      "table":"wp_commentmeta","rows":0,"percent":null,
      """

    When I run `wp clean status files orphans:commentmeta --format=csv --fields=task,table,rows,percent`
    Then STDOUT should be:
      """
      task,table,rows,percent
      orphans:commentmeta,wp_commentmeta,0,
      files,,,
      """

    When I run `wp clean status files --fields=task,items,table,rows,percent`
    Then STDOUT should be a table containing rows:
      | task  | items | table | rows | percent |
      | files | 0     |       |      |         |

  Scenario: A plugin adds its own task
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

                      public function get_table(): ?string {
                          return $GLOBALS['wpdb']->posts;
                      }

                      public function is_in_all(): bool {
                          return true;
                      }
                  }
              );
          }
      );
      """
    And I run `wp eval 'wp_insert_post( [ "post_type" => "log", "post_status" => "publish", "post_title" => "One" ] ); wp_insert_post( [ "post_type" => "log", "post_status" => "publish", "post_title" => "Two" ] );'`

    When I run `wp clean status logs --fields=task,items,description`
    Then STDOUT should be a table containing rows:
      | task | items | description  |
      | logs | 2     | Log entries. |

    When I run `wp clean run logs --yes`
    Then STDOUT should be:
      """
      Success: Deleted 2 items.
      """

    # Named, it is refused: nothing says it may be left out.
    When I try `wp clean run logs --fast --yes`
    Then STDERR should contain:
      """
      Error: The "logs" task can only delete with WordPress functions: run it without --fast.
      """
    And the return code should be 1

    When I try `wp clean run posts logs --fast --dry-run`
    Then STDERR should contain:
      """
      Error: The "logs" task can only delete with WordPress functions: run it without --fast.
      """
    And STDOUT should be empty
    And the return code should be 1

    # With --all, it is left out and the others run: one such task doesn't take --fast away from the site.
    When I run `wp eval 'wp_insert_post( [ "post_type" => "log", "post_status" => "publish", "post_title" => "Three" ] );'`
    And I try `wp clean run --all --fast --yes`
    Then STDERR should contain:
      """
      Warning: The "logs" task is left out: it can only delete with WordPress functions. Run it without --fast.
      """
    And STDOUT should not match /^logs\t/m
    And STDOUT should contain:
      """
      Success: Deleted 3 items with direct queries: WordPress hooks were not fired.
      """
    And the return code should be 0

    When I run `wp post list --post_type=log --format=count`
    Then STDOUT should be:
      """
      1
      """

  Scenario: With --fast, a task only WordPress deletes is left out of its group, unless nothing else is asked for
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
                          return 'Old log entries.';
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
    And I run `wp eval 'wp_insert_post( [ "post_type" => "log", "post_status" => "publish", "post_title" => "One" ] );'`

    # The name of a group doesn't name its tasks: the one that can't is left out, the others run.
    When I try `wp clean run logs posts --fast --dry-run`
    Then STDERR should contain:
      """
      Warning: The "logs:old" task is left out: it can only delete with WordPress functions. Run it without --fast.
      """
    And STDOUT should be:
      """
      Success: 1 item would be deleted.
      """
    And the return code should be 0

    # Its own name does.
    When I try `wp clean run logs:old posts --fast --dry-run`
    Then STDERR should contain:
      """
      Error: The "logs:old" task can only delete with WordPress functions: run it without --fast.
      """
    And STDOUT should be empty
    And the return code should be 1

    # With nothing else to run, leaving it out would do nothing and call it a success.
    When I try `wp clean run logs --fast --dry-run`
    Then STDERR should be:
      """
      Error: The "logs:old" task can only delete with WordPress functions: run it without --fast.
      """
    And the return code should be 1

    # Without --fast, it runs with the others.
    When I run `wp clean run logs posts --yes`
    Then STDOUT should be a table containing rows:
      | task     | found | deleted | failed |
      | posts    | 1     | 1       | 0      |
      | logs:old | 1     | 1       | 0      |

  Scenario: What ran before a task that stops the command is still told
    Given a wp-content/mu-plugins/broken.php file:
      """
      <?php
      use n5s\WpCliClean\Batch\Batches;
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
                          return 'broken';
                      }

                      public function get_description(): string {
                          return 'A task whose table is gone.';
                      }

                      public function get_table(): ?string {
                          return null;
                      }

                      public function get_batches( Scope $scope ): Batches {
                          throw new RuntimeException( 'Database error: the table is gone.' );
                      }

                      public function get_api_deleter(): Deleter {
                          return new CallbackDeleter( static fn( int $id ): bool => false );
                      }

                      public function get_sql_deleter(): ?Deleter {
                          return null;
                      }

                      public function is_in_all(): bool {
                          return false;
                      }

                      public function get_after(): array {
                          return [ 'posts' ];
                      }

                      public function is_network_wide(): bool {
                          return false;
                      }
                  }
              );
          }
      );
      """

    When I try `wp clean run posts broken --yes --format=json`
    Then STDOUT should be:
      """
      [{"task":"posts","found":1,"deleted":1,"failed":0}]
      """
    And STDERR should contain:
      """
      Error: Database error: the table is gone.
      """
    And the return code should be 1

  Scenario: In a format read by a program, the question is not printed with the data
    When I try `echo y | wp clean posts --format=json`
    Then STDOUT should be:
      """
      [{"task":"posts","found":1,"deleted":1,"failed":0}]
      """
    And STDERR should contain:
      """
      Continue? [y/n]
      """
    And the return code should be 0

  Scenario: An option given twice is refused, its first value would be forgotten
    # WP-CLI keeps the last one and says nothing: the revisions task would run.
    When I try `wp clean run --all --skip=revisions --skip=orphans --dry-run`
    Then STDERR should be:
      """
      Error: --skip was given 2 times: give it once, with its values separated by commas.
      """
    And the return code should be 1

    When I try `wp clean revisions --keep=5 --keep=0 --dry-run`
    Then STDERR should be:
      """
      Error: --keep was given 2 times: give it once.
      """
    And the return code should be 1

  Scenario: What was put in the trash lately is left there, as the command of each task leaves it
    # Since the ones of the background: a post someone can still want back, a comment that just came
    # in as spam, and an old comment put in the spam today.
    Given I run `wp post create --post_title=Mistake --post_status=trash --porcelain`
    And I run `wp comment create --comment_post_ID=1 --comment_content=Recent --comment_approved=spam --porcelain`
    And I run `wp comment create --comment_post_ID=1 --comment_content=Old --comment_date="2020-01-01 00:00:00" --comment_date_gmt="2020-01-01 00:00:00" --porcelain`
    And save STDOUT as {OLD}
    And I run `wp comment spam {OLD}`

    When I run `wp clean status posts comments --fields=task,items,description`
    Then STDOUT should be a table containing rows:
      | task     | items | description                                                                                 |
      | posts    | 1     | Posts in the trash for more than 30 days and auto-drafts, with everything attached to them. |
      | comments | 1     | Spam comments and comments in the trash, for more than 30 days.                             |

    When I run `wp clean run --all --skip=revisions,orphans,transients --yes`
    Then STDOUT should contain:
      """
      Success: Deleted 2 items.
      """

    # A task named here is the command of the same name, without any option.
    When I run `wp clean run posts comments --dry-run --format=count`
    Then STDOUT should be:
      """
      0
      """

    When I run `wp clean posts --dry-run --format=count`
    Then STDOUT should be:
      """
      0
      """

    When I run `wp clean comments --dry-run --format=count`
    Then STDOUT should be:
      """
      0
      """

    # Only a command of its own takes a date: the one that empties the trash.
    When I run `wp clean posts --status=trash --older-than=0d --dry-run --format=count`
    Then STDOUT should be:
      """
      1
      """

    When I run `wp clean comments --older-than=0d --dry-run --format=count`
    Then STDOUT should be:
      """
      2
      """

    # A site without a trash keeps nothing there.
    Given I run `wp config set EMPTY_TRASH_DAYS 0 --raw`

    When I run `wp clean run posts comments --dry-run --format=count`
    Then STDOUT should be:
      """
      3
      """
