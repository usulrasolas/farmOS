<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\asset\Entity\AssetInterface;
use Drupal\log\Entity\LogInterface;

/**
 * Saves sales, and promises to sell something later.
 *
 * Birds that are on record are sold the way the Birds form does it. So the log
 * of the sale is also what takes them out of their flock.
 *
 * An entry looks like this, where every part can be left out:
 * @code
 * [
 *   'id' => 'a UUID that is new for each entry',
 *   'timestamp' => 1767052800,
 *   'sale' => [
 *     'eggs' => [
 *       'kind' => 'hatching, or blank for table eggs',
 *       'number' => '12',
 *       'price' => '5.00',
 *       'flock' => (group asset ID, if known),
 *       'from' => '2027-01-02',
 *       'to' => '2027-01-08',
 *     ],
 *     'young' => [
 *       'who' => '(animal asset ID) or other',
 *       'number' => '4',
 *       'price' => '32',
 *     ],
 *     'birds' => [
 *       'color' => 'Red',
 *       'bands' => '17, 20',
 *       'unlisted' => '1, if the bands are not on record',
 *       'number' => '2, if they have no band',
 *       'price' => '60',
 *     ],
 *   ],
 *   'buyer' => [
 *     'name' => 'Sam',
 *     'note' => 'A short note',
 *     'date' => '2027-01-08',
 *     'promise' => '2027-01-12',
 *   ],
 *   'hold' => ['why' => 'Why something on hold is sold anyway'],
 *   'promised' => [
 *     (log ID) => [
 *       'status' => 'done or off',
 *       'price' => '5.00',
 *       'flock' => (group asset ID),
 *       'from' => '2027-01-02',
 *       'to' => '2027-01-08',
 *     ],
 *   ],
 * ]
 * @endcode
 */
class SaleRecorder extends BirdRecorder {

  /**
   * How the line starts that keeps the bands of birds that aren't on record.
   */
  protected const string UNLISTED = 'Bands not on record: ';

  /**
   * {@inheritdoc}
   */
  public function getQuickId(): string {
    return 'sales';
  }

  /**
   * {@inheritdoc}
   */
  public function record(array $entry): array {
    return $this->saveOnce($this->checkId($entry), function () use ($entry) {
      $logs = [];
      foreach ($this->validate($entry) as $save) {
        array_push($logs, ...$save());
      }
      return $logs;
    });
  }

  /**
   * Check an entry.
   *
   * @return callable[]
   *   What saves each part, and returns its logs.
   */
  public function validate(array $entry): array {
    $now = $this->checkTime($entry);
    $filled = fn (mixed $values): array => array_filter(is_array($values) ? $values : [], $this->isFilled(...));
    $why = $this->text($filled($entry['hold'] ?? NULL), 'why', 1000);

    $saves = [];
    $promises = is_array($entry['promised'] ?? NULL) ? array_filter(array_map($filled, $entry['promised'])) : [];
    // A bird could be named in two parts, so remember what was entered.
    $entered = [];
    foreach ($promises as $id => $values) {
      $saves[] = $this->validatePromised($id, $values, $why, $entered, $now);
    }

    $parts = is_array($entry['sale'] ?? NULL) ? array_filter(array_map($filled, $entry['sale'])) : [];
    $buyer = $filled($entry['buyer'] ?? NULL);
    if (!$parts) {
      if ($buyer) {
        $this->refuse($this->t('Enter what you sold, not only the buyer or the date.'));
      }
      if (!$saves) {
        $this->refuse($this->t('Nothing was entered.'));
      }
      return $saves;
    }
    $sale = [
      'buyer' => $this->text($buyer, 'name', 255),
      'note' => $this->text($buyer, 'note', 1000),
      'why' => $why,
      'timestamp' => $this->date($buyer['date'] ?? NULL, $now, 'this sale'),
      'date' => $buyer['date'] ?? NULL,
      'promise' => isset($buyer['promise']) ? $this->promiseDay($buyer['promise'], $now) : NULL,
    ];
    if ($sale['promise'] !== NULL && $sale['date'] !== NULL) {
      $this->refuse($this->t('Enter the day it was sold or the day it is promised for, but not both.'));
    }
    foreach ($parts as $part => $values) {
      $values['price'] = $this->price($values['price'] ?? NULL);
      $saves[] = match ($part) {
        'eggs' => $this->validateEggs($values, $sale),
        'young' => $this->validateYoungSale($values, $sale, $now),
        'birds' => $this->validateBirdSale($values, $sale, $entered, $now),
        default => $this->refuse($this->t('The sale could not be read.')),
      };
    }
    return $saves;
  }

  /**
   * Read the day that something is promised for.
   */
  protected function promiseDay(mixed $value, int $now): string {
    $day = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : FALSE;
    if (!$day || $day->format('Y-m-d') !== $value) {
      $this->refuse($this->t('The day it is promised for could not be read.'));
    }
    if ($value < Holds::day($now)) {
      $this->refuse($this->t('The day it is promised for is in the past.'));
    }
    return $value;
  }

  /**
   * Read a price, or NULL if it was left blank.
   */
  protected function price(mixed $price): ?string {
    if ($price === NULL) {
      return NULL;
    }
    $price = is_scalar($price) ? ltrim(trim((string) $price), '$ ') : '';
    if (!preg_match('/^(\d{1,6}(\.\d{0,2})?|\.\d{1,2})$/D', $price)) {
      $this->refuse($this->t('The price must be a number such as 5 or 12.50, for everything together.'));
    }
    return sprintf('%.2F', (float) $price);
  }

  /**
   * Read how many were sold.
   */
  protected function count(array $values, string $what): int {
    return $this->number($values['number'] ?? NULL, $what, 'The number')
      ?: $this->refuse($this->t('Enter how many @what.', ['@what' => $what]));
  }

  /**
   * Check eggs that are sold or promised.
   */
  protected function validateEggs(array $values, array $sale): callable {
    $kind = $values['kind'] ?? 'table';
    if (!in_array($kind, ['table', 'hatching'], TRUE)) {
      $this->refuse($this->t('The kind of eggs could not be read.'));
    }
    $number = $this->count($values, "$kind eggs");
    $flock = isset($values['flock']) ? $this->flock($values['flock']) : NULL;
    if ($sale['promise'] === NULL) {
      $held = $this->eggHolds($values, $flock, $sale['timestamp']);
    }
    else {
      // Eggs for a promise can still be laid up to that day. So it is only a
      // problem if the eggs of that day are on hold too.
      $held = $this->sales->eggHolds($sale['promise'], $sale['promise'], $flock);
    }
    $this->refuseHeld($held, $sale['why']);
    return fn () => [
      $this->saveSale(($sale['promise'] === NULL ? 'Sold' : 'Promised') . " $number $kind eggs", $flock ? [$flock] : [], $sale['timestamp'], [
        'sale_item' => "{$kind}_eggs",
        'quantity' => [$this->countQuantity(Sales::EGGS["{$kind}_eggs"], $number, 'eggs')],
      ], ['price' => $values['price'], 'held' => $held] + $sale),
    ];
  }

  /**
   * Find the holds on eggs that are handed over.
   */
  protected function eggHolds(array $values, ?AssetInterface $flock, int $timestamp): array {
    $day = Holds::day($timestamp);
    $laid = function (string $key) use ($values, $timestamp): ?string {
      return isset($values[$key]) ? Holds::day($this->date($values[$key], max($timestamp, $this->time->getCurrentTime()), 'the eggs')) : NULL;
    };
    $to = $laid('to') ?? $day;
    $from = $laid('from') ?? min($to, $this->sales->oldest($day));
    if ($from > $to) {
      $this->refuse($this->t('The day the first egg was laid is after the day the last one was.'));
    }
    return $this->sales->eggHolds($from, $to, $flock);
  }

  /**
   * Check young that are sold or promised.
   */
  protected function validateYoungSale(array $values, array $sale, int $now): callable {
    $number = $this->count($values, 'young');
    $who = $values['who'] ?? $this->refuse($this->t('Choose which young you sold.'));
    if ($who === 'other') {
      return $this->validateOther($number, 'young', 'young', $values['price'], $sale);
    }
    if (!is_scalar($who)) {
      $this->refuse($this->t('Choose which young you sold.'));
    }
    $new = [];
    $steps = $this->validateYoung($who, array_filter([
      'sold' => (string) $number,
      'date' => $sale['date'],
      'why' => $sale['promise'] === NULL ? $sale['why'] : 'Checked below',
    ], $this->isFilled(...)), [], $new, $now);
    $young = $steps['data']['young'];
    $sale['price'] = $values['price'];
    if ($sale['promise'] !== NULL) {
      $held = $this->sales->birdHolds([$young], $sale['promise']);
      $this->refuseHeld($held, $sale['why']);
      return fn () => [
        $this->saveSale("Promised $number of {$young->label()}", [$young], $sale['timestamp'], [
          'sale_item' => 'young',
          'quantity' => [$this->countQuantity(Sales::BIRDS, $number, 'birds')],
        ], ['held' => $held] + $sale),
      ];
    }
    return fn () => $this->saveYoung(['sale' => ['held' => $steps['held']] + $sale] + $steps);
  }

  /**
   * Check banded birds that are sold or promised, or adults not on record.
   *
   * A band that isn't on record is most likely mistyped, and selling it would
   * leave the real bird in its flock. So it takes a tick, unless no banded bird
   * was ever entered and there is nothing to mistake it for.
   */
  protected function validateBirdSale(array $values, array $sale, array &$entered, int $now): callable {
    if (!isset($values['bands'])) {
      if (isset($values['color'])) {
        $this->refuse($this->t('Enter the band number too, or set the band color to None.'));
      }
      return $this->validateOther($this->count($values, 'adult birds'), 'birds', 'adult', $values['price'], $sale);
    }
    if (isset($values['number'])) {
      $this->refuse($this->t('Enter the band numbers, or how many have no band, but not both.'));
    }
    $banded = $this->register->banded();
    $bands = $this->bands($values['bands'], $values['color'] ?? NULL);
    [$birds, $unknown] = $this->find($bands, $banded, $banded);
    if ($unknown) {
      if ($birds) {
        $this->refuse($this->t('On record: @birds. Not on record: @bands. Check the numbers, or enter them as two sales.', [
          '@birds' => $this->listed($this->bandsOf($birds)),
          '@bands' => $this->listed($unknown),
        ]));
      }
      $gone = $this->register->banded(TRUE);
      if (!isset($values['unlisted']) && ($banded || $gone)) {
        $this->refuse(array_intersect_key($gone, $bands)
          ? $this->t('No longer on record: @bands. That bird was sold, died or went missing before. If another bird has the band now, tick “These bands aren’t on record”.', ['@bands' => $this->listed($unknown)])
          : $this->t('Not on record: @bands. Check the color and number, or tick “These bands aren’t on record” to sell them anyway.', ['@bands' => $this->listed($unknown)]));
      }
      return $this->validateOther(count($unknown), 'birds', 'adult', $values['price'], $sale, $unknown);
    }
    $change = $this->validateChange(array_filter([
      'what' => 'sold',
      'bands' => $values['bands'],
      'color' => $values['color'] ?? NULL,
      'date' => $sale['date'],
      'why' => $sale['promise'] === NULL ? $sale['why'] : 'Checked below',
    ], $this->isFilled(...)), $banded, $entered, $now);
    $sale['price'] = $values['price'];
    if ($sale['promise'] === NULL) {
      return fn () => [$this->saveChange(['sale' => ['held' => $change['held']] + $sale] + $change)];
    }
    $birds = $change['birds'];
    $held = $this->sales->birdHolds($birds, $sale['promise']);
    $this->refuseHeld($held, $sale['why']);
    return fn () => [
      $this->saveSale('Promised: ' . $this->names($birds), array_values($birds), $sale['timestamp'], [
        'sale_item' => 'birds',
        'quantity' => [$this->countQuantity(Sales::BIRDS, count($birds), 'birds')],
      ], ['held' => $held] + $sale),
    ];
  }

  /**
   * Check birds that aren't on record.
   *
   * @param int $number
   *   How many.
   * @param string $item
   *   The kind of sale, either young or birds.
   * @param string $kind
   *   Either young or adult.
   * @param string|null $price
   *   The price, if any.
   * @param array $sale
   *   What saveSale() needs to know.
   * @param string[] $bands
   *   Their bands, if they have any. The log keeps them, because there is no
   *   bird to refer to.
   */
  protected function validateOther(int $number, string $item, string $kind, ?string $price, array $sale, array $bands = []): callable {
    $held = $this->sales->birdHolds([], $sale['promise'] ?? Holds::day($sale['timestamp']));
    $this->refuseHeld($held, $sale['why']);
    $what = $kind === 'young' ? 'young' : ($number === 1 ? 'adult bird' : 'adult birds');
    if ($bands) {
      $what .= ', band' . ($number === 1 ? ' ' : 's ') . $this->listed($bands);
      $sale['note'] = trim("{$sale['note']}\n\n" . self::UNLISTED . implode(', ', $bands));
    }
    return fn () => [
      $this->saveSale(($sale['promise'] === NULL ? 'Sold' : 'Promised') . " $number $what, not on record", [], $sale['timestamp'], [
        'sale_item' => $item,
        'quantity' => [$this->countQuantity(Sales::BIRDS, $number, 'birds')],
      ], ['price' => $price, 'held' => $held] + $sale),
    ];
  }

  /**
   * Check a promise that is handed over or called off.
   */
  protected function validatePromised(int|string $id, array $values, string $why, array &$entered, int $now): callable {
    $log = $this->entityTypeManager->getStorage('log')->load($id);
    if (!$log instanceof LogInterface || $log->bundle() !== Sales::TYPE || $log->get('status')->value !== 'pending' || !$log->access('update', $this->currentUser)) {
      $this->refuse($this->t('One of these promises is no longer open, or you may not change it. Reload the page.'));
    }
    $status = $values['status'] ?? NULL;
    if ($status === 'off') {
      return function () use ($log) {
        $log->set('status', 'abandoned');
        $this->validateAndSave($log);
        return [$log];
      };
    }
    if ($status !== 'done') {
      $this->refuse($this->t('Choose if “@name” was handed over or called off.', ['@name' => $log->label()]));
    }

    [$number, $price] = Sales::amounts($log);
    $assets = $log->get('asset')->referencedEntities();
    $sale = [
      'buyer' => (string) $log->get('buyer')->value,
      'note' => (string) $log->get('notes')->value,
      'why' => $why,
      'timestamp' => $now,
      'date' => NULL,
      'promise' => NULL,
      'log' => $log,
    ];
    $values = [
      'number' => (string) $number,
      'price' => $this->price($values['price'] ?? $price),
    ] + $values;
    $item = $log->get('sale_item')->value;
    if (Sales::isEggs($log)) {
      return $this->validateEggs(['kind' => $item === 'hatching_eggs' ? 'hatching' : 'table'] + $values + ($assets ? ['flock' => $assets[0]->id()] : []), $sale);
    }
    if ($item === 'young') {
      return $this->validateYoungSale(['who' => $assets ? $assets[0]->id() : 'other'] + $values, $sale, $now);
    }
    if (!$assets) {
      // Take the line with the bands out of the note, to write it again.
      $bands = [];
      $pattern = '/^' . preg_quote(self::UNLISTED, '/') . '(.+)$/m';
      if (preg_match($pattern, $sale['note'], $match)) {
        $bands = array_map(trim(...), explode(',', $match[1]));
        $sale['note'] = trim((string) preg_replace($pattern, '', $sale['note'], 1));
      }
      return $this->validateOther($number, 'birds', 'adult', $values['price'], $sale, $bands);
    }
    foreach ($assets as $bird) {
      if ($bird->get('archived')->value) {
        $this->refuse($this->t('@bird is no longer on record. Call the promise off, and enter the sale again.', ['@bird' => $bird->label()]));
      }
    }
    $birds = array_combine(array_map(fn (AssetInterface $bird) => $bird->id(), $assets), $assets);
    $change = $this->checkChange($birds, 'sold', NULL, $now, '', $entered, $now, $why);
    return fn () => [$this->saveChange(['sale' => ['price' => $values['price'], 'held' => $change['held']] + $sale] + $change)];
  }

}
