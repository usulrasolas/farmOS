<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\farm_waterfowl\FeedGroups;
use Drupal\farm_waterfowl\FlockList;

/**
 * Settings for the daily round and for incubation.
 */
class WaterfowlSettingsForm extends ConfigFormBase {

  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typed_config_manager,
    protected FlockList $flockList,
    protected EntityTypeManagerInterface $entityTypeManager,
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
        $flocks[$asset->id()] = $asset->label();
      }
    }

    $form['help'] = [
      '#markup' => '<p>' . $this->t('Each feeding group gets one feed box on the daily round. Put flocks that eat together in the same group. To add another group, fill in the last one and save. To remove a group, untick all its flocks.') . '</p>',
    ];
    $form['feed_groups'] = ['#tree' => TRUE];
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
        'feed' => [
          '#type' => 'textfield',
          '#title' => $this->t('Feed'),
          '#description' => $this->t('For example, layer pellets. Leave it blank if it varies.'),
          '#default_value' => $group['feed'] ?? '',
          '#maxlength' => 100,
        ],
        'unit' => [
          '#type' => 'select',
          '#title' => $this->t('Unit'),
          '#description' => $this->t('Amounts in different units can’t be added up, so avoid changing this once feed has been recorded.'),
          '#options' => array_combine(array_keys(FeedGroups::UNITS), array_keys(FeedGroups::UNITS)),
          '#default_value' => $group['unit'] ?? 'lb',
        ],
      ];
    }

    $form['breeds'] = [
      '#type' => 'table',
      '#caption' => $this->t('Breeds and the days when each step is due. The day the eggs are set is day 0. Changes apply to eggs set from then on. To remove a breed, blank its name.'),
      '#header' => [
        ['data' => $this->t('Breed'), 'style' => 'min-width: 13rem'],
        $this->t('Candle'),
        $this->t('To hatcher'),
        $this->t('Hatch'),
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
    }
    $form['incubators'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Incubators'),
      '#description' => $this->t('Tick the locations that are incubators to choose one when setting eggs. This is optional.'),
      '#options' => $this->locations(),
      '#default_value' => array_intersect($this->config('farm_waterfowl.settings')->get('incubators') ?? [], array_keys($this->locations())),
    ];
    $form['incubators']['#access'] = (bool) $form['incubators']['#options'];
    return parent::buildForm($form, $form_state);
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
    return array_map(fn ($asset) => $asset->label(), $storage->loadMultiple($ids));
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
          'feed' => trim($group['feed']),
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
    $seen = [];
    foreach ($this->submittedGroups($form_state) as $delta => $group) {
      $same = json_encode([$group['flocks'], mb_strtolower($group['feed'])]);
      if (isset($seen[$same])) {
        $form_state->setErrorByName("feed_groups][$delta][feed", $this->t('Another group has the same flocks and the same feed.'));
      }
      $seen[$same] = TRUE;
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
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $this->config('farm_waterfowl.settings')
      ->set('feed_groups', array_values($this->submittedGroups($form_state)))
      ->set('breeds', array_values($this->submittedBreeds($form_state)))
      ->set('incubators', array_map(intval(...), array_values(array_filter($form_state->getValue('incubators') ?: []))))
      ->save();
    parent::submitForm($form, $form_state);
  }

}
