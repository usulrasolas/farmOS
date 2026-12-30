<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Lists the breeds that can be set, and the days on which each step is due.
 */
class Breeds {

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Load the breeds.
   *
   * @return array
   *   Arrays with the days for "candle", "lockdown" and "hatch", keyed by breed
   *   name. The day the eggs are set is day 0. "early" is how many days before
   *   the hatch day to start watching.
   */
  public function load(): array {
    $breeds = [];
    foreach ($this->configFactory->get('farm_waterfowl.settings')->get('breeds') ?? [] as $breed) {
      $breeds[$breed['name']] = array_intersect_key($breed, array_flip(['candle', 'lockdown', 'hatch', 'early']));
    }
    return $breeds;
  }

}
