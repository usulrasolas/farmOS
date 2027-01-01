<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Core\Database\Connection;

/**
 * Every change of flock and place, read once, to look up any time quickly.
 *
 * A hold asks where birds were after each move of any bird or flock. With A
 * animals and M moves that is A × M questions, and farmOS answers each with at
 * least one query. This reads all moves with three queries instead, and finds
 * the last one before a time with a binary search.
 *
 * The rules are those of farmOS, but for flocks inside flocks. Only logs that
 * are done count, the last one decides, and of two at the same time the one
 * with the higher ID is the last.
 * An asset is where its own last movement or the last one of any group above it
 * put it, whichever is later. A fixed asset has no location.
 */
class MoveHistory {

  /**
   * Group assignments and movements, oldest first, keyed by asset ID.
   *
   * @var array<string, array<int, list<array{time: int, log: int, to: int[]}>>>
   */
  protected array $moves = ['group' => [], 'location' => []];

  /**
   * The IDs of assets that are fixed, as keys.
   */
  protected array $fixed;

  /**
   * The locations of all assets at the time that was asked for last.
   */
  protected array $locations = [];

  /**
   * That time.
   */
  protected ?int $at = NULL;

  public function __construct(Connection $database) {
    foreach (['group' => 'is_group_assignment', 'location' => 'is_movement'] as $field => $flag) {
      $query = $database->select('log_field_data', 'l');
      $query->join('log__asset', 'a', 'a.entity_id = l.id AND a.deleted = 0');
      $query->leftJoin("log__$field", 't', 't.entity_id = l.id AND t.deleted = 0');
      $query->fields('l', ['id', 'timestamp']);
      $query->addField('a', 'asset_target_id', 'asset');
      $query->addField('t', "{$field}_target_id", 'target');
      $query->condition("l.$flag", 1)
        ->condition('l.status', 'done')
        ->orderBy('l.timestamp')
        ->orderBy('l.id')
        ->orderBy('t.delta');
      foreach ($query->execute() as $row) {
        $this->moves[$field][(int) $row->asset] ??= [];
        $moves = &$this->moves[$field][(int) $row->asset];
        $last = array_key_last($moves);
        if ($last === NULL || $moves[$last]['log'] !== (int) $row->id) {
          $moves[] = ['time' => (int) $row->timestamp, 'log' => (int) $row->id, 'to' => []];
          $last = array_key_last($moves);
        }
        if ($row->target !== NULL) {
          $moves[$last]['to'][] = (int) $row->target;
        }
        unset($moves);
      }
    }
    $this->fixed = array_flip($database->select('asset_field_data', 'a')
      ->fields('a', ['id'])
      ->condition('a.is_fixed', 1)
      ->execute()
      ->fetchCol());
  }

  /**
   * Get the groups that an asset was in, not counting the groups above those.
   *
   * @return int[]
   *   The IDs.
   */
  public function groups(int $asset, int $time): array {
    return $this->last('group', $asset, $time)['to'] ?? [];
  }

  /**
   * Get where an asset was.
   *
   * @return int[]
   *   The IDs of the locations.
   */
  public function locations(int $asset, int $time): array {
    if (isset($this->fixed[$asset])) {
      return [];
    }
    $latest = NULL;
    $checked = [];
    $next = [$asset];
    while ($next) {
      $id = array_shift($next);
      if (isset($checked[$id])) {
        continue;
      }
      $checked[$id] = TRUE;
      $move = $this->last('location', $id, $time);
      if ($move && (!$latest || [$move['time'], $move['log']] > [$latest['time'], $latest['log']])) {
        $latest = $move;
      }
      array_push($next, ...$this->groups($id, $time));
    }
    return $latest['to'] ?? [];
  }

  /**
   * Get the assets that were in a location.
   *
   * @return int[]
   *   The IDs, in order.
   */
  public function in(int $location, int $time): array {
    if ($this->at !== $time) {
      $this->locations = [];
      foreach (array_keys($this->moves['group'] + $this->moves['location']) as $asset) {
        foreach ($this->locations($asset, $time) as $id) {
          $this->locations[$id][$asset] = $asset;
        }
      }
      $this->at = $time;
    }
    $assets = array_values($this->locations[$location] ?? []);
    sort($assets);
    return $assets;
  }

  /**
   * Get the last move of an asset up to and including a time.
   */
  protected function last(string $field, int $asset, int $time): ?array {
    $moves = $this->moves[$field][$asset] ?? [];
    $low = 0;
    $high = count($moves);
    while ($low < $high) {
      $middle = intdiv($low + $high, 2);
      if ($moves[$middle]['time'] <= $time) {
        $low = $middle + 1;
      }
      else {
        $high = $middle;
      }
    }
    return $low ? $moves[$low - 1] : NULL;
  }

}
