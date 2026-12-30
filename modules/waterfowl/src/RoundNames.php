<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\log\Entity\LogInterface;

/**
 * Names the logs of a daily round after the numbers in them.
 *
 * The number is in the name so that a list of logs can be read at a glance. So
 * the name has to follow when the number is changed.
 */
class RoundNames {

  /**
   * How the names of eggs, a head count and feed look.
   */
  protected const array SHAPES = [
    'eggs' => '/^(Eggs: .+?)(?:, \d+ (?:table|hatching|cracked))+$/uD',
    'count' => '/^(Estimated count: .+), about \d+$/uD',
    'feed' => '/^(Feed: .+?)(?:, [\d.]+ \S+ [^,]+)+$/uD',
  ];

  /**
   * Name some eggs.
   */
  public static function eggs(string $flock, array $eggs): string {
    return self::join("Eggs: $flock", array_map(fn (string $grade, int $number) => "$number $grade", array_keys($eggs), $eggs));
  }

  /**
   * Name a head count.
   */
  public static function count(string $flock, int $count): string {
    return "Estimated count: $flock, about $count";
  }

  /**
   * Name some feed.
   *
   * @param string $group
   *   The flocks.
   * @param string[] $feeds
   *   Amounts with their unit and feed, such as "40.5 lb Scratch".
   */
  public static function feed(string $group, array $feeds): string {
    return self::join("Feed: $group", $feeds);
  }

  /**
   * Name a count of what is left, or eggs that were used.
   */
  public static function stock(bool $used, array $parts): string {
    return ($used ? 'Used: ' : 'Left: ') . implode(', ', $parts);
  }

  /**
   * Check if a log says what is left or was used.
   */
  public static function isStock(LogInterface $log): bool {
    return (bool) array_intersect(self::labels($log), [...Stock::ON_HAND, ...Stock::USED, Stock::FEED]);
  }

  /**
   * Check if a log says which eggs were used.
   */
  public static function isUsed(LogInterface $log): bool {
    return (bool) array_intersect(self::labels($log), Stock::USED);
  }

  /**
   * Write the amounts of a log that says what is left or was used.
   */
  public static function stockParts(LogInterface $log): array {
    return array_map(function ($quantity) {
      $value = (float) $quantity->get('value')->decimal;
      return $quantity->get('label')->value === Stock::FEED
        ? "$value {$quantity->get('units')->entity?->label()} {$quantity->get('material_type')->entity?->label()}"
        : "$value " . self::stockEggs((string) $quantity->get('label')->value, (int) $value);
    }, $log->get('quantity')->referencedEntities());
  }

  /**
   * Name the eggs of one of those labels, such as "table eggs".
   */
  public static function stockEggs(string $label, int $number): string {
    return mb_strtolower(explode(' ', $label)[0]) . ($number === 1 ? ' egg' : ' eggs');
  }

  /**
   * Get the labels of the amounts of a log.
   */
  protected static function labels(LogInterface $log): array {
    return array_map(fn ($quantity) => (string) $quantity->get('label')->value, $log->get('quantity')->referencedEntities());
  }

  /**
   * Get the name that goes with the numbers a log has now.
   *
   * @return string|null
   *   The name, or NULL for a log whose name isn't about its numbers, such as
   *   one that somebody named.
   */
  public static function current(LogInterface $log): ?string {
    if (!in_array('daily_round', array_column($log->get('quick')->getValue(), 'value'), TRUE)) {
      return NULL;
    }
    $eggs = $counts = $feeds = [];
    foreach ($log->get('quantity')->referencedEntities() as $quantity) {
      $label = (string) $quantity->get('label')->value;
      $value = (float) $quantity->get('value')->decimal;
      if (($grade = array_search($label, RoundRecorder::GRADES, TRUE)) !== FALSE) {
        $eggs[$grade] = (int) $value;
      }
      elseif ($label === RoundRecorder::COUNT) {
        $counts[] = (int) $value;
      }
      elseif ($label === RoundRecorder::FEED && $quantity->hasField('material_type')) {
        $feeds[] = "$value {$quantity->get('units')->entity?->label()} {$quantity->get('material_type')->entity?->label()}";
      }
    }
    $name = (string) $log->label();
    $start = fn (string $kind): ?string => preg_match(self::SHAPES[$kind], $name, $match) ? preg_replace('/^[^:]+: /', '', $match[1]) : NULL;
    return match (TRUE) {
      $eggs && ($flock = $start('eggs')) !== NULL => self::eggs($flock, $eggs),
      count($counts) === 1 && ($flock = $start('count')) !== NULL => self::count($flock, $counts[0]),
      $feeds && ($group = $start('feed')) !== NULL => self::feed($group, $feeds),
      preg_match('/^(Left|Used): /', $name) && self::isStock($log) => self::stock(self::isUsed($log), self::stockParts($log)),
      default => NULL,
    };
  }

  /**
   * Join the start of a name and its amounts.
   */
  protected static function join(string $start, array $amounts): string {
    return implode(', ', [$start, ...$amounts]);
  }

}
