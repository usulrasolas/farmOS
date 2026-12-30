<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Plugin\QuickForm;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_quick\Attribute\QuickForm;
use Drupal\farm_quick\Plugin\QuickForm\QuickFormBase;
use Drupal\farm_waterfowl\Breeds;
use Drupal\farm_waterfowl\EggBatches;
use Drupal\farm_waterfowl\FlockList;
use Drupal\farm_waterfowl\HatchMath;
use Drupal\farm_waterfowl\IncubationRecorder;
use Drupal\farm_waterfowl\InvalidRoundException;
use Drupal\farm_waterfowl\Stock;
use Drupal\farm_waterfowl\Traits\PhoneFormTrait;
use Drupal\farm_waterfowl\WaitingList;
use Drupal\log\Entity\LogInterface;

/**
 * Incubation quick form.
 *
 * It has a card for each batch in the incubator, with the one due first on top,
 * and a card to set new eggs. Like the daily round, it works as a plain form,
 * and with JavaScript it keeps an entry on the phone until it is saved.
 */
#[QuickForm(
  id: 'incubation',
  label: new TranslatableMarkup('Incubation'),
  description: new TranslatableMarkup('Set eggs, see what is due, and record candling and hatches.'),
  helpText: new TranslatableMarkup('Fill in only what you did. The batch that is due first is on top.'),
  permissions: [
    'access asset collection',
    'create egg_batch asset',
    'create animal asset',
    'create incubation log',
  ],
)]
class Incubation extends QuickFormBase {

  use PhoneFormTrait;

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    EntityTypeManagerInterface $entity_type_manager,
    AccountInterface $current_user,
    protected FlockList $flockList,
    protected Breeds $breeds,
    protected EggBatches $eggBatches,
    protected IncubationRecorder $recorder,
    protected ConfigFactoryInterface $configFactory,
    protected TimeInterface $time,
    protected UuidInterface $uuid,
    protected WaitingList $waitingList,
    protected Stock $stock,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $entity_type_manager, $current_user);
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {

    // Each page needs its own entry ID.
    $form['#cache']['max-age'] = 0;
    $form['#attributes']['class'][] = 'daily-round';

    $form['round_id'] = [
      '#type' => 'hidden',
      '#default_value' => $this->uuid->generate(),
    ];
    $batches = $this->eggBatches->open();
    $form['batches'] = ['#tree' => TRUE];
    foreach ($batches as $id => $data) {
      $form['batches'][$id] = $this->batchCard($data);
    }
    $form['set'] = $this->setCard(!$batches);
    $form['brood'] = $this->broodCard();
    $form['results'] = [
      '#type' => 'link',
      '#title' => $this->t('Hatch results'),
      '#url' => Url::fromRoute('farm_waterfowl.hatches'),
    ];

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
    $form['#attached']['library'][] = 'farm_waterfowl/incubation';
    $form['#attached']['drupalSettings']['farmWaterfowl'] = [
      'uid' => (int) $this->currentUser->id(),
      'store' => 'incubation',
      // What can be entered next depends on what was saved.
      'reload' => TRUE,
      'saveUrl' => Url::fromRoute('farm_waterfowl.incubation')->toString(),
      'tokenUrl' => Url::fromRoute('system.csrftoken')->toString(),
      'loginUrl' => Url::fromRoute('user.login', [], ['query' => ['destination' => '/quick/incubation']])->toString(),
      'lastBreeds' => (object) $this->lastBreeds(),
    ];
    return $form;
  }

  /**
   * Build the card for one batch.
   */
  protected function batchCard(array $data): array {
    $batch = $data['batch'];
    assert($batch instanceof AssetInterface);
    $parents = ['batches', $batch->id()];
    $now = $this->time->getCurrentTime();
    $day = $data['set_on'] === NULL ? NULL : EggBatches::days($data['set_on'], $now);

    $facts = [];
    if ($day !== NULL) {
      $facts[] = $this->t('Day @day', ['@day' => $day]);
    }
    $facts[] = $this->t('@left of @eggs eggs left', ['@left' => $data['left'], '@eggs' => $data['eggs']]);
    if ($data['hatched']) {
      $facts[] = $this->t('@hatched hatched', ['@hatched' => $data['hatched']]);
    }
    $fertility = HatchMath::rates([$data])['fertility'];
    if ($fertility !== NULL) {
      $facts[] = $this->t('@percent fertile', ['@percent' => HatchMath::percent($fertility)]);
    }

    $card = [
      '#type' => 'fieldset',
      '#id' => "batch-{$batch->id()}",
      '#title' => $this->name($batch->label()),
      '#attributes' => ['class' => ['daily-round__flock']],
      'facts' => [
        '#plain_text' => implode(' · ', $facts),
        '#prefix' => '<div class="daily-round__place">',
        '#suffix' => '</div>',
      ],
      'due' => [
        '#plain_text' => $data['due'] ? $this->due((string) key($data['due']), reset($data['due']), $now, $data['watch_from']) : '',
        '#prefix' => '<div class="daily-round__due">',
        '#suffix' => '</div>',
        '#access' => (bool) $data['due'],
      ],
      'later' => [
        '#plain_text' => implode(' · ', array_map(
          fn (string $step, LogInterface $log) => $this->t('@step @date', [
            '@step' => $this->stepName($step, $log),
            '@date' => date('M j', (int) $log->get('timestamp')->value),
          ]),
          array_keys(array_slice($data['due'], 1)),
          array_slice($data['due'], 1),
        )),
        '#prefix' => '<div class="daily-round__place">',
        '#suffix' => '</div>',
        '#access' => count($data['due']) > 1,
      ],
      'found' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['daily-round__eggs']],
        'clear' => $this->numberField($this->t('Clear'), [...$parents, 'clear']),
        'stopped' => $this->numberField($this->t('Stopped growing'), [...$parents, 'stopped']),
      ],
    ];

    $expected = $this->waitingList->expected($batch);
    $promised = $this->waitingList->promised($batch);
    if ($expected || $promised) {
      $values = ['@expected' => $expected['expected'] ?? 0, '@cautious' => $expected['cautious'] ?? 0, '@promised' => $promised];
      $card['waiting'] = [
        '#plain_text' => implode(' ', array_filter([
          $expected ? $this->t('Expected to hatch: about @expected. Count on @cautious.', $values) : NULL,
          $promised ? $this->t('Promised: @promised.', $values) : NULL,
        ])),
        '#prefix' => $promised > ($expected['cautious'] ?? $data['left'] + $data['hatched']) ? '<div class="daily-round__due">' : '<div class="daily-round__place">',
        '#suffix' => '</div>',
        '#weight' => -1,
      ];
      $card['facts']['#weight'] = $card['due']['#weight'] = $card['later']['#weight'] = -2;
    }

    // Show a step once it is near, to keep the card short.
    $lockdown = $data['due']['lockdown'] ?? NULL;
    $days_to_lockdown = $lockdown ? EggBatches::days($now, (int) $lockdown->get('timestamp')->value) : 0;
    if (!$data['moved'] && $days_to_lockdown <= 3) {
      $card['moved'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Moved to the hatcher'),
        '#parents' => [...$parents, 'moved'],
      ];
    }

    // Hatching can start once the eggs are in the hatcher or should be.
    if ($data['moved'] || $days_to_lockdown <= 0) {
      $card['hatch'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['daily-round__eggs']],
        'hatched' => $this->numberField($data['hatched'] ? $this->t('Hatched since') : $this->t('Hatched'), [...$parents, 'hatched']),
      ];
      $card['brooder'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('They are in the brooder'),
        '#default_value' => TRUE,
        '#parents' => [...$parents, 'brooder'],
      ];
      $card['more'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('More may still hatch'),
        '#parents' => [...$parents, 'more'],
        '#suffix' => '<p class="daily-round__hint">' . $this->t('Leave this off when the hatch is over, and the batch closes. If none hatched, enter 0.') . '</p>',
      ];
    }
    $card['when'] = [
      '#type' => 'details',
      '#title' => $this->t('Not today?'),
      'date' => $this->dateField($this->t('Date it was done'), [...$parents, 'date'], $now),
    ];
    return $card;
  }

  /**
   * Name a step that is due.
   */
  protected function stepName(string $step, LogInterface $log): string {
    return (string) match ($step) {
      'candle' => $this->t('Candle'),
      'lockdown' => $this->t('Lockdown'),
      'hatch' => $this->t('Hatch'),
      default => $log->label(),
    };
  }

  /**
   * Say when a step is due.
   */
  protected function due(string $step, LogInterface $log, int $now, ?int $watch_from): TranslatableMarkup {
    $timestamp = (int) $log->get('timestamp')->value;
    $days = EggBatches::days($now, $timestamp);
    $args = [
      '@step' => $this->stepName($step, $log),
      '@date' => date('D, M j', $timestamp),
      '@days' => abs($days),
    ];
    if ($step === 'hatch' && $watch_from !== NULL && $days >= 0) {
      return $this->t('@step: watch from @start, usually around @date', ['@start' => date('D, M j', $watch_from)] + $args);
    }
    return match (TRUE) {
      $days === 0 => $this->t('@step: today', $args),
      $days === 1 => $this->t('@step: tomorrow', $args),
      $days === -1 => $this->t('@step: @date, 1 day ago', $args),
      $days < 0 => $this->t('@step: @date, @days days ago', $args),
      default => $this->t('@step: @date, in @days days', $args),
    };
  }

  /**
   * Build the card to set new eggs.
   */
  protected function setCard(bool $open): array {
    $flocks = $this->flockOptions($this->flockList->load());
    $card = [
      '#type' => 'details',
      '#title' => $this->t('Set eggs'),
      '#open' => $open,
      '#attributes' => ['class' => ['daily-round__flock', 'daily-round__set']],
    ];
    if (!$flocks) {
      $card['empty'] = $this->noFlocks('incubation');
      return $card;
    }
    $breeds = array_keys($this->breeds->load());
    $card['flock'] = $this->selectField($this->t('Laid by'), ['set', 'flock'], $flocks);
    $card['breed'] = $this->selectField($this->t('Breed'), ['set', 'breed'], array_combine($breeds, $breeds));
    $card['eggs'] = $this->numberField($this->t('Eggs'), ['set', 'eggs']);
    $left = $this->stock->eggs()['hatching'] ?? NULL;
    $card['left'] = $left === NULL ? [] : $this->hint($this->formatPlural($left, '1 hatching egg on hand', '@count hatching eggs on hand'));
    if ($incubators = $this->incubators()) {
      $card['incubator'] = $this->selectField($this->t('Incubator'), ['set', 'incubator'], $incubators);
    }
    $card['date'] = $this->dateField($this->t('Date set, if not today'), ['set', 'date'], $this->time->getCurrentTime());
    return $card;
  }

  /**
   * Build the card for young that hatched under a parent.
   */
  protected function broodCard(): array {
    $breeds = array_keys($this->breeds->load());
    $card = [
      '#type' => 'details',
      '#title' => $this->t('Hatched under a parent'),
      '#attributes' => ['class' => ['daily-round__flock', 'daily-round__set']],
    ];
    if ($flocks = $this->flockOptions($this->flockList->load())) {
      $card['flock'] = $this->selectField($this->t('Flock or pair, if known'), ['brood', 'flock'], $flocks);
    }
    $card['breed'] = $this->selectField($this->t('Breed'), ['brood', 'breed'], array_combine($breeds, $breeds));
    $card['hatched'] = $this->numberField($this->t('Hatched'), ['brood', 'hatched']);
    $card['date'] = $this->dateField($this->t('Date hatched, if not today'), ['brood', 'date'], $this->time->getCurrentTime());
    $card['brooder'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('In the brooder, not with the parent'),
      '#parents' => ['brood', 'brooder'],
    ];
    return $card;
  }

  /**
   * List the incubators chosen in the settings.
   */
  protected function incubators(): array {
    $ids = $this->configFactory->get('farm_waterfowl.settings')->get('incubators') ?? [];
    $incubators = [];
    foreach ($this->entityTypeManager->getStorage('asset')->loadMultiple($ids) as $id => $asset) {
      if (!$asset->get('archived')->value && $asset->get('is_location')->value && $asset->access('view', $this->currentUser)) {
        $incubators[$id] = $asset->label();
      }
    }
    return $incubators;
  }

  /**
   * Find the breed that was last set from each flock, to fill it in.
   */
  protected function lastBreeds(): array {
    $storage = $this->entityTypeManager->getStorage('asset');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'egg_batch')
      ->sort('id', 'DESC')
      ->range(0, 100)
      ->execute();
    $breeds = [];
    foreach ($storage->loadMultiple($ids) as $batch) {
      foreach (array_column($batch->get('parent')->getValue(), 'target_id') as $flock) {
        $breeds[$flock] ??= (string) $batch->get('egg_breed')->entity?->label();
      }
    }
    return array_intersect($breeds, array_keys($this->breeds->load()));
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    if ($this->recorder->wasSaved((string) $form_state->getValue('round_id'))) {
      return;
    }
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
      'batches' => $form_state->getValue('batches'),
      'set' => $form_state->getValue('set'),
      'brood' => $form_state->getValue('brood'),
    ]);
    if ($logs) {
      $this->messenger()->addStatus($this->formatPlural(count($logs), 'Saved 1 record.', 'Saved @count records.'));
    }
    else {
      $this->messenger()->addWarning($this->t('This page was already saved, so nothing was saved this time. Enter anything new here.'));
    }
  }

}
