<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Works out which eggs and how much feed are left.
 *
 * Both start at a count, and follow what was recorded since. What was recorded
 * at the same time as a count, or before it, is in that count. Only totals
 * leave this class, so that those who may not see sales get the same numbers.
 */
class Stock {

  use StringTranslationTrait;

  /**
   * Quantity labels of what was counted, and of eggs that weren't sold or set.
   */
  public const array ON_HAND = [
    'table' => 'Table eggs on hand',
    'hatching' => 'Hatching eggs on hand',
  ];
  public const array USED = [
    'table' => 'Table eggs used',
    'hatching' => 'Hatching eggs used',
  ];
  public const string FEED = 'Feed left';

  /**
   * Remind of feed that lasts for this many days or less.
   */
  public const int LOW = 5;

  /**
   * How many days of feeding it takes to say how long the rest lasts.
   */
  protected const int ENOUGH = 3;

  public function __construct(
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected FeedGroups $feedGroups,
    protected AccountInterface $currentUser,
    protected TimeInterface $time,
    protected Units $units,
  ) {}

  /**
   * Get the key of a feed in the names of the boxes.
   */
  public static function feedKey(string $feed): string {
    return 'f' . substr(hash('sha256', $feed), 0, 11);
  }

  /**
   * Get how many eggs there are of each kind.
   *
   * With C counted at a time, and G gathered, S sold, I set and U used since,
   * there are C + G − S − I − U.
   *
   * @return int[]
   *   Numbers keyed by table and hatching, without a kind that was never
   *   counted. A number below zero means that something wasn't entered.
   */
  public function eggs(): array {
    $eggs = [];
    foreach (self::ON_HAND as $kind => $label) {
      $last = $this->last($label);
      if ($last === NULL) {
        continue;
      }
      $counts = $this->amounts([$label], $last);
      $count = end($counts);
      $eggs[$kind] = (int) $count['value'];
      $out = [self::USED[$kind], Sales::EGGS["{$kind}_eggs"], ...($kind === 'hatching' ? [EggBatches::EGGS] : [])];
      foreach ($this->amounts([RoundRecorder::GRADES[$kind], ...$out], $count['timestamp'] + 1) as $amount) {
        $eggs[$kind] += in_array($amount['label'], $out, TRUE) ? -$amount['value'] : $amount['value'];
      }
      $eggs[$kind] = (int) $eggs[$kind];
    }
    return $eggs;
  }

  /**
   * Get how much is left of each feed, by weight.
   *
   * @return array
   *   Arrays from StockMath::feed(), keyed by feed, without a feed that was
   *   neither counted nor bought.
   */
  public function feed(): array {
    $names = array_combine($this->feedGroups->feeds(), $this->feedGroups->feeds());
    $counted = [];
    foreach ($this->amounts([self::FEED], 0) as $amount) {
      if (isset($names[$amount['material']])) {
        $counted[$amount['material']] = $amount;
      }
    }
    $bought = array_intersect_key($this->bought(), $names);
    $starts = [];
    foreach ($names as $name) {
      $first = $counted[$name]['timestamp'] ?? $bought[$name][0]['timestamp'] ?? NULL;
      if ($first !== NULL) {
        $starts[$name] = $first;
      }
    }
    if (!$starts) {
      return [];
    }
    $today = Holds::day($this->time->getCurrentTime());
    $fed = $this->amounts([RoundRecorder::FEED], min($starts));
    $feeds = [];
    foreach ($starts as $name => $since) {
      $count = $counted[$name] ?? NULL;
      $later = fn (array $amount) => $count ? $amount['timestamp'] > $since : $amount['timestamp'] >= $since;
      $had = ($count['value'] ?? 0) + array_sum(array_column(array_filter($bought[$name] ?? [], $later), 'value'));
      $days = [];
      foreach (array_filter($fed, $later) as $amount) {
        $day = Holds::day($amount['timestamp']);
        $days[$day] = ($days[$day] ?? 0) + ($amount['material'] === $name && $amount['unit'] === $this->units->weight() ? $amount['value'] : 0);
      }
      $start = Holds::day($since);
      // What was fed before a count on the same day is in the count.
      $start = $count && !isset($days[$start]) ? HoldMath::addDays($start, 1) : $start;
      $feeds[$name] = StockMath::feed((float) $had, $days, $start, $today);
      if (count(array_filter($days)) < self::ENOUGH) {
        $feeds[$name]['days'] = NULL;
      }
    }
    return $feeds;
  }

  /**
   * Say what is left, in a line for the eggs and one for the feed.
   *
   * How much was bought is for those who may see money. The others see how long
   * it lasts.
   *
   * @return string[]
   *   The lines, keyed by eggs and feed. There is none for what isn't known.
   */
  public function lines(): array {
    $lines = [];
    if ($eggs = $this->eggs()) {
      $names = ['table' => $this->t('table eggs'), 'hatching' => $this->t('hatching eggs')];
      $parts = array_map(fn (string $kind, int $number) => "$number {$names[$kind]}", array_keys($eggs), $eggs);
      $lines['eggs'] = min($eggs) < 0
        ? (string) $this->t('Eggs: @eggs. Something wasn’t entered, so count them again.', ['@eggs' => implode(', ', $parts)])
        : (string) $this->t('Eggs: about @eggs.', ['@eggs' => implode(', ', $parts)]);
    }
    $parts = [];
    $money = Money::mayBeSeenBy($this->currentUser);
    foreach ($this->feed() as $name => ['left' => $left, 'days' => $days]) {
      $values = ['@feed' => $name, '@left' => round($left), '@unit' => $this->units->weight()];
      if ($days !== NULL) {
        $parts[] = $this->lasts($name, $days) . ($money ? ' ' . $this->t('(@left @unit)', $values) : '');
      }
      elseif ($money) {
        $parts[] = $this->t('@feed @left @unit', $values);
      }
    }
    if ($parts) {
      $lines['feed'] = $this->t('Feed, roughly:') . ' ' . implode(', ', $parts) . '.';
    }
    return $lines;
  }

  /**
   * Say how long a feed lasts.
   */
  protected function lasts(string $feed, float $days): string {
    return (string) ($days < 0.5
      ? $this->t('@feed is about finished', ['@feed' => $feed])
      : $this->formatPlural((int) round($days), '@feed for about 1 day', '@feed for about @count days', ['@feed' => $feed]));
  }

  /**
   * Get when something was counted last.
   */
  protected function last(string $label): ?int {
    $query = $this->query([$label], 0);
    $query->addExpression('MAX(l.timestamp)');
    $last = $query->execute()->fetchField();
    return $last ? (int) $last : NULL;
  }

  /**
   * Get what was bought of each feed, oldest first.
   */
  protected function bought(): array {
    $storage = $this->entityTypeManager->getStorage('log');
    $ids = $storage->getQuery()
      // Only a total of the weight leaves this class.
      ->accessCheck(FALSE)
      ->condition('type', Purchases::TYPE)
      ->condition('status', 'done')
      ->condition('purchase_kind', 'feed')
      ->sort('timestamp')
      ->sort('id')
      ->execute();
    $bought = [];
    foreach ($storage->loadMultiple($ids) as $log) {
      $bought[(string) $log->get('purchase_item')->value][] = [
        'timestamp' => (int) $log->get('timestamp')->value,
        'value' => (float) (Purchases::amounts($log)[Purchases::WEIGHT] ?? 0),
      ];
    }
    return $bought;
  }

  /**
   * Load the amounts with some labels since a time, oldest first.
   *
   * A year has hundreds of them, so this doesn't load the logs.
   *
   * @return array
   *   Arrays with the keys timestamp, label, value, unit and material.
   */
  protected function amounts(array $labels, int $since): array {
    $query = $this->query($labels, $since);
    $query->leftJoin('quantity__material_type', 'm', 'm.entity_id = q.id AND m.deleted = 0');
    $query->leftJoin('taxonomy_term_field_data', 'mt', 'mt.tid = m.material_type_target_id');
    $query->leftJoin('taxonomy_term_field_data', 'u', 'u.tid = q.units');
    $query->fields('l', ['timestamp'])->fields('q', ['label', 'value__numerator', 'value__denominator']);
    $query->addField('mt', 'name', 'material');
    $query->addField('u', 'name', 'unit');
    $query->orderBy('l.timestamp')->orderBy('l.id');
    return array_map(fn (object $row) => [
      'timestamp' => (int) $row->timestamp,
      'label' => (string) $row->label,
      'value' => $row->value__numerator / max(1, (int) $row->value__denominator),
      'unit' => (string) $row->unit,
      'material' => (string) $row->material,
    ], $query->execute()->fetchAll());
  }

  /**
   * Start a query for quantities of done logs.
   */
  protected function query(array $labels, int $since) {
    $query = $this->database->select('log_field_data', 'l');
    $query->join('log__quantity', 'lq', 'lq.entity_id = l.id AND lq.deleted = 0');
    $query->join('quantity', 'q', 'q.id = lq.quantity_target_id');
    return $query
      ->condition('l.status', 'done')
      ->condition('l.timestamp', $since, '>=')
      ->condition('q.label', $labels, 'IN');
  }

}
