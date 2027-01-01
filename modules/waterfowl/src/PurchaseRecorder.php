<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Saves purchases of feed and supplies, with one log for each thing.
 *
 * An entry looks like this:
 * @code
 * [
 *   'id' => 'a UUID that is new for each entry',
 *   'timestamp' => 1767052800,
 *   'bought' => [
 *     'feed1' => [
 *       'feed' => 'Waterfowl',
 *       'bags' => '4, or blank if it is loose',
 *       'size' => '50, the pounds in each bag, or of all of it if it is loose',
 *       'cost' => '72.00, for all bags together',
 *     ],
 *     'item1' => [
 *       'name' => 'Heat lamp bulb',
 *       'number' => '2, or blank',
 *       'cost' => '15.98',
 *       'kind' => 'a key from Purchases::kinds(), or blank for other',
 *     ],
 *   ],
 *   'trip' => [
 *     'from' => 'The feed store',
 *     'date' => '2027-01-08',
 *     'note' => 'A short note',
 *   ],
 * ]
 * @endcode
 */
class PurchaseRecorder extends RecorderBase {

  public function __construct(
    Connection $database,
    EntityTypeManagerInterface $entity_type_manager,
    AccountInterface $current_user,
    TimeInterface $time,
    Units $units,
    protected FeedGroups $feedGroups,
  ) {
    parent::__construct($database, $entity_type_manager, $current_user, $time, $units);
  }

  /**
   * {@inheritdoc}
   */
  public function getQuickId(): string {
    return 'purchases';
  }

  /**
   * Save an entry, completely or not at all, and at most once.
   *
   * @return \Drupal\log\Entity\LogInterface[]
   *   The new logs. Empty if this entry was already saved.
   *
   * @throws \Drupal\farm_waterfowl\InvalidRoundException
   */
  public function record(array $entry): array {
    return $this->saveOnce($this->checkId($entry), fn () => array_map(fn (array $values) => $this->createLog([
      'quantity' => array_map(fn (callable $create) => $create(), $values['quantity']),
    ] + $values), $this->validate($entry)));
  }

  /**
   * Check an entry.
   *
   * @return array[]
   *   The values of each log, where each quantity is a function to create it.
   *
   * @throws \Drupal\farm_waterfowl\InvalidRoundException
   */
  public function validate(array $entry): array {
    $filled = fn (mixed $values): array => array_filter(is_array($values) ? $values : [], $this->isFilled(...));
    $trip = $filled($entry['trip'] ?? NULL);
    $bought = array_filter(array_map($filled, is_array($entry['bought'] ?? NULL) ? $entry['bought'] : []));
    if (!$bought) {
      $this->refuse($trip
        ? $this->t('Enter what you bought, not only where or when.')
        : $this->t('Nothing was entered.'));
    }
    $from = $this->text($trip, 'from', 255);
    $shared = [
      'type' => Purchases::TYPE,
      'timestamp' => $this->date($trip['date'] ?? NULL, $this->checkTime($entry), 'this purchase'),
      'purchase_from' => $from,
      'notes' => ['value' => $this->text($trip, 'note', 1000), 'format' => 'default'],
    ];
    $logs = [];
    foreach ($bought as $row => $values) {
      $log = match (TRUE) {
        str_starts_with((string) $row, 'feed') => $this->feed($values),
        str_starts_with((string) $row, 'item') => $this->item($values),
        default => $this->refuse($this->t('The purchase could not be read.')),
      };
      $log['name'] = $this->trimString($log['name'] . ($from === '' ? '' : " from $from"), 255);
      $logs[] = $log + $shared;
    }
    return $logs;
  }

  /**
   * Check feed that was bought.
   */
  protected function feed(array $values): array {
    $feed = $this->text($values, 'feed', 255);
    if ($feed === '') {
      $this->refuse($this->t('Pick which feed you bought.'));
    }
    if (!in_array($feed, $this->feedGroups->feeds(), TRUE)) {
      $this->refuse($this->t('@feed is no longer on the list of feeds. Reload the page and enter it again.', ['@feed' => $feed]));
    }
    $bags = $this->number($values['bags'] ?? NULL, $feed, 'The number of bags');
    if ($bags === 0) {
      $this->refuse($this->t('The number of bags of @feed can’t be 0.', ['@feed' => $feed]));
    }
    $unit = $this->units->weight();
    $size = $values['size'] ?? NULL;
    if ($size === NULL) {
      $this->refuse($this->t('Enter how many @unit of @feed are in each bag.', ['@unit' => $unit, '@feed' => $feed]));
    }
    $size = is_scalar($size) ? trim((string) $size) : '';
    // Whole hundredths, so that the total is exact.
    $hundredths = preg_match('/^(\d{1,5}(\.\d{0,2})?|\.\d{1,2})$/D', $size) ? (int) round(100 * (float) $size) : 0;
    if (!$hundredths) {
      $this->refuse($this->t('The @unit of @feed must be a number above 0, such as 50 or 33.5.', ['@unit' => $unit, '@feed' => $feed]));
    }
    $cost = $this->cost($values, $feed);
    $total = ($bags ?? 1) * $hundredths;
    $amount = ($bags === NULL ? '' : "$bags × ") . Purchases::trim($hundredths / 100) . ' ' . $unit;
    $quantities = [
      fn () => $this->createQuantity([
        'type' => 'standard',
        'measure' => 'weight',
        'label' => Purchases::WEIGHT,
        'value' => ['numerator' => $total, 'denominator' => 100],
        'units' => $unit,
      ]),
      fn () => $this->moneyQuantity(Purchases::COST, $cost),
    ];
    if ($bags !== NULL) {
      $quantities[] = fn () => $this->countQuantity(Purchases::BAGS, $bags, 'bags');
    }
    return [
      'name' => sprintf('Bought %1$s %2$s, %6$s%3$s (%6$s%4$.2F a %5$s)', $amount, $feed, $cost, 100 * (float) $cost / $total, $unit, $this->units->symbol()),
      'purchase_kind' => 'feed',
      'purchase_item' => $feed,
      'quantity' => $quantities,
    ];
  }

  /**
   * Check something else that was bought.
   */
  protected function item(array $values): array {
    // Leave room in the name of the log for the cost.
    $name = $this->text($values, 'name', 150);
    if ($name === '') {
      $this->refuse($this->t('Enter what you bought, such as straw.'));
    }
    $kind = $values['kind'] ?? 'other';
    if ($kind === 'feed' || !is_string($kind) || !isset(Purchases::kinds()[$kind])) {
      $this->refuse($this->t('What @item is for could not be read.', ['@item' => $name]));
    }
    $number = $this->number($values['number'] ?? NULL, $name, 'The number');
    if ($number === 0) {
      $this->refuse($this->t('The number of @item can’t be 0. Leave it blank if it doesn’t matter.', ['@item' => $name]));
    }
    $cost = $this->cost($values, $name);
    $quantities = [fn () => $this->moneyQuantity(Purchases::COST, $cost)];
    if ($number !== NULL) {
      $quantities[] = fn () => $this->countQuantity(Purchases::ITEMS, $number, 'items');
    }
    return [
      'name' => 'Bought ' . ($number === NULL ? '' : "$number × ") . "$name, {$this->units->symbol()}$cost",
      'purchase_kind' => $kind,
      'purchase_item' => $name,
      'quantity' => $quantities,
    ];
  }

  /**
   * Read a cost. It is needed, because it is what this record is for.
   */
  protected function cost(array $values, string $item): string {
    return $this->price($values['cost'] ?? NULL, 'cost')
      ?? $this->refuse($this->t('Enter what @item cost. If it was free, enter 0.', ['@item' => $item]));
  }

}
