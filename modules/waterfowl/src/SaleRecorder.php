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
 *       'who' => '(animal asset ID), flock:(group asset ID), batch:(egg batch
 *         asset ID) for a promise, or other',
 *       'number' => '4',
 *       'price' => '32',
 *     ],
 *     'birds' => [
 *       'flock' => '(group asset ID) or other',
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
   * Latest day accepted for a promise, in days from now.
   *
   * This catches a wrong year.
   */
  public const int MAX_PROMISE = 730;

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
    if ($value > date('Y-m-d', (int) strtotime('+' . self::MAX_PROMISE . ' days', $now))) {
      $this->refuse($this->t('The day it is promised for is more than @days days away. Check the year.', ['@days' => self::MAX_PROMISE]));
    }
    return $value;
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
    if (!is_scalar($who)) {
      $this->refuse($this->t('Choose which young you sold.'));
    }
    if ($who === 'other' || str_starts_with((string) $who, 'flock:')) {
      $flock = $who === 'other' ? NULL : $this->flock(substr($who, 6));
      return $this->validateOther($number, 'young', 'young', $values['price'], $sale, [], $flock);
    }
    if (str_starts_with((string) $who, 'batch:')) {
      return $this->validateUnhatched(substr($who, 6), $number, $values['price'], $sale, $now);
    }
    return $this->validateHeadCount($who, $number, $values['price'], $sale, $now);
  }

  /**
   * Check young that are promised before they hatch.
   *
   * More can be promised than may hatch, and the list then says so. It only
   * can't be more than there are eggs.
   */
  protected function validateUnhatched(string $id, int $number, ?string $price, array $sale, int $now): callable {
    $batch = $this->entityTypeManager->getStorage('asset')->load($id);
    if (!$batch instanceof AssetInterface || $batch->bundle() !== 'egg_batch' || $batch->get('archived')->value || !$batch->access('view', $this->currentUser)) {
      $this->refuse($this->t('That batch is no longer in the incubator. Reload the page and choose the young that hatched.'));
    }
    if ($sale['date'] !== NULL) {
      $this->refuse($this->t('@batch has not hatched yet, so it can only be promised. Leave out the day it was sold.', ['@batch' => $batch->label()]));
    }
    $data = $this->sales->waitingList->read($batch);
    if ($number > $data['left'] + $data['hatched']) {
      $this->refuse($this->t('That is more than the @left eggs that @batch has left.', ['@left' => $data['left'], '@batch' => $batch->label()]));
    }
    $due = isset($data['due']['hatch']) ? Holds::day((int) $data['due']['hatch']->get('timestamp')->value) : '';
    $sale['promise'] ??= max($due, Holds::day($now));
    $sale['price'] = $price;
    return fn () => [
      $this->saveSale("Promised $number young from {$batch->label()}", [$batch], $sale['timestamp'], [
        'sale_item' => 'young',
        'quantity' => [$this->countQuantity(Sales::BIRDS, $number, 'birds')],
      ], $sale),
    ];
  }

  /**
   * Check birds that are sold or promised out of a head count.
   *
   * @param int|string $id
   *   The ID of the animal asset with the head count.
   * @param int $number
   *   How many.
   * @param string|null $price
   *   The price, if any.
   * @param array $sale
   *   What saveSale() needs to know.
   * @param int $now
   *   The time of the entry.
   * @param string[] $bands
   *   Their bands, if they have any that aren't on record.
   */
  protected function validateHeadCount(int|string $id, int $number, ?string $price, array $sale, int $now, array $bands = []): callable {
    $new = [];
    $steps = $this->validateYoung($id, array_filter([
      'sold' => (string) $number,
      'date' => $sale['date'],
      'why' => $sale['promise'] === NULL ? $sale['why'] : 'Checked below',
    ], $this->isFilled(...)), [], $new, $now);
    ['young' => $young, 'general' => $general] = $steps['data'];
    $sale['price'] = $price;
    $name = "$number of {$young->label()}" . $this->unlisted($bands, $sale);
    if ($sale['promise'] !== NULL) {
      $held = $this->sales->birdHolds([$young], $sale['promise']);
      $this->refuseHeld($held, $sale['why']);
      return fn () => [
        $this->saveSale("Promised $name", [$young], $sale['timestamp'], [
          'sale_item' => $general ? 'birds' : 'young',
          'quantity' => [$this->countQuantity(Sales::BIRDS, $number, 'birds')],
        ], ['held' => $held] + $sale),
      ];
    }
    return fn () => $this->saveYoung(['name' => "Sold $name", 'sale' => ['held' => $steps['held']] + $sale] + $steps);
  }

  /**
   * Name bands that aren't on record, and keep them in the note of the sale.
   */
  protected function unlisted(array $bands, array &$sale): string {
    if (!$bands) {
      return '';
    }
    $sale['note'] = trim("{$sale['note']}\n\n" . self::UNLISTED . implode(', ', $bands));
    return ', band' . (count($bands) === 1 ? ' ' : 's ') . $this->listed($bands);
  }

  /**
   * Check adults that are sold or promised, with or without a band.
   *
   * Birds without a band need a flock, so that its head count goes down. If a
   * flock is chosen for banded birds, they have to be in it.
   *
   * A band that isn't on record is most likely mistyped, and selling it would
   * leave the real bird in its flock. So it takes a tick, unless no banded bird
   * was ever entered and there is nothing to mistake it for.
   */
  protected function validateBirdSale(array $values, array $sale, array &$entered, int $now): callable {
    $flock = isset($values['flock']) && $values['flock'] !== 'other' ? $this->flock($values['flock']) : NULL;
    if (!isset($values['bands'])) {
      if (isset($values['color'])) {
        $this->refuse($this->t('Enter the band number too, or set the band color to None.'));
      }
      $number = $this->count($values, 'adult birds');
      if (!isset($values['flock']) && $this->hasFlocks()) {
        $this->refuse($this->t('Choose the flock that the birds without a band came from.'));
      }
      return $this->validateFlockSale($number, $flock, $values['price'], $sale, $now);
    }
    if (isset($values['number'])) {
      $this->refuse($this->t('Enter the band numbers, or how many have no band, but not both.'));
    }
    $banded = $this->register->banded();
    $bands = $this->bands($values['bands'], $values['color'] ?? NULL);
    $own = $banded;
    if ($flock) {
      $members = $this->register->members($flock, $now, $now);
      $own = array_filter($banded, fn (AssetInterface $bird) => isset($members[$bird->id()]));
    }
    [$birds, $unknown] = $this->find($bands, $own);
    if ($unknown) {
      if ($flock && ($elsewhere = $this->find($bands, $own, $banded)[0]) && count($elsewhere) > count($birds)) {
        $this->refuse($this->t('Not in @flock: @birds. Check the band, or choose another flock.', [
          '@flock' => $flock->label(),
          '@birds' => $this->listed(array_map(fn (AssetInterface $bird) => (string) $bird->label(), array_diff_key($elsewhere, $birds))),
        ]));
      }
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
      return $this->validateFlockSale(count($unknown), $flock, $values['price'], $sale, $now, $unknown);
    }
    $change = $this->validateChange(array_filter([
      'what' => 'sold',
      'bands' => $values['bands'],
      'color' => $values['color'] ?? NULL,
      'date' => $sale['date'],
      'why' => $sale['promise'] === NULL ? $sale['why'] : 'Checked below',
    ], $this->isFilled(...)), $own, $entered, $now);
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
   * Check whether the farm has any flock to choose.
   */
  protected function hasFlocks(): bool {
    return (bool) $this->entityTypeManager->getStorage('asset')->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'group')
      ->condition('archived', 0)
      ->range(0, 1)
      ->execute();
  }

  /**
   * Check adults that aren't on record by band, and the flock they came from.
   *
   * A bird whose band isn't on record is counted among those without a band.
   */
  protected function validateFlockSale(int $number, ?AssetInterface $flock, ?string $price, array $sale, int $now, array $bands = []): callable {
    $data = $flock ? $this->register->flockCounts($this->time->getCurrentTime())[$flock->id()] ?? NULL : NULL;
    return ($data['number'] ?? 0) > 0
      ? $this->validateHeadCount($data['young']->id(), $number, $price, $sale, $now, $bands)
      : $this->validateOther($number, 'birds', 'adult', $price, $sale, $bands, $flock);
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
   * @param \Drupal\asset\Entity\AssetInterface|null $flock
   *   The flock they came from, if it is known.
   */
  protected function validateOther(int $number, string $item, string $kind, ?string $price, array $sale, array $bands = [], ?AssetInterface $flock = NULL): callable {
    $held = $this->sales->birdHolds($flock ? $this->register->inside($flock, $this->time->getCurrentTime()) : [], $sale['promise'] ?? Holds::day($sale['timestamp']));
    $this->refuseHeld($held, $sale['why']);
    $what = $kind === 'young' ? 'young' : ($number === 1 ? 'adult bird' : 'adult birds');
    $what .= $flock ? " from {$flock->label()}" : '';
    $what .= $this->unlisted($bands, $sale);
    $what .= $flock && !$bands ? '' : ', not on record';
    return fn () => [
      $this->saveSale(($sale['promise'] === NULL ? 'Sold' : 'Promised') . " $number $what", $flock ? [$flock] : [], $sale['timestamp'], [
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
    // The birds that a number was promised of, unless they have bands.
    $source = $assets[0] ?? NULL;
    if ($source?->bundle() === 'egg_batch') {
      $young = $this->sales->waitingList->young($source);
      if (!$young) {
        $this->refuse($this->t('Enter the hatch of @batch on the Incubation form first. Then these can be handed over.', ['@batch' => $source->label()]));
      }
      return $this->validateHeadCount((int) array_key_first($young), $number, $values['price'], $sale, $now);
    }
    $flock = $source?->bundle() === 'group' ? $source : NULL;
    if ($item === 'young' && (!$source || $flock)) {
      return $this->validateOther($number, 'young', 'young', $values['price'], $sale, [], $flock);
    }
    if ($source && !$flock && BirdRegister::band($source) === NULL) {
      return $this->validateHeadCount($source->id(), $number, $values['price'], $sale, $now);
    }
    if (!$source || $flock) {
      // Take the line with the bands out of the note, to write it again.
      $bands = [];
      $pattern = '/^' . preg_quote(self::UNLISTED, '/') . '(.+)$/m';
      if (preg_match($pattern, $sale['note'], $match)) {
        $bands = array_map(trim(...), explode(',', $match[1]));
        $sale['note'] = trim((string) preg_replace($pattern, '', $sale['note'], 1));
      }
      return $this->validateFlockSale($number, $flock, $values['price'], $sale, $now, $bands);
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
