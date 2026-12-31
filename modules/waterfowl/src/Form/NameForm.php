<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_waterfowl\BandLookup;

/**
 * Gives a bird a name, or takes it away.
 *
 * The name is the first of the nicknames that farmOS has for an animal. The
 * others stay as they are, and so does the title of the record.
 */
class NameForm extends FormBase {

  /**
   * The longest name that fits on a card.
   */
  protected const int MAX_LENGTH = 40;

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'farm_waterfowl_name';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?AssetInterface $bird = NULL) {
    $form_state->set('bird', $bird);
    $form['#attributes']['class'][] = 'bird-card__form';
    $form['name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Name, if it has one'),
      '#default_value' => BandLookup::name($bird),
      '#maxlength' => max(self::MAX_LENGTH, mb_strlen(BandLookup::name($bird))),
      '#size' => 20,
      '#attributes' => ['autocomplete' => 'off'],
    ];
    $form['save'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save name'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $bird = $form_state->get('bird');
    $name = trim((string) preg_replace('/\s+/u', ' ', (string) $form_state->getValue('name')));
    if ($name === BandLookup::name($bird)) {
      return;
    }
    $others = array_slice(array_column($bird->get('nickname')->getValue(), 'value'), 1);
    $bird->set('nickname', $name === '' ? $others : [$name, ...$others]);
    $bird->setNewRevision(TRUE);
    $bird->setRevisionLogMessage((string) ($name === '' ? $this->t('Name removed.') : $this->t('Named @name.', ['@name' => $name])));
    $bird->save();
    $this->messenger()->addStatus($name === '' ? $this->t('Name removed.') : $this->t('Name saved.'));
  }

}
