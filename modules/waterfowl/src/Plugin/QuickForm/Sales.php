<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Plugin\QuickForm;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\farm_quick\Attribute\QuickForm;
use Drupal\farm_quick\Plugin\QuickForm\QuickFormBase;
use Drupal\farm_waterfowl\BirdRegister;
use Drupal\farm_waterfowl\FlockList;
use Drupal\farm_waterfowl\Holds;
use Drupal\farm_waterfowl\PriceList;
use Drupal\farm_waterfowl\SaleRecorder;
use Drupal\farm_waterfowl\Sales as SaleReader;
use Drupal\farm_waterfowl\Stock;
use Drupal\farm_waterfowl\Traits\PhoneFormTrait;
use Drupal\farm_waterfowl\Units;

/**
 * Sales quick form.
 *
 * Eggs are on top and always open, because they are sold most often. Only the
 * number is needed. Something that is promised gets a card of its own until it
 * is handed over.
 */
#[QuickForm(
  id: 'sales',
  label: new TranslatableMarkup('Sales'),
  description: new TranslatableMarkup('Record eggs, ducklings and adult stock that were sold or promised.'),
  helpText: new TranslatableMarkup('Only what you sold and how many is needed. Everything else is optional.'),
  permissions: [
    'access asset collection',
    'create waterfowl_sale log',
    'see waterfowl money',
  ],
)]
class Sales extends QuickFormBase {

  use PhoneFormTrait;

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    EntityTypeManagerInterface $entity_type_manager,
    AccountInterface $current_user,
    protected FlockList $flockList,
    protected BirdRegister $register,
    protected Holds $holds,
    protected SaleReader $sales,
    protected SaleRecorder $recorder,
    protected TimeInterface $time,
    protected UuidInterface $uuid,
    protected Stock $stock,
    protected PriceList $priceList,
    protected Units $units,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $entity_type_manager, $current_user);
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $now = $this->time->getCurrentTime();
    $form = $this->birdForm($form, 'sales', 'farm_waterfowl.sales');
    $form['#attached']['library'][] = 'farm_waterfowl/sales';
    $form['#attached']['drupalSettings']['farmWaterfowl']['symbol'] = $this->units->symbol();
    $form['#attached']['drupalSettings']['farmWaterfowl']['recent'] = $this->sales->recent();
    $form['#attached']['drupalSettings']['farmWaterfowl']['prices'] = $this->prices($now);
    $today = Holds::day($now);
    $flocks = $this->flockOptions($this->flockList->load());

    // Holds that are over still matter for the eggs that were laid in them.
    $held = [];
    foreach ($this->sales->eggHolds($this->sales->oldest($today), $today, NULL) as $line) {
      $held[] = $this->t('Don’t sell @eggs', ['@eggs' => $line]);
    }
    $open = (bool) $held;
    foreach ($this->holds->current() as $treatment) {
      array_push($held, ...$this->holds->describe($treatment, FALSE));
    }
    $form['holds'] = [
      '#theme' => 'item_list',
      '#items' => $held,
      '#attributes' => ['class' => ['daily-round__reminders', 'daily-round__holds']],
      '#access' => (bool) $held,
    ];

    $left = $this->stock->lines();
    $form['eggs'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Eggs'),
      '#attributes' => ['class' => ['daily-round__flock', 'daily-round__set']],
      'kind' => [
        '#type' => 'radios',
        '#title' => $this->t('Kind'),
        '#title_display' => 'invisible',
        '#options' => ['' => $this->t('Table eggs'), 'hatching' => $this->t('Hatching eggs')],
        '#default_value' => '',
        '#attributes' => ['class' => ['birds__colors']],
        '#parents' => ['sale', 'eggs', 'kind'],
      ],
      'amounts' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['sales__amounts']],
      ],
      'numbers' => $this->amountFields(['sale', 'eggs'], $this->t('How many eggs')),
      'left' => isset($left['eggs']) ? $this->hint($this->t('@line', ['@line' => $left['eggs']])) : [],
      'laid' => [
        '#type' => 'details',
        '#title' => $this->t('Which flock, or when they were laid'),
        '#open' => $open,
      ] + $this->laidFields(['sale', 'eggs'], $flocks),
    ];

    $counts = $this->register->flockCounts($now);
    $form['promised'] = ['#tree' => TRUE];
    foreach ($this->sales->promised() as $id => $promise) {
      if ($promise['log']->access('update', $this->currentUser)) {
        $form['promised'][$id] = $this->promiseCard($promise, $flocks);
      }
    }

    $young = [];
    foreach ($flocks as $id => $name) {
      $young["flock:$id"] = $this->t('@flock, hatch not entered', ['@flock' => $name]);
    }
    $young['other'] = $this->t('Not on record');
    $groups = array_filter($this->register->young($now), fn (array $data) => !$data['general']);
    foreach ($groups as $id => $data) {
      $young = [$id => $this->t('@young (@number left)', ['@young' => $data['young']->label(), '@number' => $data['number']])] + $young;
    }
    $unhatched = [];
    foreach ($this->sales->waitingList->open() as $id => $data) {
      $expected = $this->sales->waitingList->expected($data['batch']);
      $values = [
        '@batch' => $data['batch']->label(),
        '@promised' => $this->sales->waitingList->promised($data['batch']),
        '@cautious' => $expected['cautious'] ?? 0,
        '@left' => $data['left'],
      ];
      $unhatched["batch:$id"] = $expected
        ? $this->t('@batch, not hatched (count on @cautious, @promised promised)', $values)
        : $this->t('@batch, not hatched (@left eggs, @promised promised)', $values);
    }
    $young = array_slice($young, 0, count($groups), TRUE) + $unhatched + $young;
    $form['young'] = [
      '#type' => 'details',
      '#title' => $this->t('Ducklings and goslings'),
      '#attributes' => ['class' => ['daily-round__flock', 'daily-round__set']],
      'empty' => $groups ? [] : $this->hint($this->t('No young are on record now. They are listed here after a hatch is entered on the <a href=":url">Incubation</a> form.', [
        ':url' => Url::fromUserInput('/quick/incubation')->toString(),
      ])),
      'who' => $this->selectField($this->t('Which ones'), ['sale', 'young', 'who'], $young),
      'unhatched' => $unhatched ? $this->hint($this->t('Young that haven’t hatched are saved as a promise for the day they are due, or for the day you enter below.')) : [],
      'numbers' => $this->amountFields(['sale', 'young'], $this->t('How many')),
    ];
    $colors = $this->register->colorOptions();
    $banded = (bool) $this->register->banded();
    $from = [];
    foreach ($flocks as $id => $name) {
      $number = $counts[$id]['number'] ?? 0;
      $from[$id] = $number > 0 ? $this->t('@flock (@number without bands)', ['@flock' => $name, '@number' => $number]) : $name;
    }
    $form['birds'] = [
      '#type' => 'details',
      '#title' => $this->t('Adult stock, with or without a band'),
      '#attributes' => ['class' => ['daily-round__flock', 'daily-round__set']],
      'empty' => $banded ? [] : $this->hint($this->t('No banded birds are on record yet. You can still sell one by its band, and the sale keeps the band. Once you <a href=":url">add your birds</a>, a sale also takes them out of their flock.', [
        ':url' => Url::fromUserInput('/quick/birds')->toString(),
      ])),
      'flock' => $from
        ? $this->selectField($this->t('From which flock'), ['sale', 'birds', 'flock'], $from + ['other' => $this->t('Not known')])
        : $this->noFlocks('sales'),
      'uncounted' => $from && !array_filter(array_column($counts, 'number')) ? $this->hint($this->t('Enter how many birds each flock has on <a href=":url">Flocks</a>, and a sale without a band will take them off.', [
        ':url' => Url::fromUserInput('/quick/flocks')->toString(),
      ])) : [],
      'numbers' => $this->amountFields(['sale', 'birds'], $this->t('How many without a band')),
      'color' => [
        '#type' => 'radios',
        '#title' => $this->t('Or by band color'),
        '#options' => ['' => $this->t('None')] + $colors,
        '#default_value' => '',
        '#attributes' => ['class' => ['birds__colors']],
        '#parents' => ['sale', 'birds', 'color'],
        '#access' => (bool) $colors,
      ],
      'bands' => $this->bandsField($this->t('Band numbers'), ['sale', 'birds', 'bands']),
      'unlisted' => [
        '#type' => 'checkbox',
        '#title' => $this->t('These bands aren’t on record, sell them anyway'),
        '#parents' => ['sale', 'birds', 'unlisted'],
        '#access' => $banded || $this->register->banded(TRUE),
      ],
    ];

    $form['buyer'] = [
      '#type' => 'details',
      '#title' => $this->t('Buyer, or promised for later'),
      '#attributes' => ['class' => ['daily-round__flock', 'daily-round__set']],
      'name' => array_merge_recursive($this->textField($this->t('Buyer'), ['buyer', 'name'], 255), ['#attributes' => ['list' => 'waterfowl-buyers']]),
      'names' => [
        '#type' => 'inline_template',
        '#template' => '<datalist id="waterfowl-buyers">{% for name in names %}<option value="{{ name }}"></option>{% endfor %}</datalist>',
        '#context' => ['names' => $this->sales->buyers()],
      ],
      'promise' => [
        '#type' => 'date',
        '#title' => $this->t('Not handed over yet? Promised for'),
        '#attributes' => ['min' => $today],
        '#parents' => ['buyer', 'promise'],
      ],
      'note' => $this->textField($this->t('Short note'), ['buyer', 'note'], 1000),
      'date' => $this->dateField($this->t('Sold on, if not today'), ['buyer', 'date'], $now),
    ];
    $form['hold'] = [
      '#type' => 'details',
      '#title' => $this->t('Sell something on hold'),
      '#attributes' => ['class' => ['daily-round__flock', 'daily-round__set']],
      'why' => $this->textField($this->t('Why it is sold anyway'), ['hold', 'why'], 1000),
      'hint' => [
        '#markup' => '<p class="daily-round__hint">' . $this->t('Eggs or birds on hold can have medicine left in them. The reason stays on the record.') . '</p>',
      ],
    ];
    $all = Url::fromUserInput('/logs/waterfowl_sale');
    $form['all'] = [
      '#type' => 'link',
      '#title' => $this->t('All sales'),
      '#url' => $all,
      '#access' => $all->access($this->currentUser),
    ];
    return $form;
  }

  /**
   * Get the prices from the price list for what can be picked.
   *
   * @return array
   *   Prices from PriceList::find(), keyed by the part of the form, and then by
   *   the value of its choice. What has no price is left out.
   */
  protected function prices(int $now): array {
    $young = ['' => $this->priceList->find('young')];
    foreach ($this->register->young($now) as $id => $data) {
      $hatched = (int) $data['young']->get('birthdate')->value;
      $young[$id] = $this->priceList->find('young', (string) $data['young']->get('animal_type')->entity?->label(), $hatched ? intdiv(max(0, $now - $hatched), 7 * 86400) : 0);
    }
    foreach ($this->sales->waitingList->open() as $id => $data) {
      $young["batch:$id"] = $this->priceList->find('young', (string) $data['batch']->get('egg_breed')->entity?->label());
    }
    return array_map(array_filter(...), [
      'eggs' => ['' => $this->priceList->find('table_eggs'), 'hatching' => $this->priceList->find('hatching_eggs')],
      'young' => $young,
      'birds' => ['' => $this->priceList->find('birds')],
    ]);
  }

  /**
   * Build the card for something that was promised.
   */
  protected function promiseCard(array $promise, array $flocks): array {
    $log = $promise['log'];
    $parents = ['promised', $log->id()];
    $eggs = SaleReader::isEggs($log);
    return [
      '#type' => 'fieldset',
      '#title' => $this->name($log->label()),
      '#attributes' => ['class' => ['daily-round__flock', 'daily-round__set', 'sales__promise']],
      'due' => [
        '#plain_text' => $this->t('For @day', ['@day' => Holds::format(Holds::day((int) $log->get('timestamp')->value))]),
        '#prefix' => '<div class="daily-round__due">',
        '#suffix' => '</div>',
      ],
      'note' => [
        '#plain_text' => (string) $log->get('notes')->value,
        '#prefix' => '<div class="daily-round__place">',
        '#suffix' => '</div>',
        '#access' => (string) $log->get('notes')->value !== '',
      ],
      'holds' => [
        '#theme' => 'item_list',
        '#items' => [
          ...$promise['gone'],
          ...array_map(fn ($line) => $this->t('On hold: @what', ['@what' => $line]), $promise['holds']),
        ],
        '#attributes' => ['class' => ['daily-round__reminders', 'daily-round__holds']],
        '#access' => $promise['gone'] || $promise['holds'],
      ],
      'status' => [
        '#type' => 'radios',
        '#title' => $this->t('What happened?'),
        '#title_display' => 'invisible',
        '#options' => [
          '' => $this->t('Still promised'),
          'done' => $this->t('Handed over'),
          'off' => $this->t('Called off'),
        ],
        '#default_value' => '',
        '#attributes' => ['class' => ['birds__colors', 'sales__choice']],
        '#parents' => [...$parents, 'status'],
      ],
      'more' => [
        '#type' => 'details',
        '#title' => $eggs ? $this->t('Other price, or which eggs') : $this->t('Other price'),
        '#open' => $eggs && $promise['holds'],
        'price' => $this->priceField($this->t('Price for all, @symbol', ['@symbol' => $this->units->symbol()]), [...$parents, 'price']),
      ] + ($eggs ? $this->laidFields($parents, $flocks) : []),
    ];
  }

  /**
   * Build the boxes for a number and a price.
   */
  protected function amountFields(array $parents, TranslatableMarkup $title): array {
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['birds__pair']],
      'number' => $this->numberField($title, [...$parents, 'number']),
      'price' => $this->priceField($this->t('Price for all, @symbol', ['@symbol' => $this->units->symbol()]), [...$parents, 'price']),
    ];
  }

  /**
   * Build the fields that tell which eggs were sold.
   */
  protected function laidFields(array $parents, array $flocks): array {
    $now = $this->time->getCurrentTime();
    $flock = $this->selectField($this->t('Laid by'), [...$parents, 'flock'], $flocks);
    $flock['#empty_option'] = $this->t('Any, or not known');
    return [
      'flock' => $flock,
      'days' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['birds__pair']],
        'from' => $this->dateField($this->t('First egg laid'), [...$parents, 'from'], $now),
        'to' => $this->dateField($this->t('Last egg laid'), [...$parents, 'to'], $now),
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    if ($error = $this->validateBirds($form_state->getValues())) {
      $form_state->setErrorByName('', $error);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $this->submitBirds($form_state->getValues());
  }

}
