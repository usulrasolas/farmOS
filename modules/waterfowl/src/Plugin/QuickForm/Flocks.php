<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Plugin\QuickForm;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\asset\Entity\Asset;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_quick\Attribute\QuickForm;
use Drupal\farm_quick\Plugin\QuickForm\QuickFormBase;
use Drupal\farm_waterfowl\BirdRecorder;
use Drupal\farm_waterfowl\BirdRegister;
use Drupal\farm_waterfowl\FlockList;
use Drupal\farm_waterfowl\InvalidRoundException;
use Drupal\farm_waterfowl\Traits\PhoneFormTrait;
use Drupal\log\Entity\Log;

/**
 * Flocks quick form.
 *
 * Every other form needs flocks. This adds several at once by name, sets how
 * many birds each has, and leaves the rest of a group asset to its own page.
 */
#[QuickForm(
  id: 'flocks',
  label: new TranslatableMarkup('Flocks'),
  description: new TranslatableMarkup('Add flocks, goose pairs and a sick pen, and enter how many birds each has.'),
  helpText: new TranslatableMarkup('Birds that share a pen overnight are one flock, because their eggs can’t be told apart.'),
  permissions: [
    'access asset collection',
    'create group asset',
    'create observation log',
  ],
)]
class Flocks extends QuickFormBase {

  use PhoneFormTrait;

  /**
   * Longest name accepted.
   */
  protected const int MAX_LENGTH = 100;

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    EntityTypeManagerInterface $entity_type_manager,
    AccountInterface $current_user,
    protected FlockList $flockList,
    protected Connection $database,
    protected BirdRecorder $recorder,
    protected BirdRegister $register,
    protected TimeInterface $time,
    protected UuidInterface $uuid,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $entity_type_manager, $current_user);
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $form['#cache']['max-age'] = 0;
    $form['#attributes']['class'][] = 'daily-round';
    $form['#attached']['library'][] = 'farm_waterfowl/daily_round';

    $list = $this->flockList->load();
    if ($list) {
      $form['count'] = [
        '#type' => 'fieldset',
        '#title' => $this->t('Flocks you have'),
        '#tree' => TRUE,
        '#attributes' => ['class' => ['daily-round__flock', 'daily-round__set']],
        'hint' => $this->hint($this->t('Enter how many birds a flock has now, with and without bands. Leave it blank to keep the number on record.')),
      ];
      foreach ($list as ['flock' => $flock, 'members' => $members]) {
        $form['count'][$flock->id()] = $this->countField($flock, (bool) $members);
        foreach ($members as $member) {
          $form['count'][$member->id()] = $this->countField($member, FALSE);
        }
      }
    }
    $form['names'] = [
      '#type' => 'textarea',
      '#title' => $list ? $this->t('Add flocks') : $this->t('Your flocks'),
      '#description' => $this->t('One name on each line.'),
      '#attributes' => ['placeholder' => $this->t("Farm ducks\nCall ducks\nGeese"), 'autocomplete' => 'off'],
      '#rows' => $list ? 2 : 4,
      '#required' => !$list,
    ];
    if ($list) {
      $form['inside'] = [
        '#type' => 'select',
        '#title' => $this->t('Part of'),
        '#description' => $this->t('Only for goose pairs and trios, so that their eggs also count for the geese.'),
        '#options' => array_combine(
          array_map(fn (array $row) => $row['flock']->id(), $list),
          array_map(fn (array $row) => $row['flock']->label(), $list),
        ),
        '#empty_option' => $this->t('Nothing, it is a flock of its own'),
      ];
      $form['places'] = $this->hint($this->t('To say where a flock lives, <a href=":url">move it</a> there.', [
        ':url' => Url::fromUserInput('/quick/move')->toString(),
      ])) + ['#weight' => 1001];
      $settings = Url::fromRoute('farm_waterfowl.settings');
      $form['next'] = $this->hint($this->t('Next: <a href=":feed">say which flocks eat together</a>, <a href=":birds">add banded birds</a>, or start a <a href=":round">daily round</a>.', [
        ':feed' => $settings->toString(),
        ':birds' => Url::fromUserInput('/quick/birds')->toString(),
        ':round' => Url::fromUserInput('/quick/daily_round')->toString(),
      ])) + ['#weight' => 1001, '#access' => $settings->access($this->currentUser)];
    }
    $form['actions'] = [
      '#type' => 'actions',
      '#weight' => 1000,
      'submit' => ['#type' => 'submit', '#value' => $this->t('Save'), '#button_type' => 'primary'],
    ];
    return $form;
  }

  /**
   * Build the box for how many birds a flock has.
   */
  protected function countField(AssetInterface $flock, bool $has_members): array {
    $now = $this->time->getCurrentTime();
    ['banded' => $banded, 'unbanded' => $unbanded] = $this->register->total($flock, $now, $now);
    $facts = $banded + $unbanded
      ? $this->t('On record: @total = @banded banded + @unbanded without bands', ['@total' => $banded + $unbanded, '@banded' => $banded, '@unbanded' => $unbanded])
      : $this->t('No birds on record');
    $field = $this->numberField($this->t('@flock, birds in all', ['@flock' => $flock->label()]), ['count', $flock->id()]);
    $field['#description'] = $has_members ? $this->t('@facts. This includes the pairs below.', ['@facts' => $facts]) : $facts;
    return $field;
  }

  /**
   * Get the numbers of birds that were typed, as an entry for BirdRecorder.
   */
  protected function countEntry(FormStateInterface $form_state): ?array {
    $count = array_filter((array) $form_state->getValue('count', []), fn (mixed $value) => is_string($value) && trim($value) !== '');
    return $count ? ['id' => $this->uuid->generate(), 'count' => $count] : NULL;
  }

  /**
   * Get the names that were typed, without blank lines.
   *
   * @return string[]
   *   The names.
   */
  protected function names(FormStateInterface $form_state): array {
    $lines = array_map(
      fn (string $line) => trim((string) preg_replace('/\s+/u', ' ', $line)),
      preg_split('/\R/u', (string) $form_state->getValue('names')) ?: [],
    );
    return array_values(array_filter($lines, fn (string $line) => $line !== ''));
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    $taken = [];
    foreach ($this->flockList->load() as ['flock' => $flock, 'members' => $members]) {
      foreach ([$flock, ...$members] as $asset) {
        $taken[mb_strtolower((string) $asset->label())] = TRUE;
      }
    }
    // Two flocks with one name can't be told apart on the other forms.
    foreach ($this->names($form_state) as $name) {
      if (mb_strlen($name) > self::MAX_LENGTH) {
        $form_state->setErrorByName('names', $this->t('“@name…” is too long. A name can have up to @max characters.', [
          '@name' => mb_substr($name, 0, 20),
          '@max' => self::MAX_LENGTH,
        ]));
      }
      elseif (isset($taken[mb_strtolower($name)])) {
        $form_state->setErrorByName('names', $this->t('There is already a flock called @name.', ['@name' => $name]));
      }
      $taken[mb_strtolower($name)] = TRUE;
    }
    $entry = $this->countEntry($form_state);
    if ($entry) {
      try {
        $this->recorder->validate($entry);
      }
      catch (InvalidRoundException $e) {
        $form_state->setErrorByName('count', $e->getMessage());
      }
    }
    elseif (!$this->names($form_state)) {
      $form_state->setErrorByName('names', $this->t('Enter the number of birds in a flock, or the name of a new flock.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $transaction = $this->database->startTransaction();
    try {
      $entry = $this->countEntry($form_state);
      $counts = $entry ? $this->recorder->record($entry) : [];
      $flocks = [];
      foreach ($this->names($form_state) as $name) {
        $flock = Asset::create(['type' => 'group', 'name' => $name]);
        $flock->save();
        $flocks[] = $flock;
      }
      $inside = $form_state->getValue('inside');
      $parent = $inside ? $this->entityTypeManager->getStorage('asset')->load($inside) : NULL;
      if ($parent && $flocks) {
        Log::create([
          'type' => 'observation',
          'name' => $this->t('Part of @flock: @names', ['@flock' => $parent->label(), '@names' => $this->shortList($flocks)]),
          'status' => 'done',
          'asset' => $flocks,
          'group' => [$parent],
          'is_group_assignment' => TRUE,
          'quick' => [$this->getQuickId()],
        ])->save();
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    foreach ($counts as $log) {
      $this->messenger()->addStatus($this->t('Saved: @log', ['@log' => $log->label()]));
    }
    if (!$flocks) {
      return;
    }
    $this->messenger()->addStatus($this->formatPlural(count($flocks), 'Added 1 flock: @names', 'Added @count flocks: @names', ['@names' => $this->shortList($flocks)]));
  }

  /**
   * Name the first few flocks.
   */
  protected function shortList(array $flocks): string {
    $names = array_map(fn ($flock) => $flock->label(), $flocks);
    return implode(', ', array_slice($names, 0, 3)) . (count($names) > 3 ? ' +' . (count($names) - 3) : '');
  }

}
