<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\asset\Entity\AssetInterface;

/**
 * Lists the groups of flocks that eat together.
 *
 * Feed is recorded once per feeding group, because it can't be measured for one
 * flock when several share it. So these groups are separate from the flocks
 * that eggs are recorded for.
 */
class FeedGroups {

  use StringTranslationTrait;

  /**
   * Units that feed can be recorded in, and what each one measures.
   */
  public const array UNITS = [
    'lb' => 'weight',
    'kg' => 'weight',
    'bag' => 'count',
    'bucket' => 'count',
    'scoop' => 'count',
  ];

  /**
   * Name of the state that holds the feeds each group had last.
   */
  public const string LAST_FEEDS = 'farm_waterfowl.last_feeds';

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountInterface $currentUser,
    protected StateInterface $state,
  ) {}

  /**
   * Get the names of the feeds to pick from.
   *
   * @return string[]
   *   The names, in the order of the settings.
   */
  public function feeds(): array {
    return $this->configFactory->get('farm_waterfowl.settings')->get('feeds') ?? [];
  }

  /**
   * Remember the feeds that were just recorded, to start the next round from.
   *
   * @param array $feeds
   *   For each group key, the names of the feeds by row. A row that isn't given
   *   keeps the feed it had.
   */
  public function remember(array $feeds): void {
    $this->state->set(self::LAST_FEEDS, array_replace_recursive($this->state->get(self::LAST_FEEDS, []), $feeds));
  }

  /**
   * Load the feeding groups that the user may record feed for.
   *
   * @return array
   *   Arrays with the keys "flocks" (assets), "name", "unit" and "last". The
   *   last one has the names of the feeds used last, by row, and a blank for
   *   one that isn't on the list any more. Each group is keyed by a hash of its
   *   settings. When a setting changes, so does the key, and an amount entered
   *   before the change can't be saved as something else, such as pounds as
   *   kilograms.
   */
  public function load(): array {
    if (!$this->currentUser->hasPermission('create input log')) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('asset');
    $feeds = $this->feeds();
    $last = $this->state->get(self::LAST_FEEDS, []);
    $groups = [];
    foreach ($this->configFactory->get('farm_waterfowl.settings')->get('feed_groups') ?? [] as $group) {
      $ids = array_map(intval(...), $group['flocks']);
      $flocks = array_filter(
        $storage->loadMultiple($ids),
        fn (AssetInterface $flock) => !$flock->get('archived')->value && $flock->access('view', $this->currentUser),
      );
      if ($flocks) {
        $key = substr(hash('sha256', (string) json_encode([$ids, $group['unit']])), 0, 12);
        $groups[$key] = [
          'flocks' => array_values($flocks),
          'name' => $this->joinNames(array_map(fn (AssetInterface $flock) => (string) $flock->label(), array_values($flocks))),
          'unit' => $group['unit'],
          'last' => array_map(fn (string $feed) => in_array($feed, $feeds, TRUE) ? $feed : '', $last[$key] ?? []),
        ];
      }
    }
    return $groups;
  }

  /**
   * Join names, as in "Farm ducks, Call ducks and Geese".
   */
  protected function joinNames(array $names): string {
    $last = array_pop($names);
    return $names ? implode(', ', $names) . ' ' . $this->t('and') . ' ' . $last : $last;
  }

}
