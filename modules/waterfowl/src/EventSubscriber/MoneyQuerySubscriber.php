<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\EventSubscriber;

use Drupal\entity\QueryAccess\ConditionGroup;
use Drupal\entity\QueryAccess\QueryAccessEvent;
use Drupal\farm_waterfowl\Money;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Leaves sales, purchases and prices out of lists for those who may not see it.
 */
class MoneyQuerySubscriber implements EventSubscriberInterface {

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      'entity.query_access.log' => 'logs',
      'entity.query_access.quantity' => 'quantities',
    ];
  }

  /**
   * Leave out sales and purchases.
   */
  public function logs(QueryAccessEvent $event): void {
    $this->restrict($event, (new ConditionGroup('AND'))->addCondition('type', Money::TYPES, 'NOT IN'));
  }

  /**
   * Leave out what is in them. Quantities of other logs can have no label.
   */
  public function quantities(QueryAccessEvent $event): void {
    $this->restrict($event, (new ConditionGroup('OR'))
      ->addCondition('label', NULL, 'IS NULL')
      ->addCondition('label', Money::LABELS, 'NOT IN'));
  }

  /**
   * Add a condition that has to hold together with all there are.
   */
  protected function restrict(QueryAccessEvent $event, ConditionGroup $restriction): void {
    $conditions = $event->getConditions();
    $conditions->addCacheContexts(['user.permissions']);
    if (Money::mayBeSeenBy($event->getAccount()) || $conditions->isAlwaysFalse()) {
      return;
    }
    // The group may join its conditions with OR. So it becomes a group of one:
    // what it was, and the restriction.
    $all = new ConditionGroup('AND');
    if ($conditions->count()) {
      $all->addCondition(clone $conditions);
    }
    $all->addCondition($restriction);
    $list = &$conditions->getConditions();
    $list = [$all];
  }

}
