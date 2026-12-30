<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

/**
 * Puts the eggs and the hatches of each pair or trio in one row.
 */
class PairReport {

  public function __construct(
    protected FlockReports $reports,
    protected FlockList $flockList,
    protected EggBatches $eggBatches,
  ) {}

  /**
   * Add up a calendar year for each flock that is inside another one.
   *
   * Eggs count in the year they were gathered, and a batch in the year it was
   * set. A batch counts once its hatch was entered.
   *
   * @return array
   *   Arrays keyed by flock ID, with the keys name, eggs, days (that have an
   *   entry), set, hatched and rates (from HatchMath::rates()).
   */
  public function season(int $year): array {
    $pairs = [];
    foreach ($this->flockList->load() as ['members' => $members]) {
      foreach ($members as $member) {
        $pairs[(int) $member->id()] = ['name' => (string) $member->label(), 'eggs' => 0, 'days' => 0, 'batches' => []];
      }
    }
    foreach ($this->reports->eggs((int) strtotime("$year-01-01 00:00"), (int) strtotime("$year-12-31 23:59:59")) as $flock) {
      foreach (array_intersect_key($flock['nests'], $pairs) as $id => $nest) {
        $pairs[$id]['eggs'] = (int) array_sum($nest['days']);
        $pairs[$id]['days'] = count($nest['days']);
      }
    }
    foreach ($this->eggBatches->finished() as $batch) {
      $id = (int) $batch['batch']->get('parent')->target_id;
      if (isset($pairs[$id]) && $batch['set_on'] !== NULL && (int) date('Y', $batch['set_on']) === $year) {
        $pairs[$id]['batches'][] = $batch;
      }
    }
    return array_map(fn (array $pair) => [
      'name' => $pair['name'],
      'eggs' => $pair['eggs'],
      'days' => $pair['days'],
      'set' => (int) array_sum(array_column($pair['batches'], 'eggs')),
      'hatched' => (int) array_sum(array_column($pair['batches'], 'hatched')),
      'rates' => HatchMath::rates($pair['batches']),
    ], $pairs);
  }

}
