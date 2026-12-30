<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_group\GroupMembershipInterface;

/**
 * Lists the flocks that belong on the daily round.
 *
 * Every group asset that isn't archived is a flock. A flock inside another one,
 * such as a goose pair inside the geese, is listed under it.
 */
class FlockList {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected GroupMembershipInterface $groupMembership,
    protected AccountInterface $currentUser,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Load the flocks in the order of the settings.
   *
   * Those that the settings don't have come after them, in order of name.
   *
   * @return array
   *   A list of arrays with the keys "flock" (an asset) and "members" (the
   *   flocks inside it at any depth). Each flock appears once.
   */
  public function load(): array {
    $storage = $this->entityTypeManager->getStorage('asset');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'group')
      // Not FALSE, which matches nothing on SQLite.
      ->condition('archived', 0)
      ->sort('name')
      ->sort('id')
      ->execute();
    $flocks = array_filter($storage->loadMultiple($ids), fn (AssetInterface $asset) => $asset->access('view', $this->currentUser));

    $order = array_flip($this->configFactory->get('farm_waterfowl.settings')->get('flock_order') ?? []);
    uksort($flocks, fn (int $a, int $b) => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX));

    // Find which listed flocks are directly inside each listed flock.
    $children = [];
    $inside = [];
    foreach ($flocks as $id => $flock) {
      foreach ($this->groupMembership->getGroup($flock) as $parent) {
        if (isset($flocks[$parent->id()])) {
          $children[$parent->id()][] = $id;
          $inside[$id] = TRUE;
        }
      }
    }

    // Start with the outermost flocks. Then go over all of them, in case some
    // contain each other, which leaves them without an outermost one.
    $list = [];
    $seen = [];
    foreach ([...array_keys(array_diff_key($flocks, $inside)), ...array_keys($flocks)] as $id) {
      if (isset($seen[$id])) {
        continue;
      }
      $seen[$id] = TRUE;
      $members = [];
      $this->collect($id, $children, $seen, $members);
      $list[$id] = [
        'flock' => $flocks[$id],
        'members' => array_values(array_intersect_key($flocks, $members)),
      ];
    }
    return array_values($list);
  }

  /**
   * Collect the IDs of everything inside a flock that isn't listed yet.
   */
  protected function collect(int|string $id, array $children, array &$seen, array &$members): void {
    foreach ($children[$id] ?? [] as $child) {
      if (!isset($seen[$child])) {
        $seen[$child] = TRUE;
        $members[$child] = TRUE;
        $this->collect($child, $children, $seen, $members);
      }
    }
  }

}
