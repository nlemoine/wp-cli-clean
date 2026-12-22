<?php

namespace n5s\WpCliClean;

use RuntimeException;

/**
 * A task has nothing it can do on this site, and says why
 *
 * Thrown while the items are walked or counted. The command warns and goes
 * on with the next task. It fails with the message when no task is left
 * that did something: a command that had no effect is not a success.
 */
final class SkippedException extends RuntimeException {
}
