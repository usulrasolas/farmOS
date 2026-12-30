<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Theme hook implementations for farm_waterfowl.
 */
class ThemeHooks {

  /**
   * Implements hook_theme().
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'waterfowl_bars' => [
        'variables' => ['label' => '', 'bars' => [], 'start' => '', 'top' => '', 'end' => ''],
      ],
    ];
  }

}
