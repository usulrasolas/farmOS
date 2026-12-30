<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Traits;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\farm_waterfowl\InvalidRoundException;

/**
 * Provides what the forms for a phone have in common.
 */
trait PhoneFormTrait {

  use HintTrait;
  use NumberFieldTrait;

  /**
   * Build a drop-down list that starts blank.
   */
  protected function selectField(TranslatableMarkup $title, array $parents, array $options): array {
    return [
      '#type' => 'select',
      '#title' => $title,
      '#options' => $options,
      '#empty_option' => $this->t('- Choose -'),
      '#parents' => $parents,
    ];
  }

  /**
   * Build a box for text.
   */
  protected function textField(TranslatableMarkup $title, array $parents, int $max): array {
    return [
      '#type' => 'textfield',
      '#title' => $title,
      '#maxlength' => $max,
      '#attributes' => ['autocomplete' => 'off'],
      '#parents' => $parents,
    ];
  }

  /**
   * Build a box for a price or a cost.
   */
  protected function priceField(array $parents, ?TranslatableMarkup $title = NULL): array {
    $field = $this->numberField($title ?? $this->t('Price for all, $'), $parents);
    $field['#attributes']['inputmode'] = 'decimal';
    return $field;
  }

  /**
   * Build a box for a date up to today.
   */
  protected function dateField(TranslatableMarkup $title, array $parents, int $now): array {
    return [
      '#type' => 'date',
      '#title' => $title,
      '#attributes' => ['max' => date('Y-m-d', $now)],
      '#parents' => $parents,
    ];
  }

  /**
   * List flocks for a drop-down list, with the flocks inside them below them.
   *
   * @param array $list
   *   What FlockList::load() returns.
   */
  protected function flockOptions(array $list): array {
    $flocks = [];
    foreach ($list as ['flock' => $flock, 'members' => $members]) {
      $flocks[$flock->id()] = $flock->label();
      foreach ($members as $member) {
        $flocks[$member->id()] = '– ' . $member->label();
      }
    }
    return $flocks;
  }

  /**
   * Build a box for band numbers.
   */
  protected function bandsField(TranslatableMarkup $title, array $parents): array {
    return [
      '#type' => 'textarea',
      '#title' => $title,
      '#description' => $this->t('For example 17, 20 to 30. For mixed colors: red 5, blue 5'),
      '#rows' => 2,
      '#attributes' => ['autocomplete' => 'off', 'autocapitalize' => 'off', 'spellcheck' => 'false'],
      '#parents' => $parents,
    ];
  }

  /**
   * Add the ID of the entry, the Save bar and what the phone needs to send it.
   */
  protected function birdForm(array $form, string $store, string $route = 'farm_waterfowl.birds'): array {
    // Each page needs its own entry ID.
    $form['#cache']['max-age'] = 0;
    $form['#attributes']['class'][] = 'daily-round';
    $form['round_id'] = [
      '#type' => 'hidden',
      '#default_value' => $this->uuid->generate(),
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
    $form['#attached']['library'][] = 'farm_waterfowl/birds';
    $form['#attached']['drupalSettings']['farmWaterfowl'] = [
      'uid' => (int) $this->currentUser->id(),
      'store' => $store,
      'reload' => TRUE,
      'saveUrl' => Url::fromRoute($route)->toString(),
      'tokenUrl' => Url::fromRoute('system.csrftoken')->toString(),
      'loginUrl' => Url::fromRoute('user.login', [], ['query' => ['destination' => "/quick/$store"]])->toString(),
    ];
    return $form;
  }

  /**
   * Check a birds entry that is submitted without JavaScript.
   */
  protected function validateBirds(array $values): ?string {
    if ($this->recorder->wasSaved((string) $values['round_id'])) {
      return NULL;
    }
    try {
      $this->recorder->validate($values);
    }
    catch (InvalidRoundException $e) {
      return $e->getMessage();
    }
    return NULL;
  }

  /**
   * Save a birds entry that is submitted without JavaScript.
   */
  protected function submitBirds(array $values): void {
    $logs = $this->recorder->record(['id' => $values['round_id']] + $values);
    if ($logs) {
      $this->messenger()->addStatus($this->formatPlural(count($logs), 'Saved 1 record.', 'Saved @count records.'));
    }
    else {
      $this->messenger()->addWarning($this->t('This page was already saved, so nothing was saved this time. Enter anything new here.'));
    }
  }

}
