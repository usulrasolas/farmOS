<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_group\GroupMembershipInterface;
use Drupal\log\Entity\LogInterface;

/**
 * Works out which eggs and birds may not be sold because of a medicine.
 *
 * Eggs are recorded for a flock, so nobody knows which bird laid one. The eggs
 * that a flock lays on a day are therefore held if any treated bird was in it
 * that day. Eggs of a goose pair count as eggs of the geese too, because an egg
 * that can't be matched to a nest is recorded for the geese. A treated bird
 * that is kept where another flock lives also holds the eggs of that flock.
 *
 * A bird is held only if it was treated itself, or was in a treated flock at
 * some time from the first to the last dose.
 *
 * Nothing here is stored. It all follows from the logs, so correcting a log
 * corrects the hold.
 */
class Holds {

  use StringTranslationTrait;

  /**
   * The quick form ID on the logs of medicines.
   */
  public const string FORM = 'medicine';

  /**
   * Quantity label of the product.
   */
  public const string PRODUCT = 'Medicine';

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected GroupMembershipInterface $groupMembership,
    protected TimeInterface $time,
    protected Places $places,
    protected BirdRegister $register,
  ) {}

  /**
   * Get the day of a time, in the user's time zone.
   */
  public static function day(int $timestamp): string {
    return date('Y-m-d', $timestamp);
  }

  /**
   * Load every treatment that isn't marked as a mistake, oldest first.
   *
   * @return array
   *   Arrays from read(), keyed by log ID.
   */
  public function treatments(): array {
    $storage = $this->entityTypeManager->getStorage('log');
    $ids = $storage->getQuery()
      // A hold that the user may not see still has to stop a sale.
      ->accessCheck(FALSE)
      ->condition('type', 'medical')
      ->condition('quick', self::FORM)
      ->condition('status', 'done')
      ->sort('timestamp')
      ->sort('id')
      ->execute();
    return array_map($this->read(...), $storage->loadMultiple($ids));
  }

  /**
   * Load the treatments with a hold that hasn't ended today.
   */
  public function current(): array {
    $today = self::day($this->time->getCurrentTime());
    return array_filter(
      $this->treatments(),
      fn (array $treatment) => HoldMath::overlaps($today, $today, $treatment['start'], HoldMath::later($treatment['eggs_until'], $treatment['birds_until'])),
    );
  }

  /**
   * Read one treatment.
   *
   * @return array
   *   An array with the keys:
   *   - log: The log.
   *   - product, dose: What was given.
   *   - targets: The birds or flocks that got it.
   *   - from: When the first dose was given.
   *   - start: The day of that.
   *   - last: The day of the last dose, or NULL if it isn't known.
   *   - egg_days, bird_days: Days to wait, or NULL if they aren't known.
   *   - cleared: The day the hold was cleared, or NULL.
   *   - eggs_until, birds_until: The last day of the hold, or NULL if it has no
   *     end yet.
   */
  public function read(LogInterface $log): array {
    $value = fn (string $field) => $log->get($field)->value;
    $day = fn (string $field): ?string => preg_match('/^\d{4}-\d\d-\d\d$/D', (string) $value($field)) ? $value($field) : NULL;
    $number = fn (string $field): ?int => $value($field) === NULL ? NULL : (int) $value($field);
    $from = (int) $value('timestamp');
    $last = $day('hold_last_dose');
    $cleared = $day('hold_cleared');
    return [
      'log' => $log,
      'product' => $this->product($log),
      'dose' => (string) $value('hold_dose'),
      'targets' => $log->get('asset')->referencedEntities(),
      'from' => $from,
      'start' => self::day($from),
      'last' => $last,
      'egg_days' => $number('hold_egg_days'),
      'bird_days' => $number('hold_bird_days'),
      'cleared' => $cleared,
      'eggs_until' => HoldMath::until($last, $number('hold_egg_days'), $cleared),
      'birds_until' => HoldMath::until($last, $number('hold_bird_days'), $cleared),
    ];
  }

  /**
   * Get the name of the product.
   */
  protected function product(LogInterface $log): string {
    foreach ($log->get('quantity')->referencedEntities() as $quantity) {
      if ($quantity->hasField('material_type') && $quantity->get('material_type')->entity) {
        return (string) $quantity->get('material_type')->entity->label();
      }
    }
    return (string) $log->label();
  }

  /**
   * Find the holds on eggs that were laid in some days.
   *
   * @param string $from
   *   The first day on which the eggs can have been laid.
   * @param string $to
   *   The last day on which they can have been laid.
   * @param \Drupal\asset\Entity\AssetInterface|null $flock
   *   The flock that laid them, or NULL if it isn't known. That finds the holds
   *   of every flock.
   *
   * @return array
   *   Arrays with the keys treatment, flock, from and until.
   */
  public function eggs(string $from, string $to, ?AssetInterface $flock = NULL): array {
    return $this->places->during(fn () => $this->findEggs($from, $to, $flock));
  }

  /**
   * Do what eggs() says, with the moves at hand.
   */
  protected function findEggs(string $from, string $to, ?AssetInterface $flock = NULL): array {
    $found = [];
    foreach ($this->treatments() as $treatment) {
      if (!HoldMath::overlaps($from, $to, $treatment['start'], $treatment['eggs_until'])) {
        continue;
      }
      foreach ($this->flocks($treatment) as $line) {
        if ((!$flock || $line['flock']->id() === $flock->id()) && HoldMath::overlaps($from, $to, $line['from'], $line['until'])) {
          $found[] = ['treatment' => $treatment] + $line;
        }
      }
    }
    return $found;
  }

  /**
   * Find the holds on a bird, or on young that share a record.
   *
   * A female that is sold goes on laying eggs that are under hold, so the later
   * of the two ends counts for a female.
   *
   * @return array
   *   Arrays with the keys treatment and until.
   */
  public function bird(AssetInterface $bird, string $day): array {
    return $this->places->during(fn () => $this->findBird($bird, $day));
  }

  /**
   * Do what bird() says, with the moves at hand.
   */
  protected function findBird(AssetInterface $bird, string $day): array {
    $found = [];
    foreach ($this->treatments() as $treatment) {
      $until = $this->birdUntil($treatment, $this->isMale($bird));
      if (HoldMath::overlaps($day, $day, $treatment['start'], $until) && $this->isTreated($bird, $treatment)) {
        $found[] = ['treatment' => $treatment, 'until' => $until];
      }
    }
    return $found;
  }

  /**
   * Get the last day on which a treated bird is held.
   */
  protected function birdUntil(array $treatment, bool $male): ?string {
    return $male ? $treatment['birds_until'] : HoldMath::later($treatment['eggs_until'], $treatment['birds_until']);
  }

  /**
   * List the flocks whose eggs are held by a treatment, and on which days.
   *
   * @return array
   *   Arrays with the keys flock, from and until. A flock is in the list more
   *   than once if treated birds left it and came back.
   */
  public function flocks(array $treatment): array {
    return $this->places->during(fn () => $this->findFlocks($treatment));
  }

  /**
   * Do what flocks() says, with the moves at hand.
   */
  protected function findFlocks(array $treatment): array {
    $lines = [];
    $now = $this->time->getCurrentTime();
    $until = $treatment['eggs_until'];
    $birds = [];
    foreach ($treatment['targets'] as $target) {
      if ($target->bundle() === 'group') {
        foreach ([$treatment['from'], $now] as $time) {
          foreach ($this->around($target, $time) as $flock) {
            $lines["{$flock->id()}|{$treatment['start']}|$until"] = ['flock' => $flock, 'from' => $treatment['start'], 'until' => $until];
          }
        }
      }
      else {
        $birds[$target->id()] = $target;
      }
    }
    // Any other treated bird has changed flocks since the first dose. Birds
    // that got a band since then are among them.
    foreach ($this->moves(NULL, $treatment['from'], $now) as $move) {
      foreach ($move->get('asset')->referencedEntities() as $asset) {
        if ($asset->bundle() === 'animal' && !isset($birds[$asset->id()]) && $this->isTreated($asset, $treatment)) {
          $birds[$asset->id()] = $asset;
        }
      }
    }
    foreach ($birds as $bird) {
      if ($this->isMale($bird)) {
        continue;
      }
      $times = [$treatment['from'], ...$this->moveTimes($bird, $treatment['from'], $now)];
      foreach ($times as $i => $time) {
        [$from, $end] = $this->span($treatment, $time, $times[$i + 1] ?? NULL);
        if ($end !== NULL && $end < $from) {
          continue;
        }
        foreach ($this->above($bird, $time) as $flock) {
          $lines["{$flock->id()}|$from|$end"] = ['flock' => $flock, 'from' => $from, 'until' => $end];
        }
      }
    }
    return [...array_values($lines), ...$this->shared($treatment, $birds, $now)];
  }

  /**
   * Get the days on which eggs are held because of where a bird was.
   *
   * @return array
   *   The first and the last day. The day it left counts too. The last day is
   *   NULL if there is no end yet.
   */
  protected function span(array $treatment, int $time, ?int $left): array {
    $until = $treatment['eggs_until'];
    $left = $left === NULL ? NULL : self::day($left);
    return [
      max($treatment['start'], self::day($time)),
      $left === NULL || $until === NULL ? $left ?? $until : min($left, $until),
    ];
  }

  /**
   * List the flocks whose eggs are held because treated birds were with them.
   *
   * These are birds that were moved to another flock's place without joining
   * that flock. Who is there can change with every move of any bird or flock,
   * so this looks again at each of those times.
   *
   * @param array $treatment
   *   The treatment.
   * @param \Drupal\asset\Entity\AssetInterface[] $birds
   *   Treated birds, keyed by ID. More are added if they were moved.
   * @param int $now
   *   The current time.
   *
   * @return array
   *   Arrays with the keys flock, from and until.
   */
  protected function shared(array $treatment, array $birds, int $now): array {
    $until = $treatment['eggs_until'];
    $to = $until === NULL ? $now : min($now, (int) strtotime("$until 23:59:59"));
    $movements = $this->moves(NULL, 0, $to, 'is_movement');
    if (!$movements) {
      return [];
    }
    $flocks = array_filter(Places::byId($treatment['targets']), fn (AssetInterface $target) => $target->bundle() === 'group');
    // Birds that were moved by themselves. The others are where their flock is.
    $alone = [];
    foreach ($movements as $move) {
      foreach ($move->get('asset')->referencedEntities() as $asset) {
        if ($asset->bundle() === 'animal' && !isset($alone[$asset->id()])) {
          $alone[$asset->id()] = TRUE;
          if (!isset($birds[$asset->id()]) && $this->isTreated($asset, $treatment)) {
            $birds[$asset->id()] = $asset;
          }
        }
      }
    }
    $times = array_map(fn (LogInterface $log) => (int) $log->get('timestamp')->value, $movements + $this->moves(NULL, $treatment['from'], $to));
    $times = array_filter($times, fn (int $time) => $time > $treatment['from']);
    sort($times);
    $times = array_values(array_unique([$treatment['from'], ...$times]));

    $lines = [];
    $known = [];
    foreach ($flocks + $birds as $id => $asset) {
      if ($asset->bundle() === 'animal' && $this->isMale($asset)) {
        continue;
      }
      // The line that is still going on for each flock.
      $open = [];
      foreach ($times as $i => $time) {
        $key = isset($alone[$id]) ? "$id|$time" : implode(',', array_keys($this->places->flocks($asset, $time))) . "|$time";
        $known[$key] ??= $this->places->sharedWith($asset, $time);
        [$from, $end] = $this->span($treatment, $time, $times[$i + 1] ?? NULL);
        $open = array_intersect_key($open, $known[$key]);
        foreach ($known[$key] as $flock_id => $flock) {
          $open[$flock_id] ??= "$flock_id|$from";
          $line = $lines[$open[$flock_id]] ?? ['flock' => $flock, 'from' => $from, 'until' => $end];
          $line['until'] = HoldMath::later($line['until'], $end);
          $lines[$open[$flock_id]] = $line;
        }
      }
    }
    return array_values($lines);
  }

  /**
   * Check whether an animal got a treatment.
   *
   * It did if it is named in it, was in a flock that is named in it at some
   * time from the first to the last dose, or came out of young that got it.
   */
  protected function isTreated(AssetInterface $animal, array $treatment): bool {
    $targets = array_map(fn (AssetInterface $target) => $target->id(), $treatment['targets']);
    if (in_array($animal->id(), $targets)) {
      return TRUE;
    }
    $now = $this->time->getCurrentTime();
    // The birds without bands were in their flock before they were counted.
    if ($this->register->isFlockCount($animal, $now) && array_intersect(array_keys($this->above($animal, $now)), $targets)) {
      return TRUE;
    }
    $last = $treatment['last'] === NULL ? $now : min($now, (int) strtotime("{$treatment['last']} 23:59:59"));
    foreach ([$treatment['from'], ...$this->moveTimes($animal, $treatment['from'], $last)] as $time) {
      if (array_intersect(array_keys($this->above($animal, $time)), $targets)) {
        return TRUE;
      }
    }
    foreach ($this->moves($animal, $treatment['from'], $now) as $move) {
      foreach ($move->get('quantity')->referencedEntities() as $quantity) {
        $origin = $quantity->get('inventory_asset')->entity;
        if ($origin && $origin->id() !== $animal->id() && $quantity->get('inventory_adjustment')->value === 'decrement' && $this->isTreated($origin, $treatment)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Check whether an animal is known to be male.
   */
  protected function isMale(AssetInterface $animal): bool {
    return $animal->hasField('sex') && $animal->get('sex')->value === 'M';
  }

  /**
   * Get every flock that an asset is in at some time, at any depth.
   *
   * @return \Drupal\asset\Entity\AssetInterface[]
   *   The flocks, keyed by ID.
   */
  protected function above(AssetInterface $asset, int $time, array $found = []): array {
    foreach ($this->places->groups($asset, $time) as $flock) {
      if (!isset($found[$flock->id()])) {
        $found[$flock->id()] = $flock;
        $found = $this->above($flock, $time, $found);
      }
    }
    return $found;
  }

  /**
   * Get a flock, the flocks that it is in and the flocks inside it.
   */
  protected function around(AssetInterface $flock, int $time): array {
    return [$flock->id() => $flock]
      + $this->above($flock, $time)
      + array_filter(
        $this->groupMembership->getGroupMembers([$flock], TRUE, $time),
        fn (AssetInterface $member) => $member->bundle() === 'group',
      );
  }

  /**
   * Load the logs that changed the flock of an animal, or of any, after a time.
   *
   * With is_movement as the field, those are the logs that changed the place.
   *
   * @return \Drupal\log\Entity\LogInterface[]
   *   The logs, oldest first.
   */
  protected function moves(?AssetInterface $animal, int $after, int $to, string $field = 'is_group_assignment'): array {
    $storage = $this->entityTypeManager->getStorage('log');
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition($field, 1)
      ->condition('status', 'done')
      ->condition('timestamp', $after, '>=')
      ->condition('timestamp', $to, '<=')
      ->sort('timestamp')
      ->sort('id');
    if ($animal) {
      $query->condition('asset.target_id', $animal->id());
    }
    return $storage->loadMultiple($query->execute());
  }

  /**
   * Get when an animal changed flocks after a time.
   *
   * @return int[]
   *   The times, in order.
   */
  protected function moveTimes(AssetInterface $animal, int $after, int $to): array {
    $times = array_map(fn (LogInterface $log) => (int) $log->get('timestamp')->value, $this->moves($animal, $after, $to));
    return array_values(array_unique(array_filter($times, fn (int $time) => $time > $after)));
  }

  /**
   * Write a day for the user.
   */
  public static function format(string $day): string {
    return date('D, M j', (int) strtotime("$day 12:00"));
  }

  /**
   * Say what may not be sold because of a treatment, today or later.
   *
   * @param array $treatment
   *   What read() returns.
   * @param bool $eggs
   *   Whether to say it about eggs too, and not only about birds.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup[]
   *   A line about eggs for all flocks with the same days, and at most one line
   *   about birds.
   */
  public function describe(array $treatment, bool $eggs = TRUE): array {
    $today = self::day($this->time->getCurrentTime());
    $lines = [];
    $flocks = [];
    foreach ($eggs ? $this->flocks($treatment) : [] as ['flock' => $flock, 'from' => $from, 'until' => $until]) {
      if ($until === NULL || $until >= $today) {
        // All of these days include today, so together they have no gap.
        $known = $flocks[$flock->id()] ?? ['from' => $from, 'until' => $until];
        $flocks[$flock->id()] = [
          'name' => (string) $flock->label(),
          'from' => min($known['from'], $from),
          'until' => HoldMath::later($known['until'], $until),
        ];
      }
    }
    $names = [];
    foreach ($flocks as ['name' => $name, 'from' => $from, 'until' => $until]) {
      $names["$from|$until"][] = $name;
    }
    foreach ($names as $days => $list) {
      $lines[] = $this->describeEggs($treatment, implode(', ', $list), ...explode('|', $days));
    }

    $males = array_filter($treatment['targets'], fn (AssetInterface $target) => $target->bundle() === 'animal' && $this->isMale($target));
    $all_male = $males && count($males) === count($treatment['targets']);
    $until = $this->birdUntil($treatment, (bool) $all_male);
    if ($until === NULL || $until >= $today) {
      $lines[] = $this->describeBirds($treatment, $until, $all_male);
    }
    return $lines;
  }

  /**
   * Say which eggs may not be sold.
   *
   * @param array $treatment
   *   The treatment.
   * @param string $flocks
   *   The names of the flocks.
   * @param string $from
   *   The first day of their hold. It is later than the treatment if a treated
   *   bird came to them after it.
   * @param string $until
   *   The last day, or blank if it has no end yet. It is earlier than the end
   *   of the hold of the treatment if the bird has left again.
   */
  protected function describeEggs(array $treatment, string $flocks, string $from, string $until): TranslatableMarkup {
    $values = ['@flocks' => $flocks, '@from' => self::format($from)];
    return match (TRUE) {
      $until === '' => $this->t('Don’t sell eggs from @flocks. The hold has no end until the last dose and the days for eggs are entered.', $values),
      $from === $until => $this->t('Don’t sell eggs from @flocks laid on @from.', $values),
      $from === $treatment['start'] && $until === $treatment['eggs_until'] => $this->t('Don’t sell eggs from @flocks laid before @day.', $values + ['@day' => $this->free($until)]),
      default => $this->t('Don’t sell eggs from @flocks laid @from to @until.', $values + ['@until' => self::format($until)]),
    };
  }

  /**
   * Say which birds may not be sold.
   */
  protected function describeBirds(array $treatment, ?string $until, bool $all_male): TranslatableMarkup {
    $names = array_map(
      fn (AssetInterface $target) => $target->bundle() === 'group' ? (string) $this->t('birds from @flock', ['@flock' => $target->label()]) : (string) $target->label(),
      $treatment['targets'],
    );
    $more = count($names) - 10;
    $birds = implode(', ', array_slice($names, 0, 10)) . ($more > 0 ? ' ' . $this->t('and @count more', ['@count' => $more]) : '');
    if ($until === NULL) {
      return $this->t('Don’t sell @birds. The hold has no end until the last dose and the days are entered.', ['@birds' => $birds]);
    }
    $females = array_filter($treatment['targets'], fn (AssetInterface $target) => $target->bundle() === 'animal' && $target->get('sex')->value === 'F');
    $some_male = !$all_male && count($females) < count($treatment['targets']);
    if ($some_male && $treatment['birds_until'] !== NULL && $treatment['birds_until'] < $until) {
      return $this->t('Don’t sell @birds before @day, or @male if they are male.', [
        '@birds' => $birds,
        '@day' => $this->free($until),
        '@male' => $this->free($treatment['birds_until']),
      ]);
    }
    return $this->t('Don’t sell @birds before @day.', ['@birds' => $birds, '@day' => $this->free($until)]);
  }

  /**
   * Write the first day after a hold.
   */
  protected function free(string $until): string {
    return self::format(HoldMath::addDays($until, 1));
  }

}
