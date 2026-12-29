<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;
use Drupal\log\Entity\LogInterface;

/**
 * Simulates a failure while a round is being saved.
 */
class FailHooks {

  public function __construct(
    protected StateInterface $state,
  ) {}

  /**
   * Implements hook_ENTITY_TYPE_presave().
   */
  #[Hook('log_presave')]
  public function logPresave(LogInterface $log): void {
    if ($log->bundle() === 'observation' && $this->state->get('farm_waterfowl_test.fail')) {
      throw new \RuntimeException('Simulated failure.');
    }
  }

}
