<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

/**
 * Works out how many deaths are more than chance.
 *
 * If birds die independently and λ die in a week on average, the number X that
 * dies in a week follows the Poisson distribution, P(X = i) = e^−λ × λ^i ÷ i!.
 */
final class LossMath {

  /**
   * How seldom chance may give a warning.
   */
  protected const float CHANCE = 0.01;

  /**
   * Get the number of deaths from which on they are unusual.
   *
   * It is the smallest k with P(X ≥ k) = 1 − Σ P(X = i) for i < k under 1 in
   * 100, and at least 2, because one death says nothing.
   *
   * @param float $usual
   *   How many deaths are usual in the same time, λ.
   */
  public static function limit(float $usual): int {
    if ($usual <= 0) {
      return 2;
    }
    // Logarithms, because e^−λ is too small for a computer from λ = 746 on.
    $log = -$usual;
    $below = exp($log);
    $limit = 1;
    while (1 - $below >= self::CHANCE) {
      $log += log($usual / $limit);
      $below += exp($log);
      $limit++;
    }
    return max(2, $limit);
  }

}
