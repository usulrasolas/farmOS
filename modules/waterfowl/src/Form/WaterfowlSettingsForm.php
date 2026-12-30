<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\farm_waterfowl\FeedGroups;
use Drupal\farm_waterfowl\FlockList;

/**
 * Settings for the daily round.
 */
class WaterfowlSettingsForm extends ConfigFormBase {

  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typed_config_manager,
    protected FlockList $flockList,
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
    return parent::buildForm($form, $form_state);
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
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $this->config('farm_waterfowl.settings')
      ->set('feed_groups', array_values($this->submittedGroups($form_state)))
      ->save();
    parent::submitForm($form, $form_state);
  }

}
