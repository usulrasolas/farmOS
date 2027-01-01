<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\asset\Entity\AssetInterface;

/**
 * Reads where flocks and birds are.
 *
 * A place is any location asset, such as a pen. A flock and a place are two
 * things: moving a bird doesn't change its flock, and the other way around. A
 * flock can have a home, and is there until a move says otherwise. A bird is
 * where its flock is, unless it was moved by itself after that.
 *
 * This reads the moves itself and doesn't ask farmOS, because farmOS doesn't
 * look at the flock around a flock. A bird in a pair would stay behind when the
 * geese around that pair are moved.
 */
class Places {

  /**
   * The field with the home of a flock.
   */
  public const string HOME = 'flock_home';

  /**
   * The moves that were read, while during() runs.
   */
  protected ?MoveHistory $history = NULL;

  /**
   * The flocks at home in each place, while during() runs.
   */
  protected array $residents = [];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountInterface $currentUser,
    protected ConfigFactoryInterface $configFactory,
    protected Connection $database,
  ) {}

  /**
   * Answer many questions about flocks and places from one reading of the logs.
   *
   * What is run may not save anything, because it would not see that change.
   * Every public method that reads moves uses this, so a single question reads
   * them once too.
   */
  public function during(callable $read): mixed {
    if ($this->history) {
      return $read();
    }
    $this->history = new MoveHistory($this->database);
    try {
      return $read();
    }
    finally {
      $this->history = NULL;
      $this->residents = [];
    }
  }

  /**
   * Get the groups that an asset is in, not counting the groups above those.
   *
   * @return \Drupal\asset\Entity\AssetInterface[]
   *   The groups, keyed by ID.
   */
  public function groups(AssetInterface $asset, int $time): array {
    return $this->during(fn () => $this->assets($this->history->groups((int) $asset->id(), $time)));
  }

  /**
   * Get where the last move put an asset, without looking at homes.
   *
   * @return \Drupal\asset\Entity\AssetInterface[]
   *   The places, keyed by ID.
   */
  public function movedTo(AssetInterface $asset, int $time): array {
    return $this->during(fn () => $this->assets($this->history->locations((int) $asset->id(), $time)));
  }

  /**
   * Load assets by ID.
   */
  protected function assets(array $ids): array {
    return $ids ? $this->entityTypeManager->getStorage('asset')->loadMultiple($ids) : [];
  }

  /**
   * Load the places that birds can be in, in order of name.
   *
   * @return \Drupal\asset\Entity\AssetInterface[]
   *   The places, keyed by ID. Incubators are left out, because they hold eggs.
   */
  public function load(): array {
    $storage = $this->entityTypeManager->getStorage('asset');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('is_location', 1)
      ->condition('archived', 0)
      ->sort('name')
      ->sort('id')
      ->execute();
    $incubators = $this->configFactory->get('farm_waterfowl.settings')->get('incubators') ?? [];
    return array_filter(
      $storage->loadMultiple(array_diff($ids, $incubators)),
      fn (AssetInterface $place) => $place->access('view', $this->currentUser),
    );
  }

  /**
   * Get the home of a flock, or NULL if it has none.
   */
  public function home(AssetInterface $flock): ?AssetInterface {
    $home = $flock->hasField(self::HOME) ? $flock->get(self::HOME)->entity : NULL;
    return $home instanceof AssetInterface ? $home : NULL;
  }

  /**
   * Get the flocks that an asset belongs to, at any depth, nearest first.
   *
   * @return \Drupal\asset\Entity\AssetInterface[]
   *   The flocks, keyed by ID. The first one is the asset itself if it is a
   *   flock.
   */
  public function flocks(AssetInterface $asset, int $time): array {
    return $this->during(function () use ($asset, $time): array {
      $found = [];
      $next = [$asset];
      while ($each = array_shift($next)) {
        if (!isset($found[$each->id()])) {
          $found[$each->id()] = $each;
          array_push($next, ...array_values($this->groups($each, $time)));
        }
      }
      return array_filter($found, fn (AssetInterface $flock) => $flock->bundle() === 'group');
    });
  }

  /**
   * Get where a bird or a flock is.
   *
   * @return \Drupal\asset\Entity\AssetInterface[]
   *   The places, keyed by ID. That is one, unless a log elsewhere in farmOS
   *   names more. Empty if it isn't known.
   */
  public function of(AssetInterface $asset, int $time): array {
    return $this->during(function () use ($asset, $time): array {
      $flocks = $this->flocks($asset, $time);
      foreach ([$asset, ...$flocks] as $each) {
        if ($places = $this->movedTo($each, $time)) {
          return $places;
        }
      }
      foreach ($flocks as $flock) {
        if ($home = $this->home($flock)) {
          return [$home->id() => $home];
        }
      }
      return [];
    });
  }

  /**
   * Get the flocks that have a place as their home.
   *
   * @return \Drupal\asset\Entity\AssetInterface[]
   *   The flocks, keyed by ID.
   */
  public function residents(AssetInterface $place): array {
    $flocks = $this->residents[$place->id()] ?? $this->entityTypeManager->getStorage('asset')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'group')
      ->condition('archived', 0)
      ->condition(self::HOME, $place->id())
      ->sort('id')
      ->execute();
    if ($this->history) {
      $this->residents[$place->id()] = $flocks;
    }
    return $this->assets($flocks);
  }

  /**
   * Get the flocks and birds in a place, without those that are archived.
   *
   * @return \Drupal\asset\Entity\AssetInterface[]
   *   The assets, keyed by ID.
   */
  public function at(AssetInterface $place, int $time): array {
    return $this->during(function () use ($place, $time): array {
      $assets = $this->assets($this->history->in((int) $place->id(), $time));
      foreach ($this->residents($place) as $id => $flock) {
        if (isset($this->of($flock, $time)[$place->id()])) {
          $assets[$id] = $flock;
        }
      }
      return array_filter($assets, fn (AssetInterface $asset) => in_array($asset->bundle(), ['group', 'animal'], TRUE) && !$asset->get('archived')->value);
    });
  }

  /**
   * Get the flocks that birds going to a place could join.
   *
   * Those are the flocks with their home there, and the ones that are there
   * now. A flock inside another one of them is left out.
   *
   * @return \Drupal\asset\Entity\AssetInterface[]
   *   The flocks, keyed by ID.
   */
  public function hosts(AssetInterface $place, int $time): array {
    return $this->during(function () use ($place, $time): array {
      $hosts = array_filter(
        $this->residents($place) + $this->at($place, $time),
        fn (AssetInterface $asset) => $asset->bundle() === 'group',
      );
      return array_filter($hosts, fn (AssetInterface $flock) => !array_intersect_key(
        array_diff_key($this->flocks($flock, $time), [$flock->id() => TRUE]),
        $hosts,
      ));
    });
  }

  /**
   * Get the other flocks whose eggs can't be told apart from those of a guest.
   *
   * A bird or a flock is a guest where another flock has its home, unless its
   * own flock has its home there too. In a place that is nobody's home, it is a
   * guest if its own flock isn't there. The eggs of every flock with birds in
   * that place can then be from the guest.
   *
   * @return \Drupal\asset\Entity\AssetInterface[]
   *   The flocks, keyed by ID. Empty if it isn't a guest.
   */
  public function sharedWith(AssetInterface $asset, int $time): array {
    return $this->during(function () use ($asset, $time): array {
      $own = $this->flocks($asset, $time);
      $shared = [];
      foreach ($this->of($asset, $time) as $place) {
        $residents = $this->residents($place);
        $there = $this->at($place, $time);
        if (array_intersect_key($residents ?: $there, $own)) {
          continue;
        }
        foreach ($there as $other) {
          $shared += $this->flocks($other, $time);
        }
      }
      return array_diff_key($shared, $own);
    });
  }

  /**
   * Key assets by their ID.
   */
  public static function byId(array $assets): array {
    $keyed = [];
    foreach ($assets as $asset) {
      $keyed[$asset->id()] = $asset;
    }
    return $keyed;
  }

}
