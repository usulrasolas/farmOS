<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\asset\Entity\Asset;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_group\GroupMembershipInterface;
use Drupal\farm_location\AssetLocation;
use Drupal\farm_location\AssetLocationInterface;
use Drupal\farm_location\LogLocationInterface;
use Drupal\farm_log\LogQueryFactoryInterface;
use Drupal\farm_waterfowl\MoveHistory;
use Drupal\farm_waterfowl\Places;
use Drupal\log\Entity\Log;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that all moves read at once give the same answers as one log at a time.
 *
 * The lookup of a single asset's last movement in farmOS is asked about the
 * asset and each flock around it. For an asset that isn't in a flock inside
 * another flock, farmOS has to say the same by itself.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class MoveHistoryTest extends WaterfowlTestBase {

  /**
   * Random moves of birds, pairs and flocks, some at the same second.
   */
  public function testSameAsOneByOne(): void {
    // The same moves in every run.
    mt_srand(20261230);
    $pick = fn (array $from) => $from[mt_rand(0, count($from) - 1)];
    $pens = array_map($this->createPen(...), ['Pen 1', 'Pen 2', 'Pen 3']);
    $flocks = [
      $this->createFlock('Ducks', ['flock_home' => $pens[0]]),
      $this->createFlock('Geese', ['flock_home' => $pens[1]]),
    ];
    $pairs = [$this->createFlock('Pair 1'), $this->createFlock('Pair 2')];
    $birds = [];
    foreach (range(1, 6) as $number) {
      $birds[] = $bird = Asset::create(['type' => 'animal', 'name' => "Bird $number", 'is_fixed' => $number === 6]);
      $bird->save();
    }
    $start = \Drupal::time()->getRequestTime() - 1000;
    foreach (range(1, 60) as $i) {
      $moves = mt_rand(0, 1);
      // A pair can be put in a flock, but not the other way around.
      $assets = $pick([[$pick($birds)], [$pick($birds), $birds[0]], [$pick($pairs)], $moves ? [$pick($flocks)] : [$pick($pairs)]]);
      $into = in_array($assets[0], $pairs, TRUE) ? $flocks : [...$flocks, ...$pairs];
      Log::create([
        'type' => 'observation',
        'name' => "Move $i",
        'status' => mt_rand(0, 7) ? 'done' : 'pending',
        'timestamp' => $start + mt_rand(0, 25) * 10,
        'asset' => array_values(array_unique($assets, SORT_REGULAR)),
      ] + ($moves
        ? ['is_movement' => TRUE, 'location' => mt_rand(0, 5) ? [$pick($pens)] : []]
        : ['is_group_assignment' => TRUE, 'group' => mt_rand(0, 5) ? [$pick($into)] : []]))->save();
    }

    $history = new MoveHistory(\Drupal::database());
    $membership = \Drupal::service(GroupMembershipInterface::class);
    $location = \Drupal::service(AssetLocationInterface::class);
    $places = \Drupal::service(Places::class);
    // Without the part of farmOS that looks at groups.
    $single = new AssetLocation(
      \Drupal::service(LogLocationInterface::class),
      \Drupal::service(LogQueryFactoryInterface::class),
      \Drupal::entityTypeManager(),
      \Drupal::time(),
      \Drupal::database(),
    );
    $around = function (AssetInterface $asset, int $time) use (&$around, $membership): array {
      $found = [$asset->id() => $asset];
      foreach ($membership->getGroup($asset, $time) as $group) {
        $found += $around($group, $time);
      }
      return $found;
    };
    $slowly = function (AssetInterface $asset, int $time) use ($single, $around): array {
      if ($asset->get('is_fixed')->value) {
        return [];
      }
      $logs = array_filter(array_map(fn (AssetInterface $each) => $single->getMovementLog($each, $time), $around($asset, $time)));
      usort($logs, fn ($a, $b) => [$b->get('timestamp')->value, $b->id()] <=> [$a->get('timestamp')->value, $a->id()]);
      return $logs ? $logs[0]->get('location')->referencedEntities() : [];
    };
    $ids = fn (array $assets) => array_map(fn (AssetInterface $asset) => (int) $asset->id(), array_values($assets));
    $seen = $nested = 0;
    foreach (range($start - 10, $start + 250, 20) as $time) {
      $there = [];
      foreach ([...$flocks, ...$pairs, ...$birds] as $asset) {
        $case = $asset->label() . ' at ' . ($time - $start);
        $this->assertSame($ids($membership->getGroup($asset, $time)), $history->groups((int) $asset->id(), $time), $case);
        $expected = $ids($slowly($asset, $time));
        $this->assertSame($expected, $history->locations((int) $asset->id(), $time), $case);
        $this->assertSame($expected, $ids($places->movedTo($asset, $time)), $case);
        foreach ($expected as $pen) {
          $there[$pen][] = (int) $asset->id();
        }
        $seen += count($expected);
        // The asset, its flock, and the flock around that.
        if (count($around($asset, $time)) > 2) {
          $nested++;
        }
        else {
          $this->assertSame($expected, $ids($location->getLocation($asset, $time)), $case);
        }
      }
      foreach ($pens as $pen) {
        $expected = $there[$pen->id()] ?? [];
        sort($expected);
        $this->assertSame($expected, $history->in((int) $pen->id(), $time), $pen->label() . ' at ' . ($time - $start));
      }
    }
    // Make sure that this compared something.
    $this->assertGreaterThan(50, $seen);
    $this->assertGreaterThan(10, $nested);
  }

}
