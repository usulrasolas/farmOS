<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\farm_waterfowl\EggBatches;
use Drupal\farm_waterfowl\HatchMath;

/**
 * Shows fertility and hatch rates.
 */
class HatchController extends ControllerBase {

  public function __construct(
    protected EggBatches $eggBatches,
  ) {}

  /**
   * Show the rates of finished batches by breed, by flock and one by one.
   */
  public function results(): array {
    $build = [
      '#cache' => [
        'contexts' => ['user', 'timezone'],
        'tags' => ['asset_list', 'log_list', 'quantity_list'],
      ],
      '#attached' => ['library' => ['farm_waterfowl/hatch_results']],
    ];
    $batches = $this->eggBatches->finished();
    if (!$batches) {
      $build['empty'] = [
        '#markup' => '<p>' . $this->t('No hatch has been recorded yet. Set eggs and enter the hatch on the <a href=":url">Incubation</a> form, and the rates will show here.', [
          ':url' => Url::fromUserInput('/quick/incubation')->toString(),
        ]) . '</p>',
      ];
      return $build;
    }

    $by_breed = [];
    $by_flock = [];
    foreach ($batches as $batch) {
      $year = $batch['set_on'] === NULL ? '' : date('Y', $batch['set_on']) . ' ';
      $by_breed[$year . $batch['batch']->get('egg_breed')->entity?->label()][] = $batch;
      $flocks = array_map(fn ($flock) => $flock->label(), $batch['batch']->get('parent')->referencedEntities());
      $by_flock[$year . implode(', ', $flocks)][] = $batch;
    }
    $build['breed'] = $this->summary($this->t('By breed'), $by_breed);
    $build['flock'] = $this->summary($this->t('By flock'), $by_flock);

    $rows = [];
    foreach ($batches as $batch) {
      $rows[] = [
        ['data' => $batch['batch']->toLink()->toRenderable()],
        ...$this->rates([$batch]),
        $batch['eggs'],
        $batch['clear'] ?? '–',
        $batch['stopped'],
        $batch['hatched'],
        $batch['left'],
        $batch['set_on'] === NULL ? '–' : EggBatches::days($batch['set_on'], (int) $batch['hatched_on']),
      ];
    }
    $build['batches'] = $this->table($this->t('Each batch'), [
      $this->t('Set'),
      $this->t('Clear'),
      $this->t('Stopped'),
      $this->t('Hatched'),
      $this->t('Unhatched'),
      $this->t('Days'),
    ], $rows);

    $build['formulas'] = [
      '#theme' => 'item_list',
      '#title' => $this->t('How the rates are worked out'),
      '#items' => [
        $this->t('Fertility = (set − clear) ÷ set'),
        $this->t('Hatch of fertile = hatched ÷ (set − clear)'),
        $this->t('Hatch of set = hatched ÷ set = fertility × hatch of fertile'),
        $this->t('Unhatched = set − clear − stopped − hatched'),
        $this->t('Several batches: the eggs are added up first and then divided, so a big batch counts for more than a small one.'),
        $this->t('A batch that was never candled counts only towards hatch of set. A total with such a batch in it doesn’t follow the × rule.'),
        $this->t('Eggs that died very early can look clear, so the true fertility may be a little higher.'),
      ],
    ];
    return $build;
  }

  /**
   * Build a table with one row per group of batches.
   */
  protected function summary(TranslatableMarkup $title, array $groups): array {
    // Newest year first, then by name.
    uksort($groups, fn (string $a, string $b) => [(int) $b, $a] <=> [(int) $a, $b]);
    $rows = [];
    foreach ($groups as $name => $batches) {
      $rows[] = [
        $name,
        ...$this->rates($batches),
        array_sum(array_column($batches, 'eggs')),
        array_sum(array_column($batches, 'hatched')),
        count($batches),
      ];
    }
    return $this->table($title, [
      $this->t('Set'),
      $this->t('Hatched'),
      $this->t('Batches'),
    ], $rows);
  }

  /**
   * Get the three rates of some batches, as text.
   */
  protected function rates(array $batches): array {
    return array_values(array_map(HatchMath::percent(...), HatchMath::rates($batches)));
  }

  /**
   * Build a table with names, the three rates, and then the given columns.
   *
   * The rates come first, because they are what fits on a phone.
   */
  protected function table(TranslatableMarkup $title, array $header, array $rows): array {
    $header = [
      $this->t('Name'),
      $this->t('Fertility'),
      $this->t('Hatch of fertile'),
      $this->t('Hatch of set'),
      ...$header,
    ];
    // On a phone each row is a card, where each number has its name beside it.
    foreach ($rows as &$row) {
      foreach ($row as $column => &$cell) {
        $cell = (is_array($cell) ? $cell : ['data' => $cell]) + ['data-label' => $header[$column]];
      }
    }
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['hatch-results']],
      'title' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $title],
      'table' => [
        '#type' => 'table',
        '#header' => $header,
        '#rows' => $rows,
      ],
    ];
  }

}
