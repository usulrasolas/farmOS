<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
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
    protected BirdRegister $register,
    protected FlockList $flockList,
    protected AccountInterface $currentUser,
  ) {}

  /**
   * Get the line for a flock.
   */
  public static function flockKey(int|string $id): string {
    return "flock-$id";
  }

  /**
   * Get the line for the average count of a flock.
   */
  public static function averageKey(int|string $id): string {
    return "count-$id";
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
      ->condition('quick', ['daily_round', 'birds'], 'IN')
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
      if ($this->isFrom($log, 'birds')) {
        // A death that was matched to a bird is a log of the Birds form. The
        // log took the bird out of its flock, so look just before it.
        $dead = $log->bundle() === 'observation' && $log->get('is_group_assignment')->value && str_starts_with((string) $log->label(), BirdRecorder::FATES['died'] . ':');
        $flock = $dead && $flocks ? $this->register->flock($flocks[0], (int) $log->get('timestamp')->value - 1) : NULL;
        if (!$flock) {
          continue;
        }
        $flocks = [$flock];
      }
      if ($log->bundle() === 'input') {
        $group = $groups[$this->flocksKey($flocks)] ?? NULL;
        $key = $group === NULL ? NULL : self::feedKey($group);
      }
      else {
        $key = $flocks && $flocks[0]->bundle() === 'group' ? self::flockKey($flocks[0]->id()) : NULL;
      }
      if ($key !== NULL) {
        $values = [
          '@what' => $this->what($log),
          '@time' => date('g:i A', (int) $log->get('timestamp')->value),
        ];
        // Several people can do rounds, so say who did the ones of others.
        $owner = $log->getOwner();
        $parts[$key][] = (string) ($owner && $owner->id() && $owner->id() != $this->currentUser->id()
          ? $this->t('@what at @time by @name', $values + ['@name' => $owner->getDisplayName()])
          : $this->t('@what at @time', $values));
      }
    }
    return array_map(fn (array $list) => (string) $this->t('Saved today: @list', ['@list' => implode(' · ', $list)]), $parts);
  }

  /**
   * Write one line for each flock with its running average of head counts.
   *
   * @return string[]
   *   The lines, keyed by averageKey().
   */
  public function averages(): array {
    $now = $this->time->getCurrentTime();
    $lines = [];
    foreach ($this->flockList->load() as ['flock' => $flock]) {
      if ($average = $this->register->average($flock, $now)) {
        $values = [
          '@average' => round($average['average']),
          '@low' => $average['low'],
          '@high' => $average['high'],
          '@recorded' => $average['recorded'],
        ];
        $line = (string) $this->formatPlural($average['counts'], 'Average: about @average, from 1 count.', 'Average: about @average, from @count counts (@low to @high).', $values);
        $lines[self::averageKey($flock->id())] = $line . ($average['recorded'] ? ' ' . $this->t('On record: @recorded.', $values) : '');
      }
    }
    return $lines;
  }

  /**
   * Check whether a quick form made a log.
   */
  protected function isFrom(LogInterface $log, string $form): bool {
    return in_array($form, array_column($log->get('quick')->getValue(), 'value'), TRUE);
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
        $amounts[] = (string) $this->formatPlural((int) $value, 'about 1 bird', 'about @count birds');
      }
      elseif (in_array($label, RoundRecorder::GRADES, TRUE)) {
        $eggs = mb_strtolower($label);
        $amounts[] = "$value " . ($value === 1.0 ? preg_replace('/s$/', '', $eggs) : $eggs);
      }
    }
    if ($this->isFrom($log, 'birds')) {
      return lcfirst((string) $log->label());
    }
    // A problem is named by how it starts, such as "Sick or hurt".
    return $amounts ? implode(', ', $amounts) : mb_strtolower(explode(':', (string) $log->label())[0]);
  }

}
