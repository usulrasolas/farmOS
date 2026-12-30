<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\asset\Entity\Asset;
use Drupal\asset\Entity\AssetInterface;
use Drupal\log\Entity\LogInterface;

/**
 * Saves egg batches, and what is found at candling and hatch.
 *
 * An entry looks like this, where a batch or "set" can be left out:
 * @code
 * [
 *   'id' => 'a UUID that is new for each entry',
 *   'timestamp' => 1767052800,
 *   'batches' => [
 *     (egg batch asset ID) => [
 *       'clear' => '5',
 *       'stopped' => '2',
 *       'moved' => '1',
 *       'hatched' => '30',
 *       'more' => '1',
 *       'date' => '2027-03-08',
 *     ],
 *   ],
 *   'set' => [
 *     'flock' => (group asset ID),
 *     'breed' => 'Call duck',
 *     'eggs' => '40',
 *     'incubator' => (location asset ID),
 *     'date' => '2027-03-01',
 *   ],
 * ]
 * @endcode
 */
class IncubationRecorder extends RecorderBase {

  /**
   * Oldest set date accepted, in days, to catch a wrong month or year.
   */
  public const int MAX_AGE = 100;

  public function __construct(
    Connection $database,
    EntityTypeManagerInterface $entity_type_manager,
    AccountInterface $current_user,
    TimeInterface $time,
    protected Breeds $breeds,
    protected EggBatches $eggBatches,
  ) {
    parent::__construct($database, $entity_type_manager, $current_user, $time);
  }

  /**
   * {@inheritdoc}
   */
  public function getQuickId(): string {
    return 'incubation';
  }

  /**
   * Save an entry.
   *
   * The entry is checked only after its ID is claimed. Saving an entry changes
   * what can be entered next, so checking first would refuse an entry that was
   * saved but whose answer got lost.
   *
   * @param array $entry
   *   The entry, as described on this class.
   *
   * @return \Drupal\log\Entity\LogInterface[]
   *   What was done. Empty if this entry was already saved.
   *
   * @throws \Drupal\farm_waterfowl\InvalidRoundException
   */
  public function record(array $entry): array {
    return $this->saveOnce($this->checkId($entry), function () use ($entry) {
      ['batches' => $batches, 'set' => $set] = $this->validate($entry);
      $logs = [];
      foreach ($batches as $values) {
        array_push($logs, ...$this->saveSteps($values));
      }
      if ($set) {
        $logs[] = $this->saveSet($set);
      }
      return $logs;
    });
  }

  /**
   * Check whether an entry was saved before.
   */
  public function wasSaved(string $id): bool {
    return (bool) $this->database->select('farm_waterfowl_round', 'r')
      ->fields('r', ['id'])
      ->condition('id', strtolower($id))
      ->execute()
      ->fetchField();
  }

  /**
   * Check an entry and drop everything that was left blank.
   *
   * @return array
   *   An array with a list called "batches", and "set", which may be NULL.
   *
   * @throws \Drupal\farm_waterfowl\InvalidRoundException
   */
  public function validate(array $entry): array {
    $now = $this->checkTime($entry);
    $batches = [];
    foreach (is_array($entry['batches'] ?? NULL) ? $entry['batches'] : [] as $id => $values) {
      $values = array_filter(is_array($values) ? $values : [], $this->isFilled(...));
      if ($values) {
        $batches[] = $this->validateSteps($id, $values, $now);
      }
    }
    $set = array_filter(is_array($entry['set'] ?? NULL) ? $entry['set'] : [], $this->isFilled(...));
    if (!$batches && !$set) {
      $this->refuse($this->t('Nothing was entered.'));
    }
    return [
      'batches' => $batches,
      'set' => $set ? $this->validateSet($set, $now) : NULL,
    ];
  }

  /**
   * Check whether a value was filled in. An unticked box is sent as 0.
   */
  protected function isFilled(mixed $value): bool {
    return !in_array(is_string($value) ? trim($value) : $value, [NULL, '', 0, FALSE], TRUE);
  }

  /**
   * Check what was entered for one batch.
   */
  protected function validateSteps(int|string $id, array $values, int $now): array {
    $batch = $this->entityTypeManager->getStorage('asset')->load($id);
    if (!$batch instanceof AssetInterface || $batch->bundle() !== 'egg_batch' || !$batch->access('update', $this->currentUser)) {
      $this->refuse($this->t('One of these egg batches no longer exists, or you may not change it.'));
    }
    $name = (string) $batch->label();
    if ($batch->get('archived')->value) {
      $this->refuse($this->t('The hatch of @batch was already finished.', ['@batch' => $name]));
    }
    $data = $this->eggBatches->read([$batch->id() => $batch])[$batch->id()];
    $steps = [
      'data' => $data,
      'clear' => $this->number($values['clear'] ?? NULL, $name, 'Clear eggs'),
      'stopped' => $this->number($values['stopped'] ?? NULL, $name, 'Stopped growing'),
      'hatched' => $this->number($values['hatched'] ?? NULL, $name, 'Hatched'),
      'moved' => isset($values['moved']) && !$data['moved'],
      'more' => isset($values['more']),
      'timestamp' => $this->date($values['date'] ?? NULL, $now, $name),
    ];
    if ($steps['clear'] === NULL && $steps['stopped'] === NULL && $steps['hatched'] === NULL && !$steps['moved']) {
      $this->refuse(match (TRUE) {
        $steps['more'] => $this->t('Enter how many have hatched so far for @batch.', ['@batch' => $name]),
        isset($values['moved']) => $this->t('@batch was already moved to the hatcher.', ['@batch' => $name]),
        default => $this->t('Enter what you found for @batch, not only the date.', ['@batch' => $name]),
      });
    }
    if ($data['set_on'] !== NULL && EggBatches::days($data['set_on'], $steps['timestamp']) < 0) {
      $this->refuse($this->t('The date for @batch is before the eggs were set.', ['@batch' => $name]));
    }
    if ((int) $steps['clear'] + (int) $steps['stopped'] + (int) $steps['hatched'] > $data['left']) {
      $this->refuse($this->t('That is more eggs than @batch has left, which is @left.', [
        '@batch' => $name,
        '@left' => $data['left'],
      ]));
    }
    return $steps;
  }

  /**
   * Check a new batch.
   */
  protected function validateSet(array $set, int $now): array {
    $storage = $this->entityTypeManager->getStorage('asset');
    $new = $this->t('the new batch');
    $eggs = $this->number($set['eggs'] ?? NULL, (string) $new, 'Eggs set');
    if (!$eggs) {
      $this->refuse($this->t('Enter how many eggs you set.'));
    }
    if (!isset($set['flock'])) {
      $this->refuse($this->t('Choose the flock that laid the eggs.'));
    }
    $flock = is_scalar($set['flock']) ? $storage->load($set['flock']) : NULL;
    if (!$flock instanceof AssetInterface || $flock->bundle() !== 'group' || !$flock->access('view', $this->currentUser)) {
      $this->refuse($this->t('The flock that laid the eggs no longer exists, or you may not see it.'));
    }
    if (!isset($set['breed'])) {
      $this->refuse($this->t('Choose the breed of the eggs. It decides when they are due.'));
    }
    $schedule = is_string($set['breed']) ? $this->breeds->load()[$set['breed']] ?? NULL : NULL;
    if (!$schedule) {
      $this->refuse($this->t('The breed settings changed after this was entered. Reload the page and choose the breed again.'));
    }
    $incubator = NULL;
    if (isset($set['incubator'])) {
      $incubator = is_scalar($set['incubator']) ? $storage->load($set['incubator']) : NULL;
      if (!$incubator instanceof AssetInterface || !$incubator->get('is_location')->value || !$incubator->access('view', $this->currentUser)) {
        $this->refuse($this->t('That incubator no longer exists, or you may not see it.'));
      }
    }
    $timestamp = $this->date($set['date'] ?? NULL, $now, (string) $new);
    if (EggBatches::days($timestamp, $now) > self::MAX_AGE) {
      $this->refuse($this->t('The set date is more than @days days ago. Check the month and year.', ['@days' => self::MAX_AGE]));
    }
    return [
      'flock' => $flock,
      'breed' => $set['breed'],
      'schedule' => $schedule,
      'eggs' => $eggs,
      'incubator' => $incubator,
      'timestamp' => $timestamp,
    ];
  }

  /**
   * Read a date. Today keeps the time of entry, and an earlier day is at noon.
   */
  protected function date(mixed $date, int $now, string $name): int {
    if ($date === NULL || $date === date('Y-m-d', $now)) {
      return $now;
    }
    $day = is_string($date) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $date) : FALSE;
    if (!$day || $day->format('Y-m-d') !== $date) {
      $this->refuse($this->t('The date for @name could not be read.', ['@name' => $name]));
    }
    $noon = $day->setTime(12, 0)->getTimestamp();
    if ($noon > $now) {
      $this->refuse($this->t('The date for @name is in the future.', ['@name' => $name]));
    }
    return $noon;
  }

  /**
   * Save a new batch and the steps that will be due.
   */
  protected function saveSet(array $set): LogInterface {
    ['flock' => $flock, 'breed' => $breed, 'schedule' => $schedule, 'eggs' => $eggs, 'timestamp' => $timestamp] = $set;
    $batch = Asset::create([
      'type' => 'egg_batch',
      'name' => $this->trimString("$breed from {$flock->label()}, set " . date('M j, Y', $timestamp), 255),
      'egg_breed' => $this->createOrLoadTerm($breed, 'animal_type'),
      'parent' => [$flock],
    ]);
    $this->validateAndSave($batch);
    $log = $this->saveLog($batch, 'set', $timestamp, "Set $eggs eggs: {$batch->label()}", [
      $this->countQuantity(EggBatches::EGGS, $eggs, 'eggs'),
    ], $set['incubator'] ? ['location' => [$set['incubator']], 'is_movement' => TRUE] : []);

    // Due dates count calendar days, so a clock change doesn't move them.
    $day_zero = (new \DateTimeImmutable('@' . $timestamp))
      ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
      ->setTime(12, 0);
    $names = ['candle' => 'Candle', 'lockdown' => 'Move to hatcher', 'hatch' => 'Hatch due'];
    foreach ($names as $step => $name) {
      $due = $day_zero->modify("+{$schedule[$step]} days")->getTimestamp();
      $this->saveLog($batch, $step, $due, "$name: {$batch->label()}", [], ['status' => 'pending']);
    }
    return $log;
  }

  /**
   * Save what was entered for one batch.
   *
   * Eggs removed while moving to the hatcher are part of that step. A step that
   * was skipped is abandoned, so it doesn't stay on the list of open tasks.
   *
   * @return \Drupal\log\Entity\LogInterface[]
   *   The logs for the steps that were done.
   */
  protected function saveSteps(array $steps): array {
    ['data' => $data, 'timestamp' => $timestamp, 'clear' => $clear, 'stopped' => $stopped, 'hatched' => $hatched] = $steps;
    $batch = $data['batch'];
    $logs = [];

    $removed = [];
    $found = [];
    if ($clear !== NULL) {
      $removed[] = $this->countQuantity(EggBatches::CLEAR, $clear, 'eggs');
      $found[] = "$clear clear";
    }
    if ($stopped !== NULL) {
      $removed[] = $this->countQuantity(EggBatches::STOPPED, $stopped, 'eggs');
      $found[] = "$stopped stopped growing";
    }
    $summary = $found ? ', ' . implode(', ', $found) : '';
    if ($steps['moved']) {
      $logs[] = $this->finishStep($data, 'lockdown', $timestamp, "Moved to hatcher: {$batch->label()}$summary", $removed);
      $this->abandon($data, ['candle']);
    }
    elseif ($removed) {
      $logs[] = $this->finishStep($data, 'candle', $timestamp, "Candled: {$batch->label()}$summary", $removed);
    }

    if ($hatched !== NULL) {
      $assets = [$batch];
      $inventory = [];
      if ($hatched > 0) {
        $young = $this->young($batch, $timestamp);
        $assets[] = $young;
        $inventory = ['inventory_adjustment' => 'increment', 'inventory_asset' => $young];
      }
      $quantities = [$this->countQuantity(EggBatches::HATCHED, $hatched, 'birds', $inventory)];
      $this->abandon($data, ['candle', 'lockdown']);
      if ($steps['more']) {
        $logs[] = $this->saveLog($batch, 'hatch', $timestamp, "Hatched $hatched so far: {$batch->label()}", $quantities, ['asset' => $assets]);
      }
      else {
        $total = $data['hatched'] + $hatched;
        $logs[] = $this->finishStep($data, 'hatch', $timestamp, "Hatched $total of {$data['eggs']}: {$batch->label()}", $quantities, $assets);
        $batch->set('archived', TRUE);
        $this->validateAndSave($batch);
      }
    }
    return $logs;
  }

  /**
   * Mark a step as done, or log it when it isn't pending.
   */
  protected function finishStep(array &$data, string $step, int $timestamp, string $name, array $quantities, array $assets = []): LogInterface {
    $assets = $assets ?: [$data['batch']];
    $log = $data['due'][$step] ?? NULL;
    unset($data['due'][$step]);
    if (!$log) {
      return $this->saveLog($data['batch'], $step, $timestamp, $name, $quantities, ['asset' => $assets]);
    }
    $log->set('name', $this->trimString($name, 255));
    $log->set('timestamp', $timestamp);
    $log->set('asset', $assets);
    $log->set('status', 'done');
    foreach ($quantities as $quantity) {
      $log->get('quantity')->appendItem($quantity);
    }
    $this->validateAndSave($log);
    return $log;
  }

  /**
   * Mark steps that were skipped as abandoned.
   */
  protected function abandon(array &$data, array $steps): void {
    foreach (array_intersect_key($data['due'], array_flip($steps)) as $step => $log) {
      $log->set('status', 'abandoned');
      $this->validateAndSave($log);
      unset($data['due'][$step]);
    }
  }

  /**
   * Get the record of the young from a batch, which is a head count.
   *
   * There is one per batch, however many days the hatch takes.
   */
  protected function young(AssetInterface $batch, int $timestamp): AssetInterface {
    $storage = $this->entityTypeManager->getStorage('asset');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'animal')
      ->condition('parent', $batch->id())
      ->condition('archived', 0)
      ->sort('id')
      ->range(0, 1)
      ->execute();
    if ($ids) {
      return $storage->load(reset($ids));
    }
    $breed = $batch->get('egg_breed')->entity;
    $young = Asset::create([
      'type' => 'animal',
      'name' => $this->trimString("{$breed?->label()}, hatched " . date('M j, Y', $timestamp), 255),
      'animal_type' => $breed,
      'birthdate' => $timestamp,
      'parent' => [$batch],
    ]);
    $this->validateAndSave($young);
    return $young;
  }

  /**
   * Save one log for a batch.
   */
  protected function saveLog(AssetInterface $batch, string $step, int $timestamp, string $name, array $quantities, array $values = []): LogInterface {
    return $this->createLog($values + [
      'type' => 'incubation',
      'incubation_step' => $step,
      'name' => $this->trimString($name, 255),
      'timestamp' => $timestamp,
      'asset' => [$batch],
      'quantity' => $quantities,
    ]);
  }

}
