<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

/**
 * Works out how much feed is left, and how long it lasts.
 */
final class StockMath {

  /**
   * Work out what is left of a feed.
   *
   * With S fed on the R days that have an entry, out of E days, a day without
   * an entry is taken to be like the others. So S · E ÷ R was fed, and what is
   * left lasts for (had − S · E ÷ R) ÷ (S ÷ R) days.
   *
   * @param float $had
   *   What there was at the start, and what was bought since then.
   * @param array $fed
   *   Amounts by day since the start, without the days that have no entry for
   *   any feed. A day on which only something else was fed is zero.
   * @param string $start
   *   The first day.
   * @param string $today
   *   Today, which counts only if it has an entry.
   *
   * @return array
   *   The keys left and days. The days are NULL if none of it was fed.
   */
  public static function feed(float $had, array $fed, string $start, string $today): array {
    $sum = (float) array_sum($fed);
    if ($sum <= 0) {
      return ['left' => max(0.0, $had), 'days' => NULL];
    }
    $elapsed = isset($fed[$today]) ? 1 : 0;
    for ($day = $start; $day < $today; $day = HoldMath::addDays($day, 1)) {
      $elapsed++;
    }
    $per_day = $sum / count($fed);
    $left = max(0.0, $had - $per_day * max($elapsed, count($fed)));
    return ['left' => $left, 'days' => $left / $per_day];
  }

}
