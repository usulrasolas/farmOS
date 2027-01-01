<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Form;

use Drupal\Component\Utility\Html;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\farm_waterfowl\BirdRecorder;
use Drupal\farm_waterfowl\FeedGroups;
use Drupal\farm_waterfowl\FlockList;
use Drupal\farm_waterfowl\PriceList;
use Drupal\farm_waterfowl\Purchases;
use Drupal\farm_waterfowl\Sales;
use Drupal\farm_waterfowl\Stock;
use Drupal\farm_waterfowl\Units;

/**
 * Settings for the daily round, incubation and banding.
 */
class WaterfowlSettingsForm extends ConfigFormBase {

  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typed_config_manager,
    protected FlockList $flockList,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected Units $units,
  ) {
    parent::__construct($config_factory, $typed_config_manager);
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'farm_waterfowl_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames() {
    return ['farm_waterfowl.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $flocks = [];
    foreach ($this->flockList->load() as ['flock' => $flock, 'members' => $members]) {
      foreach ([$flock, ...$members] as $asset) {
        $flocks[$asset->id()] = Html::escape((string) $asset->label());
      }
    }

    if (count($flocks) > 1) {
      $form['flock_order'] = [
        '#type' => 'table',
        '#caption' => $this->t('Order of the flocks on the daily round and in lists. Drag the one you do first to the top. A flock that is inside another one stays with it.'),
        '#header' => [$this->t('Flock'), $this->t('Position')],
        '#tabledrag' => [['action' => 'order', 'relationship' => 'sibling', 'group' => 'flock-position']],
      ];
      foreach (array_keys($flocks) as $position => $id) {
        $form['flock_order'][$id] = [
          '#attributes' => ['class' => ['draggable']],
          '#weight' => $position,
          'name' => ['#markup' => $flocks[$id]],
          'weight' => [
            '#type' => 'weight',
            '#title' => $this->t('Position of @flock', ['@flock' => Html::decodeEntities($flocks[$id])]),
            '#title_display' => 'invisible',
            '#delta' => max(10, count($flocks)),
            '#default_value' => $position,
            '#attributes' => ['class' => ['flock-position']],
          ],
        ];
      }
    }
    $form['feeds'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Feeds'),
      '#description' => $this->t('One on each line. These are the feeds to pick from on the daily round.'),
      '#default_value' => implode("\n", $this->config('farm_waterfowl.settings')->get('feeds') ?? []),
      '#rows' => 6,
      '#required' => TRUE,
    ];
    $form['help'] = [
      '#markup' => '<p>' . $this->t('Each feeding group gets its own feed boxes on the daily round. Put flocks that eat together in the same group. To add another group, fill in the last one and save. To remove a group, untick all its flocks.') . '</p>',
    ];
    if (!$flocks) {
      $form['no_flocks'] = [
        '#markup' => '<p>' . $this->t('There are no flocks yet. <a href=":url">Add your flocks</a> first, and then put them in feeding groups here.', [
          ':url' => Url::fromUserInput('/quick/flocks', ['query' => ['destination' => '/farm/settings/waterfowl']])->toString(),
        ]) . '</p>',
      ];
    }
    $form['feed_groups'] = ['#tree' => TRUE, '#access' => (bool) $flocks];
    $groups = $this->config('farm_waterfowl.settings')->get('feed_groups') ?? [];
    foreach ([...$groups, NULL] as $delta => $group) {
      $form['feed_groups'][$delta] = [
        '#type' => 'fieldset',
        '#title' => $group ? $this->t('Feeding group @number', ['@number' => $delta + 1]) : $this->t('Add a feeding group'),
        'flocks' => [
          '#type' => 'checkboxes',
          '#title' => $this->t('Flocks that eat together'),
          '#options' => $flocks,
          '#default_value' => array_intersect($group['flocks'] ?? [], array_keys($flocks)),
        ],
        'unit' => [
          '#type' => 'select',
          '#title' => $this->t('Unit'),
          '#description' => $this->t('Amounts in different units can’t be added up, so avoid changing this once feed has been recorded.'),
          '#options' => array_combine(array_keys(FeedGroups::UNITS), array_keys(FeedGroups::UNITS)),
          '#default_value' => $group['unit'] ?? $this->units->weight(),
        ],
      ];
    }

    $form['breeds'] = [
      '#type' => 'table',
      '#attributes' => ['class' => ['waterfowl-breeds']],
      '#attached' => ['library' => ['farm_waterfowl/settings']],
      '#caption' => $this->t('Breeds and the days when each step is due. The day the eggs are set is day 0. Changes to those days apply to eggs set from then on. “Early” is how many days before the hatch day to start watching, and 0 or blank means one fixed day. It applies right away. To remove a breed, blank its name.'),
      '#header' => [
        $this->t('Breed'),
        $this->t('Candle'),
        $this->t('To hatcher'),
        $this->t('Hatch'),
        $this->t('Early'),
      ],
    ];
    // Three blank rows to add breeds.
    foreach ([...$this->config('farm_waterfowl.settings')->get('breeds') ?? [], NULL, NULL, NULL] as $delta => $breed) {
      $form['breeds'][$delta]['name'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Breed'),
        '#title_display' => 'invisible',
        '#default_value' => $breed['name'] ?? '',
        '#size' => 24,
        '#maxlength' => 100,
      ];
      foreach (['candle' => $this->t('Day to candle'), 'lockdown' => $this->t('Day to move to the hatcher'), 'hatch' => $this->t('Day to hatch')] as $step => $title) {
        $form['breeds'][$delta][$step] = [
          '#type' => 'number',
          '#title' => $title,
          '#title_display' => 'invisible',
          '#default_value' => $breed[$step] ?? '',
          '#min' => 1,
          '#max' => 60,
        ];
      }
      $form['breeds'][$delta]['early'] = [
        '#type' => 'number',
        '#title' => $this->t('Days before the hatch day to start watching'),
        '#title_display' => 'invisible',
        '#default_value' => $breed['early'] ?? '',
        '#min' => 0,
        '#max' => 60,
      ];
    }
    $form['prices'] = $this->priceTable();
    $form['incubators'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Incubators'),
      '#description' => $this->t('Tick the locations that are incubators to choose one when setting eggs. This is optional.'),
      '#options' => $this->locations(),
      '#default_value' => array_intersect($this->config('farm_waterfowl.settings')->get('incubators') ?? [], array_keys($this->locations())),
    ];
    if (!$form['incubators']['#options']) {
      $form['incubators']['#description'] = $this->t('Optional. There are no locations yet. To choose an incubator when setting eggs, <a href=":url">add it as an asset</a> that is a location, and tick it here.', [
        ':url' => Url::fromRoute('entity.asset.add_page')->toString(),
      ]);
    }
    $form['band_colors'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Band colors'),
      '#description' => $this->t('One on each line. These are the colors to pick from when entering bands. Keep a color that is still in use, because a bird is found by its color and number.'),
      '#default_value' => implode("\n", $this->config('farm_waterfowl.settings')->get('band_colors') ?? []),
      '#rows' => 6,
    ];
    $numbers = [
      'band_weeks' => [$this->t('First reminder to band, in weeks after the hatch'), 1],
      'band_again_days' => [$this->t('Remind again after “Not yet”, in days'), 1],
      'count_days' => [$this->t('Head counts are averaged over this many days'), 1],
      'count_error' => [$this->t('Birds that a daily count is usually off by'), 0],
      'egg_keep_days' => [$this->t('Eggs you sell are never older than, in days'), 1],
    ];
    foreach ($numbers as $key => [$title, $min]) {
      $form[$key] = [
        '#type' => 'number',
        '#title' => $title,
        '#default_value' => $this->config('farm_waterfowl.settings')->get($key),
        '#min' => $min,
        '#max' => 60,
        '#required' => TRUE,
      ];
    }
    $form['band_weeks']['#description'] = $this->t('Applies to eggs that hatch from then on.');
    $form['count_days']['#description'] = $this->t('More days make a steadier average, and fewer days show a change sooner.');
    $form['count_error']['#description'] = $this->t('The larger this is, the more the daily counts must differ from the records before a band check is suggested.');
    $form['egg_keep_days']['#description'] = $this->t('An egg that was laid during a medicine hold stays on hold. A sale is checked against the holds of this many days back, unless you enter when the eggs were laid. Too low a number can miss old eggs.');
    foreach (['latitude' => [$this->t('Latitude of the farm'), 90], 'longitude' => [$this->t('Longitude of the farm'), 180]] as $key => [$title, $max]) {
      $form[$key] = [
        '#type' => 'number',
        '#title' => $title,
        '#default_value' => $this->config('farm_waterfowl.settings')->get($key),
        '#min' => -$max,
        '#max' => $max,
        '#step' => 'any',
      ];
    }
    $form['longitude']['#description'] = $this->t('In degrees, and below zero west of London, so everywhere in the United States. With both, the dashboard knows when the sun sets, and asks whether the birds are shut in. The nearest town is close enough. Leave both blank to turn that off.');
    $form += $this->unitFields();
    $form['login_dashboard'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Open the dashboard after a login'),
      '#description' => $this->t('Otherwise farmOS opens the page of the account. A page that asked for the login always opens.'),
      '#default_value' => $this->config('farm_waterfowl.settings')->get('login_dashboard') ?? FALSE,
    ];
    return parent::buildForm($form, $form_state);
  }

  /**
   * Build the boxes for the currency and the weight.
   *
   * Records keep the unit that they were saved with, and amounts in different
   * units can't be added up. So a unit stays once there are records in it.
   */
  protected function unitFields(): array {
    $used = $this->unitsUsed();
    $fixed = $this->t('This can’t be changed any more, because there are records in it.');
    return [
      'currency' => [
        '#type' => 'textfield',
        '#title' => $this->t('Currency'),
        '#description' => $used['currency'] ? $fixed : $this->t('The code with three letters, such as USD or EUR. It can’t be changed after the first sale or purchase.'),
        '#default_value' => $this->units->currency(),
        '#size' => 5,
        '#maxlength' => 3,
        '#pattern' => '[A-Z]{3}',
        '#required' => TRUE,
        '#disabled' => $used['currency'],
      ],
      'currency_symbol' => [
        '#type' => 'textfield',
        '#title' => $this->t('Sign of the currency'),
        '#description' => $this->t('It is written in front of an amount, such as $ or €.'),
        '#default_value' => $this->units->symbol(),
        '#size' => 5,
        '#maxlength' => 5,
        '#required' => TRUE,
      ],
      'weight_unit' => [
        '#type' => 'select',
        '#title' => $this->t('Weight of feed'),
        '#description' => $used['weight_unit'] ? $fixed : $this->t('For feed that is bought or left. It can’t be changed after the first purchase or count of feed. Each feeding group has its own unit for what it was fed.'),
        '#options' => array_combine(Units::WEIGHTS, Units::WEIGHTS),
        '#default_value' => $this->units->weight(),
        '#disabled' => $used['weight_unit'],
      ],
    ];
  }

  /**
   * Check which units are in records already.
   *
   * @return bool[]
   *   Keyed by currency and weight_unit.
   */
  protected function unitsUsed(): array {
    $exists = fn (array $labels) => (bool) $this->entityTypeManager->getStorage('quantity')->getQuery()
      ->accessCheck(FALSE)
      ->condition('label', $labels, 'IN')
      ->range(0, 1)
      ->execute();
    return [
      'currency' => $exists([Sales::PRICE, Purchases::COST]),
      'weight_unit' => $exists([Purchases::WEIGHT, Stock::FEED]),
    ];
  }

  /**
   * Build the table with the prices.
   */
  protected function priceTable(): array {
    $breeds = array_column($this->config('farm_waterfowl.settings')->get('breeds') ?? [], 'name');
    $table = [
      '#type' => 'table',
      '#attributes' => ['class' => ['waterfowl-breeds']],
      '#caption' => $this->t('Price list. The Sales form fills in the total from it, and you can still change that. A price for a breed goes before one without, and the oldest age that a bird has reached counts. To remove a price, blank it.'),
      '#header' => [$this->t('What'), $this->t('Breed'), $this->t('From week'), $this->t('Price, @symbol', ['@symbol' => $this->units->symbol()]), $this->t('For how many')],
    ];
    foreach ([...$this->config('farm_waterfowl.settings')->get('prices') ?? [], NULL, NULL, NULL] as $delta => $price) {
      // A breed that was renamed or removed stays, because a blank one would
      // turn this into the price for every breed.
      $options = array_unique(array_filter([...$breeds, $price['breed'] ?? '']));
      $table[$delta] = [
        'kind' => [
          '#type' => 'select',
          '#title' => $this->t('What the price is for'),
          '#title_display' => 'invisible',
          '#options' => PriceList::kinds(),
          '#empty_option' => '–',
          '#default_value' => $price['kind'] ?? '',
        ],
        'breed' => [
          '#type' => 'select',
          '#title' => $this->t('Breed'),
          '#title_display' => 'invisible',
          '#options' => array_combine($options, $options),
          '#empty_option' => $this->t('Any'),
          '#default_value' => $price['breed'] ?? '',
        ],
        'weeks' => [
          '#type' => 'number',
          '#title' => $this->t('From which age, in weeks'),
          '#title_display' => 'invisible',
          '#default_value' => $price['weeks'] ?? '',
          '#min' => 0,
          '#max' => 520,
        ],
        'price' => [
          '#type' => 'textfield',
          '#title' => $this->t('Price'),
          '#title_display' => 'invisible',
          '#default_value' => $price['price'] ?? '',
          '#size' => 8,
          '#maxlength' => 10,
          '#attributes' => ['inputmode' => 'decimal'],
        ],
        'per' => [
          '#type' => 'number',
          '#title' => $this->t('For how many, such as 12'),
          '#title_display' => 'invisible',
          '#default_value' => $price['per'] ?? '',
          '#min' => 1,
          '#max' => 1000,
        ],
      ];
    }
    return $table;
  }

  /**
   * Get the submitted prices, without the blank ones.
   */
  protected function submittedPrices(FormStateInterface $form_state): array {
    $prices = [];
    foreach ($form_state->getValue('prices') ?: [] as $delta => $row) {
      if (trim((string) $row['price']) !== '') {
        $prices[$delta] = [
          'kind' => (string) $row['kind'],
          'breed' => (string) $row['breed'],
          'weeks' => (int) $row['weeks'],
          'price' => trim((string) $row['price']),
          'per' => max(1, (int) $row['per']),
        ];
      }
    }
    return $prices;
  }

  /**
   * Get the lines of a submitted list, without blank lines and repeats.
   */
  protected function submittedLines(FormStateInterface $form_state, string $key): array {
    $lines = [];
    foreach (preg_split('/\R/u', (string) $form_state->getValue($key)) as $line) {
      $line = trim((string) preg_replace('/\s+/u', ' ', $line));
      if ($line !== '') {
        $lines[mb_strtolower($line)] ??= $line;
      }
    }
    return array_values($lines);
  }

  /**
   * List the places that eggs could be put in.
   */
  protected function locations(): array {
    $storage = $this->entityTypeManager->getStorage('asset');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('is_location', 1)
      ->condition('archived', 0)
      ->sort('name')
      ->execute();
    return array_map(fn ($asset) => Html::escape((string) $asset->label()), $storage->loadMultiple($ids));
  }

  /**
   * Get the submitted breeds, without the ones that have no name.
   */
  protected function submittedBreeds(FormStateInterface $form_state): array {
    $breeds = [];
    foreach ($form_state->getValue('breeds') ?: [] as $delta => $breed) {
      if (trim($breed['name']) !== '') {
        $breeds[$delta] = [
          'name' => trim($breed['name']),
          'candle' => (int) $breed['candle'],
          'lockdown' => (int) $breed['lockdown'],
          'hatch' => (int) $breed['hatch'],
          'early' => (int) $breed['early'],
        ];
      }
    }
    return $breeds;
  }

  /**
   * Get the submitted groups, without the ones that have no flocks.
   */
  protected function submittedGroups(FormStateInterface $form_state): array {
    $groups = [];
    foreach ($form_state->getValue('feed_groups') as $delta => $group) {
      $flocks = array_map(intval(...), array_values(array_filter($group['flocks'])));
      if ($flocks) {
        $groups[$delta] = [
          'flocks' => $flocks,
          'unit' => $group['unit'],
        ];
      }
    }
    return $groups;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    parent::validateForm($form, $form_state);
    foreach ($this->submittedLines($form_state, 'feeds') as $feed) {
      if (mb_strlen($feed) > 100) {
        $form_state->setErrorByName('feeds', $this->t('The name of a feed can have up to 100 characters.'));
      }
    }
    foreach ($this->submittedLines($form_state, 'band_colors') as $color) {
      if (!preg_match(BirdRecorder::COLOR, $color)) {
        $form_state->setErrorByName('band_colors', $this->t('A band color can have only letters and spaces, up to 30: @color', ['@color' => $color]));
      }
    }
    $seen = [];
    foreach ($this->submittedGroups($form_state) as $delta => $group) {
      $same = json_encode($group['flocks']);
      if (isset($seen[$same])) {
        $form_state->setErrorByName("feed_groups][$delta][flocks", $this->t('Another group has the same flocks.'));
      }
      $seen[$same] = TRUE;
    }
    $seen = [];
    foreach ($this->submittedPrices($form_state) as $delta => $price) {
      $same = json_encode([$price['kind'], $price['breed'], $price['weeks']]);
      if (!isset(PriceList::kinds()[$price['kind']])) {
        $form_state->setErrorByName("prices][$delta][kind", $this->t('Choose what the price is for.'));
      }
      elseif (!preg_match('/^\d{1,5}(\.\d{1,2})?$/D', $price['price'])) {
        $form_state->setErrorByName("prices][$delta][price", $this->t('A price must be a number such as 5 or 5.50.'));
      }
      elseif (isset($seen[$same])) {
        $form_state->setErrorByName("prices][$delta][price", $this->t('This is on the price list twice.'));
      }
      $seen[$same] = TRUE;
    }
    if (!preg_match('/^[A-Z]{3}$/D', (string) $form_state->getValue('currency'))) {
      $form_state->setErrorByName('currency', $this->t('The currency must be three capital letters, such as USD.'));
    }
    if (preg_match('/[\d.,]/', (string) $form_state->getValue('currency_symbol'))) {
      $form_state->setErrorByName('currency_symbol', $this->t('The sign of the currency can’t have a number, a point or a comma.'));
    }
    $blank = array_map(fn (string $key) => trim((string) $form_state->getValue($key)) === '', ['latitude', 'longitude']);
    if ($blank[0] !== $blank[1]) {
      $form_state->setErrorByName($blank[0] ? 'latitude' : 'longitude', $this->t('Fill in both the latitude and the longitude, or neither.'));
    }
    $names = [];
    foreach ($this->submittedBreeds($form_state) as $delta => $breed) {
      $name = mb_strtolower($breed['name']);
      if (isset($names[$name])) {
        $form_state->setErrorByName("breeds][$delta][name", $this->t('@breed is listed twice.', ['@breed' => $breed['name']]));
      }
      $names[$name] = TRUE;
      if ($breed['candle'] < 1 || $breed['candle'] >= $breed['lockdown'] || $breed['lockdown'] >= $breed['hatch']) {
        $form_state->setErrorByName("breeds][$delta][candle", $this->t('The days for @breed must be filled in and go up from candling to the hatcher to the hatch.', ['@breed' => $breed['name']]));
      }
      elseif ($breed['early'] < 0 || $breed['hatch'] - $breed['early'] < $breed['lockdown']) {
        $form_state->setErrorByName("breeds][$delta][early", $this->t('Watching for @breed can’t start before the move to the hatcher.', ['@breed' => $breed['name']]));
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $order = array_map(fn (array $row) => (int) $row['weight'], $form_state->getValue('flock_order') ?: []);
    asort($order);
    $degrees = fn (string $key): ?float => trim((string) $form_state->getValue($key)) === '' ? NULL : (float) $form_state->getValue($key);
    $this->config('farm_waterfowl.settings')
      ->set('flock_order', $order ? array_map(intval(...), array_keys($order)) : $this->config('farm_waterfowl.settings')->get('flock_order') ?? [])
      ->set('feeds', $this->submittedLines($form_state, 'feeds'))
      ->set('feed_groups', array_values($this->submittedGroups($form_state)))
      ->set('breeds', array_values($this->submittedBreeds($form_state)))
      ->set('prices', array_values($this->submittedPrices($form_state)))
      ->set('incubators', array_map(intval(...), array_values(array_filter($form_state->getValue('incubators') ?: []))))
      ->set('band_colors', $this->submittedLines($form_state, 'band_colors'))
      ->set('band_weeks', (int) $form_state->getValue('band_weeks'))
      ->set('band_again_days', (int) $form_state->getValue('band_again_days'))
      ->set('count_days', (int) $form_state->getValue('count_days'))
      ->set('count_error', (int) $form_state->getValue('count_error'))
      ->set('egg_keep_days', (int) $form_state->getValue('egg_keep_days'))
      ->set('latitude', $degrees('latitude'))
      ->set('longitude', $degrees('longitude'))
      ->set('currency', $form_state->getValue('currency'))
      ->set('currency_symbol', trim((string) $form_state->getValue('currency_symbol')))
      ->set('weight_unit', $form_state->getValue('weight_unit'))
      ->set('login_dashboard', (bool) $form_state->getValue('login_dashboard'))
      ->save();
    parent::submitForm($form, $form_state);
  }

}
