Feature: Delete spam comments and comments in the trash

  Background:
    Given a WP installation
    # In the spam and in the trash for a long time: as long as WordPress keeps what is in the trash,
    # a comment is left there.
    And I run `wp comment create --comment_post_ID=1 --comment_content=Spam --comment_approved=spam --comment_date="2022-01-01 00:00:00" --comment_date_gmt="2022-01-01 00:00:00" --porcelain`
    And save STDOUT as {SPAM}
    And I run `wp comment create --comment_post_ID=1 --comment_content=Trash --comment_approved=trash --comment_date="2022-01-01 00:00:00" --comment_date_gmt="2022-01-01 00:00:00" --porcelain`
    And save STDOUT as {TRASH}
    And I run `wp comment create --comment_post_ID=1 --comment_content=Pending --comment_approved=0 --porcelain`
    And save STDOUT as {PENDING}
    And I run `wp comment create --comment_post_ID=1 --comment_content=Approved --comment_approved=1 --porcelain`
    And save STDOUT as {APPROVED}

  Scenario: Spam and trash are deleted, the moderation queue is not
    When I run `wp clean comments --dry-run --format=ids`
    Then STDOUT should be:
      """
      {SPAM} {TRASH}
      """

    When I run `wp clean comments --yes`
    Then STDOUT should be:
      """
      Success: Deleted 2 items.
      """

    When I run `wp comment list --status=all --comment__in={SPAM},{TRASH},{PENDING},{APPROVED} --orderby=comment_ID --order=asc --format=ids`
    Then STDOUT should be:
      """
      {PENDING} {APPROVED}
      """

  Scenario: The moderation queue is only deleted when asked for
    When I run `wp clean comments --status=unapproved --yes`
    Then STDOUT should be:
      """
      Success: Deleted 1 item.
      """

    When I try `wp clean comments --status=approved --yes`
    Then STDERR should contain:
      """
      Error: Comment status must be among spam, trash, unapproved, got "approved".
      """
    And the return code should be 1

  Scenario: Only the comments old enough are deleted
    Given I run `wp eval 'global $wpdb; $wpdb->update( $wpdb->comments, [ "comment_date_gmt" => "2020-01-01 00:00:00" ], [ "comment_ID" => {SPAM} ] );'`

    When I run `wp clean comments --before=2021-01-01 --dry-run --format=ids`
    Then STDOUT should be:
      """
      {SPAM}
      """

  Scenario Outline: What was put in the trash or in the spam lately is left there, unless a date says otherwise
    # A comment that just came in as spam, and an old one someone put in the trash today: both can
    # still be taken out.
    Given I run `wp comment create --comment_post_ID=1 --comment_content=Recent --comment_approved=spam --porcelain`
    And save STDOUT as {RECENT}
    And I run `wp comment create --comment_post_ID=1 --comment_content=Mistake --comment_date="2022-01-01 00:00:00" --comment_date_gmt="2022-01-01 00:00:00" --porcelain`
    And save STDOUT as {MISTAKE}
    And I run `wp comment trash {MISTAKE}`

    When I run `wp clean comments --dry-run --format=ids`
    Then STDOUT should be:
      """
      {SPAM} {TRASH}
      """

    # A period of no time: all of them, the one made within the second the command runs in too, as
    # by the command right before it in a script.
    Given a wp-content/mu-plugins/just-now.php file:
      """
      <?php
      $GLOBALS['wpdb']->update(
          $GLOBALS['wpdb']->comments,
          [
              'comment_date'     => gmdate( 'Y-m-d H:i:s' ),
              'comment_date_gmt' => gmdate( 'Y-m-d H:i:s' ),
          ],
          [ 'comment_ID' => {RECENT} ]
      );
      """

    When I run `wp clean comments --older-than=0d --dry-run --format=ids`
    Then STDOUT should be:
      """
      {SPAM} {TRASH} {RECENT} {MISTAKE}
      """

    # A comment waiting for moderation is in no trash: asked for, it is deleted whenever it was made.
    When I run `wp clean comments --status=trash,unapproved --dry-run --format=ids`
    Then STDOUT should be:
      """
      {TRASH} {PENDING}
      """

    When I run `wp clean comments --status=spam,trash,unapproved --yes <mode>`
    Then STDOUT should contain:
      """
      Success: Deleted 3 items
      """

    When I run `wp eval 'echo get_comment( {RECENT} )->comment_approved, " ", get_comment( {MISTAKE} )->comment_approved;'`
    Then STDOUT should be:
      """
      spam trash
      """

    Examples:
      | mode   |
      |        |
      | --fast |

  Scenario: A site without a trash keeps nothing in it
    Given I run `wp comment create --comment_post_ID=1 --comment_content=Recent --comment_approved=spam --porcelain`
    And save STDOUT as {RECENT}
    And I run `wp config set EMPTY_TRASH_DAYS 0 --raw`

    When I run `wp clean comments --dry-run --format=ids`
    Then STDOUT should be:
      """
      {SPAM} {TRASH} {RECENT}
      """

  Scenario: Fast mode deletes metadata too and moves replies to the parent
    Given I run `wp comment meta add {SPAM} akismet_result true`
    And I run `wp comment create --comment_post_ID=1 --comment_content=Reply --comment_approved=1 --comment_parent={SPAM} --porcelain`
    And save STDOUT as {REPLY}

    When I run `wp clean comments --fast --yes`
    Then STDOUT should be:
      """
      Success: Deleted 2 items with direct queries: WordPress hooks were not fired.
      """

    When I run `wp eval 'global $wpdb; echo implode( " ", [ $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->comments WHERE comment_ID IN ( {SPAM}, {TRASH} )" ), $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->commentmeta WHERE comment_id = {SPAM}" ) ] );'`
    Then STDOUT should be:
      """
      0 0
      """

    When I run `wp comment get {REPLY} --field=comment_parent`
    Then STDOUT should be:
      """
      0
      """

  Scenario: The notes of the editor are not comments to moderate
    # An open note is not approved: it is resolved, not moderated.
    Given I run `wp comment create --comment_post_ID=1 --comment_content=Note --comment_approved=0 --comment_type=note --porcelain`
    And save STDOUT as {NOTE}
    And I run `wp comment create --comment_post_ID=1 --comment_content=Old --comment_approved=trash --comment_type=note --comment_date="2022-01-01 00:00:00" --comment_date_gmt="2022-01-01 00:00:00" --porcelain`
    And save STDOUT as {TRASHED_NOTE}
    And I run `wp comment create --comment_post_ID=1 --comment_content=thumbsup --comment_approved=1 --comment_type=reaction --comment_parent={TRASHED_NOTE} --porcelain`
    And save STDOUT as {REACTION}

    When I run `wp clean comments --status=unapproved --dry-run --format=ids`
    Then STDOUT should be:
      """
      {PENDING}
      """

    # As wp_delete_comment() does, a reaction goes with its note instead of being moved.
    When I run `wp clean comments --fast --yes`
    Then STDOUT should be:
      """
      Success: Deleted 3 items with direct queries: WordPress hooks were not fired.
      """

    When I run `wp eval 'global $wpdb; echo $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->comments WHERE comment_ID IN ( {TRASHED_NOTE}, {REACTION} )" ), " ", $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->comments WHERE comment_ID IN ( {NOTE}, {PENDING}, {APPROVED} )" );'`
    Then STDOUT should be:
      """
      0 3
      """

  Scenario: A comment taken out of the spam after its batch was read is not deleted in fast mode
    # Someone approves it between the moment the batch is read and the moment it is deleted.
    Given a wp-content/mu-plugins/approve.php file:
      """
      <?php
      add_filter(
          'query',
          static function ( $query ) {
              global $wpdb;
              static $approved = false;

              // The query of the deleter: the batch was read by then.
              if ( ! $approved && str_contains( $query, 'c.comment_parent, c.comment_post_ID' ) ) {
                  $approved = true;
                  $wpdb->update( $wpdb->comments, [ 'comment_approved' => '1' ], [ 'comment_ID' => {SPAM} ] );
              }

              return $query;
          }
      );
      """

    When I run `wp clean comments --fast --yes`
    Then STDOUT should be:
      """
      Success: Deleted 1 item with direct queries: WordPress hooks were not fired.
      """

    When I run `wp eval 'echo get_comment( {SPAM} )->comment_approved, " ", var_export( get_comment( {TRASH} ), true );'`
    Then STDOUT should be:
      """
      1 NULL
      """

  Scenario: An option passed without its value is refused, not dropped
    # `--status $STATUS` in a script where `$STATUS` is not set.
    When I try `wp clean comments --status --yes`
    Then STDERR should contain:
      """
      Error: --status needs at least one value.
      """
    And the return code should be 1

    When I try `wp clean comments --older-than --yes`
    Then STDERR should contain:
      """
      Error: --older-than: "" is not a period
      """
    And the return code should be 1

    When I run `wp clean comments --dry-run --format=ids`
    Then STDOUT should be:
      """
      {SPAM} {TRASH}
      """
