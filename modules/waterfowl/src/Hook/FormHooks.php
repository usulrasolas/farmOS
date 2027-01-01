<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Hook;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Form hook implementations for farm_waterfowl.
 */
class FormHooks {

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Implements hook_form_FORM_ID_alter() for user_login_form.
   */
  #[Hook('form_user_login_form_alter')]
  public function userLoginFormAlter(array &$form): void {
    if ($this->configFactory->get('farm_waterfowl.settings')->get('login_dashboard') ?? TRUE) {
      $form['#submit'][] = [self::class, 'openDashboard'];
    }
  }

  /**
   * Submit callback: open the front page and not the account page.
   *
   * A page that asked for the login is still the one that opens, because a
   * destination in the address goes before this.
   */
  public static function openDashboard(array &$form, FormStateInterface $form_state): void {
    $form_state->setRedirect('<front>');
  }

}
