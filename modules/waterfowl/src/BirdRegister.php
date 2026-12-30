<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_group\GroupMembershipInterface;
use Drupal\farm_inventory\AssetInventoryInterface;
use Drupal\log\Entity\LogInterface;

/**
 * Reads which birds the farm has, and in which flock they are.
 *
 * A banded bird is an animal asset with an ID tag. Young without bands are one
 * animal asset with a head count, and so are all other birds without bands in a
 * flock. A flock has as many birds as it has banded birds plus the head counts
 * in it. Daily counts are only compared with that.
 */
class BirdRegister {

  use StringTranslationTrait;

  /**
   * The quick form ID on the logs of band checks.
   */
  public const string CHECK = 'band_check';

  /**
   * The quick form ID on the logs that set how many birds a flock has.
   */
  public const string COUNT = 'flocks';

  /**
   * The most daily counts that are averaged, and how old they can be.
   */
  protected const int COUNTS = 50;
  protected const int COUNT_DAYS = 5;

  /**
   * The colors that are metal bands.
   */
  protected const array METALS = ['Silver', 'Gold', 'Copper'];

  /**
   * Colors that were just entered and aren't in the settings yet.
   */
  protected array $newColors = [];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected GroupMembershipInterface $groupMembership,
    protected AssetInventoryInterface $assetInventory,
    protected AccountInterface $currentUser,
    protected ConfigFactoryInterface $configFactory,
    protected Places $places,
  ) {}

  /**
   * Get a setting that is a number.
   */
  public function setting(string $key): int {
    $value = $this->configFactory->get('farm_waterfowl.settings')->get($key);
    // A site that wasn't updated yet doesn't have this one.
    return (int) ($value ?? ($key === 'count_days' ? self::COUNT_DAYS : 0));
  }

  /**
   * Get the band colors to pick from.
   *
   * @return string[]
   *   The names, in the order of the settings.
   */
  public function colors(): array {
    return [...$this->configFactory->get('farm_waterfowl.settings')->get('band_colors') ?? [], ...$this->newColors];
  }

  /**
   * Recognize a color that isn't in the settings yet.
   *
   * @return string
   *   The color, or how it is already written in the settings.
   */
  public function addColor(string $color): string {
    foreach ($this->colors() as $known) {
      if (mb_strtolower(str_replace(' ', '', $known)) === mb_strtolower(str_replace(' ', '', $color))) {
        return $known;
      }
    }
    return $this->newColors[] = $color;
  }

  /**
   * Add the new colors to the settings.
   */
  public function saveColors(): void {
    if ($this->newColors) {
      $colors = $this->colors();
      $this->newColors = [];
      $this->configFactory->getEditable('farm_waterfowl.settings')->set('band_colors', $colors)->save();
    }
  }

  /**
   * Get the band colors for a list to pick from, used last on top.
   *
   * @return array
   *   For each color, its label. A metal is named as such, because gold plastic
   *   and gold metal are easy to mix up.
   */
  public function colorOptions(): array {
    $colors = $this->colors();
    $used = [];
    foreach ($this->animals(FALSE) as $id => $animal) {
      if (($band = self::band($animal)) !== NULL && ($color = BandList::split($band, $colors)[0]) !== '') {
        $used[$color] = $id;
      }
    }
    arsort($used);
    $options = [];
    foreach (array_unique([...array_keys($used), ...$colors]) as $color) {
      $options[$color] = in_array($color, self::METALS, TRUE) ? $this->t('@color (metal)', ['@color' => $color]) : $color;
    }
    return $options;
  }

  /**
   * Get when to first ask about banding birds that hatched at a given time.
   */
  public function bandingDue(int $hatched): int {
    return $this->daysLater($hatched, 7 * $this->setting('band_weeks'));
  }

  /**
   * Get noon some calendar days later, so a clock change doesn't move the day.
   */
  public function daysLater(int $timestamp, int $days): int {
    return (new \DateTimeImmutable('@' . $timestamp))
      ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
      ->setTime(12, 0)
      ->modify("+$days days")
      ->getTimestamp();
  }

  /**
   * Get the band of a bird, or NULL if it has none.
   */
  public static function band(AssetInterface $animal): ?string {
    foreach ($animal->get('id_tag')->getValue() as $tag) {
      if (trim((string) ($tag['id'] ?? '')) !== '') {
        return trim($tag['id']);
      }
    }
    return NULL;
  }

  /**
   * Load the banded birds, in order of band.
   *
   * @return \Drupal\asset\Entity\AssetInterface[]
   *   The birds, keyed by BandList::key().
   */
  public function banded(bool $archived = FALSE): array {
    $birds = [];
    $colors = $this->colors();
    // A band can be used again, and then the newest bird with it counts.
    foreach ($this->animals($archived) as $animal) {
      if (($band = self::band($animal)) !== NULL) {
        $birds[BandList::key($band, $colors)] = $animal;
      }
    }
    uksort($birds, strnatcmp(...));
    return $birds;
  }

  /**
   * Check whether an animal is the head count of a flock's birds without bands.
   *
   * Young have a hatch date or a parent, or were moved from an incubator.
   */
  public function isFlockCount(AssetInterface $animal, int $now): bool {
    return $animal->bundle() === 'animal'
      && self::band($animal) === NULL
      && !$animal->get('birthdate')->value
      && $animal->get('parent')->isEmpty()
      && $this->headCount($animal, $now) !== NULL
      && $this->flock($animal, $now)
      && !$this->steps($animal, ['brooder', 'outside', 'band']);
  }

  /**
   * Load the head counts of birds without bands that aren't young.
   *
   * @return array
   *   Arrays from read(), keyed by the ID of the flock they are directly in.
   *   The number can be zero.
   */
  public function flockCounts(int $now): array {
    $counts = [];
    foreach ($this->animals(FALSE) as $animal) {
      if ($this->isFlockCount($animal, $now)) {
        $data = $this->read($animal, $now);
        $counts[$data['flock']->id()] ??= $data;
      }
    }
    return $counts;
  }

  /**
   * Get a flock and the flocks inside it.
   *
   * @return \Drupal\asset\Entity\AssetInterface[]
   *   The flocks.
   */
  public function inside(AssetInterface $flock, int $now): array {
    return [
      $flock,
      ...array_values(array_filter(
        $this->groupMembership->getGroupMembers([$flock], TRUE, $now),
        fn (AssetInterface $member) => $member->bundle() === 'group',
      )),
    ];
  }

  /**
   * Load the birds that have no bands, with the one to ask about first on top.
   *
   * @return array
   *   Arrays from read(), keyed by asset ID.
   */
  public function young(int $now): array {
    $young = [];
    foreach ($this->animals(FALSE) as $id => $animal) {
      if (self::band($animal) === NULL && $this->headCount($animal, $now)) {
        $young[$id] = $this->read($animal, $now);
      }
    }
    uasort($young, fn (array $a, array $b) => ($a['due'] ?? PHP_INT_MAX) <=> ($b['due'] ?? PHP_INT_MAX));
    return $young;
  }

  /**
   * Load animals that the user may see, in order of ID.
   */
  protected function animals(bool $archived): array {
    $storage = $this->entityTypeManager->getStorage('asset');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'animal')
      // Not a boolean, because FALSE matches nothing on SQLite.
      ->condition('archived', (int) $archived)
      ->sort('id')
      ->execute();
    return array_filter($storage->loadMultiple($ids), fn (AssetInterface $animal) => $animal->access('view', $this->currentUser));
  }

  /**
   * Read what is known about some young.
   *
   * @return array
   *   An array with the keys:
   *   - young: The asset.
   *   - number: How many there are.
   *   - flock: The flock they are in, or NULL.
   *   - stage: One of incubator, brooder and outside.
   *   - reminder: The pending log that asks to band them, or NULL.
   *   - general: Whether these are a flock's birds without bands, not young.
   *   - stopped: Whether the user said not to band them.
   *   - due: When to ask about banding, or NULL to not ask.
   */
  public function read(AssetInterface $young, int $now): array {
    $reminder = NULL;
    $stopped = FALSE;
    foreach ($this->steps($young, ['band']) as $log) {
      match ($log->get('status')->value) {
        'pending' => $reminder ??= $log,
        'abandoned' => $stopped = TRUE,
        default => NULL,
      };
    }
    $hatched = $young->get('birthdate')->value;
    return [
      'young' => $young,
      'number' => (int) $this->headCount($young, $now),
      'flock' => $this->flock($young, $now),
      'stage' => $this->stage($young),
      'general' => $this->isFlockCount($young, $now),
      'reminder' => $reminder,
      'stopped' => $stopped && !$reminder,
      'due' => match (TRUE) {
        $reminder !== NULL => (int) $reminder->get('timestamp')->value,
        $stopped, !$hatched => NULL,
        default => $this->bandingDue((int) $hatched),
      },
    ];
  }

  /**
   * Check whether it is time to ask about banding.
   */
  public static function isDue(array $data, int $now): bool {
    return $data['due'] !== NULL && EggBatches::days($now, $data['due']) <= 0;
  }

  /**
   * Get where some young are: incubator, brooder or outside.
   */
  public function stage(AssetInterface $young): string {
    $stage = 'incubator';
    foreach ($this->steps($young, ['brooder', 'outside']) as $log) {
      if ($log->get('status')->value === 'done') {
        $stage = (string) $log->get('incubation_step')->value;
      }
    }
    return $stage;
  }

  /**
   * Load the logs of some steps, oldest first.
   *
   * @return \Drupal\log\Entity\LogInterface[]
   *   The logs.
   */
  protected function steps(AssetInterface $young, array $steps): array {
    $storage = $this->entityTypeManager->getStorage('log');
    return $storage->loadMultiple($storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'incubation')
      ->condition('incubation_step', $steps, 'IN')
      ->condition('asset.target_id', $young->id())
      ->sort('timestamp')
      ->sort('id')
      ->execute());
  }

  /**
   * Get the flock that an animal is directly in.
   */
  public function flock(AssetInterface $animal, int $now): ?AssetInterface {
    $flocks = $this->groupMembership->getGroup($animal, $now);
    return $flocks ? reset($flocks) : NULL;
  }

  /**
   * Get what puts birds where a flock is, for the log that puts them in it.
   *
   * Birds that were never moved by themselves are where their flock is anyway.
   * The others would stay where they were moved to.
   *
   * @param \Drupal\asset\Entity\AssetInterface[] $animals
   *   The birds.
   * @param \Drupal\asset\Entity\AssetInterface|null $flock
   *   Their flock from then on, or NULL if they are in none.
   * @param int $timestamp
   *   Since when.
   *
   * @return array
   *   Values for the log, or an empty array.
   */
  public function follow(array $animals, ?AssetInterface $flock, int $timestamp): array {
    $ids = array_map(fn (AssetInterface $animal) => $animal->id(), $animals);
    if (!$ids || !$this->entityTypeManager->getStorage('log')->getQuery()
      ->accessCheck(FALSE)
      ->condition('is_movement', 1)
      ->condition('status', 'done')
      ->condition('asset.target_id', $ids, 'IN')
      ->range(0, 1)
      ->execute()) {
      return [];
    }
    return ['is_movement' => TRUE, 'location' => $flock ? array_values($this->places->of($flock, $timestamp)) : []];
  }

  /**
   * Get a head count, or NULL if the animal has none.
   */
  protected function headCount(AssetInterface $animal, int $timestamp): ?int {
    $rows = $this->assetInventory->getInventory($animal, 'count', NULL, $timestamp);
    return $rows ? (int) array_sum(array_column($rows, 'value')) : NULL;
  }

  /**
   * Load the animals in a flock, and in the flocks inside it, at some time.
   *
   * A bird that this module archived was taken out of its flock by the same
   * log, so it is still found for the time before that. A bird that was
   * archived by hand is left out, because nothing says when it left.
   *
   * @return \Drupal\asset\Entity\AssetInterface[]
   *   The animals, keyed by ID.
   */
  public function members(AssetInterface $flock, int $timestamp, int $now): array {
    return array_filter(
      $this->groupMembership->getGroupMembers([$flock], TRUE, $timestamp),
      fn (AssetInterface $member) => $member->bundle() === 'animal'
        && (!$member->get('archived')->value || ($timestamp < $now && !$this->flock($member, $now))),
    );
  }

  /**
   * Count the birds in a flock at some time.
   *
   * @return array
   *   An array with the keys banded and unbanded.
   */
  public function total(AssetInterface $flock, int $timestamp, int $now): array {
    $total = ['banded' => 0, 'unbanded' => 0];
    foreach ($this->members($flock, $timestamp, $now) as $animal) {
      if (self::band($animal) !== NULL) {
        $total['banded']++;
      }
      else {
        // An animal without a band or a head count is one bird.
        $total['unbanded'] += max(0, $this->headCount($animal, $timestamp) ?? 1);
      }
    }
    return $total;
  }

  /**
   * Count all birds on record now, by the flock that they are directly in.
   *
   * @return int[]
   *   Numbers of birds keyed by flock ID, where 0 is for birds in no flock.
   */
  public function totals(int $now): array {
    $totals = [];
    foreach ($this->animals(FALSE) as $animal) {
      $birds = self::band($animal) !== NULL ? 1 : max(0, $this->headCount($animal, $now) ?? 1);
      if ($birds) {
        $flock = (int) $this->flock($animal, $now)?->id();
        $totals[$flock] = ($totals[$flock] ?? 0) + $birds;
      }
    }
    return $totals;
  }

  /**
   * Get the last band check of a flock, or NULL.
   */
  public function lastCheck(AssetInterface $flock, int $now): ?LogInterface {
    $logs = $this->flockLogs($flock, self::CHECK, 0, $now, 1);
    return $logs ? reset($logs) : NULL;
  }

  /**
   * Get when the number of birds in a flock was last entered, or 0.
   */
  public function lastCount(AssetInterface $flock, int $now): int {
    $logs = $this->flockLogs($flock, self::COUNT, 0, $now, 1);
    return $logs ? (int) reset($logs)->get('timestamp')->value : 0;
  }

  /**
   * Load the birds that weren't seen at a band check and are still on record.
   *
   * @return \Drupal\asset\Entity\AssetInterface[]
   *   The birds, in order of band.
   */
  public function missing(AssetInterface $flock, LogInterface $check, int $now): array {
    $seen = array_flip(array_column($check->get('asset')->getValue(), 'target_id'));
    $missing = array_filter(
      array_intersect_key(
        $this->members($flock, $now, $now),
        $this->members($flock, (int) $check->get('timestamp')->value, $now),
      ),
      fn (AssetInterface $bird) => self::band($bird) !== NULL && !isset($seen[$bird->id()]),
    );
    uasort($missing, fn (AssetInterface $a, AssetInterface $b) => strnatcasecmp((string) self::band($a), (string) self::band($b)));
    return $missing;
  }

  /**
   * Load the recent daily counts of a flock, by anyone and at any time of day.
   *
   * Each count c is kept with R, the birds that were on record at that time.
   * Birds that were sold or added since then change R and not the difference.
   * Counts from before the number of birds was entered don't count.
   *
   * @return array
   *   Arrays with the keys time, count and recorded, newest first.
   */
  public function counts(AssetInterface $flock, int $now): array {
    $since = $now - $this->setting('count_days') * 86400;
    foreach ($this->flockLogs($flock, self::COUNT, $since, $now, 1) as $log) {
      $since = (int) $log->get('timestamp')->value;
    }
    $has_birds = (bool) array_sum($this->total($flock, $now, $now));
    $changes = $this->changeTimes($since, $now);
    // The birds on record, by how many changes there were since then.
    $recorded_at = [];
    $counts = [];
    foreach ($this->flockLogs($flock, 'daily_round', $since, $now) as $log) {
      foreach ($log->get('quantity')->referencedEntities() as $quantity) {
        if ($quantity->get('label')->value !== RoundRecorder::COUNT) {
          continue;
        }
        $time = (int) $log->get('timestamp')->value;
        $later = count(array_filter($changes, fn (int $change) => $change > $time));
        $recorded = $recorded_at[$later] ??= array_sum($this->total($flock, $time, $now));
        // Birds that weren't entered yet say nothing about missing birds.
        if ($recorded || !$has_birds) {
          $counts[] = ['time' => $time, 'count' => (int) $quantity->get('value')->decimal, 'recorded' => $recorded];
        }
        if (count($counts) === self::COUNTS) {
          return $counts;
        }
      }
    }
    return $counts;
  }

  /**
   * Get when flocks or head counts changed, so that totals are worked out once.
   *
   * @return int[]
   *   The times.
   */
  protected function changeTimes(int $after, int $now): array {
    $storage = $this->entityTypeManager->getStorage('log');
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('status', 'done')
      ->condition('timestamp', $after, '>')
      ->condition('timestamp', $now, '<=');
    $query->condition($query->orConditionGroup()
      ->condition('is_group_assignment', 1)
      ->exists('quantity.entity.inventory_adjustment'));
    return array_map(fn (LogInterface $log) => (int) $log->get('timestamp')->value, array_values($storage->loadMultiple($query->execute())));
  }

  /**
   * Get the running average of the daily counts of a flock.
   *
   * With R birds on record now, and n counts c that were made when r birds were
   * on record, the average is R + Σ(c − r) ÷ n. Without any birds on record it
   * is the plain average.
   *
   * @return array|null
   *   An array with the keys average, low, high (the lowest and highest count,
   *   as if it was made now), counts (how many) and recorded, or NULL if there
   *   are no recent counts.
   */
  public function average(AssetInterface $flock, int $now): ?array {
    return $this->averageOf($this->counts($flock, $now), $flock, $now);
  }

  /**
   * Average some counts from counts().
   */
  protected function averageOf(array $counts, AssetInterface $flock, int $now): ?array {
    if (!$counts) {
      return NULL;
    }
    $recorded = array_sum($this->total($flock, $now, $now));
    $counted = array_map(fn (array $count) => max(0, $recorded + $count['count'] - $count['recorded']), $counts);
    return [
      'average' => array_sum($counted) / count($counted),
      'low' => min($counted),
      'high' => max($counted),
      'counts' => count($counted),
      'recorded' => $recorded,
    ];
  }

  /**
   * Compare the running average of the daily counts with the records.
   *
   * Only counts after the last band check are used.
   *
   * @return array|null
   *   An array with the keys short (birds the counts are short on average,
   *   negative if over), counted (their average) and counts (how many), or NULL
   *   if there is no reason for a band check.
   */
  public function difference(AssetInterface $flock, int $now): ?array {
    // Without any birds on record there is nothing to check yet.
    if (!array_sum($this->total($flock, $now, $now))) {
      return NULL;
    }
    $check = $this->lastCheck($flock, $now);
    $since = $check ? (int) $check->get('timestamp')->value : 0;
    $counts = array_filter($this->counts($flock, $now), fn (array $count) => $count['time'] > $since);
    $differences = array_map(fn (array $count) => $count['recorded'] - $count['count'], $counts);
    $missing = $check ? count($this->missing($flock, $check, $now)) : 0;
    $short = CountMath::shortfall($differences, $missing, $this->setting('count_error'));
    return $short === NULL ? NULL : [
      'short' => $short,
      'counted' => $this->averageOf($counts, $flock, $now)['average'],
      'counts' => count($counts),
    ];
  }

  /**
   * Load done observations of a flock from one form, newest first.
   *
   * @return \Drupal\log\Entity\LogInterface[]
   *   The logs.
   */
  protected function flockLogs(AssetInterface $flock, string $form, int $after, int $now, ?int $limit = NULL): array {
    $storage = $this->entityTypeManager->getStorage('log');
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'observation')
      ->condition('status', 'done')
      ->condition('quick', $form)
      ->condition('asset.target_id', $flock->id())
      ->condition('timestamp', $after, '>')
      ->condition('timestamp', $now, '<=')
      ->sort('timestamp', 'DESC')
      ->sort('id', 'DESC');
    if ($limit) {
      $query->range(0, $limit);
    }
    return $storage->loadMultiple($query->execute());
  }

}
