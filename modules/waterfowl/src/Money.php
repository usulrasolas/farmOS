<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Core\Session\AccountInterface;

/**
 * Says what is about money, and who may see it.
 *
 * Prices are also in the names of sales and purchases, so the whole log is kept
 * from those who may not see money, and not only the amount.
 */
final class Money {

  /**
   * The permission to see sales, purchases, prices and costs.
   */
  public const string PERMISSION = 'see waterfowl money';

  /**
   * The log types that are about money.
   */
  public const array TYPES = [Sales::TYPE, Purchases::TYPE];

  /**
   * The labels of the quantities in those logs.
   *
   * The number of eggs that were sold isn't money, but a list of quantities
   * shows the name of the log beside it, with the price in it.
   */
  public const array LABELS = [
    Sales::PRICE,
    Sales::EGGS['table_eggs'],
    Sales::EGGS['hatching_eggs'],
    Sales::BIRDS,
    Purchases::COST,
    Purchases::WEIGHT,
    Purchases::BAGS,
    Purchases::ITEMS,
  ];

  /**
   * Whether a form of this module is saving something.
   */
  protected static bool $saving = FALSE;

  /**
   * Save something that can be a sale, for somebody who may not see it later.
   *
   * A log is only valid if the user may see the quantities it gets. So that a
   * worker can say that a bird was sold, this holds off until it is saved.
   */
  public static function whileSaving(callable $save): mixed {
    $before = self::$saving;
    self::$saving = TRUE;
    try {
      return $save();
    }
    finally {
      self::$saving = $before;
    }
  }

  /**
   * Check if somebody may see money.
   */
  public static function mayBeSeenBy(AccountInterface $account): bool {
    return self::$saving || $account->hasPermission(self::PERMISSION);
  }

}
