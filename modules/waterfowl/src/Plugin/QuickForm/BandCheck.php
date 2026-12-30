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
use Drupal\farm_quick\Attribute\QuickForm;
use Drupal\farm_quick\Plugin\QuickForm\QuickFormBase;
use Drupal\farm_waterfowl\BandList;
use Drupal\farm_waterfowl\BirdRecorder;
use Drupal\farm_waterfowl\BirdRegister;
use Drupal\farm_waterfowl\EggBatches;
use Drupal\farm_waterfowl\FlockList;
use Drupal\farm_waterfowl\Traits\PhoneFormTrait;

/**
 * Band check quick form.
 *
 * It has a card for each flock, with a box to tick for each banded bird. After
 * a check, the card lists the birds that weren't seen until each is settled.
 */
#[QuickForm(
  id: 'band_check',
  label: new TranslatableMarkup('Band check'),
  description: new TranslatableMarkup('Tick the bands you see, and find out which birds are missing.'),
  helpText: new TranslatableMarkup('Tick every band you see. Birds you don’t tick stay on record until you say what happened to them.'),
  permissions: [
    'access asset collection',
    'create animal asset',
    'create observation log',
    'create incubation log',
  ],
)]
class BandCheck extends QuickFormBase {

  use PhoneFormTrait;

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    EntityTypeManagerInterface $entity_type_manager,
    AccountInterface $current_user,
    protected FlockList $flockList,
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
    $form = $this->birdForm($form, 'band_check');
    $now = $this->time->getCurrentTime();
    $colors = $this->register->colors();
    $form['#attached']['drupalSettings']['farmWaterfowl']['colors'] = $colors;
    $form['checks'] = ['#tree' => TRUE];
    foreach ($this->flockList->load() as ['flock' => $flock]) {
      $birds = [];
      foreach ($this->register->members($flock, $now, $now) as $id => $animal) {
        if (($band = BirdRegister::band($animal)) !== NULL) {
          $birds[$id] = BandList::format($band, $colors);
        }
      }
      if ($birds) {
        natcasesort($birds);
        $form['checks'][$flock->id()] = $this->flockCard($flock, $birds, $now);
      }
    }
    if (count($form['checks']) === 1) {
      $form['empty'] = [
        '#markup' => $this->t('No flock has banded birds yet. <a href=":url">Add them</a> first.', [':url' => Url::fromUserInput('/quick/birds')->toString()]),
      ];
      $form['actions']['submit']['#access'] = FALSE;
    }
    return $form;
  }

  /**
   * Build the card for one flock.
   *
   * @param \Drupal\asset\Entity\AssetInterface $flock
   *   The flock.
   * @param string[] $birds
   *   The bands in it, keyed by asset ID.
   * @param int $now
   *   The current time.
   */
  protected function flockCard(AssetInterface $flock, array $birds, int $now): array {
    $parents = ['checks', $flock->id()];
    $total = $this->register->total($flock, $now, $now);
    $check = $this->register->lastCheck($flock, $now);
    $facts = [$this->t('@number banded', ['@number' => $total['banded']])];
    if ($total['unbanded']) {
      $facts[] = $this->t('@number without bands', ['@number' => $total['unbanded']]);
    }
    $days = $check ? EggBatches::days((int) $check->get('timestamp')->value, $now) : NULL;
    $facts[] = match ($days) {
      NULL => $this->t('never checked'),
      0 => $this->t('checked today'),
      default => $this->formatPlural($days, 'checked 1 day ago', 'checked @count days ago'),
    };

    $card = [
      '#type' => 'details',
      '#title' => $this->name($flock->label()),
      '#attributes' => ['class' => ['daily-round__flock', 'daily-round__set', 'band-check']],
      'facts' => [
        '#plain_text' => implode(' · ', $facts),
        '#prefix' => '<div class="daily-round__place">',
        '#suffix' => '</div>',
      ],
    ];
    if ($check) {
      $card['last'] = [
        '#type' => 'link',
        '#title' => $check->label(),
        '#url' => $check->toUrl(),
      ];
      $missing = $this->register->missing($flock, $check, $now);
      if ($missing) {
        $card['#open'] = TRUE;
        $card['missing'] = [
          '#type' => 'fieldset',
          '#title' => $this->t('Not seen at that check'),
          '#description' => $this->t('A bird you are still looking for stays on record.'),
        ];
        foreach ($missing as $id => $bird) {
          $card['missing'][$id] = [
            '#type' => 'select',
            '#title' => $this->name($bird->label()),
            '#options' => [
              'died' => $this->t('Died'),
              'sold' => $this->t('Sold'),
              'missing' => $this->t('Missing, take it off the record'),
            ],
            '#empty_option' => $this->t('Still looking'),
            '#parents' => ['fate', $id],
          ];
        }
      }
    }

    $card['all'] = [
      '#type' => 'checkbox',
      '#title' => $this->formatPlural(count($birds), 'The banded bird was seen', 'All @count banded birds were seen'),
      '#parents' => [...$parents, 'all'],
    ];
    $card['except'] = $this->bandsField($this->t('Or all except these bands'), [...$parents, 'except']);
    $card['except']['#description'] = $this->t('Everything else then counts as seen. Or tick each bird below.');
    $card['find'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Find a band'),
      '#attributes' => ['class' => ['band-check__find'], 'autocomplete' => 'off', 'autocapitalize' => 'off'],
      '#description' => $this->t('Type a number and press Enter to tick it. Pick a color to see only those bands.'),
      '#wrapper_attributes' => ['class' => ['js-show']],
      '#parents' => ['find', $flock->id()],
    ];
    $card['seen'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Seen'),
      '#attributes' => ['class' => ['band-check__birds']],
    ];
    foreach ($birds as $id => $band) {
      $card['seen'][$id] = [
        '#type' => 'checkbox',
        '#title' => $this->name($band),
        '#parents' => [...$parents, 'seen', $id],
      ];
    }
    $card['other'] = $this->bandsField($this->t('Bands that aren’t listed above'), [...$parents, 'other']);
    if ($total['unbanded']) {
      $card['unbanded'] = $this->numberField($this->t('Birds without bands'), [...$parents, 'unbanded']);
    }
    return $card;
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
