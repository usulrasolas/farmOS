<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\log\Entity\LogInterface;

/**
 * Reads purchases of feed and supplies.
 *
 * This is a record of what was bought and what it cost. It isn't an inventory,
 * so nothing here is compared with what was fed or used.
 */
class Purchases {

  /**
   * The log type of a purchase.
   */
  public const string TYPE = 'waterfowl_purchase';

  /**
   * Quantity labels. Reports rely on these.
   */
  public const string WEIGHT = 'Feed bought';
  public const string BAGS = 'Bags';
  public const string ITEMS = 'Items';
  public const string COST = 'Cost';

  /**
   * The unit that feed is bought in.
   */
  public const string UNIT = 'lb';

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Get the kinds of purchase. All but the first are supplies.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup[]
   *   The names, keyed by what the log keeps.
   */
  public static function kinds(): array {
    return [
      'feed' => new TranslatableMarkup('Feed'),
      'bedding' => new TranslatableMarkup('Bedding'),
      'equipment' => new TranslatableMarkup('Feeders, waterers and tools'),
      'housing' => new TranslatableMarkup('Pens and housing'),
      'hatching' => new TranslatableMarkup('Incubation and brooding'),
      'health' => new TranslatableMarkup('Medicine and health'),
      'bands' => new TranslatableMarkup('Bands'),
      'other' => new TranslatableMarkup('Other supplies'),
    ];
  }

  /**
   * Read the amounts of a purchase.
   *
   * @return array
   *   Decimals keyed by quantity label, without the ones that it doesn't have.
   */
  public static function amounts(LogInterface $log): array {
    $amounts = [];
    foreach ($log->get('quantity')->referencedEntities() as $quantity) {
      $amounts[(string) $quantity->get('label')->value] = (string) $quantity->get('value')->decimal;
    }
    return $amounts;
  }

  /**
   * Write a decimal without zeros that say nothing, such as 50 for 50.00.
   */
  public static function trim(float $number): string {
    return rtrim(rtrim(sprintf('%.2F', $number), '0'), '.');
  }

  /**
   * Get what was bought most often lately, to repeat it.
   *
   * Prices change, so the same thing at another price counts as the same. The
   * cost is the one that was paid last.
   *
   * @return array
   *   Lists with the keys feed and item. Each has the values of the boxes on
   *   the form, most often bought first.
   */
  public function recent(int $limit = 3): array {
    $storage = $this->entityTypeManager->getStorage('log');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', self::TYPE)
      ->condition('status', 'done')
      ->sort('timestamp', 'DESC')
      ->sort('id', 'DESC')
      ->range(0, 50)
      ->execute();
    $counts = ['feed' => [], 'item' => []];
    $costs = [];
    foreach ($storage->loadMultiple($ids) as $log) {
      $amounts = self::amounts($log);
      $kind = (string) $log->get('purchase_kind')->value;
      $name = (string) $log->get('purchase_item')->value;
      if ($kind === 'feed') {
        $bags = (int) ($amounts[self::BAGS] ?? 0);
        $values = [
          'feed' => $name,
          'bags' => $bags ? (string) $bags : '',
          'size' => self::trim((float) ($amounts[self::WEIGHT] ?? 0) / max($bags, 1)),
        ];
      }
      else {
        $values = [
          'name' => $name,
          'number' => isset($amounts[self::ITEMS]) ? (string) (int) $amounts[self::ITEMS] : '',
          'kind' => $kind === 'other' ? '' : $kind,
        ];
      }
      $part = $kind === 'feed' ? 'feed' : 'item';
      $key = json_encode($values);
      $counts[$part][$key] = ($counts[$part][$key] ?? 0) + 1;
      // The newest comes first, so this keeps the last cost.
      $costs[$key] ??= $amounts[self::COST] ?? '';
    }
    return array_map(function (array $part) use ($costs, $limit) {
      // Sorting keeps the order of equal counts, so the newest stays first.
      arsort($part);
      return array_map(
        fn (string $key) => json_decode($key, TRUE) + ['cost' => $costs[$key] === '' ? '' : sprintf('%.2F', (float) $costs[$key])],
        array_slice(array_keys($part), 0, $limit),
      );
    }, $counts);
  }

}
