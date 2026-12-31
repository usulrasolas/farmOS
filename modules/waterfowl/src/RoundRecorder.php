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
use Drupal\quantity\Entity\QuantityInterface;

/**
 * Saves daily rounds as logs.
 *
 * A round looks like this, where every value is optional:
 * @code
 * [
 *   'id' => 'a UUID that is new for each round',
 *   'timestamp' => 1767052800,
 *   'day' => ['date' => '2025-12-29, if it is about an earlier day'],
 *   'sure' => [(key of a question) => '1, if the answer was yes'],
 *   'doses' => [(log ID of a medicine) => '1, if it was given again'],
 *   'open' => [
 *     (log ID of a report about sick birds) => ['status' => 'better, treated or died'],
 *   ],
 *   'stock' => [
 *     'table' => 'how many table eggs there really are',
 *     'hatching' => 'and how many hatching eggs',
 *     'used_table' => 'how many were used, broken or given away',
 *     'used_hatching' => '2',
 *     'feed' => [(key from Stock::feedKey()) => 'how many lb there really are'],
 *   ],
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
 *         'cause' => 'predator',
 *         'keep' => 'yes, to leave the birds without bands as they are',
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
   * Quantity label of birds that died, on a report that is still open.
   */
  public const string DEATHS = 'Birds died';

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
    protected Reminders $reminders,
    protected EggCheck $eggCheck,
    protected Photos $photos,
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
    // It is checked only once its ID is claimed. A round that was saved already
    // closed its own reports, so by itself it would be refused.
    return $this->saveOnce($id, function () use ($round) {
      ['feed' => $feed, 'flocks' => $entries, 'doses' => $doses, 'open' => $open, 'stock' => $stock] = $this->validate($round);
      $timestamp = $this->day($round);
      $logs = [
        ...array_map(fn (array $dose) => $this->createDoseLog($dose, $timestamp), array_values($doses)),
        ...array_map(fn (array $report) => $this->answerReport($report, $timestamp), array_values($open)),
      ];
      array_push($logs, ...array_map(fn (array $entry) => $this->createFeedLog($entry, $timestamp), $feed));
      foreach ($entries as $entry) {
        array_push($logs, ...$this->createLogs($entry, $timestamp));
      }
      array_push($logs, ...$this->createStockLogs($stock, $timestamp));
      if ($feed) {
        $this->feedGroups->remember(array_map(fn (array $entry) => array_column($entry['rows'], 'type', 'row'), array_column($feed, NULL, 'key')));
      }
      return $logs;
    });
  }

  /**
   * Find out whether something in a round has to be asked before it is saved.
   *
   * Saving doesn't ask by itself. A round that was saved already isn't asked
   * about, because the phone only waits to hear that.
   *
   * @return array|null
   *   A question from EggCheck::question(), or NULL.
   *
   * @throws \Drupal\farm_waterfowl\InvalidRoundException
   */
  public function question(array $round): ?array {
    if (isset($round['id']) && $this->wasSaved($this->checkId($round))) {
      return NULL;
    }
    $sure = array_filter(is_array($round['sure'] ?? NULL) ? $round['sure'] : [], $this->isFilled(...));
    return $this->eggCheck->question($this->validate($round)['flocks'], $this->day($round), $this->time->getCurrentTime(), $sure);
  }

  /**
   * Check a round and drop everything that was left blank.
   *
   * @param array $round
   *   The round, as described on this class. The ID isn't checked.
   *
   * @return array
   *   An array with five lists. The arrays in "feed" have the keys key, group
   *   and rows. Those in "flocks" have the keys flock, eggs, count and problem.
   *   Those in "doses" and "open" are from Reminders, the last with a status.
   *   "stock" has the lists left, used and feed, with amounts by kind or feed.
   *
   * @throws \Drupal\farm_waterfowl\InvalidRoundException
   */
  public function validate(array $round): array {
    $feed = $this->feed($round['feed'] ?? NULL);
    $flocks = $round['flocks'] ?? NULL;
    $now = $this->day($round);
    $entries = [];
    // The birds that died, to refuse one that is entered twice.
    $entered = [];
    // How many without bands died, keyed by flock.
    $taken = [];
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
      if ($problem && $problem['kind'] === 'died') {
        $problem = $this->death($problem, $flock, $entered, $taken, $now);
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
    $filled = fn (mixed $values): array => array_filter(is_array($values) ? $values : [], $this->isFilled(...));
    $doses = [];
    $given = $filled($round['doses'] ?? NULL);
    // As of the time of entry, because a phone may send it a day later, or as
    // of the day that the round is about.
    $listed = $given ? $this->reminders->doses($this->checkTime($round)) + $this->reminders->doses($now) : [];
    foreach (array_keys($given) as $id) {
      $doses[] = $listed[$id]
        ?? $this->refuse($this->t('That medicine doesn’t go on today. Look at the Medicine form.'));
    }
    $open = [];
    foreach (array_filter(array_map($filled, $filled($round['open'] ?? NULL))) as $id => $values) {
      $report = $this->reminders->sick()[$id] ?? NULL;
      if (!$report || !$report['log']->access('update', $this->currentUser)) {
        $this->refuse($this->t('A report about sick birds was closed by somebody else, or you may not change it. Reload the page.'));
      }
      if (!in_array($values['status'] ?? NULL, ['better', 'treated', 'died'], TRUE)) {
        $this->refuse($this->t('How the birds in @flock are could not be read.', ['@flock' => $report['flock']->label()]));
      }
      if ($values['status'] === 'died') {
        // From here on it is a death like any other.
        $problem = ['kind' => 'died', 'cause' => '', 'keep' => ''] + array_intersect_key($report, ['number' => 0, 'band' => 0, 'note' => 0]);
        $entries[] = ['flock' => $report['flock'], 'eggs' => [], 'count' => NULL, 'problem' => $this->death($problem, $report['flock'], $entered, $taken, $now)];
      }
      $open[] = ['status' => $values['status']] + $report;
    }
    $stock = $this->stock($filled($round['stock'] ?? NULL));
    if (!$entries && !$feed && !$doses && !$open && !array_filter($stock)) {
      $this->refuse($this->t('Nothing was entered.'));
    }
    return ['feed' => $feed, 'flocks' => $entries, 'doses' => $doses, 'open' => $open, 'stock' => $stock];
  }

  /**
   * Get the time that a round is about.
   *
   * That is the time of entry, or noon of an earlier day. A box that is left
   * blank for that day stays a gap, as for any other day.
   */
  protected function day(array $round): int {
    $now = $this->checkTime($round);
    $date = is_array($round['day'] ?? NULL) ? $round['day']['date'] ?? NULL : NULL;
    $timestamp = $this->date($this->isFilled($date) ? $date : NULL, $now, 'this round');
    if ($timestamp < $now - 366 * 86400) {
      $this->refuse($this->t('That day is more than a year ago. Check the year.'));
    }
    return $timestamp;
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
        if (!$this->isWeight($amount)) {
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
          'amount' => $this->weight($amount),
        ];
      }
    }
    return array_values($entries);
  }

  /**
   * Check if an amount of feed can be read.
   */
  protected function isWeight(mixed $amount): bool {
    return is_string($amount) && preg_match('/^(\d{1,5}(\.\d{0,3})?|\.\d{1,3})$/D', $amount);
  }

  /**
   * Tidy up an amount such as 007, 12. or .50.
   */
  protected function weight(string $amount): string {
    return rtrim(rtrim(sprintf('%.3F', (float) $amount), '0'), '.');
  }

  /**
   * Read what is left or was used.
   */
  protected function stock(array $values): array {
    $stock = ['left' => [], 'used' => [], 'feed' => []];
    foreach (Stock::ON_HAND as $kind => $label) {
      $stock['left'][$kind] = $this->number($values[$kind] ?? NULL, (string) $this->t('what is left'), $label);
      $stock['used'][$kind] = $this->number($values["used_$kind"] ?? NULL, (string) $this->t('what was used'), Stock::USED[$kind]) ?: NULL;
    }
    $feeds = [];
    foreach ($this->feedGroups->feeds() as $feed) {
      $feeds[Stock::feedKey($feed)] = $feed;
    }
    foreach (array_filter(is_array($values['feed'] ?? NULL) ? $values['feed'] : [], $this->isFilled(...)) as $key => $amount) {
      $amount = is_string($amount) ? trim($amount) : $amount;
      if (!isset($feeds[$key])) {
        $this->refuse($this->t('The feed settings changed after this was entered. Reload the page and enter the feed that is left again.'));
      }
      if (!$this->isWeight($amount)) {
        $this->refuse($this->t('What is left of @feed must be a number from 0 to @max, such as 12.5.', ['@feed' => $feeds[$key], '@max' => self::MAX_NUMBER]));
      }
      $stock['feed'][$feeds[$key]] = $this->weight($amount);
    }
    return array_map(fn (array $part) => array_filter($part, fn (int|string|null $amount) => $amount !== NULL), $stock);
  }

  /**
   * Create the logs with what is left and what was used.
   */
  protected function createStockLogs(array $stock, int $timestamp): array {
    $logs = [];
    foreach (['used' => Stock::USED, 'left' => Stock::ON_HAND] as $part => $labels) {
      $quantities = $parts = [];
      foreach ($stock[$part] as $kind => $number) {
        $quantities[] = $this->countQuantity($labels[$kind], $number, 'eggs');
        $parts[] = "$number " . RoundNames::stockEggs($labels[$kind], $number);
      }
      foreach ($part === 'left' ? $stock['feed'] : [] as $feed => $amount) {
        $quantities[] = $this->feedQuantity(Stock::FEED, $amount, Purchases::UNIT, (string) $feed);
        $parts[] = "$amount " . Purchases::UNIT . " $feed";
      }
      if ($quantities) {
        $logs[] = $this->saveLog('observation', RoundNames::stock($part === 'used', $parts), [], $timestamp, $quantities);
      }
    }
    return $logs;
  }

  /**
   * Create an amount of some feed.
   */
  protected function feedQuantity(string $label, string $amount, string $unit, string $feed): QuantityInterface {
    $fraction = Fraction::createFromDecimal($amount);
    return $this->createQuantity([
      'type' => 'material',
      'measure' => FeedGroups::UNITS[$unit] ?? 'count',
      'label' => $label,
      'value' => [
        'numerator' => $fraction->getNumerator(),
        'denominator' => $fraction->getDenominator(),
      ],
      'units' => $unit,
      'material_type' => [$this->createOrLoadTerm($feed, 'material_type')],
    ]);
  }

  /**
   * Read a problem, or NULL if there is none.
   */
  protected function problem(mixed $problem, AssetInterface $flock): ?array {
    $problem = is_array($problem) ? $problem : [];
    foreach (['kind', 'band', 'note', 'cause', 'keep'] as $key) {
      $value = $problem[$key] ?? '';
      if (!is_string($value)) {
        $this->refuse($this->t('The problem for @flock could not be read.', ['@flock' => $flock->label()]));
      }
      $problem[$key] = trim($value);
    }
    $problem['number'] = $this->number($problem['number'] ?? NULL, (string) $flock->label(), 'Number of birds');
    $problem['photo'] = $this->photos->read($problem['photo'] ?? NULL);
    if ($problem['kind'] === '') {
      if ($problem['band'] === '' && $problem['note'] === '' && $problem['number'] === NULL && $problem['photo'] === NULL) {
        return NULL;
      }
      $problem['kind'] = 'other';
    }
    if (!in_array($problem['kind'], self::PROBLEMS, TRUE) || ($problem['cause'] !== '' && !isset(BirdRecorder::causes()[$problem['cause']]))) {
      $this->refuse($this->t('The problem for @flock could not be read.', ['@flock' => $flock->label()]));
    }
    return $problem;
  }

  /**
   * Find the birds that died.
   *
   * With N birds dead, k of them found by their band and u bands that weren't
   * found, N − k − u have no band. A single bird is meant if nothing says how
   * many. Of those without a band, as many as are on record come off the head
   * count, unless the user said not to. What is left is reported.
   *
   * @return array
   *   The problem. Its keys "dead" and "unbanded" are what
   *   BirdRecorder::saveDeath() and saveUnbandedDeath() take, and
   *   "open" says whether there is something left to report.
   */
  protected function death(array $problem, AssetInterface $flock, array &$entered, array &$taken, int $now): array {
    $cause = $problem['cause'];
    [$dead, $unknown] = $problem['band'] === '' ? [NULL, []] : $this->birdRecorder->checkDeath($problem['band'], $flock, $problem['note'], $entered, $now, $cause);
    $found = $dead ? count($dead['birds']) : 0;
    if ($problem['number'] !== NULL && $problem['number'] < $found) {
      $this->refuse($this->t('You entered @found bands of birds that died in @flock, but only @number as the number of birds.', [
        '@found' => $found,
        '@flock' => $flock->label(),
        '@number' => $problem['number'],
      ]));
    }
    $left = ($problem['number'] ?? ($problem['band'] === '' ? 1 : 0)) - $found;
    $without = $problem['keep'] === '' ? $left - count($unknown) : 0;
    $unbanded = $without > 0 ? $this->birdRecorder->checkUnbandedDeath($flock, $without, $problem['note'], $taken, $now, $cause) : NULL;
    $left -= $unbanded['number'] ?? 0;
    if (!$dead && !$unbanded) {
      return $problem;
    }
    return [
      'dead' => $dead,
      'unbanded' => $unbanded,
      'open' => $unknown || $left > 0,
      'band' => implode(', ', $unknown),
      'number' => $left > 0 ? $left : NULL,
    ] + $problem;
  }

  /**
   * Create the log that a dose was given.
   *
   * This changes no hold. The days on the Medicine form decide that.
   */
  protected function createDoseLog(array $dose, int $timestamp): LogInterface {
    ['treatment' => $treatment, 'birds' => $birds] = $dose;
    return $this->saveLog('observation', Reminders::DOSE . ": {$treatment['product']}, $birds", array_values($treatment['targets']), $timestamp, [], [
      'notes' => ['value' => $treatment['dose'], 'format' => 'default'],
    ]);
  }

  /**
   * Write in a report how the birds are, and close it unless they are treated.
   */
  protected function answerReport(array $report, int $timestamp): LogInterface {
    $log = $report['log'];
    $what = ['better' => 'Better', 'treated' => 'Treated', 'died' => 'Died'][$report['status']];
    $log->set('notes', [
      'value' => ltrim($log->get('notes')->value . "\n\n$what " . date('M j', $timestamp) . '.'),
      'format' => $log->get('notes')->format ?? 'default',
    ]);
    if ($report['status'] !== 'treated') {
      $log->set('status', 'done');
    }
    $log->setNewRevision(TRUE);
    $this->validateAndSave($log);
    return $log;
  }

  /**
   * Create the log for one feeding group.
   */
  protected function createFeedLog(array $entry, int $timestamp): LogInterface {
    ['group' => $group, 'rows' => $rows] = $entry;
    $quantities = [];
    foreach ($rows as ['type' => $type, 'amount' => $amount]) {
      $quantities[] = $this->feedQuantity(self::FEED, $amount, $group['unit'], $type);
    }
    $feeds = array_map(fn (array $row) => "{$row['amount']} {$group['unit']} {$row['type']}", $rows);
    return $this->saveLog('input', RoundNames::feed($group['name'], $feeds), $group['flocks'], $timestamp, $quantities);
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
      $quantities = [];
      foreach ($eggs as $grade => $number) {
        $quantities[] = $this->countQuantity(self::GRADES[$grade], $number, 'eggs');
      }
      $logs[] = $this->saveLog('harvest', RoundNames::eggs((string) $flock->label(), $eggs), [$flock], $timestamp, $quantities);
    }

    // The count is an estimate. It has no inventory adjustment, because the
    // records of the banded birds are what the farm goes by.
    if ($count !== NULL) {
      $logs[] = $this->saveLog('observation', RoundNames::count((string) $flock->label(), $count), [$flock], $timestamp, [$this->countQuantity(self::COUNT, $count, 'birds')]);
    }

    $before = count($logs);
    // A bird that died and was found by its band needs nothing more.
    if (isset($problem['dead'])) {
      $logs[] = $this->birdRecorder->saveDeath($problem['dead']);
    }
    if (isset($problem['unbanded'])) {
      $logs[] = $this->birdRecorder->saveUnbandedDeath($problem['unbanded']);
    }
    // A problem is left pending, so that it stays on the list of open tasks.
    if ($problem && ($problem['open'] ?? TRUE)) {
      $title = ['died' => self::DIED, 'sick' => Reminders::SICK, 'other' => 'Other problem'][$problem['kind']];
      $label = ['died' => self::DEATHS, 'sick' => 'Birds sick or hurt', 'other' => 'Birds affected'][$problem['kind']];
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
          'loss_cause' => $problem['kind'] === 'died' && $problem['cause'] !== '' ? $problem['cause'] : NULL,
          'notes' => [
            'value' => implode("\n\n", array_filter([$has_band ? "Band: {$problem['band']}" : '', $problem['note']], fn (string $line) => $line !== '')),
            'format' => 'default',
          ],
        ],
      );
    }
    // The last one is the report that is still open, if there is one.
    if (isset($problem['photo']) && count($logs) > $before) {
      $log = end($logs);
      $this->photos->add($log, $problem['photo']);
      $this->validateAndSave($log);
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
