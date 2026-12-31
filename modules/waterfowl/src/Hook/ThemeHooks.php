<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Theme hook implementations for farm_waterfowl.
 */
class ThemeHooks {

  use StringTranslationTrait;

  /**
   * Implements hook_theme().
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'waterfowl_bars' => [
        'variables' => ['label' => '', 'bars' => [], 'start' => '', 'top' => '', 'end' => '', 'line' => ''],
      ],
    ];
  }

  /**
   * Implements hook_farm_dashboard_panes().
   */
  #[Hook('farm_dashboard_panes')]
  public function farmDashboardPanes(): array {
    return [
      'waterfowl_links' => [
        'block' => 'farm_waterfowl_links',
        'title' => $this->t('Waterfowl'),
        'region' => 'top',
        // Above the map, which has no weight.
        'weight' => -10,
      ],
    ];
  }

}
