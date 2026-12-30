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
use Drupal\fraction\Fraction;
use Drupal\log\Entity\Log;
use Drupal\log\Entity\LogInterface;
use Drupal\quantity\Entity\QuantityInterface;

/**
 * Saves daily rounds as logs.
 *
 * A round looks like this, where every value is optional:
 * @code
 * [
 *   'id' => 'a UUID that is new for each round',
 *   'timestamp' => 1767052800,
 *   'feed' => [
 *     (key from FeedGroups) => [
 *       ['amount' => '40.5', 'type' => 'Waterfowl'],
 *       ['amount' => '5', 'type' => 'Scratch'],
 *     ],
 *   ],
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
    protected FeedGroups $feedGroups,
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
    ['feed' => $feed, 'flocks' => $entries] = $this->validate($round);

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
      $logs = array_map(fn (array $entry) => $this->createFeedLog($entry, $timestamp), $feed);
      foreach ($entries as $entry) {
        array_push($logs, ...$this->createLogs($entry, $timestamp));
      }
      if ($feed) {
        $this->feedGroups->remember(array_map(fn (array $entry) => array_column($entry['rows'], 'type', 'row'), array_column($feed, NULL, 'key')));
      }
      return $logs;
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

  /**
   * Check a round and drop everything that was left blank.
   *
   * @param array $round
   *   The round, as described on this class. Only feed and flocks are checked.
   *
   * @return array
   *   An array with two lists. The arrays in "feed" have the keys key, group
   *   and rows. Those in "flocks" have the keys flock, eggs, count and problem.
   *
   * @throws \Drupal\farm_waterfowl\InvalidRoundException
   */
  public function validate(array $round): array {
    $feed = $this->feed($round['feed'] ?? NULL);
    $flocks = $round['flocks'] ?? NULL;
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
    if (!$entries && !$feed) {
      $this->refuse($this->t('Nothing was entered.'));
    }
    return ['feed' => $feed, 'flocks' => $entries];
  }

  /**
   * Read the feed, without the rows that have no amount.
   *
   * The form shows the feed used last as already picked, so a feed without an
   * amount doesn't mean that anything was fed.
   */
  protected function feed(mixed $feed): array {
    $groups = $this->feedGroups->load();
    $feeds = $this->feedGroups->feeds();
    $entries = [];
    foreach (is_array($feed) ? $feed : [] as $key => $rows) {
      // Older pages sent only an amount.
      foreach (is_array($rows) ? $rows : [['amount' => $rows]] as $row => $values) {
        $amount = is_array($values) ? $values['amount'] ?? NULL : $values;
        $type = is_array($values) ? $values['type'] ?? '' : '';
        $amount = is_string($amount) ? trim($amount) : $amount;
        if ($amount === NULL || $amount === '') {
          continue;
        }
        if (!isset($groups[$key]) || ($type !== '' && !in_array($type, $feeds, TRUE))) {
          $this->refuse($this->t('The feed settings changed after this was entered. Reload the page and enter this feed again: @feed', [
            '@feed' => implode(' ', array_filter([$amount, $type], fn (mixed $value) => is_scalar($value) && $value !== '')),
          ]));
        }
        if (!is_string($amount) || !preg_match('/^(\d{1,5}(\.\d{0,3})?|\.\d{1,3})$/D', $amount)) {
          $this->refuse($this->t('Feed for @group must be a number from 0 to @max, such as 12.5.', [
            '@group' => $groups[$key]['name'],
            '@max' => self::MAX_NUMBER,
          ]));
        }
        if ($type === '') {
          $this->refuse($this->t('Pick which feed @group had.', ['@group' => $groups[$key]['name']]));
        }
        $entries[$key] ??= ['key' => $key, 'group' => $groups[$key], 'rows' => []];
        $entries[$key]['rows'][] = [
          'row' => $row,
          'type' => $type,
          // Tidy up amounts such as 007, 12. and .50.
          'amount' => rtrim(rtrim(sprintf('%.3F', (float) $amount), '0'), '.'),
        ];
      }
    }
    return array_values($entries);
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
   * Create the log for one feeding group.
   */
  protected function createFeedLog(array $entry, int $timestamp): LogInterface {
    ['group' => $group, 'rows' => $rows] = $entry;
    $quantities = [];
    foreach ($rows as ['type' => $type, 'amount' => $amount]) {
      $fraction = Fraction::createFromDecimal($amount);
      $quantities[] = $this->createQuantity([
        'type' => 'material',
        'measure' => FeedGroups::UNITS[$group['unit']] ?? 'count',
        'label' => 'Feed',
        'value' => [
          'numerator' => $fraction->getNumerator(),
          'denominator' => $fraction->getDenominator(),
        ],
        'units' => $group['unit'],
        'material_type' => [$this->createOrLoadTerm($type, 'material_type')],
      ]);
    }
    $summary = implode(', ', array_map(fn (array $row) => "{$row['amount']} {$group['unit']} {$row['type']}", $rows));
    return $this->saveLog('input', "Feed: {$group['name']}, $summary", $group['flocks'], $timestamp, $quantities);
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
        $quantities[] = $this->countQuantity(self::GRADES[$grade], $number, 'eggs');
      }
      $logs[] = $this->saveLog('harvest', "Eggs: {$flock->label()}, $summary", [$flock], $timestamp, $quantities);
    }

    // The count is an estimate. It has no inventory adjustment, because the
    // records of the banded birds are what the farm goes by.
    if ($count !== NULL) {
      $logs[] = $this->saveLog('observation', "Estimated count: {$flock->label()}, about $count", [$flock], $timestamp, [$this->countQuantity('Estimated birds', $count, 'birds')]);
    }

    // A problem is left pending, so that it stays on the list of open tasks.
    if ($problem) {
      $title = ['died' => 'Died', 'sick' => 'Sick or hurt', 'other' => 'Other problem'][$problem['kind']];
      $label = ['died' => 'Birds died', 'sick' => 'Birds sick or hurt', 'other' => 'Birds affected'][$problem['kind']];
      $has_band = $problem['band'] !== '';
      $logs[] = $this->saveLog(
        'observation',
        "$title: {$flock->label()}" . ($has_band ? ", band {$problem['band']}" : ''),
        [$flock],
        $timestamp,
        $problem['number'] === NULL ? [] : [$this->countQuantity($label, $problem['number'], 'birds')],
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
   * Create a quantity that counts something.
   */
  protected function countQuantity(string $label, int $number, string $units): QuantityInterface {
    return $this->createQuantity([
      'type' => 'standard',
      'measure' => 'count',
      'label' => $label,
      // As a fraction, because createQuantity() drops a plain zero.
      'value' => ['numerator' => $number, 'denominator' => 1],
      'units' => $units,
    ]);
  }

  /**
   * Save one log.
   *
   * Flocks that share a log may be in different pens, so the log gets a
   * location only when it is about a single flock.
   *
   * This doesn't use QuickLogTrait::createLog(), which queues one message per
   * log. Rounds sent in the background would pile those up.
   */
  protected function saveLog(string $type, string $name, array $flocks, int $timestamp, array $quantities, array $values = []): LogInterface {
    $log = Log::create($values + [
      'type' => $type,
      'name' => $this->trimString($name, 255),
      'timestamp' => $timestamp,
      'asset' => $flocks,
      'location' => count($flocks) === 1 ? $this->assetLocation->getLocation($flocks[0], $timestamp) : [],
      'quantity' => $quantities,
      'status' => 'done',
      'quick' => [$this->getQuickId()],
    ]);
    $violations = $log->validate();
    if ($violations->count() > 0) {
      throw new EntityMalformedException("The log '$name' failed validation: {$violations->get(0)->getPropertyPath()}: {$violations->get(0)->getMessage()}");
    }
    $log->save();
    return $log;
  }

}
