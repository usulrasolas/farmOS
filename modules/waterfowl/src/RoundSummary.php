<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\log\Entity\LogInterface;

/**
 * Says what daily rounds saved today, so that nothing is entered twice.
 *
 * Eggs and feed that are entered in two rounds on one day are added up. So the
 * form has to show what is already in.
 */
class RoundSummary {

  use StringTranslationTrait;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected FeedGroups $feedGroups,
    protected TimeInterface $time,
  ) {}

  /**
   * Get the line for a flock.
   */
  public static function flockKey(int|string $id): string {
    return "flock-$id";
  }

  /**
   * Get the line for a feeding group.
   */
  public static function feedKey(int|string $key): string {
    return "feed-$key";
  }

  /**
   * Write one line for each flock and feeding group that has something today.
   *
   * @return string[]
   *   The lines, keyed by flockKey() or feedKey().
   */
  public function today(): array {
    $now = $this->time->getCurrentTime();
    $storage = $this->entityTypeManager->getStorage('log');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('quick', 'daily_round')
      ->condition('status', 'abandoned', '<>')
      ->condition('timestamp', (int) strtotime(date('Y-m-d', $now)), '>=')
      ->condition('timestamp', $now, '<=')
      ->sort('timestamp')
      ->sort('id')
      ->execute();
    $groups = [];
    foreach ($this->feedGroups->load() as $key => $group) {
      $groups[$this->flocksKey($group['flocks'])] = $key;
    }
    $parts = [];
    foreach ($storage->loadMultiple($ids) as $log) {
      $flocks = $log->get('asset')->referencedEntities();
      if ($log->bundle() === 'input') {
        $group = $groups[$this->flocksKey($flocks)] ?? NULL;
        $key = $group === NULL ? NULL : self::feedKey($group);
      }
      else {
        // A death of a banded bird is a log of that bird.
        $key = $flocks && $flocks[0]->bundle() === 'group' ? self::flockKey($flocks[0]->id()) : NULL;
      }
      if ($key !== NULL) {
        $parts[$key][] = (string) $this->t('@what at @time', [
          '@what' => $this->what($log),
          '@time' => date('g:i A', (int) $log->get('timestamp')->value),
        ]);
      }
    }
    return array_map(fn (array $list) => (string) $this->t('Saved today: @list', ['@list' => implode(' · ', $list)]), $parts);
  }

  /**
   * Identify some flocks, in any order.
   */
  protected function flocksKey(array $flocks): string {
    $ids = array_map(fn ($flock) => (int) $flock->id(), $flocks);
    sort($ids);
    return implode(',', $ids);
  }

  /**
   * Say in a few words what a log is about.
   */
  protected function what(LogInterface $log): string {
    $amounts = [];
    foreach ($log->get('quantity')->referencedEntities() as $quantity) {
      $label = (string) $quantity->get('label')->value;
      $value = (float) $quantity->get('value')->decimal;
      if ($label === RoundRecorder::FEED) {
        $feed = $quantity->hasField('material_type') ? $quantity->get('material_type')->entity?->label() : '';
        $amounts[] = trim("$value {$quantity->get('units')->entity?->label()} $feed");
      }
      elseif ($label === RoundRecorder::COUNT) {
        $amounts[] = (string) $this->t('about @count birds', ['@count' => $value]);
      }
      elseif (in_array($label, RoundRecorder::GRADES, TRUE)) {
        $amounts[] = $value . ' ' . mb_strtolower($label);
      }
    }
    // A problem is named by how it starts, such as "Sick or hurt".
    return $amounts ? implode(', ', $amounts) : mb_strtolower(explode(':', (string) $log->label())[0]);
  }

}
