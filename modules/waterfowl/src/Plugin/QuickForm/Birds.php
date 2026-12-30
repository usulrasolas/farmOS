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
use Drupal\farm_waterfowl\BirdRecorder;
use Drupal\farm_waterfowl\BirdRegister;
use Drupal\farm_waterfowl\Breeds;
use Drupal\farm_waterfowl\EggBatches;
use Drupal\farm_waterfowl\FlockList;
use Drupal\farm_waterfowl\Traits\PhoneFormTrait;

/**
 * Birds quick form.
 *
 * It has a card for each group of young without bands, a card for birds that
 * died, were sold or are missing, and a card to add banded birds. The Move form
 * moves birds, and takes back one that left.
 */
#[QuickForm(
  id: 'birds',
  label: new TranslatableMarkup('Birds'),
  description: new TranslatableMarkup('Band young, move them out, add birds, and record deaths and sales.'),
  helpText: new TranslatableMarkup('Fill in only what you did. Everything is optional.'),
  permissions: [
    'access asset collection',
    'create animal asset',
    'create observation log',
    'create incubation log',
  ],
)]
class Birds extends QuickFormBase {

  use PhoneFormTrait;

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    EntityTypeManagerInterface $entity_type_manager,
    AccountInterface $current_user,
    protected FlockList $flockList,
    protected Breeds $breeds,
    protected BirdRegister $register,
    protected BirdRecorder $recorder,
    protected TimeInterface $time,
    protected UuidInterface $uuid,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $entity_type_manager, $current_user);
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $form = $this->birdForm($form, 'birds');
    $now = $this->time->getCurrentTime();
    $flocks = $this->flockOptions($this->flockList->load());
    if (!$flocks) {
      $form['empty'] = $this->noFlocks('birds');
      $form['actions']['submit']['#access'] = FALSE;
      return $form;
    }

    // Young to ask about are open and on top. The rest are closed and below.
    $form['young'] = ['#tree' => TRUE];
    $form['change'] = $this->changeCard();
    $form['later'] = ['#tree' => TRUE];
    foreach ($this->register->young($now) as $id => $data) {
      $due = BirdRegister::isDue($data, $now);
      $form[$due ? 'young' : 'later'][$id] = $data['general'] ? $this->generalCard($data, $now) : $this->youngCard($data, $due, $flocks, $now);
    }
    $form['add'] = $this->addCard($flocks, !$this->register->banded(), $now);
    $form['unbanded'] = $this->unbandedCard($flocks);
    $form['move'] = $this->hint($this->t('A bird went to another place or flock, or came back? <a href=":url">Move it</a>.', [
      ':url' => Url::fromUserInput('/quick/move')->toString(),
    ]));
    $form['check'] = [
      '#type' => 'link',
      '#title' => $this->t('Band check'),
      '#url' => Url::fromUserInput('/quick/band_check'),
    ];
    return $form;
  }

  /**
   * Build the card for one group of young.
   */
  protected function youngCard(array $data, bool $due, array $flocks, int $now): array {
    $young = $data['young'];
    $parents = ['young', $young->id()];
    $facts = [$this->formatPlural($data['number'], '1 bird without a band', '@count birds without bands')];
    if ($hatched = (int) $young->get('birthdate')->value) {
      $days = EggBatches::days($hatched, $now);
      $facts[] = $days < 14 ? $this->formatPlural($days, '1 day old', '@count days old') : $this->t('@weeks weeks old', ['@weeks' => intdiv($days, 7)]);
    }
    $facts[] = match (TRUE) {
      $data['stage'] === 'outside' && $data['flock'] !== NULL => $this->t('outside with @flock', ['@flock' => $data['flock']->label()]),
      $data['stage'] === 'outside' => $this->t('outside'),
      $data['stage'] === 'brooder' => $this->t('in the brooder'),
      default => $this->t('not moved yet'),
    };

    $card = [
      '#type' => 'details',
      '#title' => $this->name($young->label()),
      '#open' => $due,
      '#attributes' => ['class' => ['daily-round__flock', 'daily-round__set']],
      'facts' => [
        '#plain_text' => implode(' · ', $facts),
        '#prefix' => '<div class="daily-round__place">',
        '#suffix' => '</div>',
      ],
      'due' => [
        '#plain_text' => match (TRUE) {
          $due => $this->t('Time to band them?'),
          $data['stopped'] => $this->t('Not being banded'),
          $data['due'] !== NULL => $this->t('Banding reminder: @date', ['@date' => date('D, M j', $data['due'])]),
          default => $this->t('No banding reminder, because the hatch date isn’t known'),
        },
        '#prefix' => '<div class="daily-round__due">',
        '#suffix' => '</div>',
      ],
    ];
    if (!$data['stopped']) {
      $card['answer'] = [
        '#type' => 'radios',
        '#title' => $this->t('If you aren’t banding them now'),
        '#options' => [
          'later' => $this->t('Not yet, ask again in @days days', ['@days' => $this->register->setting('band_again_days')]),
          'never' => $this->t('Not banding these'),
        ],
        '#attributes' => ['class' => ['birds__choice']],
        '#parents' => [...$parents, 'answer'],
      ];
    }

    $card['bands'] = $this->colorAndBands($this->t('Bands you put on'), $parents);
    $default = $this->recorder->defaultFlock($data, $now);
    $card['banded'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['birds__pair']],
      'flock' => $this->selectField($this->t('Banded birds go to'), [...$parents, 'flock'], $flocks),
      'sex' => $this->sexField([...$parents, 'sex']),
    ];
    if ($default) {
      $card['banded']['flock']['#empty_option'] = $default->label();
    }

    $places = ['brooder' => $this->t('Brooder'), 'outside' => $this->t('Outside, on their own')];
    foreach ($flocks as $id => $name) {
      $places["outside:$id"] = $this->t('Outside with @flock', ['@flock' => ltrim((string) $name, '– ')]);
    }
    $card['move'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['birds__pair']],
      'to' => $this->selectField($this->t('Moved without bands to'), [...$parents, 'to'], $places),
      'number' => $this->numberField($this->t('How many, if not all'), [...$parents, 'number']),
    ];
    $card['gone'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['birds__pair']],
      'died' => $this->numberField($this->t('Died'), [...$parents, 'died']),
      'sold' => $this->numberField($this->t('Sold without bands'), [...$parents, 'sold']),
    ];
    $card['cause'] = $this->causeField([...$parents, 'cause']);
    $card['when'] = [
      '#type' => 'details',
      '#title' => $this->t('Not today?'),
      'date' => $this->dateField($this->t('Date it was done'), [...$parents, 'date'], $now),
    ];
    return $card;
  }

  /**
   * Build the card for a flock's birds without bands that aren't young.
   */
  protected function generalCard(array $data, int $now): array {
    $birds = $data['young'];
    $parents = ['young', $birds->id()];
    return [
      '#type' => 'details',
      '#title' => $this->name($birds->label()),
      '#attributes' => ['class' => ['daily-round__flock', 'daily-round__set']],
      'facts' => [
        '#plain_text' => $this->formatPlural($data['number'], '1 bird without a band', '@count birds without bands'),
        '#prefix' => '<div class="daily-round__place">',
        '#suffix' => '</div>',
      ],
      'gone' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['birds__pair']],
        'died' => $this->numberField($this->t('Died'), [...$parents, 'died']),
        'sold' => $this->numberField($this->t('Sold'), [...$parents, 'sold']),
      ],
      'cause' => $this->causeField([...$parents, 'cause']),
      'when' => [
        '#type' => 'details',
        '#title' => $this->t('Not today?'),
        'date' => $this->dateField($this->t('Date it was done'), [...$parents, 'date'], $now),
      ],
      'hint' => $this->hint($this->t('To band some of them, use “Add banded birds” below. To correct the number, use <a href=":flocks">Flocks</a>. For a sale with a price or a buyer, use <a href=":sales">Sales</a>.', [
        ':flocks' => Url::fromUserInput('/quick/flocks')->toString(),
        ':sales' => Url::fromUserInput('/quick/sales')->toString(),
      ])),
    ];
  }

  /**
   * Build the list to pick why birds were lost from.
   */
  protected function causeField(array $parents): array {
    $field = $this->selectField($this->t('Cause, if they died'), $parents, BirdRecorder::causes());
    $field['#empty_option'] = $this->t('Not known');
    return $field;
  }

  /**
   * Build the card to add birds without bands.
   */
  protected function unbandedCard(array $flocks): array {
    return [
      '#type' => 'details',
      '#title' => $this->t('Add birds without bands'),
      '#attributes' => ['class' => ['daily-round__flock', 'daily-round__set']],
      'hint' => $this->hint($this->t('For birds that are new to the flock. If you know how many the flock has in all, enter that on <a href=":flocks">Flocks</a> instead.', [
        ':flocks' => Url::fromUserInput('/quick/flocks')->toString(),
      ])),
      'where' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['birds__pair']],
        'flock' => $this->selectField($this->t('Flock'), ['unbanded', 'flock'], $flocks),
        'number' => $this->numberField($this->t('How many'), ['unbanded', 'number']),
      ],
    ];
  }

  /**
   * Build the card for banded birds that left.
   */
  protected function changeCard(): array {
    $card = [
      '#type' => 'details',
      '#title' => $this->t('Died, sold or missing'),
      '#attributes' => ['class' => ['daily-round__flock', 'daily-round__set']],
    ];
    if (!$this->register->banded() && !$this->register->banded(TRUE)) {
      return $card + ['empty' => $this->hint($this->t('No banded birds are on record yet. Add them below first. Young without bands get a card of their own after a hatch.'))];
    }
    return $card + [
      'bands' => $this->colorAndBands($this->t('Band numbers'), ['change'], FALSE),
      'what' => [
        '#type' => 'radios',
        '#title' => $this->t('What happened?'),
        '#options' => [
          'died' => $this->t('Died'),
          'sold' => $this->t('Sold'),
          'missing' => $this->t('Missing'),
        ],
        '#attributes' => ['class' => ['birds__choice']],
        '#parents' => ['change', 'what'],
      ],
      'cause' => $this->causeField(['change', 'cause']),
      'note' => [
        '#type' => 'textarea',
        '#title' => $this->t('Note'),
        '#rows' => 2,
        '#parents' => ['change', 'note'],
      ],
      'date' => $this->dateField($this->t('Date, if not today'), ['change', 'date'], $this->time->getCurrentTime()),
    ];
  }

  /**
   * Build the card to add banded birds that the farm already has.
   */
  protected function addCard(array $flocks, bool $open, int $now): array {
    $breeds = array_keys($this->breeds->load());
    $counts = [];
    foreach ($this->register->flockCounts($now) as $id => $data) {
      if ($data['number'] > 0 && isset($flocks[$id])) {
        $counts[] = $this->t('@flock has @number', ['@flock' => $data['flock']->label(), '@number' => $data['number']]);
      }
    }
    return [
      '#type' => 'details',
      '#title' => $this->t('Add banded birds'),
      '#open' => $open,
      '#attributes' => ['class' => ['daily-round__flock', 'daily-round__set']],
      'hint' => [
        '#markup' => '<p class="daily-round__hint">' . $this->t('For birds you have now, or bought. Enter all birds of one breed in one flock at once.') . '</p>',
      ],
      'bands' => $this->colorAndBands($this->t('Band numbers'), ['add']),
      'breed' => $this->selectField($this->t('Breed'), ['add', 'breed'], array_combine($breeds, $breeds)),
      'other' => [
        '#type' => 'textfield',
        '#title' => $this->t('Or another breed'),
        '#maxlength' => 100,
        '#attributes' => ['autocomplete' => 'off'],
        '#parents' => ['add', 'other'],
      ],
      'where' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['birds__pair']],
        'flock' => $this->selectField($this->t('Flock'), ['add', 'flock'], $flocks),
        'sex' => $this->sexField(['add', 'sex']),
      ],
      'counted' => $counts ? [
        '#type' => 'radios',
        '#title' => $this->t('Already counted in that flock?'),
        '#description' => $this->t('Birds without bands on record: @counts.', ['@counts' => implode(', ', $counts)]),
        '#options' => [
          'yes' => $this->t('Yes, the flock has as many birds as before'),
          'no' => $this->t('No, these are more birds'),
        ],
        '#attributes' => ['class' => ['birds__choice']],
        '#parents' => ['add', 'counted'],
      ] : [],
    ];
  }

  /**
   * Build a drop-down list for the sex.
   */
  protected function sexField(array $parents): array {
    $field = $this->selectField($this->t('Sex'), $parents, ['F' => $this->t('Female'), 'M' => $this->t('Male')]);
    $field['#empty_option'] = $this->t('Not known');
    return $field;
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

  /**
   * Build the band colors to pick from, and a box for the numbers.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $title
   *   The title of the box.
   * @param array $parents
   *   The parents of the fields.
   * @param bool $new
   *   Whether the bands are new, so that they can have a new color.
   */
  protected function colorAndBands(TranslatableMarkup $title, array $parents, bool $new = TRUE): array {
    $colors = $this->register->colorOptions();
    return [
      'color' => [
        '#type' => 'radios',
        '#title' => $this->t('Band color'),
        '#options' => ['' => $this->t('None')] + $colors,
        '#default_value' => '',
        '#attributes' => ['class' => ['birds__colors']],
        '#parents' => [...$parents, 'color'],
        '#access' => (bool) $colors,
      ],
      'new_color' => [
        '#type' => 'textfield',
        '#title' => $this->t('Or add a color'),
        '#maxlength' => 30,
        '#attributes' => ['autocomplete' => 'off', 'placeholder' => $this->t('Such as lime')],
        '#wrapper_attributes' => ['class' => ['birds__new-color']],
        '#parents' => [...$parents, 'new_color'],
        '#access' => $new,
      ],
      'bands' => $this->bandsField($title, [...$parents, 'bands']),
    ];
  }

}
