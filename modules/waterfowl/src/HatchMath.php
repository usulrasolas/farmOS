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
   * How many eggs it takes to go by their hatch rate.
   */
  protected const int ENOUGH = 30;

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
   * Say how many of some eggs may hatch.
   *
   * With D of N eggs hatched before, p = (D + 1) ÷ (N + 2), which keeps a
   * perfect record from promising a perfect hatch. Of n eggs, np are expected.
   * The number that hatches differs from that by about √(np(1 − p)(1 + n/N)),
   * where n/N is for not knowing p exactly. The cautious number is twice that
   * lower. If eggs hatch independently, fewer than that hatch about once in 40
   * times. Eggs of one batch share an incubator, so it can be more often.
   *
   * @param int $eggs
   *   How many eggs are left.
   * @param int $hatched
   *   How many hatched before.
   * @param int $of
   *   Out of how many eggs.
   *
   * @return int[]|null
   *   The keys expected and cautious, or NULL if there were too few eggs before
   *   to go by.
   */
  public static function forecast(int $eggs, int $hatched, int $of): ?array {
    if ($of < self::ENOUGH) {
      return NULL;
    }
    $p = ($hatched + 1) / ($of + 2);
    $spread = sqrt($eggs * $p * (1 - $p) * (1 + $eggs / $of));
    return [
      'expected' => (int) round($eggs * $p),
      'cautious' => max(0, (int) floor($eggs * $p - 2 * $spread)),
    ];
  }

  /**
   * Say how many eggs to set for some young.
   *
   * It is the smallest n whose cautious number from forecast() is enough. So
   * the same eggs, once they are set, can be promised in that number.
   *
   * @param int $young
   *   How many young are wanted, at least 1.
   * @param int $hatched
   *   How many hatched before.
   * @param int $of
   *   Out of how many eggs.
   *
   * @return int|null
   *   The eggs, or NULL if there is too little to go by, or if even a hundred
   *   eggs for each one wouldn't do.
   */
  public static function needed(int $young, int $hatched, int $of): ?int {
    for ($eggs = $young; $eggs <= 100 * $young; $eggs++) {
      $forecast = self::forecast($eggs, $hatched, $of);
      if (!$forecast || $forecast['cautious'] >= $young) {
        return $forecast ? $eggs : NULL;
      }
    }
    return NULL;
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
