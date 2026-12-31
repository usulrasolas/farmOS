<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_group\GroupMembershipInterface;
use Drupal\log\Entity\LogInterface;

/**
 * Adds up what was recorded, for the reports.
 *
 * Nothing here is stored. It all comes from the logs, so correcting a log
 * corrects the report. The amounts are found by their quantity labels.
 */
class FlockReports {

  /**
   * The outermost flock of each asset that was looked up.
   */
  protected array $outermost = [];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected GroupMembershipInterface $groupMembership,
    protected AccountInterface $currentUser,
    protected FeedGroups $feedGroups,
    protected BirdRegister $register,
    protected EggBatches $eggBatches,
    protected Places $places,
  ) {}

  /**
   * Add up the eggs of each flock by day.
   *
   * The eggs of a goose pair count for the flock that the pair is in now.
   *
   * @return array
   *   Arrays keyed by flock ID, in order of name. "name" is the flock, "days"
   *   has the eggs by day, and "nests" has the same two keys for each pair and
   *   for eggs that were recorded for the flock itself. The key 0 is for eggs
   *   of no flock, or of several.
   */
  public function eggs(int $from, int $to): array {
    $flocks = [];
    foreach ($this->logs('harvest', array_values(RoundRecorder::GRADES), $from, $to) as $log) {
      $assets = $log->get('asset')->referencedEntities();
      $nest = count($assets) === 1 ? $assets[0] : NULL;
      $flock = $nest ? $this->outermost($nest) : NULL;
      $id = (int) $flock?->id();
      $eggs = array_sum($this->amounts($log, array_values(RoundRecorder::GRADES)));
      $day = Holds::day((int) $log->get('timestamp')->value);
      $flocks[$id] ??= ['name' => (string) $flock?->label(), 'days' => [], 'nests' => []];
      $flocks[$id]['nests'][(int) $nest?->id()] ??= ['name' => (string) $nest?->label(), 'days' => []];
      $this->add($flocks[$id]['days'], $day, $eggs);
      $this->add($flocks[$id]['nests'][(int) $nest?->id()]['days'], $day, $eggs);
    }
    uasort($flocks, $this->byName(...));
    foreach ($flocks as &$flock) {
      uasort($flock['nests'], $this->byName(...));
    }
    return $flocks;
  }

  /**
   * Add up the feed of each set of flocks that ate together.
   *
   * @return array
   *   Arrays in order of name. "name" is the flocks, "unit" the unit, "days"
   *   the amount by day, and "feeds" the amount by feed, most first. Different
   *   units can't be added up, so they are apart.
   */
  public function feed(int $from, int $to): array {
    $groups = [];
    foreach ($this->logs('input', [RoundRecorder::FEED], $from, $to) as $log) {
      $names = [];
      foreach ($log->get('asset')->referencedEntities() as $flock) {
        $names[$flock->id()] = (string) $flock->label();
      }
      $ids = array_keys($names);
      sort($ids);
      $day = Holds::day((int) $log->get('timestamp')->value);
      foreach ($log->get('quantity')->referencedEntities() as $quantity) {
        if ($quantity->get('label')->value !== RoundRecorder::FEED) {
          continue;
        }
        $unit = (string) $quantity->get('units')->entity?->label();
        $feed = $quantity->hasField('material_type') ? (string) $quantity->get('material_type')->entity?->label() : '';
        $amount = (float) $quantity->get('value')->decimal;
        $key = implode(',', $ids) . "|$unit";
        $groups[$key] ??= [
          'name' => $names ? $this->feedGroups->joinNames(array_values($names)) : '',
          'unit' => $unit,
          'days' => [],
          'feeds' => [],
        ];
        $this->add($groups[$key]['days'], $day, $amount);
        $this->add($groups[$key]['feeds'], $feed, $amount);
      }
    }
    uasort($groups, $this->byName(...));
    foreach ($groups as &$group) {
      arsort($group['feeds']);
    }
    return array_values($groups);
  }

  /**
   * Count the birds that are on record now, by flock.
   *
   * @return array
   *   Arrays in order of name, with the keys flock (NULL for birds in no
   *   flock, which come last), birds, count (the last estimated count, or
   *   NULL), counted (when that was) and average (from BirdRegister::average(),
   *   or NULL). A flock without birds on record is in it only if it was
   *   counted.
   */
  public function birds(array $flocks, int $now): array {
    $totals = $this->register->totals($now);
    $rows = [];
    foreach ($totals as $id => $birds) {
      $flock = $id ? $this->outermost($this->entityTypeManager->getStorage('asset')->load($id)) : NULL;
      $key = (int) $flock?->id();
      $rows[$key] ??= ['flock' => $flock, 'birds' => 0, 'count' => NULL, 'counted' => NULL, 'average' => NULL];
      $rows[$key]['birds'] += $birds;
    }
    foreach ($flocks as $flock) {
      $log = $this->lastCount($flock, $now);
      if ($log) {
        $rows[$flock->id()] ??= ['flock' => $flock, 'birds' => 0];
        $rows[$flock->id()]['count'] = (int) array_sum($this->amounts($log, [RoundRecorder::COUNT]));
        $rows[$flock->id()]['counted'] = (int) $log->get('timestamp')->value;
        $rows[$flock->id()]['average'] = $this->register->average($flock, $now);
      }
    }
    uasort($rows, fn (array $a, array $b) => [!$a['flock'], (string) $a['flock']?->label()] <=> [!$b['flock'], (string) $b['flock']?->label()]);
    return array_values($rows);
  }

  /**
   * Load the last log with an estimated count of a flock.
   */
  protected function lastCount(AssetInterface $flock, int $now): ?LogInterface {
    $storage = $this->entityTypeManager->getStorage('log');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'observation')
      ->condition('status', 'done')
      ->condition('asset.target_id', $flock->id())
      ->condition('quantity.entity.label', RoundRecorder::COUNT)
      ->condition('timestamp', $now, '<=')
      ->sort('timestamp', 'DESC')
      ->sort('id', 'DESC')
      ->range(0, 1)
      ->execute();
    return $ids ? $storage->load(reset($ids)) : NULL;
  }

  /**
   * Count the birds that died or went missing.
   *
   * A banded bird counts only if that log is still the last word on it. So a
   * bird that came back, or that was found dead after it went missing, isn't
   * counted twice or by mistake.
   *
   * @return int[]
   *   Numbers with the keys died and missing.
   */
  public function losses(int $from, int $to): array {
    $losses = ['died' => 0, 'missing' => 0];
    foreach ($this->eachLoss($from, $to) as $loss) {
      $losses[$loss['fate']] += $loss['number'];
    }
    return $losses;
  }

  /**
   * Add up the losses by month, and by the flock and the place they were in.
   *
   * @return array
   *   Arrays with the keys month, flock, place and causes, newest month first.
   *   The causes are numbers keyed by cause, where a blank is one that isn't
   *   known, and "missing" is for birds that went missing.
   */
  public function lossRows(int $from, int $to): array {
    $rows = [];
    foreach ($this->eachLoss($from, $to) as ['fate' => $fate, 'number' => $number, 'log' => $log, 'bird' => $bird]) {
      if (!$number) {
        continue;
      }
      $timestamp = (int) $log->get('timestamp')->value;
      // The log took the bird out of its flock, so look just before it.
      $flock = $bird?->bundle() === 'group' ? $bird : ($bird ? $this->register->flock($bird, $timestamp - 1) ?? $this->register->flock($bird, $timestamp) : NULL);
      $places = $flock ? $this->places->of($flock, $timestamp) : [];
      $row = [
        'month' => date('Y-m', $timestamp),
        'flock' => (string) $flock?->label(),
        'place' => implode(', ', array_map(fn (AssetInterface $place) => (string) $place->label(), $places)),
      ];
      $key = implode('|', $row);
      $rows[$key] ??= $row + ['causes' => []];
      $cause = $fate === 'missing' ? $fate : (string) $log->get(BirdRecorder::CAUSE)->value;
      $rows[$key]['causes'][$cause] = ($rows[$key]['causes'][$cause] ?? 0) + $number;
    }
    $order = array_flip([...array_keys(BirdRecorder::causes()), '', 'missing']);
    foreach ($rows as &$row) {
      uksort($row['causes'], fn (string $a, string $b) => ($order[$a] ?? -1) <=> ($order[$b] ?? -1));
    }
    usort($rows, fn (array $a, array $b) => [$b['month'], $a['flock'], $a['place']] <=> [$a['month'], $b['flock'], $b['place']]);
    return $rows;
  }

  /**
   * Average the head counts of each flock that were made in a period.
   *
   * @return float[]
   *   The averages, keyed by flock ID.
   */
  public function headCounts(int $from, int $to): array {
    $counts = [];
    foreach ($this->logs('observation', [RoundRecorder::COUNT], $from, $to) as $log) {
      foreach ($this->amounts($log, [RoundRecorder::COUNT]) as $count) {
        $counts[(int) $log->get('asset')->target_id][] = $count;
      }
    }
    return array_map(fn (array $numbers) => array_sum($numbers) / count($numbers), $counts);
  }

  /**
   * Go through the losses.
   *
   * @return iterable
   *   Arrays with the keys fate, number, log and bird, which can be a head
   *   count or NULL.
   */
  protected function eachLoss(int $from, int $to): iterable {
    foreach (['died', 'missing'] as $fate) {
      $label = BirdRecorder::FATES[$fate];
      foreach ($this->logs('observation', [$label], $from, $to) as $log) {
        if (!$log->get('is_group_assignment')->value) {
          // Young without bands, which are only a number.
          yield ['fate' => $fate, 'number' => (int) array_sum($this->amounts($log, [$label])), 'log' => $log, 'bird' => $log->get('asset')->referencedEntities()[0] ?? NULL];
          continue;
        }
        foreach ($log->get('asset')->referencedEntities() as $bird) {
          if ($bird->get('archived')->value && $this->groupMembership->getGroupAssignmentLog($bird, $to)?->id() === $log->id()) {
            yield ['fate' => $fate, 'number' => 1, 'log' => $log, 'bird' => $bird];
          }
        }
      }
    }
  }

  /**
   * Count the deaths that a daily round reported and nobody closed yet.
   */
  public function openDeaths(): int {
    return (int) $this->openDeathQuery()->count()->execute();
  }

  /**
   * Start a query for the deaths that nobody closed yet.
   */
  protected function openDeathQuery(): QueryInterface {
    return $this->entityTypeManager->getStorage('log')->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'observation')
      ->condition('status', 'pending')
      ->condition('quick', 'daily_round')
      ->condition('name', RoundRecorder::DIED . ':', 'STARTS_WITH');
  }

  /**
   * Count the birds that died, but not by a predator.
   *
   * Deaths that a daily round reported and nobody closed yet are in it.
   */
  public function deaths(int $from, int $to): int {
    $deaths = 0;
    foreach ($this->eachDeath($from, $to) as ['number' => $number, 'log' => $log]) {
      if ($log->get(BirdRecorder::CAUSE)->value !== 'predator') {
        $deaths += $number;
      }
    }
    return $deaths;
  }

  /**
   * Add up the birds that predators took on each day, of all years.
   *
   * @return int[]
   *   Numbers of birds keyed by day, oldest first.
   */
  public function raids(int $now): array {
    $raids = [];
    foreach ($this->eachDeath(0, $now) as ['number' => $number, 'log' => $log]) {
      if ($number && $log->get(BirdRecorder::CAUSE)->value === 'predator') {
        $day = Holds::day((int) $log->get('timestamp')->value);
        $raids[$day] = ($raids[$day] ?? 0) + $number;
      }
    }
    ksort($raids);
    return $raids;
  }

  /**
   * Go through the deaths, with the reports that nobody closed yet.
   *
   * @return iterable
   *   Arrays with the keys number and log.
   */
  protected function eachDeath(int $from, int $to): iterable {
    foreach ($this->eachLoss($from, $to) as $loss) {
      if ($loss['fate'] === 'died') {
        yield $loss;
      }
    }
    $storage = $this->entityTypeManager->getStorage('log');
    foreach ($storage->loadMultiple($this->openDeathQuery()->condition('timestamp', [$from, $to], 'BETWEEN')->execute()) as $log) {
      // Without a number it is one bird.
      yield ['number' => (int) (array_sum($this->amounts($log, [RoundRecorder::DEATHS])) ?: 1), 'log' => $log];
    }
  }

  /**
   * Get when the first round or change of birds was.
   */
  public function firstEntry(): ?int {
    $rounds = $this->entityTypeManager->getStorage('log')->getAggregateQuery()
      ->accessCheck(FALSE)
      ->condition('quick', ['daily_round', 'birds'], 'IN')
      ->aggregate('timestamp', 'MIN', NULL, $first)
      ->execute();
    return isset($rounds[0][$first]) ? (int) $rounds[0][$first] : NULL;
  }

  /**
   * List the eggs that were gathered in a period, each entry by itself.
   *
   * @return array
   *   Arrays with the keys day, kind (table or hatching), number and flock,
   *   which is an ID, or NULL if it isn't known which one laid them.
   */
  public function gathered(int $from, int $to): array {
    $kinds = array_flip(array_intersect_key(RoundRecorder::GRADES, Stock::ON_HAND));
    $gathered = [];
    foreach ($this->logs('harvest', array_keys($kinds), $from, $to) as $log) {
      $flocks = array_column($log->get('asset')->getValue(), 'target_id');
      foreach ($kinds as $label => $kind) {
        if ($number = (int) array_sum($this->amounts($log, [$label]))) {
          $gathered[] = [
            'day' => Holds::day((int) $log->get('timestamp')->value),
            'kind' => $kind,
            'number' => $number,
            'flock' => count($flocks) === 1 ? (int) $flocks[0] : NULL,
          ];
        }
      }
    }
    return $gathered;
  }

  /**
   * Load the batches that finished hatching.
   */
  public function hatches(int $from, int $to): array {
    return array_filter($this->eggBatches->finished(), fn (array $batch) => $batch['hatched_on'] >= $from && $batch['hatched_on'] <= $to);
  }

  /**
   * Add up what was sold and handed over, by kind.
   *
   * @return array
   *   Arrays keyed by kind, with the keys number, cents, sales and unpriced
   *   (how many of those sales have no price).
   */
  public function sales(int $from, int $to): array {
    $kinds = [];
    foreach ($this->logs(Sales::TYPE, NULL, $from, $to) as $log) {
      [$number, $price] = Sales::amounts($log);
      $kind = (string) $log->get('sale_item')->value;
      $kinds[$kind] ??= ['number' => 0, 'cents' => 0, 'sales' => 0, 'unpriced' => 0];
      $kinds[$kind]['number'] += $number;
      // Whole cents, so that adding them up is exact.
      $kinds[$kind]['cents'] += (int) round(100 * (float) $price);
      $kinds[$kind]['sales']++;
      $kinds[$kind]['unpriced'] += (int) ($price === NULL);
    }
    return $kinds;
  }

  /**
   * Add up what was bought.
   *
   * @return array
   *   Two lists. "feed" has arrays keyed by feed, with the keys cents and
   *   weight in pounds. "supplies" has the cents by kind, in the order of the
   *   kinds.
   */
  public function spending(int $from, int $to): array {
    $feeds = [];
    $supplies = [];
    foreach ($this->logs(Purchases::TYPE, NULL, $from, $to) as $log) {
      $amounts = Purchases::amounts($log);
      // Whole cents, so that adding them up is exact.
      $cents = (int) round(100 * (float) ($amounts[Purchases::COST] ?? 0));
      $kind = (string) $log->get('purchase_kind')->value;
      if ($kind === 'feed') {
        $feed = (string) $log->get('purchase_item')->value;
        $feeds[$feed] ??= ['cents' => 0, 'weight' => 0.0];
        $feeds[$feed]['cents'] += $cents;
        $feeds[$feed]['weight'] += (float) ($amounts[Purchases::WEIGHT] ?? 0);
      }
      else {
        $supplies[$kind] = ($supplies[$kind] ?? 0) + $cents;
      }
    }
    ksort($feeds);
    return ['feed' => $feeds, 'supplies' => array_replace(array_intersect_key(Purchases::kinds(), $supplies), $supplies)];
  }

  /**
   * Load done logs that the user may see, with one of some quantity labels.
   *
   * @return \Drupal\log\Entity\LogInterface[]
   *   The logs, oldest first.
   */
  protected function logs(string $type, ?array $labels, int $from, int $to): array {
    $storage = $this->entityTypeManager->getStorage('log');
    $query = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', $type)
      ->condition('status', 'done')
      ->condition('timestamp', $from, '>=')
      ->condition('timestamp', $to, '<=')
      ->sort('timestamp')
      ->sort('id');
    if ($labels) {
      $query->condition('quantity.entity.label', $labels, 'IN');
    }
    $logs = $storage->loadMultiple($query->execute());
    // Load all quantities at once. Otherwise each log would load its own.
    $revisions = [];
    foreach ($logs as $log) {
      array_push($revisions, ...array_filter(array_column($log->get('quantity')->getValue(), 'target_revision_id')));
    }
    if ($revisions) {
      $this->entityTypeManager->getStorage('quantity')->loadMultipleRevisions($revisions);
    }
    return $logs;
  }

  /**
   * Add an amount to a total, which starts when there is something to add.
   */
  protected function add(array &$totals, string $key, float $amount): void {
    $totals[$key] = ($totals[$key] ?? 0) + $amount;
  }

  /**
   * Get the amounts of a log that have one of some labels.
   */
  protected function amounts(LogInterface $log, array $labels): array {
    $amounts = [];
    foreach ($log->get('quantity')->referencedEntities() as $quantity) {
      if (in_array($quantity->get('label')->value, $labels, TRUE)) {
        $amounts[] = (float) $quantity->get('value')->decimal;
      }
    }
    return $amounts;
  }

  /**
   * Get the outermost flock that something is in now.
   *
   * @return \Drupal\asset\Entity\AssetInterface|null
   *   The flock. A group in no other group is its own flock. NULL if there is
   *   none.
   */
  protected function outermost(AssetInterface $asset): ?AssetInterface {
    if (!array_key_exists($asset->id(), $this->outermost)) {
      $flock = $asset->bundle() === 'group' ? $asset : NULL;
      $seen = [$asset->id() => TRUE];
      $next = $asset;
      while (($groups = $this->groupMembership->getGroup($next)) && !isset($seen[reset($groups)->id()])) {
        $flock = $next = reset($groups);
        $seen[$next->id()] = TRUE;
      }
      $this->outermost[$asset->id()] = $flock;
    }
    return $this->outermost[$asset->id()];
  }

  /**
   * Compare two arrays by name, with a blank name last.
   */
  protected function byName(array $a, array $b): int {
    return [$a['name'] === '', $a['name']] <=> [$b['name'] === '', $b['name']];
  }

}
