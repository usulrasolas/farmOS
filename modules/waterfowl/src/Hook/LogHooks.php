<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Hook;

use Drupal\Component\Utility\Unicode;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\farm_waterfowl\RoundNames;
use Drupal\log\Entity\LogInterface;

/**
 * Hook implementations for saving logs.
 */
class LogHooks {

  /**
   * Implements hook_ENTITY_TYPE_presave() for logs.
   *
   * The name of a round's log has its number in it. When the number is changed
   * on any page, the name changes with it.
   */
  #[Hook('log_presave')]
  public function logPresave(LogInterface $log): void {
    if (!$log->isNew() && ($name = RoundNames::current($log)) !== NULL) {
      $log->set('name', Unicode::truncate($name, 255, FALSE, TRUE));
    }
  }

}
