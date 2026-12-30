<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Finds what something costs on the price list in the settings.
 */
class PriceList {

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Get what a price can be for.
   */
  public static function kinds(): array {
    return [
      'table_eggs' => new TranslatableMarkup('Table eggs'),
      'hatching_eggs' => new TranslatableMarkup('Hatching eggs'),
      'young' => new TranslatableMarkup('Ducklings and goslings'),
      'birds' => new TranslatableMarkup('Adult stock'),
    ];
  }

  /**
   * Find the price that fits best.
   *
   * One for the breed goes before one for any breed. Among those, the one for
   * the oldest age that the birds have reached counts.
   *
   * @return array|null
   *   The price, and for how many that is, or NULL if there is none.
   */
  public function find(string $kind, string $breed = '', int $weeks = 0): ?array {
    $best = NULL;
    foreach ($this->configFactory->get('farm_waterfowl.settings')->get('prices') ?? [] as $price) {
      if ($price['kind'] !== $kind || $price['weeks'] > $weeks || !in_array($price['breed'], ['', $breed], TRUE)) {
        continue;
      }
      $rank = [$price['breed'] !== '', $price['weeks']];
      if (!$best || $rank > $best['rank']) {
        $best = ['rank' => $rank, 'price' => [(float) $price['price'], (int) $price['per']]];
      }
    }
    return $best['price'] ?? NULL;
  }

}
