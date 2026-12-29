<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

/**
 * Thrown when a round can't be saved because of what it contains.
 *
 * The message is plain text for the user, so escape it before using it in HTML.
 * Sending the same round again fails again. The user has to change it first.
 */
class InvalidRoundException extends \InvalidArgumentException {}
