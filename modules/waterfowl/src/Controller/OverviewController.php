<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Render\MarkupInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_waterfowl\BandLookup;
use Drupal\farm_waterfowl\HatchMath;
use Drupal\farm_waterfowl\Ledger;
use Drupal\farm_waterfowl\PairReport;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shows one bird, the pairs of a year, and the money of a year.
 */
class OverviewController extends ControllerBase {

  public function __construct(
    protected BandLookup $lookup,
    protected PairReport $pairs,
    protected Ledger $ledger,
    protected TimeInterface $time,
  ) {}

  /**
   * Show the birds with a band.
   */
  public function band(Request $request): array {
    $band = $request->query->all()['band'] ?? '';
    $band = is_string($band) ? mb_substr(trim($band), 0, 64) : '';
    $build = $this->build([
      'form' => self::bandForm($band),
    ]);
    $birds = $this->lookup->find($band);
    foreach ($birds as $bird) {
      $build[$bird->id()] = $this->bird($bird);
    }
    if (!$birds && $band !== '') {
      $build['none'] = $this->text($this->t('No bird has the band @band. Check the color and the number, or type only the number.', ['@band' => $band]));
    }
    return $build;
  }

  /**
   * Build the box to look up a band, which is also on the dashboard.
   *
   * It is a plain form that only reads, so it needs no token.
   */
  public static function bandForm(string $band = ''): array {
    return [
      '#type' => 'inline_template',
      '#template' => '<form class="waterfowl-band" action="{{ url }}" method="get" role="search"><label for="waterfowl-band">{{ label }}</label><div><input id="waterfowl-band" class="form-element form-text" name="band" value="{{ band }}" type="search" maxlength="64" autocomplete="off" autocapitalize="off" placeholder="{{ example }}" required><button class="button button--primary" type="submit">{{ find }}</button></div></form>',
      '#context' => [
        'url' => Url::fromRoute('farm_waterfowl.band')->toString(),
        'label' => t('Look up a band'),
        'example' => t('red 5'),
        'find' => t('Find'),
        'band' => $band,
      ],
      '#attached' => ['library' => ['farm_waterfowl/links']],
    ];
  }

  /**
   * Build the card of one bird.
   */
  protected function bird(AssetInterface $bird): array {
    $about = $this->lookup->about($bird);
    $links = fn (array $assets) => ['#theme' => 'item_list', '#items' => array_map(fn (AssetInterface $asset) => $asset->toLink()->toRenderable(), $assets)];
    $rows = $about['name'] === '' ? [] : [[$this->t('Name'), $about['name']]];
    $rows[] = [$this->t('Status'), $about['status']];
    foreach ([[$this->t('Breed'), $about['breed']], [$this->t('Age'), $about['age']], [$this->t('Place'), $about['place']]] as [$title, $value]) {
      if ((string) $value !== '') {
        $rows[] = [$title, $value];
      }
    }
    if ($about['flock']) {
      $rows[] = [$this->t('Flock'), ['data' => $about['flock']->toLink()->toRenderable()]];
    }
    if ($about['parents']) {
      $rows[] = [$this->t('Parents'), ['data' => $links($about['parents'])]];
    }
    $rows[] = [$this->t('On hold'), ['data' => $about['holds'] ? ['#theme' => 'item_list', '#items' => $about['holds']] : ['#plain_text' => $this->t('No')]]];
    $history = [];
    foreach ($about['history'] as $log) {
      $history[] = [date('M j, Y', (int) $log->get('timestamp')->value), ['data' => $log->toLink()->toRenderable()]];
    }
    return $this->card((string) $bird->label(), [
      'facts' => $this->table([], $rows),
      'history' => $history ? $this->table([$this->t('When'), $this->t('What was recorded')], $history) : [],
      'card' => [
        '#type' => 'link',
        '#title' => $bird->access('update') ? $this->t('Trading card, add a name or photo') : $this->t('Trading card'),
        '#url' => Url::fromRoute('farm_waterfowl.card', ['asset' => $bird->id()]),
        '#suffix' => '<br>',
      ],
      'page' => ['#type' => 'link', '#title' => $this->t('Open the full record'), '#url' => $bird->toUrl()],
    ]);
  }

  /**
   * Show the eggs and hatches of each pair in a year.
   */
  public function pairs(Request $request): array {
    $year = $this->year($request);
    $rows = [];
    foreach ($this->pairs->season($year) as $pair) {
      $rows[] = [
        $pair['name'],
        $pair['eggs'],
        $pair['set'],
        $pair['hatched'],
        ...array_values(array_map(HatchMath::percent(...), $pair['rates'])),
        $pair['days'],
      ];
    }
    return $this->build([
      'years' => $this->years('farm_waterfowl.pairs', $year),
      'pairs' => $this->card((string) $this->t('Pairs and trios, @year', ['@year' => $year]), [
        'table' => $rows ? [
          '#type' => 'container',
          '#attributes' => ['class' => ['flock-reports__scroll']],
          'table' => $this->table([
            $this->t('Pair'),
            $this->t('Eggs'),
            $this->t('Set'),
            $this->t('Hatched'),
            $this->t('Fertility'),
            $this->t('Hatch of fertile'),
            $this->t('Hatch of set'),
            $this->t('Days with an entry'),
          ], $rows),
        ] : $this->text($this->t('No flock has a pair in it yet. On <a href=":url">Flocks</a>, put a pair inside its flock, and its nest gets its own egg boxes.', [':url' => Url::fromUserInput('/quick/flocks')->toString()])),
        'how' => $this->text($this->t('Eggs count in the year they were gathered, and a batch in the year it was set, once its hatch was entered. With few eggs a rate says little: 1 of 6 is 17%.')),
        'more' => ['#type' => 'link', '#title' => $this->t('All hatch results'), '#url' => Url::fromRoute('farm_waterfowl.hatches')],
      ]),
    ]);
  }

  /**
   * Show income and spending by month.
   */
  public function money(Request $request): array {
    $year = $this->year($request);
    $months = $this->ledger->months($year);
    $row = fn (string|MarkupInterface $name, array $month): array => [
      $name,
      $this->dollars($month['income']),
      $this->dollars($month['spending']),
      $this->dollars($month['income'] - $month['spending']),
    ];
    $rows = [];
    foreach ($months as $month => $data) {
      $rows[] = $row(date('M', (int) strtotime("$month-15")), $data);
    }
    $all = [];
    foreach (['income', 'spending', 'unpriced'] as $key) {
      $all[$key] = array_sum(array_column($months, $key));
    }
    $rows[] = ['data' => $row($this->t('All'), $all), 'class' => ['flock-reports__total']];
    return $this->build([
      'years' => $this->years('farm_waterfowl.money', $year),
      'money' => $this->card((string) $this->t('Money by month, @year', ['@year' => $year]), $months ? [
        'table' => $this->table([$this->t('Month'), $this->t('Income'), $this->t('Spending'), $this->t('Left')], $rows),
        'unpriced' => $all['unpriced'] ? $this->text($this->formatPlural($all['unpriced'], '1 sale has no price, so the income may be higher.', '@count sales have no price, so the income may be higher.')) : [],
        'file' => [
          '#type' => 'link',
          '#title' => $this->t('Download @year for a spreadsheet', ['@year' => $year]),
          '#url' => Url::fromRoute('farm_waterfowl.money_csv', ['year' => $year]),
          '#attributes' => ['class' => ['button'], 'download' => ''],
        ],
        'how' => $this->text($this->t('This is what was entered on Sales and Purchases, on the day it was sold or bought. Costs that aren’t entered there, such as power, aren’t in it. The file has one line for each sale and each purchase.')),
      ] : [
        'empty' => $this->text($this->t('No sale or purchase in @year.', ['@year' => $year])),
      ]),
    ]);
  }

  /**
   * Send the sales and purchases of a year as a file.
   */
  public function csv(int $year): Response {
    return new Response($this->ledger->csv($year), Response::HTTP_OK, [
      'Content-Type' => 'text/csv; charset=utf-8',
      'Content-Disposition' => "attachment; filename=\"sales-and-purchases-$year.csv\"",
      'Cache-Control' => 'private, no-store',
    ]);
  }

  /**
   * Read the year that was asked for, or take this one.
   */
  protected function year(Request $request): int {
    $year = $request->query->all()['year'] ?? '';
    return is_string($year) && preg_match('/^20\d\d$/D', $year) ? (int) $year : (int) date('Y', $this->time->getCurrentTime());
  }

  /**
   * Build the links to this year and the ones before it.
   */
  protected function years(string $route, int $current): array {
    $build = [
      '#type' => 'html_tag',
      '#tag' => 'nav',
      '#attributes' => ['class' => ['flock-reports__periods'], 'aria-label' => $this->t('Year')],
    ];
    $now = (int) date('Y', $this->time->getCurrentTime());
    foreach (array_unique([$now, $now - 1, $now - 2, $current]) as $year) {
      $build[$year] = [
        '#type' => 'link',
        '#title' => (string) $year,
        '#url' => Url::fromRoute($route, [], ['query' => ['year' => $year]]),
        '#attributes' => $year === $current ? ['aria-current' => 'page'] : [],
      ];
    }
    return $build;
  }

  /**
   * Write whole cents as dollars.
   */
  protected function dollars(int $cents): string {
    return ($cents < 0 ? '-' : '') . '$' . number_format(abs($cents) / 100, 2);
  }

  /**
   * Build a page.
   */
  protected function build(array $content): array {
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['flock-reports']],
      '#attached' => ['library' => ['farm_waterfowl/reports']],
      '#cache' => ['max-age' => 0],
    ] + $content;
  }

  /**
   * Build a card.
   */
  protected function card(string $title, array $content): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'section',
      '#attributes' => ['class' => ['flock-reports__card']],
      'title' => ['#type' => 'html_tag', '#tag' => 'h2', 'text' => ['#plain_text' => $title]],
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

}
