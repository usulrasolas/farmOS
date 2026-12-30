<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\asset\Entity\AssetInterface;

/**
 * Compares the young that were promised from a batch with what may hatch.
 */
class WaitingList {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EggBatches $eggBatches,
    protected BirdRegister $register,
    protected TimeInterface $time,
  ) {}

  /**
   * Load the batches that young can be promised from.
   */
  public function open(): array {
    return array_filter($this->eggBatches->open(), fn (array $data) => $data['left'] > 0);
  }

  /**
   * Read one batch.
   */
  public function read(AssetInterface $batch): array {
    return $this->eggBatches->read([$batch->id() => $batch])[$batch->id()];
  }

  /**
   * Say how many young to expect from a batch, with those that hatched already.
   *
   * It goes by the batches of the same breed that finished, or by all of them
   * if there were too few. Eggs that were candled are compared with what
   * hatched out of the fertile eggs.
   *
   * @return int[]|null
   *   The keys expected and cautious, or NULL if there are too few to go by.
   */
  public function expected(AssetInterface $batch): ?array {
    $data = $this->read($batch);
    $all = $this->eggBatches->finished();
    $breed = $batch->get('egg_breed')->target_id;
    $same = array_filter($all, fn (array $other) => $other['batch']->get('egg_breed')->target_id === $breed);
    foreach ([$same, $all] as $batches) {
      if ($data['clear'] !== NULL) {
        $batches = array_filter($batches, fn (array $other) => $other['clear'] !== NULL);
      }
      $eggs = array_sum(array_column($batches, 'eggs')) - ($data['clear'] === NULL ? 0 : array_sum(array_column($batches, 'clear')));
      if ($forecast = HatchMath::forecast($data['left'], (int) array_sum(array_column($batches, 'hatched')), (int) $eggs)) {
        return array_map(fn (int $number) => $number + $data['hatched'], $forecast);
      }
    }
    return NULL;
  }

  /**
   * Count the young that were promised from a batch and not handed over.
   *
   * This is a number without names or prices, so everybody may see it.
   */
  public function promised(AssetInterface $batch): int {
    $storage = $this->entityTypeManager->getStorage('log');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', Sales::TYPE)
      ->condition('status', 'pending')
      ->condition('asset.target_id', $batch->id())
      ->execute();
    return array_sum(array_map(fn ($log) => Sales::amounts($log)[0], $storage->loadMultiple($ids)));
  }

  /**
   * Get how many of a batch there are to hand over or to count on.
   *
   * @return array
   *   The number, and whether these have hatched.
   */
  public function available(AssetInterface $batch): array {
    if (!$batch->get('archived')->value) {
      $data = $this->read($batch);
      return [$this->expected($batch)['cautious'] ?? $data['left'] + $data['hatched'], FALSE];
    }
    return [array_sum(array_column($this->young($batch), 'number')), TRUE];
  }

  /**
   * Load the young of a batch that have no band, with the most first.
   */
  public function young(AssetInterface $batch): array {
    $storage = $this->entityTypeManager->getStorage('asset');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'animal')
      ->condition('parent', $batch->id())
      ->condition('archived', 0)
      ->execute();
    $young = [];
    foreach ($storage->loadMultiple($ids) as $id => $animal) {
      if (BirdRegister::band($animal) === NULL && ($data = $this->register->read($animal, $this->time->getCurrentTime()))['number'] > 0) {
        $young[$id] = $data;
      }
    }
    uasort($young, fn (array $a, array $b) => $b['number'] <=> $a['number']);
    return $young;
  }

}
