<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

/**
 * Works out the days on which something is under hold after a medicine.
 *
 * Days are calendar days, written as Y-m-d, so that they sort as text. With L
 * the day of the last dose and W the days to wait, the hold ends with day L + W
 * and the first free day is L + W + 1.
 *
 * That is never too short. A dose at any time of day L is over W × 24 hours
 * later, at the same time of day L + W. The first free day starts after that,
 * by at most 24 hours.
 */
class HoldMath {

  /**
   * Get the last day of a hold.
   *
   * @param string|null $last
   *   The day of the last dose, or NULL if it isn't known.
   * @param int|null $days
   *   The days to wait, or NULL if they aren't known.
   * @param string|null $cleared
   *   The day on which the user cleared the hold, or NULL.
   *
   * @return string|null
   *   The last day, or NULL if the hold has no end yet.
   */
  public static function until(?string $last, ?int $days, ?string $cleared = NULL): ?string {
    $until = $last === NULL || $days === NULL ? NULL : self::addDays($last, $days);
    if ($cleared !== NULL) {
      $before = self::addDays($cleared, -1);
      return $until === NULL ? $before : min($until, $before);
    }
    return $until;
  }

  /**
   * Get the later of two last days, where NULL is a hold without an end.
   */
  public static function later(?string $a, ?string $b): ?string {
    return $a === NULL || $b === NULL ? NULL : max($a, $b);
  }

  /**
   * Check whether the days from $from to $to have a day of the hold in them.
   *
   * A hold runs from $start to $until. It is empty if it ends before it starts.
   */
  public static function overlaps(string $from, string $to, string $start, ?string $until): bool {
    return $start <= $to && ($until === NULL || ($from <= $until && $start <= $until));
  }

  /**
   * Add calendar days to a day. UTC has no clock changes that could move it.
   */
  public static function addDays(string $day, int $days): string {
    return (new \DateTimeImmutable("$day UTC"))->modify(sprintf('%+d days', $days))->format('Y-m-d');
  }

}
