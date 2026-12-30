<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\farm_waterfowl\Money;
use Drupal\log\Entity\LogInterface;
use Drupal\quantity\Entity\QuantityInterface;

/**
 * Keeps sales and purchases from those who may not see money.
 *
 * MoneyQuerySubscriber does the same for lists.
 */
class MoneyHooks {

  /**
   * Implements hook_ENTITY_TYPE_access() for logs.
   */
  #[Hook('log_access')]
  public function logAccess(LogInterface $log, string $operation, AccountInterface $account): AccessResultInterface {
    return in_array($log->bundle(), Money::TYPES, TRUE) ? $this->forbidden($account) : AccessResult::neutral();
  }

  /**
   * Implements hook_ENTITY_TYPE_create_access() for logs.
   */
  #[Hook('log_create_access')]
  public function logCreateAccess(AccountInterface $account, array $context, ?string $entity_bundle): AccessResultInterface {
    return in_array($entity_bundle, Money::TYPES, TRUE) ? $this->forbidden($account) : AccessResult::neutral();
  }

  /**
   * Implements hook_ENTITY_TYPE_access() for quantities.
   */
  #[Hook('quantity_access')]
  public function quantityAccess(QuantityInterface $quantity, string $operation, AccountInterface $account): AccessResultInterface {
    $money = in_array($quantity->get('label')->value, Money::LABELS, TRUE);
    return ($money ? $this->forbidden($account) : AccessResult::neutral())->addCacheableDependency($quantity);
  }

  /**
   * Forbid something for those who may not see money.
   */
  protected function forbidden(AccountInterface $account): AccessResult {
    return AccessResult::forbiddenIf(!Money::mayBeSeenBy($account))->cachePerPermissions();
  }

}
