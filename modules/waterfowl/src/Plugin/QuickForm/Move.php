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
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_group\GroupMembershipInterface;
use Drupal\farm_quick\Attribute\QuickForm;
use Drupal\farm_quick\Plugin\QuickForm\QuickFormBase;
use Drupal\farm_waterfowl\BirdRegister;
use Drupal\farm_waterfowl\FlockList;
use Drupal\farm_waterfowl\MoveRecorder;
use Drupal\farm_waterfowl\Places;
use Drupal\farm_waterfowl\Traits\PhoneFormTrait;

/**
 * Move quick form.
 *
 * It moves a flock, banded birds or young without bands to a place. If another
 * flock lives there, it asks whether they join that flock.
 */
#[QuickForm(
  id: 'move',
  label: new TranslatableMarkup('Move'),
  description: new TranslatableMarkup('Move a flock or some birds to another place or flock, and set where a flock lives.'),
  helpText: new TranslatableMarkup('Pick who moved and where to. A place that isn’t in the list yet can be typed.'),
  permissions: [
    'access asset collection',
    'create animal asset',
    'create observation log',
    'create incubation log',
  ],
)]
class Move extends QuickFormBase {

  use PhoneFormTrait;

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    EntityTypeManagerInterface $entity_type_manager,
    AccountInterface $current_user,
    protected FlockList $flockList,
    protected BirdRegister $register,
    protected Places $places,
    protected MoveRecorder $recorder,
    protected GroupMembershipInterface $groupMembership,
    protected TimeInterface $time,
    protected UuidInterface $uuid,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $entity_type_manager, $current_user);
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    return $this->places->during(fn () => $this->fields($form));
  }

  /**
   * Build the form from what is on record now.
   */
  protected function fields(array $form): array {
    $form = $this->birdForm($form, 'move', 'farm_waterfowl.move');
    $now = $this->time->getCurrentTime();
    $list = $this->flockList->load();
    if (!$list) {
      $form['empty'] = $this->noFlocks('move');
      $form['actions']['submit']['#access'] = FALSE;
      return $form;
    }
    $flocks = $this->flockOptions($list);
    $young = $this->register->young($now);
    $places = $this->places->load();
    $hosts = array_map(fn (AssetInterface $place) => $this->places->hosts($place, $now), $places);
    $assets = $this->entityTypeManager->getStorage('asset')->loadMultiple(array_keys($flocks));

    $form['#attached']['library'][] = 'farm_waterfowl/move';
    // What the page needs to ask only what matters for the choice so far.
    $settings = ['places' => [], 'inside' => [], 'apart' => [], 'young' => []];
    foreach ($hosts as $id => $there) {
      $settings['places'][$id] = [
        'name' => $places[$id]->label(),
        'hosts' => array_map(strval(...), array_keys($there)),
        'flocks' => $this->shortList($there),
      ];
    }
    foreach ($assets as $id => $flock) {
      $settings['inside']["flock:$id"] = array_map(strval(...), array_keys($this->places->flocks($flock, $now)));
      if ($this->hasApart($flock, $now)) {
        $settings['apart'][] = "flock:$id";
      }
    }
    foreach ($young as $id => $data) {
      $settings['inside']["young:$id"] = array_map(strval(...), array_keys($this->places->flocks($data['young'], $now)));
      if (!$data['general']) {
        $settings['young'][] = "young:$id";
      }
    }
    $form['#attached']['drupalSettings']['farmWaterfowl']['move'] = $settings;

    $form['who'] = $this->card($this->t('Who moved?')) + $this->whoFields($assets, $flocks, $young, $now);
    $form['where'] = $this->card($this->t('Where to?')) + $this->whereFields($places, $hosts, $flocks, $now);
    $form['now'] = $this->nowCard($places, $assets, $now);
    return $form;
  }

  /**
   * Start a card.
   */
  protected function card(TranslatableMarkup $title): array {
    return [
      '#type' => 'fieldset',
      '#title' => $title,
      '#attributes' => ['class' => ['daily-round__flock', 'daily-round__set']],
    ];
  }

  /**
   * Build the fields for who moved.
   */
  protected function whoFields(array $assets, array $flocks, array $young, int $now): array {
    $who = [];
    foreach ($flocks as $id => $name) {
      $where = $this->names($this->places->of($assets[$id], $now));
      $who[(string) $this->t('A whole flock')]["flock:$id"] = $name . ($where === '' ? '' : " ($where)");
    }
    foreach ($young as $id => $data) {
      $who[(string) $this->t('Birds without bands')]["young:$id"] = "{$data['young']->label()} ({$data['number']})";
    }
    $colors = $this->register->colorOptions();
    $banded = $this->register->banded() || $this->register->banded(TRUE);
    return [
      'who' => $this->selectField($this->t('A flock, or birds without bands'), ['move', 'who'], $who),
      'bands' => [
        '#type' => 'details',
        '#title' => $this->t('Or by band'),
      ] + ($banded ? [
        'color' => [
          '#type' => 'radios',
          '#title' => $this->t('Band color'),
          '#options' => ['' => $this->t('None')] + $colors,
          '#default_value' => '',
          '#attributes' => ['class' => ['birds__colors']],
          '#parents' => ['move', 'color'],
          '#access' => (bool) $colors,
        ],
        'bands' => $this->bandsField($this->t('Band numbers'), ['move', 'bands']),
      ] : [
        'empty' => $this->hint($this->t('No banded birds are on record yet. <a href=":url">Add them</a> first, and then they can be moved one by one.', [
          ':url' => Url::fromUserInput('/quick/birds')->toString(),
        ])),
      ]),
      'young' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['move__young']],
        'number' => $this->numberField($this->t('How many, if not all'), ['move', 'number']),
        'stage' => [
          '#access' => (bool) array_filter($young, fn (array $data) => !$data['general']),
          '#type' => 'radios',
          '#title' => $this->t('Where are these young now?'),
          '#options' => [
            'brooder' => $this->t('Still inside, such as in a brooder'),
            'outside' => $this->t('Outside'),
          ],
          '#attributes' => ['class' => ['birds__choice', 'move__stage']],
          '#parents' => ['move', 'stage'],
        ],
        '#access' => (bool) $young,
      ],
    ];
  }

  /**
   * Build the fields for where they went.
   */
  protected function whereFields(array $places, array $hosts, array $flocks, int $now): array {
    $options = [];
    foreach ($places as $id => $place) {
      $options[$id] = $place->label() . ($hosts[$id] ? " ({$this->shortList($hosts[$id])})" : '');
    }
    $may_add = $this->entityTypeManager->getAccessControlHandler('asset')->createAccess('structure', $this->currentUser);
    $join = ['stay' => $this->t('No, they keep the flock they are in')];
    foreach ($flocks as $id => $name) {
      $join["flock:$id"] = $this->t('Yes, they join @flock', ['@flock' => ltrim((string) $name, '– ')]);
    }
    $join['own'] = $this->t('This flock becomes a flock of its own');
    return [
      'place' => $places
        ? $this->selectField($this->t('Place'), ['move', 'place'], $options)
        : $this->hint($may_add ? $this->t('There are no places yet. Type the first one here, such as a pen.') : $this->t('There are no places yet. Ask the farm manager to add them.')),
      'new_place' => [
        '#type' => 'textfield',
        '#title' => $places ? $this->t('Or a new place') : $this->t('New place'),
        '#maxlength' => 100,
        '#attributes' => ['autocomplete' => 'off', 'placeholder' => $this->t('Such as Call duck pen')],
        '#parents' => ['move', 'new_place'],
        '#access' => $may_add,
      ],
      'join' => [
        '#type' => 'radios',
        '#title' => $this->t('Do they join a flock?'),
        '#options' => $join,
        '#attributes' => ['class' => ['birds__choice', 'move__join']],
        '#parents' => ['move', 'join'],
      ],
      'home' => [
        '#type' => 'checkbox',
        '#title' => $this->t('This is the home of this flock from now on'),
        '#wrapper_attributes' => ['class' => ['move__home']],
        '#parents' => ['move', 'home'],
      ],
      'bring' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Also bring its birds that are somewhere else'),
        '#wrapper_attributes' => ['class' => ['move__bring']],
        '#parents' => ['move', 'bring'],
      ],
      'more' => [
        '#type' => 'details',
        '#title' => $this->t('Not today, or a note?'),
        'date' => $this->dateField($this->t('Date they moved'), ['move', 'date'], $now),
        'note' => [
          '#type' => 'textarea',
          '#title' => $this->t('Note'),
          '#rows' => 2,
          '#parents' => ['move', 'note'],
        ],
      ],
    ];
  }

  /**
   * List who is where.
   */
  protected function nowCard(array $places, array $flocks, int $now): array {
    $items = [];
    foreach ($places as $place) {
      $there = $this->places->at($place, $now);
      $groups = array_filter($there, fn (AssetInterface $asset) => $asset->bundle() === 'group');
      $parts = [];
      foreach ($this->outermost($groups, $now) as $flock) {
        $parts[] = $flock->label() . ($this->places->home($flock)?->id() === $place->id() ? ' ' . $this->t('(home)') : '');
      }
      foreach ($this->places->residents($place) as $id => $flock) {
        if (!isset($groups[$id])) {
          $parts[] = $this->t('home of @flock, who are away', ['@flock' => $flock->label()]);
        }
      }
      $alone = array_filter(
        array_diff_key($there, $groups),
        fn (AssetInterface $animal) => !array_intersect_key($this->places->flocks($animal, $now), $groups),
      );
      if ($alone) {
        $parts[] = $this->t('kept there: @birds', ['@birds' => $this->shortList($alone)]);
      }
      $items[] = [
        '#type' => 'inline_template',
        '#template' => '{{ place }}: {{ who }}',
        '#context' => [
          'place' => $place->toLink(),
          'who' => $parts ? implode(', ', $parts) : $this->t('empty'),
        ],
      ];
    }
    $unknown = array_filter($this->outermost($flocks, $now), fn (AssetInterface $flock) => !$this->places->of($flock, $now));
    if ($unknown) {
      $items[] = $this->t('No place entered yet: @flocks', ['@flocks' => $this->names($unknown)]);
    }
    return [
      '#type' => 'details',
      '#title' => $this->t('Who is where now'),
      '#open' => TRUE,
      '#attributes' => ['class' => ['daily-round__flock', 'daily-round__set']],
      'list' => ['#theme' => 'item_list', '#items' => $items],
    ];
  }

  /**
   * Leave out the flocks that are inside another one of the same list.
   */
  protected function outermost(array $flocks, int $now): array {
    return array_filter($flocks, fn (AssetInterface $flock) => !array_intersect_key(
      array_diff_key($this->places->flocks($flock, $now), [$flock->id() => TRUE]),
      $flocks,
    ));
  }

  /**
   * Check whether some birds of a flock are somewhere else than the flock.
   */
  protected function hasApart(AssetInterface $flock, int $now): bool {
    $here = $this->places->of($flock, $now);
    foreach ($this->groupMembership->getGroupMembers([$flock], TRUE, $now) as $member) {
      $where = $member->get('archived')->value ? [] : $this->places->of($member, $now);
      if ($where && !array_intersect_key($where, $here)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Join the names of some assets.
   */
  protected function names(array $assets): string {
    return implode(', ', array_map(fn (AssetInterface $asset) => (string) $asset->label(), $assets));
  }

  /**
   * Join the first few names of some assets.
   */
  protected function shortList(array $assets): string {
    return $this->names(array_slice($assets, 0, 3)) . (count($assets) > 3 ? ' +' . (count($assets) - 3) : '');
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
