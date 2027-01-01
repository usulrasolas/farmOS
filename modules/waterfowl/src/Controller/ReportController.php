<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Render\MarkupInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_waterfowl\BirdRecorder;
use Drupal\farm_waterfowl\BirdRegister;
use Drupal\farm_waterfowl\FlockList;
use Drupal\farm_waterfowl\FlockReports;
use Drupal\farm_waterfowl\HatchMath;
use Drupal\farm_waterfowl\Holds;
use Drupal\farm_waterfowl\Money;
use Drupal\farm_waterfowl\Night;
use Drupal\farm_waterfowl\Purchases;
use Drupal\farm_waterfowl\ReportMath;
use Drupal\farm_waterfowl\Sky;
use Drupal\farm_waterfowl\Units;
use Symfony\Component\HttpFoundation\Request;

/**
 * Shows eggs, feed, birds, hatches, sales and spending on one page.
 */
class ReportController extends ControllerBase {

  /**
   * What a bar covers: a day, a week or a month.
   */
  protected string $unit = 'day';

  public function __construct(
    protected FlockReports $reports,
    protected FlockList $flockList,
    protected Holds $holds,
    protected TimeInterface $time,
    protected BirdRegister $register,
    protected Night $night,
    protected Units $units,
  ) {}

  /**
   * Show the reports for one period.
   */
  public function report(Request $request): array {
    $periods = [
      'week' => $this->t('7 days'),
      'month' => $this->t('30 days'),
      'quarter' => $this->t('13 weeks'),
      'year' => $this->t('12 months'),
    ];
    $period = $request->query->all()['period'] ?? NULL;
    $period = is_string($period) && isset($periods[$period]) ? $period : 'month';
    $this->unit = ['quarter' => 'week', 'year' => 'month'][$period] ?? 'day';
    $now = $this->time->getCurrentTime();
    $bars = ReportMath::bars($period, Holds::day($now));
    $from = (int) strtotime($bars[0][0] . ' 00:00');

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['flock-reports']],
      '#attached' => ['library' => ['farm_waterfowl/reports']],
      // It changes with the time as well as with the records.
      '#cache' => ['max-age' => 0],
      'periods' => $this->periods($periods, $period),
      'holds' => $this->onHold(),
      'eggs' => $this->eggs($bars, $from, $now),
      'feed' => $this->feed($bars, $from, $now),
      'birds' => $this->birds($periods[$period], $from, $now),
      'hatches' => $this->hatches($from, $now),
    ] + (Money::mayBeSeenBy($this->currentUser()) ? [
      'sales' => $this->sales($from, $now),
      'spending' => $this->spending($from, $now),
    ] : []);
  }

  /**
   * Build the links to the other periods.
   */
  protected function periods(array $periods, string $current): array {
    $build = [
      '#type' => 'html_tag',
      '#tag' => 'nav',
      '#attributes' => ['class' => ['flock-reports__periods'], 'aria-label' => $this->t('Period')],
    ];
    foreach ($periods as $key => $title) {
      $build[$key] = [
        '#type' => 'link',
        '#title' => $title,
        '#url' => Url::fromRoute('farm_waterfowl.reports', [], ['query' => ['period' => $key]]),
        '#attributes' => $key === $current ? ['aria-current' => 'page'] : [],
      ];
    }
    return $build;
  }

  /**
   * List what can't be sold today. Nothing shows if there is nothing.
   */
  protected function onHold(): array {
    $lines = [];
    foreach ($this->holds->current() as $treatment) {
      foreach ($this->holds->describe($treatment) as $line) {
        $lines[] = $this->t('@line (@product)', ['@line' => $line, '@product' => $treatment['product']]);
      }
    }
    return $lines ? $this->card('holds', $this->t('On hold now'), [
      'lines' => ['#theme' => 'item_list', '#items' => $lines, '#attributes' => ['class' => ['flock-reports__holds']]],
    ]) : [];
  }

  /**
   * Show the eggs of each flock.
   */
  protected function eggs(array $bars, int $from, int $now): array {
    $flocks = $this->reports->eggs($from, $now);
    $title = $this->t('Eggs');
    if (!$flocks) {
      return $this->card('eggs', $title, [
        'empty' => $this->text($this->t('No eggs in this period. They come from the <a href=":url">daily round</a>.', [':url' => $this->form('daily_round')])),
      ]);
    }
    $content = [];
    $counts = $this->reports->headCounts($from, $now);
    $missing = FALSE;
    foreach ($flocks as $id => $flock) {
      $name = $flock['name'] === '' ? $this->t('Flock not known') : $flock['name'];
      $chart = $this->chart($name, $flock['days'], $bars);
      $missing = $missing || in_array(NULL, array_column($chart['#bars'], 'height'), TRUE);
      $content[$id] = [
        'summary' => $this->summary($name, $flock['days'], $bars, $this->t('eggs a day'), $this->t('eggs')),
        'rate' => $this->eggRate($id, $flock['days'], $counts[$id] ?? NULL, $now),
        'chart' => $chart,
        'nests' => count($flock['nests']) > 1 ? $this->nests($id, $flock['nests']) : [],
      ];
    }
    $content['grey'] = $missing ? $this->text($this->t('Grey means no entry. It isn’t counted as zero.')) : [];
    if ($place = $this->night->place()) {
      $minutes = (int) round(60 * Sky::hours(Holds::day($now), ...$place));
      $content['daylight'] = $this->text($this->t('The yellow line is the length of the day, from 8 hours at the bottom to 16 at the top. Today has @hours h @minutes min of daylight.', ['@hours' => intdiv($minutes, 60), '@minutes' => $minutes % 60]));
    }
    $quiet = [];
    foreach ($this->flockList->load() as ['flock' => $flock]) {
      if (!isset($flocks[$flock->id()])) {
        $quiet[] = $flock->label();
      }
    }
    $content['quiet'] = $quiet ? $this->text($this->t('No eggs entered: @flocks.', ['@flocks' => implode(', ', $quiet)])) : [];
    $content['numbers'] = $this->numbers($flocks, $bars);
    $content['how'] = $this->how([
      $this->t('Eggs a day = eggs ÷ days with an entry. Days without one are left out of both.'),
      $this->t('Eggs per 100 birds = 100 × eggs a day ÷ the average of the head counts in this period. Without a count it uses the birds on record now. Drakes and young are in both.'),
      $this->t('Table, hatching and cracked eggs all count.'),
      $this->t('A bar for a week or a month is the eggs a day in it.'),
      $this->t('Each flock has its own scale, so compare the numbers and not the bars of two flocks.'),
      $this->t('Eggs belong to a flock. Birds of several breeds in one pen can’t be told apart by their eggs.'),
      $this->t('A flock with pairs in it is the total of the pairs, and of the eggs that couldn’t be matched to one. A pair counts for the flock it is in now.'),
    ]);
    return $this->card('eggs', $title, $content);
  }

  /**
   * Say how many eggs a day 100 birds lay.
   */
  protected function eggRate(int $id, array $days, ?float $birds, int $now): array {
    $flock = $id ? $this->entityTypeManager()->getStorage('asset')->load($id) : NULL;
    $counted = $birds !== NULL;
    $birds ??= $flock instanceof AssetInterface ? (float) array_sum($this->register->total($flock, $now, $now)) : 0.0;
    if ($birds <= 0) {
      return [];
    }
    $values = [
      '@rate' => ReportMath::format(100 * (float) ReportMath::perDay($days) / $birds),
      '@birds' => round($birds),
    ];
    return $this->text($counted
      ? $this->t('@rate eggs a day per 100 birds, with about @birds birds counted', $values)
      : $this->t('@rate eggs a day per 100 birds, with @birds birds on record', $values));
  }

  /**
   * Show the eggs of each pair in a flock.
   */
  protected function nests(int $id, array $nests): array {
    $rows = [];
    foreach ($nests as $nest => $data) {
      $rows[] = [
        $nest === $id ? $this->t('Nest not known') : $data['name'],
        ReportMath::format(array_sum($data['days'])),
        count($data['days']),
      ];
    }
    return $this->table([$this->t('Nest'), $this->t('Eggs'), $this->t('Days with an entry')], $rows);
  }

  /**
   * Show the number behind each bar.
   */
  protected function numbers(array $flocks, array $bars): array {
    $rows = [];
    foreach (array_reverse($bars) as $days) {
      $row = [$this->when($days)];
      foreach ($flocks as $flock) {
        $average = ReportMath::perDay($flock['days'], $days);
        $row[] = $average === NULL ? '–' : ReportMath::format($average);
      }
      $rows[] = $row;
    }
    $names = array_map(fn (array $flock) => $flock['name'] === '' ? $this->t('Flock not known') : $flock['name'], array_values($flocks));
    return $this->details($this->t('Eggs a day, as numbers'), [
      'table' => ['#type' => 'container', '#attributes' => ['class' => ['flock-reports__scroll']], 'table' => $this->table([$this->t('When'), ...$names], $rows)],
    ]);
  }

  /**
   * Show the feed of each feeding group.
   */
  protected function feed(array $bars, int $from, int $now): array {
    $groups = $this->reports->feed($from, $now);
    $title = $this->t('Feed');
    if (!$groups) {
      return $this->card('feed', $title, [
        'empty' => $this->text($this->t('No feed in this period. It comes from the <a href=":url">daily round</a>.', [':url' => $this->form('daily_round')])),
      ]);
    }
    $content = [];
    foreach ($groups as $group) {
      $rows = [];
      foreach ($group['feeds'] as $feed => $amount) {
        $rows[] = [$feed === '' ? $this->t('Feed not known') : $feed, ReportMath::format($amount) . ' ' . $group['unit']];
      }
      $content[] = [
        'summary' => $this->summary($group['name'] === '' ? $this->t('Flocks not known') : $group['name'], $group['days'], $bars, $this->t('@unit a day', ['@unit' => $group['unit']]), $group['unit']),
        'feeds' => $this->table([], $rows),
      ];
    }
    $content['how'] = $this->how([
      $this->t('Feed a day = feed ÷ days with an entry. It is right if feed is entered on each day that it is given, for that day.'),
      $this->t('Flocks that eat together have one total. It can’t be split between them, so feed per dozen eggs isn’t shown.'),
    ]);
    return $this->card('feed', $title, $content);
  }

  /**
   * Show the birds on record, the last counts and the losses.
   */
  protected function birds(MarkupInterface $period, int $from, int $now): array {
    $rows = [];
    $total = 0;
    $counted = FALSE;
    foreach ($this->reports->birds(array_column($this->flockList->load(), 'flock'), $now) as $row) {
      $total += $row['birds'];
      $counted = $counted || $row['count'] !== NULL;
      $rows[] = [
        $row['flock'] ? $row['flock']->label() : $this->t('Not in a flock'),
        $row['birds'],
        $this->counted($row, $now),
      ];
    }
    if (count($rows) > 1) {
      $rows[] = ['data' => [$this->t('All'), $total, ''], 'class' => ['flock-reports__total']];
    }
    $losses = $this->reports->losses($from, $now);
    $open = $this->reports->openDeaths();
    return $this->card('birds', $this->t('Birds'), [
      'table' => $rows ? $this->table([$this->t('Flock'), $this->t('On record'), $this->t('Average count')], $rows) : [],
      'empty' => $total ? [] : $this->text($this->t('No birds are on record yet. Add them on the <a href=":url">Birds</a> form.', [':url' => $this->form('birds')])),
      'losses' => [
        'title' => ['#type' => 'html_tag', '#tag' => 'h3', '#value' => $this->t('Losses, @period', ['@period' => $period])],
        'table' => $this->table([], [
          [$this->t('Died'), $losses['died']],
          [$this->t('Missing'), $losses['missing']],
        ]),
        'where' => $this->lossTable($from, $now),
        'predators' => ['#type' => 'link', '#title' => $this->t('When predators come, by month and moon'), '#url' => Url::fromRoute('farm_waterfowl.predators')],
      ],
      'open' => $open ? $this->text($this->formatPlural(
        $open,
        '1 death report from the daily round is still open, and isn’t in these numbers. Record the death on the <a href=":url">Birds</a> form, then mark the report as done.',
        '@count death reports from the daily round are still open, and aren’t in these numbers. Record the deaths on the <a href=":url">Birds</a> form, then mark the reports as done.',
        [':url' => $this->form('birds')],
      )) : [],
      'how' => $this->how([
        $this->t('On record = birds with a band + head counts of birds without bands.'),
        $counted ? $this->formatPlural(
          $this->register->setting('count_days'),
          'Average count = on record + the average of (count − on record when it was counted), for all counts of the last day. So a sale or a death doesn’t make older counts wrong. It never changes the records.',
          'Average count = on record + the average of (count − on record when it was counted), for all counts of the last @count days. So a sale or a death doesn’t make older counts wrong. It never changes the records.',
        ) : $this->t('Counts from the daily round are estimates, and never change the records.'),
        $this->t('Losses are what was entered as died or missing. A bird that came back isn’t a loss. Birds that were sold are under Sales.'),
      ]),
    ]);
  }

  /**
   * Show the losses by month and place, with their causes.
   */
  protected function lossTable(int $from, int $now): array {
    $names = BirdRecorder::causes() + ['' => $this->t('not known'), 'missing' => $this->t('missing')];
    $rows = [];
    foreach ($this->reports->lossRows($from, $now) as $row) {
      $rows[] = [
        date('M Y', (int) strtotime("{$row['month']}-15")),
        implode(', ', array_filter([$row['flock'], $row['place']], fn (string $name) => $name !== '')) ?: $this->t('Not known'),
        implode(', ', array_map(fn (string|int $cause, int $number) => mb_strtolower((string) ($names[$cause] ?? $cause)) . " $number", array_keys($row['causes']), $row['causes'])),
      ];
    }
    return $rows ? $this->table([$this->t('Month'), $this->t('Flock and place'), $this->t('Causes')], $rows) : [];
  }

  /**
   * Write the average count of a flock, or the last one if that is older.
   */
  protected function counted(array $row, int $now): MarkupInterface|string {
    if ($average = $row['average']) {
      return $this->formatPlural($average['counts'], 'about @average, 1 count', 'about @average, @count counts, @low to @high', [
        '@average' => round($average['average']),
        '@low' => $average['low'],
        '@high' => $average['high'],
      ]);
    }
    return $row['count'] === NULL ? '–' : $this->t('about @count, on @day', [
      '@count' => $row['count'],
      '@day' => Holds::day($row['counted']) === Holds::day($now) ? $this->t('today') : date('M j', $row['counted']),
    ]);
  }

  /**
   * Show the hatch rates of all batches together.
   */
  protected function hatches(int $from, int $now): array {
    $batches = $this->reports->hatches($from, $now);
    $title = $this->t('Hatches');
    if (!$batches) {
      return $this->card('hatches', $title, [
        'empty' => $this->text($this->t('No batch finished in this period. See all <a href=":url">hatch results</a>.', [':url' => Url::fromRoute('farm_waterfowl.hatches')->toString()])),
      ]);
    }
    $rates = HatchMath::rates($batches);
    return $this->card('hatches', $title, [
      'table' => $this->table([], [
        [$this->t('Eggs set'), array_sum(array_column($batches, 'eggs'))],
        [$this->t('Hatched'), array_sum(array_column($batches, 'hatched'))],
        [$this->t('Fertility'), HatchMath::percent($rates['fertility'])],
        [$this->t('Hatch of fertile'), HatchMath::percent($rates['of_fertile'])],
        [$this->t('Hatch of set'), HatchMath::percent($rates['of_set'])],
      ]),
      'pairs' => ['#type' => 'link', '#title' => $this->t('Results of each pair'), '#url' => Url::fromRoute('farm_waterfowl.pairs')],
      'more' => $this->text($this->formatPlural(
        count($batches),
        '1 batch finished in this period. See <a href=":url">hatch results</a> by breed and flock.',
        '@count batches finished in this period. See <a href=":url">hatch results</a> by breed and flock.',
        [':url' => Url::fromRoute('farm_waterfowl.hatches')->toString()],
      )),
      'how' => $this->how([
        $this->t('Fertility = (set − clear) ÷ set'),
        $this->t('Hatch of fertile = hatched ÷ (set − clear)'),
        $this->t('Hatch of set = hatched ÷ set'),
        $this->t('A batch that was never candled counts only towards hatch of set. Young that hatched under a parent aren’t counted here.'),
      ]),
    ]);
  }

  /**
   * Show what was sold, by kind.
   */
  protected function sales(int $from, int $now): array {
    $kinds = $this->reports->sales($from, $now);
    $title = $this->t('Sales');
    if (!$kinds) {
      return $this->card('sales', $title, [
        'empty' => $this->text($this->t('No sale in this period. Enter one on the <a href=":url">Sales</a> form.', [':url' => $this->form('sales')])),
      ]);
    }
    $names = [
      'table_eggs' => $this->t('Table eggs'),
      'hatching_eggs' => $this->t('Hatching eggs'),
      'young' => $this->t('Ducklings, goslings'),
      'birds' => $this->t('Adult stock'),
    ];
    $rows = [];
    foreach (array_intersect_key($names, $kinds) + array_fill_keys(array_keys($kinds), $this->t('Other')) as $kind => $name) {
      $rows[] = [$name, number_format($kinds[$kind]['number']), $this->money($kinds[$kind])];
    }
    if (count($kinds) > 1) {
      $all = ['cents' => array_sum(array_column($kinds, 'cents')), 'sales' => 1, 'unpriced' => 0];
      $rows[] = ['data' => [$this->t('All'), '', $this->money($all)], 'class' => ['flock-reports__total']];
    }
    $unpriced = array_sum(array_column($kinds, 'unpriced'));
    return $this->card('sales', $title, [
      'months' => ['#type' => 'link', '#title' => $this->t('Money by month, and a file for tax time'), '#url' => Url::fromRoute('farm_waterfowl.money')],
      'table' => $this->table([$this->t('What'), $this->t('Number'), $this->t('Income')], $rows),
      'unpriced' => $unpriced ? $this->text($this->formatPlural($unpriced, '1 sale has no price, so the income may be higher.', '@count sales have no price, so the income may be higher.')) : [],
      'how' => $this->how([
        $this->t('Income = the prices that were entered, added up. Costs aren’t taken off. They are under Spending.'),
        $this->t('A promise counts on the day it is handed over.'),
      ]),
    ]);
  }

  /**
   * Show what was spent on each feed and kind of supplies.
   */
  protected function spending(int $from, int $now): array {
    ['feed' => $feeds, 'supplies' => $supplies] = $this->reports->spending($from, $now);
    $title = $this->t('Spending');
    if (!$feeds && !$supplies) {
      return $this->card('spending', $title, [
        'empty' => $this->text($this->t('No purchase in this period. Enter one on the <a href=":url">Purchases</a> form.', [':url' => $this->form('purchases')])),
      ]);
    }
    $unit = $this->units->weight();
    $row = fn (string|MarkupInterface $name, array $feed): array => [
      $name,
      ReportMath::format($feed['weight']),
      $this->units->money($feed['cents']),
      $feed['weight'] > 0 ? $this->units->money($feed['cents'] / $feed['weight']) : '–',
    ];
    $all_feed = [
      'cents' => array_sum(array_column($feeds, 'cents')),
      'weight' => array_sum(array_column($feeds, 'weight')),
    ];
    $feed_rows = [];
    foreach ($feeds as $name => $feed) {
      $feed_rows[] = $row((string) $name, $feed);
    }
    if (count($feeds) > 1) {
      $feed_rows[] = ['data' => $row($this->t('All feed'), $all_feed), 'class' => ['flock-reports__total']];
    }
    $rows = [];
    foreach ($supplies as $kind => $cents) {
      $rows[] = [Purchases::kinds()[$kind] ?? $this->t('Other supplies'), $this->units->money($cents)];
    }
    // The table above already has the total if there was only feed.
    if ($feeds && $supplies) {
      array_unshift($rows, [$this->t('Feed'), $this->units->money($all_feed['cents'])]);
    }
    if (count($rows) > 1) {
      $rows[] = ['data' => [$this->t('All'), $this->units->money($all_feed['cents'] + array_sum($supplies))], 'class' => ['flock-reports__total']];
    }
    return $this->card('spending', $title, [
      'feed' => $feeds ? $this->table([$this->t('Feed'), $unit, $this->t('Cost'), $this->t('Cost a @unit', ['@unit' => $unit])], $feed_rows) : [],
      'all' => $rows ? $this->table([$this->t('What'), $this->t('Cost')], $rows) : [],
      'how' => $this->how([
        $this->t('Cost a @unit = all that was paid for a feed ÷ all the @unit of it that were bought.', ['@unit' => $unit]),
        $this->t('It counts on the day it was bought, and not when it was fed or used.'),
        $this->t('How long the rest lasts is on the daily round, and it is only rough.'),
      ]),
    ]);
  }

  /**
   * Write an income, or a dash if no sale has a price.
   */
  protected function money(array $kind): string {
    return $kind['unpriced'] === $kind['sales'] ? '–' : $this->units->money($kind['cents']);
  }

  /**
   * Show an average, and what it is based on.
   */
  protected function summary(string|MarkupInterface $name, array $amounts, array $bars, string|MarkupInterface $per_day, string|MarkupInterface $unit): array {
    return [
      'name' => ['#type' => 'html_tag', '#tag' => 'h3', '#value' => is_string($name) ? Html::escape($name) : $name],
      'average' => [
        '#type' => 'inline_template',
        '#template' => '<p class="flock-reports__average"><strong>{{ number }}</strong> {{ unit }}</p>',
        '#context' => ['number' => ReportMath::format((float) ReportMath::perDay($amounts)), 'unit' => $per_day],
      ],
      'basis' => $this->text($this->t('@total @unit, with an entry on @days of @all days', [
        '@total' => ReportMath::format(array_sum($amounts)),
        '@unit' => $unit,
        '@days' => count($amounts),
        '@all' => array_sum(array_map(count(...), $bars)),
      ])),
    ];
  }

  /**
   * Draw the amount a day for each bar.
   */
  protected function chart(string|MarkupInterface $name, array $amounts, array $bars): array {
    $averages = array_map(fn (array $days) => ReportMath::perDay($amounts, $days), $bars);
    $top = max(array_filter($averages, fn (?float $average) => $average !== NULL) ?: [0]);
    $highest = $this->t('highest @number', ['@number' => ReportMath::format($top)]);
    return [
      '#theme' => 'waterfowl_bars',
      '#label' => $this->t('Eggs a day from @flock, @highest', ['@flock' => $name, '@highest' => $highest]),
      '#bars' => array_map(fn (?float $average, array $days) => [
        'title' => $this->t('@when: @number', [
          '@when' => $this->when($days),
          '@number' => $average === NULL ? $this->t('no entry') : ReportMath::format($average),
        ]),
        'height' => $average === NULL ? NULL : ($top > 0 ? round(100 * $average / $top, 1) : 0),
      ], $averages, $bars),
      '#start' => date($this->unit === 'month' ? 'M Y' : 'M j', (int) strtotime($bars[0][0] . ' 12:00')),
      '#top' => $highest,
      '#line' => $this->daylight($bars),
      '#end' => $this->unit === 'day' ? $this->t('today') : $this->t('now'),
    ];
  }

  /**
   * Get the points of a line for the length of the day.
   *
   * The bottom of the chart is 8 hours and the top is 16, so that the line
   * looks the same for every flock and period.
   */
  protected function daylight(array $bars): string {
    if (!$place = $this->night->place()) {
      return '';
    }
    $points = [];
    foreach ($bars as $i => $days) {
      $hours = Sky::hours($days[intdiv(count($days), 2)], ...$place);
      $points[] = round(100 * ($i + 0.5) / count($bars), 2) . ',' . round(100 * (16 - max(8, min(16, $hours))) / 8, 2);
    }
    return implode(' ', $points);
  }

  /**
   * Say which days a bar covers.
   */
  protected function when(array $days): string|MarkupInterface {
    $date = fn (string $day, string $format) => date($format, (int) strtotime("$day 12:00"));
    return match ($this->unit) {
      'day' => $date($days[0], 'M j'),
      'week' => $this->t('Week from @day', ['@day' => $date($days[0], 'M j')]),
      default => $date($days[0], 'M Y'),
    };
  }

  /**
   * Get the address of a quick form.
   */
  protected function form(string $id): string {
    return Url::fromUserInput("/quick/$id")->toString();
  }

  /**
   * Build a card.
   */
  protected function card(string $key, MarkupInterface $title, array $content): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'section',
      '#attributes' => ['class' => ['flock-reports__card', "flock-reports__card--$key"]],
      'title' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $title],
      'content' => $content,
    ];
  }

  /**
   * Build a line of text.
   */
  protected function text(MarkupInterface $text): array {
    return ['#type' => 'html_tag', '#tag' => 'p', '#value' => $text];
  }

  /**
   * Build a table.
   */
  protected function table(array $header, array $rows): array {
    return ['#type' => 'table', '#header' => $header, '#rows' => $rows, '#sticky' => FALSE];
  }

  /**
   * Build the part that says how the numbers are worked out.
   */
  protected function how(array $lines): array {
    return $this->details($this->t('How it’s worked out'), ['lines' => ['#theme' => 'item_list', '#items' => $lines]]);
  }

  /**
   * Build a part that opens with a tap.
   */
  protected function details(MarkupInterface $title, array $content): array {
    return ['#type' => 'details', '#title' => $title, '#attributes' => ['class' => ['flock-reports__details']]] + $content;
  }

}
