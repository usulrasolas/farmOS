<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

/**
 * Decides when the eggs of a flock dropped enough to say so.
 */
final class EggMath {

  /**
   * How many entries are about now, and in how many days they have to be.
   */
  public const int RECENT = 3;
  protected const int RECENT_DAYS = 5;

  /**
   * How many days before those are compared, and how many need an entry.
   */
  public const int BEFORE_DAYS = 14;
  protected const int ENOUGH = 7;

  /**
   * Compare the last entries with the two weeks before them.
   *
   * With m the average of the n entries before and s their standard deviation,
   * an average of 3 entries differs from m by about s√(1/3 + 1/n) when nothing
   * changed. A drop is only named beyond twice that, and from one egg a day on.
   * Chance alone gets there about once in 40 times.
   *
   * @param array $eggs
   *   Eggs keyed by day, without the days that have no entry.
   * @param string $today
   *   Today, which isn't over and so doesn't count.
   *
   * @return array|null
   *   The averages as "recent" and "before", or NULL if there is no drop or if
   *   there are too few entries to tell.
   */
  public static function drop(array $eggs, string $today): ?array {
    $eggs = array_filter($eggs, fn (string $day) => $day < $today, ARRAY_FILTER_USE_KEY);
    krsort($eggs);
    $recent = array_slice($eggs, 0, self::RECENT, TRUE);
    $first = array_key_last($recent);
    if (count($recent) < self::RECENT || $first < HoldMath::addDays($today, -self::RECENT_DAYS)) {
      return NULL;
    }
    $since = HoldMath::addDays($first, -self::BEFORE_DAYS);
    $before = array_filter($eggs, fn (string $day) => $day < $first && $day >= $since, ARRAY_FILTER_USE_KEY);
    $n = count($before);
    if ($n < self::ENOUGH) {
      return NULL;
    }
    $m = array_sum($before) / $n;
    $s = sqrt(array_sum(array_map(fn (float|int $number) => ($number - $m) ** 2, $before)) / ($n - 1));
    $now = array_sum($recent) / self::RECENT;
    return $m - $now >= 1 && $now < $m - 2 * $s * sqrt(1 / self::RECENT + 1 / $n)
      ? ['recent' => $now, 'before' => $m]
      : NULL;
  }

}
