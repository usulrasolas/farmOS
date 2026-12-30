<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Traits;

/**
 * Lists reminders, and folds the ones beyond the first few away.
 */
trait ReminderListTrait {

  /**
   * Build the lists, with the most urgent reminders first.
   *
   * @param array $lines
   *   Render arrays, one for each reminder.
   * @param string $class
   *   The class for each list.
   *
   * @return array
   *   "reminders", and "more_reminders" if there are more than three. Empty if
   *   there are none.
   */
  protected function reminderLists(array $lines, string $class): array {
    $list = fn (array $items) => [
      '#theme' => 'item_list',
      '#items' => $items,
      '#attributes' => ['class' => [$class]],
    ];
    $build = $lines ? ['reminders' => $list(array_slice($lines, 0, 3))] : [];
    if ($more = array_slice($lines, 3)) {
      $build['more_reminders'] = [
        '#type' => 'details',
        '#title' => $this->formatPlural(count($more), '1 more reminder', '@count more reminders'),
        '#attributes' => ['class' => ["{$class}-more"]],
        'list' => $list($more),
      ];
    }
    return $build;
  }

}
