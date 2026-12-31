<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_waterfowl\InvalidRoundException;
use Drupal\farm_waterfowl\Photos;

/**
 * Adds a photo to a bird.
 */
class PhotoForm extends FormBase {

  public function __construct(
    protected Photos $photos,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'farm_waterfowl_photo';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?AssetInterface $bird = NULL) {
    $form_state->set('bird', $bird);
    $form['#attributes']['class'][] = 'bird-card__form';
    $form['#attached']['library'][] = 'farm_waterfowl/photo';
    $form['photo'] = [
      '#type' => 'hidden',
      '#attributes' => ['data-photo' => 'only'],
    ];
    $form['save'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save photo'),
      '#button_type' => 'primary',
    ];
    $form['none'] = [
      '#type' => 'html_tag',
      '#tag' => 'noscript',
      '#value' => $this->t('Adding a photo here needs JavaScript. You can also add it on the full record.'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    try {
      $photo = $this->photos->read($form_state->getValue('photo'));
    }
    catch (InvalidRoundException $e) {
      $form_state->setErrorByName('photo', $e->getMessage());
      return;
    }
    if ($photo === NULL) {
      $form_state->setErrorByName('photo', $this->t('Take or pick a photo first.'));
    }
    $form_state->set('photo', $photo);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $bird = $form_state->get('bird');
    $this->photos->add($bird, $form_state->get('photo'));
    $bird->setNewRevision(TRUE);
    $bird->setRevisionLogMessage((string) $this->t('Photo added.'));
    $bird->save();
    $this->messenger()->addStatus($this->t('Photo saved.'));
  }

}
