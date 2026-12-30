<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\farm_waterfowl\Holds;
use Drupal\log\Entity\LogInterface;

/**
 * Access hook implementations for farm_waterfowl.
 */
class AccessHooks {

  /**
   * Implements hook_ENTITY_TYPE_access() for logs.
   *
   * Deleting a medicine would end its hold without a trace. The Medicine form
   * takes back a mistake with a reason, which stays on record. So only those
   * who may delete any medical log can delete one from that form.
   */
  #[Hook('log_access')]
  public function logAccess(LogInterface $log, string $operation, AccountInterface $account): AccessResultInterface {
    if ($operation !== 'delete' || $log->bundle() !== 'medical') {
      return AccessResult::neutral();
    }
    $on_form = in_array(Holds::FORM, array_column($log->get('quick')->getValue(), 'value'), TRUE);
    return AccessResult::forbiddenIf($on_form && !$account->hasPermission('delete any medical log'), 'Use “Entered by mistake” on the Medicine form.')
      ->cachePerPermissions()
      ->addCacheableDependency($log);
  }

}
