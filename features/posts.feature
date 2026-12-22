Feature: Delete the posts in the trash and auto-drafts

  Background:
    Given a WP installation
    # Every post put in the trash here was put there long ago: as long as WordPress keeps a post in
    # the trash, it is left there.
    And a wp-content/mu-plugins/long-ago.php file:
      """
      <?php
      array_map(
          static fn( $hook ) => add_filter(
              $hook,
              static function ( $data ) {
                  if ( 'trash' === $data['post_status'] ) {
                      $data['post_modified']     = '2022-01-01 00:00:00';
                      $data['post_modified_gmt'] = '2022-01-01 00:00:00';
                  }

                  return $data;
              }
          ),
          [ 'wp_insert_post_data', 'wp_insert_attachment_data' ]
      );
      """
    And I run `wp post create --post_title=Trashed --post_status=trash --porcelain`
    And save STDOUT as {TRASHED}
    And I run `wp post create --post_title=Published --post_status=publish --porcelain`
    And save STDOUT as {PUBLISHED}
    # An auto-draft from last year, and the one of the post someone is writing.
    And I run `wp eval 'global $wpdb; $id = wp_insert_post( [ "post_status" => "auto-draft", "post_title" => "Auto Draft" ] ); $wpdb->update( $wpdb->posts, [ "post_date" => "2020-01-01 00:00:00", "post_modified" => "2020-01-01 00:00:00" ], [ "ID" => $id ] ); echo $id;'`
    And save STDOUT as {OLD_DRAFT}
    And I run `wp eval 'echo wp_insert_post( [ "post_status" => "auto-draft", "post_title" => "Auto Draft" ] );'`
    And save STDOUT as {NEW_DRAFT}

  Scenario: The trash and old auto-drafts are deleted, recent auto-drafts are kept
    When I run `wp clean posts --dry-run --format=ids`
    Then STDOUT should be:
      """
      {TRASHED} {OLD_DRAFT}
      """

    When I run `wp clean posts --yes`
    Then STDOUT should be:
      """
      Success: Deleted 2 items.
      """

    When I run `wp post list --post_type=post --post_status=any,trash,auto-draft --orderby=ID --order=asc --format=ids`
    Then STDOUT should contain:
      """
      {PUBLISHED} {NEW_DRAFT}
      """
    And STDOUT should not contain:
      """
      {TRASHED}
      """

    When I run `wp clean posts --yes`
    Then STDOUT should be:
      """
      Success: Nothing to clean.
      """

  Scenario: Statuses and dates narrow what is deleted
    When I run `wp clean posts --status=trash --dry-run --format=ids`
    Then STDOUT should be:
      """
      {TRASHED}
      """

    # A date tells where auto-drafts stop being kept, instead of the 7 days.
    When I run `wp clean posts --status=auto-draft --before=2099-01-01 --dry-run --format=ids`
    Then STDOUT should be:
      """
      {OLD_DRAFT} {NEW_DRAFT}
      """

    When I run `wp clean posts --status=auto-draft --older-than=1d --dry-run --format=ids`
    Then STDOUT should be:
      """
      {OLD_DRAFT}
      """

    When I run `wp clean posts --before=2021-01-01 --dry-run --format=ids`
    Then STDOUT should be:
      """
      {OLD_DRAFT}
      """

    When I run `wp clean posts --post-type=page --dry-run --format=count`
    Then STDOUT should be:
      """
      0
      """

  Scenario Outline: A post put in the trash lately is left there, unless a date says otherwise
    # Deleted by mistake yesterday: WordPress keeps it for 30 days, it can still be restored.
    Given I run `wp post create --post_title=Mistake --post_status=trash --porcelain`
    And save STDOUT as {MISTAKE}
    And I run `wp eval 'global $wpdb; $date = gmdate( "Y-m-d H:i:s", time() - DAY_IN_SECONDS ); $wpdb->update( $wpdb->posts, [ "post_modified" => $date, "post_modified_gmt" => $date ], [ "ID" => {MISTAKE} ] );'`

    When I run `wp clean posts --status=trash --dry-run --format=ids`
    Then STDOUT should be:
      """
      {TRASHED}
      """

    When I run `wp clean posts --status=trash --older-than=2d --dry-run --format=ids`
    Then STDOUT should be:
      """
      {TRASHED}
      """

    # A period of no time: the whole trash.
    When I run `wp clean posts --status=trash --older-than=0d --dry-run --format=ids`
    Then STDOUT should be:
      """
      {TRASHED} {MISTAKE}
      """

    When I run `wp clean posts --yes <mode>`
    Then STDOUT should contain:
      """
      Success: Deleted 2 items
      """

    When I run `wp post list --post_status=trash --format=ids`
    Then STDOUT should be:
      """
      {MISTAKE}
      """

    When I run `wp clean posts --status=trash --older-than=0d --yes <mode>`
    Then STDOUT should contain:
      """
      Success: Deleted 1 item
      """

    Examples:
      | mode   |
      |        |
      | --fast |

  Scenario: A site without a trash keeps nothing in it
    Given I run `wp post create --post_title=Mistake --post_status=trash --porcelain`
    And save STDOUT as {MISTAKE}
    And I run `wp eval 'global $wpdb; $date = gmdate( "Y-m-d H:i:s", time() - DAY_IN_SECONDS ); $wpdb->update( $wpdb->posts, [ "post_modified" => $date, "post_modified_gmt" => $date ], [ "ID" => {MISTAKE} ] );'`
    And I run `wp config set EMPTY_TRASH_DAYS 0 --raw`

    When I run `wp clean posts --status=trash --dry-run --format=ids`
    Then STDOUT should be:
      """
      {TRASHED} {MISTAKE}
      """

  Scenario: Only what nobody will publish can be deleted
    When I try `wp clean posts --status=publish --yes`
    Then STDERR should contain:
      """
      Error: Post status must be among auto-draft, trash, got "publish".
      """
    And the return code should be 1

    When I run `wp post get {PUBLISHED} --field=post_status`
    Then STDOUT should be:
      """
      publish
      """

  Scenario: Fast mode deletes what depends on a post too
    Given I run `wp post meta add {TRASHED} color blue`
    And I run `wp post term add {TRASHED} post_tag orphan-to-be`
    And I run `wp comment create --comment_post_ID={TRASHED} --comment_content=Hi --porcelain`
    And save STDOUT as {COMMENT}
    And I run `wp comment meta add {COMMENT} rating 5`
    And I run `wp post create --post_type=page --post_title=Parent --post_status=publish --porcelain`
    And save STDOUT as {GRANDPARENT}
    And I run `wp post create --post_type=page --post_title=Middle --post_status=trash --post_parent={GRANDPARENT} --porcelain`
    And save STDOUT as {PARENT}
    And I run `wp post create --post_type=page --post_title=Child --post_status=publish --post_parent={PARENT} --porcelain`
    And save STDOUT as {CHILD}
    And I run `wp eval 'wp_update_post( [ "ID" => {PARENT}, "post_content" => "changed" ] );'`

    When I run `wp clean posts --fast --yes`
    Then STDOUT should be:
      """
      Success: Deleted 3 items with direct queries: WordPress hooks were not fired.
      """

    When I run `wp eval 'global $wpdb; echo implode( " ", [ $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->posts WHERE ID IN ( {TRASHED}, {PARENT}, {OLD_DRAFT} ) OR post_parent IN ( {TRASHED}, {PARENT} )" ), $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->postmeta WHERE post_id IN ( {TRASHED}, {PARENT} )" ), $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->comments WHERE comment_post_ID = {TRASHED}" ), $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->commentmeta WHERE comment_id = {COMMENT}" ), $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->term_relationships WHERE object_id = {TRASHED}" ) ] );'`
    Then STDOUT should be:
      """
      0 0 0 0 0
      """

    # As wp_delete_post() does, the child goes to its grandparent.
    When I run `wp post get {CHILD} --field=post_parent`
    Then STDOUT should be:
      """
      {GRANDPARENT}
      """

    When I run `wp clean orphans --dry-run --format=count`
    Then STDOUT should be:
      """
      0
      """

  Scenario: Attachments are deleted by WordPress, with their files, even in fast mode
    Given a wp-content/uploads/note.txt file:
      """
      A file of the media library.
      """
    And I run `wp eval 'echo wp_insert_attachment( [ "post_title" => "Note", "post_status" => "trash", "post_mime_type" => "text/plain" ], WP_CONTENT_DIR . "/uploads/note.txt" );'`
    And save STDOUT as {ATTACHMENT}

    When I run `wp clean posts --status=trash --fast --yes`
    Then STDOUT should contain:
      """
      Success: Deleted 2 items
      """
    And the wp-content/uploads/note.txt file should not exist

  Scenario Outline: Only the children WordPress moves are moved
    Given I run `wp post create --post_type=page --post_title=Parent --post_status=publish --porcelain`
    And save STDOUT as {GRANDPARENT}
    And I run `wp post create --post_type=page --post_title=Middle --post_status=trash --post_parent={GRANDPARENT} --porcelain`
    And save STDOUT as {PARENT}
    And I run `wp post create --post_type=page --post_title=Child --post_status=publish --post_parent={PARENT} --porcelain`
    And save STDOUT as {CHILD}
    # What the variation of a product is to it: only its parent says what it belongs to.
    And I run `wp post create --post_type=post --post_title=Variation --post_status=publish --post_parent={PARENT} --porcelain`
    And save STDOUT as {VARIATION}

    When I run `wp clean posts --status=trash --yes <mode>`
    Then STDOUT should contain:
      """
      Success: Deleted 2 items
      """

    When I run `wp eval 'echo get_post( {CHILD} )->post_parent, " ", get_post( {VARIATION} )->post_parent;'`
    Then STDOUT should be:
      """
      {GRANDPARENT} {PARENT}
      """

    Examples:
      | mode   |
      |        |
      | --fast |

  Scenario: A post restored while its batch runs is not deleted
    Given I run `wp post create --post_title=Later --post_status=trash --porcelain`
    And save STDOUT as {LATER}
    # Someone restores it from the trash between the moment the batch is read and its turn.
    And a wp-content/mu-plugins/restore.php file:
      """
      <?php
      add_action(
          'before_delete_post',
          static function ( $post_id ) {
              if ( {TRASHED} === (int) $post_id ) {
                  wp_untrash_post( {LATER} );
              }
          }
      );
      """

    When I run `wp clean posts --status=trash --yes`
    Then STDOUT should be:
      """
      Success: Deleted 1 item.
      """

    When I run `wp post get {LATER} --field=post_status`
    Then STDOUT should be:
      """
      draft
      """

  Scenario: A post restored after its batch was read is not deleted in fast mode either
    Given I run `wp post create --post_title=Later --post_status=trash --porcelain`
    And save STDOUT as {LATER}
    # Someone restores it from the trash between the moment the batch is read and the moment it is deleted.
    And a wp-content/mu-plugins/restore.php file:
      """
      <?php
      add_filter(
          'query',
          static function ( $query ) {
              global $wpdb;
              static $restored = false;

              // The query of the deleter: the batch was read by then.
              if ( ! $restored && str_contains( $query, 'p.post_parent, p.post_type' ) ) {
                  $restored = true;
                  $wpdb->update( $wpdb->posts, [ 'post_status' => 'draft' ], [ 'ID' => {LATER} ] );
              }

              return $query;
          }
      );
      """

    When I run `wp clean posts --status=trash --fast --yes`
    Then STDOUT should be:
      """
      Success: Deleted 1 item with direct queries: WordPress hooks were not fired.
      """

    When I run `wp post get {LATER} --field=post_status`
    Then STDOUT should be:
      """
      draft
      """

    When I run `wp eval 'var_export( get_post( {TRASHED} ) );'`
    Then STDOUT should be:
      """
      NULL
      """

  Scenario: An attachment restored while the files of its batch are deleted is not deleted in fast mode either
    Given I run `wp eval 'echo wp_insert_attachment( [ "post_title" => "First", "post_status" => "trash", "post_mime_type" => "text/plain" ] );'`
    And save STDOUT as {FIRST}
    And I run `wp eval 'echo wp_insert_attachment( [ "post_title" => "Second", "post_status" => "trash", "post_mime_type" => "text/plain" ] );'`
    And save STDOUT as {SECOND}
    And a wp-content/mu-plugins/restore.php file:
      """
      <?php
      add_action(
          'delete_attachment',
          static function ( $post_id ) {
              global $wpdb;

              if ( {FIRST} === (int) $post_id ) {
                  $wpdb->update( $wpdb->posts, [ 'post_status' => 'inherit' ], [ 'ID' => {SECOND} ] );
              }
          }
      );
      """

    When I run `wp clean posts --status=trash --fast --yes`
    Then STDOUT should be:
      """
      Success: Deleted 2 items with direct queries: WordPress hooks were not fired.
      """

    When I run `wp post get {SECOND} --field=post_status`
    Then STDOUT should be:
      """
      inherit
      """

  Scenario: An option passed without its value is refused, not dropped
    # `--status $STATUS` in a script where `$STATUS` is not set: WP-CLI would drop the option with a
    # warning, and both the trash and the auto-drafts would be deleted.
    When I try `wp clean posts --status --yes`
    Then STDERR should contain:
      """
      Error: --status needs at least one value.
      """
    And the return code should be 1

    When I try `wp clean posts --status=trash --post-type --yes`
    Then STDERR should contain:
      """
      Error: --post-type needs at least one value.
      """
    And the return code should be 1

    When I try `wp clean posts --older-than --yes`
    Then STDERR should contain:
      """
      Error: --older-than: "" is not a period
      """
    And the return code should be 1

    When I try `wp clean posts --before --yes`
    Then STDERR should contain:
      """
      Error: --before must be a date
      """
    And the return code should be 1

    # Any string is true for PHP: `--yes=false` must not be a yes.
    When I try `wp clean posts --yes=false`
    Then STDERR should contain:
      """
      Error: --yes takes no value: pass --yes or leave it out.
      """
    And the return code should be 1

    When I run `wp clean posts --dry-run --format=ids`
    Then STDOUT should be:
      """
      {TRASHED} {OLD_DRAFT}
      """

  Scenario: A post that could not be deleted is told, and the command fails
    # A plugin that refuses the deletion of one post.
    Given a wp-content/mu-plugins/refuse.php file:
      """
      <?php
      add_filter( 'pre_delete_post', static fn( $check, $post ) => {TRASHED} === $post->ID ? false : $check, 10, 2 );
      """

    When I try `wp clean posts --format=json --yes`
    Then STDOUT should be JSON containing:
      """
      [{"task":"posts","found":2,"deleted":1,"failed":1}]
      """
    And STDERR should contain:
      """
      Error: The "posts" task could not delete 1 item. IDs: {TRASHED}.
      """
    And the return code should be 1

    When I try `wp clean posts --yes`
    Then STDERR should contain:
      """
      Error: Deleted 0 items, but not everything went well: see above.
      """
    And the return code should be 1

    # What failed is still told to a scheduled command, often run with --quiet.
    When I try `wp clean posts --yes --quiet`
    Then STDERR should contain:
      """
      Error: The "posts" task could not delete 1 item. IDs: {TRASHED}.
      """
    And the return code should be 1

  Scenario: A query that fails stops the command, and nothing is said to be deleted
    # A lost connection, a lock that was waited for too long.
    Given a wp-content/mu-plugins/broken.php file:
      """
      <?php
      add_filter(
          'query',
          static fn( $query ) => 1 === preg_match( '/^\s*DELETE FROM \S*posts\b/', $query ) ? 'DELETE FROM a_table_that_is_gone' : $query
      );
      """

    When I try `wp clean posts --fast --yes`
    Then STDERR should contain:
      """
      Error: Database error:
      """
    And STDOUT should not contain:
      """
      Success
      """
    And the return code should be 1

    When I run `wp post list --post_status=trash --format=ids`
    Then STDOUT should be:
      """
      {TRASHED}
      """
