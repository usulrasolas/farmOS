<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Plugin\QuickForm;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_location\AssetLocationInterface;
use Drupal\farm_quick\Attribute\QuickForm;
use Drupal\farm_quick\Plugin\QuickForm\QuickFormBase;
use Drupal\farm_waterfowl\FeedGroups;
use Drupal\farm_waterfowl\FlockList;
use Drupal\farm_waterfowl\InvalidRoundException;
use Drupal\farm_waterfowl\RoundRecorder;

/**
 * Daily round quick form.
 *
 * The form works as a plain form. With JavaScript, js/daily_round.js sends the
 * round in the background and keeps it on the phone until it is saved.
 */
#[QuickForm(
  id: 'daily_round',
  label: new TranslatableMarkup('Daily round'),
  description: new TranslatableMarkup('Record feed, eggs, estimated bird counts and problems for every flock at once.'),
  helpText: new TranslatableMarkup('Fill in only what you did. Everything is optional.'),
  permissions: [
    'access asset collection',
    'create harvest log',
    'create observation log',
  ],
)]
class DailyRound extends QuickFormBase {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    EntityTypeManagerInterface $entity_type_manager,
    AccountInterface $current_user,
    protected FlockList $flockList,
    protected FeedGroups $feedGroups,
    protected RoundRecorder $recorder,
    protected AssetLocationInterface $assetLocation,
    protected UuidInterface $uuid,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $entity_type_manager, $current_user);
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {

    // Each page needs its own round ID.
    $form['#cache']['max-age'] = 0;
    $form['#attributes']['class'][] = 'daily-round';

    $flocks = $this->flockList->load();
    if (!$flocks) {
      $form['empty'] = [
        '#markup' => $this->t('There are no flocks yet. <a href=":url">Add a group asset</a> for each flock, and it will show here.', [
          ':url' => Url::fromRoute('entity.asset.add_page')->toString(),
        ]),
      ];
      $form['actions']['submit'] = ['#type' => 'submit', '#value' => $this->t('Save'), '#access' => FALSE];
      return $form;
    }

    $form['round_id'] = [
      '#type' => 'hidden',
      '#default_value' => $this->uuid->generate(),
    ];
    if ($groups = $this->feedGroups->load()) {
      $form['feed'] = [
        '#type' => 'fieldset',
        '#title' => $this->t('Feed'),
        '#attributes' => ['class' => ['daily-round__flock', 'daily-round__feed']],
      ];
      foreach ($groups as $key => $group) {
        $form['feed'][$key] = [
          '#type' => 'fieldset',
          '#title' => $group['name'],
          '#attributes' => ['class' => ['daily-round__member']],
          'first' => $this->feedFields($group, $key, 0),
          'more' => [
            '#type' => 'details',
            '#title' => $this->t('Second feed'),
            '#open' => ($group['last'][1] ?? '') !== '',
            '#attributes' => ['class' => ['daily-round__more']],
            'second' => $this->feedFields($group, $key, 1),
          ],
        ];
      }
    }
    $form['flocks'] = ['#tree' => TRUE];
    foreach ($flocks as ['flock' => $flock, 'members' => $members]) {
      $form['flocks'][$flock->id()] = $this->flockCard($flock, $members);
    }

    $form['actions'] = [
      '#type' => 'actions',
      '#weight' => 1000,
      'status' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['daily-round__status'], 'role' => 'status'],
      ],
      'submit' => [
        '#type' => 'submit',
        '#value' => $this->t('Save'),
        '#button_type' => 'primary',
      ],
    ];
    $form['#attached']['library'][] = 'farm_waterfowl/daily_round';
    $form['#attached']['drupalSettings']['farmWaterfowl'] = [
      'uid' => (int) $this->currentUser->id(),
      'saveUrl' => Url::fromRoute('farm_waterfowl.round')->toString(),
      'tokenUrl' => Url::fromRoute('system.csrftoken')->toString(),
      'loginUrl' => Url::fromRoute('user.login', [], ['query' => ['destination' => '/quick/daily_round']])->toString(),
    ];
    return $form;
  }

  /**
   * Build the boxes for one feed of a feeding group.
   *
   * The feed that the group had last is already picked. PHP makes the key an
   * integer when it happens to have no letters.
   */
  protected function feedFields(array $group, int|string $key, int $row): array {
    $feeds = $this->feedGroups->feeds();
    $amount = $this->numberField($this->t('Amount, @unit', ['@unit' => $group['unit']]), ['feed', $key, $row, 'amount']);
    $amount['#attributes']['inputmode'] = 'decimal';
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['daily-round__feeding']],
      'amount' => $amount,
      'type' => [
        '#type' => 'select',
        '#title' => $this->t('Feed'),
        '#options' => ['' => $this->t('Pick a feed')] + array_combine($feeds, $feeds),
        '#default_value' => $group['last'][$row] ?? '',
        '#parents' => ['feed', $key, $row, 'type'],
      ],
    ];
  }

  /**
   * Build the card for one flock and the flocks inside it.
   */
  protected function flockCard(AssetInterface $flock, array $members): array {
    $id = $flock->id();
    $places = array_map(fn (AssetInterface $place) => $place->label(), $this->assetLocation->getLocation($flock));
    $card = [
      '#type' => 'fieldset',
      '#title' => $flock->label(),
      '#attributes' => ['class' => ['daily-round__flock']],
      'place' => [
        '#plain_text' => implode(', ', $places),
        '#prefix' => '<div class="daily-round__place">',
        '#suffix' => '</div>',
        '#access' => (bool) $places,
      ],
      'eggs' => $this->eggFields($flock),
    ];

    foreach ($members as $member) {
      $card['members'][$member->id()] = [
        '#type' => 'fieldset',
        '#title' => $member->label(),
        '#attributes' => ['class' => ['daily-round__member']],
        'eggs' => $this->eggFields($member),
      ];
    }
    if ($members) {
      $card['eggs']['#prefix'] = '<p class="daily-round__hint">' . $this->t('Eggs you can’t match to a nest below') . '</p>';
    }

    $card['count'] = $this->numberField($this->t('Birds, about'), ['flocks', $id, 'count']);
    $problem = ['flocks', $id, 'problem'];
    $card['problem'] = [
      '#type' => 'details',
      '#title' => $this->t('Problem'),
      '#attributes' => ['class' => ['daily-round__problem']],
      'kind' => [
        '#type' => 'radios',
        '#title' => $this->t('What happened?'),
        '#options' => [
          'died' => $this->t('Died'),
          'sick' => $this->t('Sick or hurt'),
          'other' => $this->t('Other'),
        ],
        '#parents' => [...$problem, 'kind'],
      ],
      'number' => $this->numberField($this->t('How many birds'), [...$problem, 'number']),
      'band' => [
        '#type' => 'textfield',
        '#title' => $this->t('Band number'),
        '#maxlength' => 64,
        '#attributes' => ['autocomplete' => 'off'],
        '#parents' => [...$problem, 'band'],
      ],
      'note' => [
        '#type' => 'textarea',
        '#title' => $this->t('What you saw'),
        '#rows' => 2,
        '#parents' => [...$problem, 'note'],
      ],
    ];
    return $card;
  }

  /**
   * Build the egg boxes for a flock.
   */
  protected function eggFields(AssetInterface $flock): array {
    $titles = [
      'table' => $this->t('Table eggs'),
      'hatching' => $this->t('Hatching'),
      'cracked' => $this->t('Cracked'),
    ];
    $fields = ['#type' => 'container', '#attributes' => ['class' => ['daily-round__eggs']]];
    foreach ($titles as $grade => $title) {
      $fields[$grade] = $this->numberField($title, ['flocks', $flock->id(), $grade]);
    }
    return $fields;
  }

  /**
   * Build a box for a number.
   *
   * This is a text box with a number keypad. In a number box, browsers report
   * a mistyped value as blank, and it would be lost without a word.
   */
  protected function numberField(string|TranslatableMarkup $title, array $parents): array {
    return [
      '#type' => 'textfield',
      '#title' => $title,
      '#size' => 6,
      '#maxlength' => 12,
      '#attributes' => ['inputmode' => 'numeric', 'autocomplete' => 'off'],
      '#parents' => $parents,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    try {
      $this->recorder->validate($form_state->getValues());
    }
    catch (InvalidRoundException $e) {
      $form_state->setErrorByName('', $e->getMessage());
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $logs = $this->recorder->record([
      'id' => $form_state->getValue('round_id'),
      'feed' => $form_state->getValue('feed'),
      'flocks' => $form_state->getValue('flocks'),
    ]);
    if ($logs) {
      $this->messenger()->addStatus($this->formatPlural(count($logs), 'Saved 1 record.', 'Saved @count records.'));
    }
    else {
      $this->messenger()->addWarning($this->t('This page was already saved, so nothing was saved this time. Enter anything new here.'));
    }
  }

}
