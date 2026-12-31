<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\asset\Entity\AssetInterface;

/**
 * Finds a bird by its band, and says what is known about it.
 */
class BandLookup {

  use StringTranslationTrait;

  /**
   * How many logs to show, newest first.
   */
  protected const int HISTORY = 20;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountInterface $currentUser,
    protected TimeInterface $time,
    protected BirdRegister $register,
    protected Places $places,
    protected Sales $sales,
  ) {}

  /**
   * Find the birds with a band.
   *
   * A number without a color finds all birds with that number. Birds that are
   * gone come after the ones on record.
   *
   * @return \Drupal\asset\Entity\AssetInterface[]
   *   The birds.
   */
  public function find(string $band): array {
    $colors = $this->register->colors();
    [$color, $number] = explode('|', BandList::key(trim($band), $colors)) + [1 => ''];
    if ($color === '' && $number === '') {
      return [];
    }
    $found = [];
    foreach ([FALSE, TRUE] as $archived) {
      foreach ($this->register->banded($archived) as $key => $bird) {
        [$its_color, $its_number] = explode('|', (string) $key) + [1 => ''];
        if ($its_number === $number && ($color === '' || $its_color === $color)) {
          $found[] = $bird;
        }
      }
    }
    return $found;
  }

  /**
   * Get the name that somebody gave a bird, or an empty text.
   */
  public static function name(AssetInterface $bird): string {
    return trim((string) $bird->get('nickname')->value);
  }

  /**
   * Say what is known about a bird.
   *
   * @return array
   *   An array with the keys name, status, breed, age (or NULL), parents (a
   *   list of assets), flock (or NULL), place, holds (lines) and history
   *   (logs).
   */
  public function about(AssetInterface $bird): array {
    $now = $this->time->getCurrentTime();
    $history = $this->history($bird);
    $gone = (bool) $bird->get('archived')->value;
    $flock = $this->register->flock($bird, $now);
    $status = $this->t('On record');
    if ($gone) {
      // The log that took it off record is the last one that moved it.
      $status = $this->t('No longer on record');
      foreach ($history as $log) {
        if ($log->get('is_group_assignment')->value) {
          $timestamp = (int) $log->get('timestamp')->value;
          $status = $this->t('No longer on record. @what, @day', ['@what' => $log->label(), '@day' => date('M j, Y', $timestamp)]);
          $flock ??= $this->register->flock($bird, $timestamp - 1);
          break;
        }
      }
    }
    $sex = ['F' => $this->t('female'), 'M' => $this->t('male')][$bird->get('sex')->value] ?? '';
    return [
      'name' => self::name($bird),
      'status' => $status,
      'breed' => implode(', ', array_filter([(string) $bird->get('animal_type')->entity?->label(), (string) $sex], fn (string $part) => $part !== '')),
      'age' => $this->age((int) $bird->get('birthdate')->value, $now),
      'parents' => $this->parents($bird),
      'flock' => $flock,
      'place' => $gone ? '' : implode(', ', array_map(fn (AssetInterface $place) => (string) $place->label(), $this->places->of($bird, $now))),
      'holds' => $gone ? [] : $this->sales->birdHolds([$bird], Holds::day($now)),
      'history' => $history,
    ];
  }

  /**
   * Say how old a bird is, in weeks for the first half year.
   */
  protected function age(int $hatched, int $now): ?TranslatableMarkup {
    if (!$hatched) {
      return NULL;
    }
    $days = max(0, EggBatches::days($hatched, $now));
    $values = ['@day' => date('M j, Y', $hatched)];
    return $days < 183
      ? $this->formatPlural(intdiv($days, 7), '1 week old, hatched @day', '@count weeks old, hatched @day', $values)
      : $this->t('@years years old, hatched @day', ['@years' => ReportMath::format($days / 365.25)] + $values);
  }

  /**
   * Get the parents. For a bird out of an incubator that is who laid the eggs.
   */
  protected function parents(AssetInterface $bird): array {
    $parents = [];
    foreach ($bird->get('parent')->referencedEntities() as $parent) {
      array_push($parents, ...($parent->bundle() === 'egg_batch' ? $parent->get('parent')->referencedEntities() : [$parent]));
    }
    return array_values(array_filter($parents, fn (AssetInterface $parent) => $parent->access('view', $this->currentUser)));
  }

  /**
   * Load the last logs about a bird that the user may see.
   */
  protected function history(AssetInterface $bird): array {
    $storage = $this->entityTypeManager->getStorage('log');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('asset.target_id', $bird->id())
      ->condition('status', 'abandoned', '<>')
      ->sort('timestamp', 'DESC')
      ->sort('id', 'DESC')
      ->range(0, self::HISTORY)
      ->execute();
    return array_values(array_filter($storage->loadMultiple($ids), fn ($log) => $log->access('view', $this->currentUser)));
  }

}
