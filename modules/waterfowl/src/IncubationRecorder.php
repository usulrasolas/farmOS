<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\asset\Entity\Asset;
use Drupal\asset\Entity\AssetInterface;
use Drupal\log\Entity\LogInterface;

/**
 * Saves egg batches, candling and hatches, also those under a parent.
 *
 * An entry looks like this, where a batch, "set" or "brood" can be left out:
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
 *       'brooder' => '1, if what hatched is in the brooder now',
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
 *   'brood' => [
 *     'flock' => (group asset ID, if known),
 *     'breed' => 'Call duck',
 *     'hatched' => '6',
 *     'brooder' => '1',
 *     'date' => '2027-05-02',
 *   ],
 * ]
 * @endcode
 */
class IncubationRecorder extends RecorderBase {

  /**
   * Oldest date accepted for new eggs or a brood, in days.
   *
   * This catches a wrong month or year.
   */
  public const int MAX_AGE = 100;

  public function __construct(
    Connection $database,
    EntityTypeManagerInterface $entity_type_manager,
    AccountInterface $current_user,
    TimeInterface $time,
    Units $units,
    protected Breeds $breeds,
    protected EggBatches $eggBatches,
    protected BirdRegister $birdRegister,
  ) {
    parent::__construct($database, $entity_type_manager, $current_user, $time, $units);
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
      ['batches' => $batches, 'set' => $set, 'brood' => $brood] = $this->validate($entry);
      $logs = [];
      foreach ($batches as $values) {
        array_push($logs, ...$this->saveSteps($values));
      }
      if ($set) {
        $logs[] = $this->saveSet($set);
      }
      if ($brood) {
        $logs[] = $this->saveBrood($brood);
      }
      return $logs;
    });
  }

  /**
   * Check an entry and drop everything that was left blank.
   *
   * @return array
   *   An array with a list called "batches", and "set" and "brood", which may
   *   be NULL.
   *
   * @throws \Drupal\farm_waterfowl\InvalidRoundException
   */
  public function validate(array $entry): array {
    $now = $this->checkTime($entry);
    $batches = [];
    foreach (is_array($entry['batches'] ?? NULL) ? $entry['batches'] : [] as $id => $values) {
      $values = array_filter(is_array($values) ? $values : [], $this->isFilled(...));
      // This is on from the start, so by itself it says nothing.
      if (array_diff_key($values, ['brooder' => TRUE])) {
        $batches[] = $this->validateSteps($id, $values, $now);
      }
    }
    $set = array_filter(is_array($entry['set'] ?? NULL) ? $entry['set'] : [], $this->isFilled(...));
    $brood = array_filter(is_array($entry['brood'] ?? NULL) ? $entry['brood'] : [], $this->isFilled(...));
    if (!$batches && !$set && !$brood) {
      $this->refuse($this->t('Nothing was entered.'));
    }
    return [
      'batches' => $batches,
      'set' => $set ? $this->validateSet($set, $now) : NULL,
      'brood' => $brood ? $this->validateBrood($brood, $now) : NULL,
    ];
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
      'brooder' => isset($values['brooder']),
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
    $flock = $this->flock($set['flock']) ?? $this->refuse($this->t('The flock that laid the eggs no longer exists, or you may not see it.'));
    if (!isset($set['breed'])) {
      $this->refuse($this->t('Choose the breed of the eggs. It decides when they are due.'));
    }
    $schedule = $this->schedule($set['breed']);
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
   * Check young that hatched under a parent.
   */
  protected function validateBrood(array $brood, int $now): array {
    $name = (string) $this->t('the young hatched under a parent');
    $hatched = $this->number($brood['hatched'] ?? NULL, $name, 'Hatched');
    if (!$hatched) {
      $this->refuse($this->t('Enter how many hatched under a parent.'));
    }
    if (!isset($brood['breed'])) {
      $this->refuse($this->t('Choose the breed of the young that hatched under a parent.'));
    }
    $this->schedule($brood['breed']);
    $flock = NULL;
    if (isset($brood['flock'])) {
      $flock = $this->flock($brood['flock']) ?? $this->refuse($this->t('The flock or pair that hatched the young no longer exists, or you may not see it.'));
    }
    $timestamp = $this->date($brood['date'] ?? NULL, $now, $name);
    if (EggBatches::days($timestamp, $now) > self::MAX_AGE) {
      $this->refuse($this->t('The hatch date is more than @days days ago. Check the month and year.', ['@days' => self::MAX_AGE]));
    }
    return [
      'flock' => $flock,
      'breed' => $brood['breed'],
      'hatched' => $hatched,
      'brooder' => isset($brood['brooder']),
      'timestamp' => $timestamp,
    ];
  }

  /**
   * Load a flock that the user may see, or NULL.
   */
  protected function flock(mixed $id): ?AssetInterface {
    $flock = is_scalar($id) ? $this->entityTypeManager->getStorage('asset')->load($id) : NULL;
    return $flock instanceof AssetInterface && $flock->bundle() === 'group' && $flock->access('view', $this->currentUser) ? $flock : NULL;
  }

  /**
   * Get the days for a breed, which must be one from the settings.
   */
  protected function schedule(mixed $breed): array {
    return (is_string($breed) ? $this->breeds->load()[$breed] ?? NULL : NULL)
      ?? $this->refuse($this->t('The breed settings changed after this was entered. Reload the page and choose the breed again.'));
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
   * Save young that hatched under a parent.
   *
   * No egg batch is made, because nobody knows how many eggs there were. That
   * keeps these young out of the hatch rates. They start in the place where
   * they are, so being outside already isn't a move that asks for bands.
   */
  protected function saveBrood(array $brood): LogInterface {
    ['flock' => $flock, 'hatched' => $hatched, 'timestamp' => $timestamp] = $brood;
    $young = $this->createYoung($this->createOrLoadTerm($brood['breed'], 'animal_type'), $flock, $timestamp);
    $under = $flock ? $flock->label() : 'a parent';
    $log = $this->saveLog($young, 'hatch', $timestamp, "Hatched $hatched under $under: {$young->label()}", [
      $this->countQuantity(EggBatches::HATCHED, $hatched, 'birds', ['inventory_adjustment' => 'increment', 'inventory_asset' => $young]),
    ]);
    if ($brood['brooder']) {
      $this->createStageLog($young, 'brooder', NULL, $timestamp, "In the brooder: {$young->label()}");
    }
    else {
      $this->createStageLog($young, 'outside', $flock, $timestamp, "Outside with $under: {$young->label()}");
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
      if (isset($young) && $steps['brooder'] && $this->birdRegister->stage($young) !== 'brooder') {
        $logs[] = $this->createStageLog($young, 'brooder', NULL, $timestamp, "In the brooder: {$young->label()}");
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
   * There is one per batch, however many days the hatch takes. Birds that were
   * banded or moved outside since then have their own records.
   */
  protected function young(AssetInterface $batch, int $timestamp): AssetInterface {
    $storage = $this->entityTypeManager->getStorage('asset');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'animal')
      ->condition('parent', $batch->id())
      ->condition('archived', 0)
      ->sort('id')
      ->execute();
    foreach ($storage->loadMultiple($ids) as $animal) {
      if (BirdRegister::band($animal) === NULL && $this->birdRegister->stage($animal) !== 'outside') {
        return $animal;
      }
    }
    return $this->createYoung($batch->get('egg_breed')->entity, $batch, $timestamp);
  }

  /**
   * Create the record of some young, and the reminder to band them.
   */
  protected function createYoung(?EntityInterface $breed, ?AssetInterface $parent, int $timestamp): AssetInterface {
    $young = Asset::create([
      'type' => 'animal',
      'name' => $this->trimString("{$breed?->label()}, hatched " . date('M j, Y', $timestamp), 255),
      'animal_type' => $breed,
      'birthdate' => $timestamp,
      'parent' => $parent ? [$parent] : [],
    ]);
    $this->validateAndSave($young);
    $this->createBandReminder($young, $this->birdRegister->bandingDue($timestamp));
    return $young;
  }

  /**
   * Save one log for a batch, or for young without one.
   */
  protected function saveLog(AssetInterface $asset, string $step, int $timestamp, string $name, array $quantities, array $values = []): LogInterface {
    return $this->createLog($values + [
      'type' => 'incubation',
      'incubation_step' => $step,
      'name' => $this->trimString($name, 255),
      'timestamp' => $timestamp,
      'asset' => [$asset],
      'quantity' => $quantities,
    ]);
  }

}
