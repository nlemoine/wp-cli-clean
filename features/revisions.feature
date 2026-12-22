Feature: Delete the revisions of posts in excess

  Background:
    Given a WP installation
    # Six revisions: the one of the first save, and one for each change.
    And I run `wp post create --post_title=Hello --post_content=v0 --post_status=publish --porcelain`
    And save STDOUT as {POST_ID}
    And I run `wp eval 'foreach ( range( 1, 5 ) as $version ) { wp_update_post( [ "ID" => {POST_ID}, "post_content" => "v" . $version ] ); }'`

  Scenario: A site that keeps every revision has to be told which ones to delete
    When I run `wp post list --post_type=revision --format=count`
    Then save STDOUT as {REVISIONS}

    When I try `wp clean revisions --yes`
    Then STDERR should contain:
      """
      Error: The "revisions" task has nothing it can do. Revisions are not limited on this site (WP_POST_REVISIONS): tell `wp clean revisions` which ones to delete with --keep, --older-than or --before.
      """
    And the return code should be 1

    When I run `wp post list --post_type=revision --format=count`
    Then STDOUT should be:
      """
      {REVISIONS}
      """

  Scenario: The most recent revisions are kept
    When I run `wp post list --post_type=revision --post_parent={POST_ID} --orderby=ID --order=desc --posts_per_page=2 --format=ids`
    Then save STDOUT as {KEPT}

    When I run `wp clean revisions --keep=2 --dry-run`
    Then STDOUT should contain:
      """
      would be deleted.
      """

    When I run `wp post list --post_type=revision --post_parent={POST_ID} --format=count`
    Then save STDOUT as {BEFORE}

    When I run `wp clean revisions --keep=2 --yes`
    Then STDOUT should contain:
      """
      Success: Deleted
      """

    When I run `wp post list --post_type=revision --post_parent={POST_ID} --orderby=ID --order=desc --format=ids`
    Then STDOUT should be:
      """
      {KEPT}
      """

  Scenario: Nothing is deleted without a confirmation
    When I run `wp post list --post_type=revision --format=count`
    Then save STDOUT as {REVISIONS}

    # No terminal and no --yes: a script must not take a command that did nothing for a success.
    When I try `wp clean revisions --keep=0 < /dev/null`
    Then STDERR should contain:
      """
      Error: No answer could be read. Pass --yes to skip the confirmation.
      """
    And the return code should be 1

    When I run `echo n | wp clean revisions --keep=0`
    Then STDOUT should contain:
      """
      Nothing was deleted.
      """

    When I run `wp post list --post_type=revision --format=count`
    Then STDOUT should be:
      """
      {REVISIONS}
      """

    When I run `echo y | wp clean revisions --keep=0`
    Then STDOUT should contain:
      """
      Success: Deleted
      """

    When I run `wp post list --post_type=revision --post_parent={POST_ID} --format=count`
    Then STDOUT should be:
      """
      0
      """

  Scenario: A dry run deletes nothing and tells what would be
    When I run `wp post list --post_type=revision --post_parent={POST_ID} --orderby=ID --order=asc --format=ids`
    Then save STDOUT as {ALL}

    When I run `wp clean revisions {POST_ID} --keep=0 --dry-run --format=ids`
    Then STDOUT should be:
      """
      {ALL}
      """

    When I run `wp clean revisions --keep=0 --dry-run --format=json`
    Then STDOUT should be JSON containing:
      """
      [{"task":"revisions","deleted":0,"failed":0}]
      """

    When I run `wp post list --post_type=revision --post_parent={POST_ID} --orderby=ID --order=asc --format=ids`
    Then STDOUT should be:
      """
      {ALL}
      """

  Scenario: The limit of the site is the default one
    Given a wp-content/mu-plugins/revisions.php file:
      """
      <?php
      add_filter( 'wp_revisions_to_keep', static fn() => 3 );
      """

    When I run `wp clean revisions --yes`
    Then STDOUT should contain:
      """
      Success: Deleted
      """

    When I run `wp post list --post_type=revision --post_parent={POST_ID} --format=count`
    Then STDOUT should be:
      """
      3
      """

  Scenario: Only the revisions old enough are deleted, and autosaves are kept
    Given I run `wp eval '$ids = array_keys( wp_get_post_revisions( {POST_ID}, [ "order" => "ASC" ] ) ); global $wpdb; $wpdb->update( $wpdb->posts, [ "post_date" => "2020-01-01 00:00:00", "post_date_gmt" => "2020-01-01 00:00:00" ], [ "ID" => $ids[0] ] ); $wpdb->update( $wpdb->posts, [ "post_date" => "2020-01-02 00:00:00", "post_date_gmt" => "2020-01-02 00:00:00", "post_name" => "{POST_ID}-autosave-v1" ], [ "ID" => $ids[1] ] ); echo $ids[0];'`
    And save STDOUT as {OLD}

    When I run `wp clean revisions --older-than=1y --dry-run --format=ids`
    Then STDOUT should be:
      """
      {OLD}
      """

    When I run `wp clean revisions --before=2020-06-01 --include-autosaves --dry-run --format=count`
    Then STDOUT should be:
      """
      2
      """

    When I try `wp clean revisions --older-than=soon --dry-run`
    Then STDERR should contain:
      """
      Error: --older-than: "soon" is not a period
      """
    And the return code should be 1

  Scenario: Revisions of other post types and of other posts are left alone
    Given I run `wp post create --post_type=page --post_title=Page --post_content=v0 --post_status=publish --porcelain`
    And save STDOUT as {PAGE_ID}
    And I run `wp eval 'foreach ( range( 1, 3 ) as $version ) { wp_update_post( [ "ID" => {PAGE_ID}, "post_content" => "v" . $version ] ); }'`
    And I run `wp post list --post_type=revision --post_parent={POST_ID} --format=count`
    And save STDOUT as {REVISIONS}

    When I run `wp clean revisions --keep=0 --post-type=page --yes`
    Then STDOUT should contain:
      """
      Success: Deleted
      """

    When I run `wp post list --post_type=revision --post_parent={PAGE_ID} --format=count`
    Then STDOUT should be:
      """
      0
      """

    When I run `wp post list --post_type=revision --post_parent={POST_ID} --format=count`
    Then STDOUT should be:
      """
      {REVISIONS}
      """

  Scenario: Fast mode deletes the same revisions with direct queries, and their metadata
    Given I run `wp eval '$ids = array_keys( wp_get_post_revisions( {POST_ID}, [ "order" => "ASC" ] ) ); add_metadata( "post", $ids[0], "footnotes", "kept with the revision" ); echo $ids[0];'`
    And save STDOUT as {OLD}
    And I run `wp post list --post_type=revision --post_parent={POST_ID} --orderby=ID --order=desc --posts_per_page=2 --format=ids`
    And save STDOUT as {KEPT}

    When I run `wp clean revisions --keep=2 --fast --batch-size=2 --yes`
    Then STDOUT should contain:
      """
      with direct queries: WordPress hooks were not fired.
      """

    When I run `wp post list --post_type=revision --post_parent={POST_ID} --orderby=ID --order=desc --format=ids`
    Then STDOUT should be:
      """
      {KEPT}
      """

    When I run `wp eval 'global $wpdb; echo (int) $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->postmeta WHERE post_id = {OLD}" );'`
    Then STDOUT should be:
      """
      0
      """

  Scenario: The revisions of a post type that is not registered are left alone
    # Its plugin is off: WordPress would answer that such a post keeps no revision.
    Given I run `wp post create --post_title=Other --post_content=v0 --post_status=publish --porcelain`
    And save STDOUT as {OTHER_ID}
    And I run `wp eval 'foreach ( range( 1, 3 ) as $version ) { wp_update_post( [ "ID" => {OTHER_ID}, "post_content" => "v" . $version ] ); }'`
    # After the revisions are made: WordPress trims them itself when it saves one.
    And I run `wp config set WP_POST_REVISIONS 2 --raw`
    And I run `wp eval 'global $wpdb; $wpdb->update( $wpdb->posts, [ "post_type" => "ghost" ], [ "ID" => {POST_ID} ] ); clean_post_cache( {POST_ID} );'`
    And I run `wp post list --post_type=revision --post_parent={POST_ID} --format=count`
    And save STDOUT as {REVISIONS}

    When I run `wp clean revisions --yes`
    Then STDOUT should contain:
      """
      Success: Deleted
      """

    When I run `wp post list --post_type=revision --post_parent={OTHER_ID} --format=count`
    Then STDOUT should be:
      """
      2
      """

    When I run `wp post list --post_type=revision --post_parent={POST_ID} --format=count`
    Then STDOUT should be:
      """
      {REVISIONS}
      """

  Scenario: The revisions of a post type that keeps none are left alone, unless told otherwise
    # WordPress answers that such a post keeps no revision, and never deletes the ones it has.
    Given a wp-content/mu-plugins/book.php file:
      """
      <?php
      add_action(
          'init',
          static function () {
              // No revisions among what it supports.
              register_post_type( 'book', [ 'supports' => [ 'title', 'editor' ] ] );
          }
      );
      """
    And I run `wp post create --post_title=Other --post_content=v0 --post_status=publish --porcelain`
    And save STDOUT as {OTHER_ID}
    And I run `wp eval 'foreach ( range( 1, 3 ) as $version ) { wp_update_post( [ "ID" => {OTHER_ID}, "post_content" => "v" . $version ] ); }'`
    # After the revisions are made: WordPress trims them itself when it saves one.
    And I run `wp config set WP_POST_REVISIONS 2 --raw`
    And I run `wp eval 'global $wpdb; $wpdb->update( $wpdb->posts, [ "post_type" => "book" ], [ "ID" => {POST_ID} ] ); clean_post_cache( {POST_ID} );'`
    And I run `wp post list --post_type=revision --post_parent={POST_ID} --format=count`
    And save STDOUT as {REVISIONS}

    When I run `wp clean revisions --yes`
    Then STDOUT should contain:
      """
      Success: Deleted
      """

    When I run `wp post list --post_type=revision --post_parent={OTHER_ID} --format=count`
    Then STDOUT should be:
      """
      2
      """

    When I run `wp post list --post_type=revision --post_parent={POST_ID} --format=count`
    Then STDOUT should be:
      """
      {REVISIONS}
      """

    # Asked for by number, they are revisions like any other.
    When I run `wp clean revisions --post-type=book --keep=1 --yes`
    Then STDOUT should contain:
      """
      Success: Deleted
      """

    When I run `wp post list --post_type=revision --post_parent={POST_ID} --format=count`
    Then STDOUT should be:
      """
      1
      """

  Scenario: What can't be read is refused, not guessed
    Given I run `wp post list --post_type=revision --post_parent={POST_ID} --format=count`
    And save STDOUT as {REVISIONS}

    # `--keep $KEEP` in a script where `$KEEP` is not set: WP-CLI would drop the option with a
    # warning, and the limit of the site would apply instead.
    When I try `wp clean revisions --keep --yes`
    Then STDERR should contain:
      """
      Error: --keep must be a number, 0 or more.
      """
    And the return code should be 1

    When I try `wp clean revisions --keep=0 --post-type --yes`
    Then STDERR should contain:
      """
      Error: --post-type needs at least one value.
      """
    And the return code should be 1

    When I try `wp clean revisions --keep=0 --older-than --yes`
    Then STDERR should contain:
      """
      Error: --older-than: "" is not a period
      """
    And the return code should be 1

    When I try `wp clean revisions --keep=0 --before --yes`
    Then STDERR should contain:
      """
      Error: --before must be a date
      """
    And the return code should be 1

    # For PHP, 2024 is 20:24 today: every revision would be older.
    When I try `wp clean revisions --before=2024 --yes`
    Then STDERR should contain:
      """
      Error: --before must be a date
      """
    And the return code should be 1

    When I try `wp clean revisions --before= --yes`
    Then the return code should be 1

    # A variable that is not set in a script must not mean every post type.
    When I try `wp clean revisions --keep=0 --post-type= --yes`
    Then the return code should be 1

    When I try `wp clean revisions --keep=0 --post-type=, --yes`
    Then STDERR should contain:
      """
      Error: --post-type needs at least one value.
      """
    And the return code should be 1

    When I try `wp clean revisions {POST_ID},1 --keep=0 --yes`
    Then STDERR should contain:
      """
      Error: Post IDs are numbers separated by spaces, got "{POST_ID},1".
      """
    And the return code should be 1

    When I run `wp post list --post_type=revision --post_parent={POST_ID} --format=count`
    Then STDOUT should be:
      """
      {REVISIONS}
      """

  Scenario: Posts whose type is left alone don't make the site one that limits nothing
    # The site keeps two revisions. The only post that has some is of a type whose plugin is off.
    Given I run `wp config set WP_POST_REVISIONS 2 --raw`
    And I run `wp eval 'global $wpdb; $wpdb->update( $wpdb->posts, [ "post_type" => "gone" ], [ "ID" => {POST_ID} ] ); clean_post_cache( {POST_ID} );'`

    # Not "revisions are not limited on this site": a scheduled command would fail every night.
    When I run `wp clean revisions --yes`
    Then STDOUT should be:
      """
      Success: Nothing to clean.
      """

  Scenario: The revisions a site takes out of the ones WordPress trims are kept
    When I run `wp post list --post_type=revision --post_parent={POST_ID} --orderby=ID --order=asc --posts_per_page=1 --format=ids`
    Then save STDOUT as {PINNED}

    When I run `wp post list --post_type=revision --post_parent={POST_ID} --orderby=ID --order=desc --posts_per_page=1 --format=ids`
    Then save STDOUT as {LATEST}

    # The site keeps two revisions of each post, and the first one whatever their number.
    Given a wp-content/mu-plugins/revisions.php file:
      """
      <?php
      add_filter( 'wp_revisions_to_keep', static fn() => 2 );
      add_filter( 'wp_save_post_revision_revisions_before_deletion', static fn( $revisions ) => array_slice( $revisions, 1, null, true ) );
      """

    When I run `wp clean revisions --yes`
    Then STDOUT should contain:
      """
      Success: Deleted
      """

    When I run `wp post list --post_type=revision --post_parent={POST_ID} --orderby=ID --order=asc --posts_per_page=1 --format=ids`
    Then STDOUT should be:
      """
      {PINNED}
      """

    When I run `wp post list --post_type=revision --post_parent={POST_ID} --format=count`
    Then STDOUT should be:
      """
      3
      """

    # A number given to the command says which ones go, not the site.
    When I run `wp clean revisions --keep=1 --yes`
    Then STDOUT should be:
      """
      Success: Deleted 2 items.
      """

    When I run `wp post list --post_type=revision --post_parent={POST_ID} --format=ids`
    Then STDOUT should be:
      """
      {LATEST}
      """

  Scenario: A site that keeps no revisions has to be told to delete the ones it has
    # WordPress makes no revision there any more, and never deletes the ones made before.
    Given I run `wp config set WP_POST_REVISIONS 0 --raw`
    And I run `wp post list --post_type=revision --post_parent={POST_ID} --format=count`
    And save STDOUT as {REVISIONS}

    When I try `wp clean revisions --yes`
    Then STDERR should contain:
      """
      Error: The "revisions" task has nothing it can do. This site keeps no revisions (WP_POST_REVISIONS), and WordPress leaves alone the ones it has
      """
    And the return code should be 1

    When I run `wp post list --post_type=revision --post_parent={POST_ID} --format=count`
    Then STDOUT should be:
      """
      {REVISIONS}
      """

    When I run `wp clean revisions --keep=0 --yes`
    Then STDOUT should contain:
      """
      Success: Deleted
      """

    When I run `wp post list --post_type=revision --post_parent={POST_ID} --format=count`
    Then STDOUT should be:
      """
      0
      """
