<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\farm_waterfowl\Night;

/**
 * The button that says that the birds are shut in for the night.
 */
class NightForm extends FormBase {

  public function __construct(
    protected Night $night,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'farm_waterfowl_night';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $form['#attributes']['class'][] = 'waterfowl-links__night';
    $form['shut_in'] = [
      '#type' => 'submit',
      '#value' => $this->t('Shut in for the night'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $this->night->shutIn((string) $this->t('Shut in for the night'));
  }

}
