<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_location\AssetLocationInterface;
use Drupal\fraction\Fraction;
use Drupal\log\Entity\LogInterface;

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
class RoundRecorder extends RecorderBase {

  /**
   * Egg grades and their quantity labels. Reports rely on these labels.
   */
  public const array GRADES = [
    'table' => 'Table eggs',
    'hatching' => 'Hatching eggs',
    'cracked' => 'Cracked eggs',
  ];

  /**
   * Quantity label of the estimated bird count.
   */
  public const string COUNT = 'Estimated birds';

  /**
   * Quantity label of the feed.
   */
  public const string FEED = 'Feed';

  /**
   * How the name of a reported death starts.
   */
  public const string DIED = 'Died';

  /**
   * Kinds of problem.
   */
  public const array PROBLEMS = ['died', 'sick', 'other'];

  public function __construct(
    Connection $database,
    EntityTypeManagerInterface $entity_type_manager,
    AccountInterface $current_user,
    TimeInterface $time,
    protected AssetLocationInterface $assetLocation,
    protected FeedGroups $feedGroups,
    protected BirdRecorder $birdRecorder,
  ) {
    parent::__construct($database, $entity_type_manager, $current_user, $time);
  }

  /**
   * {@inheritdoc}
   */
  public function getQuickId(): string {
    return 'daily_round';
  }

  /**
   * Save a round.
   *
   * A round is saved completely or not at all, and at most once, however often
   * it is sent.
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
    $id = $this->checkId($round);
    ['feed' => $feed, 'flocks' => $entries] = $this->validate($round);
    $timestamp = $this->checkTime($round);
    return $this->saveOnce($id, function () use ($feed, $entries, $timestamp) {
      $logs = array_map(fn (array $entry) => $this->createFeedLog($entry, $timestamp), $feed);
      foreach ($entries as $entry) {
        array_push($logs, ...$this->createLogs($entry, $timestamp));
      }
      if ($feed) {
        $this->feedGroups->remember(array_map(fn (array $entry) => array_column($entry['rows'], 'type', 'row'), array_column($feed, NULL, 'key')));
      }
      return $logs;
    });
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
    $now = $this->checkTime($round);
    $entries = [];
    // The birds that died, to refuse one that is entered twice.
    $entered = [];
    foreach (is_array($flocks) ? $flocks : [] as $asset_id => $values) {
      $flock = $this->entityTypeManager->getStorage('asset')->load($asset_id);
      if (!$flock || $flock->bundle() !== 'group' || !$flock->access('view', $this->currentUser)) {
        $this->refuse($this->t('One of the flocks in this round no longer exists, or you may not see it.'));
      }
      $values = is_array($values) ? $values : [];
      $eggs = [];
      foreach (self::GRADES as $grade => $label) {
        $eggs[$grade] = $this->number($values[$grade] ?? NULL, (string) $flock->label(), $label);
      }
      $eggs = array_filter($eggs, fn (?int $number) => $number !== NULL);
      $count = $this->number($values['count'] ?? NULL, (string) $flock->label(), self::COUNT);
      $problem = $this->problem($values['problem'] ?? NULL, $flock);
      if ($problem && $problem['kind'] === 'died' && $problem['band'] !== '') {
        $problem = $this->death($problem, $flock, $entered, $now);
      }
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
    $problem['number'] = $this->number($problem['number'] ?? NULL, (string) $flock->label(), 'Number of birds');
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
   * Find the banded birds that died.
   *
   * With N birds dead and k of them found by their band, N − k are left to
   * report. The bands that weren't found stay in that report.
   *
   * @return array
   *   The problem. Its key "dead" is what BirdRecorder::saveDeath() takes, and
   *   "open" says whether there is something left to report.
   */
  protected function death(array $problem, AssetInterface $flock, array &$entered, int $now): array {
    [$dead, $unknown] = $this->birdRecorder->checkDeath($problem['band'], $flock, $problem['note'], $entered, $now);
    if (!$dead) {
      return $problem;
    }
    $found = count($dead['birds']);
    if ($problem['number'] !== NULL && $problem['number'] < $found) {
      $this->refuse($this->t('You entered @found bands of birds that died in @flock, but only @number as the number of birds.', [
        '@found' => $found,
        '@flock' => $flock->label(),
        '@number' => $problem['number'],
      ]));
    }
    $left = (int) $problem['number'] - $found;
    return [
      'dead' => $dead,
      'open' => $unknown || $left > 0,
      'band' => implode(', ', $unknown),
      'number' => $left > 0 ? $left : NULL,
    ] + $problem;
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
        'label' => self::FEED,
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
      $logs[] = $this->saveLog('observation', "Estimated count: {$flock->label()}, about $count", [$flock], $timestamp, [$this->countQuantity(self::COUNT, $count, 'birds')]);
    }

    // A bird that died and was found by its band needs nothing more.
    if (isset($problem['dead'])) {
      $logs[] = $this->birdRecorder->saveDeath($problem['dead']);
    }
    // A problem is left pending, so that it stays on the list of open tasks.
    if ($problem && ($problem['open'] ?? TRUE)) {
      $title = ['died' => self::DIED, 'sick' => 'Sick or hurt', 'other' => 'Other problem'][$problem['kind']];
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
   * Save one log.
   *
   * Flocks that share a log may be in different pens, so the log gets a
   * location only when it is about a single flock.
   */
  protected function saveLog(string $type, string $name, array $flocks, int $timestamp, array $quantities, array $values = []): LogInterface {
    return $this->createLog($values + [
      'type' => $type,
      'name' => $this->trimString($name, 255),
      'timestamp' => $timestamp,
      'asset' => $flocks,
      'location' => count($flocks) === 1 ? $this->assetLocation->getLocation($flocks[0], $timestamp) : [],
      'quantity' => $quantities,
    ]);
  }

}
