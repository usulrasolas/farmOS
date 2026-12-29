<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Html;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Entity\EntityMalformedException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_location\AssetLocationInterface;
use Drupal\farm_quick\Traits\QuickQuantityTrait;
use Drupal\log\Entity\Log;
use Drupal\log\Entity\LogInterface;

/**
 * Saves daily rounds as logs.
 *
 * A round looks like this, where every value is optional:
 * @code
 * [
 *   'id' => 'a UUID that is new for each round',
 *   'timestamp' => 1767052800,
 *   'flocks' => [
 *     (flock asset ID) => [
 *       'table' => '12',
 *       'hatching' => '3',
 *       'cracked' => '1',
 *       'count' => '64',
 *       'problem' => [
 *         'kind' => 'died',
 *         'number' => '1',
 *         'band' => 'A17',
 *         'note' => 'By the pond',
 *       ],
 *     ],
 *   ],
 * ]
 * @endcode
 */
class RoundRecorder {

  use QuickQuantityTrait;
  use StringTranslationTrait;

  /**
   * Largest number accepted, to catch slips such as a repeated digit.
   */
  public const int MAX_NUMBER = 99999;

  /**
   * Egg grades and their quantity labels. Reports rely on these labels.
   */
  public const array GRADES = [
    'table' => 'Table eggs',
    'hatching' => 'Hatching eggs',
    'cracked' => 'Cracked eggs',
  ];

  /**
   * Kinds of problem.
   */
  public const array PROBLEMS = ['died', 'sick', 'other'];

  public function __construct(
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountInterface $currentUser,
    protected TimeInterface $time,
    protected AssetLocationInterface $assetLocation,
  ) {}

  /**
   * The quick form ID recorded on each log.
   */
  public function getQuickId(): string {
    return 'daily_round';
  }

  /**
   * Save a round.
   *
   * Everything is saved in one transaction whose first step claims the round's
   * ID in a table where IDs are unique. So a round is saved completely or not
   * at all, and at most once, however often it is sent.
   *
   * @param array $round
   *   The round, as described on this class.
   *
   * @return \Drupal\log\Entity\LogInterface[]
   *   The new logs. Empty if this round was already saved.
   *
   * @throws \Drupal\farm_waterfowl\InvalidRoundException
   */
  public function record(array $round): array {
    $id = $round['id'] ?? NULL;
    if (!is_string($id) || !Uuid::isValid($id)) {
      $this->refuse($this->t('This round has no valid ID.'));
    }
    $entries = $this->validate($round['flocks'] ?? NULL);

    // Phone clocks can be wrong, and farmOS ignores logs dated in the future.
    $now = $this->time->getCurrentTime();
    $timestamp = is_int($round['timestamp'] ?? NULL) && $round['timestamp'] > 0 ? min($round['timestamp'], $now) : $now;

    $transaction = $this->database->startTransaction();
    try {
      try {
        $this->database->insert('farm_waterfowl_round')->fields([
          'id' => strtolower($id),
          'uid' => $this->currentUser->id(),
          'created' => $now,
        ])->execute();
      }
      catch (IntegrityConstraintViolationException) {
        $transaction->rollBack();
        return [];
      }
      $logs = [];
      foreach ($entries as $entry) {
        array_push($logs, ...$this->createLogs($entry, $timestamp));
      }
      return $logs;
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

  /**
   * Check a round's flocks and drop everything that was left blank.
   *
   * @param mixed $flocks
   *   Values keyed by flock asset ID.
   *
   * @return array
   *   A list of arrays with keys flock, eggs, count and problem.
   *
   * @throws \Drupal\farm_waterfowl\InvalidRoundException
   */
  public function validate(mixed $flocks): array {
    $entries = [];
    foreach (is_array($flocks) ? $flocks : [] as $asset_id => $values) {
      $flock = $this->entityTypeManager->getStorage('asset')->load($asset_id);
      if (!$flock || $flock->bundle() !== 'group' || !$flock->access('view', $this->currentUser)) {
        $this->refuse($this->t('One of the flocks in this round no longer exists, or you may not see it.'));
      }
      $values = is_array($values) ? $values : [];
      $eggs = [];
      foreach (self::GRADES as $grade => $label) {
        $eggs[$grade] = $this->number($values[$grade] ?? NULL, $flock, $label);
      }
      $eggs = array_filter($eggs, fn (?int $number) => $number !== NULL);
      $count = $this->number($values['count'] ?? NULL, $flock, 'Estimated birds');
      $problem = $this->problem($values['problem'] ?? NULL, $flock);
      if ($eggs || $count !== NULL || $problem) {
        $entries[] = [
          'flock' => $flock,
          'eggs' => $eggs,
          'count' => $count,
          'problem' => $problem,
        ];
      }
    }
    if (!$entries) {
      $this->refuse($this->t('Nothing was entered.'));
    }
    return $entries;
  }

  /**
   * Refuse the round, with a message for the user.
   */
  protected function refuse(TranslatableMarkup $message): never {
    throw new InvalidRoundException(Html::decodeEntities((string) $message));
  }

  /**
   * Read a whole number, or NULL if it was left blank.
   */
  protected function number(mixed $value, AssetInterface $flock, string $label): ?int {
    if (is_int($value)) {
      $value = (string) $value;
    }
    $value = is_string($value) ? trim($value) : $value;
    if ($value === NULL || $value === '') {
      return NULL;
    }
    if (!is_string($value) || !ctype_digit($value) || strlen(ltrim($value, '0')) > 5) {
      $this->refuse($this->t('@label for @flock must be a whole number from 0 to @max.', [
        '@label' => $label,
        '@flock' => $flock->label(),
        '@max' => self::MAX_NUMBER,
      ]));
    }
    return (int) $value;
  }

  /**
   * Read a problem, or NULL if there is none.
   */
  protected function problem(mixed $problem, AssetInterface $flock): ?array {
    $problem = is_array($problem) ? $problem : [];
    foreach (['kind', 'band', 'note'] as $key) {
      $value = $problem[$key] ?? '';
      if (!is_string($value)) {
        $this->refuse($this->t('The problem for @flock could not be read.', ['@flock' => $flock->label()]));
      }
      $problem[$key] = trim($value);
    }
    $problem['number'] = $this->number($problem['number'] ?? NULL, $flock, 'Number of birds');
    if ($problem['kind'] === '') {
      if ($problem['band'] === '' && $problem['note'] === '' && $problem['number'] === NULL) {
        return NULL;
      }
      $problem['kind'] = 'other';
    }
    if (!in_array($problem['kind'], self::PROBLEMS, TRUE)) {
      $this->refuse($this->t('The problem for @flock could not be read.', ['@flock' => $flock->label()]));
    }
    return $problem;
  }

  /**
   * Create the logs for one flock.
   *
   * @return \Drupal\log\Entity\LogInterface[]
   *   The saved logs.
   */
  protected function createLogs(array $entry, int $timestamp): array {
    ['flock' => $flock, 'eggs' => $eggs, 'count' => $count, 'problem' => $problem] = $entry;
    $logs = [];

    if ($eggs) {
      $summary = implode(', ', array_map(fn (string $grade, int $number) => "$number $grade", array_keys($eggs), $eggs));
      $quantities = [];
      foreach ($eggs as $grade => $number) {
        $quantities[] = [self::GRADES[$grade], $number, 'eggs'];
      }
      $logs[] = $this->saveLog('harvest', "Eggs: {$flock->label()}, $summary", $flock, $timestamp, $quantities);
    }

    // The count is an estimate. It has no inventory adjustment, because the
    // records of the banded birds are what the farm goes by.
    if ($count !== NULL) {
      $logs[] = $this->saveLog('observation', "Estimated count: {$flock->label()}, about $count", $flock, $timestamp, [['Estimated birds', $count, 'birds']]);
    }

    // A problem is left pending, so that it stays on the list of open tasks.
    if ($problem) {
      $title = ['died' => 'Died', 'sick' => 'Sick or hurt', 'other' => 'Other problem'][$problem['kind']];
      $label = ['died' => 'Birds died', 'sick' => 'Birds sick or hurt', 'other' => 'Birds affected'][$problem['kind']];
      $has_band = $problem['band'] !== '';
      $logs[] = $this->saveLog(
        'observation',
        "$title: {$flock->label()}" . ($has_band ? ", band {$problem['band']}" : ''),
        $flock,
        $timestamp,
        $problem['number'] === NULL ? [] : [[$label, $problem['number'], 'birds']],
        [
          'status' => 'pending',
          'flag' => ['priority'],
          'notes' => [
            'value' => implode("\n\n", array_filter([$has_band ? "Band: {$problem['band']}" : '', $problem['note']], fn (string $line) => $line !== '')),
            'format' => 'default',
          ],
        ],
      );
    }
    return $logs;
  }

  /**
   * Save one log.
   *
   * This doesn't use QuickLogTrait::createLog(), which queues one message per
   * log. Rounds sent in the background would pile those up.
   */
  protected function saveLog(string $type, string $name, AssetInterface $flock, int $timestamp, array $quantities, array $values = []): LogInterface {
    $log = Log::create($values + [
      'type' => $type,
      'name' => $this->trimString($name, 255),
      'timestamp' => $timestamp,
      'asset' => [$flock],
      'location' => $this->assetLocation->getLocation($flock, $timestamp),
      'status' => 'done',
      'quick' => [$this->getQuickId()],
    ]);
    foreach ($quantities as [$label, $number, $units]) {
      $log->get('quantity')->appendItem($this->createQuantity([
        'measure' => 'count',
        'label' => $label,
        // As a fraction, because createQuantity() drops a plain zero.
        'value' => ['numerator' => $number, 'denominator' => 1],
        'units' => $units,
      ], $type));
    }
    $violations = $log->validate();
    if ($violations->count() > 0) {
      throw new EntityMalformedException("The log '$name' failed validation: {$violations->get(0)->getPropertyPath()}: {$violations->get(0)->getMessage()}");
    }
    $log->save();
    return $log;
  }

}
