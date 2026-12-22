<?php

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

// WP-CLI's namespaced helpers (`WP_CLI\Utils\*`) are not autoloadable.
require_once dirname( __DIR__ ) . '/vendor/wp-cli/wp-cli/php/utils.php';

// WordPress is not loaded: the walks query an SQLite database in memory
// through a stand-in for `wpdb`.
require_once __DIR__ . '/Fake/wpdb.php';

// Messages are captured instead of printed, tests can read them back.
WP_CLI::set_logger( new WP_CLI\Loggers\Execution() );
