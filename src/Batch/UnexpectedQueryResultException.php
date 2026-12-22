<?php

namespace n5s\WpCliClean\Batch;

use RuntimeException;

/**
 * A walk asked for IDs above its cursor and got something else
 *
 * Not part of what the package promises: to who catches it, a
 * `RuntimeException` like any other that stops the command.
 *
 * @internal
 */
final class UnexpectedQueryResultException extends RuntimeException {
}
