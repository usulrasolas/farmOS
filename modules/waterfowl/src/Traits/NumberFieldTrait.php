<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Traits;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Builds boxes for numbers on phone forms.
 */
trait NumberFieldTrait {

  /**
   * Build a box for a number.
   *
   * This is a text box with a number keypad. In a number box, browsers report
   * a mistyped value as blank, and it would be lost without a word.
   */
  protected function numberField(string|TranslatableMarkup $title, array $parents): array {
    return [
      '#type' => 'textfield',
      '#title' => $title,
      '#size' => 6,
      '#maxlength' => 12,
      '#attributes' => ['inputmode' => 'numeric', 'autocomplete' => 'off'],
      '#parents' => $parents,
    ];
  }

}
