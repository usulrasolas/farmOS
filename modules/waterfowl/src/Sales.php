<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\asset\Entity\AssetInterface;
use Drupal\log\Entity\LogInterface;

/**
 * Reads sales, and checks what is sold against the holds.
 */
class Sales {

  use StringTranslationTrait;

  /**
   * The log type of a sale.
   */
  public const string TYPE = 'waterfowl_sale';

  /**
   * Quantity labels. Reports rely on these.
   */
  public const array EGGS = [
    'table_eggs' => 'Table eggs sold',
    'hatching_eggs' => 'Hatching eggs sold',
  ];
  public const string BIRDS = 'Sold';
  public const string PRICE = 'Price';

  /**
   * The unit of a price.
   */
  public const string CURRENCY = 'USD';

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountInterface $currentUser,
    protected ConfigFactoryInterface $configFactory,
    protected TimeInterface $time,
    protected Holds $holds,
    protected BirdRegister $register,
    public readonly WaitingList $waitingList,
  ) {}

  /**
   * Get the first day on which eggs that are sold on a day can have been laid.
   */
  public function oldest(string $day): string {
    return HoldMath::addDays($day, -(int) $this->configFactory->get('farm_waterfowl.settings')->get('egg_keep_days'));
  }

  /**
   * Say which holds cover some eggs.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup[]
   *   One line for each flock and medicine.
   */
  public function eggHolds(string $from, string $to, ?AssetInterface $flock): array {
    $lines = [];
    foreach ($this->holds->eggs($from, $to, $flock) as $hold) {
      $values = [
        '@flock' => $hold['flock']->label(),
        '@from' => Holds::format($hold['from']),
        '@product' => $hold['treatment']['product'],
      ];
      $lines[] = $hold['until'] === NULL
        ? $this->t('eggs from @flock laid since @from (@product)', $values)
        : $this->t('eggs from @flock laid @from to @until (@product)', $values + ['@until' => Holds::format($hold['until'])]);
    }
    return $lines;
  }

  /**
   * Say which holds cover some birds.
   *
   * @param \Drupal\asset\Entity\AssetInterface[] $birds
   *   The birds. If there are none they aren't on record, and could be any that
   *   are on hold.
   * @param string $day
   *   The day they are sold.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup[]
   *   One line for each bird and medicine.
   */
  public function birdHolds(array $birds, string $day): array {
    $lines = [];
    foreach ($birds as $bird) {
      foreach ($this->holds->bird($bird, $day) as ['treatment' => $treatment, 'until' => $until]) {
        $lines[] = $this->birdLine((string) $bird->label(), $until, $treatment['product']);
      }
    }
    if (!$birds) {
      foreach ($this->holds->current() as $treatment) {
        $until = HoldMath::later($treatment['eggs_until'], $treatment['birds_until']);
        if (HoldMath::overlaps($day, $day, $treatment['start'], $until)) {
          $lines[] = $this->birdLine((string) $this->t('a bird that is not on record, which could be a treated one'), $until, $treatment['product']);
        }
      }
    }
    return $lines;
  }

  /**
   * Write one line about a bird on hold.
   */
  protected function birdLine(string $bird, ?string $until, string $product): TranslatableMarkup {
    return $until === NULL
      ? $this->t('@bird, with no end yet (@product)', ['@bird' => $bird, '@product' => $product])
      : $this->t('@bird up to @until (@product)', ['@bird' => $bird, '@until' => Holds::format($until), '@product' => $product]);
  }

  /**
   * List the buyers of earlier sales, with the last one on top.
   *
   * @return string[]
   *   The names, at most 100. A name that was written with other capitals is in
   *   it once, as it was written last.
   */
  public function buyers(): array {
    // By log too, because MariaDB puts names with other capitals in one group,
    // and then gives any one of them.
    $rows = $this->entityTypeManager->getStorage('log')->getAggregateQuery()
      ->accessCheck(TRUE)
      ->condition('type', self::TYPE)
      ->exists('buyer')
      ->groupBy('buyer')
      ->groupBy('id')
      ->aggregate('timestamp', 'MAX', NULL, $last)
      ->sortAggregate('timestamp', 'MAX', 'DESC')
      ->execute();
    $names = [];
    foreach (array_filter(array_map(trim(...), array_column($rows, 'buyer_value'))) as $name) {
      $names[mb_strtolower($name)] ??= $name;
    }
    return array_slice(array_values($names), 0, 100);
  }

  /**
   * Load what was promised and not handed over yet, with the first due on top.
   *
   * @return array
   *   Arrays with the keys log, holds and gone, keyed by log ID. The holds are
   *   lines about what couldn't be handed over today, and gone has lines about
   *   birds that there are not enough of any more.
   */
  public function promised(): array {
    $storage = $this->entityTypeManager->getStorage('log');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', self::TYPE)
      ->condition('status', 'pending')
      ->sort('timestamp')
      ->sort('id')
      ->execute();
    $today = Holds::day($this->time->getCurrentTime());
    $promised = [];
    // What is left after the promises that are due earlier, by asset ID.
    $left = [];
    foreach ($storage->loadMultiple($ids) as $id => $log) {
      $assets = $log->get('asset')->referencedEntities();
      $promised[$id] = [
        'log' => $log,
        'holds' => self::isEggs($log)
          ? $this->eggHolds($this->oldest($today), $today, reset($assets) ?: NULL)
          : $this->promisedBirdHolds($assets, $today),
        'gone' => self::isEggs($log) ? [] : $this->gone($log, $assets, $left),
      ];
    }
    return $promised;
  }

  /**
   * Say which holds cover promised birds. What hasn't hatched has none.
   */
  protected function promisedBirdHolds(array $assets, string $day): array {
    $batch = reset($assets);
    if ($batch && $batch->bundle() === 'egg_batch') {
      $young = array_column($this->waitingList->young($batch), 'young');
      return $young ? $this->birdHolds($young, $day) : [];
    }
    return $this->birdHolds($assets, $day);
  }

  /**
   * Say which promised birds are gone, or were promised to someone else too.
   *
   * @param \Drupal\log\Entity\LogInterface $log
   *   The promise.
   * @param \Drupal\asset\Entity\AssetInterface[] $birds
   *   The banded birds, or the young that a number was promised of.
   * @param array $left
   *   How many are left by asset ID, which this promise is taken off.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup[]
   *   One line for each bird or group of young.
   */
  protected function gone(LogInterface $log, array $birds, array &$left): array {
    $lines = [];
    foreach ($birds as $bird) {
      if ($bird->bundle() === 'egg_batch') {
        $key = "batch:{$bird->id()}";
        [$have, $hatched] = $this->waitingList->available($bird);
        $left[$key] = ($left[$key] ?? $have) - self::amounts($log)[0];
        if ($left[$key] < 0) {
          $values = ['@promised' => $have - $left[$key], '@number' => $have, '@batch' => $bird->label()];
          $lines[] = $hatched
            ? $this->t('Not enough left: there are @number of @batch, for all promises together', $values)
            : $this->t('@promised are promised for all buyers together, and only @number can be counted on', $values);
        }
        continue;
      }
      // A flock without a head count can't run out.
      if ($bird->bundle() !== 'animal') {
        continue;
      }
      $id = $bird->id();
      $young = BirdRegister::band($bird) === NULL;
      $have = match (TRUE) {
        (bool) $bird->get('archived')->value => 0,
        $young => $this->register->read($bird, $this->time->getCurrentTime())['number'],
        default => 1,
      };
      $left[$id] = ($left[$id] ?? $have) - ($young ? self::amounts($log)[0] : 1);
      if ($left[$id] < 0) {
        $values = ['@bird' => $bird->label(), '@number' => $have];
        $lines[] = match (TRUE) {
          (bool) $bird->get('archived')->value => $this->t('@bird is no longer on record', $values),
          $young => $this->t('Not enough left: there are @number of @bird, for all promises together', $values),
          default => $this->t('@bird is promised to someone else first', $values),
        };
      }
    }
    return $lines;
  }

  /**
   * Check whether a sale is of eggs.
   */
  public static function isEggs(LogInterface $log): bool {
    return isset(self::EGGS[$log->get('sale_item')->value]);
  }

  /**
   * Read the number and the price of a sale.
   *
   * @return array
   *   The number, and the price as a decimal or NULL.
   */
  public static function amounts(LogInterface $log): array {
    $number = 0;
    $price = NULL;
    foreach ($log->get('quantity')->referencedEntities() as $quantity) {
      $value = (string) $quantity->get('value')->decimal;
      if ($quantity->get('label')->value === self::PRICE) {
        $price = $value;
      }
      elseif ($quantity->get('measure')->value === 'count') {
        $number = (int) $value;
      }
    }
    return [$number, $price];
  }

  /**
   * Get the egg sales that were made most often lately, to repeat one.
   *
   * @return array
   *   Arrays with the keys kind, number, price and flock, as on the form.
   */
  public function recent(int $limit = 3): array {
    $storage = $this->entityTypeManager->getStorage('log');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', self::TYPE)
      ->condition('status', 'done')
      ->condition('sale_item', array_keys(self::EGGS), 'IN')
      ->sort('timestamp', 'DESC')
      ->sort('id', 'DESC')
      ->range(0, 50)
      ->execute();
    $counts = [];
    foreach ($storage->loadMultiple($ids) as $log) {
      [$number, $price] = self::amounts($log);
      $sale = json_encode([
        'kind' => $log->get('sale_item')->value === 'hatching_eggs' ? 'hatching' : '',
        'number' => (string) $number,
        'price' => (string) $price,
        'flock' => (string) $log->get('asset')->target_id,
      ]);
      $counts[$sale] = ($counts[$sale] ?? 0) + 1;
    }
    // Sorting keeps the order of equal counts, so the newest stays first.
    arsort($counts);
    return array_map(fn (string $sale) => json_decode($sale, TRUE), array_slice(array_keys($counts), 0, $limit));
  }

}
