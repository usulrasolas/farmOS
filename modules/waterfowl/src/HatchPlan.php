<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;

/**
 * Says how many eggs to set, and when, to have some young on a day.
 */
class HatchPlan {

  public function __construct(
    protected Breeds $breeds,
    protected EggBatches $eggBatches,
    protected TimeInterface $time,
  ) {}

  /**
   * Work back from the young that are wanted.
   *
   * It goes by the finished batches of the same breed, or by all of them if
   * there were too few, as promises before the hatch do.
   *
   * @param string $breed
   *   A breed from the settings.
   * @param int $number
   *   How many young are wanted.
   * @param string $day
   *   The day to have them on.
   *
   * @return array|null
   *   NULL if there is no such breed. Or an array with the keys:
   *   - eggs: How many to set, or NULL if there is too little to go by.
   *   - hatched, of: What that goes by.
   *   - same: Whether those were of the same breed.
   *   - set, candle, lockdown, hatch: The days to do that.
   *   - late: Whether the day to set them is over.
   *   - earliest: When eggs that are set today hatch.
   */
  public function read(string $breed, int $number, string $day): ?array {
    if (!$steps = $this->breeds->load()[$breed] ?? NULL) {
      return NULL;
    }
    $today = Holds::day($this->time->getCurrentTime());
    $set = HoldMath::addDays($day, -$steps['hatch']);
    $plan = [
      'eggs' => NULL,
      'hatched' => 0,
      'of' => 0,
      'same' => FALSE,
      'set' => $set,
      'candle' => HoldMath::addDays($set, $steps['candle']),
      'lockdown' => HoldMath::addDays($set, $steps['lockdown']),
      'hatch' => $day,
      'late' => $set < $today,
      'earliest' => HoldMath::addDays($today, $steps['hatch']),
    ];
    $all = $this->eggBatches->finished();
    $same = array_filter($all, fn (array $batch) => $batch['batch']->get('egg_breed')->entity?->label() === $breed);
    foreach ([[$same, TRUE], [$all, FALSE]] as [$batches, $is_same]) {
      $hatched = (int) array_sum(array_column($batches, 'hatched'));
      $of = (int) array_sum(array_column($batches, 'eggs'));
      if (HatchMath::forecast(1, $hatched, $of)) {
        return ['eggs' => HatchMath::needed($number, $hatched, $of), 'hatched' => $hatched, 'of' => $of, 'same' => $is_same] + $plan;
      }
    }
    return $plan;
  }

}
