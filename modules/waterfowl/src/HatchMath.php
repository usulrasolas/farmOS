<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

/**
 * Works out hatch rates.
 *
 * With S eggs set, C clear eggs removed at candling and D young hatched,
 * fertility is (S - C) / S, hatch of fertile is D / (S - C), and hatch of set
 * is D / S.
 *
 * S - C cancels, so fertility times hatch of fertile is hatch of set.
 */
final class HatchMath {

  /**
   * Work out the rates of some batches taken together.
   *
   * The counts are added up before dividing. That weights every egg equally,
   * where an average of percentages would weight every batch equally.
   *
   * A batch that was never candled has an unknown number of clear eggs. It
   * counts towards hatch of set only, so the product rule above holds for a
   * total when all its batches were candled.
   *
   * @param array $batches
   *   Arrays with the keys "eggs", "clear" (NULL if never candled) and
   *   "hatched".
   *
   * @return array
   *   Fractions from 0 to 1 with the keys "fertility", "of_fertile" and
   *   "of_set". Each is NULL if it can't be known.
   */
  public static function rates(array $batches): array {
    $candled = array_filter($batches, fn (array $batch) => $batch['clear'] !== NULL);
    $candled_eggs = array_sum(array_column($candled, 'eggs'));
    $fertile = $candled_eggs - array_sum(array_column($candled, 'clear'));
    return [
      'fertility' => self::ratio($fertile, $candled_eggs),
      'of_fertile' => self::ratio(array_sum(array_column($candled, 'hatched')), $fertile),
      'of_set' => self::ratio(array_sum(array_column($batches, 'hatched')), array_sum(array_column($batches, 'eggs'))),
    ];
  }

  /**
   * Show a fraction as a percentage.
   */
  public static function percent(?float $fraction): string {
    return $fraction === NULL ? '–' : number_format(100 * $fraction, 1) . '%';
  }

  /**
   * Divide, or return NULL when there is nothing to divide by.
   */
  private static function ratio(int $part, int $whole): ?float {
    return $whole > 0 ? $part / $whole : NULL;
  }

}
