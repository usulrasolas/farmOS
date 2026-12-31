<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

/**
 * Works out the moon and the length of the day.
 */
final class Sky {

  /**
   * A new moon on January 6, 2000 at 18:14 UTC, and the mean days to the next.
   */
  protected const int NEW_MOON = 947182440;
  protected const float MONTH = 29.530588853;

  /**
   * The four quarters of the moon's round, each centered on its name.
   */
  public const array PHASES = ['new', 'waxing', 'full', 'waning'];

  /**
   * How many raids it takes to compare the phases: 5 in each by chance.
   */
  public const int ENOUGH = 20;

  /**
   * Chance passes this once in 20 times (chi-square, 3 degrees of freedom).
   */
  public const float UNEVEN = 7.81;

  /**
   * Get how far the moon is in its round, from 0 (new) by 0.5 (full) to 1.
   *
   * It goes by the mean moon. The real one is up to 14 hours early or late.
   */
  public static function moon(int $timestamp): float {
    $rounds = ($timestamp - self::NEW_MOON) / 86400 / self::MONTH;
    return $rounds - floor($rounds);
  }

  /**
   * Get the phase of the moon.
   */
  public static function phase(int $timestamp): string {
    return self::PHASES[(int) round(4 * self::moon($timestamp)) % 4];
  }

  /**
   * Get how much of the moon is lit, from 0 to 1.
   */
  public static function lit(int $timestamp): float {
    return (1 - cos(2 * M_PI * self::moon($timestamp))) / 2;
  }

  /**
   * Get the hours from sunrise to sunset on a day.
   */
  public static function hours(string $day, float $latitude, float $longitude): float {
    ['sunrise' => $rise, 'sunset' => $set] = date_sun_info((int) strtotime("$day 12:00"), $latitude, $longitude);
    // TRUE is for a sun that stays up all day, and FALSE for one that is down.
    return is_int($rise) && is_int($set) ? ($set - $rise) / 3600 : ($rise ? 24.0 : 0.0);
  }

  /**
   * Compare the raids in each phase with an even spread.
   *
   * With n raids, chance alone gives E = n ÷ 4 in each phase. This is
   * χ² = Σ (O − E)² ÷ E for the numbers O that there were.
   *
   * @return float|null
   *   NULL if there are too few raids to say anything.
   */
  public static function uneven(array $raids): ?float {
    $all = array_sum($raids);
    if ($all < self::ENOUGH) {
      return NULL;
    }
    $even = $all / count($raids);
    return (float) array_sum(array_map(fn (int $number) => ($number - $even) ** 2 / $even, $raids));
  }

}
