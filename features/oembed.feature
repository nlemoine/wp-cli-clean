Feature: Delete the oEmbed responses WordPress caches

  Background:
    Given a WP installation
    And I run `wp eval '$hash = md5( "https://example.com/video" ); add_post_meta( 1, "_oembed_" . $hash, "<iframe></iframe>" ); add_post_meta( 1, "_oembed_time_" . $hash, time() ); add_post_meta( 1, "_oembed_settings", "not a cache" ); wp_insert_post( [ "post_type" => "oembed_cache", "post_status" => "publish", "post_name" => $hash, "post_content" => "<iframe></iframe>" ] ); set_transient( "oembed_" . $hash, "<iframe></iframe>", 3600 ); set_transient( "oembed_settings", "not a cache", 3600 );'`

  Scenario: The three caches are deleted, what only looks like a cache is not
    When I run `wp clean oembed --dry-run`
    Then STDOUT should be a table containing rows:
      | task              | found | deleted | failed |
      | oembed:postmeta   | 2     | 0       | 0      |
      | oembed:posts      | 1     | 0       | 0      |
      | oembed:transients | 1     | 0       | 0      |

    When I run `wp clean oembed --yes`
    Then STDOUT should contain:
      """
      Success: Deleted 4 items.
      """

    When I run `wp eval 'echo get_post_meta( 1, "_oembed_settings", true ), " / ", get_transient( "oembed_settings" ), " / ", count( get_posts( [ "post_type" => "oembed_cache", "post_status" => "any" ] ) ), " / ", (int) get_option( "_transient_timeout_oembed_" . md5( "https://example.com/video" ) );'`
    Then STDOUT should be:
      """
      not a cache / not a cache / 0 / 0
      """

  Scenario: Any name starting like a cache is one when asked for, as for WordPress
    When I run `wp clean oembed --loose --fast --yes`
    Then STDOUT should contain:
      """
      Success: Deleted 6 items with direct queries: WordPress hooks were not fired.
      """

    When I run `wp eval 'var_export( [ get_post_meta( 1, "_oembed_settings", true ), get_transient( "oembed_settings" ) ] );'`
    Then STDOUT should contain:
      """
      0 => '',
      """
    And STDOUT should contain:
      """
      1 => false,
      """
