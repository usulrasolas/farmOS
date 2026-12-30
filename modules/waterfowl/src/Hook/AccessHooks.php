<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\farm_waterfowl\Holds;
use Drupal\farm_waterfowl\Sales;
use Drupal\log\Entity\LogInterface;

/**
 * Access hook implementations for farm_waterfowl.
 *
 * The Medicine and Sales forms ask for a reason before a hold ends early or is
 * passed over. The ordinary log pages don't. So there, what decides a hold can
 * be changed only by those who may delete any log of that type, which managers
 * may and workers may not. Both forms check for themselves, and still work for
 * everybody.
 */
class AccessHooks {

  use StringTranslationTrait;

  /**
   * The fields of a medicine that decide what is on hold, and when.
   */
  protected const array HOLD_FIELDS = [
    'asset',
    'hold_bird_days',
    'hold_cleared',
    'hold_days_from',
    'hold_dose',
    'hold_egg_days',
    'hold_last_dose',
    'quick',
    'status',
    'timestamp',
  ];

  /**
   * Implements hook_ENTITY_TYPE_access() for logs.
   *
   * Deleting a medicine would end its hold without a trace. The Medicine form
   * takes back a mistake with a reason, which stays on record. A copy of a sale
   * would be a sale that wasn't checked.
   */
  #[Hook('log_access')]
  public function logAccess(LogInterface $log, string $operation, AccountInterface $account): AccessResultInterface {
    if ($operation === 'delete' && $log->bundle() === 'medical') {
      return $this->forbidden($log, $account, $this->isMedicine($log), 'Use “Entered by mistake” on the Medicine form.');
    }
    if ($operation === 'create' && $log->bundle() === Sales::TYPE) {
      return $this->logCreateAccess($account, [], $log->bundle());
    }
    return AccessResult::neutral();
  }

  /**
   * Implements hook_ENTITY_TYPE_create_access() for logs.
   */
  #[Hook('log_create_access')]
  public function logCreateAccess(AccountInterface $account, array $context, ?string $entity_bundle): AccessResultInterface {
    if ($entity_bundle !== Sales::TYPE) {
      return AccessResult::neutral();
    }
    return AccessResult::forbiddenIf(!$this->mayChange($account, Sales::TYPE), 'Use the Sales form.')->cachePerPermissions();
  }

  /**
   * Implements hook_entity_field_access().
   *
   * A sale that is done was checked, so it can be taken back. A promise is
   * checked when it is handed over on the Sales form.
   */
  #[Hook('entity_field_access')]
  public function entityFieldAccess(string $operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    $log = $operation === 'edit' && $field_definition->getTargetEntityTypeId() === 'log' ? $items?->getEntity() : NULL;
    if (!$log instanceof LogInterface || $log->isNew()) {
      return AccessResult::neutral();
    }
    $name = $field_definition->getName();
    if ($log->bundle() === 'medical' && in_array($name, self::HOLD_FIELDS, TRUE)) {
      return $this->forbidden($log, $account, $this->isMedicine($log), 'Use the Medicine form.');
    }
    if ($log->bundle() === Sales::TYPE && $name === 'status') {
      return $this->forbidden($log, $account, $log->get('status')->value !== 'done', 'Use the Sales form.');
    }
    return AccessResult::neutral();
  }

  /**
   * Implements hook_form_BASE_FORM_ID_alter() for log_form.
   *
   * Says where to change what the page leaves out.
   */
  #[Hook('form_log_form_alter')]
  public function formLogFormAlter(array &$form, FormStateInterface $form_state): void {
    $form_object = $form_state->getFormObject();
    $log = $form_object instanceof EntityFormInterface ? $form_object->getEntity() : NULL;
    if (!$log instanceof LogInterface || $log->isNew() || $log->get('status')->access('edit')) {
      return;
    }
    $hint = match (TRUE) {
      $this->isMedicine($log) => $this->t('The birds, the date and the status are changed on the <a href=":url">Medicine form</a>, because they decide what is on hold.', [
        ':url' => Url::fromUserInput('/quick/medicine')->toString(),
      ]),
      $log->bundle() === Sales::TYPE && $log->get('status')->value === 'pending' => $this->t('Hand it over or call it off on the <a href=":url">Sales form</a>, which checks what is on hold.', [
        ':url' => Url::fromUserInput('/quick/sales')->toString(),
      ]),
      default => NULL,
    };
    if ($hint) {
      $form['waterfowl_hint'] = ['#markup' => "<p>$hint</p>", '#weight' => -200];
    }
  }

  /**
   * Check if a log was entered on the Medicine form.
   */
  protected function isMedicine(LogInterface $log): bool {
    return $log->bundle() === 'medical' && in_array(Holds::FORM, array_column($log->get('quick')->getValue(), 'value'), TRUE);
  }

  /**
   * Check if somebody may do on the ordinary pages what the forms check.
   */
  protected function mayChange(AccountInterface $account, string $type): bool {
    return $account->hasPermission("delete any $type log");
  }

  /**
   * Forbid something for those who have to use our forms.
   */
  protected function forbidden(LogInterface $log, AccountInterface $account, bool $checked, string $reason): AccessResultInterface {
    return AccessResult::forbiddenIf($checked && !$this->mayChange($account, $log->bundle()), $reason)
      ->cachePerPermissions()
      ->addCacheableDependency($log);
  }

}
