<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_quick\Traits\QuickStringTrait;

/**
 * Collects what there is to do, for the daily round and the dashboard.
 *
 * Every line opens the form where it is done. A line is only there for those
 * who may open that form. Nothing here has to be answered.
 */
class Reminders {

  use QuickStringTrait;
  use StringTranslationTrait;

  /**
   * How the name of a report about sick birds starts.
   */
  public const string SICK = 'Sick or hurt';

  /**
   * How the name of the log of one dose starts.
   */
  public const string DOSE = 'Dose given';

  /**
   * On how many of the last 7 days a flock has eggs, to ask about a blank.
   */
  protected const int USUAL = 4;

  /**
   * How many days ahead the dashboard lists tasks.
   */
  protected const int AHEAD = 14;

  public function __construct(
    protected HatchReminders $hatchReminders,
    protected Sales $sales,
    protected BirdRegister $register,
    protected FlockList $flockList,
    protected FlockReports $reports,
    protected Holds $holds,
    protected Stock $stock,
    protected BackupCheck $backupCheck,
    protected LossWatch $lossWatch,
    protected Night $night,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountInterface $currentUser,
    protected TimeInterface $time,
  ) {}

  /**
   * List all reminders as links, with the most urgent kinds first.
   *
   * @param bool $on_round
   *   Whether they are for the daily round. There it can be seen which eggs
   *   aren't entered yet today.
   */
  public function build(bool $on_round = TRUE): array {
    $now = $this->time->getCurrentTime();
    $night = $on_round ? NULL : $this->night->read();
    $urgent = array_filter([
      $this->lossWatch->warning(),
      $on_round ? NULL : $this->backupCheck->warning(),
      $night && $night['dark'] && !$night['log'] ? $this->t('Are the birds shut in? The sun set at @time.', ['@time' => date('g:i A', $night['sunset'])]) : NULL,
    ]);
    return [
      ...array_map(fn ($line) => ['#markup' => $line], array_values($urgent)),
      ...$this->hatchReminders->build(),
      ...$this->promises(),
      ...($on_round ? [] : $this->care()),
      ...$this->birds(),
      ...$this->lowFeed(),
      ...$this->eggDrops(),
      ...($on_round && (int) date('G', $now) >= 12 ? [] : $this->noEggs($now)),
    ];
  }

  /**
   * List tasks that are late or come up in two weeks, for the dashboard.
   *
   * What the reminders already say isn't listed again. Each opens the form
   * where it is done, or the log if no form is about it.
   */
  public function comingUp(): array {
    $now = $this->time->getCurrentTime();
    $storage = $this->entityTypeManager->getStorage('log');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('status', 'pending')
      ->condition('timestamp', (int) strtotime(HoldMath::addDays(Holds::day($now), self::AHEAD) . ' 23:59:59'), '<=')
      ->sort('timestamp')
      ->sort('id')
      ->range(0, 100)
      ->execute();
    $lines = [];
    foreach ($storage->loadMultiple($ids) as $log) {
      $near = EggBatches::days($now, (int) $log->get('timestamp')->value) <= 1;
      $forms = array_column($log->get('quick')->getValue(), 'value');
      $url = NULL;
      if (in_array($log->bundle(), ['incubation', Sales::TYPE], TRUE)) {
        // These have a reminder from the day before.
        if ($near) {
          continue;
        }
        $batch = $log->get('asset')->target_id;
        $url = match (TRUE) {
          $log->bundle() === Sales::TYPE => $this->url('/quick/sales'),
          $log->get('incubation_step')->value === 'band' => $this->url('/quick/birds'),
          default => $this->url('/quick/incubation', ['fragment' => "batch-$batch"]),
        };
      }
      elseif (in_array('daily_round', $forms, TRUE) && str_starts_with((string) $log->label(), self::SICK . ':')) {
        continue;
      }
      $lines[] = [
        '#type' => 'link',
        '#title' => $this->t('@day: @task', ['@day' => Holds::format(Holds::day((int) $log->get('timestamp')->value)), '@task' => $log->label()]),
        '#url' => $url ?? $log->toUrl(),
      ];
    }
    return $lines;
  }

  /**
   * Get the URL of a form, or NULL if the user may not open it.
   */
  protected function url(string $path, array $options = []): ?Url {
    $url = Url::fromUserInput($path, $options);
    // The path has no route if the form was turned off.
    return $url->isRouted() && $url->access($this->currentUser) ? $url : NULL;
  }

  /**
   * List what was promised for today or earlier.
   */
  protected function promises(): array {
    if (!$url = $this->url('/quick/sales')) {
      return [];
    }
    $today = Holds::day($this->time->getCurrentTime());
    $lines = [];
    foreach ($this->sales->promised() as ['log' => $log]) {
      $day = Holds::day((int) $log->get('timestamp')->value);
      if ($day <= $today) {
        $lines[] = [
          '#type' => 'link',
          '#title' => $this->t('@day: @promise', ['@day' => Holds::format($day), '@promise' => $log->label()]),
          '#url' => $url,
        ];
      }
    }
    return $lines;
  }

  /**
   * Say on the dashboard that there are doses to give and sick birds to check.
   */
  protected function care(): array {
    if (!$url = $this->url('/quick/daily_round')) {
      return [];
    }
    $doses = array_filter($this->doses(), fn (array $dose) => $dose['given'] === NULL);
    $sick = $this->sick();
    return array_filter([
      $doses ? ['#type' => 'link', '#title' => $this->formatPlural(count($doses), 'Dose to give: @first', '@count medicines to give today', ['@first' => reset($doses)['text']]), '#url' => $url] : NULL,
      $sick ? ['#type' => 'link', '#title' => $this->formatPlural(count($sick), 'Sick or hurt: @first', '@count reports of sick or hurt birds', ['@first' => reset($sick)['text']]), '#url' => $url] : NULL,
    ]);
  }

  /**
   * List young that may be ready for bands, and flocks that need a band check.
   */
  protected function birds(): array {
    if (!$birds = $this->url('/quick/birds')) {
      return [];
    }
    $reminders = [];
    $now = $this->time->getCurrentTime();
    foreach ($this->register->young($now) as $data) {
      if (BirdRegister::isDue($data, $now)) {
        $reminders[] = [
          '#type' => 'link',
          '#title' => $this->t('Time to band? @young, @number without bands', [
            '@young' => $data['young']->label(),
            '@number' => $data['number'],
          ]),
          '#url' => $birds,
        ];
      }
    }
    foreach ($this->flockList->load() as ['flock' => $flock]) {
      if ($difference = $this->register->difference($flock, $now)) {
        $reminders[] = [
          '#type' => 'link',
          '#title' => $this->formatPlural(
            $difference['counts'],
            'Band check? @flock: @recorded on record, but the last count was @counted',
            'Band check? @flock: @recorded on record, but @count counts average @counted',
            [
              '@flock' => $flock->label(),
              '@recorded' => array_sum($this->register->total($flock, $now, $now)),
              '@counted' => round($difference['counted'], 1),
            ],
          ),
          '#url' => Url::fromUserInput('/quick/band_check'),
        ];
      }
    }
    return $reminders;
  }

  /**
   * Say which feed lasts for only some more days.
   */
  protected function lowFeed(): array {
    if (!$url = $this->url('/quick/purchases') ?? $this->url('/quick/daily_round')) {
      return [];
    }
    $lines = [];
    foreach ($this->stock->feed() as $feed => ['days' => $days]) {
      if ($days !== NULL && $days <= Stock::LOW) {
        $lines[] = [
          '#type' => 'link',
          '#title' => $days < 0.5
            ? $this->t('Feed runs low? @feed is about finished', ['@feed' => $feed])
            : $this->formatPlural((int) round($days), 'Feed runs low? @feed, enough for about 1 day', 'Feed runs low? @feed, enough for about @count days', ['@feed' => $feed]),
          '#url' => $url,
        ];
      }
    }
    return $lines;
  }

  /**
   * List the flocks whose eggs dropped more than they usually go up and down.
   */
  protected function eggDrops(): array {
    if (!$url = $this->url('/farm/waterfowl/reports')) {
      return [];
    }
    $now = $this->time->getCurrentTime();
    $today = Holds::day($now);
    $lines = [];
    foreach ($this->eggs(20, $now) as $eggs) {
      if ($eggs['name'] !== '' && $drop = EggMath::drop($eggs['days'], $today)) {
        $lines[] = [
          '#type' => 'link',
          '#title' => $this->t('Fewer eggs? @flock: @recent a day in the last @number entries, @before a day before', [
            '@flock' => $eggs['name'],
            '@number' => EggMath::RECENT,
            '@recent' => ReportMath::format($drop['recent']),
            '@before' => ReportMath::format($drop['before']),
          ]),
          '#url' => $url,
        ];
      }
    }
    return $lines;
  }

  /**
   * Ask about flocks that are gathered from most days and have no entry yet.
   *
   * Until noon that is about yesterday, and after it about today. What isn't
   * known any more is just left blank.
   */
  public function noEggs(int $now): array {
    if (!$url = $this->url('/quick/daily_round')) {
      return [];
    }
    $morning = (int) date('G', $now) < 12;
    $day = HoldMath::addDays(Holds::day($now), $morning ? -1 : 0);
    $from = HoldMath::addDays($day, -7);
    $names = [];
    foreach ($this->eggs(9, $now) as $eggs) {
      $usual = array_filter(array_keys($eggs['days']), fn (string $entry) => $entry >= $from && $entry < $day);
      if ($eggs['name'] !== '' && !isset($eggs['days'][$day]) && count($usual) >= self::USUAL) {
        $names[] = $eggs['name'];
      }
    }
    $values = ['@flocks' => implode(', ', $names)];
    return $names ? [
      [
        '#type' => 'link',
        '#title' => $morning ? $this->t('No eggs entered for yesterday: @flocks', $values) : $this->t('No eggs entered yet today: @flocks', $values),
        '#url' => $url,
      ],
    ] : [];
  }

  /**
   * Get the eggs of each flock by day, for the last days.
   */
  protected function eggs(int $days, int $now): array {
    return $this->reports->eggs((int) strtotime(HoldMath::addDays(Holds::day($now), -$days) . ' 00:00'), $now);
  }

  /**
   * List the medicines that go on today, or on the day of another time.
   *
   * The first dose was given when the medicine was entered, so it starts the
   * day after that.
   *
   * @return array
   *   Arrays keyed by the ID of the medicine's log, with the keys treatment,
   *   text and given (when it was last given today, or NULL).
   */
  public function doses(?int $now = NULL): array {
    $now ??= $this->time->getCurrentTime();
    $today = Holds::day($now);
    $given = [];
    $doses = [];
    foreach ($this->holds->treatments() as $id => $treatment) {
      if ($treatment['start'] >= $today || ($treatment['last'] !== NULL && $treatment['last'] < $today) || $treatment['cleared'] !== NULL) {
        continue;
      }
      $given = $given ?: $this->given($now) + [0 => 0];
      $birds = $this->birdNames($treatment);
      $time = $given[$this->trimString(self::DOSE . ": {$treatment['product']}, $birds", 255)] ?? NULL;
      $doses[$id] = [
        'treatment' => $treatment,
        'birds' => $birds,
        'given' => $time,
        'text' => implode(' ', array_filter([
          $treatment['product'] . ($treatment['dose'] === '' ? '' : ", {$treatment['dose']}") . ": $birds.",
          $treatment['last'] === NULL ? $this->t('No last dose entered yet.') : $this->t('Last dose @day.', ['@day' => Holds::format($treatment['last'])]),
          $time === NULL ? NULL : $this->t('Given today at @time.', ['@time' => date('g:i A', $time)]),
        ])),
      ];
    }
    return $doses;
  }

  /**
   * Name the birds that get a medicine.
   */
  protected function birdNames(array $treatment): string {
    $names = array_map(fn (AssetInterface $target) => (string) $target->label(), $treatment['targets']);
    $more = count($names) - 5;
    return implode(', ', array_slice($names, 0, 5)) . ($more > 0 ? ' ' . $this->t('and @count more', ['@count' => $more]) : '');
  }

  /**
   * Get when doses were given today, keyed by the log's name.
   */
  protected function given(int $now): array {
    $given = [];
    foreach ($this->roundLogs(self::DOSE, 'done', (int) strtotime(Holds::day($now) . ' 00:00')) as $log) {
      $given[(string) $log->label()] = (int) $log->get('timestamp')->value;
    }
    return $given;
  }

  /**
   * List the reports of sick or hurt birds that are still open.
   *
   * @return array
   *   Arrays keyed by log ID, with the keys log, flock, number (or NULL), band,
   *   note and text.
   */
  public function sick(): array {
    $reports = [];
    foreach ($this->roundLogs(self::SICK, 'pending') as $id => $log) {
      $flock = $log->get('asset')->referencedEntities()[0] ?? NULL;
      if (!$flock instanceof AssetInterface || $flock->bundle() !== 'group') {
        continue;
      }
      $quantities = $log->get('quantity')->referencedEntities();
      $number = $quantities ? (int) reset($quantities)->get('value')->decimal : NULL;
      $lines = preg_split('/\R+/u', (string) $log->get('notes')->value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
      $band = '';
      if (str_starts_with($lines[0] ?? '', 'Band: ')) {
        $band = substr(array_shift($lines), strlen('Band: '));
      }
      $note = implode(' ', $lines);
      $facts = array_filter([
        (string) $flock->label(),
        $number === NULL ? '' : (string) $this->formatPlural($number, '1 bird', '@count birds'),
        $band === '' ? '' : (string) $this->t('band @band', ['@band' => $band]),
        (string) $this->t('since @day', ['@day' => date('D, M j', (int) $log->get('timestamp')->value)]),
      ], fn (string $fact) => $fact !== '');
      $reports[$id] = [
        'log' => $log,
        'flock' => $flock,
        'number' => $number,
        'band' => $band,
        'note' => $note,
        'text' => implode(', ', $facts) . ($note === '' ? '' : ": $note"),
      ];
    }
    return $reports;
  }

  /**
   * Load logs of daily rounds by how their name starts.
   *
   * @return \Drupal\log\Entity\LogInterface[]
   *   The logs, oldest first.
   */
  protected function roundLogs(string $start, string $status, int $since = 0): array {
    $storage = $this->entityTypeManager->getStorage('log');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'observation')
      ->condition('quick', 'daily_round')
      ->condition('status', $status)
      ->condition('name', "$start:", 'STARTS_WITH')
      ->condition('timestamp', $since, '>=')
      ->sort('timestamp')
      ->sort('id')
      ->execute();
    return $storage->loadMultiple($ids);
  }

}
