<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

/**
 * Decides when the daily counts differ enough to suggest a band check.
 */
class CountMath {

  /**
   * How many counts make the limit as small as it gets.
   */
  protected const int ENOUGH = 3;

  /**
   * Compare the daily counts with the records.
   *
   * With n counts, and a single count off by about σ, their average is off by
   * about σ ÷ √n. A check is suggested beyond twice that. From three counts on
   * the limit stays the same, because counts also tend to miss birds, and that
   * doesn't average out.
   *
   * @param int[] $differences
   *   Birds on record minus birds counted, for each count.
   * @param int $missing
   *   Birds on record that the last band check already didn't find.
   * @param int $error
   *   How many birds a single count is usually off by (σ).
   *
   * @return float|null
   *   How many birds the counts are short on average, or over if negative.
   *   NULL if that is within the limit or there are no counts.
   */
  public static function shortfall(array $differences, int $missing, int $error): ?float {
    if (!$differences) {
      return NULL;
    }
    $short = array_sum($differences) / count($differences) - $missing;
    $limit = 2 * $error / sqrt(min(count($differences), self::ENOUGH));
    return abs($short) > $limit ? $short : NULL;
  }

}
