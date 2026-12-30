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
use Drupal\farm_waterfowl\FeedGroups;
use Drupal\farm_waterfowl\FlockList;
use Drupal\farm_waterfowl\HoldMath;
use Drupal\farm_waterfowl\Holds;
use Drupal\farm_waterfowl\MedicineRecorder;
use Drupal\farm_waterfowl\Traits\PhoneFormTrait;

/**
 * Medicine quick form.
 *
 * It has a card for each medicine that still holds eggs or birds, and a card to
 * enter a new one. No number of days is ever filled in or suggested.
 */
#[QuickForm(
  id: 'medicine',
  label: new TranslatableMarkup('Medicine'),
  description: new TranslatableMarkup('Record medicine, and see which eggs and birds can’t be sold yet.'),
  helpText: new TranslatableMarkup('The days to wait come from the product label or your vet. They are never filled in for you.'),
  permissions: [
    'access asset collection',
    'create medical log',
  ],
)]
class Medicine extends QuickFormBase {

  use PhoneFormTrait;

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    EntityTypeManagerInterface $entity_type_manager,
    AccountInterface $current_user,
    protected FlockList $flockList,
    protected FeedGroups $feedGroups,
    protected BirdRegister $register,
    protected Holds $holds,
    protected MedicineRecorder $recorder,
    protected TimeInterface $time,
    protected UuidInterface $uuid,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $entity_type_manager, $current_user);
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $form = $this->birdForm($form, 'medicine', 'farm_waterfowl.medicine');
    $form['treated'] = ['#tree' => TRUE];
    $current = $this->holds->current();
    foreach ($current as $id => $treatment) {
      $form['treated'][$id] = $this->treatedCard($treatment);
    }
    $form['give'] = $this->giveCard(!$current);
    return $form;
  }

  /**
   * Build the card for a medicine that still holds something.
   */
  protected function treatedCard(array $treatment): array {
    $parents = ['treated', $treatment['log']->id()];
    $facts = [
      $treatment['dose'],
      $this->t('from @day', ['@day' => Holds::format($treatment['start'])]),
      match (TRUE) {
        $treatment['last'] === NULL => $this->t('last dose not entered'),
        default => $this->t('last dose @day', ['@day' => Holds::format($treatment['last'])]),
      },
    ];
    $sums = [];
    foreach (['egg_days' => $this->t('Eggs'), 'bird_days' => $this->t('Birds')] as $key => $what) {
      if ($treatment['last'] !== NULL && $treatment[$key] !== NULL) {
        $until = HoldMath::until($treatment['last'], $treatment[$key]);
        $sums[] = $this->t('@what: @last + @days days = @until, free the day after', [
          '@what' => $what,
          '@last' => Holds::format($treatment['last']),
          '@days' => $treatment[$key],
          '@until' => Holds::format($until),
        ]);
      }
    }
    $names = array_map(fn ($target) => (string) $target->label(), $treatment['targets']);
    $more = count($names) - 5;
    return [
      '#type' => 'details',
      '#title' => $this->name($treatment['product'] . ': ' . implode(', ', array_slice($names, 0, 5)) . ($more > 0 ? " +$more" : '')),
      '#open' => TRUE,
      '#attributes' => ['class' => ['daily-round__flock', 'daily-round__set']],
      'facts' => [
        '#plain_text' => implode(' · ', array_filter(array_map(strval(...), $facts))),
        '#prefix' => '<div class="daily-round__place">',
        '#suffix' => '</div>',
      ],
      'holds' => [
        '#theme' => 'item_list',
        '#items' => $this->holds->describe($treatment),
        '#attributes' => ['class' => ['daily-round__reminders']],
      ],
      'sums' => [
        '#theme' => 'item_list',
        '#items' => $sums,
        '#access' => (bool) $sums,
      ],
      'edit' => [
        '#type' => 'details',
        '#title' => $this->t('Change or clear'),
        '#open' => $treatment['last'] === NULL || $treatment['egg_days'] === NULL || $treatment['bird_days'] === NULL,
        '#access' => $treatment['log']->access('update', $this->currentUser),
        'last' => [
          '#type' => 'date',
          '#title' => $treatment['last'] === NULL ? $this->t('Last dose') : $this->t('New day of the last dose'),
          '#parents' => [...$parents, 'last'],
        ],
        'days' => $this->dayFields($parents),
        'status' => [
          '#type' => 'radios',
          '#title' => $this->t('End the hold'),
          '#options' => [
            '' => $this->t('No'),
            'clear' => $this->t('Clear it from today. Eggs laid before today stay on hold'),
            'mistake' => $this->t('Entered by mistake. Nothing is on hold'),
          ],
          '#default_value' => '',
          '#attributes' => ['class' => ['birds__choice']],
          '#parents' => [...$parents, 'status'],
        ],
        'why' => [
          '#type' => 'textfield',
          '#title' => $this->t('Why, if the hold ends earlier'),
          '#maxlength' => 1000,
          '#attributes' => ['autocomplete' => 'off'],
          '#parents' => [...$parents, 'why'],
        ],
      ],
    ];
  }

  /**
   * Build the boxes for the days to wait, and where they come from.
   */
  protected function dayFields(array $parents): array {
    return [
      'numbers' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['birds__pair']],
        'egg_days' => $this->numberField($this->t('Eggs: days to wait'), [...$parents, 'egg_days']),
        'bird_days' => $this->numberField($this->t('Birds: days to wait'), [...$parents, 'bird_days']),
      ],
      'source' => [
        '#type' => 'radios',
        '#title' => $this->t('The days come from'),
        '#options' => [
          'label' => $this->t('The product label'),
          'vet' => $this->t('My vet'),
        ],
        '#description' => $this->t('Use the label only if it covers these birds, this use and laying birds. If it doesn’t, <a href=":url">a vet has to set the days</a>. Leave the days blank until you know them, and the hold stays on.', [
          ':url' => 'https://www.fda.gov/animal-veterinary/animal-health-literacy/talk-you-treat',
        ]),
        '#attributes' => ['class' => ['birds__choice']],
        '#parents' => [...$parents, 'source'],
      ],
      'vet' => [
        '#type' => 'textfield',
        '#title' => $this->t('Vet, if any'),
        '#maxlength' => 255,
        '#attributes' => ['autocomplete' => 'off'],
        '#parents' => [...$parents, 'vet'],
      ],
    ];
  }

  /**
   * Build the card for a new medicine.
   */
  protected function giveCard(bool $open): array {
    $now = $this->time->getCurrentTime();
    $flocks = $this->flockOptions($this->flockList->load());
    $who = [];
    foreach ($flocks as $id => $name) {
      $who[(string) $this->t('A whole flock')]["flock:$id"] = $name;
    }
    foreach ($this->feedGroups->load() as $key => $group) {
      if (count($group['flocks']) > 1) {
        $who[(string) $this->t('All that eat together')]["feed:$key"] = $group['name'];
      }
    }
    foreach ($this->register->young($now) as $id => $data) {
      $who[(string) $this->t('Birds without bands')]["young:$id"] = $data['young']->label();
    }
    $colors = $this->register->colorOptions();
    $products = array_unique(array_column($this->holds->treatments(), 'product'));
    $banded = (bool) $this->register->banded();

    return [
      '#type' => 'details',
      '#title' => $this->t('Give medicine'),
      '#open' => $open,
      '#attributes' => ['class' => ['daily-round__flock', 'daily-round__set']],
      'who' => $who ? $this->selectField($this->t('Who got it?'), ['give', 'who'], $who) : $this->noFlocks('medicine'),
      'banded' => $banded ? [
        '#type' => 'details',
        '#title' => $this->t('Or by band'),
        'color' => [
          '#type' => 'radios',
          '#title' => $this->t('Band color'),
          '#options' => ['' => $this->t('None')] + $colors,
          '#default_value' => '',
          '#attributes' => ['class' => ['birds__colors']],
          '#parents' => ['give', 'color'],
          '#access' => (bool) $colors,
        ],
        'bands' => $this->bandsField($this->t('Band numbers'), ['give', 'bands']),
        'apart' => $this->selectField($this->t('Kept apart in, from the first dose on'), ['give', 'apart'], $flocks),
        'hint' => [
          '#markup' => '<p class="daily-round__hint">' . $this->t('One treated duck puts the eggs of its whole flock on hold, because nobody can tell which eggs are hers. If she is kept apart, only the eggs from that place are on hold. For a sick pen, <a href=":url">add a flock</a> for it once.', [
            ':url' => Url::fromUserInput('/quick/flocks', ['query' => ['destination' => '/quick/medicine']])->toString(),
          ]) . '</p>',
        ],
      ] : [
        '#type' => 'details',
        '#title' => $this->t('Or by band'),
        'empty' => $this->hint($this->t('No banded birds are on record yet. <a href=":url">Add them</a> first, so that the hold can follow each bird.', [
          ':url' => Url::fromUserInput('/quick/birds')->toString(),
        ])),
      ],
      'product' => [
        '#type' => 'textfield',
        '#title' => $this->t('Medicine'),
        '#maxlength' => 100,
        '#attributes' => ['autocomplete' => 'off', 'list' => 'farm-waterfowl-products'],
        '#parents' => ['give', 'product'],
      ],
      'products' => [
        '#type' => 'html_tag',
        '#tag' => 'datalist',
        '#attributes' => ['id' => 'farm-waterfowl-products'],
      ] + array_map(fn (string $product) => [
        '#type' => 'html_tag',
        '#tag' => 'option',
        '#attributes' => ['value' => $product],
      ], array_values($products)),
      'dose' => [
        '#type' => 'textfield',
        '#title' => $this->t('Dose, and how it was given'),
        '#maxlength' => 255,
        '#attributes' => ['autocomplete' => 'off'],
        '#parents' => ['give', 'dose'],
      ],
      'when' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['birds__pair']],
        'date' => $this->dateField($this->t('First dose, if not today'), ['give', 'date'], $now),
        'last' => [
          '#type' => 'date',
          '#title' => $this->t('Last dose, if known'),
          '#parents' => ['give', 'last'],
        ],
      ],
      'once' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Only one dose'),
        '#parents' => ['give', 'once'],
      ],
      'days' => $this->dayFields(['give']),
      'note' => [
        '#type' => 'textarea',
        '#title' => $this->t('What it was for'),
        '#rows' => 2,
        '#parents' => ['give', 'note'],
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
