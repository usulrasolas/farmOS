<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\log\Entity\LogInterface;

/**
 * Lists the sales and the purchases of a year, side by side.
 *
 * All amounts are whole cents, so that adding them up is exact.
 */
class Ledger {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected Units $units,
  ) {}

  /**
   * List every sale and purchase of a year that the user may see.
   *
   * @return array
   *   Arrays with the keys day, sale (whether it is one), what, number, unit,
   *   who, cents (NULL if there is no price) and id, oldest first.
   */
  public function rows(int $year): array {
    $storage = $this->entityTypeManager->getStorage('log');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', Money::TYPES, 'IN')
      ->condition('status', 'done')
      ->condition('timestamp', (int) strtotime("$year-01-01 00:00"), '>=')
      ->condition('timestamp', (int) strtotime("$year-12-31 23:59:59"), '<=')
      ->sort('timestamp')
      ->sort('id')
      ->execute();
    return array_values(array_map(
      fn (LogInterface $log) => ($log->bundle() === Sales::TYPE ? $this->sale($log) : $this->purchase($log)) + [
        'day' => Holds::day((int) $log->get('timestamp')->value),
        'id' => (int) $log->id(),
      ],
      $storage->loadMultiple($ids),
    ));
  }

  /**
   * Add up each month that has a sale or a purchase.
   *
   * @return array
   *   Arrays keyed by month, such as 2027-01, with the keys income and spending
   *   in cents, and unpriced (how many sales have no price).
   */
  public function months(int $year): array {
    $months = [];
    foreach ($this->rows($year) as $row) {
      $month = substr($row['day'], 0, 7);
      $months[$month] ??= ['income' => 0, 'spending' => 0, 'unpriced' => 0];
      $months[$month][$row['sale'] ? 'income' : 'spending'] += (int) $row['cents'];
      $months[$month]['unpriced'] += (int) ($row['sale'] && $row['cents'] === NULL);
    }
    return $months;
  }

  /**
   * Write a year as a file for a spreadsheet.
   */
  public function csv(int $year): string {
    $lines = [['Date', 'Type', 'What', 'Number', 'Unit', 'Who', 'Income', 'Spending', 'Record']];
    foreach ($this->rows($year) as $row) {
      $amount = $row['cents'] === NULL ? '' : sprintf('%d.%02d', intdiv($row['cents'], 100), $row['cents'] % 100);
      $lines[] = [
        $row['day'],
        $row['sale'] ? 'Sale' : 'Purchase',
        $this->safe($row['what']),
        $row['number'],
        $row['unit'],
        $this->safe($row['who']),
        $row['sale'] ? $amount : '',
        $row['sale'] ? '' : $amount,
        "/log/{$row['id']}",
      ];
    }
    $file = fopen('php://temp', 'r+');
    foreach ($lines as $line) {
      fputcsv($file, $line, escape: '', eol: "\r\n");
    }
    rewind($file);
    $csv = (string) stream_get_contents($file);
    fclose($file);
    return $csv;
  }

  /**
   * Keep a spreadsheet from running text as a formula.
   */
  protected function safe(string $text): string {
    return preg_match('/^[=+\-@\t\r]/', $text) ? "'$text" : $text;
  }

  /**
   * Read a sale.
   */
  protected function sale(LogInterface $log): array {
    [$number, $price] = Sales::amounts($log);
    $item = (string) $log->get('sale_item')->value;
    return [
      'sale' => TRUE,
      'what' => ['table_eggs' => 'Table eggs', 'hatching_eggs' => 'Hatching eggs', 'young' => 'Ducklings and goslings', 'birds' => 'Adult stock'][$item] ?? 'Other',
      'number' => (string) $number,
      'unit' => Sales::isEggs($log) ? 'eggs' : 'birds',
      'who' => (string) $log->get('buyer')->value,
      'cents' => $price === NULL ? NULL : (int) round(100 * (float) $price),
    ];
  }

  /**
   * Read a purchase.
   */
  protected function purchase(LogInterface $log): array {
    $amounts = Purchases::amounts($log);
    $feed = $log->get('purchase_kind')->value === 'feed';
    $number = $amounts[$feed ? Purchases::WEIGHT : Purchases::ITEMS] ?? NULL;
    return [
      'sale' => FALSE,
      'what' => (string) $log->get('purchase_item')->value,
      'number' => $number === NULL ? '' : Purchases::trim((float) $number),
      'unit' => $number === NULL ? '' : ($feed ? $this->units->weight() : 'items'),
      'who' => (string) $log->get('purchase_from')->value,
      'cents' => isset($amounts[Purchases::COST]) ? (int) round(100 * (float) $amounts[Purchases::COST]) : NULL,
    ];
  }

}
