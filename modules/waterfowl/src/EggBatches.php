<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\asset\Entity\AssetInterface;

/**
 * Reads egg batches and adds up what was recorded for them.
 *
 * Everything comes from the logs, so correcting a log corrects the rates.
 */
class EggBatches {

  /**
   * Quantity labels. The rates rely on these.
   */
  public const string EGGS = 'Eggs set';
  public const string CLEAR = 'Clear eggs';
  public const string STOPPED = 'Stopped growing';
  public const string HATCHED = 'Hatched';

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountInterface $currentUser,
    protected Breeds $breeds,
  ) {}

  /**
   * Load the batches that haven't finished, with the one due first on top.
   */
  public function open(): array {
    $batches = $this->load(FALSE);
    $next = fn (array $batch) => $batch['due'] ? (int) reset($batch['due'])->get('timestamp')->value : 0;
    uasort($batches, fn (array $a, array $b) => $next($a) <=> $next($b));
    return $batches;
  }

  /**
   * Load the batches whose hatch was recorded, with the newest on top.
   */
  public function finished(): array {
    $batches = array_filter($this->load(TRUE), fn (array $batch) => $batch['eggs'] > 0 && $batch['hatched_on'] !== NULL);
    uasort($batches, fn (array $a, array $b) => $b['set_on'] <=> $a['set_on']);
    return $batches;
  }

  /**
   * Load the batches the user may see.
   */
  protected function load(bool $archived): array {
    $storage = $this->entityTypeManager->getStorage('asset');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'egg_batch')
      // Not a boolean, because FALSE matches nothing on SQLite.
      ->condition('archived', (int) $archived)
      ->sort('id')
      ->execute();
    return $this->read(array_filter($storage->loadMultiple($ids), fn (AssetInterface $batch) => $batch->access('view', $this->currentUser)));
  }

  /**
   * Add up what was recorded for some batches.
   *
   * @param \Drupal\asset\Entity\AssetInterface[] $batches
   *   Egg batches, keyed by ID.
   *
   * @return array
   *   Arrays keyed by ID, with the keys:
   *   - batch: The asset.
   *   - set_on: When the eggs were set, or NULL.
   *   - eggs: Number of eggs set.
   *   - clear: Number of clear eggs, or NULL if never candled.
   *   - stopped: Number of eggs that stopped growing.
   *   - hatched: Number hatched.
   *   - left: Number of eggs that are still in the incubator, or that never
   *     hatched if the hatch is finished.
   *   - moved: Whether the eggs were moved to the hatcher.
   *   - hatched_on: When the last hatch was recorded, or NULL.
   *   - due: The pending logs in order of date, keyed by step.
   *   - watch_from: When to start watching for the hatch, or NULL if it isn't
   *     pending or the breed has one fixed day.
   */
  public function read(array $batches): array {
    $read = [];
    foreach ($batches as $id => $batch) {
      $read[$id] = [
        'batch' => $batch,
        'set_on' => NULL,
        'eggs' => 0,
        'clear' => NULL,
        'stopped' => 0,
        'hatched' => 0,
        'moved' => FALSE,
        'hatched_on' => NULL,
        'due' => [],
        'watch_from' => NULL,
      ];
    }
    if (!$read) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('log');
    $log_ids = $storage->getQuery()
      // Access was checked on the batch. Leaving out some of its logs here
      // would give wrong rates.
      ->accessCheck(FALSE)
      ->condition('type', 'incubation')
      ->condition('status', ['pending', 'done'], 'IN')
      ->condition('asset.target_id', array_keys($read), 'IN')
      ->sort('timestamp')
      ->sort('id')
      ->execute();
    foreach ($storage->loadMultiple($log_ids) as $log) {
      $step = (string) $log->get('incubation_step')->value;
      $timestamp = (int) $log->get('timestamp')->value;
      foreach (array_column($log->get('asset')->getValue(), 'target_id') as $id) {
        if (!isset($read[$id])) {
          continue;
        }
        $data = &$read[$id];
        if ($log->get('status')->value === 'pending') {
          $data['due'] += [$step => $log];
          continue;
        }
        if ($step === 'set') {
          $data['set_on'] = $timestamp;
        }
        elseif ($step === 'lockdown') {
          $data['moved'] = TRUE;
        }
        elseif ($step === 'hatch') {
          $data['hatched_on'] = $timestamp;
        }
        foreach ($log->get('quantity')->referencedEntities() as $quantity) {
          $number = (int) $quantity->get('value')->decimal;
          match ($quantity->get('label')->value) {
            self::EGGS => $data['eggs'] += $number,
            self::CLEAR => $data['clear'] = ($data['clear'] ?? 0) + $number,
            self::STOPPED => $data['stopped'] += $number,
            self::HATCHED => $data['hatched'] += $number,
            default => NULL,
          };
        }
        unset($data);
      }
    }
    foreach ($read as &$data) {
      $data['watch_from'] = $this->watchFrom($data);
      $data['left'] = $data['eggs'] - (int) $data['clear'] - $data['stopped'] - $data['hatched'];
    }
    return $read;
  }

  /**
   * Get when to start watching for the hatch of a batch.
   *
   * Counting back from the pending log keeps the two dates together when that
   * log is moved.
   */
  protected function watchFrom(array $data): ?int {
    $early = $this->breeds->load()[$data['batch']->get('egg_breed')->entity?->label()]['early'] ?? 0;
    if (!$early || !isset($data['due']['hatch'])) {
      return NULL;
    }
    return (new \DateTimeImmutable('@' . $data['due']['hatch']->get('timestamp')->value))
      ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
      ->modify("-$early days")
      ->getTimestamp();
  }

  /**
   * Count the calendar days between two times in the user's time zone.
   *
   * Comparing dates and not seconds keeps a clock change from moving a day.
   */
  public static function days(int $from, int $to): int {
    $utc = new \DateTimeZone('UTC');
    $start = new \DateTimeImmutable(date('Y-m-d', $from), $utc);
    return (int) $start->diff(new \DateTimeImmutable(date('Y-m-d', $to), $utc))->format('%r%a');
  }

}
