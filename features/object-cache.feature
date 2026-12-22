Feature: Leave a persistent object cache in a state that matches the database

  Background:
    Given a WP installation
    # A persistent object cache, as small as it gets: what Redis or Memcached
    # is to a site, in a file. As in real drop-ins, `cache` is the copy of the
    # process, and there is no flush_runtime().
    And a wp-content/object-cache.php file:
      """
      <?php
      function wp_cache_init() {
          $GLOBALS['wp_object_cache'] = new WP_Object_Cache();
      }
      function wp_cache_add( $key, $data, $group = '', $expire = 0 ) {
          return false === $GLOBALS['wp_object_cache']->get( $key, $group ) && $GLOBALS['wp_object_cache']->set( $key, $data, $group );
      }
      function wp_cache_set( $key, $data, $group = '', $expire = 0 ) {
          return $GLOBALS['wp_object_cache']->set( $key, $data, $group );
      }
      function wp_cache_replace( $key, $data, $group = '', $expire = 0 ) {
          return false !== $GLOBALS['wp_object_cache']->get( $key, $group ) && $GLOBALS['wp_object_cache']->set( $key, $data, $group );
      }
      function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
          $value = $GLOBALS['wp_object_cache']->get( $key, $group );
          $found = false !== $value;
          return $value;
      }
      function wp_cache_delete( $key, $group = '' ) {
          return $GLOBALS['wp_object_cache']->delete( $key, $group );
      }
      function wp_cache_flush() {
          return $GLOBALS['wp_object_cache']->flush();
      }
      function wp_cache_incr( $key, $offset = 1, $group = '' ) {
          return false;
      }
      function wp_cache_decr( $key, $offset = 1, $group = '' ) {
          return false;
      }
      function wp_cache_close() {
          return true;
      }
      function wp_cache_add_global_groups( $groups ) {}
      function wp_cache_add_non_persistent_groups( $groups ) {}
      function wp_cache_switch_to_blog( $blog_id ) {}

      class WP_Object_Cache {
          public $cache = [];

          private function file() {
              return WP_CONTENT_DIR . '/object-cache.json';
          }

          private function read() {
              return is_file( $this->file() ) ? unserialize( file_get_contents( $this->file() ) ) : [];
          }

          private function id( $key, $group ) {
              return ( $group ?: 'default' ) . ':' . $key;
          }

          public function get( $key, $group ) {
              $id = $this->id( $key, $group );
              if ( ! array_key_exists( $id, $this->cache ) ) {
                  $stored = $this->read();
                  if ( ! array_key_exists( $id, $stored ) ) {
                      return false;
                  }
                  $this->cache[ $id ] = $stored[ $id ];
              }
              return is_object( $this->cache[ $id ] ) ? clone $this->cache[ $id ] : $this->cache[ $id ];
          }

          public function set( $key, $data, $group ) {
              $id                 = $this->id( $key, $group );
              $this->cache[ $id ] = is_object( $data ) ? clone $data : $data;
              file_put_contents( $this->file(), serialize( [ $id => $this->cache[ $id ] ] + $this->read() ) );
              return true;
          }

          public function delete( $key, $group ) {
              $id = $this->id( $key, $group );
              unset( $this->cache[ $id ] );
              $stored = $this->read();
              unset( $stored[ $id ] );
              file_put_contents( $this->file(), serialize( $stored ) );
              return true;
          }

          public function flush() {
              $this->cache = [];
              file_put_contents( $this->file(), serialize( [] ) );
              return true;
          }
      }
      """
    And I run `wp post create --post_title=Hello --post_content=v0 --post_status=publish --porcelain`
    And save STDOUT as {POST_ID}
    And I run `wp eval 'foreach ( range( 1, 5 ) as $version ) { wp_update_post( [ "ID" => {POST_ID}, "post_content" => "v" . $version ] ); }'`
    And I run `wp post list --post_type=revision --post_parent={POST_ID} --orderby=ID --order=asc --posts_per_page=1 --format=ids`
    And save STDOUT as {REVISION}
    # What the site keeps in its cache: the revision about to be deleted, and something of its own.
    And I run `wp eval 'add_metadata( "post", {REVISION}, "footnotes", "cached" ); get_post( {REVISION} ); get_post_meta( {REVISION} ); wp_cache_set( "canary", "alive", "my-plugin" );'`

  Scenario: The cache is persistent
    When I run `wp eval 'echo wp_using_ext_object_cache() ? "external" : "internal", " ", wp_cache_get( "canary", "my-plugin" ), " ", wp_cache_get( {REVISION}, "posts" )->ID;'`
    Then STDOUT should be:
      """
      external alive {REVISION}
      """

  Scenario: Deleting with WordPress functions never flushes the cache
    When I run `wp clean revisions --keep=1 --batch-size=2 --yes`
    Then STDOUT should contain:
      """
      Success: Deleted
      """

    When I run `wp eval 'var_export( [ wp_cache_get( "canary", "my-plugin" ), wp_cache_get( {REVISION}, "posts" ), get_post( {REVISION} ) ] );'`
    Then STDOUT should contain:
      """
      0 => 'alive',
      """
    And STDOUT should contain:
      """
      1 => false,
      """
    And STDOUT should contain:
      """
      2 => NULL,
      """

  Scenario: Fast mode removes what it deleted from the cache, and nothing else
    When I run `wp clean revisions --keep=1 --batch-size=2 --fast --yes`
    Then STDOUT should contain:
      """
      with direct queries
      """

    When I run `wp eval 'var_export( [ wp_cache_get( "canary", "my-plugin" ), wp_cache_get( {REVISION}, "posts" ), wp_cache_get( {REVISION}, "post_meta" ), get_post( {REVISION} ) ] );'`
    Then STDOUT should contain:
      """
      0 => 'alive',
      """
    And STDOUT should contain:
      """
      1 => false,
      """
    And STDOUT should contain:
      """
      2 => false,
      """
    And STDOUT should contain:
      """
      3 => NULL,
      """

  Scenario: The names of the transients deleted with WordPress functions are not left in the cache
    # What a site wrote in its database before it had a persistent cache.
    Given I run `wp eval 'global $wpdb; foreach ( range( 1, 5 ) as $number ) { $wpdb->insert( $wpdb->options, [ "option_name" => "_transient_timeout_clean_" . $number, "option_value" => "1", "autoload" => "off" ] ); $wpdb->insert( $wpdb->options, [ "option_name" => "_transient_clean_" . $number, "option_value" => "gone", "autoload" => "off" ] ); }'`

    When I try `wp clean transients --batch-size=2 --yes`
    Then STDOUT should be:
      """
      Success: Deleted 5 items.
      """

    # WordPress keeps the name of every option it deletes among the ones known not to exist: a
    # million names, sent again to the cache on each deletion.
    When I run `wp eval '$notoptions = wp_cache_get( "notoptions", "options" ); echo count( array_filter( array_keys( is_array( $notoptions ) ? $notoptions : [] ), static fn( $name ) => str_contains( $name, "clean_" ) ) ), " ", wp_cache_get( "canary", "my-plugin" );'`
    Then STDOUT should be:
      """
      0 alive
      """

  Scenario: Fast mode leaves the options loaded with every request in the cache, unless one of them is deleted
    # What a site wrote in its database before it had a persistent cache: expired transients, and one without expiration.
    Given I run `wp eval 'global $wpdb; foreach ( range( 1, 3 ) as $number ) { $wpdb->insert( $wpdb->options, [ "option_name" => "_transient_timeout_clean_" . $number, "option_value" => "1", "autoload" => "off" ] ); $wpdb->insert( $wpdb->options, [ "option_name" => "_transient_clean_" . $number, "option_value" => "gone", "autoload" => "off" ] ); } $wpdb->insert( $wpdb->options, [ "option_name" => "_transient_clean_forever", "option_value" => "stays", "autoload" => "yes" ] );'`
    # A mark in the cache entry of these options: gone when the entry is dropped and read from the database again.
    And I run `wp eval 'wp_cache_delete( "alloptions", "options" ); $alloptions = wp_load_alloptions(); $alloptions["clean_mark"] = "kept"; wp_cache_set( "alloptions", $alloptions, "options" ); echo $alloptions["_transient_clean_forever"];'`
    Then STDOUT should be:
      """
      stays
      """

    # An expired transient is not one of them: every request of the site would read them all again after each batch, for nothing.
    When I try `wp clean transients --batch-size=2 --fast --yes`
    Then STDOUT should be:
      """
      Success: Deleted 3 items with direct queries: WordPress hooks were not fired.
      """

    When I run `wp eval '$alloptions = wp_cache_get( "alloptions", "options" ); echo $alloptions["clean_mark"] ?? "dropped";'`
    Then STDOUT should be:
      """
      kept
      """

    # A transient without expiration is: left in the entry, it would outlive its row.
    When I try `wp clean transients --all --fast --yes`
    Then STDOUT should contain:
      """
      with direct queries
      """

    When I run `wp eval '$alloptions = wp_cache_get( "alloptions", "options" ); echo $alloptions["clean_mark"] ?? "dropped", " ", var_export( get_option( "_transient_clean_forever" ), true );'`
    Then STDOUT should be:
      """
      dropped false
      """

  Scenario: Transients are out of reach with a persistent cache, and the command says so
    When I try `wp clean transients --dry-run`
    Then STDERR should contain:
      """
      Warning: This site has a persistent object cache: its transients are stored there, out of reach.
      """
    And the return code should be 0

  Scenario: Asking the site what each post keeps leaves no post in its cache
    # What a number given to the command finds, which asks the site nothing.
    Given I run `wp clean revisions --keep=2 --dry-run --format=count`
    And save STDOUT as {BEYOND_TWO}
    And I run `wp clean revisions --keep=1 --dry-run --format=count`
    And save STDOUT as {BEYOND_ONE}

    # The site keeps two revisions per post, and the post is not in its cache: nothing read it lately.
    And I run `wp config set WP_POST_REVISIONS 2 --raw`
    And I run `wp eval 'wp_cache_delete( {POST_ID}, "posts" );'`
    And I run `wp eval '$ids = array_filter( array_keys( unserialize( file_get_contents( WP_CONTENT_DIR . "/object-cache.json" ) ) ), static fn( $id ) => str_starts_with( $id, "posts:" ) ); sort( $ids ); echo implode( " ", $ids );'`
    And save STDOUT as {CACHED}

    # get_post() would write every post that has revisions there, with its content.
    When I run `wp clean status revisions --format=count`
    Then STDOUT should be:
      """
      {BEYOND_TWO}
      """

    When I run `wp eval '$ids = array_filter( array_keys( unserialize( file_get_contents( WP_CONTENT_DIR . "/object-cache.json" ) ) ), static fn( $id ) => str_starts_with( $id, "posts:" ) ); sort( $ids ); echo implode( " ", $ids );'`
    Then STDOUT should be:
      """
      {CACHED}
      """

    # A callback that answers for each post is shown the post, read from the database.
    Given a wp-content/mu-plugins/revisions.php file:
      """
      <?php
      add_filter( 'wp_revisions_to_keep', static fn( $number, $post ) => 'Hello' === $post->post_title && get_post( $post ) === $post ? 1 : $number, 10, 2 );
      """

    When I run `wp clean revisions --dry-run --format=count`
    Then STDOUT should be:
      """
      {BEYOND_ONE}
      """

    When I run `wp eval '$ids = array_filter( array_keys( unserialize( file_get_contents( WP_CONTENT_DIR . "/object-cache.json" ) ) ), static fn( $id ) => str_starts_with( $id, "posts:" ) ); sort( $ids ); echo implode( " ", $ids );'`
    Then STDOUT should be:
      """
      {CACHED}
      """
