<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

/**
 * Splits a period into days, and works out averages over days with an entry.
 *
 * A day without an entry is unknown and not zero. With x(d) the amount that was
 * recorded on day d, and R the days that have an entry, the average is the sum
 * of x(d) over R, divided by the number of days in R.
 */
final class ReportMath {

  /**
   * The periods to choose from, and how many days each bar covers.
   */
  public const array PERIODS = ['week', 'month', 'quarter', 'year'];

  /**
   * Split a period that ends today into the days of each bar.
   *
   * @param string $period
   *   One of the periods.
   * @param string $today
   *   Today, such as 2027-01-02.
   *
   * @return array
   *   Lists of days, oldest first. There are 7 or 30 of one day, 13 of a week,
   *   or 12 of a calendar month, where the last one ends today.
   */
  public static function bars(string $period, string $today): array {
    if ($period === 'year') {
      $first = new \DateTimeImmutable(substr($today, 0, 7) . '-01 UTC');
      $starts = array_map(fn (int $back) => $first->modify("-$back months")->format('Y-m-d'), range(11, 0));
    }
    else {
      [$number, $length] = ['week' => [7, 1], 'month' => [30, 1], 'quarter' => [13, 7]][$period];
      $starts = array_map(fn (int $back) => HoldMath::addDays($today, 1 - $back * $length), range($number, 1));
    }
    $bars = [];
    foreach ($starts as $i => $start) {
      $next = $starts[$i + 1] ?? HoldMath::addDays($today, 1);
      $days = [];
      for ($day = $start; $day < $next; $day = HoldMath::addDays($day, 1)) {
        $days[] = $day;
      }
      $bars[] = $days;
    }
    return $bars;
  }

  /**
   * Get the average of the days that have an entry.
   *
   * @param array $amounts
   *   Amounts keyed by day, without the days that have no entry.
   * @param string[]|null $days
   *   The days to look at, or NULL for all of them.
   *
   * @return float|null
   *   The average, or NULL if no day has an entry.
   */
  public static function perDay(array $amounts, ?array $days = NULL): ?float {
    if ($days !== NULL) {
      $amounts = array_intersect_key($amounts, array_flip($days));
    }
    return $amounts ? array_sum($amounts) / count($amounts) : NULL;
  }

  /**
   * Write a number with at most one decimal.
   */
  public static function format(float $number): string {
    return preg_replace('/\.0$/', '', number_format($number, 1));
  }

}
